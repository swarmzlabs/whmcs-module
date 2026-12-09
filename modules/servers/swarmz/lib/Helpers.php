<?php
/**
 * Swarmz WHMCS Module - Helpers
 *
 * Pure-function helpers: selected-plan resolution, named-plan fetch, external_ref
 * builder, custom-field readers/writers (auto-create the field on first use).
 *
 * @copyright Swarmz Labs Ltd.
 * @license MIT
 */

namespace WHMCS\Module\Server\Swarmz;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('You cannot access this file directly.');
}

require_once __DIR__ . '/Api.php';
require_once __DIR__ . '/Exceptions.php';

class Helpers
{
    /** Custom-field name used to store the swarmz tenant_id on the service. */
    const CUSTOM_FIELD_TENANT_ID = 'Swarmz Tenant ID';

    /** Custom-field name used to store the swarmz dashboard URL. */
    const CUSTOM_FIELD_DASHBOARD_URL = 'Swarmz Dashboard URL';

    /** Custom-field name used to cache the latest usage snapshot (JSON) for the client area. */
    const CUSTOM_FIELD_USAGE_CACHE = 'Swarmz Usage Cache';

    /** Default base URL used if the WHMCS server hostname is blank. */
    const DEFAULT_API_BASE_URL = 'https://api.swarmz.net';

    /** Companion addon module name — the Reseller Console — for host-side settings. */
    const ADDON_MODULE = 'swarmz';

    /**
     * Sentinel label for the "no plan selected" entry in the Plan dropdown.
     * Selecting it means no plan is chosen yet — provisioning is refused until a
     * real plan is picked.
     */
    const PLAN_NONE_LABEL = '— Select a plan —';

    /**
     * Build the WHMCS-side idempotency key passed to swarmz as `external_ref`.
     * Format: "whmcs:<serviceid>". A retried provision uses the same key.
     */
    public static function buildExternalRef($serviceId): string
    {
        return 'whmcs:' . (string) $serviceId;
    }

    /**
     * Resolve the billing-cycle anchor (ISO date, "YYYY-MM-DD") to pass as
     * `cycle_anchor` on CreateAccount / plan-refresh.
     *
     * The anchor marks the start of the new credit cycle. The only faithful
     * value is the service's real next-due-date (the date the just-paid/renewed
     * cycle runs to). Precedence:
     *   1. $params['nextduedate'] when WHMCS includes it in the module bag.
     *   2. tblhosting.nextduedate for the service.
     *   3. '' — NO anchor. We deliberately do NOT fall back to today(): a
     *      "today" anchor would either roll the cycle early or be silently
     *      discarded server-side (platform-create only accepts a future date
     *      ≤45d). Returning '' lets the caller omit `cycle_anchor` entirely,
     *      matching the daily cron's stricter "blank due date → skip, never
     *      today()" behaviour (hooks.php).
     *
     * WHMCS stores dates as "YYYY-MM-DD"; a "0000-00-00" sentinel (free / one-
     * time products) is treated as absent.
     *
     * @param array $params
     * @param int   $serviceId
     * @return string ISO date "YYYY-MM-DD", or '' when there is no real due date.
     */
    public static function resolveCycleAnchor(array $params, int $serviceId): string
    {
        $candidate = '';

        if (isset($params['nextduedate']) && is_string($params['nextduedate'])) {
            $candidate = trim($params['nextduedate']);
        }

        if (!self::isUsableDate($candidate) && $serviceId > 0) {
            try {
                $row = Capsule::table('tblhosting')->where('id', $serviceId)->first(['nextduedate']);
                if ($row && isset($row->nextduedate)) {
                    $candidate = trim((string) $row->nextduedate);
                }
            } catch (\Throwable $e) {
                $candidate = '';
            }
        }

        if (self::isUsableDate($candidate)) {
            // Normalise to a bare ISO date (strip any time component).
            return substr($candidate, 0, 10);
        }

        // No real due date → no anchor. The caller omits cycle_anchor entirely.
        return '';
    }

    /**
     * True when $date looks like a usable WHMCS date (not empty and not the
     * "0000-00-00" zero sentinel WHMCS uses for "no due date").
     */
    private static function isUsableDate(string $date): bool
    {
        if ($date === '') {
            return false;
        }
        if (strpos($date, '0000-00-00') === 0) {
            return false;
        }
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}/', $date);
    }

    /**
     * Resolve the API base URL.
     *
     * Precedence:
     *   1. Hostname from the WHMCS server config (if it looks like a real URL or host).
     *   2. self::DEFAULT_API_BASE_URL.
     */
    public static function resolveBaseUrl(array $params): string
    {
        // serverhostname is what WHMCS calls "Hostname" on the Server form.
        $host = $params['serverhostname'] ?? '';
        $host = is_string($host) ? trim($host) : '';

        if ($host === '') {
            // Fall back to the Reseller Console addon's configured base URL, then the default.
            $addonBase = trim((string) self::addonSetting('API Base URL', ''));
            return $addonBase !== '' ? rtrim($addonBase, '/') : self::DEFAULT_API_BASE_URL;
        }

        // Accept full URLs OR bare hostnames. A bare hostname is always https:
        // the bearer key rides on every request, so the server's "Secure"
        // checkbox may only downgrade to http for a local development host
        // (Api refuses any other http base URL).
        if (stripos($host, 'http://') === 0 || stripos($host, 'https://') === 0) {
            return rtrim($host, '/');
        }

        $secure = isset($params['serversecure']) ? (bool) $params['serversecure'] : true;
        $scheme = ($secure || !Api::isSecureBaseUrl('http://' . $host)) ? 'https://' : 'http://';
        return $scheme . $host;
    }

    /**
     * Resolve the API key. WHMCS server Password field stores the sk_live_ key.
     */
    public static function resolveApiKey(array $params): string
    {
        // The sk_live_ key lives in the WHMCS server's Password field, which
        // WHMCS passes (decrypted) as `serverpassword`.
        $key = '';
        if (isset($params['serverpassword']) && is_string($params['serverpassword'])) {
            $key = trim($params['serverpassword']);
        }

        // IMPORTANT: do NOT fall back to $params['password']. In every service
        // lifecycle call (CreateAccount/ChangePackage/…), `password` is the
        // auto-generated *service* password (e.g. "9-X16]plgY1rJN"), NOT the API
        // key. Using it sent the service password as the bearer and produced a
        // confusing upstream `unauthorized: invalid_key` whenever the server
        // Password field was blank. The only valid sources are the server
        // Password field (above) and the addon "API Key" setting (below).

        // Fallback: the key set once in the Reseller Console addon module, so a
        // host can configure it in ONE place and leave the server Password blank.
        if ($key === '') {
            $key = self::addonApiKey();
        }
        return $key;
    }

    /**
     * Construct a configured Api client from the WHMCS $params bag.
     *
     * Validates the resolved key up front and throws an actionable error rather
     * than letting a blank/wrong value reach the API as a cryptic
     * `unauthorized: invalid_key`.
     */
    public static function makeApiClient(array $params): Api
    {
        $apiKey = self::resolveApiKey($params);
        $baseUrl = self::resolveBaseUrl($params);

        if ($apiKey === '') {
            throw new SwarmzTransportException(
                'No Swarmz API key configured. Paste your sk_live_… key into the '
                . 'server\'s Password field (Setup → Products/Services → Servers), '
                . 'or set it in the Swarmz Reseller Console addon.'
            );
        }
        // A real key is `sk_live_…`. Anything else is almost certainly the wrong
        // field — most commonly the auto-generated service password landing here
        // because the server Password field was blank.
        if (strpos($apiKey, 'sk_') !== 0) {
            throw new SwarmzTransportException(
                'The configured Swarmz key does not look like an API key (expected '
                . 'sk_live_…). Check that the server\'s Password field holds your '
                . 'Swarmz API key and not a service or server password.'
            );
        }

        return new Api($apiKey, $baseUrl);
    }

    /**
     * Pull the selected plan_code (the "Plan" dropdown — the only product config
     * option) from the WHMCS $params bag.
     *
     * The dropdown's option keys are the plan `code`s, so the stored value IS
     * the plan_code. WHMCS exposes it both by name in configoptions['plan'] and
     * positionally (configoption1, as it is the only/first option). We read the
     * named form first (self-describing), then fall back to the positional
     * column.
     *
     * Returns '' when no plan is selected (the dropdown's "— Select a plan —"
     * sentinel), in which case the caller refuses to provision.
     *
     * @param array $params
     * @return string The selected plan code, or '' when none.
     */
    public static function getSelectedPlanCode(array $params): string
    {
        $opts = isset($params['configoptions']) && is_array($params['configoptions']) ? $params['configoptions'] : [];

        $raw = '';
        if (isset($opts['plan']) && is_string($opts['plan'])) {
            $raw = $opts['plan'];
        } elseif (isset($params['configoption1']) && is_string($params['configoption1'])) {
            $raw = $params['configoption1'];
        }

        $raw = trim($raw);
        // The "— Select a plan —" sentinel must never be treated as a real code.
        if ($raw === '' || $raw === self::PLAN_NONE_LABEL) {
            return '';
        }
        return $raw;
    }

    /**
     * What this WHMCS actually SELLS of the Swarmz catalogue (v1.25.0). The
     * platform hides everything else from the customer's plan picker, so a
     * plan that exists on Swarmz but has no product here — or that WHMCS will
     * not offer as an upgrade from the customer's current product — is never
     * a dead end behind an upgrade link.
     *
     *   sellable  plan codes bound (config option "Plan") to a Swarmz product
     *             that is not retired. Hidden products still count: "hidden"
     *             only removes a product from the order form, and package
     *             upgrades run through upgrade.php, not the order form.
     *   upgrades  plan code → plan codes WHMCS allows as package upgrades from
     *             any product carrying that code (Setup → Products → Upgrades
     *             tab; tblproduct_upgrade_products). Omitted when the table is
     *             absent, so the platform falls back to the sellable filter.
     *
     * Memoised per request; null on any read failure (the platform treats a
     * missing catalog as "unknown" = no filtering). Sent alongside the
     * billing-portal descriptor on routine calls — see Api::withPortal().
     *
     * @return array{sellable: string[], upgrades?: array<string, string[]>}|null
     */
    public static function whmcsPlanCatalog(): ?array
    {
        static $memo = false;
        if ($memo !== false) {
            return $memo;
        }
        try {
            $codeByPid = []; // every coded Swarmz product, retired included — upgrade SOURCES
            $liveByPid = []; // not retired — sellable + upgrade TARGETS
            $sellable = [];
            $rows = Capsule::table('tblproducts')->where('servertype', 'swarmz')->get();
            foreach ($rows as $r) {
                $code = trim((string) ($r->configoption1 ?? ''));
                if ($code === '' || $code === self::PLAN_NONE_LABEL) {
                    continue; // no plan selected — cannot provision, cannot sell
                }
                $pid = (int) $r->id;
                $codeByPid[$pid] = $code;
                if (((int) ($r->retired ?? 0)) === 1) {
                    // Retiring "does not affect existing services": customers still
                    // on it can upgrade AWAY (its Upgrades-tab rows keep steering
                    // them) but nobody can move TO it.
                    continue;
                }
                if (((int) ($r->stockcontrol ?? 0)) === 1 && ((int) ($r->qty ?? 0)) <= 0) {
                    // Out of stock: WHMCS leaves it off its own upgrade list, so it
                    // is a SOURCE still, never a target / sellable.
                    continue;
                }
                $liveByPid[$pid] = $code;
                if (!in_array($code, $sellable, true)) {
                    $sellable[] = $code;
                }
            }
            $catalog = ['sellable' => array_values($sellable)];

            if (!empty($codeByPid) && Capsule::schema()->hasTable('tblproduct_upgrade_products')) {
                $upgrades = [];
                foreach ($codeByPid as $code) {
                    if (!isset($upgrades[$code])) {
                        $upgrades[$code] = [];
                    }
                }
                $pairs = Capsule::table('tblproduct_upgrade_products')
                    ->whereIn('product_id', array_keys($codeByPid))
                    ->get(['product_id', 'upgrade_product_id']);
                foreach ($pairs as $p) {
                    $from = (int) $p->product_id;
                    $to = (int) $p->upgrade_product_id;
                    if (!isset($codeByPid[$from], $liveByPid[$to])) {
                        continue; // target must be a live Swarmz product
                    }
                    $fromCode = $codeByPid[$from];
                    $toCode = $liveByPid[$to];
                    if ($toCode === $fromCode || in_array($toCode, $upgrades[$fromCode], true)) {
                        continue;
                    }
                    $upgrades[$fromCode][] = $toCode;
                }
                // Always a JSON object on the wire: a purely numeric plan code
                // would otherwise make json_encode emit a list.
                $catalog['upgrades'] = (object) $upgrades;
            }
            return $memo = $catalog;
        } catch (\Throwable $e) {
            return $memo = null;
        }
    }

    /**
     * Which WHMCS product + billing cycle a customer should land on when they
     * pick a Swarmz plan in their editor (v1.25.0) — lets upgrade.php send
     * them straight to WHMCS's checkout step (upgrade.php step=2) instead of
     * the product list. Mirrors exactly what the stock "Choose Product" form
     * posts: pid + billingcycle (free | onetime | monthly | quarterly |
     * semiannually | annually | biennially | triennially).
     *
     *   product  a non-retired Swarmz product whose "Plan" option is $planCode
     *            AND that WHMCS lists as an allowed upgrade from the service's
     *            current product (tblproduct_upgrade_products). When that table
     *            is unreadable, any matching product qualifies.
     *   cycle    the target's pricing type decides: free → "free", onetime →
     *            "onetime", recurring → the service's current cycle when the
     *            target prices it (in the client's currency), else the first
     *            priced cycle. WHMCS stores -1 for a disabled cycle.
     *
     * Null when nothing qualifies — the caller falls back to the product list,
     * where WHMCS shows its own truth. Read-only.
     *
     * @return array{pid:int, billingcycle:string}|null
     */
    public static function resolveUpgradeTarget(int $serviceId, string $planCode): ?array
    {
        $planCode = trim($planCode);
        if ($planCode === '' || $serviceId <= 0) {
            return null;
        }
        try {
            $svc = Capsule::table('tblhosting')->where('id', $serviceId)->first(['packageid', 'userid', 'billingcycle']);
            if (!$svc) {
                return null;
            }
            $fromPid = (int) $svc->packageid;

            // Candidate products carrying this plan code (insertion order = id order).
            $candidates = [];
            $rows = Capsule::table('tblproducts')
                ->where('servertype', 'swarmz')
                ->orderBy('id')
                ->get(['id', 'configoption1', 'paytype', 'retired', 'stockcontrol', 'qty']);
            foreach ($rows as $r) {
                if (strcasecmp(trim((string) ($r->configoption1 ?? '')), $planCode) !== 0) {
                    continue;
                }
                if (((int) ($r->retired ?? 0)) === 1) {
                    continue;
                }
                if (((int) ($r->stockcontrol ?? 0)) === 1 && ((int) ($r->qty ?? 0)) <= 0) {
                    continue; // out of stock — WHMCS's own upgrade list skips it too
                }
                $candidates[(int) $r->id] = strtolower(trim((string) ($r->paytype ?? 'recurring')));
            }
            if (empty($candidates)) {
                return null;
            }

            // Prefer what WHMCS itself will accept as an upgrade from this product.
            $pid = 0;
            if (Capsule::schema()->hasTable('tblproduct_upgrade_products')) {
                $allowedIds = [];
                $allowed = Capsule::table('tblproduct_upgrade_products')
                    ->where('product_id', $fromPid)
                    ->whereIn('upgrade_product_id', array_keys($candidates))
                    ->get(['upgrade_product_id']);
                foreach ($allowed as $a) {
                    $allowedIds[] = (int) $a->upgrade_product_id;
                }
                foreach (array_keys($candidates) as $cid) {
                    if (in_array($cid, $allowedIds, true)) {
                        $pid = $cid;
                        break;
                    }
                }
                if ($pid === 0) {
                    return null; // WHMCS won't offer it from here — show the list instead
                }
            } else {
                $pid = (int) array_key_first($candidates);
            }

            $paytype = $candidates[$pid];
            if ($paytype === 'free') {
                return ['pid' => $pid, 'billingcycle' => 'free'];
            }
            if ($paytype === 'onetime') {
                return ['pid' => $pid, 'billingcycle' => 'onetime'];
            }

            // Recurring: a cycle the target actually prices in the client's currency.
            $currencyId = 0;
            try {
                $client = Capsule::table('tblclients')->where('id', (int) $svc->userid)->first(['currency']);
                $currencyId = $client ? (int) $client->currency : 0;
            } catch (\Throwable $e) {
                $currencyId = 0;
            }
            if ($currencyId <= 0) {
                try {
                    $def = Capsule::table('tblcurrencies')->where('default', 1)->first(['id']);
                    $currencyId = $def ? (int) $def->id : 0;
                } catch (\Throwable $e) {
                    $currencyId = 0;
                }
            }
            $pricing = $currencyId > 0
                ? Capsule::table('tblpricing')->where('type', 'product')->where('relid', $pid)->where('currency', $currencyId)->first()
                : null;
            if (!$pricing) {
                $pricing = Capsule::table('tblpricing')->where('type', 'product')->where('relid', $pid)->first();
            }
            if (!$pricing) {
                return null;
            }
            $priced = [];
            foreach (['monthly', 'quarterly', 'semiannually', 'annually', 'biennially', 'triennially'] as $cycle) {
                $value = isset($pricing->{$cycle}) ? (float) $pricing->{$cycle} : -1.0;
                if ($value >= 0) {
                    $priced[] = $cycle;
                }
            }
            if (empty($priced)) {
                return null;
            }
            // "Semi-Annually" → "semiannually": the service's cycle in pricing-key form.
            $current = strtolower(str_replace(['-', ' '], '', (string) ($svc->billingcycle ?? '')));
            $cycle = in_array($current, $priced, true) ? $current : $priced[0];
            return ['pid' => $pid, 'billingcycle' => $cycle];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Best-effort fetch of the account's named plans for UI population, tolerant
     * of an undeployed / unreachable platform-plans endpoint (mirrors the
     * platform-plan-refresh "endpoint maybe-undeployed" tolerance).
     *
     * Returns an empty array on ANY failure (no key, transport error, 404
     * because the endpoint isn't deployed yet, a non-2xx, …) so the caller can
     * render an empty dropdown with a note rather than throwing in the WHMCS
     * product-config screen.
     *
     * @param array $params The WHMCS $params bag (for key + base-url resolution).
     * @return array<int,array> The plans array (possibly empty).
     */
    public static function fetchPlansSafe(array $params): array
    {
        try {
            $api = self::makeApiClient($params);
            return $api->listPlans();
        } catch (\Throwable $e) {
            return [];
        }
    }

    // ---------------- Reseller Console (addon) settings ----------------
    //
    // The companion addon module (modules/addons/swarmz) stores host-side
    // settings in tbladdonmodules (module='swarmz', setting=<FriendlyName>).
    // These readers let the provisioning module honor those settings — the API
    // key/base-URL fallback above and the client-area presentation below —
    // while still working fine if the addon is absent (every reader defaults).

    /**
     * Read a saved Reseller Console setting. Returns $default when there is no
     * stored row (addon not installed/configured); otherwise returns the stored
     * value verbatim — which may be '' (important for unticked yes/no fields).
     *
     * @param string $key
     * @param mixed  $default
     * @return mixed
     */
    public static function addonSetting(string $key, $default = null)
    {
        try {
            $row = Capsule::table('tbladdonmodules')
                ->where('module', self::ADDON_MODULE)
                ->where('setting', $key)
                ->first(['value']);
            if (!$row) {
                return $default;
            }
            return $row->value;
        } catch (\Throwable $e) {
            return $default;
        }
    }

    // ---------------- Settings kept encrypted + this install's own secret ----------------

    /** Marks a setting value that is stored encrypted. */
    const SEALED_PREFIX = 'swzenc1:';

    /** Addon setting: a random secret of this install (never shown, never sent anywhere). */
    const LOCAL_SECRET_SETTING = 'Local Secret';

    /** @var array<string,string> stored value → readable value, for this request */
    private static $unsealed = [];

    /**
     * Encrypt $plain with WHMCS's own encryption — the one it uses for a
     * server's Password field. Answers '' when that cannot be done or the
     * result does not read back exactly; the caller then keeps what it has.
     * The value goes through base64 first: WHMCS's API escapes quotes and
     * ampersands in what it is handed, and base64 has none.
     */
    public static function seal(string $plain): string
    {
        if ($plain === '' || !function_exists('localAPI')) {
            return '';
        }
        try {
            $wrapped = base64_encode($plain);
            $res = localAPI('EncryptPassword', ['password2' => $wrapped]);
            $enc = is_array($res) && isset($res['password']) && is_string($res['password']) ? trim($res['password']) : '';
            if ($enc === '' || $enc === $wrapped || $enc === $plain) {
                return '';
            }
            $stored = self::SEALED_PREFIX . $enc;
            return hash_equals($plain, self::unseal($stored)) ? $stored : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * The readable value of a setting. A value without the marker is
     * returned as it is; one that cannot be decrypted reads as ''.
     */
    public static function unseal(string $stored): string
    {
        if (strpos($stored, self::SEALED_PREFIX) !== 0) {
            return $stored;
        }
        if (isset(self::$unsealed[$stored])) {
            return self::$unsealed[$stored];
        }
        $plain = '';
        if (function_exists('localAPI')) {
            try {
                $res = localAPI('DecryptPassword', ['password2' => substr($stored, strlen(self::SEALED_PREFIX))]);
                if (is_array($res) && isset($res['password']) && is_string($res['password'])) {
                    $decoded = base64_decode(trim($res['password']), true);
                    $plain = is_string($decoded) ? $decoded : '';
                }
            } catch (\Throwable $e) {
                $plain = '';
            }
        }
        if ($plain !== '') {
            self::$unsealed[$stored] = $plain;
        }
        return $plain;
    }

    /**
     * An addon setting that is kept encrypted in the database (the API key,
     * the meter cron secret), as readable text. A value still stored as
     * typed — entered on WHMCS's own Configure page, or saved by an earlier
     * version — is read as it is; protectStoredSettings() encrypts it.
     */
    public static function protectedSetting(string $key): string
    {
        $value = trim((string) self::addonSetting($key, ''));
        if ($value === '') {
            return '';
        }
        return strpos($value, self::SEALED_PREFIX) === 0 ? trim(self::unseal($value)) : $value;
    }

    /** The addon settings protectStoredSettings() keeps encrypted. */
    const PROTECTED_SETTINGS = ['API Key', 'Meter Cron Secret'];

    /**
     * Encrypt, where they are, the protected settings that are still stored
     * as typed. Called by the Reseller Console addon only (when its console
     * is opened, when it is upgraded, and once a day): at that moment both
     * module folders are known to be of a version that reads the encrypted
     * form. A value is replaced only by one that reads back exactly.
     */
    public static function protectStoredSettings(): void
    {
        foreach (self::PROTECTED_SETTINGS as $key) {
            try {
                $stored = (string) self::addonSetting($key, '');
                $value = trim($stored);
                if ($value === '' || strpos($value, self::SEALED_PREFIX) === 0) {
                    continue;
                }
                $sealed = self::seal($value);
                if ($sealed === '') {
                    continue;
                }
                Capsule::table('tbladdonmodules')
                    ->where('module', self::ADDON_MODULE)
                    ->where('setting', $key)
                    ->where('value', $stored)
                    ->update(['value' => $sealed]);
            } catch (\Throwable $e) {
                // stays as typed; the next call tries again
            }
        }
    }

    /** Save an addon setting encrypted. False when it could not be encrypted or written. */
    public static function saveProtectedSetting(string $key, string $value): bool
    {
        $value = trim($value);
        $sealed = $value === '' ? '' : self::seal($value);
        if ($value !== '' && $sealed === '') {
            return false;
        }
        try {
            $query = Capsule::table('tbladdonmodules')->where('module', self::ADDON_MODULE)->where('setting', $key);
            if ($query->exists()) {
                $query->update(['value' => $sealed]);
            } else {
                Capsule::table('tbladdonmodules')->insert(['module' => self::ADDON_MODULE, 'setting' => $key, 'value' => $sealed]);
            }
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** The API key entered in the Reseller Console addon ('' when none). */
    public static function addonApiKey(): string
    {
        return self::protectedSetting('API Key');
    }

    /**
     * A random secret of this install, made on first use and kept encrypted.
     * It signs what this WHMCS hands to a browser (see issueReturnProof())
     * and never leaves the server. '' when the addon is not active or the
     * secret cannot be kept; nothing is signed then.
     */
    public static function localSecret(): string
    {
        $have = self::protectedSetting(self::LOCAL_SECRET_SETTING);
        if (preg_match('/^[a-f0-9]{64}$/', $have)) {
            return $have;
        }
        if (self::addonSetting('version', null) === null) {
            return ''; // addon not activated
        }
        try {
            $new = bin2hex(random_bytes(32));
        } catch (\Throwable $e) {
            return '';
        }
        if (!self::acquireLock('swarmz_local_secret', 5)) {
            return '';
        }
        try {
            // Another request may have made it while this one waited.
            $again = self::protectedSetting(self::LOCAL_SECRET_SETTING);
            if (preg_match('/^[a-f0-9]{64}$/', $again)) {
                return $again;
            }
            return self::saveProtectedSetting(self::LOCAL_SECRET_SETTING, $new) ? $new : '';
        } finally {
            self::releaseLock('swarmz_local_secret');
        }
    }

    // ---------------- "This browser was signed in here" (upgrade link) ----------------
    //
    // The upgrade link (modules/addons/swarmz/upgrade.php) signs a customer
    // in only on a browser that this WHMCS itself has seen signed in to that
    // same account: when the customer opens the editor from the client area,
    // or finishes the on-the-spot sign-up, the browser is given a signed
    // cookie. Without it the link leads to WHMCS's own login page.

    /** Cookie that carries the proof. Sent only to the addon's own folder. */
    const RETURN_COOKIE = 'swz_return';

    /** How long a browser stays known, in days. */
    const RETURN_DAYS = 30;

    /**
     * A fingerprint of who can sign in to account $clientId and with which
     * passwords. It changes when a password changes or a user is added or
     * removed, which ends every proof given out before. '' for a closed
     * account, or when it cannot be read.
     */
    private static function credentialMark(int $clientId): string
    {
        if ($clientId <= 0) {
            return '';
        }
        $parts = [];
        try {
            $client = Capsule::table('tblclients')->where('id', $clientId)->first(['id', 'status', 'password']);
            if (!$client || strtolower(trim((string) ($client->status ?? ''))) === 'closed') {
                return '';
            }
            $parts[] = 'c:' . (string) ($client->password ?? '');
            $schema = Capsule::schema();
            if ($schema->hasTable('tblusers_clients') && $schema->hasTable('tblusers')) {
                $users = Capsule::table('tblusers_clients as uc')
                    ->join('tblusers as u', 'u.id', '=', 'uc.auth_user_id')
                    ->where('uc.client_id', $clientId)
                    ->orderBy('u.id')
                    ->get(['u.id', 'u.password']);
                foreach ($users as $user) {
                    $parts[] = 'u' . (int) $user->id . ':' . (string) ($user->password ?? '');
                }
            }
        } catch (\Throwable $e) {
            return '';
        }
        return hash('sha256', implode('|', $parts));
    }

    private static function returnProofMac(int $clientId, int $expires, string $mark, string $secret): string
    {
        return hash_hmac('sha256', 'return-v1|' . $clientId . '|' . $expires . '|' . $mark, $secret);
    }

    /** Where the cookie applies: [path, secure]. */
    private static function returnCookieScope(): array
    {
        $systemUrl = '';
        try {
            $systemUrl = (string) \WHMCS\Config\Setting::getValue('SystemURL');
        } catch (\Throwable $e) {
            $systemUrl = isset($GLOBALS['CONFIG']['SystemURL']) ? (string) $GLOBALS['CONFIG']['SystemURL'] : '';
        }
        $base = (string) (parse_url($systemUrl, PHP_URL_PATH) ?: '');
        $path = rtrim($base, '/') . '/modules/addons/swarmz/';
        if (!preg_match('#^/[A-Za-z0-9_\-./~]*$#', $path)) {
            $path = '/';
        }
        $https = !empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off';
        return [$path, $https || stripos($systemUrl, 'https://') === 0];
    }

    /**
     * Give this browser the proof for account $clientId. Call it only where
     * the browser has just shown it belongs to the account (a client-area
     * login, or the password it has just set). Best-effort, never throws.
     */
    public static function issueReturnProof(int $clientId): void
    {
        try {
            if ($clientId <= 0 || headers_sent()) {
                return;
            }
            $secret = self::localSecret();
            $mark = $secret !== '' ? self::credentialMark($clientId) : '';
            if ($secret === '' || $mark === '') {
                return;
            }
            $life = self::RETURN_DAYS * 86400;
            $expires = time() + $life;
            $value = 'v1.' . $clientId . '.' . $expires . '.' . self::returnProofMac($clientId, $expires, $mark, $secret);
            [$path, $secure] = self::returnCookieScope();
            header('Set-Cookie: ' . self::RETURN_COOKIE . '=' . $value
                . '; Expires=' . gmdate('D, d M Y H:i:s', $expires) . ' GMT; Max-Age=' . $life
                . '; Path=' . $path . '; HttpOnly; SameSite=Lax' . ($secure ? '; Secure' : ''), false);
        } catch (\Throwable $e) {
            // no proof; the upgrade link asks for a login instead
        }
    }

    /**
     * Give this browser the proof when the customer signed in to the client
     * area opens the editor of their own service $serviceId. Nothing is given
     * to an administrator's browser (also not while it is signed in as a
     * customer), or for a service of another account.
     */
    public static function issueReturnProofForService(int $serviceId): void
    {
        try {
            $clientId = isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : 0;
            if ($clientId <= 0 || $serviceId <= 0 || !empty($_SESSION['adminid'])) {
                return;
            }
            // An administrator signed in as the customer ("Login as Owner").
            if (class_exists('\\WHMCS\\Authentication\\CurrentUser')
                && method_exists('\\WHMCS\\Authentication\\CurrentUser', 'isMasqueradingAdmin')
                && (new \WHMCS\Authentication\CurrentUser())->isMasqueradingAdmin()) {
                return;
            }
            $service = Capsule::table('tblhosting')->where('id', $serviceId)->first(['userid']);
            if (!$service || (int) $service->userid !== $clientId) {
                return;
            }
            self::issueReturnProof($clientId);
        } catch (\Throwable $e) {
            // best-effort
        }
    }

    /**
     * Take the proof away from this browser: the customer logged out of the
     * client area here. Best-effort, never throws.
     */
    public static function forgetReturnProof(): void
    {
        try {
            // The cookie is sent only to the addon's folder, so this request
            // does not show whether the browser has one: always take it away.
            if (headers_sent()) {
                return;
            }
            [$path, $secure] = self::returnCookieScope();
            header('Set-Cookie: ' . self::RETURN_COOKIE . '=gone'
                . '; Expires=Thu, 01 Jan 1970 00:00:00 GMT; Max-Age=0'
                . '; Path=' . $path . '; HttpOnly; SameSite=Lax' . ($secure ? '; Secure' : ''), false);
        } catch (\Throwable $e) {
            // best-effort
        }
    }

    /**
     * True when this browser carries a valid, unexpired proof for account
     * $clientId — one this WHMCS gave out, for that account, with the
     * passwords and users the account still has. A doubt answers false.
     */
    public static function hasReturnProof(int $clientId): bool
    {
        try {
            $raw = isset($_COOKIE[self::RETURN_COOKIE]) && is_string($_COOKIE[self::RETURN_COOKIE])
                ? $_COOKIE[self::RETURN_COOKIE] : '';
            if ($clientId <= 0 || !preg_match('/^v1\.(\d{1,10})\.(\d{9,11})\.([a-f0-9]{64})$/', $raw, $m)) {
                return false;
            }
            $expires = (int) $m[2];
            $now = time();
            if ((int) $m[1] !== $clientId || $expires < $now || $expires > $now + (self::RETURN_DAYS + 1) * 86400) {
                return false;
            }
            $secret = self::localSecret();
            $mark = $secret !== '' ? self::credentialMark($clientId) : '';
            if ($secret === '' || $mark === '') {
                return false;
            }
            return hash_equals(self::returnProofMac($clientId, $expires, $mark, $secret), $m[3]);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** SSO button label shown to clients (host-brandable). */
    public static function editorButtonLabel(): string
    {
        $v = trim((string) self::addonSetting('Editor Button Label', 'Open AI Editor'));
        return $v !== '' ? $v : 'Open AI Editor';
    }

    /** What to call "credits" in the client area. */
    public static function creditTerm(): string
    {
        $v = trim((string) self::addonSetting('Credit Term', 'credits'));
        return $v !== '' ? $v : 'credits';
    }

    /** Optional host support URL shown in the client-area panel. */
    public static function supportUrl(): string
    {
        return self::webLink((string) self::addonSetting('Support URL', ''));
    }

    /**
     * The value when it is an http(s) web address, otherwise ''. A saved
     * support link that is not a web address is not shown at all.
     */
    public static function webLink(string $value): string
    {
        $value = trim($value);
        return preg_match('#^https?://[^\s<>"]+$#i', $value) ? $value : '';
    }

    /** Valid client-area themes (v1.13.0). First entry is the default. */
    const CLIENT_THEMES = ['classic', 'swarmz', 'cupertino', 'pulse', 'carbon', 'editorial'];

    /** Named accent schemes (v1.13.0). 'theme' = let the theme decide. */
    const ACCENT_SCHEMES = [
        'mono'   => '#111111',
        'orange' => '#f97316',
        'green'  => '#16a34a',
        'red'    => '#ef4444',
        'blue'   => '#3b82f6',
        'pink'   => '#ec4899',
    ];

    /** Valid checkout flows for pack orders (v1.18.0). First is default. */
    const CHECKOUT_FLOWS = ['invoice', 'standard', 'lagom'];

    /**
     * How pack orders check out (console Appearance page):
     *   invoice  — the module places the order and sends the customer to the
     *              invoice (works on every theme; free packs complete
     *              instantly). The default.
     *   standard — classic WHMCS cart deep link (stock order forms).
     *   lagom    — Lagom Smart Order Form's addons page (its own checkout;
     *              Lagom has no per-addon deep link, so the customer picks
     *              the pack there).
     */
    public static function checkoutFlow(): string
    {
        $v = strtolower(trim((string) self::addonSetting('Checkout Flow', 'invoice')));
        return in_array($v, self::CHECKOUT_FLOWS, true) ? $v : 'invoice';
    }

    /** The host-selected client-area theme; unknown values fall back to classic. */
    public static function clientTheme(): string
    {
        $v = strtolower(trim((string) self::addonSetting('Client Theme', 'classic')));
        return in_array($v, self::CLIENT_THEMES, true) ? $v : 'classic';
    }

    /**
     * Whether the storefront Prompt Box offers "Frictionless onboarding" — the
     * email+password express-signup overlay (Reseller Console → Prompt Box).
     * DEFAULT OFF: a host must opt in before promptbox.php's a=express
     * endpoint will place a single $0 order without any human review. Mirrors
     * addonBool()'s tolerant on/off reading (same as every other console
     * yes/no setting), so an absent or garbled stored value can never be
     * misread as "on".
     */
    public static function expressSignupEnabled(): bool
    {
        return self::addonBool('Express Signup', false);
    }

    /**
     * The products the store chose for the on-the-spot sign-up (Reseller
     * Console → Prompt Box → "Plans that skip the cart and checkout"), as
     * product ids. Null when no choice has ever been saved: every free
     * product then qualifies, as it did before the choice existed. A saved
     * choice that names no product means none, and so does one that cannot
     * be read.
     *
     * @return int[]|null
     */
    public static function expressProductChoice(): ?array
    {
        try {
            $row = Capsule::table('tbladdonmodules')
                ->where('module', self::ADDON_MODULE)
                ->where('setting', 'Express Products')
                ->first(['value']);
        } catch (\Throwable $e) {
            return [];
        }
        if (!$row) {
            return null;
        }
        $out = [];
        foreach (explode(',', (string) ($row->value ?? '')) as $part) {
            $n = filter_var(trim($part), FILTER_VALIDATE_INT);
            if ($n !== false && (int) $n > 0) {
                $out[(int) $n] = (int) $n;
            }
        }
        return array_values($out);
    }

    /**
     * Optional Terms of Service URL shown (and required, via a checkbox) on
     * the express-signup step. '' when unset or when the stored value isn't a
     * usable http(s) URL — never a source of an unexpected redirect or markup
     * injection from a hand-edited setting.
     */
    public static function expressTosUrl(): string
    {
        $v = trim((string) self::addonSetting('Express ToS URL', ''));
        return preg_match('#^https?://#i', $v) ? $v : '';
    }

    /**
     * Websites, besides this WHMCS's own, whose pages may use the
     * on-the-spot sign-up (Reseller Console → Prompt Box → "Websites that
     * show the box"): lower-case host names, each optionally with a port.
     * See ExpressSignup::originAllowed() for the addresses that are always
     * allowed.
     *
     * @return string[]
     */
    public static function expressSites(): array
    {
        $out = [];
        foreach (preg_split('/[\s,]+/', (string) self::addonSetting('Express Sites', '')) ?: [] as $entry) {
            $host = self::siteHost((string) $entry);
            if ($host !== '') {
                $out[$host] = $host;
            }
        }
        return array_values($out);
    }

    /**
     * The host name (with a port when one is given) of a website as a store
     * types it: "example.com", "www.example.com:8443" or a full address.
     * '' when it is not one.
     */
    public static function siteHost(string $entry): string
    {
        $entry = strtolower(trim($entry));
        if ($entry === '') {
            return '';
        }
        $entry = preg_replace('#^[a-z][a-z0-9+.\-]*://#', '', $entry);
        $entry = (string) preg_replace('#[/?\#].*$#', '', (string) $entry);
        $entry = rtrim($entry, '.');
        if (!preg_match('/^(?=.{1,253}(?::\d{1,5})?$)[a-z0-9]([a-z0-9\-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9\-]*[a-z0-9])?)+(:\d{1,5})?$/', $entry)) {
            return '';
        }
        return $entry;
    }

    /**
     * How many on-the-spot sign-ups this store takes per hour from all
     * visitors together (Reseller Console → Prompt Box). Default 60, always
     * between 1 and 1000. Above it, visitors go through the cart.
     */
    public static function expressHourlyCeiling(): int
    {
        $n = filter_var(self::addonSetting('Express Hourly Ceiling', 60), FILTER_VALIDATE_INT);
        if ($n === false) {
            $n = 60;
        }
        return max(1, min(1000, (int) $n));
    }

    /**
     * Minimum express-signup password length (Reseller Console → Prompt Box
     * → "Express Min Password"). Defaults to 8 and is ALWAYS clamped to the
     * 6..64 range — both against a host fat-fingering an unusable value
     * (0, blank, negative, non-numeric) and, at the top, against a value no
     * visitor could ever satisfy. The separate 256-char ceiling ExpressSignup
     * enforces is a hard-coded safety cap, not console-configurable.
     */
    public static function expressMinPassword(): int
    {
        $raw = self::addonSetting('Express Min Password', 8);
        $n = filter_var($raw, FILTER_VALIDATE_INT);
        if ($n === false) {
            $n = 8;
        }
        return max(6, min(64, (int) $n));
    }

    /**
     * Valid "Existing Customer Workspace" policies (v1.26.0) — which
     * workspace a signed-in customer's storefront prompt is offered first on
     * the confirmation page. First entry is the default.
     *
     *   recent  the workspace most recently opened in the editor (per the
     *           mod_swarmz_launches table); never-launched ones sort last.
     *   newest  the most recently registered active service.
     *   oldest  the longest-standing active service.
     *   ask     no pick: the confirmation page lists them, recent first.
     */
    const EXISTING_CUSTOMER_POLICIES = ['recent', 'newest', 'oldest', 'ask'];

    /** The host's existing-customer workspace policy; unknown values → recent. */
    public static function existingCustomerPolicy(): string
    {
        $v = strtolower(trim((string) self::addonSetting('Existing Customer Workspace', 'recent')));
        return in_array($v, self::EXISTING_CUSTOMER_POLICIES, true) ? $v : 'recent';
    }

    /**
     * The "Starter Product" (v1.26.0): the Swarmz product a signed-in customer
     * with no usable workspace is set up on when their prompt arrives. 0 when
     * unset (or unusable), meaning "send them to the cart instead".
     */
    public static function starterProductId(): int
    {
        $n = filter_var(self::addonSetting('Starter Product', 0), FILTER_VALIDATE_INT);
        return ($n === false || $n <= 0) ? 0 : (int) $n;
    }

    /**
     * Whether a customer whose classic-cart order provisions instantly is
     * sent straight into the editor from the order-complete page (v1.26.0).
     * DEFAULT ON; a host can switch it off on the console's Prompt Box page.
     */
    public static function openEditorAfterCheckout(): bool
    {
        return self::addonBool('Open Editor After Checkout', true);
    }

    /**
     * The accent color for the client area, as a validated hex string ('' =
     * let the theme use its own default). Resolution order:
     *   1. Accent Color (a custom #hex the host typed) — always wins.
     *   2. Color Scheme (one of the six named presets).
     */
    public static function accentHex(): string
    {
        $custom = trim((string) self::addonSetting('Accent Color', ''));
        if (preg_match('/^#?[0-9a-fA-F]{6}$/', $custom)) {
            return '#' . ltrim($custom, '#');
        }
        $scheme = strtolower(trim((string) self::addonSetting('Color Scheme', 'theme')));
        return self::ACCENT_SCHEMES[$scheme] ?? '';
    }

    /**
     * The credit packs purchasable for a service, template-ready — ONLY mapped
     * top-up addons (never the host's unrelated addons): assigned to the
     * service's product, not Hidden/Retired, priced in the client's currency.
     * Each row: name, description, credits + creditsFmt, priceFmt, cycle
     * (free|onetime|recurring), orderUrl (direct add-to-cart deep link).
     *
     * @return array<int,array<string,string|int>>
     */
    public static function creditPackOffers(int $serviceId): array
    {
        try {
            $map = self::creditPackMap();
            if (empty($map)) {
                return [];
            }
            $svc = Capsule::table('tblhosting')->where('id', $serviceId)->first(['packageid', 'userid']);
            if (!$svc) {
                return [];
            }
            $pid = (string) ((int) $svc->packageid);

            // Client currency (for the price column); default currency fallback.
            $currencyId = 0;
            $prefix = '';
            $suffix = '';
            try {
                $client = Capsule::table('tblclients')->where('id', (int) $svc->userid)->first(['currency']);
                $currencyId = $client ? (int) $client->currency : 0;
            } catch (\Throwable $e) {
            }
            try {
                $cur = $currencyId > 0
                    ? Capsule::table('tblcurrencies')->where('id', $currencyId)->first()
                    : Capsule::table('tblcurrencies')->where('default', 1)->first();
                if ($cur) {
                    $currencyId = (int) $cur->id;
                    $prefix = (string) ($cur->prefix ?? '');
                    $suffix = (string) ($cur->suffix ?? '');
                }
            } catch (\Throwable $e) {
            }

            $out = [];
            $rows = Capsule::table('tbladdons')->whereIn('id', array_keys($map))->get();
            foreach ($rows as $r) {
                if (((int) ($r->hidden ?? 0)) === 1 || ((int) ($r->retired ?? 0)) === 1) {
                    continue;
                }
                $assigned = array_filter(array_map('trim', explode(',', (string) $r->packages)));
                if (!in_array($pid, $assigned, true)) {
                    continue;
                }
                $addonId = (int) $r->id;
                $cycleRaw = strtolower((string) $r->billingcycle);
                $price = null;
                try {
                    $p = Capsule::table('tblpricing')
                        ->where('type', 'addon')->where('relid', $addonId)
                        ->where('currency', $currencyId)->first(['monthly']);
                    if ($p && is_numeric($p->monthly) && (float) $p->monthly >= 0) {
                        $price = (float) $p->monthly;
                    }
                } catch (\Throwable $e) {
                }
                $out[] = [
                    'addonId'     => $addonId,
                    'name'        => (string) $r->name,
                    'description' => (string) ($r->description ?? ''),
                    'credits'     => (int) $map[$addonId]['credits'],
                    'creditsFmt'  => number_format((int) $map[$addonId]['credits']),
                    'cycle'       => ($cycleRaw === 'free' || $price === null || $price <= 0)
                        ? 'free'
                        : ($cycleRaw === 'recurring' ? 'recurring' : 'onetime'),
                    'priceFmt'    => ($price === null || $price <= 0)
                        ? ''
                        : $prefix . number_format($price, 2) . $suffix,
                    // WHMCS direct cart link: adds exactly this addon.
                    'orderUrl'    => 'cart.php?a=add&aid=' . $addonId,
                ];
            }
            usort($out, static function ($a, $b) {
                return $a['credits'] <=> $b['credits'];
            });
            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Client-area language strings for the service's client. Loads
     * language/english.php as the base and overlays the client's language
     * when we ship it (german / french / italian / spanish). Each file
     * returns a flat key => string array; missing keys fall back to English
     * so a partial translation can never blank out the UI.
     *
     * @param array $params the WHMCS module params (for clientsdetails)
     * @return array<string,string>
     */
    public static function clientLang(array $params): array
    {
        $dir = dirname(__DIR__) . '/language';
        $base = [];
        $file = $dir . '/english.php';
        if (is_file($file)) {
            $loaded = include $file;
            if (is_array($loaded)) {
                $base = $loaded;
            }
        }
        $lang = self::resolveClientLangName($params);
        if ($lang !== '' && $lang !== 'english' && preg_match('/^[a-z]+$/', $lang)) {
            $file = $dir . '/' . $lang . '.php';
            if (is_file($file)) {
                $loaded = include $file;
                if (is_array($loaded)) {
                    $base = array_merge($base, $loaded);
                }
            }
        }
        return $base;
    }

    /**
     * The client's active WHMCS language NAME (lowercase word, e.g. 'arabic'),
     * or '' when none can be resolved. Shared by clientLang() and clientDir()
     * so the panel's strings and its text direction always agree.
     *
     * Resolution order matters: the client-area language SWITCHER stores its
     * choice in the WHMCS session only — the profile language stays whatever
     * it was. Reading just clientsdetails.language left the panel in English
     * after a switch (found live, 2026-07-31).
     */
    private static function resolveClientLangName(array $params): string
    {
        foreach (['Language', 'language'] as $sessKey) {
            if (isset($_SESSION[$sessKey]) && is_string($_SESSION[$sessKey]) && $_SESSION[$sessKey] !== '') {
                return strtolower(trim($_SESSION[$sessKey]));
            }
        }
        $lang = strtolower(trim((string) ($params['clientsdetails']['language'] ?? '')));
        if ($lang !== '') {
            return $lang;
        }
        if (isset($GLOBALS['CONFIG']['Language'])) {
            return strtolower(trim((string) $GLOBALS['CONFIG']['Language']));
        }
        return '';
    }

    /**
     * WHMCS language names that read right-to-left. WHMCS stores the language
     * as a full lowercase word (e.g. 'arabic'), so the panel's direction must
     * be keyed on the name, not a two-letter code. Core WHMCS ships 'arabic';
     * the rest cover the common RTL locales a host may add.
     */
    private const RTL_LANGUAGES = [
        'arabic', 'farsi', 'persian', 'hebrew', 'urdu', 'pashto',
        'divehi', 'dhivehi', 'kurdish', 'sindhi', 'uyghur', 'yiddish',
    ];

    /**
     * Text direction for the client-area panel: 'rtl' when the client's WHMCS
     * language is a right-to-left locale, else 'ltr'. The template stamps this
     * on the panel root and swaps its directional affordances (arrow glyphs,
     * accent borders, numeric alignment) so an Arabic/Hebrew customer sees a
     * correctly-mirrored panel instead of a left-to-right layout bleeding into
     * WHMCS's RTL page.
     */
    public static function clientDir(array $params): string
    {
        $lang = self::resolveClientLangName($params);
        return in_array($lang, self::RTL_LANGUAGES, true) ? 'rtl' : 'ltr';
    }

    /**
     * Interpret a stored yes/no addon setting robustly across WHMCS versions
     * (which may persist 'on', '1', '' or absent). No row → $default.
     */
    private static function addonBool(string $key, bool $default): bool
    {
        $raw = self::addonSetting($key, null);
        if ($raw === null) {
            return $default;
        }
        $v = strtolower(trim((string) $raw));
        return in_array($v, ['on', '1', 'yes', 'true', 'checked'], true);
    }

    /**
     * Build the WHU object passed to /platform-create.
     */
    public static function buildWhu(array $params): array
    {
        $client = isset($params['clientsdetails']) && is_array($params['clientsdetails']) ? $params['clientsdetails'] : [];

        $first = isset($client['firstname']) ? trim((string) $client['firstname']) : '';
        $last  = isset($client['lastname']) ? trim((string) $client['lastname']) : '';
        $name  = trim($first . ' ' . $last);
        if ($name === '') {
            $name = isset($client['companyname']) ? (string) $client['companyname'] : '';
        }
        if ($name === '') {
            $name = 'WHMCS Client #' . (string) ($params['userid'] ?? '0');
        }

        $email = isset($client['email']) ? (string) $client['email'] : '';

        return [
            'email' => $email,
            'name'  => $name,
        ];
    }

    /**
     * Read the swarmz tenant_id stored on the service custom field.
     * Returns null if not present.
     */
    public static function getTenantId($serviceId): ?string
    {
        return self::readServiceCustomField((int) $serviceId, self::CUSTOM_FIELD_TENANT_ID);
    }

    /**
     * Read the dashboard URL stored on the service custom field.
     */
    public static function getDashboardUrl($serviceId): ?string
    {
        return self::readServiceCustomField((int) $serviceId, self::CUSTOM_FIELD_DASHBOARD_URL);
    }

    /**
     * Save tenant_id + dashboard_url onto the service custom fields.
     * Auto-creates the custom-field rows on first use (linked to the product).
     */
    public static function setTenantId($serviceId, string $tenantId, string $dashboardUrl, ?int $productId = null): void
    {
        $serviceId = (int) $serviceId;

        if ($productId === null) {
            // Look it up from tblhosting.packageid
            try {
                $row = Capsule::table('tblhosting')->where('id', $serviceId)->first(['packageid']);
                $productId = $row ? (int) $row->packageid : null;
            } catch (\Throwable $e) {
                $productId = null;
            }
        }

        if ($productId !== null && $productId > 0) {
            self::ensureProductCustomField($productId, self::CUSTOM_FIELD_TENANT_ID);
            self::ensureProductCustomField($productId, self::CUSTOM_FIELD_DASHBOARD_URL);
        }

        self::writeServiceCustomField($serviceId, self::CUSTOM_FIELD_TENANT_ID, $tenantId);
        self::writeServiceCustomField($serviceId, self::CUSTOM_FIELD_DASHBOARD_URL, $dashboardUrl);
    }

    /**
     * Cache the latest usage snapshot onto the service (as JSON) so the client
     * area can render instantly + correctly even before its first live
     * UsageUpdate of the day. Written by the daily reconciliation cron.
     *
     * @param int                  $serviceId
     * @param array<string,float>  $usage  { credits, ai, cloud }
     */
    public static function cacheUsage(int $serviceId, array $usage): void
    {
        $serviceId = (int) $serviceId;
        if ($serviceId <= 0) {
            return;
        }
        $payload = json_encode([
            'credits'   => isset($usage['credits']) ? (float) $usage['credits'] : 0.0,
            'ai'        => isset($usage['ai']) ? (float) $usage['ai'] : 0.0,
            'cloud'     => isset($usage['cloud']) ? (float) $usage['cloud'] : 0.0,
            'cached_at' => gmdate('c'),
        ], JSON_UNESCAPED_SLASHES);
        if ($payload === false) {
            return;
        }

        // Ensure the cache field exists on the service's product first.
        try {
            $row = Capsule::table('tblhosting')->where('id', $serviceId)->first(['packageid']);
            $productId = $row ? (int) $row->packageid : 0;
            if ($productId > 0) {
                self::ensureProductCustomField($productId, self::CUSTOM_FIELD_USAGE_CACHE);
            }
        } catch (\Throwable $e) {
            // best-effort
        }

        self::writeServiceCustomField($serviceId, self::CUSTOM_FIELD_USAGE_CACHE, $payload);
    }

    /**
     * Read the cached usage snapshot for a service, or null if none/invalid.
     *
     * @param int $serviceId
     * @return array{credits:float,ai:float,cloud:float,cached_at:?string}|null
     */
    public static function getCachedUsage(int $serviceId): ?array
    {
        $raw = self::readServiceCustomField((int) $serviceId, self::CUSTOM_FIELD_USAGE_CACHE);
        if ($raw === null) {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }
        return [
            'credits'   => isset($decoded['credits']) ? (float) $decoded['credits'] : 0.0,
            'ai'        => isset($decoded['ai']) ? (float) $decoded['ai'] : 0.0,
            'cloud'     => isset($decoded['cloud']) ? (float) $decoded['cloud'] : 0.0,
            'cached_at' => isset($decoded['cached_at']) ? (string) $decoded['cached_at'] : null,
        ];
    }

    /**
     * Resolve the swarmz API key for a service from its server's Password field
     * (the per-service source of truth), without a full $params bag. Used by
     * the cron, which fires outside the provisioning lifecycle.
     *
     * Returns '' when the service has no dedicated server password (the caller
     * then falls back to the host-wide addon key).
     */
    public static function resolveServiceServerKey(int $serviceId): string
    {
        try {
            $row = Capsule::table('tblhosting as h')
                ->leftJoin('tblservers as s', 's.id', '=', 'h.server')
                ->where('h.id', (int) $serviceId)
                ->first(['s.password as serverpassword']);
            if (!$row || empty($row->serverpassword)) {
                return '';
            }
            // tblservers.password is stored encrypted; decrypt via WHMCS localAPI
            // when available. If we can't decrypt, return '' and let the caller
            // fall back to the addon key rather than sending ciphertext.
            $enc = (string) $row->serverpassword;
            if (function_exists('localAPI')) {
                try {
                    $res = localAPI('DecryptPassword', ['password2' => $enc]);
                    if (isset($res['password']) && is_string($res['password']) && trim($res['password']) !== '') {
                        return trim($res['password']);
                    }
                } catch (\Throwable $e) {
                    // fall through to ''
                }
            }
            return '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Build an Api client for one service without a $params bag (hooks, the
     * addon's existing-customer resolver): the service's own server Password
     * first, then the Reseller Console key — the same resolution every other
     * out-of-lifecycle call (credit-pack grants, admin SSO) uses. Throws the
     * same actionable error makeApiClient() does when no key is configured.
     */
    public static function makeApiClientForService(int $serviceId): Api
    {
        $key = self::resolveServiceServerKey($serviceId);
        if ($key === '') {
            $key = self::addonApiKey();
        }
        if ($key === '') {
            throw new SwarmzTransportException(
                'No Swarmz API key configured. Paste your sk_live_… key into the '
                . 'server\'s Password field (Setup → Products/Services → Servers), '
                . 'or set it in the Swarmz Reseller Console addon.'
            );
        }
        $baseUrl = trim((string) self::addonSetting('API Base URL', ''));
        $baseUrl = $baseUrl !== '' ? rtrim($baseUrl, '/') : self::DEFAULT_API_BASE_URL;
        return new Api($key, $baseUrl);
    }

    // ---------------- Editor launches (v1.26.0) ----------------
    //
    // One row per service: when its editor was last opened by the customer
    // (the client-area launcher / WHMCS SSO button, and the addon's
    // existing-customer resolver). Read by the "recent" workspace policy so
    // a returning customer's storefront prompt lands in the workspace they
    // actually work in. Tiny, best-effort, additive — a write failure never
    // fails a launch.

    /** Launch-recency table (WHMCS convention: mod_<module>_…). */
    const LAUNCHES_TABLE = 'mod_swarmz_launches';

    /**
     * Create the launches table if missing. Idempotent and additive (guarded
     * by hasTable; never recreates or alters). Called from the addon's
     * activate/upgrade and lazily before every write.
     */
    public static function ensureLaunchesSchema(): void
    {
        try {
            $schema = Capsule::schema();
            if (!$schema->hasTable(self::LAUNCHES_TABLE)) {
                $schema->create(self::LAUNCHES_TABLE, function ($table) {
                    $table->unsignedInteger('serviceid')->primary();
                    $table->dateTime('last_launch_at');
                });
            }
        } catch (\Throwable $e) {
            // Schema plumbing is best-effort — a failure surfaces on first use.
        }
    }

    /** Upsert "service $serviceId was launched now". Never throws. */
    public static function recordLaunch(int $serviceId): void
    {
        if ($serviceId <= 0) {
            return;
        }
        // The browser that opens the editor from the client area is known to
        // the upgrade link from now on (see issueReturnProof()).
        self::issueReturnProofForService($serviceId);
        try {
            self::ensureLaunchesSchema();
            Capsule::table(self::LAUNCHES_TABLE)->updateOrInsert(
                ['serviceid' => $serviceId],
                ['last_launch_at' => date('Y-m-d H:i:s')]
            );
        } catch (\Throwable $e) {
            // best-effort — a launch must never fail over its own bookkeeping
        }
    }

    /**
     * serviceid => last_launch_at ("Y-m-d H:i:s") for the given services;
     * services never launched are absent. Empty on any read failure.
     *
     * @param int[] $serviceIds
     * @return array<int,string>
     */
    public static function lastLaunchMap(array $serviceIds): array
    {
        $ids = array_values(array_filter(array_map('intval', $serviceIds)));
        if (empty($ids)) {
            return [];
        }
        try {
            if (!Capsule::schema()->hasTable(self::LAUNCHES_TABLE)) {
                return [];
            }
            $out = [];
            $rows = Capsule::table(self::LAUNCHES_TABLE)->whereIn('serviceid', $ids)->get(['serviceid', 'last_launch_at']);
            foreach ($rows as $r) {
                $out[(int) $r->serviceid] = (string) $r->last_launch_at;
            }
            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Ensure a "hidden" product custom field exists on this product.
     * Returns the field id.
     *
     * The module's fields hold the workspace id and its links, so they are
     * always admin-only: a field that was created by hand and left visible to
     * customers is switched to admin-only and taken off the order form.
     */
    public static function ensureProductCustomField(int $productId, string $fieldName): int
    {
        $existing = Capsule::table('tblcustomfields')
            ->where('type', 'product')
            ->where('relid', $productId)
            ->where('fieldname', $fieldName)
            ->first(['id', 'adminonly', 'showorder']);

        if ($existing) {
            if ((string) ($existing->adminonly ?? '') !== 'on' || (string) ($existing->showorder ?? '') !== '') {
                try {
                    Capsule::table('tblcustomfields')->where('id', (int) $existing->id)
                        ->update(['adminonly' => 'on', 'showorder' => '']);
                } catch (\Throwable $e) {
                    // best-effort — the field stays usable either way
                }
            }
            return (int) $existing->id;
        }

        $id = Capsule::table('tblcustomfields')->insertGetId([
            'type'         => 'product',
            'relid'        => $productId,
            'fieldname'    => $fieldName,
            'fieldtype'    => 'text',
            'description'  => 'Managed by the Swarmz module — do not edit.',
            'fieldoptions' => '',
            'regexpr'      => '',
            'adminonly'    => 'on',
            'required'     => '',
            'showorder'    => '',
            'showinvoice'  => '',
            'sortorder'    => '0',
            'created_at'   => date('Y-m-d H:i:s'),
            'updated_at'   => date('Y-m-d H:i:s'),
        ]);
        return (int) $id;
    }

    /**
     * Read a service's custom-field value by field name.
     */
    public static function readServiceCustomField(int $serviceId, string $fieldName): ?string
    {
        try {
            $row = Capsule::table('tblcustomfieldsvalues')
                ->join('tblcustomfields', 'tblcustomfieldsvalues.fieldid', '=', 'tblcustomfields.id')
                ->where('tblcustomfields.type', 'product')
                ->where('tblcustomfields.fieldname', $fieldName)
                ->where('tblcustomfieldsvalues.relid', $serviceId)
                ->first(['tblcustomfieldsvalues.value']);
            if (!$row) {
                return null;
            }
            $value = (string) $row->value;
            return $value === '' ? null : $value;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Upsert a service's custom-field value (creates the value row if absent).
     * Field must already exist on the product (see ensureProductCustomField).
     */
    public static function writeServiceCustomField(int $serviceId, string $fieldName, string $value): void
    {
        try {
            // Resolve the field id by joining through the service's product.
            $field = Capsule::table('tblcustomfields')
                ->join('tblhosting', 'tblhosting.packageid', '=', 'tblcustomfields.relid')
                ->where('tblhosting.id', $serviceId)
                ->where('tblcustomfields.type', 'product')
                ->where('tblcustomfields.fieldname', $fieldName)
                ->first(['tblcustomfields.id as fieldid']);

            if (!$field) {
                return; // Caller should have ensureProductCustomField'd first.
            }

            $fieldId = (int) $field->fieldid;

            $existing = Capsule::table('tblcustomfieldsvalues')
                ->where('fieldid', $fieldId)
                ->where('relid', $serviceId)
                ->first(['id']);

            if ($existing) {
                Capsule::table('tblcustomfieldsvalues')
                    ->where('id', $existing->id)
                    ->update([
                        'value'      => $value,
                        'updated_at' => date('Y-m-d H:i:s'),
                    ]);
            } else {
                Capsule::table('tblcustomfieldsvalues')->insert([
                    'fieldid'    => $fieldId,
                    'relid'      => $serviceId,
                    'value'      => $value,
                    'created_at' => date('Y-m-d H:i:s'),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            }
        } catch (\Throwable $e) {
            // Custom field plumbing is best-effort — the swarmz side is the source of truth
            // via the external_ref idempotency key.
        }
    }

    /**
     * Convert a human-readable swarmz API error into the short string WHMCS expects.
     * Strips any accidental key leakage as defence-in-depth.
     */
    public static function formatError(\Throwable $e, ?string $maskedKey = null): string
    {
        $msg = $e->getMessage();
        if ($maskedKey !== null && $maskedKey !== '') {
            $msg = str_replace($maskedKey, '[redacted]', $msg);
        }
        // Belt-and-braces: scrub anything resembling an sk_live_/sk_test_ token.
        $msg = preg_replace('/sk_(live|test)_[A-Za-z0-9_\\-]+/', '[redacted]', (string) $msg) ?? '';
        if ($e instanceof SwarmzApiException) {
            return $msg !== '' ? $msg : 'Swarmz API error.';
        }
        return 'Swarmz: ' . ($msg !== '' ? $msg : get_class($e));
    }

    /**
     * The answer WHMCS shows the admin when a module command (Create,
     * Suspend, Unsuspend, Terminate, Change Package) fails: a plain sentence
     * that says what happened and what to do. The platform's own code stays
     * in the Module Log entry the caller writes. Answers that have no plain
     * sentence here fall back to formatError(). Never contains the API key.
     *
     * @param string      $action    CreateAccount | SuspendAccount | UnsuspendAccount | TerminateAccount | ChangePackage
     * @param \Throwable  $e
     * @param string|null $maskedKey
     */
    public static function lifecycleError(string $action, \Throwable $e, ?string $maskedKey = null): string
    {
        $what = [
            'CreateAccount'    => 'set up',
            'SuspendAccount'   => 'suspended',
            'UnsuspendAccount' => 'unsuspended',
            'TerminateAccount' => 'ended',
            'ChangePackage'    => 'moved to the new plan',
        ];
        $verb = $what[$action] ?? 'changed';
        if ($e instanceof SwarmzApiException) {
            $status = $e->getStatusCode();
            $code = strtolower($e->getErrorCode());
            if ($status === 410 || $code === 'terminated' || $code === 'workspace_terminated') {
                return 'The workspace of this service was already ended (Terminate), so it cannot be ' . $verb . '. '
                    . 'Place a new order for the product to give the customer a new workspace.';
            }
            if ($code === 'tenant_not_found' || $code === 'workspace_not_found' || $code === 'not_found' || $status === 404) {
                return 'This service has no workspace yet, so it cannot be ' . $verb . '. '
                    . 'Run Create (Module Commands) first; the Module Log shows why an earlier Create failed.';
            }
            if ($status === 401 || $status === 403 || $code === 'unauthorized' || $code === 'invalid_key' || $code === 'forbidden') {
                return 'The Swarmz API key was rejected, so nothing was ' . $verb . '. '
                    . 'Check the key under System Settings > Addon Modules > Swarmz Reseller Console > Configure.';
            }
            if ($status === 429 || $code === 'rate_limited') {
                return 'Too many requests reached the platform just now, so nothing was ' . $verb . '. Try again in a minute.';
            }
            if ($code === 'account_inactive') {
                return 'Your Swarmz partner account is not active, so nothing was ' . $verb . '. Contact Swarmz support.';
            }
            if ($code === 'invalid_plan' || $code === 'plan_not_found' || $code === 'unknown_plan') {
                return 'The plan selected on this product does not exist in your Swarmz account, so nothing was ' . $verb . '. '
                    . 'Choose another plan on the product\'s Module Settings tab.';
            }
            if ($status >= 500) {
                return 'The platform could not answer just now (error ' . $status . '), so nothing was ' . $verb . '. '
                    . 'Try again in a few minutes.';
            }
            return self::formatError($e, $maskedKey);
        }
        if ($e instanceof SwarmzTransportException && strpos($e->getMessage(), 'Network error') === 0) {
            return 'The platform could not be reached, so nothing was ' . $verb . '. Try again in a few minutes; '
                . 'the Module Log has the details.';
        }
        if ($e instanceof SwarmzTransportException && $e->getStatusCode() >= 500) {
            return 'The platform could not answer just now (error ' . $e->getStatusCode() . '), so nothing was ' . $verb . '. '
                . 'Try again in a few minutes.';
        }
        return self::formatError($e, $maskedKey);
    }

    // ---------------- Prompt-box bridge (addon-owned storage) ----------------
    //
    // The prompt-box intent table + logic live in the ADDON module
    // (modules/addons/swarmz/lib/PromptBox.php) because the capture endpoint
    // and checkout hooks are addon surfaces. The provisioning module only ever
    // needs two operations at CreateAccount time; both degrade to no-ops when
    // the addon isn't installed/activated (class or table absent).

    /** Load the addon's PromptBox class if the addon is installed. */
    private static function promptBoxAvailable(): bool
    {
        if (class_exists('\\WHMCS\\Module\\Addon\\Swarmz\\PromptBox')) {
            return true;
        }
        $path = __DIR__ . '/../../../addons/swarmz/lib/PromptBox.php';
        if (is_file($path)) {
            try {
                require_once $path;
            } catch (\Throwable $e) {
                return false;
            }
        }
        return class_exists('\\WHMCS\\Module\\Addon\\Swarmz\\PromptBox');
    }

    /**
     * The unused storefront prompt bound to this service (or null). Attached
     * to platform-create as `initial_prompt`.
     */
    public static function pendingPromptForService(int $serviceId): ?string
    {
        try {
            if (!self::promptBoxAvailable()) {
                return null;
            }
            return \WHMCS\Module\Addon\Swarmz\PromptBox::pendingPromptForService($serviceId);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Mark the service's prompt intent consumed after a successful provision. */
    public static function markPromptUsedForService(int $serviceId): void
    {
        try {
            if (!self::promptBoxAvailable()) {
                return;
            }
            \WHMCS\Module\Addon\Swarmz\PromptBox::markUsedForService($serviceId);
        } catch (\Throwable $e) {
            // best-effort
        }
    }

    /**
     * Apply the swarmz "0 / null = UNLIMITED" sentinel (decision D1) for the
     * capped entitlements (max_custom_domains, max_projects,
     * max_published_projects). Returns null for unlimited, or the positive cap.
     *
     * @param mixed $value
     * @return int|null  null = unlimited; positive int = hard cap
     */
    public static function unlimitedSentinel($value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $n = filter_var($value, FILTER_VALIDATE_INT);
        if ($n === false || $n <= 0) {
            return null;
        }
        return (int) $n;
    }

    // =========================================================================
    // Credit packs (v1.11.0) — grant Swarmz top-up credits for paid WHMCS
    // Product Addons the host mapped in the Reseller Console.
    //
    // Payment is the single grant trigger: every PAID invoice line of type
    // 'Addon' whose addon definition is mapped grants once, keyed on
    // (invoice, hosting-addon) — /platform-topup dedupes on that key, so
    // re-fired InvoicePaid hooks, the daily sweep, and CreateAccount's
    // catch-up can never double-grant. One-time addons grant once; recurring
    // addons re-grant on every paid renewal invoice.
    // =========================================================================

    /** Mapping table owned by the Reseller Console addon (CreditPacks lib). */
    const CREDIT_PACKS_TABLE = 'mod_swarmz_credit_packs';

    /**
     * addon definition id → ['credits' => int, 'pack_code' => string] for
     * every mapped pack ('' pack_code = hand-typed custom amount). Empty when
     * the console addon was never activated on ≥ 1.11.0 (no table) or nothing
     * is mapped. Read directly by table name so the server module never
     * depends on the addon module's code being loadable; pack_code is read
     * defensively (column ships in v1.19.0, the upgrade hook may not have
     * run yet).
     *
     * @return array<int,array{credits:int,pack_code:string}>
     */
    public static function creditPackMap(): array
    {
        try {
            if (!Capsule::schema()->hasTable(self::CREDIT_PACKS_TABLE)) {
                return [];
            }
            $map = [];
            foreach (Capsule::table(self::CREDIT_PACKS_TABLE)->get() as $r) {
                $credits = (int) $r->credits;
                if ($credits > 0) {
                    $map[(int) $r->addon_id] = [
                        'credits'   => $credits,
                        'pack_code' => isset($r->pack_code) ? (string) $r->pack_code : '',
                    ];
                }
            }
            return $map;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Re-sync the cached credits/name of pack-linked mappings from the
     * platform's pack catalog (platform-plans credit_packs). The plan builder
     * on Swarmz is the source of truth; the mapping table caches its numbers
     * so grants and the client panel never depend on a live catalog read.
     * A pack missing from the catalog — archived or deleted — keeps its last
     * known credits: an already-sold mapping must never silently stop
     * granting. Table-name access only (same contract as creditPackMap):
     * the server module never loads the addon module's code.
     *
     * @return int mappings updated
     */
    public static function refreshPackCatalogCache(Api $api): int
    {
        try {
            if (!Capsule::schema()->hasTable(self::CREDIT_PACKS_TABLE)) {
                return 0;
            }
            $rows = Capsule::table(self::CREDIT_PACKS_TABLE)->whereNotNull('pack_code')->get();
            if (count($rows) === 0) {
                return 0; // nothing pack-linked (or the column predates v1.19.0)
            }
            $byCode = [];
            foreach ($api->listCreditPacks() as $p) {
                $code = (string) ($p['code'] ?? '');
                $credits = (int) ($p['credits'] ?? 0);
                if ($code !== '' && $credits > 0) {
                    $byCode[$code] = ['credits' => $credits, 'name' => (string) ($p['name'] ?? '')];
                }
            }
            if (empty($byCode)) {
                return 0; // empty/unreachable catalog — keep the cache as-is
            }
            $changed = 0;
            foreach ($rows as $r) {
                $code = (string) ($r->pack_code ?? '');
                if ($code === '' || !isset($byCode[$code])) {
                    continue;
                }
                $cat = $byCode[$code];
                if ((int) $r->credits !== $cat['credits'] || (string) ($r->pack_name ?? '') !== $cat['name']) {
                    Capsule::table(self::CREDIT_PACKS_TABLE)->where('id', (int) $r->id)->update([
                        'credits'    => $cat['credits'],
                        'pack_name'  => $cat['name'] !== '' ? $cat['name'] : null,
                        'updated_at' => date('Y-m-d H:i:s'),
                    ]);
                    $changed++;
                }
            }
            return $changed;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Client-area "buy more credits" link for a service — the WHMCS addon
     * store page — or '' when there is nothing to sell: no mapped pack whose
     * addon is purchasable from the client-area store and assigned to this
     * service's product. tbladdons.packages is a comma-separated product-id
     * list ('' = none).
     *
     * Purchasable for an EXISTING customer means NOT `hidden` (the Hidden
     * checkbox) and not `retired`. `showorder` ("Show on Order Form") only
     * affects the initial checkout flow and is deliberately NOT required here
     * — gating on it hid the buy link for every addon that wasn't offered at
     * first order. Columns are read
     * defensively for older schemas.
     */
    public static function creditPackStoreUrl(int $serviceId): string
    {
        try {
            $map = self::creditPackMap();
            if (empty($map)) {
                return '';
            }
            $svc = Capsule::table('tblhosting')->where('id', $serviceId)->first(['packageid']);
            if (!$svc) {
                return '';
            }
            $pid = (string) ((int) $svc->packageid);
            $rows = Capsule::table('tbladdons')
                ->whereIn('id', array_keys($map))
                ->get();
            foreach ($rows as $r) {
                if (((int) ($r->hidden ?? 0)) === 1 || ((int) ($r->retired ?? 0)) === 1) {
                    continue; // not in the client-area store
                }
                $assigned = array_filter(array_map('trim', explode(',', (string) $r->packages)));
                if (in_array($pid, $assigned, true)) {
                    return 'cart.php?gid=addons';
                }
            }
            return '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Grant every mapped credit pack on a PAID invoice. Called from the
     * InvoicePaid hook. Best-effort per line; never throws.
     */
    public static function grantCreditPacksOnInvoice(int $invoiceId): void
    {
        $map = self::creditPackMap();
        if ($invoiceId <= 0 || empty($map)) {
            return;
        }
        try {
            // Addon lines carry the client's hosting-addon instance id in relid.
            $items = Capsule::table('tblinvoiceitems')
                ->where('invoiceid', $invoiceId)
                ->where('type', 'Addon')
                ->get(['relid']);
        } catch (\Throwable $e) {
            return;
        }
        foreach ($items as $item) {
            $haId = (int) $item->relid;
            if ($haId > 0) {
                self::grantOneCreditPack($invoiceId, $haId, $map);
            }
        }
    }

    /**
     * Catch-up for one service: grant any mapped packs on its RECENT paid
     * invoices (last 30 days). Covers the first-order race — the order's
     * invoice is often marked paid BEFORE CreateAccount has stored a tenant
     * id, so the InvoicePaid grant finds nothing to top up. CreateAccount
     * calls this right after provisioning, and the daily cron calls it for
     * every active service as a safety net. Idempotent end-to-end.
     *
     * Also covers INVOICE-LESS packs (v1.11.1): a free-cycle addon (or one an
     * admin added by hand) never produces an invoice, so the payment trigger
     * can never fire. Any ACTIVE mapped addon instance with no invoice line at
     * all, activated in the last 30 days, is granted once with the activation
     * key — same dedupe guarantees as the paid path.
     */
    public static function grantPaidCreditPacksForService(int $serviceId): void
    {
        $map = self::creditPackMap();
        if ($serviceId <= 0 || empty($map)) {
            return;
        }
        try {
            $haRows = Capsule::table('tblhostingaddons')
                ->where('hostingid', $serviceId)
                ->whereIn('addonid', array_keys($map))
                ->get();
            $haIds = [];
            $haById = [];
            foreach ($haRows as $r) {
                $haIds[] = (int) $r->id;
                $haById[(int) $r->id] = $r;
            }
            if (empty($haIds)) {
                return;
            }
            $since = date('Y-m-d', strtotime('-30 days'));
            $items = Capsule::table('tblinvoiceitems as ii')
                ->join('tblinvoices as i', 'i.id', '=', 'ii.invoiceid')
                ->where('ii.type', 'Addon')
                ->whereIn('ii.relid', $haIds)
                ->where('i.status', 'Paid')
                ->where('i.datepaid', '>=', $since . ' 00:00:00')
                ->get(['ii.invoiceid', 'ii.relid']);

            // Which instances have ANY invoice line (paid or not)? Those are
            // owned by the payment path; the rest are invoice-less.
            $invoiced = [];
            $anyLines = Capsule::table('tblinvoiceitems')
                ->where('type', 'Addon')
                ->whereIn('relid', $haIds)
                ->get(['relid']);
            foreach ($anyLines as $l) {
                $invoiced[(int) $l->relid] = true;
            }
        } catch (\Throwable $e) {
            return;
        }
        foreach ($items as $item) {
            self::grantOneCreditPack((int) $item->invoiceid, (int) $item->relid, $map);
        }
        foreach ($haById as $haId => $r) {
            if (isset($invoiced[$haId])) {
                continue;
            }
            if (strtolower((string) ($r->status ?? '')) !== 'active') {
                continue; // grant only once the addon is actually activated
            }
            $reg = (string) ($r->regdate ?? '');
            if ($reg === '' || strpos($reg, '0000-00-00') === 0 || substr($reg, 0, 10) < $since) {
                continue; // same 30-day window as the paid sweep
            }
            self::grantOneCreditPack(0, $haId, $map);
        }
    }

    /**
     * Grant a single credit-pack line. Resolves the parent service → tenant +
     * key, and posts /platform-topup with a deterministic idempotency key the
     * platform dedupes on, so every caller path is repeat-safe:
     *
     *   - paid invoice line  → `whmcs-inv<invoice>-ha<hostingaddon>`
     *     (recurring packs re-grant because each renewal is a NEW invoice id)
     *   - invoice-less pack  → pass $invoiceId = 0 → `whmcs-ha<hostingaddon>-act`
     *     (free-cycle / admin-added: grants exactly once, on activation)
     *
     * @param int            $invoiceId paid invoice id, or 0 for an
     *                                  activation-keyed invoice-less grant
     * @param array<int,int> $map       addon definition id → credits
     */
    public static function grantOneCreditPack(int $invoiceId, int $haId, array $map): void
    {
        try {
            $ha = Capsule::table('tblhostingaddons')
                ->where('id', $haId)
                ->first(['id', 'addonid', 'hostingid', 'orderid']);
            if (!$ha) {
                return;
            }
            $entry = $map[(int) $ha->addonid] ?? null;
            $credits = is_array($entry) ? (int) ($entry['credits'] ?? 0) : 0;
            if ($credits <= 0) {
                return; // not a mapped pack
            }
            $packCode = is_array($entry) ? (string) ($entry['pack_code'] ?? '') : '';
            $serviceId = (int) $ha->hostingid;

            // A pack the CUSTOMER ordered (it has an order id) for nothing —
            // no invoice, or an invoice line of 0.00 — is a one-off per
            // service: only the first instance of that addon on the service
            // (the lowest id, whatever its status) grants. Instances an
            // admin adds by hand (no order) keep granting once each, as
            // before.
            if ((int) ($ha->orderid ?? 0) > 0
                && ($invoiceId <= 0 || self::invoiceLineIsFree($invoiceId, $haId))
                && !self::isFirstPackInstance($serviceId, (int) $ha->addonid, $haId)) {
                self::creditPackLog('CreditPack.Skipped', [
                    'hostingaddon' => $haId, 'serviceid' => $serviceId,
                ], ['note' => 'this pack was already added to the service once']);
                return;
            }
            $tenantId = self::getTenantId($serviceId);
            if ($tenantId === null || $tenantId === '') {
                // Not provisioned yet — the CreateAccount catch-up / daily
                // sweep re-runs this idempotently once the tenant exists.
                self::creditPackLog('CreditPack.Deferred', [
                    'invoiceid' => $invoiceId, 'hostingaddon' => $haId, 'serviceid' => $serviceId,
                ], ['note' => 'service has no tenant id yet']);
                return;
            }

            // Per-service key (server Password) → fall back to the addon key.
            $key = self::resolveServiceServerKey($serviceId);
            if ($key === '') {
                $key = self::addonApiKey();
            }
            if ($key === '') {
                self::creditPackLog('CreditPack.NoKey', ['serviceid' => $serviceId], ['note' => 'no API key configured']);
                return;
            }
            $baseUrl = trim((string) self::addonSetting('API Base URL', ''));
            $baseUrl = $baseUrl !== '' ? rtrim($baseUrl, '/') : self::DEFAULT_API_BASE_URL;

            $api = new Api($key, $baseUrl);
            $body = [
                'tenant_id'       => $tenantId,
                'amount'          => $credits,
                'idempotency_key' => $invoiceId > 0
                    ? 'whmcs-inv' . $invoiceId . '-ha' . $haId
                    : 'whmcs-ha' . $haId . '-act',
            ];
            // Attribution only — tells the platform WHICH partner-defined pack
            // this grant sold as (the dashboard counts sales per pack). The
            // amount above remains authoritative; older platforms ignore it.
            if ($packCode !== '') {
                $body['pack_code'] = $packCode;
            }
            $result = $api->postPlatform('platform-topup', $body);
            self::creditPackLog('CreditPack.Granted', $body + ['serviceid' => $serviceId], $result['body'] ?? []);
        } catch (SwarmzApiException $e) {
            // 409 suspended / 410 terminated / 5xx — log and move on; the daily
            // sweep retries idempotently while the invoice stays recent.
            self::creditPackLog('CreditPack.Failed', [
                'invoiceid' => $invoiceId, 'hostingaddon' => $haId,
            ], ['status' => $e->getStatusCode(), 'error' => $e->getErrorCode()]);
        } catch (\Throwable $e) {
            self::creditPackLog('CreditPack.Failed', [
                'invoiceid' => $invoiceId, 'hostingaddon' => $haId,
            ], ['error' => $e->getMessage()]);
        }
    }

    /**
     * True when $serviceId already carries an instance of addon $addonId —
     * other than $exceptHaId. Instances marked Fraud never count; Pending
     * ones count only with $includePending (the order button), not for the
     * grant itself, where the first instance to activate is the one that
     * grants. Used to keep a pack that costs nothing to one per service. A
     * read failure answers true, so nothing is given away on a doubt.
     */
    public static function freePackClaimed(int $serviceId, int $addonId, int $exceptHaId = 0, bool $includePending = false): bool
    {
        if ($serviceId <= 0 || $addonId <= 0) {
            return false;
        }
        try {
            $q = Capsule::table('tblhostingaddons')
                ->where('hostingid', $serviceId)
                ->where('addonid', $addonId)
                ->whereNotIn('status', $includePending ? ['Fraud'] : ['Pending', 'Fraud']);
            if ($exceptHaId > 0) {
                $q->where('id', '<>', $exceptHaId);
            }
            return $q->exists();
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * Whether the person signed in right now may do $permission on the
     * client account in this session (WHMCS 8 Users & Accounts: a client
     * account can have several users, each with its own permissions —
     * 'productsso' to sign in to a product, 'orders' to place an order).
     * The account owner may always; another user only with that permission.
     * Where WHMCS does not say which user is signed in, an account with a
     * single login is that login's (WHMCS versions without separate users
     * always are); an account with several users is refused.
     */
    public static function sessionUserMay(string $permission): bool
    {
        $user = null;
        $client = null;
        try {
            if (class_exists('\\WHMCS\\Authentication\\CurrentUser')) {
                $current = new \WHMCS\Authentication\CurrentUser();
                $user = $current->user();
                $client = $current->client();
            }
        } catch (\Throwable $e) {
            $user = null;
            $client = null;
        }
        if (!$user || !$client) {
            $clientId = isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : 0;
            return $clientId > 0 && !self::clientHasSeveralUsers($clientId);
        }
        try {
            if (method_exists($client, 'authedUserIsOwner') && $client->authedUserIsOwner()) {
                return true;
            }
            $owner = method_exists($client, 'owner') ? $client->owner() : null;
            if ($owner && (int) $owner->id === (int) $user->id) {
                return true;
            }
        } catch (\Throwable $e) {
            // the account's user table below answers instead
        }
        return self::userMayOnClient((int) $user->id, (int) $client->id, $permission);
    }

    /**
     * Whether user $userId may do $permission on client account $clientId.
     * Read from the account's own user table (tblusers_clients: one row per
     * user of the account, with the owner flag and that user's permission
     * list), then — if that row cannot be read — from WHMCS's
     * GetUserPermissions API. The owner may always. A user who is not
     * linked to the account, or whose permissions cannot be read either
     * way, may not.
     */
    public static function userMayOnClient(int $userId, int $clientId, string $permission): bool
    {
        $permission = strtolower(trim($permission));
        if ($userId <= 0 || $clientId <= 0 || $permission === '') {
            return false;
        }
        try {
            $row = Capsule::table('tblusers_clients')
                ->where('auth_user_id', $userId)
                ->where('client_id', $clientId)
                ->first();
            if ($row) {
                if ((int) ($row->owner ?? 0) === 1) {
                    return true;
                }
                return in_array($permission, self::permissionList($row->permissions ?? ''), true);
            }
        } catch (\Throwable $e) {
            // fall through to the API
        }
        try {
            if (function_exists('localAPI')) {
                $resp = localAPI('GetUserPermissions', ['user_id' => $userId, 'client_id' => $clientId]);
                if (is_array($resp) && ($resp['result'] ?? '') === 'success') {
                    return in_array($permission, self::permissionList($resp['permissions'] ?? []), true);
                }
            }
        } catch (\Throwable $e) {
            // refused below
        }
        return false;
    }

    /**
     * A permission list as WHMCS stores or returns it — a comma-separated
     * string, a JSON array, or a (nested) array — as lower-case names.
     *
     * @param mixed $raw
     * @return string[]
     */
    public static function permissionList($raw): array
    {
        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed !== '' && ($trimmed[0] === '[' || $trimmed[0] === '{')) {
                $decoded = json_decode($trimmed, true);
                if (is_array($decoded)) {
                    $raw = $decoded;
                }
            }
        }
        $out = [];
        $walk = static function ($v) use (&$walk, &$out): void {
            if (is_array($v)) {
                foreach ($v as $item) {
                    $walk($item);
                }
            } elseif (is_string($v)) {
                foreach (explode(',', $v) as $p) {
                    $p = strtolower(trim($p));
                    if ($p !== '') {
                        $out[] = $p;
                    }
                }
            }
        };
        $walk($raw);
        return array_values(array_unique($out));
    }

    /**
     * True when more than one user can sign in to client account $clientId
     * (WHMCS 8 Users & Accounts). WHMCS versions without separate users have
     * one login per account. A lookup that fails answers true, and so does a
     * WHMCS that has separate users but not the table this reads.
     */
    public static function clientHasSeveralUsers(int $clientId): bool
    {
        if ($clientId <= 0) {
            return true;
        }
        try {
            if (!Capsule::schema()->hasTable('tblusers_clients')) {
                return class_exists('\\WHMCS\\Authentication\\CurrentUser');
            }
            return Capsule::table('tblusers_clients')->where('client_id', $clientId)->count() > 1;
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * True when this browser has no WHMCS login of any kind: no client
     * account, no user, no admin. A doubt answers false.
     */
    public static function browserHasNoLogin(): bool
    {
        if (!empty($_SESSION['uid']) || !empty($_SESSION['adminid'])) {
            return false;
        }
        try {
            if (class_exists('\\WHMCS\\Authentication\\CurrentUser')) {
                $current = new \WHMCS\Authentication\CurrentUser();
                if ($current->user() || $current->client()) {
                    return false;
                }
                if (method_exists($current, 'admin') && $current->admin()) {
                    return false;
                }
            }
        } catch (\Throwable $e) {
            return false;
        }
        return true;
    }

    /**
     * Take the database's named lock for $name (waits up to $waitSeconds).
     * It is released by releaseLock(), or when the request ends. False when
     * it is held elsewhere or cannot be asked for.
     */
    public static function acquireLock(string $name, int $waitSeconds = 10): bool
    {
        try {
            $row = Capsule::connection()->selectOne('SELECT GET_LOCK(?, ?) AS l', [self::lockName($name), $waitSeconds]);
            return $row && (int) ($row->l ?? 0) === 1;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function releaseLock(string $name): void
    {
        try {
            Capsule::connection()->selectOne('SELECT RELEASE_LOCK(?) AS l', [self::lockName($name)]);
        } catch (\Throwable $e) {
            // it ends with the request
        }
    }

    /**
     * "swz_<database>_<name>": named locks are shared by every database on
     * the server, so the name carries this install's own.
     */
    private static function lockName(string $name): string
    {
        $db = '';
        try {
            $conn = Capsule::connection();
            if (method_exists($conn, 'getDatabaseName')) {
                $db = (string) $conn->getDatabaseName();
            }
        } catch (\Throwable $e) {
            $db = '';
        }
        return substr('swz_' . ($db !== '' ? substr(md5($db), 0, 8) . '_' : '') . $name, 0, 64);
    }

    /**
     * True when hosting-addon $haId is the first instance of addon $addonId
     * on service $serviceId: no other instance there has a lower id
     * (instances marked Fraud never count). The same answer for every
     * request, in whatever order instances are paid or activated. A read
     * failure answers false.
     */
    public static function isFirstPackInstance(int $serviceId, int $addonId, int $haId): bool
    {
        if ($serviceId <= 0 || $addonId <= 0 || $haId <= 0) {
            return false;
        }
        try {
            return !Capsule::table('tblhostingaddons')
                ->where('hostingid', $serviceId)
                ->where('addonid', $addonId)
                ->where('id', '<', $haId)
                ->whereNotIn('status', ['Fraud'])
                ->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * True when hosting-addon $haId's line on invoice $invoiceId comes to
     * nothing. A line that cannot be read answers true.
     */
    /**
     * True when invoice $invoiceId asks for nothing: its total is 0.00.
     * WHMCS 9 writes such an invoice for an order that costs nothing and
     * settles it at once, without a payment. A read failure answers false,
     * so the customer is shown the invoice.
     */
    public static function invoiceHasNothingToPay(int $invoiceId): bool
    {
        if ($invoiceId <= 0) {
            return false;
        }
        try {
            $row = Capsule::table('tblinvoices')->where('id', $invoiceId)->first(['total']);
            return $row !== null && (float) ($row->total ?? 0) <= 0.0;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function invoiceLineIsFree(int $invoiceId, int $haId): bool
    {
        try {
            $lines = Capsule::table('tblinvoiceitems')
                ->where('invoiceid', $invoiceId)
                ->where('type', 'Addon')
                ->where('relid', $haId)
                ->get(['amount']);
            $total = 0.0;
            $n = 0;
            foreach ($lines as $line) {
                $total += (float) ($line->amount ?? 0);
                $n++;
            }
            return $n === 0 || $total <= 0.0;
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * The session's form token for a hidden "token" field ('' when WHMCS
     * gives none): what check_token() compares a posted form against.
     */
    public static function formToken(): string
    {
        try {
            if (function_exists('generate_token')) {
                $t = generate_token('plain');
                if (is_string($t) && preg_match('/^[A-Za-z0-9]{16,128}$/', $t)) {
                    return $t;
                }
            }
        } catch (\Throwable $e) {
            // none
        }
        return '';
    }

    /** Module-log wrapper for pack grants. */
    private static function creditPackLog(string $action, $request, $response): void
    {
        self::moduleLog($action, $request, $response);
    }

    /**
     * Field names whose values are left out of the Module Log wherever they
     * appear in a logged request or response: sign-in links and tokens (they
     * work like a password until they are used or expire), passwords, and
     * the customer's own prompt text.
     */
    private const LOG_OMIT_KEYS = [
        'redirectto', 'redirect', 'redirect_url', 'sso_url', 'login_url',
        'access_token', 'token', 'password', 'password2', 'serverpassword',
        'serveraccesshash', 'initial_prompt', 'prompt',
    ];

    /**
     * The one Module Log writer every module file goes through: leaves out
     * the LOG_OMIT_KEYS fields and masks every API key handled in this
     * process (Api::redactions()) before WHMCS stores the request/response in
     * tblmodulelog. Never throws — logging must not break a hook, cron pass
     * or page.
     *
     * @param string $action
     * @param mixed  $request
     * @param mixed  $response
     */
    public static function moduleLog(string $action, $request, $response): void
    {
        if (!function_exists('logModuleCall')) {
            return; // Loaded outside WHMCS (CLI tests).
        }
        try {
            $request = self::scrubForLog($request);
            $response = self::scrubForLog($response);
            logModuleCall('swarmz', $action, $request, $response, $response, Api::redactions());
        } catch (\Throwable $e) {
            // never break the caller over logging
        }
    }

    /**
     * A copy of $value with every LOG_OMIT_KEYS field replaced by a
     * placeholder, at any depth. Anything that is not an array is returned
     * unchanged.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function scrubForLog($value, int $depth = 0)
    {
        if (!is_array($value) || $depth > 8) {
            return $value;
        }
        $out = [];
        foreach ($value as $k => $v) {
            if (is_string($k) && in_array(strtolower($k), self::LOG_OMIT_KEYS, true)
                && $v !== null && $v !== '' && !is_bool($v)) {
                $out[$k] = '[omitted]';
                continue;
            }
            $out[$k] = self::scrubForLog($v, $depth + 1);
        }
        return $out;
    }

    /**
     * The part of a WHMCS $params bag that is safe and useful in the Module
     * Log. The bag itself carries `serverpassword` (the API key), the service
     * password, the client's contact details and the whole service model, so it
     * is never logged as-is.
     *
     * @param array $params
     * @return array
     */
    public static function paramsForLog(array $params): array
    {
        $out = [];
        foreach (['action', 'serviceid', 'userid', 'pid', 'serverid', 'serverhostname', 'domain', 'status', 'moduletype'] as $k) {
            if (isset($params[$k]) && is_scalar($params[$k])) {
                $out[$k] = $params[$k];
            }
        }
        if (isset($params['configoptions']) && is_array($params['configoptions'])) {
            $out['configoptions'] = array_filter($params['configoptions'], 'is_scalar');
        }
        return $out;
    }

}
