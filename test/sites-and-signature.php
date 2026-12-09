<?php
/**
 * Swarmz WHMCS module — websites, release signature and protected settings.
 *
 * Checks, without a WHMCS install:
 *   - which websites may use the on-the-spot sign-up
 *     (ExpressSignup::originAllowed): this WHMCS's own host, the domain it
 *     is a sub-domain of, and the websites the store lists — nothing else;
 *   - what the console saves for the list of websites and the hourly number
 *     (Settings::cleanExpress);
 *   - that an update installs only with a valid publisher signature
 *     (Updater::signatureValid) and that the built-in keys can be read;
 *   - that the version inside a release tree is read (Updater::versionInTree);
 *   - that a protected setting reads back exactly, and is never replaced by
 *     something that does not (Helpers::seal / Helpers::unseal);
 *   - that the addon keeps to what every version has while the two module
 *     folders differ (PromptBox::serverLibCurrent).
 *
 * Usage:  php test/sites-and-signature.php
 */

declare(strict_types=1);

if (!defined('WHMCS')) {
    define('WHMCS', true);
}

/**
 * Stand-in for WHMCS's localAPI(): only the two actions the protected
 * settings use. $GLOBALS['swzTestCrypto'] picks how it behaves.
 */
function localAPI($action, $params)
{
    $mode = $GLOBALS['swzTestCrypto'] ?? 'ok';
    $value = (string) ($params['password2'] ?? '');
    if ($action === 'EncryptPassword') {
        if ($mode === 'same') {
            return ['result' => 'success', 'password' => $value];
        }
        if ($mode === 'lossy') {
            return ['result' => 'success', 'password' => base64_encode(substr($value, 0, 3))];
        }
        return ['result' => 'success', 'password' => base64_encode(strrev($value))];
    }
    if ($action === 'DecryptPassword') {
        $decoded = base64_decode($value, true);
        return ['result' => 'success', 'password' => is_string($decoded) ? strrev($decoded) : ''];
    }
    return ['result' => 'error'];
}

require_once __DIR__ . '/../modules/addons/swarmz/lib/Settings.php';
require_once __DIR__ . '/../modules/addons/swarmz/lib/ExpressSignup.php';
require_once __DIR__ . '/../modules/addons/swarmz/lib/Updater.php';
require_once __DIR__ . '/../modules/addons/swarmz/lib/PromptBox.php';

use WHMCS\Module\Addon\Swarmz\ExpressSignup;
use WHMCS\Module\Addon\Swarmz\PromptBox;
use WHMCS\Module\Addon\Swarmz\Settings;
use WHMCS\Module\Addon\Swarmz\Updater;
use WHMCS\Module\Server\Swarmz\Helpers;

$failed = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$failed): void {
    if (!$ok) {
        $failed++;
    }
    printf("  %s %s%s\n", $ok ? '[ok]  ' : '[FAIL]', $label, $ok || $detail === '' ? '' : ' — ' . $detail);
};

echo "Websites that may use the sign-up\n";

$whmcs = 'https://billing.example.com/whmcs';
$listed = ['shop.example.net', 'partner.example.org:8443'];
$allowed = [
    'https://billing.example.com'        => 'the WHMCS host itself',
    'https://www.billing.example.com'    => 'the WHMCS host with www',
    'https://example.com'                => 'the domain WHMCS sits under',
    'https://www.example.com'            => 'that domain with www',
    'https://shop.example.net'           => 'a listed website',
    'https://www.shop.example.net'       => 'a listed website with www',
    'https://partner.example.org:8443'   => 'a listed website with its port',
];
foreach ($allowed as $origin => $what) {
    $check('allowed: ' . $what, ExpressSignup::originAllowed($origin, $whmcs, $listed), $origin);
}
$refused = [
    ''                                   => 'no origin',
    'null'                               => 'origin "null"',
    'https://evil.example'               => 'another website',
    'https://shop.example.com'           => 'a sibling sub-domain that is not listed',
    'https://billing.example.com.evil.example' => 'a look-alike host',
    'https://evilexample.com'            => 'a name that only ends the same',
    'https://com'                        => 'a registry ending',
    'http://example.com'                 => 'an http page while WHMCS is on https',
    'https://example.com:8443'           => 'the own domain on another port',
    'https://example.com/path'           => 'an origin with a path',
    'https://user@example.com'           => 'an origin with a user part',
    'https://partner.example.org'        => 'a listed website on another port than listed',
    'ftp://example.com'                  => 'not a web address',
];
foreach ($refused as $origin => $what) {
    $check('refused: ' . $what, !ExpressSignup::originAllowed((string) $origin, $whmcs, $listed), (string) $origin);
}
$check('refused: the registry ending above a .co.uk store',
    !ExpressSignup::originAllowed('https://co.uk', 'https://example.co.uk', []));
$check('allowed: the domain above a billing.example.co.uk store',
    ExpressSignup::originAllowed('https://www.example.co.uk', 'https://billing.example.co.uk', []));
$check('refused: an address WHMCS is not under, when WHMCS is on an IP',
    !ExpressSignup::originAllowed('https://0.2.1', 'https://192.0.2.1', []));
$check('allowed: http page of the own host when WHMCS itself is on http',
    ExpressSignup::originAllowed('http://whmcs.test', 'http://whmcs.test', []));
$check('refused: a website listed without a port, asked for from another port',
    !ExpressSignup::originAllowed('https://shop.example.net:8443', $whmcs, $listed));
$check('allowed: the short domain above a billing.abc.io store',
    ExpressSignup::originAllowed('https://abc.io', 'https://billing.abc.io', []));
$check('refused: the registry ending above an example.com.au store',
    !ExpressSignup::originAllowed('https://com.au', 'https://example.com.au', []));
$check('refused: nothing is allowed when the WHMCS address is unknown',
    !ExpressSignup::originAllowed('https://example.com', '', ['example.com']));

echo "\nWhat the console saves for the websites and the hourly number\n";

$clean = Settings::cleanExpress([
    'enabled' => '1', 'tos_url' => '', 'min_password' => '8', 'pids' => [],
    'sites'   => "https://Shop.Example.net/page\nwww.example.org, partner.example.org:8443\nnot a site\n<b>x</b>\nshop.example.net",
    'hourly'  => '25',
], [], []);
$check('websites are saved as host names, one per line, once each',
    ($clean['values'][Settings::EXPRESS_SITES] ?? null) === "shop.example.net\nwww.example.org\npartner.example.org:8443",
    (string) ($clean['values'][Settings::EXPRESS_SITES] ?? ''));
$check('what is not a website is left out, and the note says so',
    isset($clean['notes']['sites']) && strpos($clean['notes']['sites'], 'not a website address') !== false);
$check('typed text in that note is escaped', isset($clean['notes']['sites']) && strpos($clean['notes']['sites'], '<b>') === false);
$check('the hourly number is saved as typed', ($clean['values'][Settings::EXPRESS_CEILING] ?? null) === '25');

$clean = Settings::cleanExpress(['enabled' => '1', 'sites' => '', 'hourly' => '0'], [], []);
$check('an empty list is saved as empty', ($clean['values'][Settings::EXPRESS_SITES] ?? null) === '');
$check('below 1 is saved as 1, with a note', ($clean['values'][Settings::EXPRESS_CEILING] ?? null) === '1' && isset($clean['notes']['hourly']));
$clean = Settings::cleanExpress(['enabled' => '1', 'hourly' => '5000'], [], []);
$check('above 1000 is saved as 1000, with a note', ($clean['values'][Settings::EXPRESS_CEILING] ?? null) === '1000' && isset($clean['notes']['hourly']));
$clean = Settings::cleanExpress(['enabled' => '1', 'hourly' => 'lots'], [], [Settings::EXPRESS_CEILING => '40']);
$check('not a number keeps the saved one, with a note', ($clean['values'][Settings::EXPRESS_CEILING] ?? null) === '40' && isset($clean['notes']['hourly']));
$clean = Settings::cleanExpress(['enabled' => '1'], [], []);
$check('a form without the two fields leaves both settings alone',
    !array_key_exists(Settings::EXPRESS_SITES, $clean['values']) && !array_key_exists(Settings::EXPRESS_CEILING, $clean['values']));
$check('the provisioning module reads a typed website the same way',
    Helpers::siteHost('https://WWW.Example.com/x?y') === 'www.example.com' && Helpers::siteHost('not a site') === ''
    && Settings::siteHost('https://WWW.Example.com/x?y') === 'www.example.com' && Settings::siteHost('a b') === '');

echo "\nPublisher signature of a release\n";

$tmp = sys_get_temp_dir() . '/swz-sigtest-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);
$zipPath = $tmp . '/release.zip';
file_put_contents($zipPath, random_bytes(2048));

if (!function_exists('openssl_pkey_new')) {
    $check('PHP has the OpenSSL extension', false, 'needed for this part of the test');
} else {
    $builtIn = Updater::releaseKeys();
    $readable = !empty($builtIn);
    foreach ($builtIn as $pem) {
        $readable = $readable && openssl_pkey_get_public($pem) !== false;
    }
    $check('the built-in public keys can be read', $readable);

    $conf = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
    // Windows builds of PHP need to be told where openssl.cnf is.
    foreach ([getenv('OPENSSL_CONF') ?: '', dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf'] as $cnf) {
        if ($cnf !== '' && is_file($cnf)) {
            $conf['config'] = $cnf;
            break;
        }
    }
    $key = openssl_pkey_new($conf);
    $other = openssl_pkey_new($conf);
    if ($key === false || $other === false) {
        $check('a test key could be made', false, (string) openssl_error_string());
    } else {
        $pub = openssl_pkey_get_details($key)['key'];
        $otherPub = openssl_pkey_get_details($other)['key'];
        openssl_sign((string) file_get_contents($zipPath), $rawSig, $key, OPENSSL_ALGO_SHA256);
        $sig = base64_encode($rawSig);

        $check('a release signed with the key is accepted', Updater::signatureValid($zipPath, $sig, [$pub]));
        $check('line breaks in the signature file do not matter', Updater::signatureValid($zipPath, chunk_split($sig, 64, "\n"), [$pub]));
        $check('accepted when the key is the second of two', Updater::signatureValid($zipPath, $sig, [$otherPub, $pub]));
        $check('refused: signed with another key', !Updater::signatureValid($zipPath, $sig, [$otherPub]));
        $check('refused: the built-in keys do not accept a stranger\'s signature', !Updater::signatureValid($zipPath, $sig));
        $check('refused: no signature', !Updater::signatureValid($zipPath, '', [$pub]));
        $check('refused: not a signature', !Updater::signatureValid($zipPath, 'bm90IGEgc2lnbmF0dXJl', [$pub]));
        file_put_contents($zipPath, 'x', FILE_APPEND);
        $check('refused: the file changed after it was signed', !Updater::signatureValid($zipPath, $sig, [$pub]));
        $check('refused: the file is missing', !Updater::signatureValid($tmp . '/nothing.zip', $sig, [$pub]));
    }
}

mkdir($tmp . '/tree/modules/servers/swarmz/lib', 0700, true);
file_put_contents($tmp . '/tree/modules/servers/swarmz/lib/Api.php', "<?php\nclass Api {\n    const VERSION = '9.8.7';\n}\n");
$check('the version inside a release tree is read', Updater::versionInTree($tmp . '/tree') === '9.8.7');
$check('no version when the tree does not hold the module', Updater::versionInTree($tmp) === '');
$check('the version is read from the source of Api.php', Updater::versionInSource("<?php const VERSION = '1.2.3';") === '1.2.3'
    && Updater::versionInSource(false) === '' && Updater::versionInSource('no version here') === '');
$check('this checkout reads as its own version', Updater::versionInTree(__DIR__ . '/..') === Updater::currentVersion(),
    Updater::versionInTree(__DIR__ . '/..') . ' vs ' . Updater::currentVersion());

echo "\nProtected settings\n";

$GLOBALS['swzTestCrypto'] = 'ok';
$sealed = Helpers::seal('sk_live_example1234567890');
$check('a value is stored with the marker', strpos($sealed, Helpers::SEALED_PREFIX) === 0 && strpos($sealed, 'sk_live_') === false, $sealed);
$check('it reads back exactly', Helpers::unseal($sealed) === 'sk_live_example1234567890');
$odd = '{"c":5,"u":"https://example.com/?a=1&b=<2>"} \'quoted\' ünïcode';
$check('quotes, ampersands and other characters read back exactly too', Helpers::unseal(Helpers::seal($odd)) === $odd);
$check('a value without the marker is read as it is', Helpers::unseal('sk_live_plain') === 'sk_live_plain');
$check('nothing is stored for an empty value', Helpers::seal('') === '');
$GLOBALS['swzTestCrypto'] = 'same';
$check('not replaced when encryption hands the value back unchanged', Helpers::seal('sk_live_another') === '');
$GLOBALS['swzTestCrypto'] = 'lossy';
$check('not replaced when the result does not read back exactly', Helpers::seal('sk_live_third_value') === '');
$GLOBALS['swzTestCrypto'] = 'ok';
$check('a marked value that cannot be decrypted reads as empty', Helpers::unseal(Helpers::SEALED_PREFIX . '***') === '');

echo "
Both module folders of one version
";

$check('the two module folders of this checkout are of one version', PromptBox::serverLibCurrent());
$notice = PromptBox::cartNoticeHtml('a prompt', 'Title', 'Remove', '/cart.php?a=view&swzp_remove=1', '/modules/addons/swarmz/promptbox.php?a=seen', str_repeat('ab', 16));
$check('the cart block reports with sendBeacon, and with a plain request where there is none',
    strpos($notice, 'navigator.sendBeacon') !== false && strpos($notice, 'XMLHttpRequest') !== false
    && strpos($notice, 'n:"' . str_repeat('ab', 16) . '"') !== false);
$check('no reporting script without a code', strpos(PromptBox::cartNoticeHtml('a prompt', 'T', 'R', '/x', '/y', ''), '<script') === false);

// Clean up the temp files.
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) {
    $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
}
@rmdir($tmp);

echo $failed === 0 ? "\nAll checks passed.\n" : "\n$failed check(s) FAILED.\n";
exit($failed === 0 ? 0 : 1);
