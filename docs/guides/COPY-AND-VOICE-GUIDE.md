# ClickTrail copy and voice guide

Status: active, 2026-12-11. Owner: product copy (see `AGENTS.md`, Documentation Ownership).

This guide says how to write public ClickTrail text: the WordPress.org `readme.txt`, the GitHub
READMEs, changelogs and upgrade notices, release notes, admin screens and notices, and posts or
emails about ClickTrail. It does not decide what ClickTrail may claim. The claim contract is
section 4, "Cross-repository message constitution", of
[COMPETITIVE-POSITIONING-AND-ACQUISITION-ROADMAP-2026-08-22.md](COMPETITIVE-POSITIONING-AND-ACQUISITION-ROADMAP-2026-08-22.md#4-cross-repository-message-constitution).
Where the two differ, the constitution's claim rules win and this guide's wording rules apply
inside them.

The rules come from the team's "AI Social Selling & Email Writing Playbook" (causal storytelling,
ABT, PAS, BAB, human-writing rules, evidence rules, editorial rubric), adapted to a WordPress
plugin.

## 1. The story in one breath

ClickTrail's copy is built on one And, But, Therefore (ABT) story. Use it, in this order, at the
top of the WordPress.org description, the READMEs, release notes and any post about ClickTrail.

- **And**: someone clicks your ad and, pages or days later, sends a form or places an order.
- **But**: by then the UTMs have dropped off the URL, so the lead looks like it came from nowhere.
- **Therefore**: ClickTrail keeps what the visitor arrived with and saves it with the form entry
  or the order, so you open the record and see where it came from.
- **Boundary, always next to the promise**: ClickTrail records what arrived. It does not decide
  which click deserves the credit for a sale.

Approved lines (2026-12-11):

| Surface | Text | Limit |
|---|---|---|
| Tagline (GitHub) | Keep the campaign attached to the conversion. | none |
| WordPress.org title and plugin header `Plugin Name` | ClickTrail: UTM Tracking & Lead Source for Forms and WooCommerce | must match each other; "WooCommerce" only after "for", "with", "using" or "and" (section 6) |
| WordPress.org short description | See where your leads and orders came from: UTMs and ad click IDs (gclid, fbclid) saved with form entries and WooCommerce orders. Consent-aware. | 150 characters; this one is 143 |
| Plugin header `Description` (wp-admin Plugins screen) | See where your leads and orders came from. Saves the UTMs, ad click IDs and referrer a visitor arrived with on form entries and WooCommerce orders. Consent-aware, with optional dataLayer events and server-side delivery. | none |

Why these choices:

- The title keeps the exact words that rank today (`utm tracking` #25, `lead source` #15 in the
  2026-12-11 API baseline in `ROADMAP.md`); only the en dash became a colon. A new title would
  reset that and confound the tag experiment. "& WooCommerce" became "and WooCommerce"
  because Plugin Check's `trademarked_term` check flags "Forms & WooCommerce". The header `Plugin Name` used to differ
  ("UTM, Click ID & Ad Tracking (with Consent)"), which Plugin Check reports as
  `mismatched_plugin_name`.
- The old short description promised "every form entry". That is not true: a form needs `ct_*`
  fields (Ninja Forms needs none; Fluent Forms needs them only to show the values in its entry), and nothing is stored without attribution or the
  consent the settings require. "Cache-safe" was dropped because it needs a sentence to explain;
  the description explains it.
- The constitution's suggested short description ("First-party campaign-context capture for
  configured WooCommerce and WordPress form paths...") is accurate but reads as jargon in search
  results and drops the searched words `utm`, `gclid` and `WooCommerce orders`. It was not adopted;
  its claim limits were.

## 2. Voice

Write like a careful implementer explaining the plugin to a site owner: plain, specific, calm and
honest about limits.

| Do | Don't |
|---|---|
| Say what happens on the user's site: "saves the campaign on the order" | Describe the machinery first: "enriches order objects via the attribution pipeline" |
| Use "you" and the active voice | Use passive constructions that hide who does what |
| One idea per sentence; short sentences | Stack clauses with semicolons and parentheses |
| Name the screen path: ClickTrail > Conversions | Say "the reporting area" |
| Give a concrete example: `Google Ads / spring-sale / /landing` | Use abstract nouns: "actionable insights" |
| Put the limit next to the claim: "unit-tested, not yet run with a real payment gateway" | Hide limits in a footnote or leave them out |
| Answer first in FAQs: "Yes." / "No." then why | Open with a rhetorical question |

Words to avoid in any public text: seamless, powerful, robust, effortless(ly), simply, just
(as a minimiser), easily, unlock, supercharge, leverage, empower, elevate, delve, cutting-edge,
game-changer, world-class, best-in-class, enterprise-grade, "in today's ... landscape",
"it's not just X, it's Y", "whether you're X or Y", and triplets added only for rhythm.

Punctuation: no em dashes (the user and the constitution both ask for this). Prefer a colon, a
full stop or "and". Avoid en dashes in prose too.

Claims never allowed (from the constitution and `docs/guides/SECURITY-PRIVACY.md`, repeated so writers see them here): "privacy
compliant", "GDPR-ready", "secure", "guaranteed", "reliable" or "production-ready" as marketing
claims; "complete attribution", "all platforms", "native" for configured-endpoint relays; anything
saying ClickTrail proves which click caused a sale, resolves identity across devices, optimizes
ads, or is a dashboard; "works with X" for an integration that has not run (section 3).

## 3. Evidence ladder and the words that go with it

Every claim about an integration or behaviour maps to a level in
`docs/reference/integration-capabilities.json` (`evidence_levels`) or to a run record in
`tools/qa/e2e/EVIDENCE-*.md`. Use the public wording for the highest level that is actually
recorded, and name the scope when it narrows the claim.

| Ledger level | What it means | Public wording | Never write |
|---|---|---|---|
| `source_present` | Code, route or adapter exists | "built", "in the code", "the integration exists" | "works with", "supports" without a qualifier |
| `synthetic_contract` | Unit tests or fixtures pass with stubs | "unit-tested" | "tested" alone (readers hear "on a real site") |
| `staged_e2e` | A disposable WordPress and browser stack passed | "tested end to end on a test site", "ran on a disposable test site" | "verified in production", "proven" |
| `provider_accepted` | A provider sandbox accepted the request | "accepted by <provider>'s sandbox" | "certified", "official" |
| `production_observed` | Seen on a deployed site with evidence | "seen working on a live site" | "guaranteed" |

Scope words that must travel with a claim when they apply: the gateway ("Store gateway only"),
the edition ("WPForms Lite", "free Forminator"), the run ("on an earlier release"), and the
browser ("not yet tested in Safari itself"). Say "not yet" for what has not run; do not leave it
out.

Current public test status (keep identical in `readme.txt`, `README.md`, `README.en.md` and
`README.pt-BR.md`; update all four when a run record changes it):

- Ran end to end on a disposable test site: Contact Form 7, Fluent Forms, WPForms Lite, Formidable
  Forms, Forminator, MetForm, SureForms, Easy Digital Downloads (Store gateway only), Ultimate
  Member, WooCommerce block checkout with a test cash-on-delivery order, and the signed Calendly
  webhook with a test payload. Contact Form 7 and the Calendly webhook run in CI on every change to
  `main` (`.github/workflows/e2e-attribution.yml`); the others ran on earlier releases (run records
  in `tools/qa/e2e/EVIDENCE-*.md`; the WooCommerce run is recorded in the ledger as a 1.9.0
  reproduction).
- Not yet run on a test site: Gravity Forms, Elementor Forms (Pro), Ninja Forms, Everest Forms,
  JetFormBuilder, Kadence Blocks Forms, WPForms Pro, the HubSpot and Typeform webhooks, a live
  Calendly booking, server-side delivery to a real collector, real payment gateways (Stripe,
  PayPal, Square), the classic (shortcode) WooCommerce checkout, consent platforms other than
  ClickTrail's own banner, one-click form field setup, the `ct_source_summary` field in a stored
  entry or email, Safari, and real cache or optimizer plugins.

## 4. Vocabulary

| Use | In | Instead of |
|---|---|---|
| campaign, "what the visitor arrived with" | user copy | acquisition context (fine in technical docs and the constitution) |
| first touch, last touch | everywhere | first-touch/last-touch as nouns, FT/LT |
| click ID (`gclid`, `fbclid`) | everywhere | click identifier, clickid |
| conversion: form submission, order, sign-up, booking | everywhere | lead event, touch event (internal) |
| configured: "only acts on the parts you turn on and set up" | everywhere; define once per page | enabled, active |
| WooCommerce | public copy | Woo (existing UI labels such as Woo Order Trace Lookup stay until renamed in the UI) |
| email | English copy | e-mail (pt-BR uses "e-mail") |
| server-side delivery; sGTM only after "server-side GTM (sGTM)" | public copy | relay, dispatch, intake (internal) |
| ClickTrail > Conversions, Settings > Forms > Form field setup | screen paths | "the conversions page", "the field tool" |

pt-BR: the English sentence is the source of meaning. Keep accents; keep code, field names, event
names and English UI labels that the admin shows in English (for example **Re-issue the
attribution cookie from the server**). Do not add or strengthen a claim in translation.

## 5. Which framework for which surface

| Surface | Framework | Shape |
|---|---|---|
| WordPress.org description, README intro, release note intro, launch post | ABT | The three beats in section 1, then the boundary line |
| FAQ answer | Answer first | "Yes." or "No.", the reason, the limit, the next step |
| Admin notice, error, empty state | PAS-lite | What happened, why if known, what to do next (a link or a button name) |
| Tutorial or setup step | BAB | Before (what is missing now), after (what they will see), bridge (the steps) |
| Email or social post about a release | But/Therefore chain | A real situation, the problem it caused, what changed, one action. No invented customers, quotes or numbers; label a hypothetical as an example |
| Changelog line | Effect first | "Type: what the user notices. Detail." (section 6) |

## 6. Formats and verified limits

WordPress.org `readme.txt` (checked 2026-12-11 against the WordPress.org readme parser,
`wordpress.org/public_html/wp-content/plugins/plugin-directory/readme/class-parser.php`, and
Plugin Check, `includes/Checker/Checks/Plugin_Repo/Plugin_Readme_Check.php`, both on their
`trunk` branches):

- The directory shows the readme title. The plugins API returned
  `ClickTrail – UTM Tracking & Lead Source for Forms & WooCommerce` for 1.15.0, whose header
  `Plugin Name` was different.
- Plugin Check warns `mismatched_plugin_name` when the readme title and the header `Plugin Name`
  differ. Change both together.
- Plugin Check warns `trademarked_term` when the name contains a restricted term such as
  "WooCommerce" outside the allowed patterns. It turns the name into a slug with
  `sanitize_title_with_dashes()` and then needs `-for-woocommerce`, `-with-woocommerce`,
  `-using-woocommerce` or `-and-woocommerce`, with the term nowhere else
  (`includes/Checker/Checks/Plugin_Repo/Trademarks_Check.php`). "&" is dropped from the slug, so
  "Forms & WooCommerce" fails and "Forms and WooCommerce" passes. Section 6 did not list this
  check when the 2026-12-11 title was chosen; a Plugin Check run caught it.
- Short description: 150 characters; longer text is cut (`trimmed_short_description`).
- Sections: 2,500 words each; Changelog and FAQ 5,000 words each; longer text is cut.
- Tags: the first 5 are used; `plugin` and `wordpress` are ignored.
- Upgrade notice: Plugin Check warns above 300 characters per version (it counts bytes, so keep
  them ASCII). Notices are matched by version, so an `= Unreleased =` notice must be renamed at
  release (`RELEASING.md`, step 2).
- Search impact: the title, short description and tags weigh most. Any change to them is an
  experiment; record it in the `ROADMAP.md` experiment section with a dated baseline.

Changelog lines:

- Types: New, Changed, Fix, Security, Privacy, Performance, Database, Docs, Notice, Tests.
- `readme.txt`: one line per thing a site owner notices. No file paths, class names, spec or test
  names. Put any test-status limit at the end of the line.
- `changelog.txt`: start with the same user-facing sentence, then add the technical detail
  (classes, hooks, tests, evidence files). Do not rewrite released entries.
- Upgrade notice: what changes for an existing site and whether they must do anything.

Example (same change, two files):

- `readme.txt`: `New: choose when a WooCommerce or Easy Digital Downloads purchase counts, under
  Events > Purchase counts when. Unit-tested; not yet run on a test site or with a real payment gateway.`
- `changelog.txt`: `New: choose when a purchase counts, when the order is paid or when the
  thank-you page loads. Conversion semantics (specs/014-conversion-semantics/): new attribution
  settings purchase_trigger ...`

A quick limit check before committing `readme.txt`:

```bash
python3 - <<'EOF'
import re
t = open("readme.txt", encoding="utf-8").read()
print("short description:", len(t.splitlines()[13]), "chars (max 150)")
for name, body in re.findall(r"^== (.+?) ==\s*$\n(.*?)(?=^== |\Z)", t, flags=re.M | re.S):
    print(f"{name}: {len(body.split())} words")
print("em dashes:", t.count("—"))
EOF
```

The short-description line number assumes the current header block (line 14); adjust it if header
lines are added.

## 7. Editorial checklist

Run this before merging any public copy change. Each item is pass or fail.

1. Every claim points to code, a test or an evidence file. Anything not yet run says "not yet".
2. Limits sit next to the claim they limit.
3. No causal claim, no banned word, no banned claim, no em dash.
4. Numbers, versions, screen names and field names were checked against the source, not memory.
5. `readme.txt`, `README.md`, `README.en.md` and `README.pt-BR.md` say the same thing (AGENTS.md
   asks for EN and pt-BR alignment); pt-BR has its accents.
6. The `readme.txt` limit check in section 6 passes, and the title matches the header
   `Plugin Name`.
7. Search words still present: `utm`, `utm tracking`, `gclid`, `lead source`, `attribution`,
   `WooCommerce`, form plugin names. Title, short description or tag changes are logged as an
   experiment in `ROADMAP.md`.
8. Read it as a site owner with no docs open: could they act on it?
9. A second reviewer (person or agent without the writer's notes) checked the claims against
   the code and evidence files.

## 8. Changes made on 2026-12-11

- `readme.txt`: title punctuation, short description, rewritten description (What you see,
  Start here, What it does, Consent and privacy, What it does not do, Integrations with a
  "What we have tested" paragraph), a per-plugin Form fields list, a merged caching FAQ, new FAQs
  on missing conversions and outbound data, the consent-mode FAQ without the internal audit
  reference, a private-window step in the setup test, the missing 1.16.0 changelog entry and
  upgrade notice, and an `= Unreleased =` user-facing summary.
- `clicutcl.php` header: `Plugin Name` matches the readme title, new `Description`, `Source`
  points to `https://github.com/vizuh/click-trail-handler`.
- `README.md`, `README.en.md`, `README.pt-BR.md`: same story and test status; the English
  reference keeps the technical detail and gains a form-field table; pt-BR accents restored.
- `changelog.txt`: plain-language lead sentences on the jargon-led Unreleased entries.
- Not changed: the slug, the tags (an experiment is running), the screenshot captions (they must
  describe the images in the WordPress.org SVN `assets/`, which were not reviewed here), released
  changelog entries, and in-product strings (section 9).

Open questions for the maintainer:

- The consent-mode FAQ used to warn about a legacy `require_consent` mismatch. In current code,
  `Consent::is_required()` and `is_required_for_queue()` read the Consent Mode settings, and
  `Attribution_Settings::is_consent_required()` has no callers, so the mismatch looks resolved,
  but `docs/MASTER-SPECIFICATION.md` (CT-051) still lists it as open. The new FAQ makes no claim
  either way. Confirm and update the specification.
- `changelog.txt` lists 1.16.0 separately from Unreleased, but `main` carries both. Decide which
  version ships the Unreleased work before renaming the readme's `= Unreleased =` headings.

## 9. In-product copy audit

An audit of the strings in `includes/`, `assets/js/` and `clicutcl.php` (1,046 translatable
strings) on 2026-12-11. The 2.0.0 admin reorganization applied row 23, rewrote all tab intros (row 22;
the new text is in `Admin::get_settings_app_tabs()`) and replaced the text of row 33 ("Most sites only need the
server-side transport card. Consent settings are on the Privacy tab.", because consent moved to its own Privacy
tab); the other rows are not applied yet. Applying them changes translatable
strings: the pt_BR and de_DE files in `languages/` (`.po`, `.mo`, `.json`) then show English for
those strings until they are retranslated, and the `.pot` must be regenerated. Do this in its own
pull request.

How far each row was checked: rows 1 to 21 were checked against the code on 2026-12-11 (the
string, and the behaviour the "Why" column describes). Rows 22 to 40 and section 9.4 come from the
audit and were not re-checked line by line, so confirm each one before changing it. Line numbers
are from 2026-12-11 and will drift; search for the string. Every row is a translatable string
except row 19, which is hard-coded English today.

### 9.1 Proposed rewrites

P1 means the text makes a false or unverified claim, or a destructive action is under-described.
P2 means jargon, inconsistency or a missing next step.

| # | Pri | Where | Current | Proposed | Why |
|---|---|---|---|---|---|
| 1 | P1 | `includes/admin/class-setup-wizard.php:262` | "You're set up" (Step 3 label) | "Review and save" | Shows before anything is saved. The Step 3 heading already says "Ready to save". |
| 2 | P1 | `class-setup-wizard.php:305`, `:311` | "We found %s and WooCommerce. ClickTrail will track form submissions and eCommerce sessions automatically." / "We found %s. ClickTrail will inject attribution data into your forms automatically." | "We found %s and WooCommerce. ClickTrail will save campaign data with your form entries and orders." / "We found %s. ClickTrail will save campaign data with your form entries." | ClickTrail saves data on orders, not sessions, and most form plugins need `ct_*` fields first. |
| 3 | P1 | `class-setup-wizard.php:315`, `:317`, `:319` | "We found WooCommerce. ClickTrail will store attribution on every order automatically." (same for Easy Digital Downloads) / "ClickTrail will capture UTMs and click IDs from every visitor automatically." | "We found WooCommerce. ClickTrail will save campaign data with your orders." / "ClickTrail will capture the UTMs and click IDs your visitors arrive with." | "Every" is false: nothing is saved when consent is required and not given, and order data is deleted after the retention period. |
| 4 | P1 | `class-setup-wizard.php:436` | "Needed for GA4 event forwarding. You can add this later in Settings." | "Optional. Only needed if more than one GA4 property runs on this domain. You can add it later under Settings > Capture." | The ID only picks which `_ga_` cookie supplies the GA4 session ID (`gaSessionCookieNames` in `assets/js/clicutcl-attribution.js`). No code forwards events with it. |
| 5 | P1 | `class-setup-wizard.php:488` | "ClickTrail captures click IDs automatically. Confirm which platforms you use so we can surface them in your form entries." | "ClickTrail captures click IDs from Google Ads, Meta and other platforms whenever your consent settings allow it. Nothing on this step changes your setup." | Step 2 answers are never saved: `handle_save()` does not read `run_paid_ads`, `run_google_ads` or `run_meta_ads`. Saving them or dropping Step 2 is a product decision (`SETUP-WIZARD-AUDIT-2026-12-11.md`). |
| 6 | P1 | `class-setup-wizard.php:505`, `:521` | "Captures GCLID and auto-tag parameters from every Google Ads click." / "Captures FBCLID from every Meta ad click." | "Captures the click IDs Google Ads adds to ad links (gclid, gbraid, wbraid)." / "Captures fbclid from Meta ad clicks." | "Every" ignores consent and admin QA mode. Parameter names are lowercase everywhere else. |
| 7 | P1 | `class-setup-wizard.php:586` | "Save to turn on capture. After that, each conversion and the campaign behind it appears on the Conversions screen." | "Save to turn on capture. After that, conversions and their campaign data appear on the Conversions screen." | "Behind it" implies the campaign caused the conversion. "Each" is false when consent blocks capture or a form still needs fields. |
| 8 | P1 | `class-setup-wizard.php:606` | "%s store attribution only after ClickTrail fields are added to each form. You can add them in one click per form." | "Forms built with %s save attribution only after ClickTrail fields are added. You can add them in one click per form." | With one plugin the verb does not agree ("WPForms store"). |
| 9 | P1 | `class-setup-wizard.php:637` | "I want more control &rarr; Switch to Advanced Mode" | "Open all settings without saving &rarr;" | A plain link to Settings. No Advanced Mode exists (`clicutcl_mode` is only ever written as `easy`), and leaving drops the wizard choices. |
| 10 | P1 | `includes/class-clicutcl-core.php:328` and the fallback in `assets/js/clicutcl-consent.js:48` | "We use cookies to improve your experience and analyze traffic." | "We use cookies to analyze traffic and for marketing, such as recording which ad or campaign brought you here." | Visitors see this banner, and "Accept All" grants analytics and marketing (`handleAccept` in `clicutcl-consent.js`). The final wording is the site owner's legal call; this only fixes the mismatch. |
| 11 | P1 | `assets/js/admin-settings-app.js:951` | "How long attribution data should be stored." | "How many days to keep campaign data. This is also the cookie lifetime, and ClickTrail deletes older data in daily batches, including the Conversions list and the campaign saved on orders and user registrations." | The setting drives deletion in `includes/utils/class-cleanup.php`, not only the cookie. The orders themselves stay. |
| 12 | P1 | `admin-settings-app.js:963` | "Safari shortens or purges cookies written by JavaScript. With this on, ... which Safari does not cap. ..." | "Safari can shorten cookies that JavaScript writes. With this on, the browser asks your server once to set the attribution cookie again, with the same value, lifetime and domain. Your cache or firewall must allow uncached POST requests to /wp-json/clicutcl/v2/cookie-refresh. Runs only with marketing consent when consent is required." | "Which Safari does not cap" is unverified: `tools/qa/e2e/EVIDENCE-2026-10-31.md` emulated the cap in Chromium. |
| 13 | P1 | `admin-settings-app.js:984` | "Adds a temporary token to preserve attribution across approved domains. No personal data is included." | "Adds a temporary token to links to approved domains. It carries the visitor's UTMs and click IDs, including Mailchimp's subscriber ID (mc_eid), and no form data." | `buildToken` in `clicutcl-attribution.js` includes click IDs and `mc_eid`, which are pseudonymous identifiers, so "no personal data" overclaims. UTM values are free text, so the proposal makes no promise about names or emails. |
| 14 | P1 | `admin-settings-app.js:1232` | "Purchase events are pushed in the browser and can also flow into ClickTrail's server-side delivery adapters when Delivery is enabled. When they count is set under Conversion semantics below." | "Purchases are pushed to the dataLayer in the browser and can also go to your collector when server-side delivery is on. Choose when a purchase counts under Conversion semantics below." | The second sentence is broken. If row 32 renames the card, update this reference too. |
| 15 | P1 | `admin-settings-app.js:1277`, per-platform help `:1106` | "Choose which advertising platforms should receive compatible event payloads." | "Mark the ad platforms your collector or GTM sends events to. These switches send nothing themselves; Diagnostics uses them to check your setup." | `events.destinations.*` is read only by the setup checklist and Diagnostics. |
| 16 | P1 | `admin-settings-app.js:1393`; option labels `:1396-1402` and `includes/admin/class-admin.php:522-534` | "Choose the format best suited to your receiving endpoint." | "Events always go to the Collector URL above, never straight to an ad platform. Pick the option your collector is set up to receive." | Every adapter posts the same event fields to the collector URL; the platform-named ones only set `schema_version` 2 and add a `collector` label (`includes/server-side/class-*-adapter.php`). Labels such as "Meta CAPI" read as direct connections; relabelling them is a product decision. |
| 17 | P1 | `admin-settings-app.js:1408`; network page `includes/admin/traits/trait-admin-pages.php:94`, `:98`, `:100` | Label "Share anonymous failure counts"; help "Only aggregated failure counts are shared. No payloads or personal data are included." | Label "Pass failure counts to custom code"; help "Passes failure counts and the site host name to the clicutcl_failure_telemetry_remote action for custom code. ClickTrail itself sends nothing off the site. No event contents or visitor data are included." | `includes/server-side/class-dispatcher.php` only fires a WordPress action, with `site_host`. Nothing in the plugin listens, so nothing is "shared", and "anonymous" is wrong. |
| 18 | P1 | `admin-settings-app.js:1420`, options `:1423-1425` | "Choose whether consent is always required, never required, or region-based." (Strict / Relaxed / Region-based) | "Choose whether ClickTrail waits for consent everywhere, only in the regions you list, or runs until a visitor declines." (Wait for consent / Allow until denied / Require consent by region) | "Never required" is wrong: in Relaxed mode a visitor who declines stops capture (`liveConsentAllows` in `clicutcl-attribution.js`). The three option strings already exist in `trait-admin-consent-mode.php`; fix the fuzzy pt_BR entry for "Wait for consent" first (9.5). |
| 19 | P1 | `class-admin.php:141` (Dashboard widget) | "(check mark) Detected" / "(cross mark) Not Detected (Visit site with UTMs)" | "Detected in this browser" / "Not set in this browser. Your logged-in admin visits do not set this cookie; test in a private window." | Hard-coded English. Logged-in admins are in QA mode and never get the attribution cookie, so the suggested test cannot work. The same widget has untranslatable values, prints "1 domains", and its "Run Full Diagnostics" link opens Site Health, not ClickTrail Diagnostics. |
| 20 | P1 | `includes/admin/class-clicutcl-woocommerce-admin.php:89` | "Direct" (Source column on the Orders list) | "Not recorded" | Shows whenever first-touch source and medium are empty: also without consent, without a tracked visit, after retention cleanup and after a purge. The Conversions screen already says "Not recorded" for this case. |
| 21 | P1 | `trait-admin-pages.php:433`; confirm dialog `class-admin.php:285` | "Purge local tracking data, including events, queue rows, and diagnostic buffers. This cannot be undone." | "Deletes the data ClickTrail has stored on this site: event logs, the delivery queue, the Conversions list, WhatsApp reference codes, and the campaign data saved on WooCommerce and Easy Digital Downloads orders and on user registrations. Settings are kept. This cannot be undone." | `ajax_purge_tracking_data` also clears the campaign data on orders and users. A destructive action should say what it deletes. |
| 22 | P2 | `class-admin.php:386`, `:392` | Events and Delivery tab intros ("...the unified event pipeline." / "Control privacy, server-side transport, and operational safeguards.") | "Set up browser events, Google Tag Manager, WooCommerce events and what counts as a conversion." / "Set consent rules and send events from your server to your own collector." | Jargon. |
| 23 | P2 | `class-admin.php:898`, `:899` | "...Enable cross-domain link decoration under Capture → Link Decoration..." | "...turn on Decorate outgoing links under Settings > Capture > Cross-domain attribution." | There is no "Link Decoration" section. |
| 24 | P2 | `class-admin.php:861` | "Server-side delivery is on, but the collector URL still needs review." | "Server-side delivery is on, but no collector URL is set. Add one under Settings > Delivery." | No next step. It only shows when the URL is empty. |
| 25 | P2 | `class-admin.php:850`, also `:825`, `:826`, `:836` and `admin-settings-app.js:446` | "Enable the browser event pipeline before relying on dataLayer and canonical intake." | "Turn on browser events under Settings > Events if you use ClickTrail page, click or form events." | Checklist jargon: pipeline, intake, CMP, rollout. |
| 26 | P2 | `admin-settings-app.js:975` | "Append attribution parameters to approved links." | "Add campaign values and click IDs to links that go to your other subdomains and to the domains listed below." | Says what it touches. |
| 27 | P2 | `admin-settings-app.js:1034` | "Client-side capture fallback" / "Recommended for cached or highly optimized pages." | "Fill form fields in the browser" / "The browser fills the hidden ClickTrail form fields instead of relying on values in cached HTML. Recommended with page caching or optimization plugins." | The help never says what the setting does, and the setting has six names (9.3). |
| 28 | P2 | `admin-settings-app.js:1041` | "Replace existing attribution values" / "Use newly detected values even if attribution was already stored." | "Overwrite existing form field values" / "Write campaign values into matching form fields even when a field already has a value, such as one set by another plugin." | Inaccurate: it only affects form fields that hold a value ClickTrail did not write; stored attribution is untouched. |
| 29 | P2 | `includes/admin/class-form-field-connector.php:181`, also `:166` | "Connected: added %d hidden ClickTrail fields. They render empty and are filled when the form is submitted." | Use `_n()`: "Connected: added %d hidden ClickTrail field. It stays empty until the form is submitted." / "...fields. They stay empty until the form is submitted." | "added 1 ... fields". |
| 30 | P2 | `admin-settings-app.js:1071` | "Accept attributed submissions from supported providers without exposing raw engineering controls." | "Receive form submissions from outside tools through signed webhooks." | Filler. The webhooks are runtime-unverified, so the proposal drops "supported". |
| 31 | P2 | `admin-settings-app.js:1122`, also `:1131`, `:1156`, `:1243` | "ClickTrail uses one unified event pipeline behind the scenes..." | "Turn on only the event features you use." | Describes internals. |
| 32 | P2 | `admin-settings-app.js:1254`, also `:1232` and `includes/admin/class-sitehealth.php:59` | "Conversion semantics" | "What counts as a conversion" | Jargon. `changelog.txt` (Unreleased) names this card: update it in the same pull request. `readme.txt` names only the setting, Purchase counts when. |
| 33 | P2 | `admin-settings-app.js:1366` | "Delivery controls cover transport, consent, queue health, and the safeguards that keep outbound tracking reliable..." | "Set consent rules here, and send events from your server to your own collector. Most sites only need the Privacy & consent card, plus the server-side card if they use a collector." | "Keep outbound tracking reliable" claims an outcome nobody has measured. |
| 34 | P2 | `admin-settings-app.js:1380`, `:1381` | "Server-side transport" / "Route events through your own collector endpoint when you need a more durable delivery path." | "Server-side delivery" / "Send events from your server to your own collector, such as a server-side GTM container." | One feature, three names; "more durable" is not measured. |
| 35 | P2 | `admin-settings-app.js:1419` | "Gate attribution and event collection until consent requirements are satisfied." | "Make attribution and event collection follow visitor consent, using the behavior and source set below." | Jargon. |
| 36 | P2 | `admin-settings-app.js:1432`, option `:1436` | "Which consent platform ClickTrail should listen to. ClickTrail buffers landing-page attribution to sessionStorage before consent resolves..." | "The consent banner ClickTrail listens to. Until the visitor decides, ClickTrail keeps landing-page campaign data in the open tab only, so the first touch is kept if consent is given on a later page." Option "ClickTrail plugin" becomes "ClickTrail built-in banner". | Jargon. To check: with consent mode on, ClickTrail's own banner may also load on a site that uses another consent platform (`class-clicutcl-core.php:304`). |
| 37 | P2 | `admin-settings-app.js:1445` | "How long ClickTrail should wait for a consent signal before continuing." | "How long to wait for your consent banner to answer. If no answer arrives, ClickTrail treats consent as denied where consent is required, and as granted elsewhere." | Says what happens at the timeout. |
| 38 | P2 | `admin-settings-app.js:664`, also `:637`, `:688`, `:730`, `:740` | "Failed to save settings." | "Settings were not saved. Reload the page and try again." | No next step. Showing the server's own message would help more (a code change). |
| 39 | P2 | `includes/admin/class-conversions-page.php:346`, also `:183` | "Conversions recorded before this screen existed are listed when ClickTrail stored them in its touch-event table (since version 1.9.0)..." | "Only conversions saved since ClickTrail 1.9.0, and within the retention period, are listed. Older ones may still have campaign data in the form entry or order." | Jargon on the first-run screen. "Keep their attribution" is not always true after retention cleanup. |
| 40 | P3 | `class-sitehealth.php:192`, also `:190` | "Test by visiting a page with ?utm_source=test." | "ClickTrail does not set this cookie while you are logged in as an admin. To test capture, open your site with ?utm_source=test in a private window, then check the Conversions screen." | Same cause as row 19. |

### 9.2 Em dashes in user-facing strings

- `trait-admin-pages.php:348`: "...Treat it like a credentials file (em dash) store and share it accordingly." Proposed:
  "...in plaintext. Store and share it as carefully as a password file."
- `includes/admin/traits/trait-admin-diagnostics-ajax.php:940` and `:951`: "NitroPack detected (em
  dash) check JS postpone exclusions" and the FlyingPress twin. Use a colon. The detail at `:941`
  uses `--` as a dash; use a colon there too.
- `includes/admin/class-gtm-lead-magnet.php:118`: "Free GTM Starter Kit (em dash) pre-wired for
  ClickTrail". Proposed: "Free GTM starter kit for ClickTrail". (This file is not in the
  WordPress.org build.)
- `class-clicutcl-woocommerce-admin.php:68`: an em dash as an empty-cell glyph with no
  screen-reader text. Reuse the pattern in `includes/admin/class-conversions-list-table.php:198`
  (hidden glyph plus "Not recorded").

None of the banned or hype words (compliant, secure, guarantee, production-ready, seamless,
powerful, robust, simply, easily, unlock, leverage) appears in user-facing text. "Secure" appears
only as a cookie attribute in code.

### 9.3 One name per concept

| Concept | Use | Variants found today |
|---|---|---|
| Click ID | "click ID"; parameter names in lowercase (gclid, fbclid) | "Click-ID", "click-ID", "GCLID", "FBCLID" |
| First and last touch | "first touch", "last touch"; hyphenate only before a noun | "First Touch", "First-touch &amp; last-touch" |
| Consent mode | "consent mode" for ClickTrail's setting; "Google Consent Mode" only for Google's feature | "Consent Mode" |
| Thank-you page | "thank-you page" | "Thank You page" |
| dataLayer | "dataLayer" | "data layer" |
| WooCommerce | "WooCommerce" | "Woo" |
| Formidable Forms | "Formidable Forms" | "Formidable" |
| GA4 ID | "GA4 measurement ID" | "GA4 Measurement ID" |
| Meta | "Meta", with "fbclid" for the parameter | "Facebook Click ID", "Meta / Facebook Ads" |
| Encryption setting | "Encrypt saved secrets" | "Encrypt secrets at rest" |
| Browser form filling (one setting) | One label everywhere: today's Settings label, or row 27's | "Client-side capture fallback", "Form Capture Fallback", "client fallback", "JS injection", "client-side fallback" |
| Server-side delivery | "server-side delivery", "collector URL" | "Server-side transport", "Server-side Sending", "collector endpoint" |
| Server-side GTM | "server-side GTM (sGTM)" on first use, then "sGTM" | "Server GTM" |
| Capture vs tracking | "capture" | "UTM tracking: ON", "attribution tracking" |
| Navigation paths | "Settings > Tab > Card" with the real labels | "Capture → Link Decoration", "Settings → Delivery → Privacy & consent" |
| Label casing | Sentence case; capitalize only screen and product names ("Save Changes" can stay, it matches WordPress core) | "Needs Review", "Setup Checklist", "Run Preview Checks", "Accept All", "Purge Tracking Data" |
| Look up | "Look up" for the verb, "lookup" for the noun | "Lookup Order", "Lookup an order" |
| Spelling | US English | "behaviour", "labelled" in admin strings |

### 9.4 Smaller items

- `class-setup-wizard.php:550` and the other "...: ON" summary lines: shouting caps, and
  "tracking" where the wizard says "capture" elsewhere. Suggest "UTM capture: on".
- `class-setup-wizard.php:617` and `:619`: one sentence split into two msgids around a `<code>`
  element, so translators cannot reorder it. Merge into one msgid with a `%s`.
- `assets/js/wizard.js:52`: the "GA4: " prefix is not translatable, and an invalid GA4 ID only
  turns the field red, with no message.
- `class-admin.php:895`: the cross-domain "ready" detail is about 75 words. Halve it.
- `admin-settings-app.js:1143`, `:1149`, `:1234`, `:1237`, `:1238`, `:1257`, `:1264`, `:1266`:
  help texts that show backticks literally.
- `class-admin.php:114`: the encryption notice calls the setting "Encrypt secrets at rest"; its
  label is "Encrypt saved secrets".
- `trait-admin-diagnostics-ajax.php:65`: "ClickTrail Audit detected PII risk on your Thank You
  page. Your tracking may be deactivated by Google." This is alarmist and names an "Audit" feature
  that does not exist. Nothing in current code seems to set the option that triggers it (to check).
- `class-gtm-lead-magnet.php:121` ends with "Import once, fill in your IDs, done.", but a real GTM
  import has not been run.
- `includes/admin/class-review-request.php:159`: filler. Suggest "ClickTrail has recorded an
  attributed conversion. If it helps you, please leave a review on WordPress.org."
- `trait-admin-pages.php:378`, `:400`, `:748`: "Lookup" used as a verb.
- `includes/admin/class-log-list-table.php:199` "No logs found.": add the next step (turn on debug
  logging and repeat the action).
- `includes/Modules/consent-mode/class-wp-consent-api-cookies.php:104-132`: visitors see these
  cookie purposes in consent-platform cookie lists, and they use internal terms such as "landing-page
  campaign signals promoted on the next page".
- `trait-admin-pages.php:347` "Export or restore the five main ClickTrail option stores through
  privileged server-side actions.": jargon.
- `class-conversions-page.php:331` and `class-setup-wizard.php:617` say your own logged-in admin
  visits "are not tracked". In admin QA mode the browser keeps the campaign for the open tab and
  can still fill a form, so a test from the admin browser may store it. Say "do not set the
  attribution cookie" instead.

### 9.5 Behaviour found while checking the copy

Copy alone cannot fix these. They need code changes in their own pull requests.

- **The plaintext-secrets warning never shows (checked).** `display_encryption_notice()` in
  `class-admin.php` only renders when the screen ID contains `click-trail`, but ClickTrail's
  screens are registered as `clicutcl-*` (for example `toplevel_page_clicutcl-settings`). So an
  admin who turns on "Encrypt saved secrets" on a server without OpenSSL AES-256-GCM is never told
  that secrets are stored in plaintext. `class-gtm-lead-magnet.php` uses the same check.
- **Rejected settings are reported as saved (checked).** `ajax_save_admin_settings()` always
  answers "Settings saved.", while the cookie-domain and endpoint-URL sanitizers in
  `class-admin.php` report problems through `add_settings_error()`, which the AJAX save never
  reads.
- **A Diagnostics link is stripped (checked).** The finding at
  `trait-admin-diagnostics-ajax.php:1241` contains an "Edit form" link, but
  `trait-admin-pages.php:715` runs `sanitize_text_field()` on the detail, so the link shows as
  plain text.
- **Settings with no effect (checked).** Wizard Step 2 answers and the "Advanced Mode" link (see
  `SETUP-WIZARD-AUDIT-2026-12-11.md`), the Events destination switches (read only by Diagnostics
  and the checklist), and "Use native platform adapters" (`connector_native` has no runtime
  reader).
- **Two wrong pt_BR entries (checked).** `languages/click-trail-handler-pt_BR.po` has fuzzy,
  mistranslated entries for "Wait for consent" ("Privacidade e consentimento") and "ClickTrail
  built-in banner" ("plugin ClickTrail"). Fix them before reusing those strings (rows 18 and 36).
- **Site Health keeps recommending the form fallback (from the audit, not re-checked).** The
  caching test in `class-sitehealth.php` does not check whether the fallback is already on.
