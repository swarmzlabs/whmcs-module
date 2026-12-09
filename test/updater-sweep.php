<?php
/**
 * Swarmz WHMCS module — updater housekeeping test (offline).
 *
 * The in-admin updater swaps each module folder whole: the previous copy is
 * moved aside for the length of the swap and removed afterwards. This test
 * builds a throwaway WHMCS tree and checks that:
 *
 *   1. working folders (.swz-old-*, .swz-incoming-*) beside the live module
 *      are removed — from an update that just ran and from earlier ones;
 *   2. nothing else is ever touched: the live module, other modules, look-alike
 *      names, links, and backup folders all stay;
 *   3. backup folders get web-server deny files;
 *   4. a working folder that is still young is left to the update that owns it;
 *   5. the module's public scripts refuse to run from any folder but their own.
 *
 * Usage:  php test/updater-sweep.php
 */

declare(strict_types=1);

define('WHMCS', true);
require __DIR__ . '/../modules/addons/swarmz/lib/Updater.php';

use WHMCS\Module\Addon\Swarmz\Updater;

$failed = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$failed): void {
    if (!$ok) {
        $failed++;
    }
    printf("  %s %s%s\n", $ok ? '[ok]  ' : '[FAIL]', $label, $ok || $detail === '' ? '' : ' — ' . $detail);
};
$call = static function (string $method, ...$args) {
    $m = new ReflectionMethod(Updater::class, $method);
    $m->setAccessible(true);
    return $m->invoke(null, ...$args);
};
$put = static function (string $path, string $content = "x\n"): void {
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0755, true);
    }
    file_put_contents($path, $content);
};

$root = str_replace('\\', '/', sys_get_temp_dir()) . '/swz-sweep-' . bin2hex(random_bytes(4));
define('ROOTDIR', $root);

// Live modules + a neighbour.
$put($root . '/modules/addons/swarmz/swarmz.php', "<?php // live\n");
$put($root . '/modules/addons/swarmz/promptbox.php', "<?php // live\n");
$put($root . '/modules/addons/swarmz/lib/Console.php', "<?php // live\n");
$put($root . '/modules/servers/swarmz/swarmz.php', "<?php // live\n");
$put($root . '/modules/addons/other/other.php', "<?php // someone else's module\n");
// Working folders: both naming styles, both parents, nested content.
$put($root . '/modules/addons/.swz-old-1.26.0-101500/promptbox.php', "<?php // old\n");
$put($root . '/modules/addons/.swz-old-1.26.0-101500/lib/deep/ExpressSignup.php', "<?php // old\n");
$put($root . '/modules/servers/.swz-old-1.27.0-235959/swarmz.php', "<?php // old\n");
$put($root . '/modules/addons/.swz-incoming-0a1b2c3d/promptbox.php', "<?php // unfinished\n");
$put($root . '/modules/servers/.swz-old-00112233445566778899aabb/swarmz.php', "<?php // old\n");
// Look-alikes that are not the updater's.
$put($root . '/modules/addons/.swz-oldish/keep.php', "<?php // keep\n");
$put($root . '/modules/addons/swz-old-1.0.0/keep.php', "<?php // keep\n");
$put($root . '/modules/.swz-old-1.0.0-000000/keep.php', "<?php // wrong parent, keep\n");
// A backup.
$put($root . '/modules/.swarmz-backup-1.26.0-20261201-101500/modules/addons/swarmz/promptbox.php', "<?php // backup\n");

echo "--- a young working folder is left alone ---\n";
$left = Updater::sweepWorkingDirs();
$check('nothing reported', $left === [], json_encode($left));
$check('young folders still there', is_dir($root . '/modules/addons/.swz-incoming-0a1b2c3d') && is_dir($root . '/modules/addons/.swz-old-1.26.0-101500'));
$check('backup already protected', is_file($root . '/modules/.swarmz-backup-1.26.0-20261201-101500/.htaccess')
    && is_file($root . '/modules/.swarmz-backup-1.26.0-20261201-101500/index.html'));
$check('deny file denies', strpos((string) file_get_contents($root . '/modules/.swarmz-backup-1.26.0-20261201-101500/.htaccess'), 'Require all denied') !== false);

echo "\n--- the sweep ---\n";
$left = $call('doSweep', 0);
$check('nothing left over', $left === [], json_encode($left));
foreach ([
    '/modules/addons/.swz-old-1.26.0-101500',
    '/modules/servers/.swz-old-1.27.0-235959',
    '/modules/addons/.swz-incoming-0a1b2c3d',
    '/modules/servers/.swz-old-00112233445566778899aabb',
] as $gone) {
    $check('removed ' . $gone, !file_exists($root . $gone));
}
foreach ([
    '/modules/addons/swarmz/promptbox.php',
    '/modules/addons/swarmz/lib/Console.php',
    '/modules/servers/swarmz/swarmz.php',
    '/modules/addons/other/other.php',
    '/modules/addons/.swz-oldish/keep.php',
    '/modules/addons/swz-old-1.0.0/keep.php',
    '/modules/.swz-old-1.0.0-000000/keep.php',
    '/modules/.swarmz-backup-1.26.0-20261201-101500/modules/addons/swarmz/promptbox.php',
] as $kept) {
    $check('kept ' . $kept, is_file($root . $kept));
}

echo "\n--- the remover refuses anything that is not a working folder ---\n";
$call('removeWorkingDir', $root . '/modules/addons/swarmz');
$call('removeWorkingDir', $root . '/modules/addons/other');
$call('removeWorkingDir', $root . '/modules/.swz-old-1.0.0-000000');
$call('removeWorkingDir', $root . '/modules/addons/.swz-old-1.0.0/../swarmz');
$check('live module untouched', is_file($root . '/modules/addons/swarmz/promptbox.php'));
$check('neighbour untouched', is_file($root . '/modules/addons/other/other.php'));
$check('wrong parent untouched', is_file($root . '/modules/.swz-old-1.0.0-000000/keep.php'));

echo "\n--- a second sweep is a no-op ---\n";
$check('idempotent', $call('doSweep', 0) === []);

echo "\n--- a set-aside copy is never removed while the module folder is missing ---\n";
// What a swap leaves behind if the new copy cannot be moved into place and
// the current one cannot be moved back: the module only exists set aside.
rename($root . '/modules/servers/swarmz', $root . '/modules/servers/.swz-old-aabbccddeeff001122334455');
$left = $call('doSweep', 0);
$check('the only copy is still there', is_file($root . '/modules/servers/.swz-old-aabbccddeeff001122334455/swarmz.php'));
$check('and not reported as rubbish', $left === [], json_encode($left));
$check('page-load sweep leaves it too', Updater::sweepWorkingDirs() === [] && is_file($root . '/modules/servers/.swz-old-aabbccddeeff001122334455/swarmz.php'));
rename($root . '/modules/servers/.swz-old-aabbccddeeff001122334455', $root . '/modules/servers/swarmz');
$check('module back in place', is_file($root . '/modules/servers/swarmz/swarmz.php'));

echo "\n--- a folder that cannot be deleted is closed off once ---\n";
$put($root . '/modules/addons/.swz-old-0011223344556677889900aa/promptbox.php', "<?php // old\n");
$put($root . '/modules/addons/.swz-old-0011223344556677889900aa/swarmz/upgrade.php', "<?php // old\n");
$closed = (string) $call('closeOff', $root . '/modules/addons/.swz-old-0011223344556677889900aa');
$check('renamed with the closed-off prefix', strpos(basename($closed), '.swz-old-closed-') === 0 && is_dir($closed), $closed);
$check('still a working-folder name', preg_match(Updater::WORKING_DIR_PATTERN, basename($closed)) === 1);
$check('scripts gone, deny files written', !is_file($closed . '/promptbox.php') && !is_file($closed . '/swarmz/upgrade.php')
    && is_file($closed . '/.htaccess') && is_file($closed . '/index.html'));
$check('not renamed a second time', $call('closeOff', $closed, false) === $closed && is_dir($closed));
$call('doSweep', 0);
$check('removed once it can be', !file_exists($closed));

echo "\n--- a download is a release asset of this repository ---\n";
$tmp = $root . '/dl.tmp';
$check('another repository is refused', $call('download', 'https://github.com/example/other/releases/download/v9/x.zip', $tmp) === 'unexpected download address');
$check('another host is refused', $call('download', 'https://objects.githubusercontent.com/' . Updater::REPO . '/releases/download/v9/x.zip', $tmp) === 'unexpected download address');
$check('plain http is refused', $call('download', 'http://github.com/' . Updater::REPO . '/releases/download/v9/x.zip', $tmp) === 'unexpected download address');
$check('a path that climbs is refused', $call('download', 'https://github.com/' . Updater::REPO . '/releases/download/../../../example/x.zip', $tmp) === 'unexpected download address');
$check('nothing was written', !file_exists($tmp));

echo "\n--- public scripts answer only from their installed folder ---\n";
foreach (['promptbox.php', 'upgrade.php'] as $script) {
    $src = (string) file_get_contents(__DIR__ . '/../modules/addons/swarmz/' . $script);
    $guard = strpos($src, "strtolower(basename(__DIR__)) !== 'swarmz' || strtolower(basename(dirname(__DIR__))) !== 'addons'");
    $inRoot = strpos($src, "|| !is_file(__DIR__ . '/../../../init.php')) {");
    $boot = strpos($src, "require __DIR__ . '/../../../init.php'");
    $check($script . ' checks its location before loading WHMCS', $guard !== false && $boot !== false && $guard < $boot);
    $check($script . ' needs WHMCS three folders up (a copy inside a backup has none)', $inRoot !== false && $inRoot < $boot);
}

// Tidy up the throwaway tree.
$rm = static function (string $dir) use (&$rm): void {
    foreach (array_diff((array) scandir($dir), ['.', '..']) as $item) {
        $p = $dir . '/' . $item;
        is_dir($p) && !is_link($p) ? $rm($p) : @unlink($p);
    }
    @rmdir($dir);
};
$rm($root);

echo "\n";
if ($failed > 0) {
    echo "FAILED: $failed check(s).\n";
    exit(1);
}
echo "All checks passed.\n";
exit(0);
