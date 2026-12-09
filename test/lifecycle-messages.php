<?php
/**
 * Swarmz WHMCS module — module command error message test.
 *
 * Helpers::lifecycleError() turns a failed Create, Suspend, Unsuspend,
 * Terminate or Change Package into the sentence WHMCS shows the admin.
 * Checks that:
 *   - an ended workspace, a missing workspace, a refused API key, too many
 *     requests and a platform outage each get a plain sentence that names
 *     the action;
 *   - other answers fall back to the existing "Swarmz: code: reason" text;
 *   - the API key never appears in the message.
 *
 * No WHMCS install needed.
 *
 * Usage:  php test/lifecycle-messages.php
 */

declare(strict_types=1);

if (!defined('WHMCS')) {
    define('WHMCS', true);
}

$root = realpath(__DIR__ . '/../modules/servers/swarmz');
require_once $root . '/lib/Exceptions.php';
require_once $root . '/lib/Api.php';
require_once $root . '/lib/Helpers.php';

use WHMCS\Module\Server\Swarmz\Helpers;
use WHMCS\Module\Server\Swarmz\SwarmzApiException;
use WHMCS\Module\Server\Swarmz\SwarmzConfigException;
use WHMCS\Module\Server\Swarmz\SwarmzTransportException;

$failed = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$failed): void {
    if (!$ok) {
        $failed++;
    }
    printf("  %s %s%s\n", $ok ? '[ok]  ' : '[FAIL]', $label, $ok || $detail === '' ? '' : ' — ' . $detail);
};

$key = 'sk_live_' . str_repeat('9f8e7d6c', 6);
$masked = substr($key, 0, 12) . str_repeat('*', strlen($key) - 12);

echo "Module command messages\n";

$m = Helpers::lifecycleError('SuspendAccount', new SwarmzApiException('terminated: workspace was terminated', 410, 'terminated'), $masked);
$check('suspend on an ended workspace says it was already ended', stripos($m, 'already ended') !== false && stripos($m, 'suspended') !== false, $m);
$m = Helpers::lifecycleError('UnsuspendAccount', new SwarmzApiException('gone', 410, ''), $masked);
$check('HTTP 410 alone also reads as ended', stripos($m, 'already ended') !== false && stripos($m, 'unsuspended') !== false, $m);
$m = Helpers::lifecycleError('TerminateAccount', new SwarmzApiException('tenant_not_found: no such tenant', 404, 'tenant_not_found'), $masked);
$check('no workspace yet tells the admin to run Create', stripos($m, 'no workspace yet') !== false && strpos($m, 'Create') !== false, $m);
$m = Helpers::lifecycleError('ChangePackage', new SwarmzApiException('unauthorized: bad key ' . $key, 401, 'unauthorized'), $masked);
$check('a refused key says where to check it', stripos($m, 'API key was rejected') !== false && strpos($m, 'Configure') !== false, $m);
$check('…and never contains the key', strpos($m, $key) === false && strpos($m, substr($key, 8, 16)) === false);
$m = Helpers::lifecycleError('SuspendAccount', new SwarmzApiException('forbidden', 403, 'forbidden'), $masked);
$check('403 reads as a refused key too', stripos($m, 'API key was rejected') !== false, $m);
$m = Helpers::lifecycleError('CreateAccount', new SwarmzApiException('rate_limited: slow down', 429, 'rate_limited'), $masked);
$check('too many requests says to wait a minute', stripos($m, 'too many requests') !== false && stripos($m, 'minute') !== false && stripos($m, 'set up') !== false, $m);
$m = Helpers::lifecycleError('CreateAccount', new SwarmzApiException('internal: boom', 503, 'internal'), $masked);
$check('a platform outage says to try again later', stripos($m, 'try again') !== false && strpos($m, '503') !== false, $m);
$m = Helpers::lifecycleError('CreateAccount', new SwarmzTransportException('Network error talking to swarmz API: timeout (errno 28)', 0), $masked);
$check('an unreachable platform says so', stripos($m, 'could not be reached') !== false, $m);
$m = Helpers::lifecycleError('CreateAccount', new SwarmzApiException('invalid_plan: unknown plan', 422, 'invalid_plan'), $masked);
$check('an unknown plan points to Module Settings', stripos($m, 'Module Settings') !== false, $m);
$m = Helpers::lifecycleError('CreateAccount', new SwarmzApiException('quota_exceeded: no seats left', 402, 'quota_exceeded'), $masked);
$check('other answers keep the existing code: reason text', strpos($m, 'quota_exceeded: no seats left') !== false, $m);
$m = Helpers::lifecycleError('CreateAccount', new SwarmzConfigException('Swarmz API key is missing.'), null);
$check('a configuration problem keeps its own message', stripos($m, 'API key is missing') !== false, $m);
$m = Helpers::lifecycleError('CreateAccount', new \RuntimeException('Something with ' . $key), $masked);
$check('an unexpected error never shows the key', strpos($m, $key) === false, $m);

echo "\n";
if ($failed > 0) {
    echo "FAILED: $failed check(s).\n";
    exit(1);
}
echo "All checks passed.\n";
exit(0);
