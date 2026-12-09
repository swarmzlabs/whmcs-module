<?php
/**
 * Swarmz Reseller Console — the admin pages under Addons > Swarmz Reseller Console.
 *
 * Pages (swarmz_action=…): the set-up checklist ("setup", the home page
 * until every required step is done), the overview of customers, usage and
 * cost ("overview", the home page afterwards), Prompt Box, Credit packs,
 * Plans, Settings ("appearance" opens the same page), Updates, plus the
 * "testconn" and "adminsso" actions.
 *
 * The overview joins WHMCS's own service records (which customer, which
 * product, which workspace) to ONE account-wide /platform-usage call: the
 * usage call returns usage.by_workspace[] keyed by workspace_id, which is the
 * workspace id the provisioning module stores on each WHMCS service, so the
 * whole table costs a single API round-trip regardless of customer count.
 *
 * Every form that changes something carries WHMCS's admin form token and is
 * checked with check_token() before anything is saved (requireAdminToken).
 * Every value printed is escaped (esc). The API key is never printed.
 *
 * @copyright Swarmz Labs Ltd.
 * @license MIT
 */

namespace WHMCS\Module\Addon\Swarmz;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('You cannot access this file directly.');
}

// Reuse the provisioning (server) module's tested API client + helpers so the
// HTTP contract has a single source of truth. They ship together in the same
// release ZIP; if the server module is absent the console degrades gracefully.
$swarmzServerLib = __DIR__ . '/../../../servers/swarmz/lib';
if (is_file($swarmzServerLib . '/Api.php')) {
    require_once $swarmzServerLib . '/Exceptions.php';
    require_once $swarmzServerLib . '/Api.php';
    require_once $swarmzServerLib . '/Helpers.php';
}

require_once __DIR__ . '/PromptBox.php';
require_once __DIR__ . '/Settings.php';
require_once __DIR__ . '/Setup.php';

class Console
{
    /** Custom-field name the provisioning module writes the workspace id to. */
    const CUSTOM_FIELD_TENANT_ID = 'Swarmz Tenant ID';

    /** @var array */
    private $vars;
    /** @var string */
    private $modulelink;
    /** @var string */
    private $apiKey;
    /** @var string */
    private $baseUrl;
    /** @var bool */
    private $serverLibAvailable;
    /** @var array|null the connection check of this request (memo) */
    private $conn = null;
    /** @var array|null old module copies the console could not remove (memo) */
    private $leftovers = null;

    public function __construct(array $vars)
    {
        $this->vars = $vars;
        $this->modulelink = isset($vars['modulelink']) && $vars['modulelink'] !== ''
            ? (string) $vars['modulelink']
            : 'addonmodules.php?module=swarmz';
        $this->apiKey = isset($vars['API Key']) ? trim((string) $vars['API Key']) : '';
        // The key is kept encrypted in the database and WHMCS hands over the
        // stored value, so it is read through the one reader that decrypts
        // it. A key still stored as typed is encrypted here, now that both
        // module folders are known to be of this version.
        if (PromptBox::serverLibCurrent()) {
            \WHMCS\Module\Server\Swarmz\Helpers::protectStoredSettings();
            $this->apiKey = \WHMCS\Module\Server\Swarmz\Helpers::addonApiKey();
        } elseif (strpos($this->apiKey, 'swzenc1:') === 0) {
            $this->apiKey = '';
        }
        $base = isset($vars['API Base URL']) ? trim((string) $vars['API Base URL']) : '';
        $this->baseUrl = $base !== '' ? rtrim($base, '/') : 'https://api.swarmz.net';
        $this->serverLibAvailable = class_exists('\\WHMCS\\Module\\Server\\Swarmz\\Api');
    }

    public function render(): string
    {
        $action = isset($_REQUEST['swarmz_action']) ? (string) $_REQUEST['swarmz_action'] : '';
        $period = $this->safePeriod(isset($_REQUEST['period']) ? (string) $_REQUEST['period'] : '');

        $out = $this->styles();
        $out .= '<div class="swarmz-console">';

        if (!$this->serverLibAvailable) {
            $srvDir = __DIR__ . '/../../../servers/swarmz';
            if (is_dir($srvDir) && !is_file($srvDir . '/lib/Api.php')) {
                // The folder is THERE but PHP cannot read into it (or the
                // upload is partial). Almost always ownership/permissions.
                return $out . $this->notice('warning',
                    '<strong>The provisioning module is there but cannot be read.</strong> '
                    . '<code>modules/servers/swarmz/</code> exists, yet PHP cannot read '
                    . '<code>lib/Api.php</code> inside it. That is almost always file ownership or '
                    . 'permissions: everything under the module folders must be owned by the user PHP runs as, '
                    . 'folders <code>755</code>, files <code>644</code>. '
                    . 'Run <code>namei -l &hellip;/modules/servers/swarmz/lib/Api.php</code>, fix the first entry '
                    . 'that denies reading, then reload. A partial upload can cause this too: upload the release ZIP again.'
                ) . '</div>';
            }
            return $out . $this->notice('warning',
                'The Swarmz <strong>provisioning module</strong> was not found at '
                . '<code>modules/servers/swarmz/</code>. Upload both module folders from the release ZIP: '
                . 'the console uses its connection to Swarmz and the workspace ids it keeps on each service.'
            ) . '</div>';
        }

        // Admin sign-in to a customer's workspace (v1.11.0), from the
        // "Open workspace" button on the admin service page. On success
        // renderAdminSso() redirects and exits; returning here means failure.
        if ($action === 'adminsso') {
            return $out . $this->nav('') . $this->renderAdminSso() . '</div>';
        }

        $flash = '';
        if ($action === 'testconn') {
            $flash = $this->testConnectionNotice($period);
            $action = '';
        }
        if ($action === 'appearance') {
            $action = 'settings';
        }
        $pages = ['setup', 'overview', 'plans', 'promptbox', 'update', 'creditpacks', 'settings'];
        if (!in_array($action, $pages, true)) {
            $action = '';
        }
        // The two module folders have to be of the same version. While they
        // are not (a partial upload), only the Updates page is offered.
        if (!PromptBox::serverLibCurrent()) {
            $mixed = $this->notice('warning',
                '<strong>The module&rsquo;s two folders are not of the same version.</strong> '
                . '<code>modules/servers/swarmz/</code> is older than <code>modules/addons/swarmz/</code>. '
                . 'Install the update below, or upload both folders from the release ZIP again. '
                . 'Until then the console shows only this page.');
            return $out . $this->nav('update') . $mixed . $this->renderUpdatePage() . '</div>';
        }

        // Home: the set-up checklist until every required step is done,
        // the overview afterwards.
        $setupRows = null;
        if ($action === '' || $action === 'setup') {
            $setupRows = $this->setupRows($period);
            if ($action === '') {
                $action = Setup::progress($setupRows)['complete'] ? 'overview' : 'setup';
            }
        }

        $out .= $this->nav($action);
        $out .= $this->workingDirsNotice();
        $out .= $flash;

        switch ($action) {
            case 'setup':
                $out .= $this->renderSetup($setupRows);
                break;
            case 'plans':
                $out .= $this->renderPlans();
                break;
            case 'promptbox':
                $out .= $this->renderPromptBox();
                break;
            case 'update':
                $out .= $this->renderUpdatePage();
                break;
            case 'creditpacks':
                $out .= $this->renderCreditPacks();
                break;
            case 'settings':
                $out .= $this->renderSettings();
                break;
            default:
                $out .= $this->renderOverview($period);
        }
        return $out . '</div>';
    }

    // -------------------------------------------------------------- frame

    /** The console's page tabs: flat, underlined, one row. */
    private function nav(string $active): string
    {
        $tabs = [
            'setup'       => 'Set-up',
            'overview'    => 'Overview',
            'promptbox'   => 'Prompt Box',
            'creditpacks' => 'Credit packs',
            'plans'       => 'Plans',
            'settings'    => 'Settings',
            'update'      => 'Updates',
        ];
        $html = '';
        foreach ($tabs as $key => $label) {
            $on = $key === $active;
            $html .= '<a class="swz-nav-tab' . ($on ? ' swz-on' : '') . '"' . ($on ? ' aria-current="page"' : '')
                . ' href="' . $this->esc($this->link(['swarmz_action' => $key])) . '">' . $this->esc($label) . '</a>';
        }
        return '<nav class="swz-nav" aria-label="Reseller Console">' . $html . '</nav>';
    }

    /** A page heading: title, an optional tip, and actions on the right. */
    private function pageHead(string $title, string $tipHtml = '', string $actionsHtml = ''): string
    {
        return '<div class="swz-head"><h2 class="swz-h1">' . $this->esc($title) . '</h2>'
            . ($tipHtml !== '' ? $this->tip($tipHtml) : '')
            . '<span class="swz-grow"></span>'
            . ($actionsHtml !== '' ? '<div class="swz-head-actions">' . $actionsHtml . '</div>' : '')
            . '</div>';
    }

    /** A section heading inside a page (no box of its own). */
    private function sectionHead(string $title, string $tipHtml = '', string $actionHtml = '', string $id = ''): string
    {
        return '<div class="swz-sec-head"' . ($id !== '' ? ' id="' . $this->esc($id) . '"' : '') . '>'
            . '<h3 class="swz-h2">' . $this->esc($title) . '</h3>'
            . ($tipHtml !== '' ? $this->tip($tipHtml) : '')
            . '<span class="swz-grow"></span>' . $actionHtml . '</div>';
    }

    /**
     * A small "?" that shows its text on hover or keyboard focus. $html is
     * trusted markup (callers escape dynamic text).
     */
    private function tip(string $html): string
    {
        return '<span class="swz-tip" tabindex="0"><span class="swz-tip-i" aria-hidden="true">?</span>'
            . '<span class="swz-tip-t" role="tooltip">' . $html . '</span></span>';
    }

    // ---------------------------------------------------------- connection

    /**
     * The connection check of this request, run once: the account-wide
     * usage call the overview needs anyway. ok=false with nokey=true when
     * no API key is saved.
     *
     * @return array{ok:bool, nokey:bool, error:string, usage:?array}
     */
    private function connection(string $period): array
    {
        if ($this->conn !== null) {
            return $this->conn;
        }
        if ($this->apiKey === '') {
            return $this->conn = ['ok' => false, 'nokey' => true, 'error' => '', 'usage' => null];
        }
        try {
            $usage = $this->fetchUsage($period);
            return $this->conn = ['ok' => true, 'nokey' => false, 'error' => '', 'usage' => $usage];
        } catch (\Throwable $e) {
            return $this->conn = ['ok' => false, 'nokey' => false, 'error' => $this->connectionError($e), 'usage' => null];
        }
    }

    /** Why the connection failed, in plain words (never the key). */
    private function connectionError(\Throwable $e): string
    {
        if ($e instanceof \WHMCS\Module\Server\Swarmz\SwarmzApiException) {
            $s = $e->getStatusCode();
            if ($s === 401 || $s === 403) {
                return 'the API key was refused';
            }
            if ($s === 429) {
                return 'too many requests just now, try again in a minute';
            }
            if ($s >= 500) {
                return 'the platform could not answer (error ' . $s . ')';
            }
        }
        return $this->scrub($e->getMessage());
    }

    private function testConnectionNotice(string $period): string
    {
        $c = $this->connection($period);
        if ($c['nokey']) {
            return $this->notice('warning', 'There is no API key to test yet. '
                . '<a href="configaddonmods.php#swarmz">Enter it in the addon settings</a>.');
        }
        if ($c['ok']) {
            return $this->notice('success', '<strong>Connection works.</strong> The API key was accepted and Swarmz answered.');
        }
        return $this->notice('danger', '<strong>The connection failed:</strong> ' . $this->esc($c['error']) . '.');
    }

    // --------------------------------------------------------------- set-up

    /** The checklist rows for this store, from its live data. */
    private function setupRows(string $period): array
    {
        $c = $this->connection($period);
        $facts = Setup::gather([
            'modulelink'       => $this->modulelink,
            'key_set'          => !$c['nokey'],
            'connection'       => $c['nokey'] ? 'unchecked' : ($c['ok'] ? 'ok' : 'failed'),
            'connection_error' => $c['error'],
            'leftover_dirs'    => count($this->leftoverDirs()),
        ]);
        return Setup::rows($facts);
    }

    private function renderSetup(array $rows): string
    {
        $p = Setup::progress($rows);
        $pct = $p['required'] > 0 ? (int) round(100 * $p['done'] / $p['required']) : 0;
        $out = $this->pageHead('Set-up', 'Every row is checked against your store each time this page opens. '
            . 'Finish the required steps and the console opens on the Overview instead.');
        $out .= '<div class="swz-progress">'
            . '<div class="swz-progress-text"><strong>' . (int) $p['done'] . ' of ' . (int) $p['required'] . '</strong> required steps done'
            . ($p['complete'] ? ' &mdash; your store is ready to sell. <a href="' . $this->esc($this->link(['swarmz_action' => 'overview'])) . '">Go to the Overview</a>' : '')
            . '</div>'
            . '<div class="swz-bar" role="progressbar" aria-valuemin="0" aria-valuemax="' . (int) $p['required'] . '" aria-valuenow="' . (int) $p['done'] . '">'
            . '<span style="width:' . $pct . '%"></span></div></div>';

        $required = '';
        $optional = '';
        $n = 0;
        foreach ($rows as $r) {
            if (!empty($r['required']) || $r['state'] === Setup::NOT_NEEDED && in_array($r['key'], ['upgrades'], true)) {
                $n++;
                $required .= $this->setupRow($r, $n);
            } else {
                $optional .= $this->setupRow($r, 0);
            }
        }
        $out .= $this->sectionHead('Required');
        $out .= '<div class="swz-card swz-steps">' . $required . '</div>';
        $out .= $this->sectionHead('Optional', 'Not needed to sell, but each one makes the product easier to buy or to brand.');
        $out .= '<div class="swz-card swz-steps">' . $optional . '</div>';
        return $out;
    }

    /** One checklist row. Help and status are trusted HTML from Setup::rows(). */
    private function setupRow(array $r, int $number): string
    {
        $labels = [
            Setup::DONE       => 'Done',
            Setup::TODO       => 'To do',
            Setup::OPTIONAL   => 'Optional',
            Setup::NOT_NEEDED => 'Not needed',
        ];
        $state = isset($labels[$r['state']]) ? $r['state'] : Setup::TODO;
        $mark = $state === Setup::DONE
            ? '<svg viewBox="0 0 20 20" width="20" height="20" aria-hidden="true"><circle cx="10" cy="10" r="9" fill="currentColor"/><path d="M6 10.4l2.6 2.6L14 7.6" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>'
            : '<span class="swz-step-num">' . ($number > 0 ? (int) $number : '') . '</span>';
        $b = $r['button'];
        $btn = '<a class="swz-btn' . (!empty($b['primary']) ? ' swz-btn-primary' : '') . '" href="' . $this->esc($b['href']) . '">'
            . $this->esc($b['label']) . '</a>';
        return '<div class="swz-step swz-step-' . $state . '" id="step-' . $this->esc($r['key']) . '">'
            . '<div class="swz-step-mark">' . $mark . '</div>'
            . '<div class="swz-step-body">'
            . '<div class="swz-step-title">' . $this->esc($r['title'])
            . ' <span class="swz-state swz-state-' . $state . '">' . $labels[$state] . '</span></div>'
            . '<p class="swz-step-help">' . $r['help'] . '</p>'
            . '<p class="swz-step-status">' . $r['status'] . '</p>'
            . '</div>'
            . '<div class="swz-step-act">' . $btn . '</div>'
            . '</div>';
    }

    // ------------------------------------------------------------- overview

    private function renderOverview(string $period): string
    {
        $c = $this->connection($period);
        $setup = Setup::progress($this->setupRows($period));
        $setupLine = $setup['complete']
            ? '<p class="swz-setup-line"><span class="swz-dot swz-dot-ok"></span>Set-up complete. '
                . '<a href="' . $this->esc($this->link(['swarmz_action' => 'setup'])) . '">View the checklist</a></p>'
            : '<p class="swz-setup-line"><span class="swz-dot swz-dot-warn"></span>Set-up: ' . (int) $setup['done'] . ' of '
                . (int) $setup['required'] . ' required steps done. '
                . '<a href="' . $this->esc($this->link(['swarmz_action' => 'setup'])) . '">Continue set-up</a></p>';

        $out = $this->pageHead('Overview', 'Your customers, what they are using, and what it costs you.',
            '<a class="swz-btn" href="' . $this->esc($this->link(['swarmz_action' => 'overview', 'period' => $period])) . '">Refresh</a>');
        $out .= $setupLine;

        if ($c['nokey']) {
            return $out . $this->notice('info', 'Connect to Swarmz first: enter your API key in the '
                . '<a href="configaddonmods.php#swarmz">addon settings</a>. Usage and costs show here once it works.');
        }
        if (!$c['ok']) {
            return $out . $this->notice('danger', '<strong>Usage could not be loaded from Swarmz:</strong> '
                . $this->esc($c['error']) . '. <a href="' . $this->esc($this->link(['swarmz_action' => 'testconn'])) . '">Test the connection</a>');
        }

        try {
            $services = $this->gatherServices();
        } catch (\Throwable $e) {
            $services = [];
        }
        $usage = $c['usage'];
        $billing = $this->fetchBillingSummary();

        $out .= $this->renderUpdateBanner();
        $out .= $this->renderSummary($services, $usage);
        $out .= $this->renderBillingSummary($billing, $usage, $services, $period);
        $out .= $this->renderTable($services, $usage);
        return $out;
    }

    // -------------------------------------------------------------- data

    /**
     * Every WHMCS service that has a Swarmz tenant id stored on it, with its
     * client + product. One query, no per-service API calls.
     *
     * @return array<int,\stdClass>
     */
    private function gatherServices(): array
    {
        $rows = Capsule::table('tblhosting as h')
            ->join('tblcustomfieldsvalues as cfv', 'cfv.relid', '=', 'h.id')
            ->join('tblcustomfields as cf', function ($join) {
                $join->on('cf.id', '=', 'cfv.fieldid')
                    ->where('cf.type', '=', 'product')
                    ->where('cf.fieldname', '=', self::CUSTOM_FIELD_TENANT_ID);
            })
            ->leftJoin('tblproducts as p', 'p.id', '=', 'h.packageid')
            ->leftJoin('tblclients as cl', 'cl.id', '=', 'h.userid')
            ->where('cfv.value', '!=', '')
            ->whereNotNull('cfv.value')
            ->orderBy('h.id', 'desc')
            ->get([
                'h.id as serviceid',
                'h.userid as clientid',
                'h.domainstatus as status',
                'h.domain as domain',
                'p.name as productname',
                'cfv.value as tenantid',
                'cl.firstname as firstname',
                'cl.lastname as lastname',
                'cl.companyname as companyname',
            ]);

        // Normalize to a plain array.
        $out = [];
        foreach ($rows as $r) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * One account-wide /platform-usage call. Returns:
     *   - map:    tenant_id => USD spend { credits, ai, cloud } (the host's
     *             WHOLESALE cost — kept for the one "Wholesale cost" total).
     *   - bal:    tenant_id => per-lane CREDITS standing { build/cloud/ai
     *             used+total (+rollover/topup remaining on build) }, drawn from
     *             `balances.by_workspace[]`. This is what the console now shows
     *             per workspace (credits, not USD).
     *   - caps:   tenant_id => plan-caps map (balances.by_workspace[].caps) —
     *             the only source of plan limits + the per-lane grant TOTALS
     *             (monthly_cloud_credits / monthly_ai_credits).
     *   - totals: account-wide USD spend for the period.
     *
     * @return array{map:array<string,array>,bal:array<string,array>,caps:array<string,array>,totals:array,period:array}
     */
    private function fetchUsage(string $period): array
    {
        /** @var \WHMCS\Module\Server\Swarmz\Api $api */
        $api = new \WHMCS\Module\Server\Swarmz\Api($this->apiKey, $this->baseUrl);
        $res = $api->postPlatform('platform-usage', \WHMCS\Module\Server\Swarmz\Api::withPortal(['period' => $period], true));
        $usage = (isset($res['body']['usage']) && is_array($res['body']['usage'])) ? $res['body']['usage'] : [];
        $balances = (isset($res['body']['balances']) && is_array($res['body']['balances'])) ? $res['body']['balances'] : [];

        $map = [];
        $byWs = isset($usage['by_workspace']) && is_array($usage['by_workspace']) ? $usage['by_workspace'] : [];
        foreach ($byWs as $w) {
            if (empty($w['workspace_id'])) {
                continue;
            }
            $map[(string) $w['workspace_id']] = [
                'credits' => (float) ($w['credits_used'] ?? 0),
                'ai'      => (float) ($w['usd_credits'] ?? 0),
                'cloud'   => (float) ($w['cloud_usd'] ?? 0),
            ];
        }

        // Per-workspace plan caps + per-lane CREDIT standing from the balances
        // section. Both keyed by workspace_id (= the tenant_id on each service).
        $caps = [];
        $bal = [];
        $byWsBal = isset($balances['by_workspace']) && is_array($balances['by_workspace']) ? $balances['by_workspace'] : [];
        foreach ($byWsBal as $w) {
            if (empty($w['workspace_id'])) {
                continue;
            }
            $tid = (string) $w['workspace_id'];
            $wCaps = (isset($w['caps']) && is_array($w['caps'])) ? $w['caps'] : [];
            if (!empty($wCaps)) {
                $caps[$tid] = $wCaps;
            }
            $bal[$tid] = self::laneCreditsFromWorkspace($w, $wCaps);
        }

        return [
            'map'    => $map,
            'bal'    => $bal,
            'caps'   => $caps,
            'totals' => [
                'credits' => (float) ($usage['credits_used'] ?? 0),
                'ai'      => (float) ($usage['usd_credits'] ?? 0),
                'cloud'   => (float) ($usage['cloud_usd'] ?? 0),
            ],
            'period' => (isset($usage['period']) && is_array($usage['period'])) ? $usage['period'] : [],
        ];
    }

    /**
     * Distil one balances.by_workspace[] row into the per-lane CREDITS view the
     * console shows (used / total per lane, in credits — never USD). Mirrors the
     * server module's client-area credit mapping so the host and their customer
     * read the same numbers.
     *
     *   build : included_used / included_credits, plus rollover + top-up
     *           REMAINING (the extra credits available beyond the monthly grant).
     *   cloud : (monthly_cloud_credits − cloud_grant_remaining) / monthly_cloud_credits.
     *   ai    : (monthly_ai_credits    − ai_grant_remaining)    / monthly_ai_credits.
     *
     * A missing total is returned as null (→ "—"); a missing "used" as 0.
     *
     * @param array $w    One balances.by_workspace[] row.
     * @param array $caps That row's caps (grant totals live here for cloud/ai).
     * @return array{
     *   buildUsed:float, buildTotal:?float, rolloverRemaining:float, topupRemaining:float,
     *   cloudUsed:float, cloudTotal:?float, aiUsed:float, aiTotal:?float
     * }
     */
    private static function laneCreditsFromWorkspace(array $w, array $caps): array
    {
        $num = static function ($v): ?float {
            return is_numeric($v) ? (float) $v : null;
        };

        // ---- Build (monthly included) lane ----
        $buildTotal = $num($w['included_credits'] ?? null);
        $buildUsed  = (float) ($num($w['included_used'] ?? null) ?? 0.0);

        // Rollover remaining (carried-over credits still available).
        $rollRemaining = $num($w['rollover_remaining'] ?? null) ?? 0.0;

        // Top-up remaining (one-off purchased credits still available).
        $topupRemaining = $num($w['topup_available'] ?? null);
        if ($topupRemaining === null) {
            $purchased = $num($w['purchased_total'] ?? null);
            $consumed  = $num($w['purchased_consumed'] ?? null);
            $topupRemaining = ($purchased !== null)
                ? max(0.0, $purchased - ($consumed ?? 0.0))
                : 0.0;
        }

        // ---- Cloud lane: total from caps, used = total − remaining ----
        $cloudTotal = $num($caps['monthly_cloud_credits'] ?? null);
        $cloudRemaining = $num($w['cloud_grant_remaining'] ?? null);
        $cloudUsed = ($cloudTotal !== null && $cloudRemaining !== null)
            ? max(0.0, $cloudTotal - $cloudRemaining)
            : 0.0;

        // ---- AI lane: total from caps, used = total − remaining ----
        $aiTotal = $num($caps['monthly_ai_credits'] ?? null);
        $aiRemaining = $num($w['ai_grant_remaining'] ?? null);
        $aiUsed = ($aiTotal !== null && $aiRemaining !== null)
            ? max(0.0, $aiTotal - $aiRemaining)
            : 0.0;

        return [
            'buildUsed'         => $buildUsed,
            'buildTotal'        => $buildTotal,
            'rolloverRemaining' => $rollRemaining,
            'topupRemaining'    => (float) $topupRemaining,
            'cloudUsed'         => $cloudUsed,
            'cloudTotal'        => $cloudTotal,
            'aiUsed'            => $aiUsed,
            'aiTotal'           => $aiTotal,
        ];
    }

    /**
     * Fetch the consolidated /platform-billing-summary, which carries the
     * account-level purchased-vs-consumed + upcoming-invoice picture that
     * /platform-usage alone can't give.
     *
     * AUTH CAVEAT: the deployed platform-billing-summary authenticates the
     * account *owner's Supabase user JWT*, NOT the sk_live_ platform key we
     * hold. Called with the key it returns 401/403. We therefore treat an
     * auth failure as "summary not available over this surface" and degrade to
     * the platform-usage aggregate (which IS key-authed). If/when the endpoint
     * gains key-auth, this lights up automatically with no further changes.
     *
     * @return array{available:bool,reason:?string,body:array}
     */
    private function fetchBillingSummary(): array
    {
        try {
            /** @var \WHMCS\Module\Server\Swarmz\Api $api */
            $api = new \WHMCS\Module\Server\Swarmz\Api($this->apiKey, $this->baseUrl);
            $res = $api->billingSummary();
            $body = (isset($res['body']) && is_array($res['body'])) ? $res['body'] : [];
            return ['available' => true, 'reason' => null, 'body' => $body];
        } catch (\WHMCS\Module\Server\Swarmz\SwarmzApiException $e) {
            // 401/403 is the EXPECTED outcome with key auth — degrade quietly.
            $code = $e->getStatusCode();
            $reason = ($code === 401 || $code === 403) ? 'key_auth_unsupported' : ('http_' . $code);
            return ['available' => false, 'reason' => $reason, 'body' => []];
        } catch (\Throwable $e) {
            return ['available' => false, 'reason' => 'unavailable', 'body' => []];
        }
    }

    // ------------------------------------------------------------- render

    /**
     * Render the "Plans" view — the account's named plans (from the new
     * key-authed platform-plans endpoint) as a table of their entitlements, so
     * the host can see at a glance what each plan grants and which `code` to put
     * in a product's "Plan" config option.
     *
     * Reuses the provisioning module's Api::listPlans(). Degrades gracefully:
     * an unreachable / undeployed endpoint, or zero plans, renders a tidy note
     * instead of an error (mirrors the dashboard's tolerance).
     */
    private function renderPlans(): string
    {
        $back = '';
        $title = $this->pageHead('Plans',
            'The plans in your Swarmz account. Choose one on each WHMCS product&rsquo;s Module Settings tab; '
            . 'the plan decides the credits and limits the customer gets.',
            '<a class="swz-btn" href="configproducts.php">Open products</a>');
        $intro = '';
        if ($this->apiKey === '') {
            return $title . $this->notice('info', 'Connect to Swarmz first: enter your API key in the '
                . '<a href="configaddonmods.php#swarmz">addon settings</a>. Your plans show here once it works.');
        }

        $plans = [];
        try {
            /** @var \WHMCS\Module\Server\Swarmz\Api $api */
            $api = new \WHMCS\Module\Server\Swarmz\Api($this->apiKey, $this->baseUrl);
            $plans = $api->listPlans();
        } catch (\WHMCS\Module\Server\Swarmz\SwarmzApiException $e) {
            $code = $e->getStatusCode();
            $why = ($code === 401 || $code === 403) ? 'the API key was refused'
                : ($code === 404 ? 'your Swarmz account cannot list plans yet'
                : 'Swarmz answered: ' . $this->esc($this->scrub($e->getMessage())));
            return $back . $title . $this->notice('warning',
                'The plans could not be loaded: ' . $why . '. Every product needs a plan before it can set up a workspace.'
            );
        } catch (\Throwable $e) {
            return $back . $title . $this->notice('danger',
                'The plans could not be loaded: ' . $this->esc($this->scrub($e->getMessage()))
            );
        }

        if (empty($plans)) {
            return $back . $title . $intro . $this->notice('info',
                'Your Swarmz account has no plans yet. Create them in your Swarmz partner dashboard; '
                . 'every product needs one before it can set up a workspace.'
            );
        }

        $rows = '';
        foreach ($plans as $p) {
            if (!is_array($p)) {
                continue;
            }
            $rows .= '<tr>'
                . '<td>' . $this->esc((string) ($p['display_name'] ?? ($p['code'] ?? '—'))) . '</td>'
                . '<td><code>' . $this->esc((string) ($p['code'] ?? '')) . '</code></td>'
                . '<td class="swz-num">' . $this->planNum($p['monthly_credits'] ?? null) . '</td>'
                . '<td class="swz-num">' . $this->planFreeGrant($p) . '</td>'
                . '<td class="swz-num">' . $this->planLaneGrant($p, 'monthly_cloud_credits', 'cloud_credit_mode') . '</td>'
                . '<td class="swz-num">' . $this->planLaneGrant($p, 'monthly_ai_credits', 'ai_credit_mode') . '</td>'
                . '<td class="swz-num">' . $this->planNum($p['monthly_credit_cap'] ?? null) . '</td>'
                . '<td class="swz-num">' . $this->planNum($p['rollover_months'] ?? null) . '</td>'
                . '<td class="swz-num">' . $this->planLimit($p['max_projects'] ?? null) . '</td>'
                . '<td class="swz-num">' . $this->planLimit($p['max_published_projects'] ?? null) . '</td>'
                . '<td class="swz-num">' . $this->planDomains($p) . '</td>'
                . '<td>' . $this->esc((string) ($p['max_compute_size'] ?? '—')) . '</td>'
                . '<td class="swz-num">' . $this->planCloudCap($p['cloud_budget_cap'] ?? null) . '</td>'
                . '<td class="swz-num">' . $this->planPrice($p) . '</td>'
                . '</tr>';
        }

        $table = '<div class="swz-card swz-tablewrap"><table class="swz-table">'
            . '<thead><tr>'
            . '<th>Plan</th><th>Code</th>'
            . '<th class="swz-num">Monthly credits</th><th class="swz-num">Free</th>'
            . '<th class="swz-num">Cloud</th><th class="swz-num">AI</th>'
            . '<th class="swz-num">Monthly cap</th><th class="swz-num">Rollover</th>'
            . '<th class="swz-num">Projects</th><th class="swz-num">Published</th>'
            . '<th class="swz-num">Domains</th><th>Compute</th>'
            . '<th class="swz-num">Cloud limit</th><th class="swz-num">Your cost</th>'
            . '</tr></thead><tbody>' . $rows . '</tbody></table></div>'
            . '<p class="swz-foot">&infin; means no limit. &ldquo;Your cost&rdquo; is what Swarmz charges you for the plan; '
            . 'your own price is set on the product&rsquo;s Pricing tab in WHMCS.</p>';

        return $back . $title . $intro . $table;
    }

    private function renderPromptBox(): string
    {
        $systemUrl = rtrim(PromptBox::systemUrl(), '/');
        $jsUrl = $systemUrl . '/modules/addons/swarmz/promptbox.php?a=js';

        $out = $this->pageHead('Prompt Box',
            'Visitors describe the site they want, pick a plan, and land in your WHMCS cart with their words attached. '
            . 'When the order is set up, the editor starts building it on their first visit.');

        $products = PromptBox::swarmzProducts();
        $visible = array_values(array_filter($products, function ($p) {
            return empty($p['hidden']);
        }));

        // ---- Embed code (built in the browser; nothing is stored) ----
        $out .= $this->sectionHead('Embed code', 'Paste one script tag on any page of your website: plain HTML, WordPress or any site builder.');
        if (empty($products)) {
            $out .= $this->notice('warning',
                'No product uses the Swarmz module yet. Create one under System Settings &rarr; Products/Services, '
                . 'set its module to Swarmz and choose a plan, then come back here for the code.');
        } elseif ($systemUrl === '') {
            $out .= $this->notice('warning',
                'WHMCS has no System URL, so the code has no address to load from. Set it under System Settings &rarr; '
                . 'General Settings &rarr; WHMCS System URL (an https address).');
        } else {
            $pool = !empty($visible) ? $visible : $products;
            $productOptions = '';
            foreach ($pool as $p) {
                $productOptions .= '<option value="' . (int) $p['pid'] . '" data-name="' . $this->esc($p['name']) . '">'
                    . $this->esc($p['name']) . '</option>';
            }
            $out .= '<div class="swz-card swz-builder">'
                . '<div class="swz-builder-form">'
                . $this->field('Product', '<select id="swzpb-pid" class="swz-input">' . $productOptions . '</select>',
                    'The plan the box orders.')
                . $this->field('Button text', '<input id="swzpb-button" class="swz-input" type="text" value="Start building">')
                . $this->field('Text in the empty box', '<input id="swzpb-placeholder" class="swz-input" type="text" value="Describe the site you want to build&hellip;">')
                . $this->field('Colours', '<select id="swzpb-theme" class="swz-input">'
                    . '<option value="auto">Follow the visitor&rsquo;s device</option><option value="light">Light</option><option value="dark">Dark</option>'
                    . '</select>')
                . $this->field('Accent colour', '<input id="swzpb-accent" class="swz-input swz-color" type="color" value="#4f46e5">')
                . '</div>'
                . '<div class="swz-builder-out">'
                . '<div class="swz-label">Code</div>'
                . '<pre id="swzpb-snippet" class="swz-code"></pre>'
                . '<div class="swz-actions-row"><button type="button" class="swz-btn swz-btn-primary" id="swzpb-copy">Copy code</button>'
                . '<span id="swzpb-copied" class="swz-ok-text" role="status" style="display:none;">Copied</span>'
                . $this->tip('To offer several plans in the box, add a <code>data-plans</code> attribute: the comment at the top '
                    . 'of the code shows the format. Each entry names one of your products, with the label and price text to show.')
                . '</div>'
                . '<div class="swz-label" style="margin-top:18px;">Preview ' . $this->tip('This is the real box. Sending it here really adds the plan to a cart.') . '</div>'
                . '<div id="swzpb-preview" class="swz-preview"></div>'
                . '</div>'
                . '</div>';

            // Builder JS: rebuild the code + preview on any change.
            $jsUrlJson = json_encode($jsUrl, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
            $out .= '<script>(function(){'
                . 'var jsUrl=' . $jsUrlJson . ';'
                . 'function esc(s){return String(s).replace(/&/g,"&amp;").replace(/"/g,"&quot;").replace(/</g,"&lt;");}'
                . 'function plain(s){return String(s||"").replace(/[\\\\"<>\']/g,"");}'
                . 'function read(){var sel=document.getElementById("swzpb-pid");var o=sel.options[sel.selectedIndex];return {'
                . 'pid:sel.value,name:o?o.getAttribute("data-name"):"",'
                . 'button:document.getElementById("swzpb-button").value,'
                . 'placeholder:document.getElementById("swzpb-placeholder").value,'
                . 'theme:document.getElementById("swzpb-theme").value,'
                . 'accent:document.getElementById("swzpb-accent").value};}'
                . 'function snippet(c){return "<!-- Prompt Box: paste where the box should appear. -->\n"'
                . '+"<!-- Several plans? Add: data-plans=\'[{\\"pid\\":"+c.pid+",\\"label\\":\\""+plain(c.name)+"\\",\\"price\\":\\"your price\\"}]\' -->\n"'
                . '+"<script src=\""+jsUrl+"\"\n"'
                . '+"        data-pid=\""+c.pid+"\"\n"'
                . '+"        data-button=\""+esc(c.button)+"\"\n"'
                . '+"        data-placeholder=\""+esc(c.placeholder)+"\"\n"'
                . '+"        data-theme=\""+c.theme+"\"\n"'
                . '+"        data-accent=\""+c.accent+"\"\n"'
                . '+"        async><\/script>";}'
                . 'function render(){var c=read();'
                . 'document.getElementById("swzpb-snippet").textContent=snippet(c);'
                . 'var pv=document.getElementById("swzpb-preview");pv.innerHTML="";'
                . 'var s=document.createElement("script");s.src=jsUrl+"&_="+Date.now();'
                . 's.setAttribute("data-pid",c.pid);s.setAttribute("data-button",c.button);'
                . 's.setAttribute("data-placeholder",c.placeholder);s.setAttribute("data-theme",c.theme);'
                . 's.setAttribute("data-accent",c.accent);s.setAttribute("data-target","#swzpb-preview");s.async=true;'
                . 'pv.appendChild(s);}'
                . '["swzpb-pid","swzpb-button","swzpb-placeholder","swzpb-theme","swzpb-accent"].forEach(function(id){'
                . 'document.getElementById(id).addEventListener("change",render);'
                . 'document.getElementById(id).addEventListener("input",render);});'
                . 'document.getElementById("swzpb-copy").addEventListener("click",function(ev){ev.preventDefault();'
                . 'var t=document.getElementById("swzpb-snippet").textContent;'
                . 'if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(t);}'
                . 'else{var ta=document.createElement("textarea");ta.value=t;document.body.appendChild(ta);ta.select();document.execCommand("copy");document.body.removeChild(ta);}'
                . 'var ok=document.getElementById("swzpb-copied");ok.style.display="inline";setTimeout(function(){ok.style.display="none";},1600);});'
                . 'render();'
                . '})();</script>';
        }

        $out .= $this->renderExpressSignupCard();
        $out .= $this->renderExistingCustomersCard();

        // ---- Recently captured prompts ----
        $out .= $this->sectionHead('Recent prompts', 'The last 20 prompts sent from the box, and how far each one got.');
        $intents = PromptBox::recentIntents(20);
        if (empty($intents)) {
            $out .= '<p class="swz-p">None yet. Prompts your visitors send show here.</p>';
        } else {
            $productNames = [];
            foreach ($products as $p) {
                $productNames[(int) $p['pid']] = $p['name'];
            }
            $rows = '';
            foreach ($intents as $it) {
                $prompt = (string) $it->prompt;
                if (function_exists('mb_substr')) {
                    $excerpt = mb_substr($prompt, 0, 90) . (mb_strlen($prompt) > 90 ? '…' : '');
                } else {
                    $excerpt = substr($prompt, 0, 90) . (strlen($prompt) > 90 ? '…' : '');
                }
                if (!empty($it->used_at)) {
                    $status = '<span class="swz-badge swz-badge-ok">Building</span>';
                } elseif (!empty($it->service_id)) {
                    $status = '<span class="swz-badge swz-badge-warn">Ordered</span>';
                } else {
                    $status = '<span class="swz-badge swz-badge-neutral">Sent</span>';
                }
                $service = !empty($it->service_id)
                    ? '<a href="clientsservices.php?id=' . (int) $it->service_id . '">#' . (int) $it->service_id . '</a>'
                    : '&mdash;';
                $rows .= '<tr>'
                    . '<td class="swz-nowrap">' . $this->esc((string) $it->created_at) . '</td>'
                    . '<td>' . $this->esc($productNames[(int) $it->pid] ?? ('#' . (int) $it->pid)) . '</td>'
                    . '<td>' . $this->esc($excerpt) . '</td>'
                    . '<td>' . $status . '</td>'
                    . '<td>' . $service . '</td>'
                    . '</tr>';
            }
            $out .= '<div class="swz-card swz-tablewrap"><table class="swz-table"><thead><tr>'
                . '<th>Sent</th><th>Product</th><th>Prompt</th><th>State</th><th>Service</th>'
                . '</tr></thead><tbody>' . $rows . '</tbody></table></div>';
        }

        $out .= $this->renderExpressAttempts();
        $out .= $this->renderExistingLogins();

        return $out;
    }

    /**
     * Customers who already have an account (v1.26.0): which of their
     * workspaces a storefront prompt is offered for first, what a customer
     * with no usable workspace is set up on (Starter Product), and whether a
     * classic-cart order that is set up at once opens the editor from the
     * order-complete page.
     */
    private function renderExistingCustomersCard(): string
    {
        $saved = '';
        $products = PromptBox::swarmzProducts();
        $productIds = [];
        foreach ($products as $p) {
            $productIds[] = (int) $p['pid'];
        }

        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['swz_ec_save'])) {
            $this->requireAdminToken();
            $policyIn = strtolower(trim((string) ($_POST['swz_ec_policy'] ?? 'recent')));
            if (!in_array($policyIn, \WHMCS\Module\Server\Swarmz\Helpers::EXISTING_CUSTOMER_POLICIES, true)) {
                $policyIn = 'recent';
            }
            // Only a product of this module may be the starter; anything
            // else (or "send them to the cart") stores '' = none.
            $starterIn = filter_var($_POST['swz_ec_starter'] ?? '', FILTER_VALIDATE_INT);
            $starterIn = ($starterIn !== false && in_array((int) $starterIn, $productIds, true)) ? (string) (int) $starterIn : '';
            $openIn = !empty($_POST['swz_ec_open_after_checkout']) ? 'on' : 'off';
            $this->saveAddonSetting('Existing Customer Workspace', $policyIn);
            $this->saveAddonSetting('Starter Product', $starterIn);
            $this->saveAddonSetting('Open Editor After Checkout', $openIn);
            $saved = $this->notice('success', 'Saved. It applies to the next customer who signs in with a prompt.');
        }

        $policy = \WHMCS\Module\Server\Swarmz\Helpers::existingCustomerPolicy();
        $starter = \WHMCS\Module\Server\Swarmz\Helpers::starterProductId();
        $openAfter = \WHMCS\Module\Server\Swarmz\Helpers::openEditorAfterCheckout();
        $token = $this->adminFormToken();

        $policies = [
            'recent' => ['The one they opened last', 'Recommended. Workspaces never opened since this version count by age, newest first.'],
            'newest' => ['The newest one', 'The workspace ordered most recently.'],
            'oldest' => ['The oldest one', 'The workspace they have had longest.'],
            'ask'    => ['None: let them pick', 'Their workspaces are listed, last opened first.'],
        ];
        $policyOptions = '';
        foreach ($policies as $key => $info) {
            $policyOptions .= '<label class="swz-check">'
                . '<input type="radio" name="swz_ec_policy" value="' . $this->esc($key) . '"' . ($key === $policy ? ' checked' : '') . ' />'
                . '<span><strong>' . $this->esc($info[0]) . '</strong> ' . $this->tip($this->esc($info[1])) . '</span>'
                . '</label>';
        }

        $starterOptions = '<option value=""' . ($starter <= 0 ? ' selected' : '') . '>None: send them to the cart</option>';
        foreach ($products as $p) {
            $pid = (int) $p['pid'];
            $starterOptions .= '<option value="' . $pid . '"' . ($pid === $starter ? ' selected' : '') . '>'
                . $this->esc($p['name']) . (!empty($p['hidden']) ? ' (hidden)' : '') . '</option>';
        }

        $out = $this->sectionHead('Customers who already have an account',
            'A visitor with an account is asked to sign in, prompt kept. Then they see the prompt on a short page that lists '
            . 'their workspaces, each with a &ldquo;Build it here&rdquo; button, plus &ldquo;Start a new workspace&rdquo;.',
            '', 'existing');
        $out .= $saved;
        $out .= '<form method="post" class="swz-card swz-form" action="' . $this->esc($this->link(['swarmz_action' => 'promptbox'])) . '#existing">'
            . $token
            . '<input type="hidden" name="swz_ec_save" value="1" />'
            . '<div class="swz-form-grid">'
            . '<fieldset class="swz-fieldset"><legend class="swz-label">Which workspace is offered first?</legend>' . $policyOptions
            . '<p class="swz-hint">Workspaces with no credits left are not listed (when the customer has two to five).</p></fieldset>'
            . '<div>'
            . $this->field('For customers with no workspace',
                '<select name="swz_ec_starter" class="swz-input">' . $starterOptions . '</select>',
                'A free product here is offered as &ldquo;Start a new workspace&rdquo;: one click sets it up and opens the editor. '
                . 'A paid product, or none, sends them to the cart with the prompt kept.')
            . '<label class="swz-check">'
            . '<input type="checkbox" name="swz_ec_open_after_checkout" value="1"' . ($openAfter ? ' checked' : '') . ' />'
            . '<span><strong>Open the editor after checkout</strong> '
            . $this->tip('When a cart order is set up at once (free products), the editor opens with the prompt building '
                . 'instead of the &ldquo;order complete&rdquo; page.') . '</span>'
            . '</label></div>'
            . '</div>'
            . '<div class="swz-actions-row"><button type="submit" class="swz-btn swz-btn-primary">Save</button></div>'
            . '</form>';
        return $out;
    }

    /**
     * Recent sign-ins with a prompt (v1.26.0): the last ~20 times a signed-in
     * customer arrived with a prompt and what happened: an existing workspace
     * opened, a new one set up, sent to the cart, shown the list, or failed
     * (and why, in the detail).
     */
    private function renderExistingLogins(): string
    {
        $out = $this->sectionHead('Recent sign-ins with a prompt',
            'Customers who signed in with a prompt, and cart orders that opened the editor after checkout, newest first.');

        $rows = [];
        try {
            if (is_file(__DIR__ . '/ExistingCustomer.php')) {
                require_once __DIR__ . '/ExistingCustomer.php';
                $rows = ExistingCustomer::recentLogins(20);
            }
        } catch (\Throwable $e) {
            $rows = [];
        }
        if (empty($rows)) {
            return $out . '<p class="swz-p">None yet.</p>';
        }

        $labels = [
            'opened'          => ['Opened a workspace', 'swz-badge-ok'],
            'new_workspace'   => ['New workspace', 'swz-badge-ok'],
            'checkout_open'   => ['Opened after checkout', 'swz-badge-ok'],
            'cart'            => ['Sent to the cart', 'swz-badge-info'],
            'chooser'         => ['Shown their workspaces', 'swz-badge-neutral'],
            'failed'          => ['Failed', 'swz-badge-bad'],
            'checkout_failed' => ['Failed', 'swz-badge-bad'],
        ];
        $body = '';
        foreach ($rows as $r) {
            $outcome = (string) ($r->outcome ?? '');
            $lab = $labels[$outcome] ?? [$outcome !== '' ? $outcome : 'Unknown', 'swz-badge-neutral'];
            $clientId = (int) ($r->client_id ?? 0);
            $serviceId = (int) ($r->service_id ?? 0);
            $body .= '<tr>'
                . '<td class="swz-nowrap">' . $this->esc((string) ($r->created_at ?? '')) . '</td>'
                . '<td>' . ($clientId > 0 ? '<a href="clientssummary.php?userid=' . $clientId . '">#' . $clientId . '</a>' : '&mdash;') . '</td>'
                . '<td>' . ($serviceId > 0 ? '<a href="clientsservices.php?id=' . $serviceId . '">#' . $serviceId . '</a>' : '&mdash;') . '</td>'
                . '<td><span class="swz-badge ' . $lab[1] . '">' . $this->esc($lab[0]) . '</span></td>'
                . '<td>' . $this->esc($this->loginNote((string) ($r->note ?? ''))) . '</td>'
                . '</tr>';
        }
        return $out . '<div class="swz-card swz-tablewrap"><table class="swz-table"><thead><tr>'
            . '<th>Time</th><th>Client</th><th>Service</th><th>What happened</th><th>Detail</th>'
            . '</tr></thead><tbody>' . $body . '</tbody></table></div>';
    }

    /** Older entries were written as "2 workspace(s) offered"; show them in today's words. */
    private function loginNote(string $note): string
    {
        if (preg_match('/^(\d+) workspace\(s\) offered$/', $note, $m)) {
            return (int) $m[1] === 1 ? '1 workspace listed' : (int) $m[1] . ' workspaces listed';
        }
        if ($note === 'no workspace yet — starter offered') {
            return 'no workspace yet, a new one offered';
        }
        return $note;
    }

    /**
     * Recent sign-ups without checkout: the last ~20 attempts, each with the
     * step the sign-up reached and its outcome. The widget endpoint is
     * public, so WHMCS's Module Log never sees these; this list (from
     * mod_swarmz_express_attempts) is where a host, or support, sees why a
     * given sign-up did not go through. Shown whether the switch is on or
     * off: a host who just switched it off still needs the history.
     */
    private function renderExpressAttempts(): string
    {
        $out = $this->sectionHead('Recent sign-ups without checkout',
            'Every attempt, newest first, with the last step it reached. Use it to see where and why one did not go through.');

        $rows = PromptBox::recentExpressAttempts(20);
        if (empty($rows)) {
            return $out . '<p class="swz-p">None yet.</p>';
        }

        $body = '';
        foreach ($rows as $r) {
            $step = trim((string) ($r->step ?? ''));
            if ($step === '') {
                $outcome = '<span class="swz-badge swz-badge-neutral">In progress</span>';
            } elseif (strpos($step, 'ok') === 0) {
                $outcome = '<span class="swz-badge swz-badge-ok">Signed up</span>';
            } elseif ($step === 'site_not_allowed') {
                $outcome = '<span class="swz-badge swz-badge-neutral">Website not on your list</span>';
            } elseif ($step === 'hourly_ceiling' || $step === 'checkout_required') {
                $outcome = '<span class="swz-badge swz-badge-neutral">Sent to the cart</span>';
            } else {
                $outcome = '<span class="swz-badge swz-badge-bad">Failed</span>';
            }
            $prefix = trim((string) ($r->note ?? ''));
            $who = $prefix !== '' ? $this->esc($prefix) . '&hellip;' : '&mdash;';
            if ($step === 'site_not_allowed') {
                // This row has no visitor: its note is the website's name.
                $who = $prefix !== '' ? 'from ' . $this->esc($prefix) : '&mdash;';
            }
            $body .= '<tr>'
                . '<td class="swz-nowrap">' . $this->esc((string) $r->created_at) . '</td>'
                . '<td>' . $who . '</td>'
                . '<td>' . ($step !== '' ? '<code>' . $this->esc($step) . '</code>' : '&mdash;') . '</td>'
                . '<td>' . $outcome . '</td>'
                . '</tr>';
        }

        return $out . '<div class="swz-card swz-tablewrap"><table class="swz-table"><thead><tr>'
            . '<th>Time</th><th>Email starts with</th><th>Last step</th><th>Outcome</th>'
            . '</tr></thead><tbody>' . $body . '</tbody></table></div>';
    }

    /**
     * Sign-up without checkout for the Prompt Box (promptbox.php?a=express).
     * Off by default; the endpoint itself checks
     * Helpers::expressSignupEnabled() again, so this form is a convenience,
     * never the only gate. Typed values that are not saved as typed are
     * explained next to their field (Settings::cleanExpress).
     */
    private function renderExpressSignupCard(): string
    {
        require_once __DIR__ . '/ExpressSignup.php';
        $products = PromptBox::swarmzProducts();
        $saved = '';
        $notes = [];
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['swz_express_save'])) {
            $this->requireAdminToken();
            $catalog = [];
            foreach ($products as $p) {
                $catalog[(int) $p['pid']] = ['name' => (string) $p['name'], 'free' => ExpressSignup::isFreeProduct((int) $p['pid'])];
            }
            $clean = Settings::cleanExpress([
                'enabled'      => $_POST['swz_express_enabled'] ?? '',
                'tos_url'      => $_POST['swz_express_tos_url'] ?? '',
                'min_password' => $_POST['swz_express_min_password'] ?? '',
                'pids'         => isset($_POST['swz_express_pids']) && is_array($_POST['swz_express_pids']) ? $_POST['swz_express_pids'] : [],
                'sites'        => $_POST['swz_express_sites'] ?? '',
                'hourly'       => $_POST['swz_express_hourly'] ?? '',
            ], $catalog, $this->savedSettings([Settings::EXPRESS_TOS, Settings::EXPRESS_MIN_PASSWORD, Settings::EXPRESS_CEILING]));
            foreach ($clean['values'] as $k => $v) {
                $this->saveAddonSetting($k, $v);
            }
            $notes = $clean['notes'];
            $saved = empty($notes)
                ? $this->notice('success', 'Saved. Visitors get the change the next time they load a page with the box.')
                : $this->notice('warning', 'Saved, but not everything as typed. The fields below say what changed.');
        }

        $enabled = \WHMCS\Module\Server\Swarmz\Helpers::expressSignupEnabled();
        $tosUrl = \WHMCS\Module\Server\Swarmz\Helpers::expressTosUrl();
        $minPassword = \WHMCS\Module\Server\Swarmz\Helpers::expressMinPassword();
        $sites = \WHMCS\Module\Server\Swarmz\Helpers::expressSites();
        $hourly = \WHMCS\Module\Server\Swarmz\Helpers::expressHourlyCeiling();
        $token = $this->adminFormToken();

        // Websites the box was asked for from that are not on the list:
        // named here so the store can add its own. The names come from what
        // browsers (or anyone else) sent, so the note says to check them.
        $refusedNotice = '';
        if ($enabled) {
            $refused = [];
            foreach (PromptBox::recentRefusedSites(1) as $host) {
                $refused[] = '<strong>' . $this->esc($host) . '</strong>';
            }
            if (!empty($refused)) {
                $one = count($refused) === 1;
                $refusedNotice = $this->notice('warning', 'In the last day the sign-up was asked for from ' . implode(', ', $refused)
                    . ', which ' . ($one ? 'is' : 'are') . ' not on your list of websites. Visitors there go through the cart. '
                    . 'Add ' . ($one ? 'it' : 'one') . ' under &ldquo;Websites that show the box&rdquo; below only if you know the website as your own: '
                    . 'anyone can make a name appear here.');
            }
        }

        // One row per product of this module: a free one can be ticked, one
        // with a price always goes through the cart.
        $choice = \WHMCS\Module\Server\Swarmz\Helpers::expressProductChoice();
        $planRows = '';
        foreach ($products as $p) {
            $pid = (int) $p['pid'];
            $free = ExpressSignup::isFreeProduct($pid);
            $checked = $free && ($choice === null ? empty($p['hidden']) : in_array($pid, $choice, true));
            if (!$free) {
                $note = 'Has a price, a setup fee or paid options, so it always goes through the cart.';
            } elseif (!ExpressSignup::isOrderableProduct($pid)) {
                $note = 'Free, but retired or out of stock, so it goes to the cart until it is on sale again.';
            } else {
                $note = 'Free.';
            }
            $planRows .= '<label class="swz-check' . ($free ? '' : ' swz-check-off') . '">'
                . '<input type="checkbox" name="swz_express_pids[]" value="' . $pid . '"'
                . ($checked ? ' checked' : '') . ($free ? '' : ' disabled') . ' />'
                . '<span><strong>' . $this->esc($p['name']) . '</strong>' . (!empty($p['hidden']) ? ' (hidden)' : '')
                . ' &mdash; ' . $note . '</span></label>';
        }
        if ($planRows === '') {
            $planRows = '<p class="swz-hint">No product uses the Swarmz module yet.</p>';
        } elseif ($choice === null) {
            $planRows .= '<p class="swz-hint">Nothing saved yet, so every free plan that is not hidden counts as ticked. Save to keep your choice.</p>';
        }

        $out = $this->sectionHead('Start free without checkout',
            'For the free plans you tick, a visitor gives only an email address and a password after their prompt, and lands '
            . 'in the editor with it building. WHMCS creates their client account; address and payment details are asked '
            . 'at their first paid order, as usual.', '', 'signup');
        $out .= $saved . $refusedNotice;
        $out .= '<form method="post" class="swz-card swz-form" action="' . $this->esc($this->link(['swarmz_action' => 'promptbox'])) . '#signup">'
            . $token
            . '<input type="hidden" name="swz_express_save" value="1" />'
            . '<label class="swz-check swz-check-lead">'
            . '<input type="checkbox" name="swz_express_enabled" value="1"' . ($enabled ? ' checked' : '') . ' />'
            . '<span><strong>Let visitors start free without checkout</strong> (off unless you switch it on)</span>'
            . '</label>'
            . '<fieldset class="swz-fieldset"><legend class="swz-label">Plans that skip the cart</legend>'
            . $planRows . $this->fieldNote($notes, 'pids') . '</fieldset>'
            . '<div class="swz-form-grid">'
            . $this->field('Terms link (optional)',
                '<input type="text" name="swz_express_tos_url" class="swz-input" value="' . $this->esc($tosUrl) . '" placeholder="https://example.com/terms" />',
                'When set, visitors must tick &ldquo;I agree to the terms&rdquo; before the account is made.', $this->fieldNote($notes, 'tos_url'))
            . $this->field('Shortest password allowed',
                '<input type="number" name="swz_express_min_password" class="swz-input swz-input-num" value="' . (int) $minPassword . '" min="6" max="64" step="1" />',
                'From 6 to 64 characters. WHMCS&rsquo;s own password rules do not apply to this form, so this is the one that counts.',
                $this->fieldNote($notes, 'min_password'))
            . $this->field('Websites that show the box',
                '<textarea name="swz_express_sites" class="swz-input" rows="3" placeholder="www.example.com">' . $this->esc(implode("\n", $sites)) . '</textarea>',
                'One per line. Your WHMCS address and the domain it sits under are always allowed, with or without www. '
                . 'Pages of any other website cannot use this sign-up: their visitors go through the cart.',
                $this->fieldNote($notes, 'sites'))
            . $this->field('Sign-ups per hour, all visitors together',
                '<input type="number" name="swz_express_hourly" class="swz-input swz-input-num" value="' . (int) $hourly . '" min="1" max="1000" step="1" />',
                'From 1 to 1000. Above this number, visitors go through the cart until the hour has passed.',
                $this->fieldNote($notes, 'hourly'))
            . '</div>'
            . '<details class="swz-details"><summary>Before you switch this on</summary><ul>'
            . '<li>Each ticked plan needs a Swarmz plan selected on its Module Settings tab.</li>'
            . '<li>Only free plans that are on sale and in stock skip the cart. Anything else goes to the cart, as with the switch off.</li>'
            . '<li>The free order this makes is accepted at once, so WHMCS&rsquo;s fraud check does not run on it.</li>'
            . '<li>It follows WHMCS&rsquo;s own &ldquo;Allow Client Registration&rdquo; setting: when that is off, this is off too.</li>'
            . '<li>It allows 10 tries per visitor and hour, and the number of sign-ups per hour you set above for everyone together. '
            . 'It has no captcha of its own; if you see automated sign-ups, put bot protection in front of the page that carries the box.</li>'
            . '<li>It answers only pages of your own websites (see the list above). A request from any other website is refused.</li>'
            . '<li>Like WHMCS&rsquo;s own registration page, the form tells a visitor when an email address already has an account here, '
            . 'and the new customer gets WHMCS&rsquo;s welcome emails at the address they typed. Leave the switch off if you do not want that.</li>'
            . '<li>Visitors already on the page keep what they loaded until they reload it.</li>'
            . '</ul></details>'
            . '<div class="swz-actions-row"><button type="submit" class="swz-btn swz-btn-primary">Save</button></div>'
            . '</form>';

        return $out;
    }

    /**
     * One form field: label, control, an optional help line (14px, full
     * contrast) and an optional note about how a save changed the value.
     * $controlHtml, $helpHtml and $noteHtml are trusted markup.
     */
    private function field(string $label, string $controlHtml, string $helpHtml = '', string $noteHtml = ''): string
    {
        return '<div class="swz-field"><label class="swz-field-l"><span class="swz-label">' . $this->esc($label) . '</span>'
            . $controlHtml . '</label>'
            . ($helpHtml !== '' ? '<p class="swz-hint">' . $helpHtml . '</p>' : '')
            . $noteHtml . '</div>';
    }

    /** The note next to a field whose typed value was not saved as typed. Notes are trusted HTML from Settings. */
    private function fieldNote(array $notes, string $key): string
    {
        if (!isset($notes[$key]) || $notes[$key] === '') {
            return '';
        }
        return '<p class="swz-fnote" role="alert">' . $notes[$key] . '</p>';
    }

    /**
     * Saved values of the given settings, exactly as stored ('' when no row).
     *
     * @param string[] $keys
     * @return array<string,string>
     */
    private function savedSettings(array $keys): array
    {
        $out = array_fill_keys($keys, '');
        try {
            $rows = \WHMCS\Database\Capsule::table('tbladdonmodules')->where('module', 'swarmz')->whereIn('setting', $keys)->get(['setting', 'value']);
            foreach ($rows as $r) {
                $out[(string) $r->setting] = (string) $r->value;
            }
        } catch (\Throwable $e) {
            // left empty
        }
        return $out;
    }

    /** Format a numeric plan field; null/blank gives a dash. */
    private function planNum($v): string
    {
        if ($v === null || $v === '') {
            return '—';
        }
        return is_numeric($v) ? number_format((float) $v) : $this->esc((string) $v);
    }

    /**
     * Free-credits column: amount + grant cadence per the plan's
     * free_credit_mode ("5/day", "15/mo", "15 once", "—"). Plans from an
     * older API (no mode field) fall back to the historical per-day amount.
     */
    private function planFreeGrant(array $p): string
    {
        $mode = isset($p['free_credit_mode']) && is_string($p['free_credit_mode'])
            ? $p['free_credit_mode'] : null;
        switch ($mode) {
            case 'none':
                return '—';
            case 'one_time':
                $v = $p['free_credits_one_time'] ?? null;
                return (is_numeric($v) && (float) $v > 0) ? $this->planNum($v) . ' once' : '—';
            case 'monthly':
                $v = $p['free_credits_monthly'] ?? null;
                return (is_numeric($v) && (float) $v > 0) ? $this->planNum($v) . '/mo' : '—';
            default: // 'daily', or an older API without mode fields
                $v = $p['free_credits_per_day'] ?? null;
                if ($v === null || $v === '') {
                    return '—';
                }
                return (is_numeric($v) && (float) $v > 0) ? $this->planNum($v) . '/day' : '—';
        }
    }

    /**
     * Cloud/AI lane column: grant amount + cadence ("20/cycle", "20 once",
     * "—"). Missing amount (older API) or mode 'none' → "—".
     */
    private function planLaneGrant(array $p, string $amountKey, string $modeKey): string
    {
        $amount = $p[$amountKey] ?? null;
        if (!is_numeric($amount) || (float) $amount <= 0) {
            return '—';
        }
        $mode = isset($p[$modeKey]) && is_string($p[$modeKey]) ? $p[$modeKey] : null;
        if ($mode === 'none') {
            return '—';
        }
        return $this->planNum($amount) . ($mode === 'one_time' ? ' once' : '/cycle');
    }

    /** Format a capped limit where null/0 = unlimited (sentinel D1). */
    private function planLimit($v): string
    {
        if ($v === null || $v === '' || (is_numeric($v) && (int) $v === 0)) {
            return '&infin;';
        }
        return is_numeric($v) ? number_format((float) $v) : $this->esc((string) $v);
    }

    /** Domains column: respects the custom_domains_enabled master switch. */
    private function planDomains(array $p): string
    {
        $enabled = array_key_exists('custom_domains_enabled', $p)
            ? (bool) $p['custom_domains_enabled']
            : true;
        if (!$enabled) {
            return 'off';
        }
        return $this->planLimit($p['max_custom_domains'] ?? null);
    }

    /** Cloud budget cap: null/blank → "none". */
    private function planCloudCap($v): string
    {
        if ($v === null || $v === '') {
            return 'none';
        }
        return is_numeric($v) ? $this->money((float) $v) : $this->esc((string) $v);
    }

    /** Plan price from price_cents + currency; 0/absent → "—". */
    private function planPrice(array $p): string
    {
        if (!isset($p['price_cents']) || !is_numeric($p['price_cents']) || (int) $p['price_cents'] <= 0) {
            return '—';
        }
        $cur = isset($p['currency']) ? (string) $p['currency'] : 'USD';
        return $this->moneyCur(((int) $p['price_cents']) / 100, $cur);
    }

    /**
     * "Credit usage · current cycle" section: active-workspace count plus the
     * three credit lanes (Build / Cloud / AI), each read as "used of granted".
     *
     * IMPORTANT SEMANTICS: the lane figures come from the platform-usage
     * response's `balances` section — a LIVE snapshot of the current billing
     * cycle. The period tabs scope the USD *cost* figures (wholesale section
     * below), not these balances; the section caption says so explicitly.
     * The one money figure (wholesale cost) now lives in renderBillingSummary.
     */
    private function renderSummary(array $services, array $usage): string
    {
        $active = 0;
        foreach ($services as $s) {
            if (strtolower((string) $s->status) === 'active') {
                $active++;
            }
        }

        // Per-lane CREDITS, summed across every workspace that has a live
        // balance. Shown as "used of granted" per lane, never money.
        $sum = $this->sumLaneCredits($usage);

        return $this->sectionHead('Balances right now',
                'All customer workspaces together, in their current billing cycle. Each figure reads used of granted.')
            . '<div class="swz-kpis">'
            . $this->statCard('Active workspaces', $this->esc((string) $active), 'Active services in WHMCS')
            . $this->statCard('Build credits', $this->summaryLane($sum['buildUsed'], $sum['buildTotal']), 'Used of granted')
            . $this->statCard('Top-up credits', $sum['topup'] > 0 ? $this->esc(number_format($sum['topup'])) : '&mdash;',
                'Bought, still unused')
            . $this->statCard('Cloud credits', $this->summaryLane($sum['cloudUsed'], $sum['cloudTotal']), 'Used of granted')
            . $this->statCard('AI credits', $this->summaryLane($sum['aiUsed'], $sum['aiTotal']), 'Used of granted')
            . '</div>';
    }

    /**
     * One figure in a KPI strip: label, value, short caption. $valueHtml and
     * $captionHtml are trusted HTML (callers escape any dynamic text);
     * $label is escaped here.
     */
    private function statCard(string $label, string $valueHtml, string $captionHtml = ''): string
    {
        return '<div class="swz-kpi"><div class="swz-kpi-l">' . $this->esc($label) . '</div>'
            . '<div class="swz-kpi-v">' . $valueHtml . '</div>'
            . ($captionHtml !== '' ? '<div class="swz-kpi-c">' . $captionHtml . '</div>' : '')
            . '</div>';
    }

    /**
     * The period switch of the cost section: its own control, next to the
     * figures it changes.
     */
    private function periodSwitch(string $period): string
    {
        $periods = [
            'current_month' => 'This month',
            'last_month'    => 'Last month',
            'ytd'           => 'Year to date',
        ];
        $html = '';
        foreach ($periods as $key => $label) {
            $on = $key === $period;
            $html .= '<a class="swz-seg-i' . ($on ? ' swz-on' : '') . '"' . ($on ? ' aria-current="true"' : '')
                . ' href="' . $this->esc($this->link(['swarmz_action' => 'overview', 'period' => $key])) . '">' . $this->esc($label) . '</a>';
        }
        return '<div class="swz-seg" role="group" aria-label="Period">' . $html . '</div>';
    }

    /**
     * Sum per-lane credit used/granted across all workspaces that reported a
     * live balance in the platform-usage response. Grants only count when > 0
     * (a lane absent from a plan contributes nothing to the denominator).
     *
     * @param array{bal?:array<string,array>} $usage
     * @return array{buildUsed:float,buildTotal:float,cloudUsed:float,cloudTotal:float,aiUsed:float,aiTotal:float}
     */
    private function sumLaneCredits(array $usage): array
    {
        $out = [
            'buildUsed' => 0.0, 'buildTotal' => 0.0,
            'cloudUsed' => 0.0, 'cloudTotal' => 0.0,
            'aiUsed'    => 0.0, 'aiTotal'    => 0.0,
            'topup'     => 0.0,
        ];
        $bal = (isset($usage['bal']) && is_array($usage['bal'])) ? $usage['bal'] : [];
        foreach ($bal as $lanes) {
            if (!is_array($lanes)) {
                continue;
            }
            $out['topup'] += (float) ($lanes['topupRemaining'] ?? 0);
            foreach (['build', 'cloud', 'ai'] as $lane) {
                $total = $lanes[$lane . 'Total'] ?? null;
                if (is_numeric($total) && (float) $total > 0) {
                    $out[$lane . 'Total'] += (float) $total;
                    $out[$lane . 'Used'] += (float) ($lanes[$lane . 'Used'] ?? 0);
                }
            }
        }
        return $out;
    }

    /**
     * Format a summary lane card value as "used of granted" credits, or an
     * em-dash when no plan in the account grants that lane.
     */
    private function summaryLane(float $used, float $total): string
    {
        if ($total <= 0) {
            return '&mdash;';
        }
        return number_format($used) . ' <span class="swz-of">of ' . number_format($total) . '</span>';
    }

    /**
     * Render the consolidated billing summary: credits purchased vs consumed,
     * rollover/balance, and cloud spend vs cap. Laid out as its own card row
     * beneath the headline cards.
     *
     * Two modes:
     *   - available  → render the real platform-billing-summary fields
     *     (usage.credits_used/usd_credits/cloud_usd + upcoming invoice).
     *   - degraded   → key-auth can't reach the owner-only summary; render what
     *     we CAN derive from platform-usage (consumed credits, cloud spend) and
     *     cloud-spend-vs-cap from the WHMCS-configured caps, plus a short note.
     *
     * @param array{available:bool,reason:?string,body:array} $billing
     * @param array $usage    platform-usage aggregate (always available)
     * @param array<int,\stdClass> $services
     */
    private function renderBillingSummary(array $billing, array $usage, array $services, string $period): string
    {
        $head = $this->sectionHead('Your cost',
            'What Swarmz charges you for the period you pick. Your own prices are set on each WHMCS product.',
            $this->periodSwitch($period));

        if ($billing['available'] && !empty($billing['body'])) {
            $b = $billing['body'];
            $bUsage = (isset($b['usage']) && is_array($b['usage'])) ? $b['usage'] : [];
            $consumedCredits = (float) ($bUsage['credits_used'] ?? 0);
            $consumedUsd = (float) ($bUsage['usd_credits'] ?? 0);
            $cloudUsd = (float) ($bUsage['cloud_usd'] ?? 0);

            // Upcoming invoice → the period's accruing wholesale charge.
            $upcoming = (isset($b['upcoming']) && is_array($b['upcoming'])) ? $b['upcoming'] : null;
            $upcomingLabel = '&mdash;';
            if ($upcoming !== null) {
                $cents = (float) ($upcoming['amount_due_cents'] ?? 0);
                $cur = strtoupper((string) ($upcoming['currency'] ?? 'USD'));
                $upcomingLabel = $this->esc($this->moneyCur($cents / 100, $cur));
            }

            $html = $head . '<div class="swz-kpis">'
                . $this->statCard('Total cost', $this->esc($this->money($consumedUsd + $cloudUsd)), 'AI and cloud together')
                . $this->statCard('AI', $this->esc($this->money($consumedUsd)), 'Spent on AI')
                . $this->statCard('Cloud', $this->esc($this->money($cloudUsd)), 'Spent on hosting and compute')
                . $this->statCard('Next invoice', $upcomingLabel, 'So far')
                . $this->statCard('Credits used', $this->esc(number_format($consumedCredits)), 'Build credits')
                . '</div>';

            // Recent invoices, if present.
            $invoices = (isset($b['invoices']) && is_array($b['invoices'])) ? $b['invoices'] : [];
            if (!empty($invoices)) {
                $html .= $this->renderInvoices($invoices);
            }
            return $html;
        }

        // ── Degraded mode: derive from platform-usage + configured caps. ──────
        $totals = isset($usage['totals']) && is_array($usage['totals']) ? $usage['totals'] : [];
        $consumedCredits = (float) ($totals['credits'] ?? 0);
        $consumedUsd = (float) ($totals['ai'] ?? 0);
        $cloudUsd = (float) ($totals['cloud'] ?? 0);

        // Aggregate cloud cap across active services from the plan caps the
        // platform-usage API returned (per-workspace caps.cloud_budget_cap).
        $capInfo = $this->aggregateCloudCap($services, $usage);

        $cloudValue = $this->esc($this->money($cloudUsd));
        $cloudCaption = 'Spent on hosting and compute';
        if ($capInfo['cap'] > 0) {
            $cloudValue .= ' <span class="swz-of">of ' . $this->esc($this->money($capInfo['cap'])) . '</span>';
            $cloudCaption = 'Of your plans&rsquo; combined cloud limit';
        }

        $html = $head . '<div class="swz-kpis">'
            . $this->statCard('Total cost', $this->esc($this->money($consumedUsd + $cloudUsd)), 'AI and cloud together')
            . $this->statCard('AI', $this->esc($this->money($consumedUsd)), 'Spent on AI')
            . $this->statCard('Cloud', $cloudValue, $cloudCaption)
            . $this->statCard('Credits used', $this->esc(number_format($consumedCredits)), 'Build credits')
            . '</div>';

        // Why purchases and the next invoice are not shown here.
        $html .= '<p class="swz-foot">Your invoices and the next invoice are on the billing page of your Swarmz partner dashboard.</p>';

        return $html;
    }

    /**
     * Sum the cloud_budget_cap across the active swarmz services, drawn from the
     * plan caps the platform-usage API returned (caps.cloud_budget_cap, keyed by
     * tenant_id). Returns { cap:float, count:int } where cap is the total
     * ceiling (0 when none of the active plans set one).
     *
     * @param array<int,\stdClass> $services
     * @param array{caps:array<string,array>} $usage
     * @return array{cap:float,count:int}
     */
    private function aggregateCloudCap(array $services, array $usage): array
    {
        $cap = 0.0;
        $count = 0;
        $capsByTenant = (isset($usage['caps']) && is_array($usage['caps'])) ? $usage['caps'] : [];
        foreach ($services as $s) {
            if (strtolower((string) $s->status) !== 'active') {
                continue;
            }
            $tenant = (string) $s->tenantid;
            if ($tenant === '' || !isset($capsByTenant[$tenant]) || !is_array($capsByTenant[$tenant])) {
                continue;
            }
            $val = $capsByTenant[$tenant]['cloud_budget_cap'] ?? null;
            if ($val === null || $val === '' || !is_numeric($val)) {
                continue;
            }
            $f = (float) $val;
            if ($f > 0) {
                $cap += $f;
                $count++;
            }
        }
        return ['cap' => $cap, 'count' => $count];
    }

    /**
     * Render a compact recent-invoices table from platform-billing-summary's
     * `invoices` array.
     *
     * @param array<int,array> $invoices
     */
    private function renderInvoices(array $invoices): string
    {
        $rows = '';
        $shown = 0;
        foreach ($invoices as $inv) {
            if ($shown >= 6) {
                break;
            }
            $shown++;
            $status = (string) ($inv['status'] ?? '');
            $cur = strtoupper((string) ($inv['currency'] ?? 'USD'));
            $due = (float) ($inv['amount_due_cents'] ?? 0) / 100;
            $paid = (float) ($inv['amount_paid_cents'] ?? 0) / 100;
            $when = '';
            if (!empty($inv['created_at'])) {
                $when = substr((string) $inv['created_at'], 0, 10);
            }
            $link = '';
            // Only an https address becomes a link.
            if (!empty($inv['hosted_invoice_url']) && preg_match('#^https://#i', (string) $inv['hosted_invoice_url'])) {
                $link = '<a href="' . $this->esc((string) $inv['hosted_invoice_url']) . '" target="_blank" rel="noopener noreferrer">View</a>';
            }
            $rows .= '<tr>'
                . '<td>' . $this->esc($when) . '</td>'
                . '<td>' . $this->statusBadge($status) . '</td>'
                . '<td class="swz-num">' . $this->moneyCur($due, $cur) . '</td>'
                . '<td class="swz-num">' . $this->moneyCur($paid, $cur) . '</td>'
                . '<td>' . $link . '</td>'
                . '</tr>';
        }
        if ($rows === '') {
            return '';
        }
        return '<div class="swz-card swz-tablewrap" style="margin-top:12px;"><table class="swz-table">'
            . '<thead><tr><th>Date</th><th>Status</th><th class="swz-num">Due</th><th class="swz-num">Paid</th><th></th></tr></thead>'
            . '<tbody>' . $rows . '</tbody></table></div>';
    }

    private function renderTable(array $services, array $usage): string
    {
        $head = $this->sectionHead('Customers',
            'Each customer&rsquo;s credits in their current cycle (used of granted) and what their workspace cost you '
            . 'in the period picked above. A dash means the plan has no credits of that kind.');
        if (empty($services)) {
            return $head . $this->notice('info',
                'No workspaces yet. When a customer orders a Swarmz product and the order is accepted, they show here.');
        }

        $map = $usage['map'];
        $bal = (isset($usage['bal']) && is_array($usage['bal'])) ? $usage['bal'] : [];
        $rows = '';
        foreach ($services as $s) {
            $tenant = (string) $s->tenantid;
            $u = isset($map[$tenant]) ? $map[$tenant] : ['credits' => 0, 'ai' => 0, 'cloud' => 0];
            // Your cost = AI + cloud from platform-usage.
            $wholesale = $u['ai'] + $u['cloud'];
            $lanes = isset($bal[$tenant]) && is_array($bal[$tenant]) ? $bal[$tenant] : null;

            $name = trim((string) $s->firstname . ' ' . (string) $s->lastname);
            if ($name === '') {
                $name = (string) $s->companyname;
            }
            if ($name === '') {
                $name = 'Client #' . (int) $s->clientid;
            }

            $clientUrl = 'clientssummary.php?userid=' . (int) $s->clientid;
            $serviceUrl = 'clientsservices.php?userid=' . (int) $s->clientid . '&id=' . (int) $s->serviceid;

            $rows .= '<tr>'
                . '<td><a class="swz-strong" href="' . $this->esc($clientUrl) . '">' . $this->esc($name) . '</a>'
                . ($s->domain ? '<div class="swz-sub2">' . $this->esc((string) $s->domain) . '</div>' : '') . '</td>'
                . '<td>' . $this->esc((string) ($s->productname ?: '—')) . '</td>'
                . '<td>' . $this->statusBadge((string) $s->status) . '</td>'
                . '<td class="swz-num">' . $this->buildLaneCell($lanes) . '</td>'
                . '<td class="swz-num">' . $this->laneCell($lanes, 'cloud') . '</td>'
                . '<td class="swz-num">' . $this->laneCell($lanes, 'ai') . '</td>'
                . '<td class="swz-num swz-strong">' . $this->money($wholesale) . '</td>'
                . '<td class="swz-right"><a class="swz-btn swz-btn-sm" href="' . $this->esc($serviceUrl) . '" title="'
                . $this->esc('Workspace ' . $tenant) . '">Open service</a></td>'
                . '</tr>';
        }

        return $head
            . '<div class="swz-card swz-tablewrap"><table class="swz-table">'
            . '<thead><tr>'
            . '<th>Customer</th><th>Product</th><th>Status</th>'
            . '<th class="swz-num">Build credits</th><th class="swz-num">Cloud credits</th>'
            . '<th class="swz-num">AI credits</th><th class="swz-num">Your cost</th><th></th>'
            . '</tr></thead><tbody>' . $rows . '</tbody></table></div>';
    }

    /**
     * Render the Build-lane cell: "used / grant" credits, with a muted sub-line
     * for rollover + top-up remaining when either is present. Falls back to "—"
     * when there is no live balance for this workspace.
     *
     * @param array<string,mixed>|null $lanes
     */
    private function buildLaneCell(?array $lanes): string
    {
        if ($lanes === null) {
            return '—';
        }
        $main = $this->laneUsedTotal((float) ($lanes['buildUsed'] ?? 0), $lanes['buildTotal'] ?? null);

        $extra = [];
        $roll = (float) ($lanes['rolloverRemaining'] ?? 0);
        if ($roll > 0) {
            $extra[] = '+' . number_format($roll) . ' rollover';
        }
        $topup = (float) ($lanes['topupRemaining'] ?? 0);
        if ($topup > 0) {
            $extra[] = '+' . number_format($topup) . ' top-up';
        }
        if (!empty($extra)) {
            $main .= '<div class="swz-sub2">' . $this->esc(implode(' · ', $extra)) . ' left</div>';
        }
        return $main;
    }

    /**
     * Render a Cloud/AI lane cell as "used / grant" credits, or "—" when the
     * lane isn't granted on this plan (or there's no live balance).
     *
     * @param array<string,mixed>|null $lanes
     * @param string $lane 'cloud' | 'ai'
     */
    private function laneCell(?array $lanes, string $lane): string
    {
        if ($lanes === null) {
            return '—';
        }
        return $this->laneUsedTotal(
            (float) ($lanes[$lane . 'Used'] ?? 0),
            $lanes[$lane . 'Total'] ?? null
        );
    }

    /**
     * Format a "used / total" credits pair. A null/≤0 total renders "—" (the
     * lane isn't part of the plan), so we never imply a 0-credit grant exists.
     *
     * @param float      $used
     * @param float|null $total
     */
    private function laneUsedTotal(float $used, $total): string
    {
        if ($total === null || (float) $total <= 0) {
            return '—';
        }
        return number_format($used) . ' <span class="swz-of">of ' . number_format((float) $total) . '</span>';
    }

    // ------------------------------------------------------------- helpers

    private function link(array $params): string
    {
        $url = $this->modulelink;
        foreach ($params as $k => $v) {
            $url .= '&' . rawurlencode($k) . '=' . rawurlencode((string) $v);
        }
        return $url;
    }

    /**
     * Hidden-input markup carrying WHMCS's admin form token, for every POST
     * form the console renders. generate_token() is not guaranteed to return
     * a string on every WHMCS version, so every form sources its token here,
     * never from generate_token() directly. '' when no token is available
     * (WHMCS still adds its own to POST forms on output).
     */
    private function adminFormToken(): string
    {
        $plain = $this->adminTokenValue();
        return $plain === '' ? '' : '<input type="hidden" name="token" value="' . $this->esc($plain) . '" />';
    }

    /** The bare admin form token ('' when unavailable). */
    private function adminTokenValue(): string
    {
        if (!function_exists('generate_token')) {
            return '';
        }
        try {
            $plain = generate_token('plain');
        } catch (\Throwable $e) {
            return '';
        }
        return (is_string($plain) && preg_match('/^[A-Za-z0-9]{16,128}$/', $plain)) ? $plain : '';
    }

    /**
     * Every console request that changes something passes here first.
     * WHMCS's check_token() stops the request when the token is missing or
     * wrong; where that function does not exist, nothing is changed.
     */
    private function requireAdminToken(): void
    {
        if (!function_exists('check_token')) {
            throw new \RuntimeException('The form token could not be checked, so nothing was changed.');
        }
        if (check_token('WHMCS.admin.default') === false) {
            throw new \RuntimeException('The form token was not accepted, so nothing was changed.');
        }
    }

    private function safePeriod(string $p): string
    {
        return in_array($p, ['current_month', 'last_month', 'ytd'], true) ? $p : 'current_month';
    }

    private function periodLabel(array $apiPeriod, string $fallback): string
    {
        $label = isset($apiPeriod['label']) ? (string) $apiPeriod['label'] : $fallback;
        $map = ['current_month' => 'this month', 'last_month' => 'last month', 'ytd' => 'YTD'];
        return isset($map[$label]) ? $map[$label] : $label;
    }

    /**
     * Semantic status pill — muted tinted background + dark text (never a
     * saturated fill). Also used for invoice statuses (paid/open).
     */
    private function statusBadge(string $status): string
    {
        $s = strtolower($status);
        $class = 'swz-badge-neutral';
        if ($s === 'active' || $s === 'paid') {
            $class = 'swz-badge-ok';
        } elseif ($s === 'suspended') {
            $class = 'swz-badge-warn';
        } elseif ($s === 'terminated' || $s === 'cancelled') {
            $class = 'swz-badge-bad';
        } elseif ($s === 'pending' || $s === 'open') {
            $class = 'swz-badge-info';
        }
        return '<span class="swz-badge ' . $class . '">' . $this->esc($status ?: 'Unknown') . '</span>';
    }

    /**
     * One-line banner on the dashboard when a newer release exists. Cached
     * (6 h TTL) — a failed or rate-limited check renders nothing rather than
     * an error, so the host's admin is never degraded by our release feed.
     */
    private function renderUpdateBanner(): string
    {
        try {
            $info = Updater::check();
            if (!Updater::updateAvailable($info)) {
                return '';
            }
            return $this->notice('info',
                '<strong>A new version of the module is out:</strong> ' . $this->esc((string) $info['version'])
                . ' (you have ' . $this->esc(Updater::currentVersion()) . '). '
                . '<a href="' . $this->esc($this->link(['swarmz_action' => 'update'])) . '">See what changed and update</a>'
            );
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * "Updates" page: installed vs latest published version and when that
     * was last checked, release notes, the checks an in-console install
     * needs, and the install itself (POST + WHMCS admin token). GET never
     * changes anything; "Check now" forces a fresh version check.
     */
    private function renderUpdatePage(): string
    {
        $out = $this->pageHead('Updates',
            'The console looks for a new release at most every few hours. An update replaces the module files only: '
            . 'settings, customers and their workspaces are not touched.',
            '<a class="swz-btn" href="' . $this->esc($this->link(['swarmz_action' => 'update', 'recheck' => '1'])) . '">Check now</a>');

        // Explicit, admin-clicked install, never automatic.
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['swz_do_update'])) {
            $this->requireAdminToken();
            $result = Updater::performUpdate(isset($_POST['swz_confirm_overwrite']));
            if (!empty($result['ok'])) {
                return $out . $this->notice('success',
                    '<strong>Updated to ' . $this->esc($result['to']) . '.</strong> '
                    . (int) $result['files'] . ' files installed. The previous files were saved to '
                    . '<code>' . $this->esc(str_replace($this->whmcsRootForDisplay(), '', (string) $result['backup'])) . '</code>. '
                    . 'Open <strong>System Settings &rarr; Addon Modules</strong> once so WHMCS finishes the upgrade, then reload this console.'
                    . (!empty($result['note']) ? '<br>' . $this->esc((string) $result['note']) : '')
                );
            }
            $out .= $this->notice('danger', '<strong>The update was not installed:</strong> ' . $this->esc((string) ($result['error'] ?? 'unknown error')));
        }

        $force = isset($_REQUEST['recheck']);
        $info = Updater::check($force);
        $current = Updater::currentVersion();
        $latest = !empty($info['ok']) && isset($info['version']) ? (string) $info['version'] : '';
        $checkedAt = !empty($info['ok']) ? (int) ($info['checked_at'] ?? 0) : 0;
        $available = !empty($info['ok']) && Updater::updateAvailable($info);

        if (empty($info['ok'])) {
            $state = '<span class="swz-badge swz-badge-warn">Could not check</span>';
        } elseif ($available) {
            $state = '<span class="swz-badge swz-badge-info">Update available</span>';
        } else {
            $state = '<span class="swz-badge swz-badge-ok">Up to date</span>';
        }
        $out .= '<div class="swz-kpis">'
            . $this->statCard('Installed', $this->esc($current), $state)
            . $this->statCard('Latest published', $latest !== '' ? $this->esc($latest) : '&mdash;',
                empty($info['ok']) ? $this->esc('The release list could not be reached: ' . (string) ($info['error'] ?? 'unknown')) : 'From the module&rsquo;s release page')
            . $this->statCard('Last checked', $checkedAt > 0 ? $this->esc(Setup::ago(time() - $checkedAt)) : 'Not yet',
                $checkedAt > 0 ? $this->esc(gmdate('j M Y, H:i', $checkedAt) . ' UTC') : 'Press Check now')
            . '</div>';

        if (empty($info['ok'])) {
            return $out . $this->notice('warning',
                'The list of releases could not be reached just now. Try <strong>Check now</strong> again in a few minutes.');
        }

        if (!$available) {
            if ($latest !== '' && version_compare($current, $latest, '>')) {
                $out .= '<p class="swz-p">Your version is newer than the latest published one, so there is nothing to install.</p>';
            }
            return $out;
        }

        if (!empty($info['notes'])) {
            $out .= $this->sectionHead('What is new in ' . (string) $info['version']);
            $out .= '<div class="swz-card swz-notes">' . $this->mdNotes((string) $info['notes']) . '</div>';
        }

        // Checks: every row must pass before the button does anything.
        $rows = '';
        $allOk = true;
        foreach (Updater::preflight() as $c) {
            $allOk = $allOk && $c['ok'];
            $badge = $c['ok']
                ? '<span class="swz-badge swz-badge-ok">Ready</span>'
                : '<span class="swz-badge swz-badge-warn">Blocked</span>';
            $rows .= '<tr><td class="swz-strong">' . $this->esc($c['label']) . '</td><td>' . $badge . '</td>'
                . '<td>' . $this->esc($c['detail']) . '</td></tr>';
        }
        $out .= $this->sectionHead('Before installing', 'The console can only install an update when all of these pass.');
        $out .= '<div class="swz-card swz-tablewrap"><table class="swz-table">'
            . '<thead><tr><th>Check</th><th>State</th><th>Detail</th></tr></thead>'
            . '<tbody>' . $rows . '</tbody></table></div>';

        if (!$allOk) {
            $out .= $this->notice('warning',
                'A check is blocked, so the update cannot be installed from here. You can always update by '
                . 'uploading the release ZIP over the WHMCS folder instead; the result is the same.'
            );
            return $out;
        }

        // Hand-modification guard (v1.15.0): list files this install has
        // changed relative to what its release shipped; overwriting them
        // requires the explicit checkbox below (enforced server-side too).
        $local = Updater::detectLocalModifications();
        $touched = array_merge($local['modified'], $local['missing']);
        $needsConfirm = !$local['manifest'] || !empty($touched);
        if ($local['manifest'] && empty($touched)) {
            $out .= '<p class="swz-p">Every module file matches the installed release, so nothing of yours is overwritten.</p>';
        } elseif ($local['manifest']) {
            $rows = '';
            foreach ($local['modified'] as $f) {
                $rows .= '<tr><td><code>' . $this->esc($f) . '</code></td><td><span class="swz-badge swz-badge-warn">Changed here</span></td></tr>';
            }
            foreach ($local['missing'] as $f) {
                $rows .= '<tr><td><code>' . $this->esc($f) . '</code></td><td><span class="swz-badge swz-badge-warn">Deleted here</span></td></tr>';
            }
            $out .= $this->notice('warning',
                '<strong>' . count($touched) . ' ' . (count($touched) === 1 ? 'file differs' : 'files differ') . ' from the installed release</strong>, '
                . 'usually edited templates. The update replaces them with the new versions. '
                . 'They are included in the backup, but you need to apply your changes again afterwards.');
            $out .= '<div class="swz-card swz-tablewrap"><table class="swz-table">'
                . '<thead><tr><th>File</th><th>State</th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
        } else {
            $out .= $this->notice('info',
                'This install is older than per-file change tracking, so edited files cannot be listed. '
                . 'Everything is backed up before the update; tick the box below to go ahead.');
        }

        $token = $this->adminFormToken();
        $confirm = '';
        if ($needsConfirm) {
            $confirm = '<label class="swz-check">'
                . '<input type="checkbox" name="swz_confirm_overwrite" value="1" '
                . 'onchange="document.getElementById(\'swz-upd-btn\').disabled=!this.checked;" />'
                . '<span>Replace the files listed above with the new release (a full backup is made first).</span>'
                . '</label>';
            $btnAttrs = ' id="swz-upd-btn" disabled';
        } else {
            $btnAttrs = ' id="swz-upd-btn"';
        }
        $out .= '<form method="post" class="swz-form-end" action="' . $this->esc($this->link(['swarmz_action' => 'update'])) . '">'
            . $token
            . '<input type="hidden" name="swz_do_update" value="1" />'
            . $confirm
            . '<div class="swz-actions-row"><button type="submit" class="swz-btn swz-btn-primary"' . $btnAttrs . '>Update to '
            . $this->esc((string) $info['version']) . '</button>'
            . $this->tip('Downloads the release from the module&rsquo;s official page, checks its SHA-256 checksum and the publisher&rsquo;s signature, '
                . 'saves a copy of the current files, then installs.')
            . '</div></form>';

        return $out;
    }

    /** WHMCS root for display-shortening backup paths (best-effort). */
    private function whmcsRootForDisplay(): string
    {
        return defined('ROOTDIR') ? rtrim((string) ROOTDIR, '/') . '/' : '';
    }

    private function notice(string $type, string $html): string
    {
        $type = in_array($type, ['info', 'success', 'warning', 'danger'], true) ? $type : 'info';
        return '<div class="swz-notice swz-notice-' . $type . '" role="' . ($type === 'danger' || $type === 'warning' ? 'alert' : 'status') . '">'
            . $html . '</div>';
    }

    private function money(float $n): string
    {
        return '$' . number_format($n, 2);
    }

    /**
     * Housekeeping, run once per console load: remove the updater's own
     * working folders (a previous module copy moved aside during an update).
     * Returns the ones that could not be removed.
     *
     * @return string[]
     */
    private function leftoverDirs(): array
    {
        if ($this->leftovers === null) {
            try {
                $this->leftovers = array_values(array_map('strval', (array) Updater::sweepWorkingDirs()));
            } catch (\Throwable $e) {
                $this->leftovers = [];
            }
        }
        return $this->leftovers;
    }

    /** Says so when an old module copy could not be removed. */
    private function workingDirsNotice(): string
    {
        $left = $this->leftoverDirs();
        if (empty($left)) {
            return '';
        }
        $list = '';
        foreach ($left as $dir) {
            $list .= '<br><code>' . $this->esc((string) $dir) . '</code>';
        }
        return $this->notice('warning',
            '<strong>An old copy of the module could not be removed.</strong> '
            . 'PHP does not own those files, so the console cannot delete them for you. '
            . 'Please delete ' . (count($left) > 1 ? 'these folders' : 'this folder') . ' on the server:' . $list
        );
    }

    // ------------------------------------------------------------- admin sso

    /**
     * Mint a platform-sso redirect for a service's workspace and send the
     * admin's browser there (Location + exit). Reached from the "Open
     * workspace" link on the admin Service Details tab
     * (addonmodules.php?module=swarmz&swarmz_action=adminsso&serviceid=N plus
     * the admin form token — WHMCS core enforces admin auth + addon access
     * control on addonmodules.php). Key resolution mirrors the hooks: per-service server
     * Password first, addon key as fallback. Only failures return HTML.
     */
    private function renderAdminSso(): string
    {
        $back = '';
        $title = $this->pageHead('Open workspace');

        $serviceId = (int) ($_REQUEST['serviceid'] ?? 0);
        if ($serviceId <= 0) {
            return $back . $title . $this->notice('danger', 'Missing or invalid <code>serviceid</code>.');
        }

        // Signing in to a customer's workspace is an admin's deliberate act:
        // the request carries WHMCS's admin form token (the service tab's
        // button adds it). A request without one gets a one-click
        // confirmation instead of a sign-in.
        if (!isset($_REQUEST['token']) || (string) $_REQUEST['token'] === '') {
            return $back . $title
                . '<form method="post" action="' . $this->esc($this->link(['swarmz_action' => 'adminsso', 'serviceid' => $serviceId])) . '">'
                . $this->adminFormToken()
                . '<p class="swz-p">You are about to sign in to the workspace of service #' . (int) $serviceId . ' as its owner. '
                . 'It opens in this tab.</p>'
                . '<div class="swz-actions-row"><button type="submit" class="swz-btn swz-btn-primary">Open workspace</button>'
                . '<a class="swz-btn" href="clientsservices.php?id=' . (int) $serviceId . '">Cancel</a></div>'
                . '</form>';
        }
        $this->requireAdminToken();

        $tenantId = \WHMCS\Module\Server\Swarmz\Helpers::getTenantId($serviceId);
        if ($tenantId === null || $tenantId === '') {
            return $back . $title . $this->notice('warning',
                'Service #' . (int) $serviceId . ' has no workspace yet. Run <strong>Create</strong> under Module Commands on the service; '
                . 'if that failed before, the Module Log says why.'
            );
        }

        // Per-service key (server Password) → fall back to the console key.
        $key = \WHMCS\Module\Server\Swarmz\Helpers::resolveServiceServerKey($serviceId);
        if ($key === '') {
            $key = $this->apiKey;
        }
        if ($key === '') {
            return $back . $title . $this->notice('warning',
                'There is no API key to sign in with. Enter it under System Settings &rarr; Addon Modules &rarr; Swarmz Reseller Console &rarr; Configure.'
            );
        }

        try {
            $api = new \WHMCS\Module\Server\Swarmz\Api($key, $this->baseUrl);
            $body = [
                'external_ref' => \WHMCS\Module\Server\Swarmz\Helpers::buildExternalRef($serviceId),
                'tenant_id'    => $tenantId,
            ];
            $result = $api->postPlatform('platform-sso', \WHMCS\Module\Server\Swarmz\Api::withPortal($body));
            $redirect = isset($result['body']['redirectTo']) ? (string) $result['body']['redirectTo'] : '';

            // The log entry names the admin who opened the workspace.
            \WHMCS\Module\Server\Swarmz\Helpers::moduleLog(
                'AdminSSO',
                $body + ['admin_id' => isset($_SESSION['adminid']) ? (int) $_SESSION['adminid'] : 0],
                $result['body']
            );

            if ($redirect !== '' && preg_match('#^https://#i', $redirect)) {
                header('Referrer-Policy: no-referrer');
                header('Cache-Control: no-store');
                header('Location: ' . $redirect);
                exit;
            }
            return $back . $title . $this->notice('danger', $redirect === ''
                ? 'No sign-in link came back for this workspace. Try again in a moment; '
                    . 'the Module Log entry <code>AdminSSO</code> has the details.'
                : 'The sign-in link was not opened because it is not an https address. Check the API Base URL '
                    . 'in the addon settings; the Module Log entry <code>AdminSSO</code> has the details.'
            );
        } catch (\WHMCS\Module\Server\Swarmz\SwarmzApiException $e) {
            $status = $e->getStatusCode();
            $why = $status === 409 ? 'the workspace is suspended'
                : ($status === 410 ? 'the workspace was ended'
                : ($status === 401 ? 'the API key was rejected'
                : 'Swarmz answered with error ' . (int) $status));
            \WHMCS\Module\Server\Swarmz\Helpers::moduleLog(
                'AdminSSO.Refused',
                [
                    'service_id' => (int) $serviceId,
                    'tenant_id'  => $tenantId,
                    'admin_id'   => isset($_SESSION['adminid']) ? (int) $_SESSION['adminid'] : 0,
                ],
                ['status' => (int) $status, 'error' => $e->getErrorCode()]
            );
            return $back . $title . $this->notice('warning',
                'Could not open the workspace of service #' . (int) $serviceId . ': ' . $why . '.'
            );
        } catch (\Throwable $e) {
            return $back . $title . $this->notice('danger',
                'Could not open the workspace: ' . $this->esc($this->scrub($e->getMessage()))
            );
        }
    }

    // ---------------------------------------------------------- credit packs

    /**
     * "Credit Packs" page — map WHMCS Product Addons to the Swarmz top-up
     * credits they grant. The host creates ordinary Product Addons (no
     * provisioning module needed), then sets the credit amount per addon
     * here. Every PAID invoice line for a mapped addon grants once
     * (idempotent per invoice line — recurring addons re-grant each renewal).
     */
    private function renderCreditPacks(): string
    {
        if (!class_exists('\\WHMCS\\Module\\Addon\\Swarmz\\CreditPacks')) {
            $path = __DIR__ . '/CreditPacks.php';
            if (is_file($path)) {
                require_once $path;
            }
        }
        $back = '';
        $title = '';

        if (!class_exists('\\WHMCS\\Module\\Addon\\Swarmz\\CreditPacks')) {
            return $this->pageHead('Credit packs') . $this->notice('danger', 'A module file is missing (lib/CreditPacks.php). Upload the release ZIP again.');
        }
        // Lazy schema: robust even when activate/upgrade never ran on ≥ 1.11.0.
        CreditPacks::ensureSchema();

        // Pack catalog from Swarmz — the plan builder (Dashboard → Settings →
        // Plans → Credit packs) is the source of truth. This page is the
        // catalog's WHMCS mirror (v1.20.0): one row per pack, showing whether
        // and how it is sold as a WHMCS Product Addon. Degrades gracefully: an
        // unreachable catalog leaves existing mappings on their cached amounts.
        $catalog = [];
        $catalogError = '';
        if ($this->apiKey === '') {
            $catalogError = 'Connect to Swarmz first: enter your API key in the <a href="configaddonmods.php#swarmz">addon settings</a> to see your packs.';
        } else {
            try {
                $api = new \WHMCS\Module\Server\Swarmz\Api($this->apiKey, $this->baseUrl);
                $catalog = $api->listCreditPacks();
            } catch (\Throwable $e) {
                $catalogError = 'Your packs could not be loaded from Swarmz just now. '
                    . 'Add-ons that already grant credits keep working with the amounts they have.';
            }
        }
        $byCode = [];
        foreach ($catalog as $p) {
            $code = (string) ($p['code'] ?? '');
            $pCredits = (int) ($p['credits'] ?? 0);
            if ($code !== '' && $pCredits > 0) {
                $byCode[$code] = [
                    'name'        => (string) (($p['name'] ?? '') !== '' ? $p['name'] : $code),
                    'credits'     => $pCredits,
                    'cycle'       => (string) ($p['billing_cycle'] ?? 'onetime'),
                    'description' => trim(strip_tags((string) ($p['description'] ?? ''))),
                    'price_cents' => (int) ($p['price_cents'] ?? 0),
                    'currency'    => (string) ($p['currency'] ?? 'USD'),
                ];
            }
        }
        // Keep cached amounts in step with the catalog whenever a human looks.
        if (!empty($byCode)) {
            CreditPacks::refreshFromCatalog($catalog);
        }

        $isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
        $actionNotices = [];

        if ($isPost && isset($_POST['swz_unlink'])) {
            $this->requireAdminToken();
            $addonId = (int) $_POST['swz_unlink'];
            if ($addonId > 0) {
                CreditPacks::set($addonId, 0);
                $actionNotices[] = ['success',
                    'Unlinked: that add-on no longer grants credits. The add-on itself is still in WHMCS; hide or retire it there if you no longer sell it.'];
            }
        }

        if ($isPost && isset($_POST['swz_link_pack'], $_POST['swz_link_addon'])) {
            $this->requireAdminToken();
            $code = (string) $_POST['swz_link_pack'];
            $addonId = (int) $_POST['swz_link_addon'];
            if ($addonId > 0 && isset($byCode[$code])) {
                CreditPacks::set($addonId, $byCode[$code]['credits'], $code, $byCode[$code]['name']);
                $actionNotices[] = ['success',
                    'Linked: the add-on now grants ' . number_format($byCode[$code]['credits'])
                    . ' credits as &ldquo;' . $this->esc($byCode[$code]['name']) . '&rdquo;.'];
            } elseif ($addonId > 0) {
                $actionNotices[] = ['warning', 'That pack is not in your Swarmz account, so nothing was linked.'];
            }
        }

        if ($isPost && isset($_POST['swz_create_addon'])) {
            $this->requireAdminToken();
            $code = (string) $_POST['swz_create_addon'];
            if (isset($byCode[$code])) {
                $actionNotices[] = $this->createDraftAddonForPack($code, $byCode[$code]);
            } else {
                $actionNotices[] = ['warning', 'That pack is not in your Swarmz account, so nothing was created.'];
            }
        }

        $saved = null;
        $warnings = [];
        if ($isPost && isset($_POST['swz_packs_save'])) {
            // WHMCS admin form token, checked before anything is saved.
            $this->requireAdminToken();
            // Existing state BEFORE applying: needed to keep a mapping whose
            // pack has vanished from the catalog (never silently unmap it).
            $existing = [];
            foreach (CreditPacks::listAddons() as $row) {
                $existing[(int) $row['addon_id']] = $row;
            }
            $sel = isset($_POST['swz_pack_map']) && is_array($_POST['swz_pack_map'])
                ? $_POST['swz_pack_map'] : [];
            $cust = isset($_POST['swz_pack_credits']) && is_array($_POST['swz_pack_credits'])
                ? $_POST['swz_pack_credits'] : [];
            $count = 0;
            foreach ($sel as $addonId => $choice) {
                $addonId = (int) $addonId;
                $choice = is_scalar($choice) ? (string) $choice : '';
                $label = isset($existing[$addonId]) ? '&ldquo;' . $this->esc($existing[$addonId]['name']) . '&rdquo;' : 'Add-on #' . $addonId;
                if ($choice === 'custom') {
                    $raw = isset($cust[$addonId]) && is_scalar($cust[$addonId]) ? trim((string) $cust[$addonId]) : '';
                    $amount = self::customCredits($raw);
                    if ($amount === null) {
                        $warnings[] = $label . ': &ldquo;' . $this->esc($raw) . '&rdquo; is not a whole number of credits, so nothing changed. '
                            . 'Type a number such as 500 (or 0 to stop it granting credits).';
                        continue;
                    }
                    if ($amount > CreditPacks::MAX_CUSTOM_CREDITS) {
                        $warnings[] = $label . ': a pack holds at most '
                            . number_format(CreditPacks::MAX_CUSTOM_CREDITS) . ' credits, so nothing changed.';
                        continue;
                    }
                    CreditPacks::set($addonId, $amount);
                } elseif (strpos($choice, 'code:') === 0) {
                    $code = substr($choice, 5);
                    $prev = $existing[$addonId] ?? null;
                    if (isset($byCode[$code])) {
                        CreditPacks::set($addonId, $byCode[$code]['credits'], $code, $byCode[$code]['name']);
                    } elseif ($prev && ($prev['pack_code'] ?? '') === $code && (int) $prev['credits'] > 0) {
                        // Pack gone from the catalog but already mapped: keep
                        // the cached amount rather than breaking a live seller.
                        CreditPacks::set($addonId, (int) $prev['credits'], $code, (string) ($prev['pack_name'] ?? ''));
                    } else {
                        $warnings[] = 'The pack &ldquo;' . $this->esc($code) . '&rdquo; is no longer in your Swarmz account, so '
                            . $label . ' was left as it was.';
                        continue;
                    }
                } else {
                    CreditPacks::set($addonId, 0); // not a credit pack
                }
                $count++;
            }
            $saved = $count;
        }

        $intro = '';

        $rows = CreditPacks::listAddons();
        $linkedByCode = [];
        $customRows = [];
        $unmappedRows = [];
        foreach ($rows as $r) {
            if ($r['pack_code'] !== '') {
                $linkedByCode[$r['pack_code']] = $r;
            } elseif ($r['credits'] > 0) {
                $customRows[] = $r;
            } else {
                $unmappedRows[] = $r;
            }
        }

        $token = $this->adminFormToken();
        $showAll = !empty($_REQUEST['swz_all']);

        $notice = '';
        if ($catalogError !== '') {
            $notice .= $this->notice('warning', $catalogError);
        } elseif (empty($byCode) && !$showAll && empty($linkedByCode)) {
            $notice .= $this->notice('info',
                'Your Swarmz account has no credit packs yet. Create them in your Swarmz partner dashboard '
                . '(Settings &rarr; Plans &rarr; Credit packs) and they show here, ready to sell.'
            );
        }
        foreach ($actionNotices as $an) {
            $notice .= $this->notice($an[0], $an[1]);
        }
        foreach ($warnings as $w) {
            $notice .= $this->notice('warning', $w);
        }
        if ($saved !== null && empty($warnings)) {
            $notice .= $this->notice('success', 'Saved.');
        } elseif ($saved !== null && $saved > 0) {
            $notice .= $this->notice('success', 'The other changes were saved.');
        }

        if (!$showAll) {
            return $this->pageHead('Credit packs',
                    'Extra credits customers buy from their service page. Each pack is a WHMCS product add-on; when its invoice is paid, '
                    . 'the credits reach the customer&rsquo;s workspace within seconds, once per paid invoice line.',
                    '<a class="swz-btn" href="' . $this->esc($this->link(['swarmz_action' => 'creditpacks', 'swz_all' => 1])) . '">All add-ons</a>')
                . $notice
                . $this->renderPackCatalogView($byCode, $linkedByCode, $customRows, $unmappedRows, $token);
        }

        // ── Every product add-on, set by hand ─────────────
        $title = $this->pageHead('Credit packs: all add-ons',
            'Every product add-on in WHMCS, and the credits each one grants when it is paid.',
            '<a class="swz-btn" href="' . $this->esc($this->link(['swarmz_action' => 'creditpacks'])) . '">Back to your packs</a>');
        if (empty($rows)) {
            return $title . $notice . $this->notice('info',
                'There are no product add-ons yet. Use <strong>Create add-on</strong> next to a pack, or create one under '
                . '<strong>System Settings &rarr; Product Addons</strong>.'
            );
        }

        $body = '';
        foreach ($rows as $r) {
            $assigned = array_filter(array_map('trim', explode(',', (string) ($r['packages'] ?? ''))));
            $cycle = $this->esc($this->cycleLabel((string) ($r['billingcycle'] ?? '')));
            if (strtolower((string) ($r['billingcycle'] ?? '')) === 'free') {
                $cycle .= ' ' . $this->tip('A free add-on never has an invoice, so it grants its credits once, when it is activated.');
            }
            $body .= '<tr>'
                . '<td><span class="swz-strong">' . $this->esc($r['name']) . '</span></td>'
                . '<td>' . $cycle . '</td>'
                . '<td>' . $this->storeBadge($r) . '</td>'
                . '<td class="swz-num">' . count($assigned) . '</td>'
                . '<td class="swz-num">' . ((int) $r['credits'] > 0 ? number_format((int) $r['credits']) : '&mdash;') . '</td>'
                . '<td>' . $this->packMapCell($r, $byCode) . '</td>'
                . '</tr>';
        }

        $form = '<form method="post" action="' . $this->esc($this->link(['swarmz_action' => 'creditpacks', 'swz_all' => 1])) . '">'
            . $token
            . '<input type="hidden" name="swz_packs_save" value="1" />'
            . '<div class="swz-card swz-tablewrap"><table class="swz-table">'
            . '<thead><tr><th>Product add-on</th><th>Billing</th><th>In the store</th>'
            . '<th class="swz-num">Products ' . $this->tip('How many of your products the add-on is offered with. Customers see '
                . '&ldquo;Buy more credits&rdquo; only when their product has at least one credit add-on that is not hidden.') . '</th>'
            . '<th class="swz-num">Credits now</th><th>Grants</th></tr></thead>'
            . '<tbody>' . $body . '</tbody>'
            . '</table></div>'
            . '<div class="swz-actions-row"><button type="submit" class="swz-btn swz-btn-primary">Save</button>'
            . '<span class="swz-p">Choose &ldquo;Nothing&rdquo; (or a custom amount of 0) to stop an add-on granting credits. '
            . 'Credits already granted stay with the customer.</span></div>'
            . '</form>' . $this->packMapToggleScript();

        return $title . $notice . $form;
    }

    /**
     * A hand-typed credit amount: a whole number of 0 or more (0 = stop
     * granting), or null when the text is not one (blank, negative, decimal,
     * words). The caller refuses null and keeps the mapping as it was.
     */
    private static function customCredits(string $raw): ?int
    {
        $raw = str_replace([',', ' '], '', trim($raw));
        if ($raw === '' || !ctype_digit($raw) || strlen($raw) > 12) {
            return null;
        }
        return (int) $raw;
    }

    /** One wording for an add-on's billing cycle everywhere on the page. */
    private function cycleLabel(string $cycle): string
    {
        $c = strtolower(str_replace([' ', '-', '_'], '', $cycle));
        $map = [
            ''              => 'One time',
            'onetime'       => 'One time',
            'free'          => 'Free',
            'recurring'     => 'Recurring',
            'monthly'       => 'Monthly',
            'quarterly'     => 'Quarterly',
            'semiannually'  => 'Every 6 months',
            'annually'      => 'Yearly',
            'biennially'    => 'Every 2 years',
            'triennially'   => 'Every 3 years',
        ];
        return $map[$c] ?? ucfirst($cycle);
    }

    /**
     * The packs page (v1.20.0, reworked 1.29.0): one row per Swarmz pack
     * (plus any mapping whose pack has left the catalog, kept visible), with
     * the WHMCS add-on that sells it or the one-click actions to get there;
     * then every add-on that grants credits, pack-linked or a custom amount,
     * editable in one form. The by-add-on list stays reachable for add-ons
     * that grant nothing yet.
     *
     * @param array<string,array<string,mixed>> $byCode       catalog packs by code
     * @param array<string,array<string,mixed>> $linkedByCode pack_code → mapped addon row
     * @param array<int,array<string,mixed>>    $customRows   custom-amount mappings
     * @param array<int,array<string,mixed>>    $unmappedRows addons with no mapping at all
     */
    private function renderPackCatalogView(array $byCode, array $linkedByCode, array $customRows, array $unmappedRows, string $token): string
    {
        $codes = array_keys($byCode);
        foreach (array_keys($linkedByCode) as $code) {
            if (!isset($byCode[$code])) {
                $codes[] = $code;
            }
        }

        $body = '';
        foreach ($codes as $code) {
            $inCatalog = isset($byCode[$code]);
            $linked = $linkedByCode[$code] ?? null;
            if ($inCatalog) {
                $p = $byCode[$code];
                $name = $p['name'];
                $credits = (int) $p['credits'];
                $price = $p['price_cents'] > 0
                    ? number_format($p['price_cents'] / 100, 2) . ' ' . $this->esc($p['currency'])
                    : 'Free';
                $cycle = $this->esc($this->cycleLabel($p['cycle'] === 'monthly' ? 'monthly' : 'onetime'));
            } else {
                $name = $linked['pack_name'] !== '' ? $linked['pack_name'] : $code;
                $credits = (int) $linked['credits'];
                $price = '&mdash;';
                $cycle = '<span class="swz-badge swz-badge-warn">No longer in Swarmz</span> '
                    . $this->tip('This add-on points at a pack that was removed from your Swarmz account. It keeps granting '
                        . number_format($credits) . ' credits until you change it below.');
            }

            if ($linked) {
                $sold = '<span class="swz-strong">' . $this->esc($linked['name']) . '</span> ' . $this->storeBadge($linked);
                $action = $this->unlinkForm($linked, $token);
            } else {
                // An add-on with the pack's name that grants a custom amount
                // is still this pack in WHMCS: say so instead of "not sold".
                $custom = null;
                foreach ($customRows as $c) {
                    if (strcasecmp((string) $c['name'], (string) $name) === 0) {
                        $custom = $c;
                        break;
                    }
                }
                // Adoption first: an unmapped addon already named like the
                // pack gets linked, never duplicated.
                $match = null;
                foreach ($unmappedRows as $u) {
                    if (strcasecmp($u['name'], $name) === 0) {
                        $match = $u;
                        break;
                    }
                }
                if ($custom) {
                    $sold = '<span class="swz-strong">' . $this->esc($custom['name']) . '</span> ' . $this->storeBadge($custom)
                        . '<div class="swz-sub2">Grants a custom amount: ' . number_format((int) $custom['credits']) . ' credits</div>';
                    $action = '<form method="post" class="swz-inline">' . $token
                        . '<input type="hidden" name="swz_link_pack" value="' . $this->esc($code) . '" />'
                        . '<input type="hidden" name="swz_link_addon" value="' . (int) $custom['addon_id'] . '" />'
                        . '<button type="submit" class="swz-btn swz-btn-sm">Use the pack amount</button></form>';
                } elseif ($match) {
                    $sold = 'Not sold yet';
                    $action = '<form method="post" class="swz-inline">' . $token
                        . '<input type="hidden" name="swz_link_pack" value="' . $this->esc($code) . '" />'
                        . '<input type="hidden" name="swz_link_addon" value="' . (int) $match['addon_id'] . '" />'
                        . '<button type="submit" class="swz-btn swz-btn-sm">Link &ldquo;' . $this->esc($match['name']) . '&rdquo;</button></form>';
                } else {
                    $sold = 'Not sold yet';
                    $action = '<form method="post" class="swz-inline">' . $token
                        . '<input type="hidden" name="swz_create_addon" value="' . $this->esc($code) . '" />'
                        . '<button type="submit" class="swz-btn swz-btn-sm">Create add-on</button></form>';
                    if (!empty($unmappedRows)) {
                        $opts = '<option value="">Or link an add-on&hellip;</option>';
                        foreach ($unmappedRows as $u) {
                            $opts .= '<option value="' . (int) $u['addon_id'] . '">' . $this->esc($u['name']) . '</option>';
                        }
                        $action .= ' <form method="post" class="swz-inline">' . $token
                            . '<input type="hidden" name="swz_link_pack" value="' . $this->esc($code) . '" />'
                            . '<select name="swz_link_addon" class="swz-input swz-input-sm" aria-label="Add-on to link">' . $opts . '</select> '
                            . '<button type="submit" class="swz-btn swz-btn-sm">Link</button></form>';
                    }
                }
            }

            $body .= '<tr>'
                . '<td><span class="swz-strong">' . $this->esc($name) . '</span></td>'
                . '<td class="swz-num">' . number_format($credits) . '</td>'
                . '<td>' . $price . '</td>'
                . '<td>' . $cycle . '</td>'
                . '<td>' . $sold . '</td>'
                . '<td class="swz-right">' . $action . '</td>'
                . '</tr>';
        }
        if ($body === '') {
            $body = '<tr><td colspan="6">No packs yet.</td></tr>';
        }

        $out = $this->sectionHead('Your Swarmz packs',
            'Packs are defined in your Swarmz partner dashboard, which decides how many credits each holds. '
            . '<strong>Create add-on</strong> makes a hidden WHMCS add-on linked to the pack, with the price filled in: '
            . 'check the price, then untick &ldquo;Hidden&rdquo; in WHMCS to start selling.');
        $out .= '<div class="swz-card swz-tablewrap"><table class="swz-table">'
            . '<thead><tr><th>Pack</th><th class="swz-num">Credits</th><th>Your cost</th>'
            . '<th>Billing</th><th>Sold in WHMCS as</th><th></th></tr></thead>'
            . '<tbody>' . $body . '</tbody></table></div>'
            . '<p class="swz-foot">New add-ons start hidden. Open <a href="configaddons.php">System Settings &rarr; Product Addons</a> '
            . 'to check the price and untick <strong>Hidden</strong>.</p>';

        // Every add-on that grants credits, pack-linked or a custom amount.
        $credited = array_merge(array_values($linkedByCode), $customRows);
        $out .= $this->sectionHead('Add-ons that grant credits',
            'Change what each add-on grants here. Custom amounts are numbers you type instead of a Swarmz pack, up to '
            . number_format(CreditPacks::MAX_CUSTOM_CREDITS) . ' credits.');
        if (empty($credited)) {
            $out .= '<p class="swz-p">None yet. Create or link an add-on above.</p>';
            return $out;
        }
        $rowsHtml = '';
        foreach ($credited as $r) {
            $rowsHtml .= '<tr>'
                . '<td><span class="swz-strong">' . $this->esc($r['name']) . '</span></td>'
                . '<td>' . $this->storeBadge($r) . '</td>'
                . '<td class="swz-num">' . number_format((int) $r['credits']) . '</td>'
                . '<td>' . $this->packMapCell($r, $byCode) . '</td>'
                . '</tr>';
        }
        $out .= '<form method="post">' . $token
            . '<input type="hidden" name="swz_packs_save" value="1" />'
            . '<div class="swz-card swz-tablewrap"><table class="swz-table">'
            . '<thead><tr><th>Product add-on</th><th>In the store</th><th class="swz-num">Credits now</th><th>Grants</th></tr></thead>'
            . '<tbody>' . $rowsHtml . '</tbody></table></div>'
            . '<div class="swz-actions-row"><button type="submit" class="swz-btn swz-btn-primary">Save</button></div>'
            . '</form>' . $this->packMapToggleScript();
        return $out;
    }

    /** "Unlink" for a pack's add-on, behind a confirmation. */
    private function unlinkForm(array $addon, string $token): string
    {
        $msg = 'Stop "' . (string) $addon['name'] . '" granting credits? The add-on stays in WHMCS; credits already granted stay with customers.';
        return '<form method="post" class="swz-inline" onsubmit="return confirm(' . $this->esc(json_encode($msg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)) . ');">'
            . $token
            . '<input type="hidden" name="swz_unlink" value="' . (int) $addon['addon_id'] . '" />'
            . '<button type="submit" class="swz-btn swz-btn-sm">Unlink</button></form>';
    }

    /** Store-visibility badge for a Product Addon row (hidden/retired/showorder). */
    private function storeBadge(array $r): string
    {
        if (!empty($r['retired'])) {
            return '<span class="swz-badge swz-badge-neutral">Retired</span>';
        }
        if (!empty($r['hidden'])) {
            return '<span class="swz-badge swz-badge-warn" title="Hidden is ticked in WHMCS, so customers cannot buy it">Hidden</span>';
        }
        if (!empty($r['showorder'])) {
            return '<span class="swz-badge swz-badge-ok" title="Also offered during the first checkout">On sale, also at checkout</span>';
        }
        return '<span class="swz-badge swz-badge-ok" title="Customers can buy it from their service page">On sale</span>';
    }

    /** The "Grants" select + custom-amount input for one add-on row. */
    private function packMapCell(array $r, array $byCode): string
    {
        $id = (int) $r['addon_id'];
        $isCustom = $r['credits'] > 0 && $r['pack_code'] === '';
        $opts = '<option value="">Nothing (not a credit pack)</option>';
        foreach ($byCode as $code => $p) {
            $selAttr = ($r['pack_code'] === $code) ? ' selected' : '';
            $label = 'Pack: ' . $p['name'] . ' (' . number_format($p['credits']) . ', '
                . strtolower($this->cycleLabel($p['cycle'] === 'monthly' ? 'monthly' : 'onetime')) . ')';
            $opts .= '<option value="code:' . $this->esc($code) . '"' . $selAttr . '>'
                . $this->esc($label) . '</option>';
        }
        if ($r['pack_code'] !== '' && !isset($byCode[$r['pack_code']])) {
            // Mapped to a pack the catalog no longer lists (removed, or the
            // catalog is unreachable): keep it selectable and say so.
            $label = 'Pack: ' . ($r['pack_name'] !== '' ? $r['pack_name'] : $r['pack_code'])
                . ' (' . number_format($r['credits']) . ', no longer in Swarmz)';
            $opts .= '<option value="code:' . $this->esc($r['pack_code']) . '" selected>'
                . $this->esc($label) . '</option>';
        }
        $opts .= '<option value="custom"' . ($isCustom ? ' selected' : '') . '>A custom amount&hellip;</option>';
        return '<span class="swz-mapcell"><select name="swz_pack_map[' . $id . ']" data-swz-addon="' . $id . '" class="swz-input swz-input-sm" '
            . 'aria-label="' . $this->esc('What ' . $r['name'] . ' grants') . '">'
            . $opts . '</select> '
            . '<input type="text" inputmode="numeric" name="swz_pack_credits[' . $id . ']" '
            . 'value="' . ($isCustom ? (int) $r['credits'] : '') . '" placeholder="credits" '
            . 'aria-label="Credits" class="swz-input swz-input-sm swz-input-num"' . ($isCustom ? '' : ' style="display:none;"') . ' /></span>';
    }

    /** Toggles the custom-credits input next to each mapping select. */
    private function packMapToggleScript(): string
    {
        return '<script>document.querySelectorAll("select[data-swz-addon]").forEach(function(s){'
            . 'var input=s.parentNode.querySelector("input[name^=swz_pack_credits]");'
            . 'var sync=function(){if(input){input.style.display=s.value==="custom"?"":"none";}};'
            . 's.addEventListener("change",sync);sync();});</script>';
    }

    /**
     * One-click "Create addon" (v1.20.0): makes the WHMCS Product Addon for a
     * catalog pack as a HIDDEN DRAFT — correct billing cycle, assigned to
     * every Swarmz product, price prefilled from the catalog — and links it.
     * Hidden means nothing is sellable until the host reviews the price in
     * WHMCS and unticks the checkbox, so an imperfect prefill can never sell
     * credits at the wrong price. An addon already carrying the pack's name
     * is adopted (linked) instead — never duplicated.
     *
     * @param array<string,mixed> $pack catalog entry (name/credits/cycle/description/price_cents/currency)
     * @return array{0:string,1:string} [notice type, message html]
     */
    private function createDraftAddonForPack(string $code, array $pack): array
    {
        try {
            $existing = Capsule::table('tbladdons')->where('name', $pack['name'])->first(['id']);
            if ($existing) {
                CreditPacks::set((int) $existing->id, (int) $pack['credits'], $code, $pack['name']);
                return ['success', 'An add-on named &ldquo;' . $this->esc($pack['name'])
                    . '&rdquo; already existed, so it was linked instead of making a second one.'];
            }

            $pids = [];
            foreach (Capsule::table('tblproducts')->where('servertype', 'swarmz')->get(['id']) as $p) {
                $pids[] = (int) $p->id;
            }
            $cycle = 'onetime';
            if ((int) $pack['price_cents'] <= 0) {
                $cycle = 'free';
            } elseif ($pack['cycle'] === 'monthly') {
                $cycle = 'recurring';
            }
            $data = [
                'name'         => $pack['name'],
                'description'  => trim(strip_tags((string) $pack['description'])),
                'billingcycle' => $cycle,
                'packages'     => implode(',', $pids),
                'showorder'    => 0, // top-ups are bought later, not at initial checkout
                'hidden'       => 1, // DRAFT — the host reviews, then unticks
            ];
            try {
                $addonId = (int) Capsule::table('tbladdons')->insertGetId($data);
            } catch (\Throwable $e) {
                // Progressive fallback for schema variance across WHMCS 8.x.
                unset($data['description']);
                $addonId = (int) Capsule::table('tbladdons')->insertGetId($data);
            }
            if ($addonId <= 0) {
                return ['danger', 'WHMCS did not confirm the new add-on, so nothing was linked.'];
            }

            // Price rows per currency: the pack price lands in the default
            // currency, converted by each currency's rate. The draft stays
            // hidden, so a conversion the host disagrees with gets fixed in
            // WHMCS before anything can sell.
            $price = max(0, (int) $pack['price_cents']) / 100;
            try {
                foreach (Capsule::table('tblcurrencies')->get() as $cur) {
                    $rate = (float) ($cur->rate ?? 1);
                    if ($rate <= 0) {
                        $rate = 1.0;
                    }
                    $row = [
                        'type'     => 'addon',
                        'currency' => (int) $cur->id,
                        'relid'    => $addonId,
                        'monthly'  => number_format($price * $rate, 2, '.', ''),
                    ];
                    try {
                        Capsule::table('tblpricing')->insert($row + [
                            'msetupfee' => '0.00', 'qsetupfee' => '0.00', 'ssetupfee' => '0.00',
                            'asetupfee' => '0.00', 'bsetupfee' => '0.00', 'tsetupfee' => '0.00',
                            'quarterly' => '-1.00', 'semiannually' => '-1.00', 'annually' => '-1.00',
                            'biennially' => '-1.00', 'triennially' => '-1.00',
                        ]);
                    } catch (\Throwable $e) {
                        Capsule::table('tblpricing')->insert($row);
                    }
                }
            } catch (\Throwable $e) {
                // Pricing is host-reviewed anyway; the draft note covers it.
            }

            CreditPacks::set($addonId, (int) $pack['credits'], $code, $pack['name']);
            return ['success', 'Add-on <strong>' . $this->esc($pack['name'])
                . '</strong> created and linked. It is hidden until you finish it: '
                . '<a href="configaddons.php?action=manage&amp;id=' . $addonId . '">open it in WHMCS</a>, check the price'
                . (empty($pids) ? ', choose your Swarmz products' : '')
                . ', and untick <strong>Hidden</strong> to start selling.'];
        } catch (\Throwable $e) {
            return ['danger', 'The add-on could not be created: ' . $this->esc($this->scrub($e->getMessage()))];
        }
    }

    /**
     * Render GitHub release notes as HTML — the tiny, SAFE subset the release
     * template actually uses. The whole text is HTML-escaped FIRST; only then
     * are markdown patterns rewritten, so no tag in the notes can survive:
     * bullet lists, headings, bold, inline code, and https links.
     */
    private function mdNotes(string $md): string
    {
        $md = str_replace(["\r\n", "\r"], "\n", $md);
        $out = '';
        $inList = false;
        foreach (explode("\n", $md) as $line) {
            $t = rtrim($line);
            $isItem = (bool) preg_match('/^\s*[-*]\s+/', $t);
            if ($inList && !$isItem) {
                $out .= '</ul>';
                $inList = false;
            }
            if (trim($t) === '') {
                continue;
            }
            if ($isItem) {
                if (!$inList) {
                    $out .= '<ul style="margin:6px 0 10px;padding-left:20px;">';
                    $inList = true;
                }
                $out .= '<li style="margin:3px 0;">' . $this->mdInline(preg_replace('/^\s*[-*]\s+/', '', $t)) . '</li>';
                continue;
            }
            if (preg_match('/^#{1,4}\s+(.*)$/', $t, $m)) {
                $out .= '<p style="margin:12px 0 4px;font-weight:650;">' . $this->mdInline($m[1]) . '</p>';
                continue;
            }
            $out .= '<p style="margin:6px 0;">' . $this->mdInline($t) . '</p>';
        }
        if ($inList) {
            $out .= '</ul>';
        }
        return $out;
    }

    /** Inline markdown on ONE escaped line: bold, code, bare https links. */
    private function mdInline(string $t): string
    {
        $t = $this->esc($t);
        $t = preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $t);
        $t = preg_replace('/`([^`]+)`/', '<code>$1</code>', $t);
        // [label](https://…) — escaped text, so parens/brackets are literal.
        $t = preg_replace(
            '/\[([^\]]+)\]\((https:\/\/[^)\s]+)\)/',
            '<a href="$2" target="_blank" rel="noopener">$1</a>',
            $t
        );
        return $t;
    }

    /**
     * "Settings" page (1.29.0): every console setting that is not part of a
     * Prompt Box or Credit packs workflow, in one form with one Save:
     * what customers see, how their service panel looks, and the advanced
     * meter secret. The API key and API Base URL stay on WHMCS's own addon
     * Configure screen and are only summarised here (the key is never
     * printed). Every value keeps its tbladdonmodules row and key, so what
     * was saved before (here, on the old Appearance page, or on the
     * Configure screen up to 1.28.0) is what this page shows.
     * swarmz_action=appearance opens this page too.
     */
    private function renderSettings(): string
    {
        $keys = [
            Settings::BUTTON_LABEL, Settings::CREDIT_TERM, Settings::SUPPORT_URL, Settings::METER_SECRET,
            Settings::CLIENT_THEME, Settings::COLOR_SCHEME, Settings::ACCENT_COLOR, Settings::CHECKOUT_FLOW,
        ];
        $saved = '';
        $notes = [];
        $posted = null;
        $mayConfigure = $this->mayConfigureAddons();
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['swz_settings_save'])) {
            $this->requireAdminToken();
            $post = [
                'label'              => $_POST['swz_label'] ?? '',
                'term'               => $_POST['swz_term'] ?? '',
                'support'            => $_POST['swz_support'] ?? '',
                'theme'              => $_POST['swz_theme'] ?? '',
                'scheme'             => $_POST['swz_scheme'] ?? '',
                'hex'                => $_POST['swz_hex'] ?? '',
                'flow'               => $_POST['swz_flow'] ?? '',
                'meter_secret'       => $_POST['swz_meter_secret'] ?? '',
                'meter_secret_clear' => $_POST['swz_meter_secret_clear'] ?? '',
            ];
            $clean = Settings::cleanGeneral($post, $this->savedSettings($keys), $mayConfigure);
            foreach ($clean['values'] as $k => $v) {
                $this->saveAddonSetting($k, $v);
            }
            $notes = $clean['notes'];
            // A refused support link or colour is shown as typed, next to
            // its note, so the admin can correct it.
            $posted = $post;
            $locked = $notes['locked'] ?? '';
            unset($notes['locked']);
            if ($locked !== '') {
                $saved = $this->notice('warning', 'Saved the layout, colour and checkout. ' . $locked);
            } elseif (empty($notes)) {
                $saved = $this->notice('success', 'Saved. Customers see the changes on their next page load.');
            } else {
                $saved = $this->notice('warning', 'Saved, but not everything as typed. The fields below say what changed.');
            }
        }
        $cur = $this->savedSettings($keys);

        $out = $this->pageHead('Settings', 'Everything here is stored with the addon in WHMCS. Your API key stays on the addon&rsquo;s Configure screen.');
        $out .= $saved;

        // ---- Connection (read-only here) ----
        $c = $this->connection('current_month');
        if ($c['nokey']) {
            $state = '<span class="swz-badge swz-badge-warn">No key</span>';
            $keyText = 'Not entered yet';
        } else {
            $state = $c['ok'] ? '<span class="swz-badge swz-badge-ok">Connected</span>' : '<span class="swz-badge swz-badge-bad">Not working</span>';
            $keyText = $this->maskKey($this->apiKey);
        }
        $out .= $this->sectionHead('Connection', 'Change these on WHMCS&rsquo;s own addon screen: System Settings &rarr; Addon Modules &rarr; '
            . 'Swarmz Reseller Console &rarr; Configure.',
            '<a class="swz-btn" href="configaddonmods.php#swarmz">Change in WHMCS</a>');
        $out .= '<div class="swz-card swz-dl">'
            . '<div class="swz-dl-row"><div class="swz-dl-k">State</div><div class="swz-dl-v">' . $state
            . (!$c['nokey'] && !$c['ok'] ? ' ' . $this->esc($c['error']) : '')
            . ' &nbsp;<a href="' . $this->esc($this->link(['swarmz_action' => 'testconn'])) . '">Test again</a></div></div>'
            . '<div class="swz-dl-row"><div class="swz-dl-k">API key</div><div class="swz-dl-v">' . $this->esc($keyText) . '</div></div>'
            . '<div class="swz-dl-row"><div class="swz-dl-k">API Base URL</div><div class="swz-dl-v"><code>' . $this->esc($this->baseUrl) . '</code>'
            . ($this->baseUrl === 'https://api.swarmz.net' ? ' (the standard address)' : '') . '</div></div>'
            . '</div>';

        $token = $this->adminFormToken();
        // A refused value is shown as typed (next to its note); everything
        // else shows what is saved.
        $val = function (string $field, string $settingKey) use ($posted, $cur, $notes): string {
            if ($posted !== null && isset($notes[$field]) && isset($posted[$field]) && is_scalar($posted[$field])) {
                return (string) $posted[$field];
            }
            return (string) ($cur[$settingKey] ?? '');
        };

        $out .= '<form method="post" class="swz-settings" action="' . $this->esc($this->link(['swarmz_action' => 'settings'])) . '">'
            . $token
            . '<input type="hidden" name="swz_settings_save" value="1" />';

        // ---- What customers see ----
        $out .= $this->sectionHead('What customers see', 'Shown on the customer&rsquo;s service page in your client area. '
            . 'Customers never see the Swarmz name.');
        // Admins without WHMCS's "Configure Addon Modules" permission see
        // these fields but cannot change them (the server ignores them too).
        $ro = $mayConfigure ? '' : ' disabled="disabled"';
        $roLine = $mayConfigure ? '' : $this->notice('info', 'Only an admin with WHMCS&rsquo;s &ldquo;Configure Addon Modules&rdquo; permission '
            . '(System Settings &rarr; Administrator Roles) can change the button label, the name for credits, the support link '
            . 'and the meter cron secret.');
        $out .= $roLine;
        $out .= '<div class="swz-card swz-form"><div class="swz-form-grid">'
            . $this->field('Editor button label',
                '<input type="text" name="swz_label" class="swz-input" maxlength="80" value="' . $this->esc($val('label', Settings::BUTTON_LABEL)) . '" placeholder="Open AI Editor"' . $ro . ' />',
                'The button that opens the editor. Leave empty for &ldquo;Open AI Editor&rdquo;.', $this->fieldNote($notes, 'label'))
            . $this->field('Name for credits',
                '<input type="text" name="swz_term" class="swz-input" maxlength="60" value="' . $this->esc($val('term', Settings::CREDIT_TERM)) . '" placeholder="credits"' . $ro . ' />',
                'What credits are called, for example &ldquo;build credits&rdquo; or &ldquo;tokens&rdquo;. Leave empty for &ldquo;credits&rdquo;.',
                $this->fieldNote($notes, 'term'))
            . $this->field('Support link (optional)',
                '<input type="text" name="swz_support" class="swz-input" value="' . $this->esc($val('support', Settings::SUPPORT_URL)) . '" placeholder="https://example.com/support"' . $ro . ' />',
                'Adds a &ldquo;Get help&rdquo; link to the service page. Must start with https:// or http://.',
                $this->fieldNote($notes, 'support'))
            . '</div></div>';

        // ---- Service panel look ----
        $out .= $this->renderLookSection($cur, $notes, $posted);
        $out .= $this->renderCheckoutFlowSection((string) ($cur[Settings::CHECKOUT_FLOW] ?? ''), $notes);

        // ---- Advanced ----
        $hasSecret = trim((string) ($cur[Settings::METER_SECRET] ?? '')) !== '';
        $out .= $this->sectionHead('Advanced');
        $out .= '<div class="swz-card swz-form"><div class="swz-form-grid">'
            . $this->field('Meter cron secret (optional)',
                '<input type="password" name="swz_meter_secret" class="swz-input" value="" autocomplete="new-password" placeholder="'
                . ($hasSecret ? ($mayConfigure ? 'Saved. Type a new one to replace it' : 'Saved') : 'Not set') . '"' . $ro . ' />'
                . ($hasSecret && $mayConfigure ? '<label class="swz-check"><input type="checkbox" name="swz_meter_secret_clear" value="1" /><span>Remove the saved secret</span></label>' : ''),
                'Only if Swarmz support gave you one. With it, WHMCS&rsquo;s daily cron also asks Swarmz to bring usage figures up to date. '
                . 'The saved secret is never shown; leave the field empty to keep it.',
                $this->fieldNote($notes, 'meter_secret'))
            . '</div></div>';

        $out .= '<div class="swz-savebar"><button type="submit" class="swz-btn swz-btn-primary">Save settings</button></div>'
            . '</form>'
            . '<script>function swzSel(i){var n=i.closest(".swz-themes").querySelectorAll(".swz-theme");for(var k=0;k<n.length;k++){n[k].classList.remove("swz-on");}i.closest(".swz-theme").classList.add("swz-on");}'
            . 'function swzSelSwatch(i){var n=i.closest(".swz-swatches").querySelectorAll(".swz-swatch");for(var k=0;k<n.length;k++){n[k].classList.remove("swz-on");}i.closest(".swz-swatch").classList.add("swz-on");}</script>';
        return $out;
    }

    /**
     * Whether the signed-in admin has WHMCS's "Configure Addon Modules"
     * permission: the permission WHMCS's own addon Configure screen
     * requires. Asked through the admin user (WHMCS 8 and 9), else through
     * WHMCS's checkPermission(); when neither can answer, the answer is no.
     */
    private function mayConfigureAddons(): bool
    {
        try {
            if (class_exists('\WHMCS\User\Admin') && method_exists('\WHMCS\User\Admin', 'getAuthenticatedUser')) {
                $admin = \WHMCS\User\Admin::getAuthenticatedUser();
                if (is_object($admin) && method_exists($admin, 'hasPermission')) {
                    return (bool) $admin->hasPermission('Configure Addon Modules');
                }
            }
        } catch (\Throwable $e) {
            // fall through to the older function
        }
        try {
            if (function_exists('checkPermission')) {
                return (bool) checkPermission('Configure Addon Modules', true);
            }
        } catch (\Throwable $e) {
            // no answer: refuse
        }
        return false;
    }

    /** "sk_live_…a1b2": the kind of key and its last four characters, never more. */
    private function maskKey(string $key): string
    {
        $key = trim($key);
        $prefix = preg_match('/^(sk_[a-z]+_)/', $key, $m) ? $m[1] : '';
        // Short (test) keys show no characters at all beyond their kind.
        $tail = strlen($key) >= 24 ? substr($key, -4) : '';
        return 'Saved: ' . $prefix . '…' . $tail;
    }

    /**
     * Layout cards and accent colour of the customer's service panel (the
     * former Appearance page). Field names are unchanged: swz_theme,
     * swz_scheme, swz_hex.
     *
     * @param array<string,string> $cur
     * @param array<string,string> $notes
     */
    private function renderLookSection(array $cur, array $notes, ?array $posted): string
    {
        $curTheme = strtolower(trim((string) ($cur[Settings::CLIENT_THEME] ?? '')));
        if (!in_array($curTheme, \WHMCS\Module\Server\Swarmz\Helpers::CLIENT_THEMES, true)) {
            $curTheme = 'classic';
        }
        $curScheme = strtolower(trim((string) ($cur[Settings::COLOR_SCHEME] ?? '')));
        if ($curScheme !== 'theme' && !isset(\WHMCS\Module\Server\Swarmz\Helpers::ACCENT_SCHEMES[$curScheme])) {
            $curScheme = 'theme';
        }
        $curHexRaw = trim((string) ($cur[Settings::ACCENT_COLOR] ?? ''));
        $curHex = preg_match('/^#?[0-9a-fA-F]{6}$/', $curHexRaw) ? ('#' . ltrim($curHexRaw, '#')) : '';
        $hexShown = ($posted !== null && isset($notes['hex']) && is_scalar($posted['hex'])) ? (string) $posted['hex'] : $curHex;

        // Mini previews: small drawings per layout (inline CSS only).
        $previews = [
            'classic' => '<div style="padding:9px;"><div style="height:22px;border:1px solid #ddd;border-radius:5px;background:#f6f6f7;margin-bottom:7px;"></div><div style="display:flex;gap:6px;">' . str_repeat('<div style="flex:1;height:44px;border:1px solid #e2e2e6;border-radius:5px;background:#fff;"></div>', 3) . '</div></div>',
            'swarmz' => '<div style="padding:9px;"><div style="height:22px;border:1px solid #e5e5ea;border-left:3px solid #f97316;border-radius:3px;background:#fff;margin-bottom:7px;"></div><div style="display:flex;gap:6px;">' . str_repeat('<div style="flex:1;height:44px;border:1px solid #e9e9ee;border-radius:4px;background:#fff;"></div>', 3) . '</div></div>',
            'cupertino' => '<div style="padding:9px;text-align:center;"><div style="height:26px;border-radius:9px;background:#ededf0;margin-bottom:7px;"></div><div style="display:flex;gap:7px;">' . str_repeat('<div style="flex:1;height:40px;border-radius:11px;background:#ededf0;"></div>', 2) . '</div></div>',
            'pulse' => '<div style="padding:9px;"><div style="height:24px;border-radius:7px;background:linear-gradient(115deg,#f97316,#c2410c);margin-bottom:7px;"></div><div style="display:flex;gap:6px;"><div style="flex:2;height:40px;border-radius:7px;background:#fff4ec;border:1px solid #fcd9bd;"></div><div style="flex:1;height:40px;border-radius:7px;background:#fff;border:1px solid #eee;"></div></div></div>',
            'carbon' => '<div style="padding:9px;background:#101214;height:100%;"><div style="height:16px;border-bottom:1px solid #2a2e33;margin-bottom:7px;"></div>' . str_repeat('<div style="height:12px;background:#171a1d;border:1px solid #23272c;border-radius:3px;margin-bottom:5px;"></div>', 3) . '</div>',
            'editorial' => '<div style="padding:11px 12px;"><div style="height:2px;background:#333;margin-bottom:9px;"></div><div style="display:flex;gap:12px;">' . str_repeat('<div style="flex:1;"><div style="height:5px;background:#e6e6e9;margin-bottom:7px;"></div><div style="font-family:Georgia,serif;font-size:19px;color:#444;">12</div></div>', 3) . '</div></div>',
        ];
        $names = [
            'classic' => 'Classic', 'swarmz' => 'Swarmz', 'cupertino' => 'Cupertino', 'pulse' => 'Pulse',
            'carbon' => 'Carbon', 'editorial' => 'Editorial',
        ];
        $blurbs = [
            'classic' => 'The quiet default. Plain cards that suit every WHMCS theme.',
            'swarmz' => 'Flat and precise, with thin borders.',
            'cupertino' => 'Soft, rounded and centred.',
            'pulse' => 'A coloured header and a large balance card.',
            'carbon' => 'A dark panel with compact rows.',
            'editorial' => 'No boxes: large numbers and thin rules.',
        ];

        $cards = '';
        foreach (\WHMCS\Module\Server\Swarmz\Helpers::CLIENT_THEMES as $t) {
            $on = $t === $curTheme ? ' swz-on' : '';
            $cards .= '<label class="swz-theme' . $on . '">'
                . '<input type="radio" name="swz_theme" value="' . $this->esc($t) . '"' . ($t === $curTheme ? ' checked' : '') . ' onchange="swzSel(this)" />'
                . '<div class="swz-prev">' . ($previews[$t] ?? '') . '</div>'
                . '<p class="swz-theme-name">' . $this->esc($names[$t] ?? ucfirst($t)) . '</p>'
                . '<p class="swz-theme-desc">' . ($blurbs[$t] ?? '') . '</p>'
                . '</label>';
        }

        $schemes = ['theme' => ''] + \WHMCS\Module\Server\Swarmz\Helpers::ACCENT_SCHEMES;
        $schemeNames = ['theme' => 'The layout&rsquo;s own colour', 'mono' => 'Black', 'orange' => 'Orange', 'green' => 'Green',
            'red' => 'Red', 'blue' => 'Blue', 'pink' => 'Pink'];
        $swatches = '';
        foreach ($schemes as $name => $hex) {
            $on = $name === $curScheme ? ' swz-on' : '';
            $bg = $name === 'theme'
                ? 'background:conic-gradient(#f97316,#3b82f6,#16a34a,#ec4899,#f97316);'
                : 'background:' . $this->esc($hex) . ';';
            $label = $schemeNames[$name] ?? $this->esc($name);
            $swatches .= '<label class="swz-swatch' . $on . '" style="' . $bg . '" title="' . $label . '">'
                . '<input type="radio" name="swz_scheme" value="' . $this->esc($name) . '"' . ($name === $curScheme ? ' checked' : '') . ' onchange="swzSelSwatch(this)" aria-label="' . $label . '" />'
                . '</label>';
        }

        return $this->sectionHead('Service panel look', 'How the Swarmz panel on the customer&rsquo;s service page looks. '
                . 'Customers see a change on their next page load.')
            . '<div class="swz-card swz-form">'
            . '<div class="swz-label">Layout</div>'
            . '<div class="swz-themes">' . $cards . '</div>'
            . $this->fieldNote($notes, 'theme')
            . '<div class="swz-label" style="margin-top:20px;">Accent colour</div>'
            . '<div class="swz-swatches">' . $swatches
            . '<label class="swz-hexwrap"><span>Or a colour code</span>'
            . '<input class="swz-input swz-hex" type="text" name="swz_hex" value="' . $this->esc($hexShown) . '" placeholder="#7c3aed" maxlength="7" /></label></div>'
            . '<p class="swz-hint">A colour code, when filled in, is used instead of the dots.</p>'
            . $this->fieldNote($notes, 'scheme') . $this->fieldNote($notes, 'hex')
            . '</div>';
    }

    /**
     * How the client-area "Buy more credits" popup checks out a pack. One
     * radio card per flow; the value drives swarmz_buypack()'s handoff.
     * Field name unchanged: swz_flow.
     */
    private function renderCheckoutFlowSection(string $saved, array $notes): string
    {
        $cur = in_array($saved, \WHMCS\Module\Server\Swarmz\Helpers::CHECKOUT_FLOWS, true) ? $saved : 'invoice';
        $flows = [
            'invoice'  => ['Straight to the invoice', 'The module places the order and the customer pays the invoice. Works with every theme and order form; free packs complete at once. Recommended.'],
            'standard' => ['WHMCS cart', 'A link into the standard WHMCS cart (cart.php), for the stock order forms. Some themed order forms send it elsewhere.'],
            'lagom'    => ['Lagom order form', 'Opens Lagom&rsquo;s add-on page, where the customer picks the pack and checks out in Lagom&rsquo;s own flow.'],
        ];
        $cards = '';
        foreach ($flows as $key => $info) {
            $on = $key === $cur ? ' swz-on' : '';
            $cards .= '<label class="swz-theme swz-theme-flat' . $on . '">'
                . '<input type="radio" name="swz_flow" value="' . $this->esc($key) . '"' . ($key === $cur ? ' checked' : '') . ' onchange="swzSel(this)" />'
                . '<p class="swz-theme-name">' . $info[0] . '</p>'
                . '<p class="swz-theme-desc">' . $info[1] . '</p>'
                . '</label>';
        }
        return $this->sectionHead('Buying credit packs', 'How the &ldquo;Buy more credits&rdquo; popup on the service page checks out. '
                . 'Pick the one that matches your order form.')
            . '<div class="swz-card swz-form"><div class="swz-themes swz-themes-3">' . $cards . '</div>'
            . $this->fieldNote($notes, 'flow') . '</div>';
    }

    /**
     * Persist one console-managed addon setting (same storage the WHMCS
     * module-settings form uses), so Helpers::addonSetting() keeps reading it.
     */
    private function saveAddonSetting(string $key, string $value): void
    {
        // The meter secret is kept encrypted, like the API key. One that is
        // already encrypted (kept as it was) is written back unchanged.
        if ($key === Settings::METER_SECRET && $value !== ''
            && PromptBox::serverLibCurrent()
            && strpos($value, \WHMCS\Module\Server\Swarmz\Helpers::SEALED_PREFIX) !== 0
            && \WHMCS\Module\Server\Swarmz\Helpers::saveProtectedSetting($key, $value)) {
            return;
        }
        try {
            \WHMCS\Database\Capsule::table('tbladdonmodules')->updateOrInsert(
                ['module' => 'swarmz', 'setting' => $key],
                ['value' => $value]
            );
        } catch (\Throwable $e) {
            // Surface nothing: the page reads the setting again and shows the real state.
        }
    }

    /**
     * Money with an explicit currency. USD renders with the $ prefix; any other
     * currency is suffixed with its ISO code (e.g. "12.00 EUR") so we never
     * imply USD for a non-USD figure.
     */
    private function moneyCur(float $n, string $currency): string
    {
        $cur = strtoupper(trim($currency));
        if ($cur === '' || $cur === 'USD') {
            return '$' . number_format($n, 2);
        }
        return number_format($n, 2) . ' ' . $this->esc($cur);
    }

    private function esc($s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    }

    private function scrub(string $s): string
    {
        $out = preg_replace('/sk_(live|test)_[A-Za-z0-9_\-]+/', '[redacted]', $s);
        return $out === null ? '' : $out;
    }

    /**
     * Console styles, scoped under .swarmz-console. Flat: hairline lines,
     * underline tabs, 6-8px corners, no pills or shadows. Text is 14px or
     * larger in full-contrast colours; longer explanations sit in "?" tips.
     * The font is WHMCS's own admin font (inherited). No external assets.
     */
    private function styles(): string
    {
        return '<style>
.swarmz-console{--ink:#1f2328;--text:#2f343b;--sec:#4f5661;--line:#e3e6ea;--line2:#cfd4da;--bg2:#f6f7f9;--acc:#c2410c;--acc-h:#a8380a;--ok:#1a7f37;--warn:#9a6700;--bad:#c62828;--info:#1f5fbf;color:var(--text);font-size:14px;line-height:1.55;max-width:1180px;}
.swarmz-console *{box-sizing:border-box;}
.swarmz-console a{color:var(--acc);text-decoration:none;}
.swarmz-console a:hover,.swarmz-console a:focus{color:var(--acc-h);text-decoration:underline;}
.swarmz-console code{font-size:13.5px;color:var(--ink);background:var(--bg2);border:1px solid var(--line);border-radius:4px;padding:0 5px;}
.swarmz-console :focus-visible{outline:2px solid var(--acc);outline-offset:2px;}

/* Page tabs */
.swarmz-console .swz-nav{display:flex;gap:2px;border-bottom:1px solid var(--line);margin:4px 0 26px;overflow-x:auto;overflow-y:hidden;scrollbar-width:thin;}
.swarmz-console .swz-nav-tab{display:inline-block;padding:10px 14px 11px;margin-bottom:-1px;border-bottom:2px solid transparent;color:var(--sec);font-size:14.5px;font-weight:600;white-space:nowrap;}
.swarmz-console .swz-nav-tab:hover,.swarmz-console .swz-nav-tab:focus{color:var(--ink);text-decoration:none;border-bottom-color:var(--line2);}
.swarmz-console .swz-nav-tab.swz-on{color:var(--ink);border-bottom-color:var(--acc);}

/* Headings */
.swarmz-console .swz-head{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin:0 0 18px;}
.swarmz-console .swz-h1{margin:0;font-size:26px;line-height:1.25;font-weight:700;color:var(--ink);}
.swarmz-console .swz-grow{flex:1 1 auto;}
.swarmz-console .swz-head-actions{display:flex;gap:8px;flex-wrap:wrap;}
.swarmz-console .swz-sec-head{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin:34px 0 12px;}
.swarmz-console .swz-sec-head:first-child{margin-top:0;}
.swarmz-console .swz-h2{margin:0;font-size:18px;line-height:1.3;font-weight:700;color:var(--ink);}
.swarmz-console .swz-p{margin:0 0 12px;color:var(--text);max-width:760px;}
.swarmz-console .swz-foot{margin:10px 0 0;color:var(--sec);max-width:820px;}
.swarmz-console .swz-strong{font-weight:600;color:var(--ink);}
.swarmz-console a.swz-strong{color:var(--ink);}
.swarmz-console a.swz-strong:hover{color:var(--acc);}
.swarmz-console .swz-sub2{color:var(--sec);font-size:14px;margin-top:2px;}
.swarmz-console .swz-nowrap{white-space:nowrap;}
.swarmz-console .swz-right{text-align:right;}

/* Tips */
.swarmz-console .swz-tip{position:relative;display:inline-flex;vertical-align:middle;cursor:help;}
.swarmz-console .swz-tip-i{display:inline-flex;align-items:center;justify-content:center;width:18px;height:18px;border:1px solid var(--line2);border-radius:50%;font-size:12px;font-weight:700;color:var(--sec);background:#fff;line-height:1;}
.swarmz-console .swz-tip:hover .swz-tip-i,.swarmz-console .swz-tip:focus .swz-tip-i{border-color:var(--sec);color:var(--ink);}
.swarmz-console .swz-tip-t{display:none;position:absolute;z-index:50;top:calc(100% + 8px);left:50%;transform:translateX(-50%);width:max-content;max-width:min(320px,80vw);padding:10px 12px;border-radius:6px;background:var(--ink);color:#fff;font-size:14px;font-weight:400;line-height:1.5;text-align:left;white-space:normal;}
.swarmz-console .swz-tip-t a{color:#ffd2b8;}
.swarmz-console .swz-tip-t code{background:transparent;color:#fff;border-color:#59606a;}
.swarmz-console .swz-tip:hover .swz-tip-t,.swarmz-console .swz-tip:focus .swz-tip-t,.swarmz-console .swz-tip:focus-within .swz-tip-t{display:block;}

/* Buttons */
.swarmz-console .swz-btn{display:inline-flex;align-items:center;gap:6px;min-height:36px;padding:7px 14px;border:1px solid var(--line2);border-radius:7px;background:#fff;color:var(--ink);font:inherit;font-size:14px;font-weight:600;line-height:1.3;cursor:pointer;white-space:nowrap;}
.swarmz-console .swz-btn:hover,.swarmz-console .swz-btn:focus{border-color:var(--sec);color:var(--ink);text-decoration:none;background:#fff;}
.swarmz-console .swz-btn-primary{background:var(--acc);border-color:var(--acc);color:#fff;}
.swarmz-console .swz-btn-primary:hover,.swarmz-console .swz-btn-primary:focus{background:var(--acc-h);border-color:var(--acc-h);color:#fff;}
.swarmz-console .swz-btn[disabled]{opacity:.5;cursor:not-allowed;}
.swarmz-console .swz-btn-sm{min-height:32px;padding:5px 11px;border-radius:6px;}
.swarmz-console .swz-actions-row{display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin-top:18px;}
.swarmz-console .swz-inline{display:inline-flex;align-items:center;gap:6px;margin:0;}

/* Cards and tables */
.swarmz-console .swz-card{background:#fff;border:1px solid var(--line);border-radius:8px;}
.swarmz-console .swz-tablewrap{overflow-x:auto;}
.swarmz-console .swz-table{width:100%;border-collapse:collapse;font-size:14.5px;}
.swarmz-console .swz-table th{padding:11px 16px;text-align:left;font-size:13.5px;font-weight:600;color:var(--sec);background:var(--bg2);border-bottom:1px solid var(--line);white-space:nowrap;}
.swarmz-console .swz-table td{padding:14px 16px;border-top:1px solid var(--line);vertical-align:middle;color:var(--text);}
.swarmz-console .swz-table tbody tr:first-child td{border-top:0;}
.swarmz-console .swz-table .swz-num{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap;}
.swarmz-console .swz-of{color:var(--sec);font-weight:400;}
.swarmz-console .swz-notes{padding:16px 20px;max-height:360px;overflow:auto;}

/* Status labels */
.swarmz-console .swz-badge{display:inline-block;padding:2px 8px;border-radius:4px;border:1px solid transparent;font-size:13px;font-weight:600;line-height:1.5;white-space:nowrap;vertical-align:middle;}
.swarmz-console .swz-badge-ok{background:#eaf6ec;border-color:#bfe3c6;color:#135c27;}
.swarmz-console .swz-badge-warn{background:#fff6e0;border-color:#f0d58c;color:#7a5200;}
.swarmz-console .swz-badge-bad{background:#fdecec;border-color:#f3c1c1;color:#9b1c1c;}
.swarmz-console .swz-badge-info{background:#eaf1fd;border-color:#bcd2f5;color:#17468f;}
.swarmz-console .swz-badge-neutral{background:var(--bg2);border-color:var(--line);color:var(--text);}

/* Notices */
.swarmz-console .swz-notice{margin:0 0 16px;padding:12px 16px;border:1px solid var(--line);border-left:4px solid var(--info);border-radius:6px;background:#fff;color:var(--text);max-width:980px;}
.swarmz-console .swz-notice-success{border-left-color:var(--ok);}
.swarmz-console .swz-notice-warning{border-left-color:#d4a017;background:#fffdf5;}
.swarmz-console .swz-notice-danger{border-left-color:var(--bad);background:#fffafa;}

/* Set-up checklist */
.swarmz-console .swz-progress{display:flex;align-items:center;gap:16px;flex-wrap:wrap;margin:0 0 8px;}
.swarmz-console .swz-progress-text{font-size:15px;color:var(--ink);}
.swarmz-console .swz-bar{flex:0 1 240px;height:8px;border-radius:4px;background:var(--line);overflow:hidden;}
.swarmz-console .swz-bar span{display:block;height:100%;background:var(--ok);}
.swarmz-console .swz-step{display:flex;align-items:flex-start;gap:16px;padding:18px 20px;border-top:1px solid var(--line);}
.swarmz-console .swz-step:first-child{border-top:0;}
.swarmz-console .swz-step-mark{flex:0 0 22px;padding-top:1px;color:var(--ok);}
.swarmz-console .swz-step-num{display:inline-flex;align-items:center;justify-content:center;width:22px;height:22px;border:1.5px solid var(--line2);border-radius:50%;font-size:13px;font-weight:700;color:var(--sec);}
.swarmz-console .swz-step-todo .swz-step-num{border-color:var(--acc);color:var(--acc);}
.swarmz-console .swz-step-body{flex:1 1 auto;min-width:0;}
.swarmz-console .swz-step-title{font-size:16px;font-weight:700;color:var(--ink);}
.swarmz-console .swz-step-help{margin:4px 0 0;color:var(--text);max-width:720px;}
.swarmz-console .swz-step-status{margin:6px 0 0;font-weight:600;color:var(--ink);}
.swarmz-console .swz-step-todo .swz-step-status{color:#8a3a0b;}
.swarmz-console .swz-step-act{flex:0 0 auto;padding-top:2px;}
.swarmz-console .swz-state{display:inline-block;margin-left:6px;padding:1px 7px;border-radius:4px;font-size:13px;font-weight:600;vertical-align:2px;border:1px solid transparent;}
.swarmz-console .swz-state-done{background:#eaf6ec;border-color:#bfe3c6;color:#135c27;}
.swarmz-console .swz-state-todo{background:#fff1e8;border-color:#f6c9ab;color:#8a3a0b;}
.swarmz-console .swz-state-optional,.swarmz-console .swz-state-na{background:var(--bg2);border-color:var(--line);color:var(--text);}
.swarmz-console .swz-setup-line{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin:-6px 0 22px;color:var(--text);}
.swarmz-console .swz-dot{display:inline-block;width:9px;height:9px;border-radius:50%;}
.swarmz-console .swz-dot-ok{background:var(--ok);}
.swarmz-console .swz-dot-warn{background:#d4a017;}

/* KPI strip */
.swarmz-console .swz-kpis{display:flex;flex-wrap:wrap;border:1px solid var(--line);border-radius:8px;background:#fff;overflow:hidden;}
.swarmz-console .swz-kpi{flex:1 1 112px;min-width:0;padding:16px 18px;border-left:1px solid var(--line);border-top:1px solid var(--line);margin:-1px 0 0 -1px;}
.swarmz-console .swz-kpi-l{font-size:14px;font-weight:600;color:var(--sec);}
.swarmz-console .swz-kpi-v{margin-top:4px;font-size:24px;font-weight:700;color:var(--ink);font-variant-numeric:tabular-nums;line-height:1.25;}
.swarmz-console .swz-kpi-v .swz-of{font-size:15px;}
.swarmz-console .swz-kpi-c{margin-top:4px;font-size:14px;color:var(--sec);}

/* Period switch: a separate, bordered control */
.swarmz-console .swz-seg{display:inline-flex;border:1px solid var(--line2);border-radius:7px;overflow:hidden;background:#fff;}
.swarmz-console .swz-seg-i{padding:6px 13px;font-size:14px;font-weight:600;color:var(--sec);border-left:1px solid var(--line2);}
.swarmz-console .swz-seg-i:first-child{border-left:0;}
.swarmz-console .swz-seg-i:hover,.swarmz-console .swz-seg-i:focus{color:var(--ink);text-decoration:none;background:var(--bg2);}
.swarmz-console .swz-seg-i.swz-on{background:var(--ink);color:#fff;}

/* Forms */
.swarmz-console .swz-form{padding:20px;}
.swarmz-console .swz-form-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:18px 32px;}
.swarmz-console .swz-field{min-width:0;}
.swarmz-console .swz-field-l{display:block;margin:0;font-weight:400;}
.swarmz-console .swz-label{display:block;margin:0 0 6px;font-size:14px;font-weight:600;color:var(--ink);}
.swarmz-console .swz-input{display:block;width:100%;max-width:440px;height:38px;padding:7px 10px;border:1px solid var(--line2);border-radius:6px;background:#fff;color:var(--ink);font:inherit;font-size:14px;}
.swarmz-console select.swz-input{padding-right:28px;}
.swarmz-console .swz-input:focus{border-color:var(--acc);outline:2px solid rgba(194,65,12,.18);outline-offset:0;}
.swarmz-console .swz-input-sm{display:inline-block;width:auto;height:34px;padding:5px 9px;}
.swarmz-console .swz-input-num{max-width:130px;text-align:right;}
.swarmz-console .swz-color{padding:3px;max-width:120px;}
.swarmz-console .swz-hint{margin:6px 0 0;font-size:14px;color:var(--sec);max-width:520px;}
.swarmz-console .swz-fnote{margin:8px 0 0;padding:8px 12px;border-left:3px solid #d4a017;border-radius:4px;background:#fffbea;color:#5c4100;font-size:14px;max-width:520px;}
.swarmz-console .swz-fieldset{margin:0 0 18px;padding:0;border:0;min-width:0;}
.swarmz-console .swz-fieldset legend{border:0;width:auto;}
.swarmz-console .swz-check{display:flex;align-items:flex-start;gap:9px;margin:0 0 10px;font-weight:400;color:var(--text);cursor:pointer;}
.swarmz-console .swz-check input{margin:3px 0 0;flex:0 0 auto;}
.swarmz-console .swz-check-off{cursor:default;color:var(--sec);}
.swarmz-console .swz-check-lead{padding:0 0 16px;margin:0 0 16px;border-bottom:1px solid var(--line);font-size:15px;}
.swarmz-console .swz-details{margin:18px 0 0;border-top:1px solid var(--line);padding-top:14px;}
.swarmz-console .swz-details summary{cursor:pointer;font-weight:600;color:var(--ink);}
.swarmz-console .swz-details ul{margin:10px 0 0;padding-left:20px;max-width:760px;}
.swarmz-console .swz-details li{margin:4px 0;}
.swarmz-console .swz-savebar{margin:22px 0 0;padding:16px 0 0;border-top:1px solid var(--line);}
.swarmz-console .swz-check+.swz-check{margin-top:0;}
.swarmz-console .swz-field .swz-check{margin-top:10px;}
.swarmz-console .swz-mapcell{display:inline-flex;gap:6px;align-items:center;flex-wrap:wrap;}
.swarmz-console .swz-form-end{margin-top:8px;}

/* Read-only list (connection) */
.swarmz-console .swz-dl-row{display:flex;gap:16px;padding:12px 20px;border-top:1px solid var(--line);}
.swarmz-console .swz-dl-row:first-child{border-top:0;}
.swarmz-console .swz-dl-k{flex:0 0 140px;font-weight:600;color:var(--sec);}
.swarmz-console .swz-dl-v{flex:1 1 auto;min-width:0;overflow-wrap:anywhere;color:var(--ink);}

/* Prompt Box builder */
.swarmz-console .swz-builder{display:grid;grid-template-columns:minmax(240px,320px) 1fr;}
.swarmz-console .swz-builder-form{padding:20px;border-right:1px solid var(--line);display:flex;flex-direction:column;gap:16px;}
.swarmz-console .swz-builder-out{padding:20px;min-width:0;}
.swarmz-console .swz-code{margin:0;padding:14px 16px;border-radius:6px;background:#1f2328;color:#f0f2f4;font-size:13.5px;line-height:1.6;white-space:pre-wrap;word-break:break-all;}
.swarmz-console .swz-ok-text{color:var(--ok);font-weight:600;}
.swarmz-console .swz-preview{min-height:80px;}

/* Service panel look */
.swarmz-console .swz-themes{display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:12px;}
.swarmz-console .swz-theme{position:relative;display:block;margin:0;padding:10px;border:1px solid var(--line);border-radius:8px;cursor:pointer;font-weight:400;background:#fff;}
.swarmz-console .swz-theme:hover{border-color:var(--line2);}
.swarmz-console .swz-theme.swz-on{border-color:var(--acc);box-shadow:inset 0 0 0 1px var(--acc);}
.swarmz-console .swz-theme input{position:absolute;opacity:0;pointer-events:none;}
.swarmz-console .swz-theme:focus-within{outline:2px solid var(--acc);outline-offset:2px;}
.swarmz-console .swz-prev{height:86px;border:1px solid var(--line);border-radius:6px;overflow:hidden;background:#fafafb;}
.swarmz-console .swz-theme-name{margin:10px 0 2px;font-size:15px;font-weight:700;color:var(--ink);}
.swarmz-console .swz-theme-flat .swz-theme-name{margin-top:0;}
.swarmz-console .swz-theme-desc{margin:0;font-size:14px;color:var(--text);line-height:1.5;}
.swarmz-console .swz-themes-3{grid-template-columns:repeat(auto-fill,minmax(240px,1fr));}
.swarmz-console .swz-swatches{display:flex;align-items:center;gap:12px;flex-wrap:wrap;}
.swarmz-console .swz-swatch{position:relative;width:32px;height:32px;margin:0;border-radius:50%;cursor:pointer;box-shadow:inset 0 0 0 1px rgba(0,0,0,.12);}
.swarmz-console .swz-swatch input{position:absolute;opacity:0;width:100%;height:100%;margin:0;cursor:pointer;}
.swarmz-console .swz-swatch.swz-on{box-shadow:0 0 0 2px #fff,0 0 0 4px var(--ink);}
.swarmz-console .swz-swatch:focus-within{outline:2px solid var(--acc);outline-offset:4px;}
.swarmz-console .swz-hexwrap{display:inline-flex;align-items:center;gap:8px;margin:0 0 0 6px;font-weight:600;color:var(--ink);}
.swarmz-console .swz-hex{width:120px;font-family:ui-monospace,Menlo,Consolas,monospace;}

@media (max-width:760px){
.swarmz-console .swz-step{flex-wrap:wrap;padding:16px;gap:12px;}
.swarmz-console .swz-step-body{flex:1 1 0;}
.swarmz-console .swz-step-act{flex-basis:100%;padding-left:38px;}
.swarmz-console .swz-builder{grid-template-columns:1fr;}
.swarmz-console .swz-builder-form{border-right:0;border-bottom:1px solid var(--line);}
.swarmz-console .swz-kpi{flex-basis:140px;padding:14px 16px;}
.swarmz-console .swz-dl-row{flex-direction:column;gap:2px;}
.swarmz-console .swz-dl-k{flex:none;}
.swarmz-console .swz-h1{font-size:22px;}
.swarmz-console .swz-form{padding:16px;}
}
</style>';
    }
}
