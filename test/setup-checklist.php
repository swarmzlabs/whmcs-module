<?php
/**
 * Swarmz WHMCS module — set-up checklist unit test.
 *
 * Drives Setup::rows() and Setup::progress() (modules/addons/swarmz/lib/
 * Setup.php) with hand-made store facts and checks each row's state, the
 * progress count, which row gets the one primary button, and that text from
 * the store (product names, the System URL) is escaped.
 *
 * No WHMCS install needed: rows() and progress() are pure.
 *
 * Usage:  php test/setup-checklist.php
 */

declare(strict_types=1);

if (!defined('WHMCS')) {
    define('WHMCS', true);
}

require_once __DIR__ . '/../modules/addons/swarmz/lib/Setup.php';

use WHMCS\Module\Addon\Swarmz\Setup;

$failed = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$failed): void {
    if (!$ok) {
        $failed++;
    }
    printf("  %s %s%s\n", $ok ? '[ok]  ' : '[FAIL]', $label, $ok || $detail === '' ? '' : ' — ' . $detail);
};

$byKey = static function (array $rows): array {
    $out = [];
    foreach ($rows as $r) {
        $out[$r['key']] = $r;
    }
    return $out;
};

$now = 1765300000;
$ready = [
    'modulelink'       => 'addonmodules.php?module=swarmz',
    'key_set'          => true,
    'connection'       => 'ok',
    'connection_error' => '',
    'products'         => [
        ['pid' => 1, 'name' => 'Free', 'plan' => 'free', 'retired' => false, 'hidden' => false],
        ['pid' => 3, 'name' => 'Pro', 'plan' => 'pro', 'retired' => false, 'hidden' => false],
    ],
    'upgrades'         => ['sellable' => 2, 'configured' => true],
    'system_url'       => 'https://shop.example.com/',
    'cron_last'        => gmdate('c', $now - 3600),
    'now'              => $now,
    'updates_ready'    => true,
    'leftover_dirs'    => 0,
    'prompts_captured' => 0,
    'express_on'       => false,
    'express_plans'    => 0,
    'packs_on_sale'    => 0,
    'button_label'     => '',
    'credit_term'      => '',
    'support_url'      => '',
];

echo "Set-up checklist\n";

// 1. A store with everything required in place.
$rows = Setup::rows($ready);
$r = $byKey($rows);
$p = Setup::progress($rows);
$check('ready store: every required row is done', $p['complete'] && $p['done'] === $p['required'] && $p['required'] === 6, json_encode($p));
$check('ready store: rows come in a fixed order', array_column($rows, 'key') === ['connect', 'product', 'upgrades', 'systemurl', 'cron', 'folders', 'promptbox', 'signup', 'packs', 'wording']);
$check('ready store: optional rows read optional', $r['promptbox']['state'] === Setup::OPTIONAL && $r['packs']['state'] === Setup::OPTIONAL && $r['wording']['state'] === Setup::OPTIONAL);
$check('ready store: no primary button when nothing required is left', count(array_filter($rows, function ($x) {
    return !empty($x['button']['primary']);
})) === 0);
$check('every row has a title, help, status and one button', count(array_filter($rows, function ($x) {
    return $x['title'] !== '' && $x['help'] !== '' && $x['status'] !== '' && $x['button']['label'] !== '' && $x['button']['href'] !== '';
})) === count($rows));

// 2. A brand-new store: no key, no products, http System URL, no cron.
$fresh = ['now' => $now, 'modulelink' => 'addonmodules.php?module=swarmz'];
$rows = Setup::rows($fresh);
$r = $byKey($rows);
$p = Setup::progress($rows);
$check('fresh store: 1 of 5 required steps (only the folders; upgrades not needed yet)', $p['done'] === 1 && $p['required'] === 5 && !$p['complete'], json_encode($p));
$check('fresh store: no key sends the admin to the Configure screen', $r['connect']['state'] === Setup::TODO && strpos($r['connect']['button']['href'], 'configaddonmods.php') === 0);
$check('fresh store: the first required row carries the one primary button', !empty($r['connect']['button']['primary'])
    && count(array_filter($rows, function ($x) {
        return !empty($x['button']['primary']);
    })) === 1);
$check('fresh store: upgrades row is "not needed" and not required', $r['upgrades']['state'] === Setup::NOT_NEEDED && $r['upgrades']['required'] === false);
$check('fresh store: cron never ran is to do', $r['cron']['state'] === Setup::TODO);

// 3. Connection states.
$f = $ready;
$f['connection'] = 'failed';
$f['connection_error'] = 'the API key was refused';
$r = $byKey(Setup::rows($f));
$check('a failed connection is to do and says why', $r['connect']['state'] === Setup::TODO && strpos($r['connect']['status'], 'refused') !== false);
$f['connection'] = 'unchecked';
$r = $byKey(Setup::rows($f));
$check('an untested key offers Test connection', $r['connect']['state'] === Setup::TODO && strpos($r['connect']['button']['href'], 'swarmz_action=testconn') !== false);

// 4. Products and plans.
$f = $ready;
$f['products'][] = ['pid' => 7, 'name' => 'Agency <b>', 'plan' => '', 'retired' => false, 'hidden' => false];
$rows = Setup::rows($f);
$r = $byKey($rows);
$check('a product without a plan makes the row to do', $r['product']['state'] === Setup::TODO);
$check('…its button opens that product\'s Module Settings tab', $r['product']['button']['href'] === 'configproducts.php?action=edit&id=7&tab=3', $r['product']['button']['href']);
$check('…and the product name is escaped', strpos($r['product']['status'], 'Agency &lt;b&gt;') !== false && strpos($r['product']['status'], '<b>') === false, $r['product']['status']);
$check('…and it gets the primary button', !empty($r['product']['button']['primary']));
$f = $ready;
$f['products'] = [['pid' => 9, 'name' => 'Old', 'plan' => '', 'retired' => true, 'hidden' => true]];
$r = $byKey(Setup::rows($f));
$check('only retired products counts as no product', $r['product']['state'] === Setup::TODO && strpos($r['product']['status'], 'No product') === 0);

// 5. Upgrade paths.
$f = $ready;
$f['upgrades'] = ['sellable' => 3, 'configured' => false];
$r = $byKey(Setup::rows($f));
$check('three plans and no upgrade path is to do', $r['upgrades']['state'] === Setup::TODO && $r['upgrades']['required'] === true);
$check('…and the button opens the Upgrades tab', $r['upgrades']['button']['href'] === 'configproducts.php?action=edit&id=1&tab=6', $r['upgrades']['button']['href']);
$f['upgrades'] = ['sellable' => 1, 'configured' => false];
$r = $byKey(Setup::rows($f));
$check('one plan: upgrades not needed', $r['upgrades']['state'] === Setup::NOT_NEEDED);
$f['upgrades'] = ['sellable' => 2, 'configured' => null];
$r = $byKey(Setup::rows($f));
$check('a WHMCS without per-product upgrades: not needed', $r['upgrades']['state'] === Setup::NOT_NEEDED);

// 6. System URL.
$f = $ready;
$f['system_url'] = 'http://localhost:8088/<x>';
$r = $byKey(Setup::rows($f));
$check('an http System URL is to do', $r['systemurl']['state'] === Setup::TODO);
$check('…and the address is escaped in the status', strpos($r['systemurl']['status'], '&lt;x&gt;') !== false && strpos($r['systemurl']['status'], '<x>') === false);
$f['system_url'] = '';
$r = $byKey(Setup::rows($f));
$check('no System URL is to do', $r['systemurl']['state'] === Setup::TODO);
$f['system_url'] = 'HTTPS://Shop.example.com';
$r = $byKey(Setup::rows($f));
$check('https in capitals counts', $r['systemurl']['state'] === Setup::DONE);

// 7. Daily cron.
$f = $ready;
$f['cron_last'] = gmdate('c', $now - 47 * 3600);
$r = $byKey(Setup::rows($f));
$check('cron that ran 47 hours ago is done', $r['cron']['state'] === Setup::DONE, $r['cron']['status']);
$f['cron_last'] = gmdate('c', $now - 49 * 3600);
$r = $byKey(Setup::rows($f));
$check('cron that last ran 49 hours ago is to do', $r['cron']['state'] === Setup::TODO, $r['cron']['status']);
$f['cron_last'] = 'not a date';
$r = $byKey(Setup::rows($f));
$check('an unreadable cron time is to do', $r['cron']['state'] === Setup::TODO);

// 8. Optional rows.
$f = $ready;
$f['prompts_captured'] = 1;
$f['express_on'] = true;
$f['express_plans'] = 2;
$f['packs_on_sale'] = 1;
$f['button_label'] = 'Build <site>';
$r = $byKey(Setup::rows($f));
$check('a captured prompt marks the Prompt Box done', $r['promptbox']['state'] === Setup::DONE && strpos($r['promptbox']['status'], '1 prompt ') === 0, $r['promptbox']['status']);
$check('sign-up on with plans is done', $r['signup']['state'] === Setup::DONE);
$check('one credited add-on is done', $r['packs']['state'] === Setup::DONE);
$check('a changed button label is done and escaped', $r['wording']['state'] === Setup::DONE && strpos($r['wording']['status'], 'Build &lt;site&gt;') !== false);
$f['express_plans'] = 0;
$f['button_label'] = 'Open AI Editor';
$f['credit_term'] = 'credits';
$r = $byKey(Setup::rows($f));
$check('sign-up on without plans stays optional', $r['signup']['state'] === Setup::OPTIONAL);
$check('the default wording typed in full is still "defaults"', $r['wording']['state'] === Setup::OPTIONAL);
$f = $ready;
$f['leftover_dirs'] = 1;
$r = $byKey(Setup::rows($f));
$check('a leftover module copy is a required step to do', $r['folders']['state'] === Setup::TODO && $r['folders']['required'] === true);
$check('…and set-up is not complete until it is gone', !Setup::progress(Setup::rows($f))['complete']);
$f['leftover_dirs'] = 0;
$f['updates_ready'] = false;
$r = $byKey(Setup::rows($f));
$check('read-only module folders still count as done (update by ZIP)', $r['folders']['state'] === Setup::DONE && strpos($r['folders']['status'], 'ZIP') !== false);
$f = $ready;
$f['prompts_captured'] = 0;
$f['packs_on_sale'] = 0;
$check('optional rows never count toward progress', Setup::progress(Setup::rows($f))['complete']);

// 9. Links are built from the module link.
$f = $ready;
$f['modulelink'] = 'addonmodules.php?module=swarmz';
$r = $byKey(Setup::rows($f));
$check('console links keep the module link', $r['promptbox']['button']['href'] === 'addonmodules.php?module=swarmz&swarmz_action=promptbox');

// 10. "ago" wording.
$check('ago: minutes, hours, days', Setup::ago(30) === 'just now' && Setup::ago(600) === '10 minutes ago'
    && Setup::ago(3600 * 3) === '3 hours ago' && Setup::ago(86400 * 2) === '2 days ago' && Setup::ago(3600) === '1 hour ago');

echo "\n";
if ($failed > 0) {
    echo "FAILED: $failed check(s).\n";
    exit(1);
}
echo "All checks passed.\n";
exit(0);
