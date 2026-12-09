<?php
/**
 * Swarmz WHMCS Module — Frictionless (express) onboarding.
 *
 * Turns a Prompt Box submission into a signed-in, provisioning workspace in
 * one server round-trip: a WHMCS client is created from just an email +
 * password (AddClient, skipvalidation), a $0 order on the widget's product
 * is placed and accepted (AddOrder + AcceptOrder, autosetup), the visitor's
 * prompt is bound to the resulting service BEFORE provisioning runs (so
 * CreateAccount's normal pendingPromptForService() lookup finds it), and a
 * fresh platform-sso redirect sends the visitor straight into the builder.
 *
 * Gated behind Helpers::expressSignupEnabled() (Reseller Console → Prompt
 * Box → Frictionless onboarding), DEFAULT OFF. promptbox.php's a=express
 * branch is a thin HTTP adapter around run() below: it decodes the request,
 * calls run(), and translates the result into the JSON contract documented
 * there. Every dependency on the outside world — WHMCS's localAPI() and the
 * platform-sso HTTP call — is injected via $ctx so this class (and the whole
 * sequence) can be driven offline by test/express-harness.php against real
 * PromptBox/Helpers code, with only those two boundaries faked.
 *
 * @copyright Swarmz Labs Ltd.
 * @license MIT
 */

namespace WHMCS\Module\Addon\Swarmz;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('You cannot access this file directly.');
}

require_once __DIR__ . '/PromptBox.php';

// Reuse the provisioning (server) module's Api client + the settings readers
// it shares with the console (same optional cross-module dependency
// Console.php has, same relative path). Absent server module → the class
// below still loads; expressSignupEnabled() then has no class to read from,
// so the gate stays closed rather than fataling.
$swarmzServerLib = __DIR__ . '/../../../servers/swarmz/lib';
if (is_file($swarmzServerLib . '/Api.php')) {
    require_once $swarmzServerLib . '/Exceptions.php';
    require_once $swarmzServerLib . '/Api.php';
    require_once $swarmzServerLib . '/Helpers.php';
}

class ExpressSignup
{
    /** HTTP status the public endpoint sends for each error code run() returns. */
    const HTTP_STATUS = [
        'express_disabled'    => 403,
        'empty_prompt'        => 422,
        'unknown_product'     => 422,
        'checkout_required'   => 422,
        'invalid_email'       => 422,
        'weak_password'       => 422,
        'tos_required'        => 422,
        'rate_limited'        => 429,
        'site_not_allowed'    => 403,
        'storage_unavailable' => 422,
        'account_exists'      => 409,
        'signup_failed'       => 422,
        'order_failed'        => 422,
    ];

    /**
     * Run the express-signup flow.
     *
     * @param array $input Decoded request body PLUS 'ip' (the adapter reads
     *                      REMOTE_ADDR — never trust an IP from the body
     *                      itself): { prompt, pid, email, password, tos?, ip }.
     * @param array $ctx   Injectable callables, all optional:
     *                        'localApi' => function(string $action, array $params): array
     *                        'sso'      => function(string $externalRef): ?string
     *                      Missing keys fall back to the real WHMCS localAPI()
     *                      and a real platform-sso mint via the addon's
     *                      configured API key.
     * @return array {ok:true, redirect:string} or {ok:false, error:string}
     *         (error is one of the keys of self::HTTP_STATUS).
     */
    public static function run(array $input, array $ctx = []): array
    {
        try {
            return self::execute($input, $ctx + self::defaultContext());
        } catch (\Throwable $e) {
            // A stray fault anywhere below must never surface as a raw 500 to
            // an unauthenticated public endpoint.
            self::log('ExpressSignup.Fatal', [], [
                'error' => $e->getMessage(),
                // Names the code that actually threw — with third-party hooks
                // running inside WHMCS API calls, this is how a host
                // identifies the culprit module.
                'thrown_at' => $e->getFile() . ':' . $e->getLine(),
            ]);
            return self::fail('signup_failed');
        }
    }

    /**
     * @param array $input
     * @param array $ctx    Already merged with the real-implementation defaults.
     * @return array
     */
    private static function execute(array $input, array $ctx): array
    {
        $serverHelpersAvailable = class_exists('\\WHMCS\\Module\\Server\\Swarmz\\Helpers');

        // a. Gate — server-side, never UI-only. No server module → no class
        // to read the setting from → treated as off.
        if (!$serverHelpersAvailable || !\WHMCS\Module\Server\Swarmz\Helpers::expressSignupEnabled()) {
            return self::fail('express_disabled');
        }
        // WHMCS's own "Allow Client Registration" switch applies here too: a
        // store that takes no new sign-ups takes none through this endpoint.
        if (!self::clientRegistrationAllowed()) {
            return self::fail('express_disabled');
        }

        // b. Validate.
        $prompt = isset($input['prompt']) && is_string($input['prompt']) ? trim($input['prompt']) : '';
        if ($prompt === '' || self::charLen($prompt) > PromptBox::PROMPT_MAX_CHARS) {
            return self::fail('empty_prompt');
        }

        $pid = isset($input['pid']) && is_numeric($input['pid']) ? (int) $input['pid'] : 0;
        if ($pid <= 0 || !PromptBox::isSwarmzProduct($pid) || !self::isOrderableProduct($pid)) {
            return self::fail('unknown_product');
        }
        // This flow accepts and provisions the order with no payment step, so
        // it only ever runs for a product that costs nothing and that the
        // store chose for it. Every other product goes through the normal
        // checkout — the widget hands the visitor over to the cart on this
        // answer.
        if (!self::isExpressProduct($pid)) {
            return self::fail('checkout_required');
        }

        $email = isset($input['email']) && is_string($input['email']) ? trim($input['email']) : '';
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return self::fail('invalid_email');
        }

        $password = isset($input['password']) && is_string($input['password']) ? $input['password'] : '';
        // Floor is a console setting (Helpers::expressMinPassword(), default
        // 8, always clamped 6..64 — WHMCS-side strength is bypassed by
        // skipvalidation, so this is the only floor that applies) AND a
        // ceiling (never relay an unbounded blob into a live AddClient call —
        // mirrors PROMPT_MAX_CHARS on the prompt). WHMCS 9.0 itself caps
        // new-user passwords at 100 chars; 256 is a safe headroom and is NOT
        // console-configurable. A password that is nothing but whitespace or
        // control bytes can satisfy the length floor without being a real
        // password, so that's rejected too.
        $minPassword = \WHMCS\Module\Server\Swarmz\Helpers::expressMinPassword();
        $passLen = strlen($password);
        if ($passLen < $minPassword || $passLen > 256 || self::isUnusablePassword($password)) {
            return self::fail('weak_password');
        }

        $tosUrl = \WHMCS\Module\Server\Swarmz\Helpers::expressTosUrl();
        if ($tosUrl !== '' && empty($input['tos'])) {
            return self::fail('tos_required');
        }

        $ip = isset($input['ip']) && is_string($input['ip']) ? $input['ip'] : '';

        // c. Rate limit — a stricter, separate ceiling than the plain intent
        // endpoint (an express attempt also hits the WHMCS client DB and can
        // create a client + an order). Counted from a dedicated attempt log,
        // NOT from intent rows: an intent is written only on a *successful*
        // signup, so counting those would let an attacker loop a known email
        // (which 409s before any intent is written) past the ceiling forever.
        // Record this attempt up front, before the duplicate-email API call it
        // is meant to throttle, and count AFTER recording: requests arriving
        // at the same moment each see the others' rows, so a burst cannot
        // slip past the ceiling together. The returned row id is this
        // request's diagnostics handle: every exit from here on attaches its
        // outcome to it (finishAttempt()) so a host can see WHY a signup
        // failed even though logModuleCall never fires from this public,
        // unauthenticated endpoint.
        $attemptId = PromptBox::recordExpressAttempt($ip);
        try {
            $recent = PromptBox::countExpressAttempts($ip, 3600);
        } catch (\Throwable $e) {
            return self::fail('storage_unavailable');
        }
        if ($attemptId <= 0 || $recent > PromptBox::EXPRESS_RATE_LIMIT_PER_HOUR) {
            PromptBox::finishExpressAttempt($attemptId, 'rate_limited');
            return self::fail($attemptId <= 0 ? 'storage_unavailable' : 'rate_limited');
        }
        // A second ceiling that does not depend on the visitor's address:
        // the number of sign-ups this store takes per hour from everyone
        // together. Above it the visitor goes through the cart, as with a
        // plan that has a price.
        try {
            $everyone = PromptBox::countExpressAttemptsAll(3600);
        } catch (\Throwable $e) {
            return self::fail('storage_unavailable');
        }
        $ceiling = PromptBox::serverLibCurrent() ? \WHMCS\Module\Server\Swarmz\Helpers::expressHourlyCeiling() : 60;
        if ($everyone > $ceiling) {
            PromptBox::finishExpressAttempt($attemptId, 'hourly_ceiling');
            return self::fail('checkout_required');
        }

        try {
            // d. Duplicate email — we deliberately do NOT auto-login an
            // existing account; the widget offers a "log in" link instead.
            $dup = $ctx['localApi']('GetClientsDetails', ['email' => $email]);
            if (is_array($dup) && ($dup['result'] ?? '') === 'success') {
                self::finishAttempt($attemptId, $email, 'account_exists');
                return self::fail('account_exists');
            }

            // e. Create the WHMCS client from email + password alone. Both
            // names are non-empty: skipvalidation waives most required
            // fields but NOT firstname/lastname (WHMCS enforces those
            // unconditionally), so an empty lastname would make AddClient
            // fail. lastname carries a generic placeholder the customer can
            // correct later at their first upgrade.
            $addClientParams = [
                'email'          => $email,
                'password2'      => $password,
                'firstname'      => self::deriveFirstName($email),
                'lastname'       => 'Account',
                'skipvalidation' => true,
            ];
            $addResp = $ctx['localApi']('AddClient', $addClientParams);
            self::log('ExpressSignup.AddClient', $addClientParams, is_array($addResp) ? $addResp : []);
            $clientId = (is_array($addResp) && ($addResp['result'] ?? '') === 'success')
                ? (int) ($addResp['clientid'] ?? 0)
                : 0;
            if ($clientId <= 0) {
                // WHMCS 8 splits CLIENTS from USERS: deleting a client leaves
                // its user (and email) behind, so the GetClientsDetails
                // pre-check above can miss and AddClient then refuses with
                // "A user already exists with that email address". Surface
                // that as the clean account_exists state (the widget's
                // "welcome back — log in") instead of a generic failure.
                $addMsg = is_array($addResp) ? strtolower((string) ($addResp['message'] ?? '')) : '';
                if (strpos($addMsg, 'already exist') !== false || strpos($addMsg, 'already in use') !== false) {
                    self::finishAttempt($attemptId, $email, 'account_exists');
                    return self::fail('account_exists');
                }
                // Otherwise: WHMCS's real failure reason is in the log line
                // above (redacted of the password); the browser gets a
                // generic code only.
                self::finishAttempt($attemptId, $email, 'addclient_failed');
                return self::fail('signup_failed');
            }

            // f. Create the prompt intent AFTER the client exists, so an
            // abandoned validation failure never burns an intent row beyond
            // the rate check above. Best-effort: a lost prompt must never
            // block account creation — the customer still gets a working
            // workspace, just not one already building their idea.
            $token = null;
            try {
                [$intentOk, $tokenOrError] = PromptBox::createIntent($prompt, $pid, $ip);
                if ($intentOk) {
                    $token = $tokenOrError;
                }
            } catch (\Throwable $e) {
                // fall through with $token === null
            }

            // g. Place the order. Only a free product gets this far (see
            // the checks at the top), so it completes with nothing to pay.
            // AddOrder requires a real gateway even for a $0 order, and this
            // endpoint has no existing service to inherit one from — so a
            // store with no active gateway can't complete express signup.
            // Fail clearly rather than let WHMCS reject the order with an
            // opaque message.
            $paymentMethod = self::resolvePaymentMethod();
            if ($paymentMethod === '') {
                self::log('ExpressSignup.NoGateway', ['clientid' => $clientId], ['note' => 'no active payment gateway configured']);
                self::finishAttempt($attemptId, $email, 'no_gateway');
                return self::fail('order_failed');
            }
            $cycle = self::resolveBillingCycle($pid);
            $orderParams = [
                'clientid'       => $clientId,
                'paymentmethod'  => $paymentMethod,
                'pid'            => [$pid],
                'billingcycle'   => [$cycle],
                'noinvoiceemail' => true,
                'noemail'        => true,
            ];
            $orderResp = $ctx['localApi']('AddOrder', $orderParams);
            self::log('ExpressSignup.AddOrder', $orderParams, is_array($orderResp) ? $orderResp : []);
            $orderResp = is_array($orderResp) ? $orderResp : [];
            // order_failed is reserved for a genuine AddOrder failure (this
            // check) or no usable orderid (the next one) — NEVER for a
            // downstream serviceId-resolution miss. Once the order exists,
            // AcceptOrder always runs (see (j)): a Pending order must never
            // be the outcome of a "successful" express signup.
            $orderId = (is_array($orderResp) && ($orderResp['result'] ?? '') === 'success')
                ? (int) ($orderResp['orderid'] ?? 0)
                : 0;
            if ($orderId <= 0) {
                // AddOrder can die AFTER creating the order rows: order-time
                // hooks and gateway modules run inside it, and a third-party
                // throw there surfaces as an error/thrown return with the
                // order already in tblorders (seen in the wild). Recover the
                // just-placed order for THIS brand-new client instead of
                // stranding it Pending.
                $orderId = self::recoverJustPlacedOrder($clientId);
                if ($orderId > 0) {
                    self::log('ExpressSignup.AddOrderRecovered', ['clientid' => $clientId], ['orderid' => $orderId]);
                } else {
                    self::finishAttempt($attemptId, $email, 'addorder_failed');
                    return self::fail('order_failed');
                }
            }

            // A free product's order comes to nothing. If this one carries
            // a charge after all (a priced option, a fee another module
            // added), nothing is set up here: the order is cancelled and the
            // visitor finishes in the cart.
            if (self::orderIsCharged($orderResp, $orderId)) {
                try {
                    $cancelResp = $ctx['localApi']('CancelOrder', ['orderid' => $orderId, 'noemail' => true]);
                    self::log('ExpressSignup.ChargedOrderCancelled', ['orderid' => $orderId], is_array($cancelResp) ? $cancelResp : []);
                } catch (\Throwable $e) {
                    self::log('ExpressSignup.ChargedOrderCancelled', ['orderid' => $orderId], ['error' => $e->getMessage()]);
                }
                self::finishAttempt($attemptId, $email, 'checkout_required');
                return self::fail('checkout_required');
            }

            // h. Resolve the service id the order provisions. AddOrder's
            // response shape varies across WHMCS 8.13.3 installs, so this
            // tries four fallback tiers (see resolveServiceId) before giving
            // up. A miss here NEVER fails the signup — the order already
            // exists, so we always go on to accept it (j); a miss only means
            // the prompt can't be pre-bound, and we retry the resolve once
            // more after acceptance, once tblhosting is guaranteed populated.
            $serviceId = self::resolveServiceId($orderResp, $orderId, $clientId, $pid);

            // i. Bind the prompt BEFORE provisioning, when we already know
            // the service. No browser session exists for this journey, so
            // the ClientAreaPage/AfterShoppingCartCheckout hooks never fire —
            // this explicit bind is what makes CreateAccount's
            // pendingPromptForService() lookup work. Nothing to bind yet if
            // $serviceId is still 0 — the workspace still provisions, just
            // without the prompt auto-starting.
            if ($token !== null && $serviceId > 0) {
                try {
                    PromptBox::bindToService($token, $serviceId, $orderId);
                } catch (\Throwable $e) {
                    // best-effort — see (f).
                }
            }

            // j. Accept the order. autosetup forces module provisioning
            // regardless of the product's own "on payment" configuration (a
            // $0 order never receives a payment event). This MUST run
            // whenever AddOrder succeeded — it only needs the orderId, never
            // the serviceId — so a signup never leaves a Pending order
            // behind just because resolveServiceId came up empty. A failure
            // here doesn't stop us either: the order and client already
            // exist, so we still try for SSO / fall back to a working page
            // rather than reporting failure.
            $acceptParams = ['orderid' => $orderId, 'autosetup' => true, 'sendemail' => true];
            $acceptResp = $ctx['localApi']('AcceptOrder', $acceptParams);
            self::log('ExpressSignup.AcceptOrder', $acceptParams, is_array($acceptResp) ? $acceptResp : []);

            // If we didn't have a serviceId before acceptance, tblhosting is
            // now definitely populated — re-resolve so the tenant lookup and
            // the fallback redirect below have a real service to point at.
            // Binding the prompt at this point would be moot: CreateAccount
            // already ran during AcceptOrder, so a bind now can no longer
            // reach that run's pendingPromptForService() read.
            if ($serviceId <= 0) {
                $serviceId = self::resolveServiceId($orderResp, $orderId, $clientId, $pid);
            }

            // k. Verify provisioning actually produced a tenant, then mint SSO.
            $tenantId = null;
            if ($serviceId > 0) {
                try {
                    $tenantId = \WHMCS\Module\Server\Swarmz\Helpers::getTenantId($serviceId);
                } catch (\Throwable $e) {
                    $tenantId = null;
                }
            }
            if ($tenantId !== null && $tenantId !== '') {
                $externalRef = \WHMCS\Module\Server\Swarmz\Helpers::buildExternalRef($serviceId);
                $redirect = null;
                try {
                    $redirect = $ctx['sso']($externalRef);
                } catch (\Throwable $e) {
                    $redirect = null;
                }
                if (is_string($redirect) && $redirect !== '') {
                    self::finishAttempt($attemptId, $email, 'ok_sso');
                    return ['ok' => true, 'redirect' => self::entryUrl($clientId, $redirect)];
                }
                self::log('ExpressSignup.SsoFallback', ['serviceid' => $serviceId], ['note' => 'provisioned but sso mint failed']);
            } else {
                self::log('ExpressSignup.SsoFallback', ['serviceid' => $serviceId], ['note' => 'no tenant id yet after AcceptOrder']);
            }

            // l. Fallback: the customer is logged out, but WHMCS will ask
            // them to log in with the credentials they just chose — still a
            // working path. The order exists either way, so this is still
            // ok:true. NEVER return order_failed once the order exists: a
            // serviceId miss (rare — all four resolveServiceId tiers missed
            // twice) degrades to the client area's service list instead of a
            // specific service link, still ok:true.
            if ($serviceId > 0) {
                self::finishAttempt($attemptId, $email, 'ok_fallback');
                $fallback = rtrim(PromptBox::systemUrl(), '/') . '/clientarea.php?action=productdetails&id=' . $serviceId;
                return ['ok' => true, 'redirect' => $fallback];
            }
            self::finishAttempt($attemptId, $email, 'ok_no_service');
            return ['ok' => true, 'redirect' => rtrim(PromptBox::systemUrl(), '/') . '/clientarea.php?action=services'];
        } catch (\Throwable $e) {
            // A stray fault anywhere in d-l (e.g. a $ctx callable throwing)
            // still deserves a diagnostic row before it propagates to run()'s
            // own catch, which turns it into the generic signup_failed the
            // browser sees.
            self::finishAttempt($attemptId, $email, 'fatal', basename($e->getFile()) . ':' . $e->getLine());
            throw $e;
        }
    }

    /**
     * Resolve the created service id, trying four fallback tiers in order —
     * AddOrder's response shape varies across WHMCS 8.13.3 installs, so no
     * single source is reliable on its own:
     *   1. $orderResp['productids'] (comma list — a single-pid order has
     *      exactly one) — no DB round-trip needed when present.
     *   2. Newest tblhosting row for this exact orderid + userid.
     *   3. Newest tblhosting row for this orderid alone (covers a shape
     *      where tblhosting.userid isn't populated the instant AddOrder
     *      returns).
     *   4. Newest tblhosting row for this userid + packageid (last resort
     *      for an install where tblhosting.orderid itself isn't populated).
     * Returns 0 only when all four miss — the caller never treats that as a
     * hard failure (see execute()).
     */
    public static function resolveServiceId(array $orderResp, int $orderId, int $clientId, int $pid): int
    {
        if (!empty($orderResp['productids'])) {
            $ids = array_values(array_filter(array_map('intval', explode(',', (string) $orderResp['productids']))));
            if (!empty($ids)) {
                return $ids[0];
            }
        }

        if ($orderId > 0 && $clientId > 0) {
            try {
                $row = Capsule::table('tblhosting')
                    ->where('orderid', $orderId)
                    ->where('userid', $clientId)
                    ->orderBy('id', 'desc')
                    ->first(['id']);
                if ($row) {
                    return (int) $row->id;
                }
            } catch (\Throwable $e) {
                // fall through to the next tier
            }
        }

        if ($orderId > 0) {
            try {
                $row = Capsule::table('tblhosting')
                    ->where('orderid', $orderId)
                    ->orderBy('id', 'desc')
                    ->first(['id']);
                if ($row) {
                    return (int) $row->id;
                }
            } catch (\Throwable $e) {
                // fall through to the next tier
            }
        }

        if ($clientId > 0 && $pid > 0) {
            try {
                $row = Capsule::table('tblhosting')
                    ->where('userid', $clientId)
                    ->where('packageid', $pid)
                    ->orderBy('id', 'desc')
                    ->first(['id']);
                if ($row) {
                    return (int) $row->id;
                }
            } catch (\Throwable $e) {
                // fall through
            }
        }

        return 0;
    }

    /**
     * Attach this request's diagnostic outcome to the attempt row (c)
     * created up front — see PromptBox::finishExpressAttempt(). $attemptId
     * <= 0 (recordExpressAttempt() itself failed) is a no-op there, and the
     * call is already best-effort/never-throws, so this is a thin,
     * self-documenting wrapper naming the one piece of PII it's allowed to
     * carry: an email PREFIX only, never the full address, and NEVER the
     * password.
     */
    private static function finishAttempt(int $attemptId, string $email, string $step, string $extra = ''): void
    {
        $note = self::emailPrefix($email);
        if ($extra !== '') {
            $note .= ' - ' . $extra;
        }
        PromptBox::finishExpressAttempt($attemptId, $step, $note);
    }

    /**
     * A short, non-identifying fragment of the email for the diagnostics
     * panel (mod_swarmz_express_attempts.note) — enough for a host to
     * recognize which signup attempt is which without this table ever
     * holding a full email address. Local part only (before '@'), truncated.
     */
    private static function emailPrefix(string $email): string
    {
        $at = strpos($email, '@');
        $local = $at === false ? $email : substr($email, 0, $at);
        return function_exists('mb_substr') ? mb_substr($local, 0, 24) : substr($local, 0, 24);
    }

    /**
     * True when $password has no usable content: entirely whitespace, or
     * entirely control characters (0x00-0x1F, 0x7F) once whitespace is set
     * aside. A run of tabs or NUL bytes can satisfy the length floor without
     * being a real password.
     */
    private static function isUnusablePassword(string $password): bool
    {
        if (trim($password) === '') {
            return true;
        }
        $stripped = preg_replace('/[\x00-\x1F\x7F]/', '', $password);
        return $stripped === null || trim($stripped) === '';
    }

    /**
     * True when ordering $pid on the cycle resolveBillingCycle() picks costs
     * nothing (v1.26.0, the Starter Product gate): a Free-paytype product, or
     * a recurring one whose monthly price AND setup fee are 0.00 in the
     * client's currency (default currency when the client has none). One-time
     * products are an upfront charge and are never "free" here. Any read
     * failure → false, so a paid product can never be auto-ordered.
     */
    public static function isFreeProduct(int $pid, int $clientId = 0): bool
    {
        if ($pid <= 0) {
            return false;
        }
        try {
            $row = Capsule::table('tblproducts')->where('id', $pid)->first(['paytype']);
            if (!$row) {
                return false;
            }
            $paytype = strtolower(trim((string) ($row->paytype ?? '')));
            if ($paytype === 'free') {
                return !self::hasPricedOptions($pid);
            }
            if ($paytype !== 'recurring') {
                return false;
            }
            $currencyId = 0;
            if ($clientId > 0) {
                $client = Capsule::table('tblclients')->where('id', $clientId)->first(['currency']);
                $currencyId = $client ? (int) $client->currency : 0;
            }
            if ($currencyId <= 0) {
                $def = Capsule::table('tblcurrencies')->where('default', 1)->first(['id']);
                $currencyId = $def ? (int) $def->id : 0;
            }
            $pricing = $currencyId > 0
                ? Capsule::table('tblpricing')->where('type', 'product')->where('relid', $pid)->where('currency', $currencyId)->first()
                : null;
            if (!$pricing) {
                $pricing = Capsule::table('tblpricing')->where('type', 'product')->where('relid', $pid)->first();
            }
            if (!$pricing || !isset($pricing->monthly) || !is_numeric($pricing->monthly)) {
                return false;
            }
            // -1 = cycle disabled; anything above 0.00 is a charge.
            $monthly = (float) $pricing->monthly;
            $setup = isset($pricing->msetupfee) && is_numeric($pricing->msetupfee) ? (float) $pricing->msetupfee : 0.0;
            return $monthly == 0.0 && $setup <= 0.0 && !self::hasPricedOptions($pid);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * True when a configurable option attached to product $pid carries a
     * price in any currency or cycle: an order for the product can then
     * come to more than zero whatever its own price says. A failed read
     * answers true.
     */
    public static function hasPricedOptions(int $pid): bool
    {
        try {
            $gids = [];
            foreach (Capsule::table('tblproductconfiglinks')->where('pid', $pid)->get() as $link) {
                $gids[] = (int) $link->gid;
            }
            if (empty($gids)) {
                return false;
            }
            $optionIds = [];
            foreach (Capsule::table('tblproductconfigoptions')->whereIn('gid', $gids)->get() as $option) {
                $optionIds[] = (int) $option->id;
            }
            if (empty($optionIds)) {
                return false;
            }
            $subIds = [];
            foreach (Capsule::table('tblproductconfigoptionssub')->whereIn('configid', $optionIds)->get() as $sub) {
                $subIds[] = (int) $sub->id;
            }
            if (empty($subIds)) {
                return false;
            }
            $columns = ['msetupfee', 'qsetupfee', 'ssetupfee', 'asetupfee', 'bsetupfee', 'tsetupfee',
                'monthly', 'quarterly', 'semiannually', 'annually', 'biennially', 'triennially'];
            foreach (Capsule::table('tblpricing')->where('type', 'configoptions')->whereIn('relid', $subIds)->get() as $price) {
                foreach ($columns as $column) {
                    if (isset($price->$column) && is_numeric($price->$column) && (float) $price->$column > 0.0) {
                        return true;
                    }
                }
            }
            return false;
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * True when the order just placed carries a charge: its amount is above
     * zero, or it has an invoice with a total above zero. Asked right after
     * AddOrder for a product that was free on paper, before anything is
     * accepted or set up.
     *
     * @param array $orderResp AddOrder's answer (may be empty when the order
     *                         was recovered from the database).
     */
    public static function orderIsCharged(array $orderResp, int $orderId): bool
    {
        $invoiceId = (int) ($orderResp['invoiceid'] ?? 0);
        try {
            $order = $orderId > 0 ? Capsule::table('tblorders')->where('id', $orderId)->first() : null;
            if ($order) {
                if (isset($order->amount) && is_numeric($order->amount) && (float) $order->amount > 0.0) {
                    return true;
                }
                if ($invoiceId <= 0) {
                    $invoiceId = (int) ($order->invoiceid ?? 0);
                }
            }
            if ($invoiceId > 0) {
                $invoice = Capsule::table('tblinvoices')->where('id', $invoiceId)->first();
                // An invoice that cannot be read counts as a charge.
                return !$invoice || !isset($invoice->total) || !is_numeric($invoice->total) || (float) $invoice->total > 0.0;
            }
            return false;
        } catch (\Throwable $e) {
            return $invoiceId > 0;
        }
    }

    /**
     * True when $pid can be ordered right now: the product exists, is not
     * retired, and — with stock control on — has stock left. Any read failure
     * answers false.
     */
    public static function isOrderableProduct(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }
        try {
            $row = Capsule::table('tblproducts')->where('id', $pid)->first();
            if (!$row) {
                return false;
            }
            if ((int) ($row->retired ?? 0) === 1) {
                return false;
            }
            $stockOn = $row->stockcontrol ?? '';
            $stockOn = $stockOn === 'on' || $stockOn === true || (is_numeric($stockOn) && (int) $stockOn === 1);
            return !($stockOn && (int) ($row->qty ?? 0) <= 0);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * True when the on-the-spot sign-up may set up $pid: the product costs
     * nothing, and the store chose it under Reseller Console → Prompt Box →
     * "Plans that skip the cart and checkout". A store that has never saved
     * that choice has every free product chosen. A product with a price is
     * never one, whatever the saved choice says.
     */
    public static function isExpressProduct(int $pid): bool
    {
        if ($pid <= 0 || !self::isFreeProduct($pid)) {
            return false;
        }
        if (!class_exists('\\WHMCS\\Module\\Server\\Swarmz\\Helpers')) {
            return false;
        }
        $choice = \WHMCS\Module\Server\Swarmz\Helpers::expressProductChoice();
        if ($choice === null) {
            // Never chosen: every free product the store shows on its order
            // form. A hidden one has to be ticked by the store first.
            return !self::isHiddenProduct($pid);
        }
        return in_array($pid, $choice, true);
    }

    /** True when the product is hidden from the order form. A failed read answers true. */
    public static function isHiddenProduct(int $pid): bool
    {
        try {
            $row = Capsule::table('tblproducts')->where('id', $pid)->first(['hidden']);
            if (!$row) {
                return true;
            }
            $hidden = $row->hidden ?? '';
            return $hidden === 'on' || $hidden === true || (is_numeric($hidden) && (int) $hidden === 1);
        } catch (\Throwable $e) {
            return true;
        }
    }

    // ---------------- Which websites may use the sign-up ----------------

    /**
     * [scheme, host, port] of a web address, or null when it is not one.
     *
     * @return array{0:string,1:string,2:int}|null
     */
    public static function siteOf(string $url): ?array
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }
        $scheme = strtolower((string) $parts['scheme']);
        if ($scheme !== 'https' && $scheme !== 'http') {
            return null;
        }
        $host = rtrim(strtolower((string) $parts['host']), '.');
        if ($host === '' || !preg_match('/^[a-z0-9.\-\[\]:]+$/', $host)) {
            return null;
        }
        return [$scheme, $host, isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80)];
    }

    /** A host name without a leading "www.". */
    private static function bareHost(string $host): string
    {
        return strpos($host, 'www.') === 0 ? substr($host, 4) : $host;
    }

    /**
     * True when the page at $origin (a browser's Origin header) may use the
     * on-the-spot sign-up of the WHMCS at $systemUrl:
     *   - this WHMCS's own host, with or without "www.";
     *   - the domain this WHMCS is a sub-domain of, with or without "www."
     *     (billing.example.com → example.com and www.example.com);
     *   - a website the store listed ($sites: host names, see
     *     Helpers::expressSites()), with or without "www.".
     * Everything else is refused, and so is a request that names no origin.
     * Only https pages, unless this WHMCS itself runs on http.
     *
     * @param string[] $sites
     */
    public static function originAllowed(string $origin, string $systemUrl, array $sites): bool
    {
        $origin = trim($origin);
        // An origin is scheme://host[:port] and nothing more.
        if (!preg_match('#^https?://[^/?\#@\s]+$#i', $origin)) {
            return false;
        }
        $o = self::siteOf($origin);
        $w = self::siteOf($systemUrl);
        if ($o === null || $w === null) {
            return false;
        }
        [$oScheme, $oHost, $oPort] = $o;
        [$wScheme, $wHost, $wPort] = $w;
        if ($oScheme !== 'https' && $wScheme === 'https') {
            return false;
        }
        $oBare = self::bareHost($oHost);
        $oUsualPort = $oPort === ($oScheme === 'https' ? 443 : 80);
        foreach ($sites as $site) {
            // A listed name stands for the usual port; one listed with a
            // port stands for that port only.
            $site = self::bareHost(strtolower(trim((string) $site)));
            if ($site !== '' && (($site === $oBare && $oUsualPort) || $site === $oBare . ':' . $oPort)) {
                return true;
            }
        }
        // The store's own addresses use the port WHMCS uses, or the usual one.
        if ($oPort !== $wPort && $oPort !== ($oScheme === 'https' ? 443 : 80)) {
            return false;
        }
        $wBare = self::bareHost($wHost);
        if ($oBare === $wBare) {
            return true;
        }
        if (filter_var(trim($wHost, '[]'), FILTER_VALIDATE_IP) !== false) {
            return false;
        }
        $dot = strpos($wBare, '.');
        if ($dot === false) {
            return false;
        }
        $parent = substr($wBare, $dot + 1);
        return $oBare === $parent && self::isOwnDomain($parent);
    }

    /**
     * False for a name that is a registry's ending rather than somebody's
     * domain ("com", "co.uk", "com.au"): a single label, or a two-letter
     * country ending under one of the words registries use there. Such a
     * WHMCS (example.co.uk) is its own domain and has no domain above it.
     */
    private static function isOwnDomain(string $domain): bool
    {
        $labels = explode('.', $domain);
        if (count($labels) < 2) {
            return false;
        }
        if (count($labels) === 2 && strlen($labels[1]) === 2) {
            $registry = ['co', 'com', 'net', 'org', 'gov', 'edu', 'ac', 'or', 'ne', 'go', 'gob', 'gv', 'mil', 'nom', 'sch',
                'ltd', 'plc', 'me', 'biz', 'info', 'name', 'firm', 'store', 'asso', 'gouv', 'presse', 'school', 'nome',
                'blog', 'shop', 'web', 'ind', 'gen', 'art', 'int', 'res'];
            if (in_array($labels[0], $registry, true)) {
                return false;
            }
        }
        return true;
    }

    // ---------------- The new customer's way into the editor ----------------

    /**
     * The address the widget sends the new customer's browser to: a page of
     * this WHMCS (promptbox.php?a=enter) that marks the browser as known for
     * the new account (Helpers::issueReturnProof — the customer has just set
     * its password here) and then goes on to $redirect. The widget itself
     * runs on another website and cannot be handed a cookie of this one.
     * Valid for two minutes. Answers $redirect itself when it cannot be made.
     */
    public static function entryUrl(int $clientId, string $redirect): string
    {
        try {
            if ($clientId <= 0 || !PromptBox::serverLibCurrent()) {
                return $redirect;
            }
            $secret = \WHMCS\Module\Server\Swarmz\Helpers::localSecret();
            if ($secret === '') {
                return $redirect;
            }
            $payload = json_encode(['c' => $clientId, 'e' => time() + 120, 'u' => $redirect]);
            $sealed = is_string($payload) ? \WHMCS\Module\Server\Swarmz\Helpers::seal($payload) : '';
            if ($sealed === '') {
                return $redirect;
            }
            $url = rtrim(PromptBox::systemUrl(), '/') . '/modules/addons/swarmz/promptbox.php?a=enter'
                . '&t=' . rtrim(strtr(base64_encode($sealed), '+/', '-_'), '=')
                . '&m=' . hash_hmac('sha256', 'enter-v1|' . $sealed, $secret);
            return strlen($url) <= 3000 && preg_match('#^https?://#i', $url) ? $url : $redirect;
        } catch (\Throwable $e) {
            return $redirect;
        }
    }

    /**
     * Answer promptbox.php?a=enter: check the two values entryUrl() made,
     * mark the browser as known for that account, and return where to go.
     * '' when they are not ours or are older than two minutes.
     */
    public static function openEntry(string $t, string $m): string
    {
        try {
            if (!preg_match('/^[A-Za-z0-9_-]{16,4000}$/', $t) || !preg_match('/^[a-f0-9]{64}$/', $m)
                || !PromptBox::serverLibCurrent()) {
                return '';
            }
            $sealed = base64_decode(strtr($t, '-_', '+/'), true);
            $secret = \WHMCS\Module\Server\Swarmz\Helpers::localSecret();
            if (!is_string($sealed) || $sealed === '' || $secret === ''
                || !hash_equals(hash_hmac('sha256', 'enter-v1|' . $sealed, $secret), $m)) {
                return '';
            }
            $payload = json_decode(\WHMCS\Module\Server\Swarmz\Helpers::unseal($sealed), true);
            if (!is_array($payload)) {
                return '';
            }
            $url = isset($payload['u']) && is_string($payload['u']) ? $payload['u'] : '';
            if ((int) ($payload['e'] ?? 0) < time() || !preg_match('#^https?://[^\s]+$#i', $url)) {
                return '';
            }
            \WHMCS\Module\Server\Swarmz\Helpers::issueReturnProof((int) ($payload['c'] ?? 0));
            return $url;
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * The swarmz products the on-the-spot signup can complete: free, chosen
     * by the store for it, and orderable. The widget script carries this
     * list so every other plan goes straight to the cart instead of asking
     * for an email and password first. Never throws.
     *
     * @return int[]
     */
    public static function expressProductIds(): array
    {
        $out = [];
        try {
            $rows = Capsule::table('tblproducts')->where('servertype', 'swarmz')->get(['id']);
            foreach ($rows as $r) {
                $pid = (int) $r->id;
                if (self::isOrderableProduct($pid) && self::isExpressProduct($pid)) {
                    $out[] = $pid;
                }
            }
        } catch (\Throwable $e) {
            return [];
        }
        return $out;
    }

    /**
     * WHMCS's "Allow Client Registration" setting (General Settings → Other).
     * Only an explicit "off" closes the endpoint: a missing row (the setting
     * is absent on some versions) leaves it to the module's own switch. A
     * setting that cannot be read closes it.
     */
    public static function clientRegistrationAllowed(): bool
    {
        try {
            $row = Capsule::table('tblconfiguration')->where('setting', 'AllowClientRegister')->first(['value']);
            if (!$row) {
                return true;
            }
            $v = strtolower(trim((string) ($row->value ?? '')));
            return !in_array($v, ['', '0', 'off', 'no', 'false'], true);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** 'free' when the product's own paytype is free; 'monthly' otherwise. */
    public static function resolveBillingCycle(int $pid): string
    {
        try {
            $row = Capsule::table('tblproducts')->where('id', $pid)->first(['paytype']);
            $paytype = $row ? strtolower(trim((string) ($row->paytype ?? ''))) : '';
        } catch (\Throwable $e) {
            $paytype = '';
        }
        return $paytype === 'free' ? 'free' : 'monthly';
    }

    /**
     * First active payment gateway, by display order — mirrors
     * swarmz_buypack's fallback (modules/servers/swarmz/swarmz.php). There is
     * no existing service/client to read a preferred gateway from here, so
     * this is the only source.
     */
    public static function resolvePaymentMethod(): string
    {
        try {
            // Prefer an OFFLINE gateway when one is active: the express order
            // is $0, and offline gateways (bank transfer / mail-in) run no
            // third-party gateway code inside AddOrder/AcceptOrder — remote
            // gateway modules and their hooks are exactly where hostile
            // throws have been observed. Fall back to the first active
            // gateway by display order, as before.
            $offline = Capsule::table('tblpaymentgateways')
                ->where('setting', 'name')
                ->whereIn('gateway', ['banktransfer', 'mailin'])
                ->orderBy('order')
                ->first(['gateway']);
            if ($offline) {
                return (string) $offline->gateway;
            }
            $gw = Capsule::table('tblpaymentgateways')->where('setting', 'name')->orderBy('order')->first(['gateway']);
            return $gw ? (string) $gw->gateway : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Newest order this (brand-new) client placed within the last few
     * minutes. AddOrder runs third-party order/fraud/gateway hooks INSIDE
     * itself; one of them throwing after the order rows exist leaves us with
     * an error return AND a real order — recover it rather than stranding it
     * Pending. Safe because the client id was created seconds ago by THIS
     * request, so any order under it belongs to this signup.
     */
    private static function recoverJustPlacedOrder(int $clientId): int
    {
        if ($clientId <= 0) {
            return 0;
        }
        try {
            $since = date('Y-m-d H:i:s', time() - 180);
            $row = Capsule::table('tblorders')
                ->where('userid', $clientId)
                ->where('date', '>=', $since)
                ->orderBy('id', 'desc')
                ->first(['id']);
            return $row ? (int) $row->id : 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * A WHMCS firstname from the email's local part: strip a "+tag", keep
     * only the first character capitalised (no fabricated title-casing of a
     * dotted/underscored local part), cap at 40 characters. Never returns ''
     * — AddClient requires a non-empty firstname.
     */
    private static function deriveFirstName(string $email): string
    {
        $at = strpos($email, '@');
        $local = $at === false ? $email : substr($email, 0, $at);
        $plus = strpos($local, '+');
        if ($plus !== false) {
            $local = substr($local, 0, $plus);
        }
        $local = trim($local);
        if ($local === '') {
            $local = 'Customer';
        }
        $name = ucfirst($local);
        return function_exists('mb_substr') ? mb_substr($name, 0, 40) : substr($name, 0, 40);
    }

    private static function charLen(string $s): int
    {
        return function_exists('mb_strlen') ? mb_strlen($s) : strlen($s);
    }

    private static function fail(string $code): array
    {
        return ['ok' => false, 'error' => $code];
    }

    /**
     * Module-log wrapper for this flow. Strips password-shaped keys before
     * anything reaches the log — the request payloads built above (AddClient
     * in particular) carry the visitor's chosen password in cleartext, and it
     * must never land in tblmodulelog.
     */
    private static function log(string $action, array $request, array $response): void
    {
        unset($request['password'], $request['password2']);
        \WHMCS\Module\Server\Swarmz\Helpers::moduleLog($action, $request, $response);
    }

    /**
     * The production localAPI() boundary: a callable(string $action, array
     * $params): array that converts a THROWING localAPI() into an error
     * return. Shared with the existing-customer resolver (v1.26.0), which
     * places the same AddOrder/AcceptOrder calls for a signed-in client.
     */
    public static function localApiBoundary(): callable
    {
        return static function (string $action, array $params): array {
            if (!function_exists('localAPI')) {
                return ['result' => 'error', 'message' => 'localAPI unavailable'];
            }
            try {
                $result = localAPI($action, $params);
            } catch (\Throwable $e) {
                // Production WHMCS installs run third-party hooks and
                // gateway modules INSIDE core API calls (AddOrder,
                // AcceptOrder run order/fraud/gateway hooks). One of them
                // throwing — seen in the wild: a legacy fsockopen+fwrite
                // gateway — must degrade to an error *return*, never
                // abort the whole signup as a fatal. thrown_at names the
                // culprit file so the host can identify the module.
                return [
                    'result'    => 'error',
                    'message'   => 'localAPI ' . $action . ' threw: ' . $e->getMessage(),
                    'thrown'    => true,
                    'thrown_at' => $e->getFile() . ':' . $e->getLine(),
                ];
            }
            return is_array($result) ? $result : ['result' => 'error', 'message' => 'unexpected localAPI response'];
        };
    }

    /**
     * Real-world implementations of the two injectable boundaries, used
     * whenever $ctx doesn't override them (i.e. always, in production).
     */
    private static function defaultContext(): array
    {
        return [
            'localApi' => self::localApiBoundary(),
            'sso' => static function (string $externalRef): ?string {
                if (!class_exists('\\WHMCS\\Module\\Server\\Swarmz\\Api')
                    || !class_exists('\\WHMCS\\Module\\Server\\Swarmz\\Helpers')
                ) {
                    return null;
                }
                try {
                    $apiKey = PromptBox::serverLibCurrent()
                        ? \WHMCS\Module\Server\Swarmz\Helpers::addonApiKey()
                        : trim((string) \WHMCS\Module\Server\Swarmz\Helpers::addonSetting('API Key', ''));
                    if ($apiKey === '') {
                        return null;
                    }
                    $baseUrl = trim((string) \WHMCS\Module\Server\Swarmz\Helpers::addonSetting('API Base URL', ''));
                    $baseUrl = $baseUrl !== '' ? rtrim($baseUrl, '/') : \WHMCS\Module\Server\Swarmz\Helpers::DEFAULT_API_BASE_URL;
                    $api = new \WHMCS\Module\Server\Swarmz\Api($apiKey, $baseUrl);
                    $result = $api->postPlatform('platform-sso', \WHMCS\Module\Server\Swarmz\Api::withPortal(['external_ref' => $externalRef]));
                    $redirect = $result['body']['redirectTo'] ?? null;
                    return (is_string($redirect) && $redirect !== '') ? $redirect : null;
                } catch (\Throwable $e) {
                    return null;
                }
            },
        ];
    }
}
