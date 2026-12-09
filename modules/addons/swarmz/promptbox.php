<?php
/**
 * Swarmz Prompt Box — public endpoint.
 *
 *   GET  ?a=js      → the embeddable widget script (host pastes ONE <script>
 *                     tag on any page: plain HTML, WordPress, any builder).
 *   POST ?a=intent  → stores a visitor's prompt as an intent, returns an
 *                     address carrying an opaque token (?a=go below) that
 *                     leads to the cart.
 *   POST ?a=express → "Frictionless onboarding" (opt-in, off by default):
 *                     creates the WHMCS client + a $0 order from just an
 *                     email + password and returns a redirect straight into
 *                     the builder. See lib/ExpressSignup.php.
 *   POST ?a=login   → (v1.26.0) a returning customer: stores the prompt as an
 *                     intent exactly like a=intent and returns an address
 *                     carrying the token (?a=go below), so the prompt
 *                     survives the login and is routed into a workspace the
 *                     customer owns by the ClientAreaPage hook
 *                     (lib/ExistingCustomer.php).
 *   GET  ?a=go      → where the addresses of a=intent and a=login lead. It
 *                     keeps the token in the visitor's WHMCS session (as the
 *                     ClientAreaPage hook does for ?swzp= on any page) and
 *                     redirects within this WHMCS: with a product to the
 *                     cart; without one, a browser already logged in to the
 *                     client area goes there, everyone else to the login
 *                     page.
 *
 * This file is the ONLY public surface of the prompt-box feature. It boots
 * WHMCS (for DB + SystemURL) but requires no authentication: the stored
 * prompt is inert visitor input — it only ever reaches the Swarmz platform
 * attached to a real provisioned service, through the host's own API key.
 * Abuse is bounded by per-IP rate limiting, a size cap, product allow-listing
 * (swarmz-module products only) and 30-day retention. a=express carries its
 * own, stricter per-IP ceiling (see PromptBox::EXPRESS_RATE_LIMIT_PER_HOUR)
 * since it also creates a WHMCS client and places an order per attempt.
 *
 * @copyright Swarmz Labs Ltd.
 * @license MIT
 */

use WHMCS\Module\Addon\Swarmz\ExpressSignup;
use WHMCS\Module\Addon\Swarmz\PromptBox;

// This script answers only from its installed location
// (modules/addons/swarmz/). A copy of it in any other folder — a backup, or
// a previous version set aside during an update — answers 404.
if (strtolower(basename(__DIR__)) !== 'swarmz' || strtolower(basename(dirname(__DIR__))) !== 'addons'
    || !is_file(__DIR__ . '/../../../init.php')) {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../../../init.php';
require_once __DIR__ . '/lib/PromptBox.php';
require_once __DIR__ . '/lib/ExpressSignup.php';

// Optional cross-module dependency (same as Console.php): the express-signup
// settings live on the provisioning (server) module's Helpers class, since
// that's where every other console-managed setting (theme, checkout flow,
// …) already lives. Absent server module → these read as "off"/"" below.
$swarmzServerLib = __DIR__ . '/../../servers/swarmz/lib';
if (is_file($swarmzServerLib . '/Api.php')) {
    require_once $swarmzServerLib . '/Exceptions.php';
    require_once $swarmzServerLib . '/Api.php';
    require_once $swarmzServerLib . '/Helpers.php';
}

// a=go — the address a=intent and a=login answer with. A browser navigates
// here; it is the one action that touches the WHMCS session: it keeps the
// prompt's token there — exactly what the ClientAreaPage hook does for
// ?swzp= on any client-area page, done here because WHMCS can redirect a
// cart or login link onwards before any page renders — and it looks whether
// the browser is logged in to the client area, to pick the page of this
// WHMCS to redirect to. It is answered before the cross-origin headers
// below, so no other site's script can read it.
if (isset($_GET['a']) && $_GET['a'] === 'go') {
    $goToken = isset($_GET[PromptBox::CART_PARAM]) && is_string($_GET[PromptBox::CART_PARAM])
        ? $_GET[PromptBox::CART_PARAM] : '';
    $goPid = isset($_GET['pid']) && is_string($_GET['pid']) && ctype_digit($_GET['pid']) ? (int) $_GET['pid'] : 0;
    $goLoggedIn = isset($_SESSION['uid']) && (int) $_SESSION['uid'] > 0;
    if (preg_match('/^[a-f0-9]{32}$/', $goToken)) {
        $_SESSION[PromptBox::SESSION_KEY] = $goToken;
        // With a product the prompt belongs to the cart (PromptBox::ridesWithCart).
        if ($goPid > 0) {
            $_SESSION[PromptBox::SESSION_CART_KEY] = $goToken;
        } else {
            unset($_SESSION[PromptBox::SESSION_CART_KEY]);
        }
    }
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('X-Content-Type-Options: nosniff');
    header('Location: ' . PromptBox::continueTarget($goToken, $goLoggedIn, $goPid), true, 302);
    exit;
}

// a=enter — where the widget sends a customer who has just signed up on the
// spot. It marks this browser as known for the new account (the customer set
// its password a moment ago) and goes on to the editor. The two values in the
// address are made by this WHMCS (ExpressSignup::entryUrl), valid for two
// minutes; anything else lands in the client area. No cross-origin headers.
if (isset($_GET['a']) && $_GET['a'] === 'enter') {
    $enterTarget = ExpressSignup::openEntry(
        isset($_GET['t']) && is_string($_GET['t']) ? $_GET['t'] : '',
        isset($_GET['m']) && is_string($_GET['m']) ? $_GET['m'] : ''
    );
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');
    header('Location: ' . ($enterTarget !== '' ? $enterTarget : rtrim(PromptBox::systemUrl(), '/') . '/clientarea.php'), true, 302);
    exit;
}

// a=seen — the cart or checkout page reports that the block with the prompt
// is on screen (the script PromptBox::cartNoticeHtml() prints). It carries
// the code this session was given for that prompt; only then does an order
// take the prompt along. Same-site POST, no cross-origin headers.
if (isset($_GET['a']) && $_GET['a'] === 'seen') {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('X-Content-Type-Options: nosniff');
    $seenOk = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
        && PromptBox::confirmSeen(isset($_POST['n']) && is_string($_POST['n']) ? $_POST['n'] : '');
    http_response_code($seenOk ? 204 : 400);
    exit;
}

$action = isset($_GET['a']) ? (string) $_GET['a'] : 'js';

// The on-the-spot sign-up answers only pages of the store's own websites
// (ExpressSignup::originAllowed): the browser names the page's site in the
// Origin header, and a request from any other site — or one that names none —
// is refused before anything is looked up or created.
$expressOrigin = isset($_SERVER['HTTP_ORIGIN']) && is_string($_SERVER['HTTP_ORIGIN']) ? trim($_SERVER['HTTP_ORIGIN']) : '';
$expressSiteOk = $action === 'express' && $expressOrigin !== ''
    && PromptBox::serverLibCurrent()
    && ExpressSignup::originAllowed($expressOrigin, PromptBox::systemUrl(), \WHMCS\Module\Server\Swarmz\Helpers::expressSites());

// CORS: the widget lives on the HOST'S marketing site (different origin from
// WHMCS). The script and the two "store a prompt" actions neither read
// cookies nor return anything private, so any page may read them. A sign-up
// answer is readable by the allowed site that asked, and by no other; a
// refusal carries nothing and may be read by anyone, so the widget on a site
// that is not listed can send its visitor to the cart.
if ($action === 'express' && $expressSiteOk) {
    header('Access-Control-Allow-Origin: ' . $expressOrigin);
    header('Vary: Origin');
} else {
    header('Access-Control-Allow-Origin: *');
}
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// a=intent (cart) and a=login (returning customer) share everything but the
// redirect they answer with: same body shape {prompt, pid}, same validation,
// per-IP rate limit, size cap, product allow-list and intent storage.
if ($action === 'intent' || $action === 'login') {
    header('Content-Type: application/json');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'error' => 'method_not_allowed']);
        exit;
    }
    $raw = file_get_contents('php://input');
    $body = json_decode(is_string($raw) ? $raw : '', true);
    if (!is_array($body)) {
        $body = [];
    }
    $prompt = isset($body['prompt']) && is_string($body['prompt']) ? $body['prompt'] : '';
    $pid = isset($body['pid']) && is_numeric($body['pid']) ? (int) $body['pid'] : 0;
    $ip = PromptBox::clientIpKey();

    [$ok, $tokenOrError] = PromptBox::createIntent($prompt, $pid, $ip);
    if (!$ok) {
        http_response_code($tokenOrError === 'rate_limited' ? 429 : 422);
        echo json_encode(['ok' => false, 'error' => $tokenOrError]);
        exit;
    }
    echo json_encode([
        'ok'       => true,
        'token'    => $tokenOrError,
        'redirect' => $action === 'login'
            ? PromptBox::continueUrl($tokenOrError)
            : PromptBox::continueUrl($tokenOrError, $pid),
    ], JSON_UNESCAPED_SLASHES);
    exit;
}

if ($action === 'express') {
    header('Content-Type: application/json');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'error' => 'method_not_allowed']);
        exit;
    }
    if (!$expressSiteOk) {
        $refusedSite = ExpressSignup::siteOf($expressOrigin);
        if ($refusedSite !== null) {
            PromptBox::noteRefusedSite($refusedSite[1]);
        }
        http_response_code(ExpressSignup::HTTP_STATUS['site_not_allowed']);
        echo json_encode(['ok' => false, 'error' => 'site_not_allowed']);
        exit;
    }
    // Give the AddClient → AddOrder → AcceptOrder → platform-sso chain room to
    // finish in one request: a mid-chain max_execution_time cutoff is the one
    // way a signup can still strand a Pending order (no shutdown hook runs).
    // Best-effort — hosts that disable set_time_limit simply keep their default.
    if (function_exists('set_time_limit')) { @set_time_limit(120); }

    $raw = file_get_contents('php://input');
    $body = json_decode(is_string($raw) ? $raw : '', true);
    if (!is_array($body)) {
        $body = [];
    }
    // IP comes from the connection, never from the body itself.
    $body['ip'] = PromptBox::clientIpKey();

    $result = ExpressSignup::run($body);
    if (empty($result['ok'])) {
        $error = isset($result['error']) && is_string($result['error']) ? $result['error'] : 'signup_failed';
        http_response_code(ExpressSignup::HTTP_STATUS[$error] ?? 422);
        echo json_encode(['ok' => false, 'error' => $error]);
        exit;
    }
    echo json_encode(['ok' => true, 'redirect' => $result['redirect']], JSON_UNESCAPED_SLASHES);
    exit;
}

// ---------------------------------------------------------------------------
// a=js — the widget. Per-page options are data-* attributes on the embedding
// <script> tag, but the response ALSO bakes in two console settings resolved
// at request time (Frictionless onboarding on/off + Terms URL). Those must
// take effect the moment a host flips the toggle, so this response is NOT
// cacheable — a stale copy behind Cloudflare/LiteSpeed/the browser is exactly
// what makes an enabled toggle appear to do nothing. The script is small and
// dependency-free, so serving it fresh per load is cheap; correctness of the
// signup mode beats caching a few KB.
// ---------------------------------------------------------------------------
header('Content-Type: application/javascript; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$endpoint = rtrim(PromptBox::systemUrl(), '/') . '/modules/addons/swarmz/promptbox.php?a=intent';
$endpointJson = json_encode($endpoint, JSON_UNESCAPED_SLASHES);

// Frictionless onboarding (v1.21.0): EXPRESS/TOS_URL are baked into the
// served JS at request time from the two console settings, so flipping the
// toggle takes effect the next time this response is generated — up to the
// Cache-Control max-age below on already-cached pages. When EXPRESS is
// false the widget behaves exactly as it always has (see EXPRESS branches
// in the script body).
$expressEnabled = class_exists('\\WHMCS\\Module\\Server\\Swarmz\\Helpers')
    && \WHMCS\Module\Server\Swarmz\Helpers::expressSignupEnabled();
// WHMCS's own "Allow Client Registration" switch applies to this flow too.
$expressEnabled = $expressEnabled && ExpressSignup::clientRegistrationAllowed();
// A page of a website that is not on the store's list gets the box without
// the sign-up step (its visitors go through the cart), and the console names
// that website so the store can add it. The page is known from the address
// the browser says it loads this script for; without one the box is served
// as usual and the sign-up endpoint itself decides.
if ($expressEnabled && !PromptBox::serverLibCurrent()) {
    // The two module folders are not of the same version: no sign-up step.
    $expressEnabled = false;
}
if ($expressEnabled && isset($_SERVER['HTTP_REFERER']) && is_string($_SERVER['HTTP_REFERER'])) {
    $embedSite = ExpressSignup::siteOf($_SERVER['HTTP_REFERER']);
    if ($embedSite !== null) {
        $embedOrigin = $embedSite[0] . '://' . $embedSite[1]
            . ($embedSite[2] === ($embedSite[0] === 'https' ? 443 : 80) ? '' : ':' . $embedSite[2]);
        if (!ExpressSignup::originAllowed($embedOrigin, PromptBox::systemUrl(), \WHMCS\Module\Server\Swarmz\Helpers::expressSites())) {
            $expressEnabled = false;
            PromptBox::noteRefusedSite($embedSite[1]);
        }
    }
}
$expressJson = $expressEnabled ? 'true' : 'false';
// The products the on-the-spot signup can complete (free ones). Any other
// plan goes straight to the cart; the endpoint enforces the same rule.
$expressPidsJson = json_encode($expressEnabled ? array_values(ExpressSignup::expressProductIds()) : []);
$tosUrl = class_exists('\\WHMCS\\Module\\Server\\Swarmz\\Helpers')
    ? \WHMCS\Module\Server\Swarmz\Helpers::expressTosUrl()
    : '';
$tosUrlJson = json_encode($tosUrl, JSON_UNESCAPED_SLASHES);
$expressEndpoint = rtrim(PromptBox::systemUrl(), '/') . '/modules/addons/swarmz/promptbox.php?a=express';
$expressEndpointJson = json_encode($expressEndpoint, JSON_UNESCAPED_SLASHES);
// WHMCS 8's client login route; works whether or not pretty URLs are on.
$loginUrl = rtrim(PromptBox::systemUrl(), '/') . '/index.php?rp=/login';
$loginUrlJson = json_encode($loginUrl, JSON_UNESCAPED_SLASHES);
// v1.26.0: the returning-customer endpoint — stores the typed prompt and
// answers with a login URL that carries it (see a=login above).
$loginEndpoint = rtrim(PromptBox::systemUrl(), '/') . '/modules/addons/swarmz/promptbox.php?a=login';
$loginEndpointJson = json_encode($loginEndpoint, JSON_UNESCAPED_SLASHES);
// Minimum password length (console setting), mirrored into the widget for
// instant client-side feedback. The server (ExpressSignup) stays authoritative.
$minPassword = class_exists('\\WHMCS\\Module\\Server\\Swarmz\\Helpers')
    ? \WHMCS\Module\Server\Swarmz\Helpers::expressMinPassword()
    : 8;
$minPasswordJson = (int) $minPassword;

echo <<<JS
/*! Prompt Box widget (self-contained, dependency-free).
 *
 * Embed:
 *   <script src="https://YOUR-WHMCS/modules/addons/swarmz/promptbox.php?a=js"
 *           data-pid="12"
 *           data-button="Start building"
 *           data-placeholder="Describe the app you want to build…"
 *           data-theme="auto"           (auto | light | dark)
 *           data-accent="#4f46e5"
 *           data-plans='[{"pid":12,"label":"Starter","price":"$9/mo"}]'
 *           async></script>
 *
 * With data-plans the visitor picks a plan inline; with only data-pid the
 * widget submits straight into that product. Renders where the tag sits, or
 * into the element matching data-target (a CSS selector) when given.
 *
 * FRICTIONLESS ONBOARDING (host turns it on in Reseller Console → Prompt Box):
 * submitting the prompt opens a sign-up POPUP (email + password) and the
 * visitor lands straight in the builder. When it is OFF, submitting goes to the
 * classic cart flow, unchanged. The popup only ever sets up a FREE product;
 * for a plan with a price the widget goes to the cart, exactly as with the
 * switch off (submit() answers {ok:false, error:"checkout_required"} there),
 * and shows the "Already have an account? Log in" link under the box.
 *
 * CUSTOMISE EVERYTHING — three ways, most-to-least turnkey:
 *  1. data-* copy: data-express-title, data-express-subtitle, data-email-label,
 *     data-email-placeholder, data-password-label, data-password-placeholder,
 *     data-express-button, data-login-text, data-terms-text.
 *  2. CSS custom properties (inherit through the shadow root — set them on the
 *     host element or an ancestor and they apply): --spb-accent, --spb-bg,
 *     --spb-fg, --spb-muted, --spb-border, --spb-input-bg, --spb-radius,
 *     --spb-font, --spb-modal-bg, --spb-overlay, --spb-btn-fg. Every element
 *     also carries a stable class (spb, spb-field, spb-go, spb-modal,
 *     spb-modal-card, spb-input, spb-label, spb-submit, spb-login-link,
 *     spb-close, spb-overlay …) you can target from your own stylesheet.
 *  3. Headless (data-express-mode="headless"): the widget renders the prompt
 *     box but NO built-in popup — build your own sign-up UI and drive it via
 *     window.SwarmzPromptBox:
 *        SwarmzPromptBox.submit({prompt,email,password,tos}) -> Promise<{ok,redirect?,error?}>
 *        SwarmzPromptBox.login({prompt,pid})  -> Promise<{ok,redirect?,error?}>
 *            // RETURNING CUSTOMERS keep their prompt: stores the prompt and
 *            // resolves with an address that carries it and leads to the
 *            // WHMCS login page — send the browser there
 *            // (window.location.href = redirect). After login
 *            // the customer confirms on a small page and the prompt builds
 *            // in a workspace they already own (or a new one, per the host's
 *            // console settings). With an empty prompt it resolves with the plain
 *            // login URL. pid defaults to the widget's product.
 *        SwarmzPromptBox.on("prompt", fn)  // fn({prompt,pid}) when a prompt is submitted
 *        SwarmzPromptBox.on("result", fn)  // fn({ok,redirect?,error?}) after submit()
 *     The script's host element also dispatches CustomEvents "swarmz:prompt"
 *     and "swarmz:express-result" with the same detail payloads.
 *
 * The built-in popup's "Already have an account? Log in" link and its
 * "Log in" button (shown when the email already has an account) use the
 * same login() call, so a returning customer's typed prompt is never lost.
 */
(function () {
  "use strict";
  var script = document.currentScript;
  if (!script) return;
  var ENDPOINT = {$endpointJson};
  var EXPRESS = {$expressJson};
  var EXPRESS_PIDS = {$expressPidsJson};
  var EXPRESS_ENDPOINT = {$expressEndpointJson};
  var TOS_URL = {$tosUrlJson};
  var LOGIN_URL = {$loginUrlJson};
  var LOGIN_ENDPOINT = {$loginEndpointJson};
  var MIN_PASSWORD = {$minPasswordJson};

  function attr(name, dflt) { var v = script.getAttribute(name); return (v === null || v === "") ? dflt : v; }

  var cfg = {
    pid: parseInt(attr("data-pid", "0"), 10) || 0,
    button: attr("data-button", "Start building"),
    placeholder: attr("data-placeholder", "Describe the app you want to build\\u2026"),
    theme: attr("data-theme", "auto").toLowerCase(),
    accent: attr("data-accent", "#4f46e5"),
    target: attr("data-target", ""),
    mode: attr("data-express-mode", "modal").toLowerCase(),
    expressTitle: attr("data-express-title", "Create your account"),
    expressSubtitle: attr("data-express-subtitle", "One step and your app starts building."),
    emailLabel: attr("data-email-label", "Email address"),
    emailPlaceholder: attr("data-email-placeholder", "you@example.com"),
    passwordLabel: attr("data-password-label", "Password"),
    passwordPlaceholder: attr("data-password-placeholder", "At least " + MIN_PASSWORD + " characters"),
    expressButton: attr("data-express-button", "Create account & start building"),
    loginText: attr("data-login-text", "Already have an account? Log in"),
    termsText: attr("data-terms-text", "I agree to the terms"),
    maxLen: 10000,
    plans: []
  };
  try {
    var plansRaw = script.getAttribute("data-plans");
    if (plansRaw) {
      var parsed = JSON.parse(plansRaw);
      if (Array.isArray(parsed)) {
        cfg.plans = parsed.filter(function (p) { return p && typeof p === "object" && parseInt(p.pid, 10) > 0; });
      }
    }
  } catch (e) { /* bad data-plans JSON → single-product mode */ }
  if (!cfg.pid && cfg.plans.length) cfg.pid = parseInt(cfg.plans[0].pid, 10);
  if (!cfg.pid) return; // nothing to order into — refuse quietly
  var headless = EXPRESS && cfg.mode === "headless";

  function mountHost() {
    if (cfg.target) { var t = document.querySelector(cfg.target); if (t) return t; }
    var host = document.createElement("div");
    script.parentNode.insertBefore(host, script.nextSibling);
    return host;
  }

  function darkPreferred() {
    if (cfg.theme === "dark") return true;
    if (cfg.theme === "light") return false;
    return window.matchMedia && window.matchMedia("(prefers-color-scheme: dark)").matches;
  }

  // ---- window.SwarmzPromptBox: the programmatic API (always available, and
  // the ONLY interface in headless mode). Events fan out to on() subscribers
  // AND as CustomEvents on the script's host element. ----
  var listeners = { prompt: [], result: [] };
  function emit(name, detail) {
    (listeners[name] || []).forEach(function (fn) { try { fn(detail); } catch (e) {} });
    try { script.dispatchEvent(new CustomEvent("swarmz:" + (name === "result" ? "express-result" : name), { bubbles: true, detail: detail })); } catch (e) {}
  }
  function apiSubmit(data) {
    data = data || {};
    return new Promise(function (resolve) {
      var xhr = new XMLHttpRequest();
      xhr.open("POST", EXPRESS_ENDPOINT, true);
      xhr.setRequestHeader("Content-Type", "application/json");
      function done(res) { emit("result", res); resolve(res); }
      xhr.onload = function () {
        var body = null;
        try { body = JSON.parse(xhr.responseText); } catch (e) {}
        if (xhr.status >= 200 && xhr.status < 300 && body && body.ok && body.redirect) {
          done({ ok: true, redirect: body.redirect });
        } else {
          done({ ok: false, error: (body && body.error) || "request_failed" });
        }
      };
      xhr.onerror = function () { done({ ok: false, error: "network_error" }); };
      xhr.send(JSON.stringify({
        prompt: data.prompt, pid: parseInt(data.pid, 10) || cfg.pid,
        email: data.email, password: data.password, tos: !!data.tos
      }));
    });
  }
  // Returning customer: store the prompt and resolve with the login URL that
  // carries it. An empty prompt (or any failure) resolves with the plain
  // login URL — the customer can always sign in, prompt or not.
  function apiLogin(data) {
    data = data || {};
    var prompt = (typeof data.prompt === "string" ? data.prompt : "").trim();
    return new Promise(function (resolve) {
      if (!prompt) { resolve({ ok: true, redirect: LOGIN_URL }); return; }
      var xhr = new XMLHttpRequest();
      xhr.open("POST", LOGIN_ENDPOINT, true);
      xhr.setRequestHeader("Content-Type", "application/json");
      xhr.onload = function () {
        var body = null;
        try { body = JSON.parse(xhr.responseText); } catch (e) {}
        if (xhr.status >= 200 && xhr.status < 300 && body && body.ok && body.redirect) resolve({ ok: true, redirect: body.redirect });
        else resolve({ ok: false, error: (body && body.error) || "request_failed", redirect: LOGIN_URL });
      };
      xhr.onerror = function () { resolve({ ok: false, error: "network_error", redirect: LOGIN_URL }); };
      xhr.send(JSON.stringify({ prompt: prompt, pid: parseInt(data.pid, 10) || cfg.pid }));
    });
  }
  window.SwarmzPromptBox = window.SwarmzPromptBox || {
    submit: apiSubmit,
    login: apiLogin,
    on: function (evt, cb) { if (listeners[evt] && typeof cb === "function") listeners[evt].push(cb); return this; },
    open: function () {} // replaced with the real opener below when a modal exists
  };

  function boot() {
    var host = mountHost();
    var root = host.attachShadow ? host.attachShadow({ mode: "open" }) : host;
    var dark = darkPreferred();

    // Concrete defaults resolved from theme + accent. Exposed as CSS custom
    // properties on :host so a host page can override any of them (custom
    // properties inherit across the shadow boundary).
    var d = {
      bg: dark ? "#101014" : "#ffffff",
      fg: dark ? "#f4f4f6" : "#16161a",
      muted: dark ? "rgba(244,244,246,.55)" : "rgba(22,22,26,.55)",
      border: dark ? "rgba(255,255,255,.12)" : "rgba(22,22,26,.12)",
      inputbg: dark ? "rgba(255,255,255,.05)" : "rgba(22,22,26,.03)",
      chip: dark ? "rgba(255,255,255,.06)" : "rgba(22,22,26,.05)",
      modalbg: dark ? "#17171c" : "#ffffff",
      overlay: "rgba(8,8,12,.62)",
      shadow: dark ? ".45" : ".08"
    };

    var style = document.createElement("style");
    style.textContent =
      ":host{all:initial;" +
        "--spb-accent:" + cfg.accent + ";--spb-bg:" + d.bg + ";--spb-fg:" + d.fg + ";--spb-muted:" + d.muted + ";" +
        "--spb-border:" + d.border + ";--spb-input-bg:" + d.inputbg + ";--spb-chip:" + d.chip + ";" +
        "--spb-modal-bg:" + d.modalbg + ";--spb-overlay:" + d.overlay + ";--spb-btn-fg:#ffffff;" +
        "--spb-radius:14px;--spb-font:ui-sans-serif,system-ui,-apple-system,'Segoe UI',Roboto,Helvetica,Arial,sans-serif}" +
      ".spb{box-sizing:border-box;font-family:var(--spb-font);background:var(--spb-bg);color:var(--spb-fg);" +
        "border:1px solid var(--spb-border);border-radius:16px;padding:18px;max-width:640px;box-shadow:0 8px 30px rgba(0,0,0," + d.shadow + ")}" +
      ".spb *{box-sizing:border-box;font-family:inherit}" +
      ".spb-field{display:block;width:100%;min-height:96px;resize:vertical;border:1px solid var(--spb-border);" +
        "border-radius:12px;background:var(--spb-input-bg);color:var(--spb-fg);padding:12px 14px;font-size:15px;line-height:1.5;outline:none}" +
      ".spb-field:focus{border-color:var(--spb-accent);box-shadow:0 0 0 3px color-mix(in srgb,var(--spb-accent) 22%,transparent)}" +
      ".spb-field::placeholder{color:var(--spb-muted)}" +
      ".spb-row{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-top:12px;flex-wrap:wrap}" +
      ".spb-plans{display:flex;gap:8px;flex-wrap:wrap}" +
      ".spb-plan{cursor:pointer;border:1px solid var(--spb-border);background:var(--spb-chip);color:var(--spb-fg);" +
        "border-radius:999px;padding:7px 14px;font-size:13px;line-height:1;display:inline-flex;gap:6px;align-items:center;user-select:none}" +
      ".spb-plan small{color:var(--spb-muted);font-size:12px}" +
      ".spb-plan.on{border-color:var(--spb-accent);box-shadow:0 0 0 2px color-mix(in srgb,var(--spb-accent) 22%,transparent)}" +
      ".spb-go{cursor:pointer;border:0;border-radius:12px;background:var(--spb-accent);color:var(--spb-btn-fg);font-size:15px;font-weight:600;" +
        "padding:12px 22px;display:inline-flex;align-items:center;gap:8px;margin-left:auto;transition:filter .15s}" +
      ".spb-go:hover{filter:brightness(1.08)}" +
      ".spb-go:disabled{opacity:.6;cursor:default}" +
      ".spb-err{display:none;margin-top:10px;font-size:13px;color:#e5484d}" +
      ".spb-err a{color:inherit;font-weight:600}" +
      ".spb-spin{width:14px;height:14px;border:2px solid rgba(255,255,255,.4);border-top-color:#fff;border-radius:50%;animation:spbspin .7s linear infinite}" +
      "@keyframes spbspin{to{transform:rotate(360deg)}}" +
      // ---- popup ----
      ".spb-overlay{position:fixed;inset:0;z-index:2147483000;display:flex;align-items:center;justify-content:center;padding:20px;" +
        "background:var(--spb-overlay);font-family:var(--spb-font);opacity:0;transition:opacity .18s ease}" +
      ".spb-overlay.on{opacity:1}" +
      ".spb-modal{box-sizing:border-box;width:100%;max-width:420px;background:var(--spb-modal-bg);color:var(--spb-fg);" +
        "border:1px solid var(--spb-border);border-radius:var(--spb-radius);padding:24px;position:relative;" +
        "box-shadow:0 24px 70px rgba(0,0,0,.5);transform:translateY(8px) scale(.98);transition:transform .18s ease}" +
      ".spb-overlay.on .spb-modal{transform:none}" +
      ".spb-modal *{box-sizing:border-box;font-family:inherit}" +
      ".spb-close{position:absolute;top:12px;right:12px;width:30px;height:30px;border:0;border-radius:8px;cursor:pointer;" +
        "background:transparent;color:var(--spb-muted);font-size:20px;line-height:1;display:flex;align-items:center;justify-content:center}" +
      ".spb-close:hover{background:var(--spb-chip);color:var(--spb-fg)}" +
      ".spb-title{margin:0 30px 4px 0;font-size:19px;font-weight:700;letter-spacing:-.01em}" +
      ".spb-sub{margin:0 0 4px;font-size:13.5px;color:var(--spb-muted);line-height:1.45}" +
      ".spb-context{margin:10px 0 16px;font-size:12.5px;color:var(--spb-muted);background:var(--spb-input-bg);border:1px solid var(--spb-border);" +
        "border-radius:10px;padding:9px 12px;line-height:1.4;max-height:64px;overflow:auto;word-break:break-word}" +
      ".spb-context b{color:var(--spb-fg);font-weight:600}" +
      ".spb-field-group{display:flex;flex-direction:column;gap:5px;margin-bottom:12px}" +
      ".spb-label{font-size:12.5px;font-weight:600;color:var(--spb-fg)}" +
      ".spb-input{display:block;width:100%;border:1px solid var(--spb-border);border-radius:10px;background:var(--spb-input-bg);" +
        "color:var(--spb-fg);padding:11px 13px;font-size:15px;line-height:1.4;outline:none;transition:border-color .12s,box-shadow .12s}" +
      ".spb-input:focus{border-color:var(--spb-accent);box-shadow:0 0 0 3px color-mix(in srgb,var(--spb-accent) 22%,transparent)}" +
      ".spb-input::placeholder{color:var(--spb-muted)}" +
      ".spb-tos{display:flex;align-items:flex-start;gap:8px;font-size:12.5px;line-height:1.4;color:var(--spb-muted);cursor:pointer;margin-bottom:14px}" +
      ".spb-tos input{margin-top:2px}" +
      ".spb-tos a{color:var(--spb-accent)}" +
      ".spb-submit{width:100%;justify-content:center;margin-left:0}" +
      ".spb-modal-err{display:none;margin:0 0 12px;font-size:13px;color:#e5484d;line-height:1.4}" +
      ".spb-modal-err a{color:inherit;font-weight:600;cursor:pointer}" +
      ".spb-foot{margin-top:14px;text-align:center;font-size:12.5px}" +
      ".spb-login-link{color:var(--spb-muted);text-decoration:underline;cursor:pointer}" +
      ".spb-under{margin-top:10px;font-size:14px}" +
      ".spb-checkout-link{display:block;margin-top:8px;color:var(--spb-muted);text-decoration:underline;cursor:pointer;font-size:12px}" +
      "@media(max-width:480px){.spb{padding:14px}.spb-go{width:100%;justify-content:center}.spb-modal{padding:20px}}";

    var wrap = document.createElement("div");
    wrap.className = "spb";

    var field = document.createElement("textarea");
    field.className = "spb-field";
    field.placeholder = cfg.placeholder;
    field.maxLength = cfg.maxLen;
    field.rows = 3;

    var row = document.createElement("div");
    row.className = "spb-row";

    var selectedPid = cfg.pid;
    if (cfg.plans.length > 1) {
      var plansBox = document.createElement("div");
      plansBox.className = "spb-plans";
      cfg.plans.forEach(function (p, i) {
        var chip = document.createElement("span");
        chip.className = "spb-plan" + (i === 0 ? " on" : "");
        chip.setAttribute("role", "radio");
        chip.setAttribute("tabindex", "0");
        chip.textContent = String(p.label || ("Plan " + p.pid));
        if (p.price) { var pr = document.createElement("small"); pr.textContent = String(p.price); chip.appendChild(pr); }
        function pick() {
          selectedPid = parseInt(p.pid, 10);
          Array.prototype.forEach.call(plansBox.children, function (el) { el.className = "spb-plan"; });
          chip.className = "spb-plan on";
          syncUnder();
        }
        chip.addEventListener("click", pick);
        chip.addEventListener("keydown", function (ev) { if (ev.key === "Enter" || ev.key === " ") { ev.preventDefault(); pick(); } });
        plansBox.appendChild(chip);
      });
      row.appendChild(plansBox);
    }

    var go = document.createElement("button");
    go.type = "button";
    go.className = "spb-go";
    var goLabel = document.createElement("span");
    goLabel.textContent = cfg.button;
    var goArrow = document.createElement("span");
    goArrow.textContent = "\\u2192";
    go.appendChild(goLabel);
    go.appendChild(goArrow);
    row.appendChild(go);

    var err = document.createElement("div");
    err.className = "spb-err";

    function fail(msg) {
      err.textContent = msg; err.style.display = "block";
      go.disabled = false; goArrow.className = ""; goArrow.textContent = "\\u2192";
    }
    function goBusy(busy) {
      go.disabled = busy;
      if (busy) { goArrow.textContent = ""; goArrow.className = "spb-spin"; }
      else { goArrow.className = ""; goArrow.textContent = "\\u2192"; }
    }

    function submitClassic() {
      var prompt = field.value.trim();
      if (!prompt) { field.focus(); return; }
      if (go.disabled) return;
      err.style.display = "none"; goBusy(true);
      var xhr = new XMLHttpRequest();
      xhr.open("POST", ENDPOINT, true);
      xhr.setRequestHeader("Content-Type", "application/json");
      xhr.onload = function () {
        var body = null;
        try { body = JSON.parse(xhr.responseText); } catch (e) {}
        if (xhr.status >= 200 && xhr.status < 300 && body && body.ok && body.redirect) { window.location.href = body.redirect; return; }
        if (body && body.error === "rate_limited") fail("Too many attempts right now \\u2014 please try again in a few minutes.");
        else fail("Something went wrong \\u2014 please try again.");
      };
      xhr.onerror = function () { fail("Could not reach the order system \\u2014 please try again."); };
      xhr.send(JSON.stringify({ prompt: prompt, pid: selectedPid }));
    }

    // ---- Built-in sign-up popup (EXPRESS on, not headless) ----
    var openModal = null;
    if (EXPRESS && !headless) {
      var overlay = document.createElement("div");
      overlay.className = "spb-overlay";
      var modal = document.createElement("div");
      modal.className = "spb-modal";
      modal.setAttribute("role", "dialog");
      modal.setAttribute("aria-modal", "true");
      overlay.appendChild(modal);

      var closeBtn = document.createElement("button");
      closeBtn.type = "button"; closeBtn.className = "spb-close";
      closeBtn.setAttribute("aria-label", "Close"); closeBtn.textContent = "\\u00d7";
      modal.appendChild(closeBtn);

      var title = document.createElement("h2");
      title.className = "spb-title"; title.textContent = cfg.expressTitle;
      title.id = "spb-title-" + Math.round(Math.random() * 1e9).toString(36);
      modal.setAttribute("aria-labelledby", title.id);
      modal.appendChild(title);
      var sub = document.createElement("p");
      sub.className = "spb-sub"; sub.textContent = cfg.expressSubtitle;
      modal.appendChild(sub);

      var context = document.createElement("div");
      context.className = "spb-context";
      modal.appendChild(context);

      var mErr = document.createElement("div");
      mErr.className = "spb-modal-err";
      modal.appendChild(mErr);

      function fieldGroup(labelText, input) {
        var g = document.createElement("div"); g.className = "spb-field-group";
        var lab = document.createElement("label"); lab.className = "spb-label"; lab.textContent = labelText;
        var id = "spb-" + Math.round(Math.random() * 1e9).toString(36);
        input.id = id; lab.setAttribute("for", id);
        g.appendChild(lab); g.appendChild(input);
        return g;
      }

      var emailField = document.createElement("input");
      emailField.type = "email"; emailField.className = "spb-input";
      emailField.placeholder = cfg.emailPlaceholder; emailField.autocomplete = "email";
      modal.appendChild(fieldGroup(cfg.emailLabel, emailField));

      var passField = document.createElement("input");
      passField.type = "password"; passField.className = "spb-input";
      passField.placeholder = cfg.passwordPlaceholder; passField.autocomplete = "new-password";
      passField.setAttribute("minlength", String(MIN_PASSWORD));
      modal.appendChild(fieldGroup(cfg.passwordLabel, passField));

      var tosCheckbox = null;
      if (TOS_URL) {
        var tosRow = document.createElement("label"); tosRow.className = "spb-tos";
        tosCheckbox = document.createElement("input"); tosCheckbox.type = "checkbox";
        var tosText = document.createElement("span");
        tosText.appendChild(document.createTextNode(cfg.termsText + " "));
        var tosLink = document.createElement("a");
        tosLink.href = TOS_URL; tosLink.target = "_blank"; tosLink.rel = "noopener"; tosLink.textContent = "\\u2197";
        tosText.appendChild(tosLink);
        tosRow.appendChild(tosCheckbox); tosRow.appendChild(tosText);
        modal.appendChild(tosRow);
      }

      var submitBtn = document.createElement("button");
      submitBtn.type = "button"; submitBtn.className = "spb-go spb-submit";
      var submitLabel = document.createElement("span"); submitLabel.textContent = cfg.expressButton;
      submitBtn.appendChild(submitLabel);
      modal.appendChild(submitBtn);

      var foot = document.createElement("div"); foot.className = "spb-foot";
      var loginLink = document.createElement("a");
      loginLink.href = LOGIN_URL; loginLink.className = "spb-login-link"; loginLink.textContent = cfg.loginText;
      foot.appendChild(loginLink);
      // Returning customer → sign in WITH the typed prompt (a=login); the
      // prompt is routed into their own workspace after login. An empty
      // prompt goes to the plain login page, as before.
      var loginBusy = false;
      function goLogin() {
        if (loginBusy) return;
        loginBusy = true;
        var p = field.value.trim();
        if (loginMode) { submitBtn.disabled = true; submitLabel.textContent = "Taking you to sign in\\u2026"; }
        apiLogin({ prompt: p, pid: selectedPid }).then(function (res) {
          window.location.href = (res && res.redirect) ? res.redirect : LOGIN_URL;
        });
      }
      loginLink.addEventListener("click", function (ev) { ev.preventDefault(); goLogin(); });
      var checkoutLink = document.createElement("a");
      checkoutLink.href = "#"; checkoutLink.className = "spb-checkout-link"; checkoutLink.textContent = "Prefer the regular checkout?";
      foot.appendChild(checkoutLink);
      modal.appendChild(foot);

      var lastFocus = null;
      // Bumped on every close and every new submit. An in-flight express
      // response captured its generation at send time and must NOT navigate
      // (or mutate the modal) if the visitor has since dismissed it or started
      // over — otherwise a slow signup response hijacks a page the visitor
      // already moved on from, and "checkout instead" (which closes first)
      // can't be raced by the express reply.
      var gen = 0;
      var removeTimer = null;
      function focusables() { return modal.querySelectorAll("button, input, a[href]"); }
      function trap(ev) {
        if (ev.key === "Escape") { ev.preventDefault(); closeModal(); return; }
        if (ev.key !== "Tab") return;
        var f = focusables(); if (!f.length) return;
        var first = f[0], last = f[f.length - 1];
        if (ev.shiftKey && root.activeElement === first) { ev.preventDefault(); last.focus(); }
        else if (!ev.shiftKey && root.activeElement === last) { ev.preventDefault(); first.focus(); }
      }
      var loginMode = false;
      function submitReset() { submitBtn.disabled = false; submitLabel.textContent = loginMode ? "Log in" : cfg.expressButton; }
      function mErrText(msg) { mErr.textContent = msg; mErr.style.display = "block"; submitReset(); }
      function mErrLink(prefix, linkText, href, onClick) {
        mErr.textContent = ""; mErr.appendChild(document.createTextNode(prefix + " "));
        var a = document.createElement("a"); a.href = href || "#"; a.textContent = linkText;
        if (onClick) a.addEventListener("click", function (ev) { ev.preventDefault(); onClick(); });
        mErr.appendChild(a); mErr.appendChild(document.createTextNode("."));
        mErr.style.display = "block"; submitReset();
      }
      function loginState(email) {
        loginMode = true;
        title.textContent = "Welcome back";
        sub.textContent = "You already have an account \\u2014 sign in to keep building.";
        mErr.style.display = "none";
        var g = passField.parentNode; if (g) g.style.display = "none";
        if (tosCheckbox && tosCheckbox.parentNode) tosCheckbox.parentNode.style.display = "none";
        emailField.value = email || emailField.value; emailField.readOnly = true;
        submitBtn.disabled = false; submitLabel.textContent = "Log in";
        loginLink.style.display = "none";
      }

      closeModal = function () {
        gen++; // invalidate any in-flight express response
        overlay.classList.remove("on");
        document.removeEventListener("keydown", trap, true);
        if (removeTimer) { clearTimeout(removeTimer); }
        removeTimer = setTimeout(function () {
          removeTimer = null;
          if (overlay.parentNode) overlay.parentNode.removeChild(overlay);
        }, 200);
        try { document.documentElement.style.overflow = ""; } catch (e) {}
        if (lastFocus && lastFocus.focus) { try { lastFocus.focus(); } catch (e) {} }
      };

      function submitExpress() {
        if (loginMode) { goLogin(); return; }
        var email = emailField.value.trim();
        var password = passField.value;
        if (!email) { emailField.focus(); return; }
        if (!password || password.length < MIN_PASSWORD) { mErrText("Please use a password of at least " + MIN_PASSWORD + " characters."); passField.focus(); return; }
        if (TOS_URL && (!tosCheckbox || !tosCheckbox.checked)) { mErrText("Please agree to the terms to continue."); return; }
        if (submitBtn.disabled) return;
        mErr.style.display = "none"; submitBtn.disabled = true; submitLabel.textContent = "Creating your account\\u2026";
        var myGen = ++gen;
        emit("prompt", { prompt: field.value.trim(), pid: selectedPid });
        apiSubmit({ prompt: field.value.trim(), pid: selectedPid, email: email, password: password, tos: !!(tosCheckbox && tosCheckbox.checked) })
          .then(function (res) {
            if (myGen !== gen) return; // dismissed / superseded while in flight — don't hijack
            if (res.ok && res.redirect) { window.location.href = res.redirect; return; }
            if (res.error === "account_exists") loginState(email);
            else if (res.error === "rate_limited") mErrText("Too many attempts right now \\u2014 please try again in a few minutes.");
            else if (res.error === "invalid_email") mErrText("That email doesn't look right \\u2014 please check it.");
            else if (res.error === "weak_password") mErrText("Please use a password of at least " + MIN_PASSWORD + " characters.");
            else if (res.error === "tos_required") mErrText("Please agree to the terms to continue.");
            else if (res.error === "checkout_required" || res.error === "site_not_allowed") { closeModal(); submitClassic(); }
            else if (res.error === "network_error") mErrLink("Couldn't reach the sign-up service \\u2014 try again, or", "checkout instead", "#", function () { closeModal(); submitClassic(); });
            else mErrLink("Something went wrong \\u2014 try again, or", "checkout instead", "#", function () { closeModal(); submitClassic(); });
          });
      }

      submitBtn.addEventListener("click", submitExpress);
      emailField.addEventListener("keydown", function (ev) { if (ev.key === "Enter") { ev.preventDefault(); submitExpress(); } });
      passField.addEventListener("keydown", function (ev) { if (ev.key === "Enter") { ev.preventDefault(); submitExpress(); } });
      closeBtn.addEventListener("click", closeModal);
      overlay.addEventListener("click", function (ev) { if (ev.target === overlay) closeModal(); });
      checkoutLink.addEventListener("click", function (ev) { ev.preventDefault(); closeModal(); submitClassic(); });

      openModal = function (promptText) {
        gen++; // a fresh open supersedes any dismissed in-flight response
        if (removeTimer) { clearTimeout(removeTimer); removeTimer = null; } // cancel a pending detach so a quick close→reopen can't strip the reopened modal
        var ctxPrompt = (promptText || "").trim();
        context.textContent = "";
        var lab = document.createElement("b"); lab.textContent = "Building: ";
        context.appendChild(lab);
        context.appendChild(document.createTextNode(ctxPrompt || "your app"));
        lastFocus = root.activeElement;
        if (!overlay.parentNode) root.appendChild(overlay);
        try { document.documentElement.style.overflow = "hidden"; } catch (e) {}
        document.removeEventListener("keydown", trap, true); // never stack duplicate traps
        document.addEventListener("keydown", trap, true);
        requestAnimationFrame(function () { overlay.classList.add("on"); emailField.focus(); });
      };
      // First non-headless widget on the page owns the programmatic .open(),
      // matching the first-wins singleton for .submit()/.on(). A page with
      // several widgets should drive extras via their own DOM, not this API.
      if (typeof window.SwarmzPromptBox.open !== "function" || !window.SwarmzPromptBox._hasModal) {
        window.SwarmzPromptBox.open = openModal;
        window.SwarmzPromptBox._hasModal = true;
      }
    }

    // Returning customers: with on-the-spot sign-up on, a plan that goes
    // through the cart has no popup, so its "log in" link (same text, same
    // a=login flow that keeps the prompt) sits under the box instead.
    var under = null;
    function syncUnder() {
      if (under) under.style.display = EXPRESS_PIDS.indexOf(selectedPid) === -1 ? "block" : "none";
    }
    if (EXPRESS && !headless) {
      under = document.createElement("div");
      under.className = "spb-under";
      var underLink = document.createElement("a");
      underLink.href = LOGIN_URL; underLink.className = "spb-login-link"; underLink.textContent = cfg.loginText;
      var underBusy = false;
      underLink.addEventListener("click", function (ev) {
        ev.preventDefault();
        if (underBusy) return;
        underBusy = true;
        apiLogin({ prompt: field.value.trim(), pid: selectedPid }).then(function (res) {
          window.location.href = (res && res.redirect) || LOGIN_URL;
        });
      });
      under.appendChild(underLink);
      syncUnder();
    }

    function onGoClick() {
      var prompt = field.value.trim();
      if (!EXPRESS || EXPRESS_PIDS.indexOf(selectedPid) === -1) { submitClassic(); return; }
      if (!prompt) { field.focus(); return; }
      if (headless) { emit("prompt", { prompt: prompt, pid: selectedPid }); return; }
      openModal(prompt);
    }

    go.addEventListener("click", onGoClick);
    field.addEventListener("keydown", function (ev) { if (ev.key === "Enter" && !ev.shiftKey) { ev.preventDefault(); onGoClick(); } });

    wrap.appendChild(field);
    wrap.appendChild(row);
    wrap.appendChild(err);
    if (under) wrap.appendChild(under);
    root.appendChild(style);
    root.appendChild(wrap);
  }
  var closeModal = function () {};

  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot);
  else boot();
})();
JS;
exit;
