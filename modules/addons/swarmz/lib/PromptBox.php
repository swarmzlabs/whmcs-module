<?php
/**
 * Swarmz WHMCS Module — Prompt Box (host-storefront prompt capture).
 *
 * The host embeds a small widget (served by promptbox.php?a=js) on ANY page —
 * plain HTML, WordPress, a landing builder. A visitor types the app they want,
 * the widget stores the prompt here as a short-lived "intent" and sends the
 * visitor into the WHMCS cart carrying only an opaque token (`?swzp=…`).
 * Checkout hooks (hooks.php) bind the token to the resulting service, and the
 * provisioning module attaches the prompt to platform-create as
 * `initial_prompt` — so the customer's very first login drops them into the
 * editor watching the app they asked for being built.
 *
 * All storage is one table (mod_swarmz_prompt_intents), created on addon
 * activation/upgrade and lazily on first use as a belt-and-braces.
 *
 * @copyright Swarmz Labs Ltd.
 * @license MIT
 */

namespace WHMCS\Module\Addon\Swarmz;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('You cannot access this file directly.');
}

class PromptBox
{
    /** Intent storage table (WHMCS convention: mod_<module>_…). */
    const TABLE = 'mod_swarmz_prompt_intents';

    /**
     * Express-signup attempt log — one row per a=express request that reaches
     * the throttle, written regardless of the request's outcome. The intents
     * table can't double as the rate counter for express because an intent row
     * is only written on a *successful* signup (after AddClient), so early
     * exits (a duplicate-email 409 in particular) would never count and the
     * per-IP ceiling could be bypassed by looping a known email.
     */
    const ATTEMPTS_TABLE = 'mod_swarmz_express_attempts';

    /** Cart query parameter carrying the intent token. */
    const CART_PARAM = 'swzp';

    /** PHP session key holding the visitor's intent token through checkout. */
    const SESSION_KEY = 'swarmz_prompt_token';

    /**
     * PHP session key holding the service id the session's intent was bound
     * to during checkout (v1.26.0). The checkout binders clear SESSION_KEY the
     * moment they bind, so the order-complete page needs this to know which
     * just-provisioned workspace to open (see hooks.php / ExistingCustomer).
     */
    const SESSION_SERVICE_KEY = 'swarmz_prompt_service';

    /** Hard cap on stored prompt length (matches the platform API's cap). */
    const PROMPT_MAX_CHARS = 10000;

    /** Per-IP intent creations tolerated per hour (widget endpoint is public). */
    const RATE_LIMIT_PER_HOUR = 30;

    /**
     * Per-IP ceiling for the express-signup endpoint (promptbox.php?a=express).
     * Lower than RATE_LIMIT_PER_HOUR: express signup also places a $0 order
     * and creates a WHMCS client per attempt, so it warrants a tighter throttle
     * than the plain "store a prompt" intent endpoint.
     */
    const EXPRESS_RATE_LIMIT_PER_HOUR = 10;

    /** Intents older than this many days are purged by the daily cron. */
    const RETENTION_DAYS = 30;

    /**
     * Create the module's tables if missing. Idempotent and additive: each
     * table is guarded by its own hasTable() so a later-added table (the
     * express attempts log) is created on installs that already have the
     * intents table. Called from activate/upgrade and lazily before any
     * read/write. Never drops or alters an existing table.
     */
    public static function ensureSchema(): void
    {
        try {
            $schema = Capsule::schema();
            if (!$schema->hasTable(self::TABLE)) {
                $schema->create(self::TABLE, function ($table) {
                    $table->increments('id');
                    $table->string('token', 64)->unique();
                    $table->text('prompt');
                    $table->unsignedInteger('pid')->default(0);
                    $table->unsignedInteger('service_id')->nullable()->index();
                    $table->unsignedInteger('order_id')->nullable();
                    $table->string('ip', 45)->default('');
                    $table->dateTime('created_at');
                    $table->dateTime('bound_at')->nullable();
                    $table->dateTime('used_at')->nullable();
                });
            }
            if (!$schema->hasTable(self::ATTEMPTS_TABLE)) {
                $schema->create(self::ATTEMPTS_TABLE, function ($table) {
                    $table->increments('id');
                    $table->string('ip', 45)->default('');
                    $table->dateTime('created_at');
                    $table->string('step', 40)->nullable();
                    $table->text('note')->nullable();
                    $table->index(['ip', 'created_at']);
                });
            } else {
                // Additive upgrade path (v1.22.0): installs that already ran
                // ensureSchema() on an earlier version have this table
                // WITHOUT the two diagnostics columns below. Add each one
                // individually, guarded by its own hasColumn(), so a
                // partially-upgraded table (one column already present, e.g.
                // from an interrupted request) is still handled correctly
                // and nothing here ever touches existing rows.
                if (!$schema->hasColumn(self::ATTEMPTS_TABLE, 'step')) {
                    $schema->table(self::ATTEMPTS_TABLE, function ($table) {
                        $table->string('step', 40)->nullable();
                    });
                }
                if (!$schema->hasColumn(self::ATTEMPTS_TABLE, 'note')) {
                    $schema->table(self::ATTEMPTS_TABLE, function ($table) {
                        $table->text('note')->nullable();
                    });
                }
            }
        } catch (\Throwable $e) {
            // Schema plumbing is best-effort — a failure surfaces on first use.
        }
    }

    /**
     * Record one express-signup attempt for this IP (outcome-independent), so
     * countExpressAttempts() throttles by requests reaching the endpoint rather
     * than by successful signups. The caller records first and counts
     * second, and treats a row it could not write as "no signup" — the limit
     * is never skipped because its own table is unavailable.
     *
     * Returns the inserted row id (0 on failure), so the caller can later
     * attach this request's outcome via finishExpressAttempt(). That pairing
     * is the only diagnostics this flow has: logModuleCall never fires from
     * promptbox.php's public, unauthenticated context.
     */
    public static function recordExpressAttempt(string $ip): int
    {
        try {
            self::ensureSchema();
            return (int) Capsule::table(self::ATTEMPTS_TABLE)->insertGetId([
                'ip'         => substr($ip, 0, 45),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Attach the flow's final step + a non-identifying note to an attempt
     * row created by recordExpressAttempt(), so the Reseller Console's
     * "Recent express signups" panel can show WHY a signup ended the way it
     * did. Best-effort and never throws; $id <= 0 (recordExpressAttempt()
     * itself failed, or the caller never recorded an attempt) is a silent
     * no-op — there is no row to update.
     *
     * $note is written verbatim to mod_swarmz_express_attempts and rendered
     * in the console: callers MUST NEVER pass the visitor's password here.
     * An email prefix (never the full address) is fine.
     */
    public static function finishExpressAttempt(int $id, string $step, string $note = ''): void
    {
        if ($id <= 0) {
            return;
        }
        try {
            self::ensureSchema();
            Capsule::table(self::ATTEMPTS_TABLE)->where('id', $id)->update([
                'step' => substr($step, 0, 40),
                'note' => substr($note, 0, 255),
            ]);
        } catch (\Throwable $e) {
            // best-effort
        }
    }

    /**
     * Latest express-signup attempts for the Reseller Console's "Recent
     * express signups" diagnostics panel — mirrors recentIntents() below.
     * Outcome-independent and capped the same way: newest first, capped at
     * 100 regardless of what the caller asks for.
     *
     * @return array<int,\stdClass>
     */
    public static function recentExpressAttempts(int $limit = 20): array
    {
        try {
            self::ensureSchema();
            $rows = Capsule::table(self::ATTEMPTS_TABLE)
                ->orderBy('id', 'desc')
                ->limit(max(1, min(100, $limit)))
                ->get(['id', 'created_at', 'step', 'note']);
            $out = [];
            foreach ($rows as $r) {
                $out[] = $r;
            }
            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** Express-signup attempts from $ip within the trailing $sinceSeconds. */
    public static function countExpressAttempts(string $ip, int $sinceSeconds): int
    {
        self::ensureSchema();
        $since = date('Y-m-d H:i:s', time() - $sinceSeconds);
        return (int) Capsule::table(self::ATTEMPTS_TABLE)
            ->where('ip', $ip)
            ->where('created_at', '>=', $since)
            ->count();
    }

    /** Outcomes that never reached the sign-up itself; the hourly ceiling does not count them. */
    const EXPRESS_NOT_COUNTED = ['rate_limited', 'hourly_ceiling', 'site_not_allowed'];

    /**
     * Express-signup attempts from everyone within the trailing
     * $sinceSeconds — those that got past the per-visitor limit. Requests a
     * limit turned away are left out, so one visitor hammering the endpoint
     * cannot use up the allowance of all the others.
     */
    public static function countExpressAttemptsAll(int $sinceSeconds): int
    {
        self::ensureSchema();
        $since = date('Y-m-d H:i:s', time() - $sinceSeconds);
        return (int) Capsule::table(self::ATTEMPTS_TABLE)
            ->where('created_at', '>=', $since)
            ->where(function ($q) {
                $q->whereNull('step')->orWhereNotIn('step', self::EXPRESS_NOT_COUNTED);
            })
            ->count();
    }

    /**
     * Remember that the sign-up was asked for from a website that is not on
     * the store's list, so the console can name it. One row per website per
     * hour and at most 20 an hour in all. Best-effort, never throws.
     */
    public static function noteRefusedSite(string $host): void
    {
        $host = strtolower(trim($host));
        if (!preg_match('/^[a-z0-9.\-]{1,253}(:\d{1,5})?$/', $host)) {
            return;
        }
        try {
            self::ensureSchema();
            $since = date('Y-m-d H:i:s', time() - 3600);
            $recent = Capsule::table(self::ATTEMPTS_TABLE)->where('step', 'site_not_allowed')->where('created_at', '>=', $since);
            if ((clone $recent)->count() >= 20 || (clone $recent)->where('note', $host)->exists()) {
                return;
            }
            Capsule::table(self::ATTEMPTS_TABLE)->insert([
                'ip'         => '',
                'created_at' => date('Y-m-d H:i:s'),
                'step'       => 'site_not_allowed',
                'note'       => $host,
            ]);
        } catch (\Throwable $e) {
            // best-effort
        }
    }

    /**
     * Websites the sign-up was refused for in the last $days days, newest
     * first (host names, at most 5).
     *
     * @return string[]
     */
    public static function recentRefusedSites(int $days = 7): array
    {
        try {
            self::ensureSchema();
            $rows = Capsule::table(self::ATTEMPTS_TABLE)
                ->where('step', 'site_not_allowed')
                ->where('created_at', '>=', date('Y-m-d H:i:s', time() - $days * 86400))
                ->orderBy('id', 'desc')
                ->limit(100)
                ->get(['note']);
            $out = [];
            foreach ($rows as $r) {
                $host = strtolower(trim((string) ($r->note ?? '')));
                if ($host !== '' && preg_match('/^[a-z0-9.\-]{1,253}(:\d{1,5})?$/', $host)) {
                    $out[$host] = $host;
                }
                if (count($out) >= 5) {
                    break;
                }
            }
            return array_values($out);
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** True when the intents table exists (addon activated at least once). */
    public static function schemaReady(): bool
    {
        try {
            return Capsule::schema()->hasTable(self::TABLE);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Store a new prompt intent. Returns [ok, tokenOrError].
     *
     * @param string $prompt Visitor-typed prompt (trimmed + capped here).
     * @param int    $pid    WHMCS product id the widget was configured with.
     * @param string $ip     Requesting IP (rate limiting only).
     * @return array{0:bool, 1:string} [true, token] or [false, error_code]
     */
    public static function createIntent(string $prompt, int $pid, string $ip): array
    {
        $prompt = trim($prompt);
        if ($prompt === '') {
            return [false, 'empty_prompt'];
        }
        if (function_exists('mb_substr')) {
            $prompt = mb_substr($prompt, 0, self::PROMPT_MAX_CHARS);
        } else {
            $prompt = substr($prompt, 0, self::PROMPT_MAX_CHARS);
        }
        if ($pid <= 0 || !self::isSwarmzProduct($pid)) {
            return [false, 'unknown_product'];
        }

        self::ensureSchema();

        // Public endpoint → keep a runaway (or hostile) page from filling the
        // table. Per-IP, sliding hour.
        try {
            $recent = self::countRecentFromIp($ip, 3600);
            if ($recent >= self::RATE_LIMIT_PER_HOUR) {
                return [false, 'rate_limited'];
            }
        } catch (\Throwable $e) {
            return [false, 'storage_unavailable'];
        }

        $token = bin2hex(random_bytes(16));
        try {
            Capsule::table(self::TABLE)->insert([
                'token'      => $token,
                'prompt'     => $prompt,
                'pid'        => $pid,
                'ip'         => substr($ip, 0, 45),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            return [false, 'storage_unavailable'];
        }

        return [true, $token];
    }

    /**
     * Count intents created from an IP within the last N seconds. Shared by
     * the standard per-IP throttle above and ExpressSignup's stricter
     * ceiling (EXPRESS_RATE_LIMIT_PER_HOUR) — one counting query, two
     * callers, so the throttle logic can't drift between them.
     *
     * Throws on a storage failure (schema missing, DB unreachable); callers
     * decide how to surface that (createIntent() maps it to
     * 'storage_unavailable', distinct from actually being over the ceiling).
     */
    public static function countRecentFromIp(string $ip, int $sinceSeconds): int
    {
        self::ensureSchema();
        $since = date('Y-m-d H:i:s', time() - $sinceSeconds);
        return (int) Capsule::table(self::TABLE)
            ->where('ip', $ip)
            ->where('created_at', '>=', $since)
            ->count();
    }

    /**
     * The cart URL the widget redirects to after storing an intent. With an
     * empty $token (v1.26.0: the chooser's "start a new workspace" without a
     * pending prompt) the product is simply preselected.
     */
    public static function cartUrl(int $pid, string $token): string
    {
        $url = rtrim(self::systemUrl(), '/') . '/cart.php?a=add&pid=' . $pid;
        if ($token !== '') {
            $url .= '&' . self::CART_PARAM . '=' . rawurlencode($token);
        }
        return $url;
    }

    /**
     * The WHMCS login URL the widget sends a returning customer to (v1.26.0),
     * carrying the intent token in BOTH forms the module recovers it from
     * after login: `swzp` on the login page itself (captured into the session
     * by the ClientAreaPage hook while the login form renders) and inside
     * `goto` (WHMCS's post-login destination), so `clientarea.php?swzp=…`
     * re-captures it even on an install where the login page bypasses hooks.
     */
    public static function loginUrl(string $token): string
    {
        $base = rtrim(self::systemUrl(), '/');
        $goto = 'clientarea.php?' . self::CART_PARAM . '=' . rawurlencode($token);
        return $base . '/index.php?rp=/login&' . self::CART_PARAM . '=' . rawurlencode($token)
            . '&goto=' . rawurlencode($goto);
    }

    /**
     * Where the widget sends a visitor with their prompt (the answer of
     * promptbox.php?a=intent and ?a=login): the module's own hand-over
     * address, promptbox.php?a=go. It keeps the token in the visitor's WHMCS
     * session and sends the browser on to continueTarget() — with a product
     * ($pid) to the cart, without one to the client area or the login page.
     */
    public static function continueUrl(string $token, int $pid = 0): string
    {
        return rtrim(self::systemUrl(), '/') . '/modules/addons/swarmz/promptbox.php?a=go'
            . ($pid > 0 ? '&pid=' . $pid : '')
            . '&' . self::CART_PARAM . '=' . rawurlencode($token);
    }

    /**
     * The address promptbox.php?a=go redirects to.
     *
     * With a product: the cart (cartUrl()). WHMCS may run a redirect or two
     * of its own before the first cart page renders, and the token in the
     * address does not always survive them — which is why a=go has already
     * put it in the session.
     *
     * Without one: a browser that is already logged in to the client area
     * never sees WHMCS's login page (WHMCS sends it straight on, without the
     * prompt), so it goes to the client area with the token; everyone else
     * goes to the login page (loginUrl()).
     *
     * Anything that is not a token travels no further: the cart is opened
     * without it, and the login hand-over ends on the plain client area.
     */
    public static function continueTarget(string $token, bool $loggedIn, int $pid = 0): string
    {
        $base = rtrim(self::systemUrl(), '/');
        $isToken = preg_match('/^[a-f0-9]{32}$/', $token) === 1;
        if ($pid > 0) {
            return self::cartUrl($pid, $isToken ? $token : '');
        }
        if (!$isToken) {
            return $base . '/clientarea.php';
        }
        return $loggedIn
            ? $base . '/clientarea.php?' . self::CART_PARAM . '=' . $token
            : self::loginUrl($token);
    }

    /**
     * The stored intent for a token (id, token, prompt, pid, service_id,
     * used_at, created_at), or null when unknown / storage unavailable.
     */
    public static function findIntent(string $token): ?\stdClass
    {
        if ($token === '' || !self::schemaReady()) {
            return null;
        }
        try {
            $row = Capsule::table(self::TABLE)
                ->where('token', $token)
                ->first(['id', 'token', 'prompt', 'pid', 'service_id', 'used_at', 'created_at']);
            return $row ? $row : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Mark a token's intent consumed by $serviceId (v1.26.0): bound to it if
     * not already bound (first bind wins, as bindToService), and used. The
     * existing-customer resolver calls this once the prompt has reached the
     * platform on an SSO mint, so no later page load can re-send it.
     */
    public static function consumeToken(string $token, int $serviceId): void
    {
        if ($token === '' || $serviceId <= 0 || !self::schemaReady()) {
            return;
        }
        try {
            $row = Capsule::table(self::TABLE)->where('token', $token)->first(['id', 'service_id', 'bound_at']);
            if (!$row) {
                return;
            }
            $now = date('Y-m-d H:i:s');
            $data = ['used_at' => $now];
            if (empty($row->service_id)) {
                $data['service_id'] = $serviceId;
                $data['bound_at'] = $now;
            }
            Capsule::table(self::TABLE)->where('id', $row->id)->update($data);
        } catch (\Throwable $e) {
            // best-effort
        }
    }

    /**
     * Bind an intent token to a provisioned/ordered WHMCS service. Idempotent:
     * re-binding the same token to the same service is a no-op; a token already
     * bound to a DIFFERENT service is left alone (first bind wins).
     */
    public static function bindToService(string $token, int $serviceId, ?int $orderId = null): bool
    {
        if ($token === '' || $serviceId <= 0 || !self::schemaReady()) {
            return false;
        }
        try {
            $row = Capsule::table(self::TABLE)->where('token', $token)->first(['id', 'service_id']);
            if (!$row) {
                return false;
            }
            if (!empty($row->service_id)) {
                return (int) $row->service_id === $serviceId;
            }
            Capsule::table(self::TABLE)->where('id', $row->id)->whereNull('service_id')->update([
                'service_id' => $serviceId,
                'order_id'   => $orderId,
                'bound_at'   => date('Y-m-d H:i:s'),
            ]);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * The unused prompt bound to a service, or null. Read by the provisioning
     * module's CreateAccount to attach `initial_prompt` to platform-create.
     */
    public static function pendingPromptForService(int $serviceId): ?string
    {
        if ($serviceId <= 0 || !self::schemaReady()) {
            return null;
        }
        try {
            $row = Capsule::table(self::TABLE)
                ->where('service_id', $serviceId)
                ->whereNull('used_at')
                ->orderBy('id', 'desc')
                ->first(['prompt']);
            if (!$row || !is_string($row->prompt) || trim($row->prompt) === '') {
                return null;
            }
            return $row->prompt;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Mark a service's bound intent consumed (provisioned with the prompt). */
    public static function markUsedForService(int $serviceId): void
    {
        if ($serviceId <= 0 || !self::schemaReady()) {
            return;
        }
        try {
            Capsule::table(self::TABLE)
                ->where('service_id', $serviceId)
                ->whereNull('used_at')
                ->update(['used_at' => date('Y-m-d H:i:s')]);
        } catch (\Throwable $e) {
            // best-effort
        }
    }

    /** Purge intents past retention. Called from the addon's daily-cron hook. */
    public static function purgeStale(): int
    {
        if (!self::schemaReady()) {
            return 0;
        }
        try {
            $cutoff = date('Y-m-d H:i:s', time() - self::RETENTION_DAYS * 86400);
            $purged = (int) Capsule::table(self::TABLE)->where('created_at', '<', $cutoff)->delete();
            // Attempt-log rows only matter for the trailing hour; a day's
            // retention is ample and keeps the table from growing unbounded.
            if (Capsule::schema()->hasTable(self::ATTEMPTS_TABLE)) {
                $attemptCutoff = date('Y-m-d H:i:s', time() - 86400);
                Capsule::table(self::ATTEMPTS_TABLE)->where('created_at', '<', $attemptCutoff)->delete();
            }
            return $purged;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Latest intents for the Reseller Console's Prompt Box view.
     *
     * @return array<int,\stdClass>
     */
    public static function recentIntents(int $limit = 20): array
    {
        if (!self::schemaReady()) {
            return [];
        }
        try {
            $rows = Capsule::table(self::TABLE)
                ->orderBy('id', 'desc')
                ->limit(max(1, min(100, $limit)))
                ->get(['id', 'token', 'prompt', 'pid', 'service_id', 'created_at', 'bound_at', 'used_at']);
            $out = [];
            foreach ($rows as $r) {
                $out[] = $r;
            }
            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Products backed by the swarmz provisioning module (candidates for the
     * widget's data-pid). name + pid + monthly price for the snippet builder.
     *
     * @return array<int,array{pid:int,name:string}>
     */
    public static function swarmzProducts(): array
    {
        try {
            $rows = Capsule::table('tblproducts')
                ->where('servertype', 'swarmz')
                ->orderBy('order')
                ->get(['id', 'name', 'hidden']);
            $out = [];
            foreach ($rows as $r) {
                $out[] = ['pid' => (int) $r->id, 'name' => (string) $r->name, 'hidden' => !empty($r->hidden)];
            }
            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** True when the pid is a swarmz-module product (widget misuse guard). */
    public static function isSwarmzProduct(int $pid): bool
    {
        try {
            return Capsule::table('tblproducts')
                ->where('id', $pid)
                ->where('servertype', 'swarmz')
                ->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** WHMCS SystemURL (no trailing slash guarantees — callers rtrim). */
    public static function systemUrl(): string
    {
        try {
            $row = Capsule::table('tblconfiguration')->where('setting', 'SystemURL')->first(['value']);
            if ($row && is_string($row->value) && trim($row->value) !== '') {
                return trim($row->value);
            }
        } catch (\Throwable $e) {
            // fall through
        }
        // No SystemURL configured: answer with relative URLs. The address is
        // never derived from the request's own Host header.
        return '';
    }

    /** Query parameter of the cart's "remove this prompt" link. */
    const CART_REMOVE_PARAM = 'swzp_remove';

    /** Session key: the prompt token the cart or checkout page last showed. */
    const SESSION_SHOWN_KEY = 'swarmz_prompt_shown';

    /**
     * Session key: the prompt token the widget's cart link brought in
     * together with a plan (promptbox.php?a=go with a product).
     */
    const SESSION_CART_KEY = 'swarmz_prompt_cart';

    /**
     * Whether the session's prompt belongs to the cart: the widget's cart
     * link brought it in with a plan ($cartToken is the session's
     * SESSION_CART_KEY). Such a prompt is shown in the cart and goes with an
     * order placed there; a signed-in customer who leaves the cart for
     * another page — or empties it — is not sent anywhere with it.
     */
    public static function ridesWithCart(string $token, string $cartToken): bool
    {
        return $token !== '' && $cartToken !== '' && hash_equals($cartToken, $token);
    }

    /** The client account this session is signed in to (0 when none). */
    public static function sessionClientId(): int
    {
        $id = isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : 0;
        if ($id > 0) {
            return $id;
        }
        try {
            if (class_exists('\\WHMCS\\Authentication\\CurrentUser')) {
                $client = (new \WHMCS\Authentication\CurrentUser())->client();
                if ($client && (int) $client->id > 0) {
                    return (int) $client->id;
                }
            }
        } catch (\Throwable $e) {
            // none
        }
        return 0;
    }

    /**
     * Whether the session's prompt may be attached to service $serviceId:
     * the cart or checkout page has shown this very prompt in this session,
     * the request is a client-area one, and the service belongs to the
     * signed-in client — or, where the session names no client, is one
     * registered since yesterday. With $fresh (provisioning, which can run
     * long after an order was placed) both hold: the signed-in client's
     * own service, registered since yesterday.
     */
    public static function sessionMayBind(string $token, int $serviceId, bool $fresh = false): bool
    {
        if ($token === '' || $serviceId <= 0 || defined('ADMINAREA')) {
            return false;
        }
        $shown = isset($_SESSION[self::SESSION_SHOWN_KEY]) ? (string) $_SESSION[self::SESSION_SHOWN_KEY] : '';
        if ($shown === '' || !hash_equals($shown, $token)) {
            return false;
        }
        try {
            $row = Capsule::table('tblhosting')->where('id', $serviceId)->first(['userid', 'regdate']);
        } catch (\Throwable $e) {
            return false;
        }
        if (!$row) {
            return false;
        }
        $clientId = self::sessionClientId();
        $registered = substr((string) ($row->regdate ?? ''), 0, 10);
        $justRegistered = $registered !== '' && $registered >= date('Y-m-d', time() - 86400);
        if ($clientId > 0) {
            if ((int) $row->userid !== $clientId) {
                return false;
            }
            return !$fresh || $justRegistered;
        }
        return !$fresh && $justRegistered;
    }

    /**
     * The block the cart shows for a prompt it is carrying: the prompt in
     * full, and a link that takes it off the order. Plain markup with the
     * client theme's own alert class, so it sits in any order form.
     */
    public static function cartNoticeHtml(string $prompt, string $title, string $removeLabel, string $removeUrl, string $seenUrl = '', string $seenCode = ''): string
    {
        $prompt = trim($prompt);
        if ($prompt === '') {
            return '';
        }
        $e = static function (string $s): string {
            return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        };
        $html = '<div class="alert alert-info swz-cart-prompt" style="text-align:left;margin:16px 0;">'
            . '<strong>' . $e($title) . '</strong>'
            . '<div style="margin:8px 0;max-height:240px;overflow:auto;white-space:pre-wrap;word-break:break-word;">' . $e($prompt) . '</div>'
            . '<a href="' . $e($removeUrl) . '">' . $e($removeLabel) . '</a>'
            . '</div>';
        // The page tells this WHMCS that the block is really on screen: the
        // order carries the prompt only after that (see offerInCart()).
        if ($seenUrl !== '' && preg_match('/^[a-f0-9]{32}$/', $seenCode)) {
            // sendBeacon where the browser has it: the report then also
            // arrives when the customer moves on at once.
            $html .= '<script>(function(){try{var b=document.querySelector(".swz-cart-prompt");'
                . 'if(!b||!b.getClientRects().length)return;'
                . 'var u=' . json_encode($seenUrl, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';'
                . 'try{if(navigator.sendBeacon&&window.URLSearchParams&&navigator.sendBeacon(u,new URLSearchParams({n:"' . $seenCode . '"})))return;}catch(e){}'
                . 'var x=new XMLHttpRequest();'
                . 'x.open("POST",' . json_encode($seenUrl, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ',true);'
                . 'x.setRequestHeader("Content-Type","application/x-www-form-urlencoded");'
                . 'x.send("n=' . $seenCode . '");}catch(e){}})();</script>';
        }
        return $html;
    }

    /**
     * True when the provisioning module's files (modules/servers/swarmz) are
     * of this version: they know the encrypted settings and the rest of what
     * this addon asks of them. False while the two folders differ, as after
     * a partial upload; the addon then keeps to what every version has.
     */
    public static function serverLibCurrent(): bool
    {
        return class_exists('\\WHMCS\\Module\\Server\\Swarmz\\Helpers')
            && method_exists('\\WHMCS\\Module\\Server\\Swarmz\\Helpers', 'protectStoredSettings');
    }

    /** Session key: the prompt the cart has put on a page, with the code that page reports back. */
    const SESSION_OFFER_KEY = 'swarmz_prompt_offer';

    /**
     * The cart or checkout page is about to print the prompt $token. Returns
     * the code its page sends back (promptbox.php?a=seen) once the block is
     * on screen; the same code as long as the session carries this prompt.
     */
    public static function offerInCart(string $token): string
    {
        $offer = isset($_SESSION[self::SESSION_OFFER_KEY]) && is_array($_SESSION[self::SESSION_OFFER_KEY])
            ? $_SESSION[self::SESSION_OFFER_KEY] : [];
        if (isset($offer['t'], $offer['n']) && is_string($offer['t']) && is_string($offer['n'])
            && hash_equals($offer['t'], $token) && preg_match('/^[a-f0-9]{32}$/', $offer['n'])) {
            return $offer['n'];
        }
        try {
            $code = bin2hex(random_bytes(16));
        } catch (\Throwable $e) {
            return '';
        }
        $_SESSION[self::SESSION_OFFER_KEY] = ['t' => $token, 'n' => $code];
        return $code;
    }

    /**
     * A page reports that it has the prompt block on screen. True, and the
     * prompt counts as shown from now on, when $code is the one this session
     * was given for the prompt it still carries.
     */
    public static function confirmSeen(string $code): bool
    {
        $offer = isset($_SESSION[self::SESSION_OFFER_KEY]) && is_array($_SESSION[self::SESSION_OFFER_KEY])
            ? $_SESSION[self::SESSION_OFFER_KEY] : [];
        $token = isset($_SESSION[self::SESSION_KEY]) ? (string) $_SESSION[self::SESSION_KEY] : '';
        if ($token === '' || !isset($offer['t'], $offer['n']) || !is_string($offer['t']) || !is_string($offer['n'])
            || !preg_match('/^[a-f0-9]{32}$/', $code)
            || !hash_equals($offer['n'], $code) || !hash_equals($offer['t'], $token)) {
            return false;
        }
        $_SESSION[self::SESSION_SHOWN_KEY] = $token;
        return true;
    }

    /** The address, on the host the visitor is on, that confirmSeen() answers. */
    public static function seenUrl(): string
    {
        $base = (string) (parse_url(self::systemUrl(), PHP_URL_PATH) ?: '');
        $path = rtrim($base, '/') . '/modules/addons/swarmz/promptbox.php?a=seen';
        return preg_match('#^/[A-Za-z0-9_\-./~?=]*$#', $path) ? $path : '';
    }

    /**
     * The visitor's address as the per-IP limits count it. Prefers WHMCS's
     * own resolver (it honours the host's Trusted Proxies setting, so a
     * visitor behind the host's CDN or load balancer is counted on their own
     * address, not the proxy's) and falls back to the connection address.
     * An IPv6 visitor is counted by their /64 network: one subscriber holds a
     * whole /64, so counting single addresses would hand them a fresh
     * allowance with every address. Never taken from the request body.
     */
    public static function clientIpKey(): string
    {
        $ip = '';
        $getters = [
            ['\\App', 'getRemoteIp'],
            ['\\WHMCS\\Utility\\Environment\\CurrentUser', 'getIP'],
        ];
        foreach ($getters as $getter) {
            try {
                if (class_exists($getter[0]) && is_callable($getter)) {
                    $ip = trim((string) call_user_func($getter));
                }
            } catch (\Throwable $e) {
                $ip = '';
            }
            if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                break;
            }
            $ip = '';
        }
        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
        }
        return self::rateKey($ip);
    }

    /** Normalise an address for counting: IPv4 as-is, IPv6 as its /64. */
    public static function rateKey(string $ip): string
    {
        $ip = trim($ip);
        if ($ip === '' || strpos($ip, ':') === false) {
            return $ip;
        }
        $bin = @inet_pton($ip);
        if ($bin === false || strlen($bin) !== 16) {
            return $ip;
        }
        if (substr($bin, 0, 12) === "\0\0\0\0\0\0\0\0\0\0\xff\xff") {
            $v4 = @inet_ntop(substr($bin, 12));
            return is_string($v4) ? $v4 : $ip; // IPv4-mapped
        }
        $net = @inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8));
        return is_string($net) ? $net . '/64' : $ip;
    }
}
