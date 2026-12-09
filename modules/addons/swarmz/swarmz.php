<?php
/**
 * Swarmz Reseller Console — WHMCS Addon Module
 *
 * The activatable companion to the Swarmz *provisioning* (server) module.
 * Swarmz exposes reselling over its platform API; this console is where the
 * host fine-tunes and translates that for their brand — the host-side knobs we
 * deliberately keep OFF the Swarmz dashboard to keep it tidy — and where the
 * host sees, in one place, which customer is on which plan and the live
 * credit + cloud usage (their wholesale cost) per customer.
 *
 * Lives under modules/addons/swarmz/ and is activated via
 * Setup → Addon Modules. It reuses the provisioning module's tested API client
 * (modules/servers/swarmz/lib) so there is a single source of truth for the
 * HTTP contract.
 *
 * All functions are prefixed `swarmz_` per WHMCS convention. None of these
 * names collide with the server module's hooks (which are CreateAccount,
 * SuspendAccount, … — never config/activate/output), so the two modules can
 * share the `swarmz` name safely.
 *
 * @copyright Swarmz Labs Ltd.
 * @license MIT
 * @link https://swarmz.net
 */

use WHMCS\Module\Addon\Swarmz\Console;
use WHMCS\Module\Addon\Swarmz\CreditPacks;
use WHMCS\Module\Addon\Swarmz\ExistingCustomer;
use WHMCS\Module\Addon\Swarmz\PromptBox;

if (!defined('WHMCS')) {
    die('You cannot access this file directly.');
}

require_once __DIR__ . '/lib/Console.php';
require_once __DIR__ . '/lib/CreditPacks.php';
require_once __DIR__ . '/lib/PromptBox.php';
require_once __DIR__ . '/lib/ExistingCustomer.php';
require_once __DIR__ . '/lib/Updater.php';

/**
 * Addon configuration + the host-side settings page.
 *
 * Field array keys double as the storage key (tbladdonmodules.setting) and the
 * key under which the saved value is exposed in $vars — so they are kept equal
 * to their FriendlyName, matching the WHMCS sample convention.
 *
 * @return array
 */
function swarmz_config()
{
    return [
        'name'        => 'Swarmz Reseller Console',
        'description' => 'Resell Swarmz AI workspaces from WHMCS: see which customer is on which plan and their live credit + cloud usage (your wholesale cost), and configure the host-side presentation that is kept off the Swarmz dashboard. Pairs with the Swarmz provisioning (server) module.',
        'author'      => 'Swarmz Labs',
        'language'    => 'english',
        'version'     => '1.28.0',
        'fields'      => [
            'API Base URL' => [
                'FriendlyName' => 'API Base URL',
                'Type'         => 'text',
                'Size'         => '40',
                'Default'      => 'https://api.swarmz.net',
                'Description'  => 'Swarmz platform API base. Leave as default unless Swarmz gave you a private endpoint.',
            ],
            'API Key' => [
                'FriendlyName' => 'API Key',
                'Type'         => 'password',
                'Size'         => '50',
                'Description'  => 'Your <code>sk_live_…</code> platform key. Set it here once — the provisioning (server) module automatically reuses it whenever its own Password field is left blank.',
            ],
            'Editor Button Label' => [
                'FriendlyName' => 'Editor Button Label',
                'Type'         => 'text',
                'Size'         => '30',
                'Default'      => 'Open AI Editor',
                'Description'  => 'Label on the SSO button shown to your customers (e.g. "Open Studio", "Launch Builder").',
            ],
            'Credit Term' => [
                'FriendlyName' => 'Credit Term',
                'Type'         => 'text',
                'Size'         => '20',
                'Default'      => 'credits',
                'Description'  => 'What to call credits in the client area (e.g. "AI actions", "tokens"). Purely cosmetic.',
            ],
            'Support URL' => [
                'FriendlyName' => 'Support URL',
                'Type'         => 'text',
                'Size'         => '40',
                'Description'  => 'Optional. A support/help link shown to customers in the client-area panel.',
            ],
            'Meter Cron Secret' => [
                'FriendlyName' => 'Meter Cron Secret',
                'Type'         => 'password',
                'Size'         => '50',
                'Description'  => 'Optional &amp; advanced. If Swarmz gave you a meter-cron secret, the daily WHMCS cron will also nudge Swarmz\'s usage-metering job with it. Leave blank unless instructed — Swarmz normally runs this job itself, and it is NOT authenticated by your API key.',
            ],
        ],
    ];
}

/**
 * Activation. Creates the module's own tables (prompt-box intents + express
 * attempts, credit-pack mappings, editor launches + existing-customer
 * routing diagnostics, renewal anchors); everything else reads live from
 * WHMCS + the Swarmz API on each page load.
 *
 * @return array{status:string, description:string}
 */
function swarmz_activate()
{
    PromptBox::ensureSchema();
    CreditPacks::ensureSchema();
    ExistingCustomer::ensureSchema();
    _swarmz_addon_ensureCycleSchema();
    _swarmz_addon_registerBillingPortal();
    return [
        'status'      => 'success',
        'description' => 'Swarmz Reseller Console activated. Set your API Key in this module\'s settings (if not already), then open it from the sidebar to view customer plans and live usage — and grab your embeddable Prompt Box from the toolbar.',
    ];
}

/**
 * Version upgrade. Ensures the prompt-box schema exists for installs that
 * activated on an older version (activate() only runs once).
 *
 * @param array $vars
 */
function swarmz_upgrade($vars)
{
    PromptBox::ensureSchema();
    CreditPacks::ensureSchema();
    ExistingCustomer::ensureSchema();
    _swarmz_addon_ensureCycleSchema();
    _swarmz_addon_registerBillingPortal();
    // Remove working folders an earlier in-admin update left beside the module.
    try {
        \WHMCS\Module\Addon\Swarmz\Updater::sweepWorkingDirs();
    } catch (\Throwable $e) {
        // the console repeats this on its next load
    }
}

/**
 * Create the renewal-anchor table (v1.27.0, lib/CycleSync.php in the server
 * module) on activation and on every version upgrade. Additive and
 * idempotent; the daily cron also creates it lazily on first write, so a
 * missed upgrade hook costs nothing.
 */
function _swarmz_addon_ensureCycleSchema(): void
{
    try {
        $lib = __DIR__ . '/../../servers/swarmz/lib';
        if (!is_file($lib . '/CycleSync.php')) {
            return;
        }
        require_once $lib . '/Exceptions.php';
        require_once $lib . '/Api.php';
        require_once $lib . '/Helpers.php';
        require_once $lib . '/CycleSync.php';
        \WHMCS\Module\Server\Swarmz\CycleSync::ensureSchema();
    } catch (\Throwable $e) {
        // Created lazily by the first daily pass instead.
    }
}

/**
 * Register this install's billing portal with the platform immediately
 * (v1.24.0) — the WHMCS URL behind the editor's upgrade deep links. Runs on
 * activation and on every version upgrade so an updated host lights the links
 * up at once rather than after the next daily cron / customer login.
 * Best-effort: no key yet, an unreachable API, or a non-https SystemURL all
 * silently defer to the routine calls that also carry the portal.
 */
function _swarmz_addon_registerBillingPortal(): void
{
    try {
        $lib = __DIR__ . '/../../servers/swarmz/lib';
        if (!is_file($lib . '/Api.php')) {
            return;
        }
        require_once $lib . '/Exceptions.php';
        require_once $lib . '/Api.php';
        require_once $lib . '/Helpers.php';
        $api = \WHMCS\Module\Server\Swarmz\Helpers::makeApiClient([]);
        $api->registerBillingPortal();
    } catch (\Throwable $e) {
        // Deferred to the daily cron / next SSO / next console view.
    }
}

/**
 * Deactivation. Nothing to tear down (no tables created).
 *
 * @return array{status:string, description:string}
 */
function swarmz_deactivate()
{
    return [
        'status'      => 'success',
        'description' => 'Swarmz Reseller Console deactivated. No customer data or settings were removed.',
    ];
}

/**
 * Admin area output — the reseller dashboard.
 *
 * @param array $vars
 * @return void  (echoes HTML, per WHMCS convention)
 */
function swarmz_output($vars)
{
    $console = new Console($vars);
    echo $console->render();
}

/*
 * One name, two modules. WHMCS calls the provisioning module's client-area
 * output swarmz_ClientArea() and the Reseller Console addon's client-area
 * page swarmz_clientarea(); PHP function names ignore case, so that is one
 * function. Whichever of the two files loads first defines it, and it hands
 * each call to the module it is meant for: a provisioning call carries the
 * service ("serviceid"), an addon call does not. Keep this block identical
 * in modules/servers/swarmz/swarmz.php and modules/addons/swarmz/swarmz.php.
 */
if (!function_exists('swarmz_clientarea')) {
    function swarmz_clientarea($vars)
    {
        $vars = is_array($vars) ? $vars : [];
        $server = function_exists('_swarmz_server_clientArea');
        $addon = function_exists('_swarmz_addon_clientArea');
        if ($server && (!$addon || isset($vars['serviceid']))) {
            return _swarmz_server_clientArea($vars);
        }
        return $addon ? _swarmz_addon_clientArea($vars) : [];
    }
}

/**
 * Client-area output (v1.26.0) — the workspace chooser at
 * index.php?m=swarmz&a=choose (WHMCS reaches it as swarmz_clientarea(),
 * above). Reached when a signed-in customer arrives
 * with a storefront prompt (ExistingCustomer::resolve() redirects here).
 * Shows the prompt and the customer's usable workspaces with one "Build it
 * here" each, plus "Start a new workspace" — both POST with the WHMCS
 * client-area form token. Nothing is built or ordered before that click.
 *
 * Unbranded: every string comes from lang/<language>.php (English base).
 * Never throws into the page: a failure renders the list with a message.
 *
 * @param array $vars
 * @return array
 */
function _swarmz_addon_clientArea($vars)
{
    $clientId = isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : 0;
    $token = isset($_SESSION[PromptBox::SESSION_KEY]) ? (string) $_SESSION[PromptBox::SESSION_KEY] : '';
    if ($token !== '' && !preg_match('/^[a-f0-9]{32}$/', $token)) {
        $token = '';
    }

    // Strings: the English base overlaid with WHMCS's pick for the client's
    // language ($vars['_lang']), so a missing translation shows English.
    $L = [];
    try {
        $_ADDONLANG = [];
        include __DIR__ . '/lang/english.php';
        $L = $_ADDONLANG;
    } catch (\Throwable $e) {
        $L = [];
    }
    if (isset($vars['_lang']) && is_array($vars['_lang'])) {
        $L = array_merge($L, $vars['_lang']);
    }

    $chooserUrl = ExistingCustomer::chooserUrl();
    $errorMessage = '';
    // Each form posts a mark of the prompt its page showed. A click acts
    // only on that prompt: if the session carries another one by then, the
    // page is shown again with it.
    $promptMark = $token !== '' ? substr(hash('sha256', 'swz-choose|' . $token), 0, 32) : '';

    // ---- Actions (POST + the client area's own CSRF token: the template
    // posts WHMCS's {$token}, exactly as stock client-area forms do) ----
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['swz_ec_action']) && $clientId > 0) {
        try {
            // No token check available means no action, never an unchecked one.
            if (!function_exists('check_token')) {
                throw new \RuntimeException('form token check unavailable');
            }
            if (check_token() === false) {
                throw new \RuntimeException('form token refused');
            }
            $act = (string) $_POST['swz_ec_action'];
            $r = ['action' => 'none'];
            $postedMark = isset($_POST['swz_ec_prompt']) ? (string) $_POST['swz_ec_prompt'] : '';
            if (!hash_equals($promptMark, $postedMark)) {
                $act = '';
                $errorMessage = (string) ($L['choose_changed'] ?? 'The prompt on this page has changed. Please check it and click again.');
            } elseif ($act === 'auto' && $token !== '') {
                // The first row: the workspace on that row, opened first.
                $r = ExistingCustomer::confirm($clientId, $token, [], (int) ($_POST['serviceid'] ?? 0));
            } elseif ($act === 'open' || $act === 'auto') {
                $r = ExistingCustomer::launchService($clientId, (int) ($_POST['serviceid'] ?? 0), $token);
            } elseif ($act === 'new') {
                $r = ExistingCustomer::startNew($clientId, $token);
            }
            if (($r['action'] ?? '') === 'redirect') {
                if (!empty($r['clear_token'])) {
                    unset($_SESSION[PromptBox::SESSION_KEY]);
                }
                ExistingCustomer::redirect((string) $r['url']);
            }
            if ($errorMessage === '') {
                $errorMessage = (string) ($L['choose_error'] ?? 'That workspace could not be opened just now.');
            }
        } catch (\Throwable $e) {
            $errorMessage = (string) ($L['choose_error'] ?? 'That workspace could not be opened just now.');
        }
    }

    // ---- Listing ----
    $workspaces = [];
    $promptText = '';
    // With a prompt pending and a deciding policy, the first row's button
    // goes through confirm() (that workspace first, the policy's next one if
    // the platform refuses it); with `ask`, every row is a plain pick.
    $autoFirst = false;
    try {
        $autoFirst = $token !== '' && class_exists('\\WHMCS\\Module\\Server\\Swarmz\\Helpers')
            && \WHMCS\Module\Server\Swarmz\Helpers::existingCustomerPolicy() !== 'ask';
    } catch (\Throwable $e) {
        $autoFirst = false;
    }
    try {
        // The list is for users of the account who may view its products.
        $mayList = !class_exists('\\WHMCS\\Module\\Server\\Swarmz\\Helpers')
            || \WHMCS\Module\Server\Swarmz\Helpers::sessionUserMay('products');
        if ($clientId > 0 && $mayList) {
            // Listed in the order of the host's "Existing Customer Workspace"
            // setting, so its pick is the first button.
            $list = ExistingCustomer::chooserList($clientId);
            $launches = class_exists('\\WHMCS\\Module\\Server\\Swarmz\\Helpers')
                ? \WHMCS\Module\Server\Swarmz\Helpers::lastLaunchMap(array_map(static function (array $s): int {
                    return (int) $s['id'];
                }, $list))
                : [];
            foreach ($list as $ws) {
                $ws['regdate'] = substr((string) $ws['regdate'], 0, 10);
                $ws['last_launch'] = isset($launches[(int) $ws['id']]) ? substr((string) $launches[(int) $ws['id']], 0, 10) : '';
                unset($ws['tenant_id']);
                $ws['is_first'] = empty($workspaces);
                $workspaces[] = $ws;
            }
        }
        if ($token !== '') {
            $intent = PromptBox::findIntent($token);
            if ($intent && empty($intent->used_at)) {
                // Shown in full: it is what the customer agrees to build.
                $promptText = trim((string) $intent->prompt);
            }
        }
    } catch (\Throwable $e) {
        // render whatever we have
    }

    $editorLabel = class_exists('\\WHMCS\\Module\\Server\\Swarmz\\Helpers')
        ? \WHMCS\Module\Server\Swarmz\Helpers::editorButtonLabel()
        : 'Open AI Editor';

    $title = (string) ($L['choose_title'] ?? 'Where should we build this?');
    return [
        'pagetitle'    => $title,
        'breadcrumb'   => ['index.php?m=swarmz&a=choose' => $title],
        'templatefile' => 'templates/choose',
        'requirelogin' => true,
        'forcessl'     => false,
        'vars'         => [
            'L'                 => $L,
            'workspaces'        => $workspaces,
            'promptText'        => $promptText,
        'promptMark'        => $promptMark,
        'swzFormToken'      => class_exists('\\WHMCS\\Module\\Server\\Swarmz\\Helpers')
                ? \WHMCS\Module\Server\Swarmz\Helpers::formToken()
                : '',
            'chooserUrl'        => $chooserUrl,
            'autoFirst'         => $autoFirst,
            'editorButtonLabel' => $editorLabel,
            'errorMessage'      => $errorMessage,
        ],
    ];
}
