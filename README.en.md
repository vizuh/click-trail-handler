# ClickTrail

[![Support](https://img.shields.io/badge/support-active-brightgreen.svg)](https://github.com/vizuh/click-trail-handler)
[![Release](https://img.shields.io/github/v/release/vizuh/click-trail-handler?label=release&color=blue)](https://github.com/vizuh/click-trail-handler/releases)
[![WordPress tested](https://img.shields.io/badge/WordPress-v7.2%20tested-3858e9.svg)](https://wordpress.org)
[![License](https://img.shields.io/badge/license-GPL--2.0-orange.svg)](https://www.gnu.org/licenses/gpl-2.0.html)

[![PHP Linting](https://github.com/vizuh/click-trail-handler/actions/workflows/php-lint.yml/badge.svg)](https://github.com/vizuh/click-trail-handler/actions/workflows/php-lint.yml)
[![PHPUnit Tests](https://github.com/vizuh/click-trail-handler/actions/workflows/phpunit.yml/badge.svg)](https://github.com/vizuh/click-trail-handler/actions/workflows/phpunit.yml)
[![CodeQL](https://github.com/vizuh/click-trail-handler/actions/workflows/codeql.yml/badge.svg)](https://github.com/vizuh/click-trail-handler/actions/workflows/codeql.yml)
[![Dependency Review](https://github.com/vizuh/click-trail-handler/actions/workflows/dependency-review.yml/badge.svg)](https://github.com/vizuh/click-trail-handler/actions/workflows/dependency-review.yml)

![ClickTrail](.github/clicktrail-cover.png)

**Keep the campaign attached to the conversion.**

Someone clicks your ad. Three pages later, they send a form or place an order. By then the UTMs have dropped off the URL, and the lead looks like it came from nowhere.

ClickTrail keeps what the visitor arrived with: the UTMs, the ad click ID and the referrer, from their first visit and from their latest one. When they convert, ClickTrail saves that with the form entry or the WooCommerce order. For a Calendly booking it records the latest campaign and click ID that the booking link carried. You open the record and see where it came from.

ClickTrail records what arrived. It does not decide which click deserves the credit for a sale.

## What you see

- **On the form entry and its notification email.** The `ct_*` fields you add are filled when the visitor submits: source, medium, campaign, click ID, landing page. Add `ct_source_summary` to the email and it reads like `Google Ads / spring-sale / /landing`.
- **On the WooCommerce order.** A Marketing Attribution box on the order and a Source column in the orders list. The campaign is saved before the buyer leaves for an off-site payment page.
- **On one screen.** `ClickTrail > Conversions` lists the form submissions, orders, sign-ups and signed webhook events that ClickTrail recorded on your server, with first and last touch source, medium, campaign and landing page. Filter, search and export to CSV. Free, on your own site, no account. Unreleased: on `main`, ships with the next release.
- **In Google Tag Manager, if you use it.** Browser events reach the `dataLayer` with the campaign attached. Optional server-side delivery sends events as JSON to an endpoint you choose.

## Start here

Pick the path that matches your site.

- **WooCommerce store**: turn on Capture and WooCommerce. Orders carry the campaign. Add storefront events later if you want funnel signals.
- **Lead forms**: turn on Capture and Forms, then add the `ct_*` fields you want stored. Settings > Forms > Form field setup adds a standard set to a Gravity Forms, WPForms Pro, Formidable Forms or Forminator form in one click. Fluent Forms and Ninja Forms keep the attribution with each submission even without fields. [Form fields](#form-fields) covers every form plugin.
- **GTM or server-side GTM**: turn on Capture, Events and Delivery. Events go to the `dataLayer`, and ClickTrail can send JSON to an endpoint you set.

Then run the test in [How to confirm it is working](#how-to-confirm-it-is-working): one visit with a test link, one test form or order, and a look at what was stored. The [use-case guide](docs/guides/USE-CASES.md) and [tutorials](docs/tutorials/README.md) walk through each path.

## What it does

ClickTrail only acts on the parts you turn on and set up. That is what "configured" means everywhere in these docs.

- **Capture**: first touch and last touch, each with UTMs, ad click ID and referrer. Visits without UTMs are labelled from their referrer: search, social, AI assistants such as ChatGPT, or referral. When a visitor returns through a new ad, the newest click is the one that travels. ClickTrail keeps this in a first-party cookie with a `localStorage` copy (`sessionStorage` when both are blocked) and leaves your own logged-in admin visits out. Cookie scope (Capture tab) can share the cookies across `www`, the bare domain and other subdomains of your site; existing installs keep host-only cookies until you change it. On Safari, which shortens cookies written by scripts, a cookie that disappeared is restored from the browser's stored copy while it is still valid, and with **Re-issue the attribution cookie from the server** on (new installs; existing installs opt in) the server sets the same cookie again after consent. Not yet tested in Safari itself.
- **WooCommerce**: saves the campaign on the order before an off-site payment redirect, on classic and block checkout, and a return from PayPal or Stripe does not overwrite it. Optional: a `purchase` event with the campaign on the thank-you page (a crawler or link preview opening that page does not use it up), storefront events (`view_item`, `view_item_list`, `view_cart`, `add_to_cart`, `remove_from_cart`, `begin_checkout`) and order-status events. On new installs a purchase counts when the order is paid, not when the thank-you page loads; the thank-you page is a funnel step (`ct_thank_you_view`). Existing sites keep the old behaviour until they change Events > Purchase counts when (unit-tested, not yet run with a real payment gateway). Orders that some express or smart-button payment flows create outside the normal checkout get no ClickTrail data. Order data has export, erase, retention and uninstall handling.
- **Easy Digital Downloads (3.0+)**: saves the campaign on the order when it is created, before any off-site payment such as Stripe or PayPal, and sends one `purchase` event from the receipt with `event_id` `purchase_edd_<order ID>`. Reloading the receipt does not send it again. Nothing is stored or sent without the consent your settings require. Order data has export, erase, retention and uninstall handling.
- **Ultimate Member**: a sign-up through an Ultimate Member form stores the visitor's attribution on the new user (`_clicutcl_*` user meta, only with marketing consent) and sends one `sign_up` event. Users added in wp-admin get nothing. The meta has export, erase, retention and uninstall handling.
- **Forms**: at submit, ClickTrail fills the `ct_*` fields you added from the visitor's own cookie, so the entry and the email get the same values. Contact Form 7 fills the tags you reference. Fluent Forms keeps the attribution with each submission on its own; add Hidden fields named `ct_<key>` to see it in the entry and the export. Ninja Forms keeps it with the submission too, and an Elementor Forms (Pro) submission without a `ct_*` field is still kept in ClickTrail's own record. Gravity Forms also gets a channel label, nine `{clicutcl_*}` merge tags and a per-form switch. `ct_source_summary` holds `channel / campaign / landing path` and `ct_channel` the channel alone. The server renders these fields empty so a page cache never serves one visitor's attribution to another (the `clicutcl_render_server_attribution_values` filter opts back in on sites without a cache); the browser fills the fields it can find after load, the cookie sent with the submit corrects them, and keys the cookie lacks are blanked rather than kept. Form pages need no cache exclusion.
- **WhatsApp**: a click on a `wa.me`, `api.whatsapp.com` or `whatsapp://` link sends one `contact_whatsapp_start` event (with consent). With **Append attribution to message** on (off by default), the message ends with a short `Ref: CT-XXXXXXXX` code instead of the attribution itself; an administrator pastes it into Diagnostics to see that visitor's first and last touch and click ID.
- **Bookings and your other domains**: links to domains you approve carry the campaign, with a signed token between your own sites. Calendly links carry the newest click and the visitor's consent decision, and the signed Calendly webhook records the booking as `book_appointment` with its UTMs. Booking or form iframes that your own script loads can carry the campaign through `window.ClickTrail.decorateEmbedUrl()`, for hosts you list.
- **Events and delivery**: browser events to the `dataLayer`, a REST intake, signed webhooks from Calendly, HubSpot and Typeform, lifecycle updates, and one-time WordPress events such as `login`, `sign_up` and `comment_submit`. Optional server-side delivery adds a retry queue and diagnostics.

## Consent and privacy

When your settings require consent, ClickTrail stores nothing until the visitor agrees. It can follow its own banner, Cookiebot, OneTrust, Complianz, CookieYes, the WP Consent API, Google Tag Manager or a custom source, or detect the source for you. It follows changes the visitor makes later in Cookiebot, Complianz and CookieYes. With the WP Consent API, it lists its cookies under the service ClickTrail and follows a decision made for that service. When consent is withdrawn, ClickTrail clears its storage and removes the parameters it added to links. Queued deliveries check consent again right before they are sent, and the decision stays in sync across tabs. Consent can be strict, relaxed or based on the visitor's region. Region-based mode needs a developer filter that supplies the visitor's country (or trusts your CDN's country header); without one, ClickTrail asks for consent everywhere.

Stored landing pages and referrers drop query parameters such as email, phone, token and password. Form-submission events keep SHA-256 hashes of email and phone, not the plain values. ClickTrail deletes the campaign data it keeps, including the campaign saved on orders and user sign-ups, once it is older than the retention period you choose (90 days by default). Deletion runs once a day in batches, so on a busy site it can fall behind. Values saved in form entries stay with your form plugin. ClickTrail needs no account and sends nothing to Vizuh: data leaves your site only through what you set up, such as server-side delivery or the tags you run in Google Tag Manager.

ClickTrail helps you implement consent. Whether your site complies still depends on your legal requirements and your settings.

## What it does not do

- It does not prove which click caused a sale, and it does not decide which channel deserves the revenue.
- It does not follow one person across devices.
- It does not capture attribution for visitors with JavaScript disabled or blocked. Only the browser script creates the attribution cookie (with Re-issue on, the server sets the same value again), and no PHP code reads UTMs or click IDs from the URL, so a lead from such a visitor has no attribution unless an earlier visit left the cookie. This keeps cached form pages safe (#152). The opt-in filter `clicutcl_render_server_attribution_values` only renders the values of an existing cookie into forms on sites without a page cache; it does not capture anything from the URL.
- It is not an analytics or reporting platform. The Conversions screen is a list of recorded conversions, without charts, totals or channel reports. It is also not a hosted server-side GTM platform, a lead manager or an ad optimizer. It works alongside GA4 and GTM; for call tracking, lead scoring or ad-spend optimization, pair it with a specialist tool.
- It does not install ad pixels. The Meta Pixel, Google tag, TikTok Pixel, LinkedIn Insight Tag, Pinterest Tag and Reddit Pixel stay yours, usually in GTM.
- It does not send events straight to Meta, Google, LinkedIn, Pinterest, TikTok or Reddit. Server-side delivery posts ClickTrail's own JSON to the collector URL you set. The delivery options named after Meta, Google Ads / GA4, LinkedIn, Pinterest and TikTok send the same event fields with `schema_version` 2 and a `collector` label, for a collector or server-side GTM container that you set up to forward them.

## What we have tested

These ran end to end on a disposable WordPress test site with a real browser (the `tools/qa/e2e` harness): Contact Form 7, Fluent Forms, WPForms Lite, Formidable Forms, Forminator, MetForm, SureForms, Easy Digital Downloads (Store gateway only), Ultimate Member, WooCommerce block checkout with a test cash-on-delivery order, and the signed Calendly webhook with a test payload. Contact Form 7 and the Calendly webhook run again in CI on every change to `main`; the others ran on earlier releases.

Not yet run on a test site: Gravity Forms, Elementor Forms (Pro), Ninja Forms, Everest Forms, JetFormBuilder, Kadence Blocks Forms, WPForms Pro, the HubSpot and Typeform webhooks, a live Calendly booking, server-side delivery to a real collector, real payment gateways (Stripe, PayPal, Square), the classic (shortcode) WooCommerce checkout, consent platforms other than ClickTrail's own banner, one-click form field setup, the `ct_source_summary` field in a stored entry or email, Safari, and real cache or optimizer plugins.

Having code for an integration is not proof that it works in production. Current status lives in the [integration reference](docs/reference/INTEGRATIONS.md) and the [machine-readable ledger](docs/reference/integration-capabilities.json), with the run records in `tools/qa/e2e/EVIDENCE-*.md`. The [release-phasing plan](docs/guides/RELEASE-PHASING-AND-INTEGRATION-DOCS.md) shows what gets checked next.

## Reference

**Supported click IDs**

| Platform | Parameters |
|---|---|
| Google | `gclid`, `wbraid`, `gbraid` |
| Meta | `fbclid` |
| TikTok | `ttclid` |
| Microsoft | `msclkid` |
| X / Twitter | `twclid` |
| LinkedIn | `li_fat_id` |
| Snapchat | `sccid`, `snap_cid` |
| Pinterest | `epik`, `pin_cid` |
| Reddit | `rdt_cid` |
| Mailchimp | `mc_cid`, `mc_eid` |
| Display & Video 360 | `dclid` |

Paid markers are captured as touch fields too, but they are never the selected click ID: `gad_source` and `gad_campaignid` (Google Ads without a `gclid`, labelled `Google Ads`) and `oppref` (labelled `ChatGPT Ads`).

**Integrations**

- **Forms**: Contact Form 7, Elementor Forms (Pro), Everest Forms, Fluent Forms, Formidable Forms, Forminator, Gravity Forms, JetFormBuilder, Kadence Blocks Forms (Advanced Form block), MetForm, Ninja Forms, SureForms, WPForms
- **Commerce**: WooCommerce, Easy Digital Downloads (3.0+)
- **Registration**: Ultimate Member
- **Webhooks**: Calendly, HubSpot, Typeform
- **Consent sources**: ClickTrail banner, Cookiebot, OneTrust, Complianz, CookieYes, WP Consent API, GTM, custom
- **Server-side adapter keys**: generic collector, sGTM, Meta CAPI, Google Ads / GA4, LinkedIn CAPI, Pinterest Conversions API, TikTok Events API. Every key posts ClickTrail's JSON to your collector URL. The platform-named keys send `schema_version` 2 with a `collector` label (for example `meta_capi`) and do not call the platform.
- **Extra fields captured**: `utm_id`, `utm_source_platform`, `utm_creative_format`, `utm_marketing_tactic`, `fbc`, `fbp`, `_ttp`, `li_gc`, `ga_client_id`, `ga_session_id`
- **Caching and minification**: the four ClickTrail script tags (`clicutcl-consent-bridge-js`, `clicutcl-attribution-js`, `clicutcl-consent-js`, `clicutcl-events-js`) carry `nowprocket data-no-optimize="1" data-no-defer="1" data-noptimize="1" data-cfasync="false"`, and the scripts are on the exclusion filters of WP Rocket, LiteSpeed Cache, Autoptimize, Perfmatters, SiteGround Speed Optimizer and FlyingPress minification; NitroPack gets `data-nitropack-exclude="true"` when active. FlyingPress documents no delay or defer filter: add `clicutcl` and `clicktrail-consent-mode` to its Delay JavaScript exclusions (Site Health warns when FlyingPress is active). Without these exclusions, a Delay JavaScript feature runs the scripts only on the first interaction, too late to record the landing visit. To check: view the page source, confirm every `clicutcl-*.js` tag carries the attributes, and confirm `window.ClickTrail` is defined before submitting a form. Unit-tested, not yet run with the optimizer plugins installed. Every filter name is listed in the [integration reference](docs/reference/INTEGRATIONS.md).

The current release is 2.0.0 on GitHub and WordPress.org. See the [changelog](changelog.txt) for history.

## Installation

### Before you start

You do not need everything on day one. A forms or WooCommerce setup works without server-side delivery.

- If you only want attribution inside forms or WooCommerce, leave server-side delivery off.
- If your site already loads Google Tag Manager, do not add the container ID again in ClickTrail.
- If you use Gravity Forms, WPForms, Everest Forms, Formidable Forms or Forminator, add the `ct_*` hidden fields you want stored before you test. Settings > Forms > Form field setup adds a standard set to one form at a time (not on WPForms Lite or Everest Forms).
- If your site needs consent, decide whether ClickTrail or your existing consent platform is the source of consent.

### Recommended first setup

1. Install the plugin from Plugins > Add New Plugin, or upload it to `/wp-content/plugins/click-trail-handler/`.
2. Activate it and open `ClickTrail > Settings`.
3. In `Capture`, keep attribution on, choose a retention period that covers your sales cycle (90 days by default; older campaign data is deleted in daily batches, including what is saved on orders), set Cookie scope to Registrable domain if visitors move between `www`, the bare domain and other subdomains, leave **Re-issue the attribution cookie from the server** on (your cache or firewall must not block or cache `POST /wp-json/clicutcl/v2/cookie-refresh`), and turn on cross-domain continuity only if visitors move between domains you approve.
4. In `Forms`, turn on only the integrations you use. Fluent Forms keeps the attribution with each submission on its own (add Hidden fields named `ct_<key>` to see it in the entry and the export); Contact Form 7 fills the `ct_*` tags the form or mail references. For the other form plugins, add the `ct_*` fields you want, such as `ct_ft_source`, `ct_lt_source` or `ct_gclid` (the latest click; `ct_ft_gclid` and `ct_lt_gclid` pin a touch). [Form fields](#form-fields) shows how each plugin marks them. Every adapter refreshes those fields from the cookie sent with the submit, so a form sent on the landing page stores that visit's click.
5. In `Events`, leave browser events on only if you want `dataLayer` pushes and on-site events. Turn on WooCommerce storefront events only if you want `view_item`, `view_item_list`, `view_cart`, `add_to_cart`, `remove_from_cart` and `begin_checkout`. Turn on the richer WooCommerce `dataLayer` contract only if you want `event_id` and consent-aware `user_data` in GTM. Add a GTM container ID only if your site does not already load GTM. Switch to sGTM compatibility mode when you want a tagging-server URL, first-party script delivery or a custom loader path, then run the preview checks.
6. In `Privacy`, if consent is required, turn on consent mode and choose the consent source and mode before going live. In `Delivery`, leave server-side delivery off until you have a collector, sGTM or advertising endpoint.
7. Open `ClickTrail > Diagnostics` and run the checks that apply, especially Endpoint Test, Conflict Scan and Woo Order Trace Lookup.

### How to confirm it is working

1. Open a private window. ClickTrail keeps your own logged-in admin visits out of its attribution cookie, so a test from your admin browser does not show what a visitor gets.
2. Visit your site with a test link such as `?utm_source=test&utm_medium=cpc&utm_campaign=clicktrail-install-check`.
3. Browse to another page, then send a configured form or place a test WooCommerce order.
4. Check what was stored:
   - the form entry or WooCommerce order has the campaign values
   - `ClickTrail > Conversions` lists the conversion with its source, medium and campaign (unreleased; on `main`)
   - with Events on, browser events appear in GTM preview or the `dataLayer`
   - with Delivery on, Diagnostics and Logs show intake or delivery activity

### Good default rollout

Start with `Capture` and the form or WooCommerce integrations you already use. Add `Events` when you want browser signals in GTM. Add `Delivery` only when you are ready to send data to a collector or advertising endpoint.

### Form fields

Each form plugin marks a ClickTrail field in its own way. Use any key ClickTrail fills, for example `ct_lt_source`, `ct_lt_campaign`, `ct_gclid` or `ct_source_summary`.

| Plugin | How to add a field |
|---|---|
| Fluent Forms | Nothing required: ClickTrail keeps the attribution with each submission. To see it in the entry and the CSV export, add Hidden fields whose Name Attribute is `ct_<key>`. |
| Contact Form 7 | `[hidden ct_gclid]` in the form, or `[ct_gclid]` in the mail. Only the tags you write are filled. |
| Gravity Forms | Hidden field, "Allow field to be populated dynamically", parameter name `ct_<key>`; or Connect in Form field setup. |
| WPForms | Hidden field (Pro) with the CSS class `ct_<key>`, or Connect. Lite: a Single Line Text field with that CSS class, hidden with CSS. |
| Formidable Forms | Hidden field whose Field Key is `ct_<key>`, or Connect. |
| Forminator | Hidden field with the custom CSS class `ct_<key>`, or Connect. |
| Everest Forms | Hidden field labelled `ct_<key>` (or with that CSS class). |
| MetForm | Hidden input named `ct_<key>`. |
| Elementor Forms (Pro) | Hidden field whose ID is `ct_<key>`. Without one, ClickTrail still keeps the attribution in its own record of the submission. |
| JetFormBuilder | Hidden field whose Form field name is `ct_<key>`. |
| Kadence Blocks Forms (Advanced Form block) | Hidden field whose Field Name is `ct_<key>`. |
| SureForms | Text field labelled `ct_<key>`, hidden with CSS (the Hidden field is Pro only). |
| Ninja Forms | Nothing to add; the attribution is kept with the submission. |

The Automation & agent access card also lives in the `Delivery` tab. It is independent of server-side delivery: turning remote read-only access on or off does not send any data to a collector, and WP-CLI needs no setting.

## Tutorials

- [Lead form attribution](docs/tutorials/01-lead-form-attribution.md)
- [WooCommerce order attribution](docs/tutorials/02-woocommerce-order-attribution.md)
- [Consent and browser events](docs/tutorials/03-consent-and-events.md)

## Agent and automation access

From 2.0.0, scripts and agents can read ClickTrail's state through eleven read-only operations (status, doctor, tracking and delivery health, consent check, integrations, form inspection, attribution summary, conversion list, compatibility, repair plan). All of them need an administrator (`manage_options`), and none of them changes the site.

- **WP-CLI**: `wp clicktrail` commands with JSON output (`--format=json`) and exit codes 0 / 1 / 2, for example `wp clicktrail doctor --fail-on=attention`. See [docs/reference/WP-CLI.md](docs/reference/WP-CLI.md).
- **WordPress Abilities API (WordPress 6.9+)**: read-only abilities, registered only after an administrator turns on **ClickTrail > Settings > Delivery > Automation & agent access**. Remote access is off by default, also after an upgrade. On WordPress 6.5 to 6.8 ClickTrail adds nothing for it. See [docs/reference/ABILITIES.md](docs/reference/ABILITIES.md).
- **Repair plans**: proposals with a before/after diff; nothing is applied. A person makes each change, usually in ClickTrail's admin screens; some proposals point to a form builder, another plugin or site code, and a few name an option key that has no admin control yet.
- **Site Health**: additional ClickTrail checks and a ClickTrail section under Tools > Site Health > Info.

Data an agent reads leaves the site for the agent host and its model provider. The conversion list and the attribution summary are personal-adjacent. These surfaces are tested with unit doubles; they have not yet been run on a live site, and exposure through MCP adapters or `wp ability run` is not tested. Details: [docs/guides/SECURITY-PRIVACY.md](docs/guides/SECURITY-PRIVACY.md#agent-and-automation-access).

## Agent skills

ClickTrail has agent skills: instruction files that tell an AI agent how to check a site with ClickTrail's read-only operations (status, doctor, attribution summary and the others) through WP-CLI or the WordPress Abilities API. They contain no code, tell the agent to use read-only operations only and do not change a site; any change is left to a person. They are not part of the plugin zip. Read [skills/README.md](skills/README.md) in the repository, or download `clicktrail-skills-<version>.zip` from the [GitHub releases page](https://github.com/vizuh/click-trail-handler/releases) (from 2.0.0).

## Repository Docs

- [Implementation playbook](docs/guides/IMPLEMENTATION-PLAYBOOK.md)
- [Technical documentation index](docs/README.md)
- [Contributor guide](CONTRIBUTING.md)
- [Integrations reference](docs/reference/INTEGRATIONS.md)
- [Copy and voice guide](docs/guides/COPY-AND-VOICE-GUIDE.md)
- [Full changelog](changelog.txt)
- [WordPress.org readme](readme.txt)
- [Competitive positioning and acquisition roadmap](docs/guides/COMPETITIVE-POSITIONING-AND-ACQUISITION-ROADMAP-2026-08-22.md)

## Notes on Current Architecture

- The public admin UI no longer uses "Tracking v2" terminology.
- Internally, some runtime settings still live in the `clicutcl_tracking_v2` option for backward compatibility.
- The legacy v1 log controller has been removed; `clicutcl/v2` is the only active REST namespace. See [REST API](docs/reference/REST-API.md).

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
