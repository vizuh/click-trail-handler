# ClickTrail Implementation Playbook

- **Audience**: implementation engineers, solution architects, technical PMs, support teams, and agency delivery teams
- **Canonical for**: recommended rollout patterns, phased adoption, ownership handoff, and practical validation steps
- **Update when**: capability boundaries, rollout guidance, or recommended setup patterns change
- **Last verified against version**: `1.9.0`

Use this guide when a team asks "How should we actually deploy ClickTrail?" Start here before diving into the deeper architecture and reference docs.

## Core Rollout Principles

1. Do not enable everything on day one.
2. Start with the conversion surfaces you already own: forms or WooCommerce.
3. Treat `Capture`, `Forms`, `Events`, and `Delivery` as separate capabilities, not one mandatory bundle.
4. Choose one consent source of truth.
5. Do not inject GTM twice.

In practice, most teams get value from ClickTrail in this order:

1. preserve attribution
2. make it visible at the conversion point
3. add browser event context
4. add server-side delivery only when a destination is ready

## What Each Capability Gives You

## Capture

Use when:

- you want UTMs, click IDs, and referrers to survive past the landing page
- the site has multi-page journeys, repeat visits, or cross-domain handoffs

What teams get:

- first-touch and last-touch attribution stored in first-party client storage
- fallback source classification for organic, social, and referral traffic
- optional cross-domain continuity

## Forms

Use when:

- the main conversions happen through lead forms
- the site uses cached pages or dynamically rendered forms

Page caches: form HTML is visitor-neutral (`ct_*` fields render empty; filter `clicutcl_render_server_attribution_values` opts in), the browser fills the fields and the submit-time cookie is authoritative, so do not exclude form pages from the page cache and do not vary the cache on the `attribution` cookie (#152). Sites with `enable_js_injection` off get empty fields on CF7 and Fluent Forms unless they opt in.

Caching and optimizer plugins: the four ClickTrail script tags carry `nowprocket data-no-optimize="1" data-no-defer="1" data-noptimize="1" data-cfasync="false"` on every site (`nowprocket` (WP Rocket Delay JS), `data-no-optimize="1"` and `data-no-defer="1"` (LiteSpeed Cache), `data-noptimize="1"` (Autoptimize), `data-cfasync="false"` (Cloudflare Rocket Loader)), and the scripts are registered on the exclusion filters of WP Rocket (`rocket_delay_js_exclusions`, `rocket_exclude_defer_js`, `rocket_exclude_js`), LiteSpeed Cache (`litespeed_optimize_js_excludes`, `litespeed_optm_js_defer_exc`, `litespeed_optm_gm_js_exc`), Autoptimize (`autoptimize_filter_js_exclude`), Perfmatters (`perfmatters_delay_js_exclusions`, `perfmatters_defer_js_exclusions`, `perfmatters_minify_js_exclusions`), SiteGround Speed Optimizer (`sgo_js_minify_exclude`, `sgo_javascript_combine_exclude`, `sgo_js_async_exclude`), and FlyingPress JS minification (`flying_press_exclude_from_minify:js`); NitroPack is handled separately when active. To check: view the page source, confirm every `clicutcl-*.js` tag carries the attributes, and confirm `window.ClickTrail` is defined before submitting a form. Delay-JS features run scripts on the first interaction (WP Rocket lists `keydown`, `mousemove`, `touchstart`, `scroll`, `click`, `input`, `onsubmit`), so a keyboard-only submit still runs them, too late for the landing touch. FlyingPress documents no attribute and no delay or defer filter, only the minification filter above: add `clicutcl` and `clicktrail-consent-mode` to its exclusion field. Source-present / runtime-unverified.

What teams get:

- attribution attached to supported form submissions
- fallback field population when server-rendered hidden fields are not enough
- form-specific submission storage depending on the provider

## Events

Use when:

- the team wants browser-side behavioral signals in `dataLayer`
- GTM or analytics tooling needs search, scroll, engagement, or lead-gen events

What teams get:

- browser event collection
- canonical event payload generation
- optional REST intake for delivery-ready events

## Delivery

Use when:

- the team already has a collector, sGTM endpoint, or ad-platform delivery target
- operations wants retries, queue visibility, and delivery diagnostics

What teams get:

- server-side dispatch
- queueing and retries
- endpoint health checks
- operational visibility through Logs and Diagnostics

## Common Rollout Patterns

## 1. Lead-Gen Site With Forms Only

Best for:

- agencies
- B2B marketing sites
- service businesses using lead forms as the primary conversion point

Enable:

- `Capture`
- `Forms`

Usually leave off at first:

- `Delivery`, unless a server-side destination already exists

Recommended form pattern:

- Fluent Forms: let ClickTrail add hidden fields automatically
- Contact Form 7: add `[hidden ct_gclid]` (or `[ct_gclid]` in the mail) for each key you want; ClickTrail renders only referenced keys
- Gravity Forms and WPForms: add the `ct_*` hidden fields you want stored or exported (Gravity Forms: parameter name; WPForms: CSS class `ct_<key>`, or a label of exactly `ct_<key>`)
- Formidable Forms: add Hidden fields whose Field Key is `ct_<key>` (Formidable appends a number to a key that is already used, so `ct_gclid2` on a second form works) or whose label is exactly `ct_<key>`; `<key>` is a ClickTrail attribution key, e.g. `ct_lt_source`, `ct_lt_content`, `ct_gclid`, not the raw `utm_*` name
- Elementor Forms (Pro): add hidden fields whose ID is `ct_<key>`; ClickTrail fills them at render and refreshes them at submit, and also logs the submission record
- Ninja Forms: rely on submission storage, not automatic hidden-field injection
- all adapters refresh `ct_*` fields from the attribution cookie sent with the submit, so landing-page submissions store that visit's click (unit-tested; no live form-plugin run yet)

Validation:

1. Visit a page with a test UTM URL.
2. Navigate to another page.
3. Submit a supported form.
4. Confirm attribution appears in the form entry or submission record.

Primary benefit:

- the team can see campaign context where leads are reviewed, not just in analytics tools

## 2. WooCommerce Store

Best for:

- stores that want campaign-aware order context inside WordPress
- teams that need purchase attribution without building a full server-side pipeline first

Enable:

- `Capture`
- WooCommerce integration

Optional next step:

- `Events` for purchase-related browser signals
- `Delivery` for server-side purchase dispatch

Validation:

1. Visit the store with a tagged campaign URL.
2. Browse products and complete a test order.
3. Confirm the order stores attribution.
4. If browser events are enabled, confirm purchase-related signals in GTM preview or `dataLayer`.

Primary benefit:

- orders stop collapsing into "Direct" inside operational workflows

## 3. Multi-Domain Funnel

Best for:

- marketing site -> app
- marketing site -> scheduler
- marketing site -> checkout on another domain or subdomain

Enable:

- `Capture`
- cross-domain continuity only for approved domains

Recommended sequence:

1. configure allowed domains carefully
2. enable link decoration or signed token continuity only where needed
3. verify the receiving domain preserves attribution instead of resetting it

Validation:

1. Enter the first domain with a tagged URL.
2. Follow the real cross-domain journey.
3. Confirm the final form or order still has the original source trail.

Primary benefit:

- attribution survives the funnel instead of restarting at each domain boundary

## 4. Consent-Aware Site With an Existing CMP

Best for:

- sites already using Cookiebot, OneTrust, Complianz, GTM, or a custom CMP flow

Enable:

- `Capture`
- consent mode only if the site needs consent-aware gating

Recommended approach:

1. keep one consent source of truth
2. point ClickTrail at the CMP already used by the site
3. validate both granted and denied flows before launch

Validation:

1. test with consent granted
2. test with consent denied
3. confirm attribution and browser events behave according to the configured mode

Primary benefit:

- attribution, events, and delivery follow the same consent decision instead of drifting apart

## 5. Server-Side Delivery Rollout

Best for:

- teams already operating sGTM, a collector, or downstream ad-platform delivery
- teams that need retries, queueing, and delivery diagnostics

Enable:

- `Delivery`

Only after:

- endpoint URL is ready
- adapter choice is clear
- consent behavior is understood

Recommended rollout:

1. enable delivery in staging first
2. run endpoint health checks
3. validate one successful event path
4. confirm queue retries behave as expected on forced failures
5. then enable in production

Validation:

1. confirm `Diagnostics > Endpoint Test` succeeds
2. send a known test event
3. verify Logs and Diagnostics show the expected result

Primary benefit:

- delivery becomes operationally visible instead of being a black box

## Ownership Model for Teams

Typical ownership split:

- marketing or analytics team: campaign taxonomy, GTM use, reporting expectations
- implementation engineer: setup, field mapping, consent wiring, diagnostics
- operations or support: endpoint health, queue behavior, failure handling

Hand-off checklist:

1. document which capabilities are enabled
2. document which form plugins or commerce paths are in scope
3. document whether GTM is injected by ClickTrail or elsewhere
4. document the consent source of truth
5. document whether server-side delivery is enabled and who owns the endpoint

### Zapier or Make webhook recipe

Use the existing **Generic Collector** when a Zapier or Make scenario exposes a
webhook URL:

1. create the webhook in Zapier or Make and copy its HTTPS URL;
2. select **Generic Collector** under ClickTrail Delivery;
3. enter the webhook URL and any authentication required by the receiving flow;
4. send a synthetic event and inspect the received `schema_version: 1` JSON;
5. keep Delivery off until consent, retries, deduplication, and field mapping
   match the site's requirements.

This is a generic configured-endpoint recipe, not a native Zapier/Make adapter
or a guarantee that a downstream app accepted the event.

## Where to Look for Value

If the implementation is working, teams should see value in at least one of these places:

- form entry records contain attribution context
- WooCommerce orders contain attribution context
- `window.dataLayer` receives ClickTrail browser events
- Logs and Diagnostics show server-side delivery activity
- cross-domain journeys stop resetting source attribution


## Same Domain, Different Hosts: Cookie Scope

Hops between `www.example.com`, `example.com` and `lp.example.com` are not a cross-domain problem and need no decorated link or token: set **Capture → Cookie scope** to *Registrable domain* and the attribution, visitor, session and consent cookies are written with `domain=example.com`, so every host under it sends them. Existing installs stay on *Host only* until you change it; new installs start on *Registrable domain*. The next page view on each origin migrates that visitor's existing host-only cookies once.

- Choose *Host only* when subdomains must not share state (staging, a separate app or another tenant on the same registrable domain). A domain-scoped cookie is visible to all of them.
- On public suffixes (`github.io`, `co.uk`, hosting domains), IP addresses and `localhost` the setting falls back to host-only; Site Health shows the reason. Extend the list with `clicutcl_public_suffixes`.
- Use *Custom* for a parent that is neither the host nor its registrable domain (for example `shop.example.com` on `eu.shop.example.com`).
- Different registrable domains still need link decoration and the signed token (next section).
- Evidence: the cookie `domain` attribute and the migration are covered by `tools/qa/cookie-scope.test.js` (Node VM) and `CookieScopeSettingsTest`. `tools/qa/e2e/cookie-scope.sh` ran once in the real-WordPress harness over http with Chromium (www landing, apex CF7 submit); https, other browsers and the in-browser migration are source-present / runtime-unverified.

## Cross-Domain Limitations

Link decoration and signed token continuity work between domains you control and have listed under **Settings > Capture > Cross-domain attribution > Allowed cross-domain destinations**. They cannot cover external payment providers.

### What cannot be decorated

The following providers process payments on their own domain. ClickTrail has no mechanism to inject attribution parameters into those pages:

- **Stripe Checkout** (`checkout.stripe.com`)
- **PayPal** (`paypal.com`, `www.paypal.com`)
- **Mollie** (`checkout.mollie.com`)
- **Square** (`squareupsandbox.com`, `squareup.com`)
- Any other external hosted-payment page you do not own

### What actually happens

Attribution survives these redirects because of two things, both of which depend on attribution already captured **before** the buyer reached the payment provider:

- **Order metadata is written when the order is created.** WooCommerce saves the `_clicutcl_*` UTMs and click IDs on the order before the gateway redirect, on both the classic checkout and the Checkout Block. The confirmation page reads that metadata; it does not tag the order from the cookie or the return referrer.
- **Payment referrers are ignored.** When the buyer comes back, the browser referrer is the payment host. ClickTrail treats referrers on known payment hosts (PayPal, Stripe, Mollie, Square, Klarna, Adyen, Checkout.com, Mercado Pago, PagSeguro) like same-site referrers, so the stored first and last touch stay on the paid click. Card-issuer 3-D Secure / ACS pages run on bank-specific hosts that are not in the default list: add the ones you see in your referral reports through the `clicutcl_ignored_referrer_hosts` filter ([Hooks Reference](../reference/HOOKS-REFERENCE.md#clicutcl_ignored_referrer_hosts)) and in GA4 unwanted referrals (next section).

The risk window is narrow: a user who arrives at your checkout page **without** UTMs and with no prior cookie will produce an unattributed order. This is a known limitation of cookie-based attribution on cross-domain flows, not a ClickTrail bug.

### GA4 still needs unwanted referrals

GA4 reads the referrer on its own. Without configuration it starts a new session sourced to the payment host on the return page, and the purchase is credited to that host. Add the same payment domains in GA4 under **Admin → Data streams → (web stream) → Configure tag settings → Show all → List unwanted referrals** ([Google help](https://support.google.com/analytics/answer/10327750)). Sending ClickTrail's `lt_*` fields or click IDs as GA4 event parameters does not change GA4's session source.

### How to reduce the gap

1. Ensure attribution capture is enabled and fires early (before the checkout page load).
2. Do not rely on link decoration to carry attribution through the payment provider. It will be stripped.
3. If your funnel is `marketing site → hosted checkout → return URL`, place a test order and check the order screen: the `_clicutcl_*` source and click IDs should match the pre-checkout visit, not the payment domain.
4. For Stripe, consider using Stripe's own `client_reference_id` field to correlate the provider session to your ClickTrail visitor ID — this is a manual integration, not built into ClickTrail.

### The checklist warning

When link decoration is on and no allowed domains are listed, ClickTrail surfaces a **warn** status in the Setup Checklist (Settings → Setup). This means decoration is configured but will not fire. Add your destination domains to clear the warning.

## Common Mistakes to Avoid

- enabling GTM injection when GTM already loads elsewhere
- turning on server-side delivery before the endpoint is ready
- expecting Gravity Forms, WPForms, Formidable Forms or Elementor Forms to store attribution without adding the hidden fields you actually want
- treating browser events and server-side delivery as the same toggle
- enabling consent mode without validating the real CMP integration path

## Next Docs by Need

- use-case selection: [USE-CASES.md](USE-CASES.md)
- bounded tutorials: [../tutorials/README.md](../tutorials/README.md)
- architecture: [../architecture/PLUGIN-OVERVIEW.md](../architecture/PLUGIN-OVERVIEW.md)
- settings and option mapping: [SETTINGS-AND-ADMIN.md](SETTINGS-AND-ADMIN.md)
- integrations and provider behavior: [../reference/INTEGRATIONS.md](../reference/INTEGRATIONS.md)
- operations and troubleshooting: [OPERATIONS-RUNBOOK.md](OPERATIONS-RUNBOOK.md)
- REST routes and auth model: [../reference/REST-API.md](../reference/REST-API.md)
