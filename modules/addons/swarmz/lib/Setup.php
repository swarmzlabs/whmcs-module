<?php
/**
 * Swarmz Reseller Console — the set-up checklist.
 *
 * Two halves:
 *   - gather()  reads the store's real data (products, WHMCS settings, the
 *               module's own records) into a flat array of facts. Read-only,
 *               never throws: a fact that cannot be read is reported as
 *               missing, which shows the step as still to do.
 *   - rows()    turns those facts into the checklist rows. Pure: no database,
 *               no network, so test/setup-checklist.php can drive every state.
 *
 * Nothing here is ticked by hand: every row's state is worked out from the
 * facts each time the page loads.
 *
 * @copyright Swarmz Labs Ltd.
 * @license MIT
 */

namespace WHMCS\Module\Addon\Swarmz;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('You cannot access this file directly.');
}

class Setup
{
    /** Row states. */
    const DONE = 'done';
    const TODO = 'todo';
    const OPTIONAL = 'optional';
    const NOT_NEEDED = 'na';

    /** The daily cron counts as running when the module's daily pass ran within this window. */
    const CRON_FRESH_SECONDS = 172800; // 48 hours

    /** Defaults of the customer wording settings (as Helpers reads them). */
    const DEFAULT_BUTTON_LABEL = 'Open AI Editor';
    const DEFAULT_CREDIT_TERM = 'credits';

    /**
     * The checklist rows, in the order an admin works through them.
     *
     * Facts (every key optional; a missing fact reads as "not done"):
     *   modulelink        string  the console's base link
     *   key_set           bool    an API key is saved in the addon settings
     *   connection        string  'ok' | 'failed' | 'unchecked'
     *   connection_error  string  why the connection failed (already free of the key)
     *   products          list of [pid, name, plan, retired, hidden]
     *   upgrades          [sellable => int, configured => bool|null]
     *   system_url        string  WHMCS System URL
     *   cron_last         string  when the module's daily pass last ran ('' = never)
     *   now               int     unix time
     *   updates_ready     bool    the in-console updater can write the module folders
     *   leftover_dirs     int     old module copies the console could not remove
     *   prompts_captured  int     prompts the storefront widget has captured
     *   express_on        bool    on-the-spot sign-up switched on
     *   express_plans     int     free plans ticked for it
     *   packs_on_sale     int     add-ons that grant credits
     *   button_label      string  Editor Button Label as saved ('' = default)
     *   credit_term       string  Credit Term as saved ('' = default)
     *   support_url       string  Support URL as saved
     *
     * Each row: key, title, help, state, required, status, button{label, href, primary?}.
     *
     * @param array<string,mixed> $f
     * @return array<int,array<string,mixed>>
     */
    public static function rows(array $f): array
    {
        $link = function (array $params) use ($f): string {
            $url = isset($f['modulelink']) && $f['modulelink'] !== '' ? (string) $f['modulelink'] : 'addonmodules.php?module=swarmz';
            foreach ($params as $k => $v) {
                $url .= '&' . rawurlencode($k) . '=' . rawurlencode((string) $v);
            }
            return $url;
        };
        $rows = [];

        // 1. API key + connection.
        $keySet = !empty($f['key_set']);
        $conn = isset($f['connection']) ? (string) $f['connection'] : 'unchecked';
        if (!$keySet) {
            $state = self::TODO;
            $status = 'No API key entered yet.';
            $button = ['label' => 'Enter API key', 'href' => 'configaddonmods.php#swarmz'];
        } elseif ($conn === 'ok') {
            $state = self::DONE;
            $status = 'Connected. The key works.';
            $button = ['label' => 'Test again', 'href' => $link(['swarmz_action' => 'testconn'])];
        } elseif ($conn === 'failed') {
            $state = self::TODO;
            $err = trim((string) ($f['connection_error'] ?? ''));
            $status = 'The connection failed' . ($err !== '' ? ': ' . self::esc($err) : '.');
            $button = ['label' => 'Check the key', 'href' => 'configaddonmods.php#swarmz'];
        } else {
            $state = self::TODO;
            $status = 'Not tested yet.';
            $button = ['label' => 'Test connection', 'href' => $link(['swarmz_action' => 'testconn'])];
        }
        $rows[] = [
            'key'      => 'connect',
            'title'    => 'Connect to Swarmz',
            'help'     => 'Paste the API key from your Swarmz partner dashboard into this addon&rsquo;s settings in WHMCS. '
                . 'The module uses it to set up, pause and end your customers&rsquo; workspaces.',
            'state'    => $state,
            'required' => true,
            'status'   => $status,
            'button'   => $button,
        ];

        // 2. A product sells Swarmz, and every such product has a plan.
        $products = isset($f['products']) && is_array($f['products']) ? $f['products'] : [];
        $live = [];
        $noPlan = [];
        foreach ($products as $p) {
            if (!empty($p['retired'])) {
                continue;
            }
            $live[] = $p;
            if (trim((string) ($p['plan'] ?? '')) === '') {
                $noPlan[] = $p;
            }
        }
        if (empty($live)) {
            $state = self::TODO;
            $status = 'No product uses the Swarmz module yet.';
            $button = ['label' => 'Create a product', 'href' => 'configproducts.php'];
        } elseif (!empty($noPlan)) {
            $state = self::TODO;
            $names = self::names($noPlan);
            $status = $names . (count($noPlan) === 1 ? ' has' : ' have') . ' no plan selected, so '
                . (count($noPlan) === 1 ? 'it' : 'they') . ' cannot set up a workspace.';
            $button = ['label' => 'Choose a plan', 'href' => 'configproducts.php?action=edit&id=' . (int) $noPlan[0]['pid'] . '&tab=3'];
        } else {
            $state = self::DONE;
            $status = self::names($live) . (count($live) === 1 ? ' sells' : ' sell') . ' workspaces, each with a plan.';
            $button = ['label' => 'View plans', 'href' => $link(['swarmz_action' => 'plans'])];
        }
        $rows[] = [
            'key'      => 'product',
            'title'    => 'Sell a plan as a WHMCS product',
            'help'     => 'Create a product in WHMCS, set its module to Swarmz, and choose a plan on its Module Settings tab. '
                . 'The plan decides the credits and limits each customer gets.',
            'state'    => $state,
            'required' => true,
            'status'   => $status,
            'button'   => $button,
        ];

        // 3. Upgrade paths between Swarmz products (only when there is more than one plan).
        $up = isset($f['upgrades']) && is_array($f['upgrades']) ? $f['upgrades'] : [];
        $sellable = (int) ($up['sellable'] ?? 0);
        $firstPid = 0;
        foreach ($live as $p) {
            if (trim((string) ($p['plan'] ?? '')) !== '') {
                $firstPid = (int) $p['pid'];
                break;
            }
        }
        if ($sellable < 2) {
            $state = self::NOT_NEEDED;
            $status = $sellable === 1 ? 'You sell one plan, so there is nothing to upgrade to.' : 'Needed once you sell two or more plans.';
        } elseif (!empty($up['configured'])) {
            $state = self::DONE;
            $status = 'Customers can move to another of your ' . $sellable . ' plans themselves.';
        } elseif (array_key_exists('configured', $up) && $up['configured'] === null) {
            $state = self::NOT_NEEDED;
            $status = 'This WHMCS does not keep upgrade paths per product.';
        } else {
            $state = self::TODO;
            $status = 'You sell ' . $sellable . ' plans, but none of them allows an upgrade to another. '
                . 'The plan picker in the editor tells customers to contact you instead.';
        }
        $rows[] = [
            'key'      => 'upgrades',
            'title'    => 'Let customers upgrade',
            'help'     => 'On each product&rsquo;s Upgrades tab, tick the products a customer may move to. '
                . 'The plan picker inside the editor then offers exactly those.',
            'state'    => $state,
            'required' => $state !== self::NOT_NEEDED,
            'status'   => $status,
            'button'   => $firstPid > 0
                ? ['label' => 'Open Upgrades tab', 'href' => 'configproducts.php?action=edit&id=' . $firstPid . '&tab=6']
                : ['label' => 'Open products', 'href' => 'configproducts.php'],
        ];

        // 4. WHMCS System URL is https.
        $sys = trim((string) ($f['system_url'] ?? ''));
        if ($sys === '') {
            $state = self::TODO;
            $status = 'No System URL is set.';
        } elseif (stripos($sys, 'https://') !== 0) {
            $state = self::TODO;
            $status = 'It is ' . self::esc($sys) . ' &mdash; it needs to start with https://.';
        } else {
            $state = self::DONE;
            $status = 'It is ' . self::esc($sys) . '.';
        }
        $rows[] = [
            'key'      => 'systemurl',
            'title'    => 'Use an https System URL',
            'help'     => 'WHMCS&rsquo;s System URL is the address your customers come back to from the editor to upgrade, '
                . 'and the address the storefront prompt box sends visitors to.',
            'state'    => $state,
            'required' => true,
            'status'   => $status,
            'button'   => ['label' => 'Open General Settings', 'href' => 'configgeneral.php'],
        ];

        // 5. The daily cron has run.
        $now = isset($f['now']) ? (int) $f['now'] : time();
        $lastRaw = trim((string) ($f['cron_last'] ?? ''));
        $last = $lastRaw !== '' ? strtotime($lastRaw) : false;
        if ($last === false) {
            $state = self::TODO;
            $status = 'The module&rsquo;s daily job has not run yet.';
        } elseif ($now - $last <= self::CRON_FRESH_SECONDS) {
            $state = self::DONE;
            $status = 'Last ran ' . self::ago($now - $last) . '.';
        } else {
            $state = self::TODO;
            $status = 'Last ran ' . self::ago($now - $last) . '. It should run every day.';
        }
        $rows[] = [
            'key'      => 'cron',
            'title'    => 'Run the WHMCS daily cron',
            'help'     => 'Renewals, monthly credit grants and paid credit packs are applied by WHMCS&rsquo;s daily cron job. '
                . 'Automation Settings shows the cron command to add to your server.',
            'state'    => $state,
            'required' => true,
            'status'   => $status,
            'button'   => ['label' => 'Open Automation Settings', 'href' => 'configauto.php'],
        ];

        // 6. The module folders hold one copy of the module.
        $ready = !empty($f['updates_ready']);
        $left = (int) ($f['leftover_dirs'] ?? 0);
        if ($left > 0) {
            $state = self::TODO;
            $status = 'An old copy of the module could not be removed. Delete the folder named at the top of this page on the server.';
        } elseif ($ready) {
            $state = self::DONE;
            $status = 'One copy, and the web server can write the folders, so updates install from the console.';
        } else {
            $state = self::DONE;
            $status = 'One copy. The web server cannot write the folders, so update by uploading the release ZIP.';
        }
        $rows[] = [
            'key'      => 'folders',
            'title'    => 'Keep one copy of the module',
            'help'     => 'An update from the console moves the old module files aside and then removes them. '
                . 'When they cannot be removed, they have to be deleted by hand.',
            'state'    => $state,
            'required' => true,
            'status'   => $status,
            'button'   => ['label' => 'Open Updates', 'href' => $link(['swarmz_action' => 'update'])],
        ];

        // 7. Prompt box on the storefront (optional).
        $captured = (int) ($f['prompts_captured'] ?? 0);
        $rows[] = [
            'key'      => 'promptbox',
            'title'    => 'Add the prompt box to your website',
            'help'     => 'A box where visitors describe the site they want. Their words go with the order, '
                . 'and the editor starts building it on their first visit.',
            'state'    => $captured > 0 ? self::DONE : self::OPTIONAL,
            'required' => false,
            'status'   => $captured > 0
                ? number_format($captured) . ' ' . ($captured === 1 ? 'prompt' : 'prompts') . ' captured so far.'
                : 'No prompt captured yet.',
            'button'   => ['label' => 'Get the code', 'href' => $link(['swarmz_action' => 'promptbox'])],
        ];

        // 8. On-the-spot sign-up (optional).
        $on = !empty($f['express_on']);
        $plans = (int) ($f['express_plans'] ?? 0);
        if ($on && $plans > 0) {
            $state = self::DONE;
            $status = 'On for ' . $plans . ' free ' . ($plans === 1 ? 'plan' : 'plans') . '.';
        } elseif ($on) {
            $state = self::OPTIONAL;
            $status = 'On, but no free plan is ticked, so every visitor still goes through the cart.';
        } else {
            $state = self::OPTIONAL;
            $status = 'Off. Visitors go through the cart and checkout.';
        }
        $rows[] = [
            'key'      => 'signup',
            'title'    => 'Let visitors start free without checkout',
            'help'     => 'For free plans you choose, a visitor gives only an email and a password and lands in the editor. '
                . 'Paid plans always go through the cart.',
            'state'    => $state,
            'required' => false,
            'status'   => $status,
            'button'   => ['label' => 'Set up sign-up', 'href' => $link(['swarmz_action' => 'promptbox']) . '#signup'],
        ];

        // 9. Credit packs (optional).
        $packs = (int) ($f['packs_on_sale'] ?? 0);
        $rows[] = [
            'key'      => 'packs',
            'title'    => 'Sell credit packs',
            'help'     => 'Extra credits customers can buy from their service page. Each pack is a WHMCS product add-on '
                . 'that grants credits when it is paid.',
            'state'    => $packs > 0 ? self::DONE : self::OPTIONAL,
            'required' => false,
            'status'   => $packs > 0
                ? $packs . ' ' . ($packs === 1 ? 'add-on grants' : 'add-ons grant') . ' credits.'
                : 'No add-on grants credits yet.',
            'button'   => ['label' => 'Open credit packs', 'href' => $link(['swarmz_action' => 'creditpacks'])],
        ];

        // 10. Customer wording (optional).
        $label = trim((string) ($f['button_label'] ?? ''));
        $term = trim((string) ($f['credit_term'] ?? ''));
        $support = trim((string) ($f['support_url'] ?? ''));
        $custom = [];
        if ($label !== '' && $label !== self::DEFAULT_BUTTON_LABEL) {
            $custom[] = 'button &ldquo;' . self::esc($label) . '&rdquo;';
        }
        if ($term !== '' && $term !== self::DEFAULT_CREDIT_TERM) {
            $custom[] = 'credits called &ldquo;' . self::esc($term) . '&rdquo;';
        }
        if ($support !== '') {
            $custom[] = 'support link set';
        }
        $rows[] = [
            'key'      => 'wording',
            'title'    => 'Use your own words',
            'help'     => 'The label of the button that opens the editor, what credits are called, '
                . 'and a support link on the customer&rsquo;s service page.',
            'state'    => empty($custom) ? self::OPTIONAL : self::DONE,
            'required' => false,
            'status'   => empty($custom) ? 'Using the defaults.' : ucfirst(implode(', ', $custom)) . '.',
            'button'   => ['label' => 'Open settings', 'href' => $link(['swarmz_action' => 'settings'])],
        ];

        // The first required step that is still to do gets the one primary button.
        foreach ($rows as $i => $r) {
            if ($r['required'] && $r['state'] === self::TODO) {
                $rows[$i]['button']['primary'] = true;
                break;
            }
        }
        return $rows;
    }

    /**
     * Progress over the required rows.
     *
     * @param array<int,array<string,mixed>> $rows
     * @return array{required:int, done:int, complete:bool}
     */
    public static function progress(array $rows): array
    {
        $required = 0;
        $done = 0;
        foreach ($rows as $r) {
            if (empty($r['required'])) {
                continue;
            }
            $required++;
            if (($r['state'] ?? '') === self::DONE) {
                $done++;
            }
        }
        return ['required' => $required, 'done' => $done, 'complete' => $required > 0 && $done === $required];
    }

    /** "Free", "Free and Pro", "Free, Starter and Pro" (names escaped). */
    private static function names(array $products): string
    {
        $n = [];
        foreach ($products as $p) {
            $n[] = '&ldquo;' . self::esc((string) ($p['name'] ?? ('#' . (int) ($p['pid'] ?? 0)))) . '&rdquo;';
        }
        if (count($n) <= 1) {
            return (string) ($n[0] ?? '');
        }
        $last = array_pop($n);
        return implode(', ', $n) . ' and ' . $last;
    }

    private static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }

    /** "5 minutes ago", "3 hours ago", "2 days ago". */
    public static function ago(int $seconds): string
    {
        $seconds = max(0, $seconds);
        if ($seconds < 90) {
            return 'just now';
        }
        if ($seconds < 3570) {
            return (int) round($seconds / 60) . ' minutes ago';
        }
        if ($seconds < 129600) {
            $h = (int) round($seconds / 3600);
            return $h . ($h === 1 ? ' hour ago' : ' hours ago');
        }
        $d = (int) round($seconds / 86400);
        return $d . ($d === 1 ? ' day ago' : ' days ago');
    }

    /**
     * Read the facts from the store. The connection result is passed in by
     * the console (it reuses the dashboard's own usage call).
     *
     * @param array{modulelink:string, key_set:bool, connection:string, connection_error:string} $known
     * @return array<string,mixed>
     */
    public static function gather(array $known): array
    {
        $f = $known + ['now' => time()];

        $products = [];
        try {
            foreach (Capsule::table('tblproducts')->where('servertype', 'swarmz')->orderBy('order')->orderBy('id')->get() as $r) {
                $plan = trim((string) ($r->configoption1 ?? ''));
                if (class_exists('\\WHMCS\\Module\\Server\\Swarmz\\Helpers') && $plan === \WHMCS\Module\Server\Swarmz\Helpers::PLAN_NONE_LABEL) {
                    $plan = '';
                }
                $products[] = [
                    'pid'     => (int) $r->id,
                    'name'    => (string) $r->name,
                    'plan'    => $plan,
                    'retired' => ((int) ($r->retired ?? 0)) === 1,
                    'hidden'  => ((int) ($r->hidden ?? 0)) === 1,
                ];
            }
        } catch (\Throwable $e) {
            $products = [];
        }
        $f['products'] = $products;

        $f['upgrades'] = ['sellable' => 0, 'configured' => false];
        if (class_exists('\\WHMCS\\Module\\Server\\Swarmz\\Helpers')) {
            try {
                $catalog = \WHMCS\Module\Server\Swarmz\Helpers::whmcsPlanCatalog();
                if (is_array($catalog)) {
                    $sellable = isset($catalog['sellable']) && is_array($catalog['sellable']) ? count($catalog['sellable']) : 0;
                    $configured = null;
                    if (isset($catalog['upgrades'])) {
                        $configured = false;
                        foreach ((array) $catalog['upgrades'] as $targets) {
                            if (!empty($targets)) {
                                $configured = true;
                                break;
                            }
                        }
                    }
                    $f['upgrades'] = ['sellable' => $sellable, 'configured' => $configured];
                }
            } catch (\Throwable $e) {
                // left as "not configured"
            }
        }

        try {
            $f['system_url'] = PromptBox::systemUrl();
        } catch (\Throwable $e) {
            $f['system_url'] = '';
        }

        $f['cron_last'] = trim((string) self::setting('Daily Cron Last Run', ''));

        $ready = false;
        $left = 0;
        try {
            $ready = true;
            foreach (Updater::preflight() as $c) {
                if (empty($c['ok'])) {
                    $ready = false;
                }
            }
        } catch (\Throwable $e) {
            $ready = false;
        }
        $f['updates_ready'] = $ready;
        $f['leftover_dirs'] = isset($known['leftover_dirs']) ? (int) $known['leftover_dirs'] : $left;

        try {
            $f['prompts_captured'] = PromptBox::schemaReady() ? (int) Capsule::table(PromptBox::TABLE)->count() : 0;
        } catch (\Throwable $e) {
            $f['prompts_captured'] = 0;
        }

        $f['express_on'] = false;
        $f['express_plans'] = 0;
        if (class_exists('\\WHMCS\\Module\\Server\\Swarmz\\Helpers')) {
            try {
                $f['express_on'] = \WHMCS\Module\Server\Swarmz\Helpers::expressSignupEnabled();
                if (is_file(__DIR__ . '/ExpressSignup.php')) {
                    require_once __DIR__ . '/ExpressSignup.php';
                    $f['express_plans'] = count(ExpressSignup::expressProductIds());
                }
            } catch (\Throwable $e) {
                // left off
            }
        }

        $packs = 0;
        try {
            if (is_file(__DIR__ . '/CreditPacks.php')) {
                require_once __DIR__ . '/CreditPacks.php';
                foreach (CreditPacks::listAddons() as $a) {
                    if ((int) $a['credits'] > 0 && empty($a['retired'])) {
                        $packs++;
                    }
                }
            }
        } catch (\Throwable $e) {
            $packs = 0;
        }
        $f['packs_on_sale'] = $packs;

        $f['button_label'] = trim((string) self::setting('Editor Button Label', ''));
        $f['credit_term'] = trim((string) self::setting('Credit Term', ''));
        $f['support_url'] = trim((string) self::setting('Support URL', ''));
        return $f;
    }

    /** One saved addon setting, or $default. */
    private static function setting(string $key, string $default): string
    {
        try {
            $row = Capsule::table('tbladdonmodules')->where('module', 'swarmz')->where('setting', $key)->first(['value']);
            return $row ? (string) $row->value : $default;
        } catch (\Throwable $e) {
            return $default;
        }
    }
}
