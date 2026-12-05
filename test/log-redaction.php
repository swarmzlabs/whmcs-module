<?php
/**
 * Swarmz WHMCS module — API key handling unit test.
 *
 * Proves three things the platform key depends on:
 *
 *   1. Module Log redaction masks the FULL key, not just its "sk_live_"
 *      prefix. WHMCS's logModuleCall does a plain substring replace of every
 *      string in its mask list, so a list holding only the prefix leaves the
 *      secret itself readable in tblmodulelog.
 *   2. The WHMCS $params bag (which carries the key in `serverpassword`) is
 *      reduced to a safe allowlist before it is logged.
 *   3. The key only ever goes to an https base URL (http is allowed for a
 *      local development host only), and a bare server hostname is https even
 *      when the server's "Secure" checkbox is off.
 *
 * No WHMCS install needed: the WHMCS constant and logModuleCall are stubbed
 * (the stub applies the same substring replace WHMCS does).
 *
 * Usage:  php test/log-redaction.php
 */

declare(strict_types=1);

if (!defined('WHMCS')) {
    define('WHMCS', true);
}

$GLOBALS['__logged'] = [];

/** Stand-in for WHMCS logModuleCall: masks every $replaceVars string, like core does. */
function logModuleCall($module, $action, $request, $response, $processedResponse = '', $replaceVars = [])
{
    $mask = static function ($v) use ($replaceVars) {
        return str_replace($replaceVars, '*', print_r($v, true));
    };
    $GLOBALS['__logged'][] = $mask($request) . "\n" . $mask($response);
}

$root = realpath(__DIR__ . '/../modules/servers/swarmz');
require_once $root . '/lib/Exceptions.php';
require_once $root . '/lib/Api.php';
require_once $root . '/lib/Helpers.php';

use WHMCS\Module\Server\Swarmz\Api;
use WHMCS\Module\Server\Swarmz\Helpers;
use WHMCS\Module\Server\Swarmz\SwarmzConfigException;

$failed = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$failed): void {
    if (!$ok) {
        $failed++;
    }
    printf("  %s %s%s\n", $ok ? '[ok]  ' : '[FAIL]', $label, $ok || $detail === '' ? '' : ' — ' . $detail);
};

$secret = 'sk_live_' . str_repeat('a1b2c3d4', 6);
$cronSecret = 'cron-secret-value-0123456789';

echo "--- log redaction ---\n";
new Api($secret, 'https://api.example.invalid');
Api::registerSecret($cronSecret);

Helpers::moduleLog('Test', ['note' => "Authorization: Bearer $secret", 'key' => $secret], ['echo' => $secret, 'cron' => $cronSecret]);
$line = $GLOBALS['__logged'][0] ?? '';
$check('full key never reaches the log', strpos($line, 'a1b2c3d4') === false, $line);
$check('cron secret never reaches the log', strpos($line, 'cron-secret-value') === false, $line);

$check('redactions() lists the key before the prefix',
    array_search($secret, Api::redactions(), true) < array_search('sk_live_', Api::redactions(), true));

echo "\n--- \$params allowlist ---\n";
$params = [
    'serviceid'      => 42,
    'userid'         => 7,
    'pid'            => 3,
    'serverpassword' => $secret,
    'password'       => 'service-password-xyz',
    'serveraccesshash' => 'hash-abc',
    'clientsdetails' => ['email' => 'customer@example.invalid'],
    'model'          => new stdClass(),
    'configoptions'  => ['plan' => 'pro_1', 'nested' => ['x' => 1]],
];
$safe = Helpers::paramsForLog($params);
$flat = json_encode($safe) ?: '';
$check('keeps the diagnostic ids', ($safe['serviceid'] ?? null) === 42 && ($safe['pid'] ?? null) === 3);
$check('keeps scalar config options', ($safe['configoptions']['plan'] ?? null) === 'pro_1' && !isset($safe['configoptions']['nested']));
$check('drops the API key', strpos($flat, 'a1b2c3d4') === false);
$check('drops the service password', strpos($flat, 'service-password-xyz') === false);
$check('drops client details', strpos($flat, 'customer@example.invalid') === false);
$check('drops the service model', !isset($safe['model']));

echo "\n--- https only ---\n";
foreach (['http://api.example.invalid', 'ftp://api.example.invalid', 'api.example.invalid', 'http://', ''] as $bad) {
    $threw = false;
    try {
        new Api($secret, $bad === '' ? 'http:///' : $bad);
    } catch (SwarmzConfigException $e) {
        $threw = true;
    }
    $check("refuses base URL '$bad'", $threw);
}
foreach (['https://api.example.invalid', 'HTTPS://API.EXAMPLE.INVALID/', 'http://localhost:54321', 'http://127.0.0.1:3000'] as $good) {
    $threw = false;
    try {
        new Api($secret, $good);
    } catch (SwarmzConfigException $e) {
        $threw = true;
    }
    $check("accepts base URL '$good'", !$threw);
}

echo "\n--- bare server hostname ---\n";
$check('secure checkbox on → https', Helpers::resolveBaseUrl(['serverhostname' => 'api.example.invalid', 'serversecure' => 'on']) === 'https://api.example.invalid');
$check('secure checkbox off → still https', Helpers::resolveBaseUrl(['serverhostname' => 'api.example.invalid', 'serversecure' => '']) === 'https://api.example.invalid');
$check('secure checkbox off + localhost → http', Helpers::resolveBaseUrl(['serverhostname' => 'localhost:54321', 'serversecure' => '']) === 'http://localhost:54321');

echo "\n";
if ($failed > 0) {
    echo "FAILED: $failed check(s).\n";
    exit(1);
}
echo "All checks passed.\n";
