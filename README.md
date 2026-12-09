# Swarmz WHMCS Module

The official Swarmz server module for WHMCS. It lets a hosting company resell
Swarmz AI workspaces to its existing WHMCS customer base: WHMCS owns billing
and the customer relationship, while this module turns each WHMCS service
lifecycle event into a single-purpose call to the Swarmz platform API.

It is a thin client — all business logic lives server-side on Swarmz. The
module keeps no state of its own beyond two per-service custom fields
(`Swarmz Tenant ID`, `Swarmz Dashboard URL`).

---

## Capabilities

**Provisioning lifecycle** — each WHMCS service maps to one Swarmz workspace:

| WHMCS event | Swarmz API call | Effect |
|-------------|-----------------|--------|
| Create | `platform-create` | Provisions the customer's workspace; stores its tenant id + dashboard URL on the service |
| Change package | `platform-plan` + `platform-plan-refresh` | Pushes new entitlements (credits, projects, compute, domains, cloud budget) and resets the monthly credit cycle at the boundary |
| Renewal (`InvoicePaid`) | `platform-plan-refresh` | Resets the monthly paid-credit grant and applies rollover for the new cycle |
| Suspend | `platform-suspend` | Pauses pods + cloud, unpublishes sites, blocks SSO |
| Unsuspend | `platform-unsuspend` | Resumes pods + cloud, republishes sites |
| Terminate | `platform-terminate` | Full teardown (permanent) |

All calls are **idempotent** on `external_ref = whmcs:<serviceid>`, so WHMCS
retries never double-provision.

**One-click SSO** — an "Open AI Editor" button in the client area calls
`platform-sso` fresh on every click and redirects the customer straight into
their workspace — the host's verified custom editor domain when configured,
otherwise the platform apex. No Swarmz login prompt. Since 1.11.0 the admin
**Service Details** tab has the equivalent for staff: **Open workspace (signs
you in)** mints an admin SSO redirect via the Reseller Console and lands the
admin inside the customer's workspace. On a suspended or ended service the
row shows that state instead of the button.
Transient network/gateway blips are retried automatically (1.9.0), and any
refusal (suspended, cancelled, still provisioning) surfaces as a
plain-language, unbranded message.

**Usage reporting** — `platform-usage` feeds credits used, AI USD spend, and
cloud USD spend back into WHMCS for usage-based billing or client-area display.

### Product setup — pick a plan

Each product's **Module Settings** tab has a single config option: the **Plan**
dropdown. A product provisions by **plan name** — you define your plans once in
your Swarmz admin area, and each plan bundles a complete set of entitlements
(credits, project / domain / published-app limits, compute, cloud budget cap)
behind a stable `code`, with a wholesale `price` for reference.

- The **Plan** dropdown is populated live from your account's plans via the
  key-authed `platform-plans` API. Pick a plan and the module sends its
  `plan_code` to `platform-create` (on provision) and `platform-plan` (on
  package change); the platform resolves the full entitlement set server-side.
- **A plan must be selected.** With the dropdown left on **"— Select a plan —"**,
  provisioning and package-change fail with a clear error ("select a Swarmz plan
  on the product's Module Settings tab") — the module never builds a workspace
  without a plan.
- To offer tiers, create one WHMCS product per plan and point each at a different
  plan in the dropdown.
- The Reseller Console addon has a **Plans** view (toolbar → *Plans*) that lists
  every named plan with its `code` and entitlements, so you can see what each
  plan grants and which to choose.
- **If no plans load** (the `platform-plans` endpoint isn't deployed yet, or the
  API key isn't configured), the dropdown shows only the "— Select a plan —"
  entry plus a short note explaining why — the product-config screen never
  errors. Define your plans and set your key, then reopen the tab.

> **Upgrading from 1.4.x or earlier:** the legacy positional entitlement options
> (free per day, monthly cap, max projects, etc.) were removed in 1.5.0.
> Re-save each existing Swarmz product and pick a plan from the dropdown — see
> the [CHANGELOG](CHANGELOG.md) for the full breaking-change note.

**Prompt Box** — an embeddable widget for the host's own storefront (plain
HTML, WordPress, any builder — one `<script>` tag). Visitors describe the app
they want, optionally pick a plan inline, and land in the WHMCS cart with the
prompt riding along as an opaque token. When the order provisions, the module
passes it to `platform-create` as `initial_prompt` and the customer's first
login opens the editor with that app **already building**. Grab the embed code
(snippet builder + live preview + captured-prompts log) from the Reseller
Console's **Prompt Box** view:

```html
<script src="https://YOUR-WHMCS/modules/addons/swarmz/promptbox.php?a=js"
        data-pid="12"
        data-button="Start building"
        data-placeholder="Describe the app you want to build…"
        data-theme="auto"
        data-accent="#4f46e5"
        async></script>
```

Add `data-plans='[{"pid":12,"label":"Starter","price":"$9/mo"},{"pid":13,"label":"Pro","price":"$29/mo"}]'`
to offer several plans inline; point different entries at different WHMCS
products. A `$0.00` product with instant activation gives the "type a prompt →
free instance spins up building it" flow end-to-end — and with **Open the
editor after checkout** (on by default) the customer skips the order-complete
page entirely and lands in the editor with the prompt already building.

**Frictionless onboarding — skip the cart and checkout on the free plans you
choose.** Off by default. Switched on in the Reseller Console's **Prompt Box**
view, the widget asks a new visitor for just an email and a password after the
prompt, creates the WHMCS client account, orders and activates the plan, and
opens the editor with the prompt building — no cart, no checkout. It applies
to the plans ticked under *Plans that skip the cart and checkout*, and a plan
can be ticked only when its whole order comes to nothing (price 0.00, no setup
fee, no configurable option with a price). Every other plan goes through the
cart and checkout as usual. The form follows WHMCS's own *Allow Client
Registration* setting.

**Existing customers keep their prompt (1.26.0).** A visitor who already has
an account is sent to log in *with* the prompt (the widget's "Already have an
account? Log in" link and its "Log in" step), and after login they see the
prompt on a small page listing the workspaces they own — one click on "Build
it here" opens the editor with it building. Three settings on the Reseller
Console's **Prompt Box** page (card *Existing customers*) decide how:

| Setting | What it does |
|---------|--------------|
| **Existing Customer Workspace** | Which workspace is offered first: *Most recently opened* (default), *Newest*, *Oldest*, or *No preference*. The customer confirms on a small unbranded client-area page that shows the prompt in full, one "Build it here" button per workspace and "Start a new workspace". Each button opens the workspace it is on. Workspaces with no credits left are left off when the customer has two to five. |
| **Starter Product** | For customers with no active workspace. A *free* Swarmz product here is offered as "Start a new workspace": one click orders and activates it with the prompt attached, then the editor opens — up to three per account per day; beyond that, or when the product is sold out or its order comes to more than zero, the customer finishes in the cart. A paid product — or "Send to cart" — lands them in the cart with the product preselected and the prompt riding along (the plan they picked in the widget when no starter is set). |
| **Open Editor After Checkout** | When a classic-cart order activates instantly, open the editor from the order-complete page instead of waiting for a click. Default on. |

**The cart shows the prompt.** Whenever the cart holds a Swarmz product and
carries a prompt, the view-cart and checkout pages show it in full ("Your new
workspace will start by building this:") with a *Remove this prompt* link. The
block comes from WHMCS's cart output hooks, which the stock order forms run
and print; an order form that does not run them places the order without
the prompt, and the customer is asked where to build it on their next
client-area page.

Headless integrations call `SwarmzPromptBox.login({prompt, pid})` and send the
browser to the URL it resolves with. The embedded snippet itself needs no
change. A *Recent existing-customer logins* table on the same console page
shows what each sign-in was routed to.

**Credit packs (catalog-first since 1.20.0)** — sell extra Swarmz credits as
ordinary WHMCS **Product Addons**, so a customer who runs out mid-build can buy
more instead of dead-ending (even on your highest plan). The packs you define
in your Swarmz dashboard (Settings → Plans → Credit packs) are the source of
truth; the Reseller Console → **Credit Packs** page mirrors that catalog:

1. Define the pack on Swarmz — name, credits, one-time or monthly. Its **Sold**
   count accumulates right there as customers buy.
2. On the console's Credit Packs page, click **Create addon**: the Product
   Addon is created as a **hidden draft** — billing cycle from the pack,
   assigned to your Swarmz products, price prefilled, already linked. (An
   addon already named like the pack is adopted, never duplicated; a hand-typed
   **Custom amount** mapping is still available.)
3. In WHMCS, check the draft's price and untick **Hidden** — nothing can sell
   before you do. When a customer **pays** an invoice containing the addon, the
   module posts `/platform-topup` and the credits land on their workspace —
   once per invoice (recurring addons re-grant on every paid renewal),
   idempotent against re-fired hooks, self-healing via a daily sweep, metered
   to you wholesale at assignment, and attributed to the pack for per-pack
   sales counts. Pack amounts re-sync from the catalog automatically (daily and
   on console view). Top-up credits expire after 12 months. The client area
   shows a "Buy more" button whenever the product has an orderable mapped pack,
   with the checkout flow (direct invoice / standard cart / Lagom) selectable
   on the console's Settings page.

**Plan upgrades** — self-serve upgrades need no extra module wiring: enable
WHMCS's native **Upgrade/Downgrade** on your products (product → Upgrades tab,
tick the target products). When the customer pays the prorated upgrade invoice,
WHMCS fires `ChangePackage` and the module swaps the workspace to the new
plan's `plan_code`; the platform prorates server-side (an upgrade grants the
credit difference for the remaining cycle and meters you for exactly that; a
downgrade applies caps now and takes full effect at renewal).

**Connection test** — the WHMCS "Test Connection" button validates the API key
against `platform-sso` with a non-existent tenant id (read-only, no side
effects).

**Admin: Reseller Console** — an activatable WHMCS *addon* module (System
Settings → Addon Modules). Its Configure screen asks only for the API key (set
once; the provisioning module reuses it) and the API Base URL. The console
opens on a set-up checklist that checks the store's own data (key and
connection, products with a plan, upgrade paths, an https System URL, the
daily cron) until every required step is done; after that it opens on the
Overview: every customer's plan and live credit + cloud usage (your
wholesale cost), with a period switch. Its Settings page holds what customers
see (editor button label, the name for credits, support link), the service
panel's layout and colour, the pack checkout flow and the optional meter
cron secret. The button label, the name for credits, the support link and the
meter cron secret can be changed only by admins with WHMCS's *Configure
Addon Modules* permission.

---

## Authentication

The module talks to one base URL (default `https://api.swarmz.net`) over HTTPS
only (`SSL_VERIFYPEER` on, `VERIFYHOST = 2`). Auth is a `sk_live_…` bearer key
stored in the WHMCS server **Password** field (encrypted at rest by WHMCS). The
key is redacted from every `logModuleCall` entry and never appears in an error
string shown to a client or admin.

## Sign-in and permissions

- **Customers open the editor from their WHMCS session.** The editor button
  asks the platform for a one-time sign-in link for that service. A user of a
  client account who is not its owner needs WHMCS's *Perform Single Sign-On*
  permission for it, and *Place New Orders/Upgrades/Cancellations* to order a
  credit pack or a starter workspace.
- **Everything that orders, builds or changes a setting is a form post with
  WHMCS's form token** — ordering a pack, "Build it here", "Start a new
  workspace", and every Reseller Console action. (Opening the editor from
  the service page is a plain link: it only signs the customer in to their
  own workspace.)
- **A prompt is always shown before it is built.** A prompt that arrives in a
  link is shown in full on the confirmation page or in the cart; nothing is
  built or ordered until the customer clicks, and an order carries a prompt
  only once the cart or checkout page has shown it.
- **The upgrade link keeps the browser's WHMCS login.** A customer who picks
  a plan inside the editor lands on WHMCS's upgrade page as whoever they are
  signed in as. A browser with no WHMCS login of any kind is signed in from
  the link only when this WHMCS already knows it: it gave that browser a
  signed cookie when the customer opened the editor from the client area (or
  finished the sign-up without checkout) for that same account, within the
  last 30 days, and since then the customer has not logged out there and no
  password or user of the account has changed.
  The account also has to have a single login. In every other case WHMCS
  asks for the login first. What the Swarmz platform answers is never enough
  to sign anyone in, and the link works only for an active or suspended
  service of a Swarmz product.
- **The API key is stored encrypted**, with WHMCS's own encryption, wherever
  it is entered: in a server's Password field or in the addon's settings (a
  key typed on the addon's Configure screen is encrypted when the console is
  next opened, at the latest by the next daily cron run).
- **In-console updates need the publisher's signature.** A release is
  installed only when its ZIP carries a valid signature made with a key that
  is not kept on GitHub.
- **Sign-up without checkout answers only your own websites**: your WHMCS
  address, the domain it sits under, and the websites you list on the Prompt
  Box page. It allows 10 tries per visitor and hour and a number of sign-ups
  per hour for everyone together that you set.
- **Admins open a customer's workspace from the service's admin tab**, with
  the admin form token; the Module Log records which admin did.

---

## Requirements

| Requirement | Minimum | Used for |
|-------------|---------|----------|
| WHMCS | **8.x** or newer | Module APIs, hooks, client-area templates |
| PHP | **8.1** or newer | The module is modern, plain PHP — no encoders |
| `curl` extension | enabled | Every Swarmz API call, and downloading updates |
| `json` extension | enabled (bundled with PHP 8) | API request/response bodies |
| `mbstring` extension | enabled | Safe text handling (prompts, release notes, translations) |
| `zip` extension (ZipArchive) | enabled — **auto-updater only** | Extracting the release ZIP in Console → Updates; without it, update by ZIP upload instead |
| Outbound HTTPS (443) | to `api.swarmz.net` | All platform calls |
| Outbound HTTPS for updates | to `api.github.com`, `github.com`, `*.githubusercontent.com` | The auto-updater's release check + download |
| File ownership | module folders owned by the PHP user, dirs `755`, files `644` | The one-click auto-updater (never `777`) |
| Swarmz account | **active**, with an `sk_live_…` key | A `draft` account returns `409 account_inactive` |

**Explicitly NOT needed:** ionCube Loader (open-source, plain PHP — nothing
encoded), a cron of its own (rides standard WHMCS automation), Composer/Node/
shell access, `allow_url_fopen` (all HTTP via curl), or database changes (two
small self-created `mod_swarmz_*` tables; your schema is never altered and
updates never touch your data). Update integrity uses PHP's built-in SHA-256
and its OpenSSL extension (for the publisher's signature).

The **Console → Updates** page runs a preflight that verifies the `zip`
extension, GitHub reachability, and folder writability — and says exactly what
to fix when something fails.

---

## Install & onboarding

Download the packaged module ZIP from the
[releases page](https://github.com/swarmzlabs/whmcs-module/releases/latest) and
unzip it at your WHMCS root. It lays down two modules:

- `<whmcs-root>/modules/servers/swarmz/` — the provisioning module (no
  activation step; selected per-product).
- `<whmcs-root>/modules/addons/swarmz/` — the Reseller Console (activate it
  under **System Settings → Addon Modules**, enter your API key under
  Configure, then open **Addons → Swarmz Reseller Console** and follow its
  set-up checklist).

### Updating an existing install

**Preferred: one click in the admin.** The Reseller Console's **Updates** page
checks this repo's latest release, verifies the download against its published
SHA-256 and the publisher's signature, backs up the live module folders, warns about any files you
hand-edited, and installs on an explicit click. Settings, mappings, and
customer data are never touched. It needs the `zip` extension and the module
folders owned by the PHP user (dirs `755`, files `644`, never `777`) — the
page's preflight tells you exactly what to fix if anything is off.

The backup of the previous version is kept at
`modules/.swarmz-backup-<version>-<date>/` (with web-server deny files inside);
delete old ones whenever you like. The copy the updater moves aside during the
swap is removed again automatically. If your web server does not read
`.htaccess` files (nginx), block dot-folders under `/modules/` — most stock
configurations already deny every path that starts with a dot.

**Manual route** (works always, needs no special permissions): overwrite the
two module folders with the new release's — the module keeps no state in its
files, so there is no data migration and no downtime:

```
modules/servers/swarmz/      ← replace
modules/addons/swarmz/        ← replace
```

After updating, each product's **Module Settings** tab shows the single
**Plan** dropdown. No WHMCS reactivation is needed.

> **Upgrading to 1.5.0** is a breaking change: the legacy positional entitlement
> options were removed and a plan must now be selected per product. Re-save each
> existing Swarmz product and pick a plan, or its next provision / package-change
> will fail with a clear "select a Swarmz plan" error. Already-provisioned
> workspaces keep running. See the [CHANGELOG](CHANGELOG.md).

The Swarmz API reference (every `platform-*` endpoint, request/response shapes,
error codes) is published at **https://docs.swarmz.net/api**.

---

## License

MIT — see `LICENSE`.
