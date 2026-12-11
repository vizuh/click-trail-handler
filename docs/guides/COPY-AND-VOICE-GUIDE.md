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
| WordPress.org title and plugin header `Plugin Name` | ClickTrail: UTM Tracking & Lead Source for Forms & WooCommerce | must match each other (section 6) |
| WordPress.org short description | See where your leads and orders came from: UTMs and ad click IDs (gclid, fbclid) saved with form entries and WooCommerce orders. Consent-aware. | 150 characters; this one is 143 |
| Plugin header `Description` (wp-admin Plugins screen) | See where your leads and orders came from. Saves the UTMs, ad click IDs and referrer a visitor arrived with on form entries and WooCommerce orders. Consent-aware, with optional dataLayer events and server-side delivery. | none |

Why these choices:

- The title keeps the exact words that rank today (`utm tracking` #25, `lead source` #15 in the
  2026-12-11 API baseline in `ROADMAP.md`); only the en dash became a colon. A new title would
  reset that and confound the tag experiment. The header `Plugin Name` used to differ
  ("UTM, Click ID & Ad Tracking (with Consent)"), which Plugin Check reports as
  `mismatched_plugin_name`.
- The old short description promised "every form entry". That is not true: a form needs `ct_*`
  fields (except Fluent Forms and Ninja Forms), and nothing is stored without attribution or the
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

Claims never allowed (from the constitution, repeated so writers see them here): "privacy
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
  Calendly booking, real payment gateways, Safari, and real cache or optimizer plugins.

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
  Events > Purchase counts when. Not yet tested with a real payment gateway.`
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

See the table below. Applying any of these rewrites changes translatable strings: the pt_BR and
de_DE files in `languages/` (`.po`, `.mo`, `.json`) then show English for those strings until they
are retranslated, and the `.pot` must be regenerated. Do this in its own pull request.
