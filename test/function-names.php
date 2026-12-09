<?php
/**
 * The addon and the provisioning module are both called "swarmz", and WHMCS
 * can load both of their files in one request (an order placed from the
 * addon's client-area page is provisioned right there). PHP function names
 * ignore case, so a name declared outright in two of these files stops that
 * request. This test reads the four files and checks that:
 *
 *   - no function is declared outright (at the top level) in two of them;
 *   - the one name WHMCS asks both modules for, swarmz_clientarea, is
 *     declared through the same guarded block in both main files, and each
 *     file has its own implementation behind it.
 *
 *   php test/function-names.php
 */
$root = dirname(__DIR__) . '/modules';
$files = [
    'addons/swarmz/swarmz.php',
    'addons/swarmz/hooks.php',
    'servers/swarmz/swarmz.php',
    'servers/swarmz/hooks.php',
];

$failed = 0;
$check = function (string $label, bool $ok, string $detail = '') use (&$failed) {
    echo str_pad("[$label]", 62, ' '), $ok ? "OK\n" : ('FAIL ' . $detail . "\n");
    if (!$ok) {
        $failed++;
    }
};

/** Functions declared at the top level of a file: lower-cased name => name as written. */
$topLevel = function (string $code): array {
    $out = [];
    $depth = 0;
    $tokens = token_get_all($code);
    $n = count($tokens);
    for ($i = 0; $i < $n; $i++) {
        $t = $tokens[$i];
        if ($t === '{') {
            $depth++;
        } elseif ($t === '}') {
            $depth--;
        } elseif (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
            $depth++;
        } elseif (is_array($t) && $t[0] === T_FUNCTION && $depth === 0) {
            for ($j = $i + 1; $j < $n; $j++) {
                if (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
                    $out[strtolower($tokens[$j][1])] = $tokens[$j][1];
                    break;
                }
                if ($tokens[$j] === '(') {
                    break; // a closure
                }
            }
        }
    }
    return $out;
};

$declared = [];
$source = [];
foreach ($files as $f) {
    $source[$f] = (string) file_get_contents($root . '/' . $f);
    $declared[$f] = $topLevel($source[$f]);
    $check('reads ' . $f, count($declared[$f]) > 0);
}
for ($a = 0; $a < count($files); $a++) {
    for ($b = $a + 1; $b < count($files); $b++) {
        $both = array_intersect_key($declared[$files[$a]], $declared[$files[$b]]);
        $check($files[$a] . ' / ' . $files[$b], empty($both), 'declared in both: ' . implode(', ', $both));
    }
}

// The shared name: one guarded block, the same text in both main files.
$block = function (string $code): string {
    $start = strpos($code, "if (!function_exists('swarmz_clientarea')) {");
    if ($start === false) {
        return '';
    }
    $end = strpos($code, "\n}\n", $start);
    return $end === false ? '' : str_replace("\r\n", "\n", substr($code, $start, $end - $start + 3));
};
$inAddon = $block($source['addons/swarmz/swarmz.php']);
$inServer = $block($source['servers/swarmz/swarmz.php']);
$check('shared name is guarded in the addon', $inAddon !== '');
$check('shared name is guarded in the provisioning module', $inServer !== '');
$check('the guarded block is the same in both', $inAddon !== '' && $inAddon === $inServer);
$check('the addon has its implementation', isset($declared['addons/swarmz/swarmz.php']['_swarmz_addon_clientarea']));
$check('the provisioning module has its implementation', isset($declared['servers/swarmz/swarmz.php']['_swarmz_server_clientarea']));
$check('neither declares the shared name outright', !isset($declared['addons/swarmz/swarmz.php']['swarmz_clientarea'])
    && !isset($declared['servers/swarmz/swarmz.php']['swarmz_clientarea']));

// The block itself, run here with stand-ins for the two implementations.
function _swarmz_server_clientArea(array $params)
{
    return ['from' => 'server', 'serviceid' => $params['serviceid'] ?? null];
}
function _swarmz_addon_clientArea($vars)
{
    return ['from' => 'addon'];
}
eval($inAddon);
$check('a provisioning call reaches the provisioning module', function_exists('swarmz_ClientArea')
    && (swarmz_ClientArea(['serviceid' => 7])['from'] ?? '') === 'server');
$check('an addon call reaches the addon', (swarmz_clientarea(['modulelink' => 'index.php?m=swarmz'])['from'] ?? '') === 'addon');
$check('a call with no array is an addon call', (swarmz_clientarea(null)['from'] ?? '') === 'addon');

echo "\n";
if ($failed > 0) {
    echo "FAILED: $failed check(s).\n";
    exit(1);
}
echo "All checks passed.\n";
exit(0);
