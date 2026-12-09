<?php
/**
 * Swarmz WHMCS module — console settings save test.
 *
 * Drives Settings::cleanGeneral() and Settings::cleanExpress()
 * (modules/addons/swarmz/lib/Settings.php): what each console form saves
 * for what the admin typed, and the note shown next to every field whose
 * typed value was not saved as typed. Checks in particular that:
 *   - the password floor is held to 6..64 and says so;
 *   - a terms or support link that is not http(s) keeps the saved one;
 *   - a priced plan ticked anyway is left out, by name;
 *   - an invalid accent colour keeps the saved colour;
 *   - the meter secret is kept when the field is left empty;
 *   - typed text in a note is escaped.
 *   - an admin without WHMCS's "Configure Addon Modules" permission
 *     cannot change the four settings that left the Configure screen;
 *   - a saved support link that is not a web address is not shown.
 *
 * No WHMCS install needed: the clean functions are pure.
 *
 * Usage:  php test/settings-clean.php
 */

declare(strict_types=1);

if (!defined('WHMCS')) {
    define('WHMCS', true);
}

require_once __DIR__ . '/../modules/addons/swarmz/lib/Settings.php';
require_once __DIR__ . '/../modules/servers/swarmz/lib/Exceptions.php';
require_once __DIR__ . '/../modules/servers/swarmz/lib/Api.php';
require_once __DIR__ . '/../modules/servers/swarmz/lib/Helpers.php';

use WHMCS\Module\Addon\Swarmz\Settings;
use WHMCS\Module\Server\Swarmz\Helpers;

$failed = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$failed): void {
    if (!$ok) {
        $failed++;
    }
    printf("  %s %s%s\n", $ok ? '[ok]  ' : '[FAIL]', $label, $ok || $detail === '' ? '' : ' — ' . $detail);
};

echo "Settings page\n";

$current = [
    Settings::BUTTON_LABEL  => 'Open editor',
    Settings::CREDIT_TERM   => 'tokens',
    Settings::SUPPORT_URL   => 'https://help.example.com',
    Settings::METER_SECRET  => 'old-secret',
    Settings::CLIENT_THEME  => 'pulse',
    Settings::COLOR_SCHEME  => 'green',
    Settings::ACCENT_COLOR  => '#7c3aed',
    Settings::CHECKOUT_FLOW => 'standard',
];
$good = [
    'label' => 'Build my site', 'term' => 'build credits', 'support' => 'https://example.com/help',
    'theme' => 'carbon', 'scheme' => 'blue', 'hex' => '0EA5E9', 'flow' => 'lagom', 'meter_secret' => '',
];
$r = Settings::cleanGeneral($good, $current, true);
$v = $r['values'];
$check('valid input is saved as typed, with no notes', $r['notes'] === [] && $v[Settings::BUTTON_LABEL] === 'Build my site'
    && $v[Settings::CREDIT_TERM] === 'build credits' && $v[Settings::SUPPORT_URL] === 'https://example.com/help'
    && $v[Settings::CLIENT_THEME] === 'carbon' && $v[Settings::COLOR_SCHEME] === 'blue' && $v[Settings::CHECKOUT_FLOW] === 'lagom', json_encode($r));
$check('a colour code without # is stored with it, lower case', $v[Settings::ACCENT_COLOR] === '#0ea5e9', $v[Settings::ACCENT_COLOR]);
$check('an empty meter secret field keeps the saved secret', $v[Settings::METER_SECRET] === 'old-secret');
$check('every setting key comes back (nothing left unsaved)', count($v) === 8);

$r = Settings::cleanGeneral(['hex' => '#12345G<'] + $good, $current, true);
$check('an invalid accent colour keeps the saved colour', $r['values'][Settings::ACCENT_COLOR] === '#7c3aed');
$check('…says so next to the field, escaped', isset($r['notes']['hex']) && strpos($r['notes']['hex'], '#7c3aed') !== false
    && strpos($r['notes']['hex'], '&lt;') !== false && strpos($r['notes']['hex'], '<') === false, $r['notes']['hex'] ?? '');
$r = Settings::cleanGeneral(['hex' => 'blue'] + $good, [Settings::ACCENT_COLOR => ''] + $current, true);
$check('an invalid colour with none saved stays empty and says the dot is used', $r['values'][Settings::ACCENT_COLOR] === '' && strpos($r['notes']['hex'], 'dot') !== false);
$r = Settings::cleanGeneral(['hex' => ''] + $good, $current, true);
$check('an empty colour field clears the colour on purpose, with no note', $r['values'][Settings::ACCENT_COLOR] === '' && !isset($r['notes']['hex']));

$r = Settings::cleanGeneral(['support' => 'javascript:alert(1)'] + $good, $current, true);
$check('a support link that is not http(s) keeps the saved one', $r['values'][Settings::SUPPORT_URL] === 'https://help.example.com' && isset($r['notes']['support']));
$r = Settings::cleanGeneral(['support' => 'www.example.com'] + $good, [Settings::SUPPORT_URL => ''] + $current, true);
$check('…or stays empty when none was saved', $r['values'][Settings::SUPPORT_URL] === '' && strpos($r['notes']['support'], 'No link') !== false);
$r = Settings::cleanGeneral(['support' => ''] + $good, $current, true);
$check('an empty support link removes it, with no note', $r['values'][Settings::SUPPORT_URL] === '' && !isset($r['notes']['support']));

$r = Settings::cleanGeneral(['label' => str_repeat('x', 60), 'term' => "two\nlines"] + $good, $current, true);
$check('a long button label is shortened to 40 and says so', strlen($r['values'][Settings::BUTTON_LABEL]) === 40 && isset($r['notes']['label']));
$check('line breaks in the credit name become spaces', $r['values'][Settings::CREDIT_TERM] === 'two lines');
$r = Settings::cleanGeneral(['label' => '', 'term' => ''] + $good, $current, true);
$check('empty label and credit name are saved empty (the defaults apply)', $r['values'][Settings::BUTTON_LABEL] === '' && $r['values'][Settings::CREDIT_TERM] === '');

$r = Settings::cleanGeneral(['theme' => 'neon', 'scheme' => 'gold', 'flow' => 'paypal'] + $good, $current, true);
$check('unknown layout, colour and checkout keep what was saved, each with a note', $r['values'][Settings::CLIENT_THEME] === 'pulse'
    && $r['values'][Settings::COLOR_SCHEME] === 'green' && $r['values'][Settings::CHECKOUT_FLOW] === 'standard'
    && isset($r['notes']['theme'], $r['notes']['scheme'], $r['notes']['flow']));
$r = Settings::cleanGeneral(['theme' => '', 'scheme' => '', 'flow' => ''] + $good, [], true);
$check('nothing saved and nothing posted gives the defaults', $r['values'][Settings::CLIENT_THEME] === 'classic'
    && $r['values'][Settings::COLOR_SCHEME] === 'theme' && $r['values'][Settings::CHECKOUT_FLOW] === 'invoice');

$r = Settings::cleanGeneral(['meter_secret' => 'new-secret-1'] + $good, $current, true);
$check('a typed meter secret replaces the saved one', $r['values'][Settings::METER_SECRET] === 'new-secret-1' && !isset($r['notes']['meter_secret']));
$r = Settings::cleanGeneral(['meter_secret' => 'has space'] + $good, $current, true);
$check('a secret with a space is refused and the saved one kept', $r['values'][Settings::METER_SECRET] === 'old-secret' && isset($r['notes']['meter_secret']));
$r = Settings::cleanGeneral(['meter_secret' => 'ignored', 'meter_secret_clear' => '1'] + $good, $current, true);
$check('"Remove the saved secret" clears it and says so', $r['values'][Settings::METER_SECRET] === '' && isset($r['notes']['meter_secret']));
$r = Settings::cleanGeneral(['label' => ['array'], 'term' => null] + $good, $current, true);
$check('non-text input is treated as empty', $r['values'][Settings::BUTTON_LABEL] === '' && $r['values'][Settings::CREDIT_TERM] === '');

$r = Settings::cleanGeneral(['support' => 'not a link'] + $good, [Settings::SUPPORT_URL => 'javascript:alert(1)'] + $current, true);
$check('a refused new link does not keep an old value that is not a web address either', $r['values'][Settings::SUPPORT_URL] === '' && strpos($r['notes']['support'], 'No link') !== false, json_encode($r['values']));
$r = Settings::cleanGeneral(['support' => 'not a link'] + $good, [Settings::SUPPORT_URL => 'https://old.example.com/help'] + $current, true);
$check('…while an old web address is kept', $r['values'][Settings::SUPPORT_URL] === 'https://old.example.com/help');

echo "\nSettings page, admin without the Configure Addon Modules permission\n";

$try = ['label' => 'Changed', 'term' => 'changed', 'support' => 'https://changed.example.com', 'meter_secret' => 'changed-secret',
    'theme' => 'carbon', 'scheme' => 'blue', 'hex' => '#0ea5e9', 'flow' => 'lagom'] + $good;
$r = Settings::cleanGeneral($try, $current, false);
$v = $r['values'];
$check('label, credit name, support link and meter secret are left out of what is saved',
    !array_key_exists(Settings::BUTTON_LABEL, $v) && !array_key_exists(Settings::CREDIT_TERM, $v)
    && !array_key_exists(Settings::SUPPORT_URL, $v) && !array_key_exists(Settings::METER_SECRET, $v), json_encode($v));
$check('…while layout, colour, accent and checkout are saved', $v[Settings::CLIENT_THEME] === 'carbon' && $v[Settings::COLOR_SCHEME] === 'blue'
    && $v[Settings::ACCENT_COLOR] === '#0ea5e9' && $v[Settings::CHECKOUT_FLOW] === 'lagom' && count($v) === 4, json_encode($v));
$check('…and the save note says who can change them', strpos($r['notes']['locked'] ?? '', 'Configure Addon Modules') !== false);
$r = Settings::cleanGeneral(['meter_secret_clear' => '1'] + $good, $current, false);
$check('removing the secret is ignored too, with the note', !array_key_exists(Settings::METER_SECRET, $r['values']) && isset($r['notes']['locked']));
$r = Settings::cleanGeneral(['label' => '', 'term' => '', 'support' => ''] + $good, $current, false);
$check('a save with only look settings (the fields are disabled) gives no such note', !isset($r['notes']['locked']) && count($r['values']) === 4);
$r = Settings::cleanGeneral($try, $current);
$check('without an answer about the permission, the four are not saved', !array_key_exists(Settings::SUPPORT_URL, $r['values']) && !array_key_exists(Settings::METER_SECRET, $r['values']));

echo "\nSupport link shown to customers\n";

$check('a web address is shown', Helpers::webLink(' https://help.example.com/a?b=1 ') === 'https://help.example.com/a?b=1');
$check('an http address is shown', Helpers::webLink('http://help.example.com') === 'http://help.example.com');
foreach (['javascript:alert(1)', 'www.example.com', '/help', 'ftp://example.com', 'https://exa mple.com', 'https://example.com/"x', ''] as $bad) {
    $check('not shown: ' . ($bad === '' ? '(empty)' : $bad), Helpers::webLink($bad) === '');
}

echo "\nSign-up without checkout\n";

$products = [
    1 => ['name' => 'Free', 'free' => true],
    2 => ['name' => 'Starter <paid>', 'free' => false],
    3 => ['name' => 'Pro', 'free' => false],
];
$cur = [Settings::EXPRESS_TOS => 'https://example.com/terms', Settings::EXPRESS_MIN_PASSWORD => '10'];

$r = Settings::cleanExpress(['enabled' => '1', 'tos_url' => 'https://example.com/tos', 'min_password' => '12', 'pids' => ['1']], $products, $cur);
$check('valid input is saved as typed, with no notes', $r['notes'] === [] && $r['values'] === [
    Settings::EXPRESS_ON => 'on', Settings::EXPRESS_TOS => 'https://example.com/tos',
    Settings::EXPRESS_MIN_PASSWORD => '12', Settings::EXPRESS_PRODUCTS => '1',
], json_encode($r));

foreach ([['0', '6'], ['5', '6'], ['999', '64'], ['65', '64']] as $case) {
    $r = Settings::cleanExpress(['min_password' => $case[0]], $products, $cur);
    $check('password floor ' . $case[0] . ' is saved as ' . $case[1] . ' and says so',
        $r['values'][Settings::EXPRESS_MIN_PASSWORD] === $case[1] && strpos($r['notes']['min_password'] ?? '', 'You typed ' . (int) $case[0]) === 0,
        json_encode($r));
}
$r = Settings::cleanExpress(['min_password' => 'eight<'], $products, $cur);
$check('a password floor that is not a number keeps the saved one, escaped note', $r['values'][Settings::EXPRESS_MIN_PASSWORD] === '10'
    && strpos($r['notes']['min_password'], 'eight&lt;') !== false);
$r = Settings::cleanExpress(['min_password' => ''], $products, []);
$check('an empty password floor with none saved stays at 8, no note', $r['values'][Settings::EXPRESS_MIN_PASSWORD] === '8' && !isset($r['notes']['min_password']));
$r = Settings::cleanExpress(['min_password' => '7.5'], $products, $cur);
$check('a decimal password floor is refused', $r['values'][Settings::EXPRESS_MIN_PASSWORD] === '10' && isset($r['notes']['min_password']));

$r = Settings::cleanExpress(['tos_url' => 'ftp://example.com/terms'], $products, $cur);
$check('a terms link that is not http(s) keeps the saved one and says so', $r['values'][Settings::EXPRESS_TOS] === 'https://example.com/terms'
    && strpos($r['notes']['tos_url'], 'kept') !== false);
$r = Settings::cleanExpress(['tos_url' => 'terms.html'], $products, []);
$check('…and with none saved, says visitors are not asked to agree', $r['values'][Settings::EXPRESS_TOS] === ''
    && strpos($r['notes']['tos_url'], 'not asked') !== false);
$r = Settings::cleanExpress(['tos_url' => ''], $products, $cur);
$check('an empty terms link removes it, no note', $r['values'][Settings::EXPRESS_TOS] === '' && !isset($r['notes']['tos_url']));

$r = Settings::cleanExpress(['pids' => ['1', '2', '3', 'x', '99']], $products, $cur);
$check('ticked priced plans are left out', $r['values'][Settings::EXPRESS_PRODUCTS] === '1');
$check('…and named in the note, escaped', strpos($r['notes']['pids'], 'Starter &lt;paid&gt;') !== false && strpos($r['notes']['pids'], 'Pro') !== false
    && strpos($r['notes']['pids'], '<paid>') === false, $r['notes']['pids'] ?? '');
$r = Settings::cleanExpress(['pids' => []], $products, $cur);
$check('nothing ticked saves an empty choice', $r['values'][Settings::EXPRESS_PRODUCTS] === '' && $r['values'][Settings::EXPRESS_ON] === 'off');
$r = Settings::cleanExpress(['pids' => ['1']], [], $cur);
$check('with no products the saved choice is left alone', !array_key_exists(Settings::EXPRESS_PRODUCTS, $r['values']));

echo "\n";
if ($failed > 0) {
    echo "FAILED: $failed check(s).\n";
    exit(1);
}
echo "All checks passed.\n";
exit(0);
