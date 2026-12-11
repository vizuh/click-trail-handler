# Runtime evidence: Conversions screen, CSV export, review request, schema v6 (2026-12-11)

What ran: a throwaway local WordPress (no pod; this session had no Docker Hub access) with the branch code copied into
`wp-content/plugins/click-trail-handler`. Scripts are in `tools/qa/e2e/conversions/`. They are reference scripts, not a CI
harness: they assume the local paths, users and Contact Form 7 page described below. Every claim is limited to what these
scripts observed.

## Environment

| | |
|---|---|
| WordPress | 7.2 |
| PHP | 8.3.6 (built-in server, `PHP_CLI_SERVER_WORKERS=6`, `router.php`) |
| Database | MariaDB 10.11.14 |
| Contact Form 7 | 6.2.6 (a `/contact/` page with the default form) |
| Browser | Chromium 158.0.8127.88 via Playwright; desktop UA and `navigator.webdriver` masked (ClickTrail skips automated browsers by design, as in the pod harness) |
| Debug | `WP_DEBUG`, `WP_DEBUG_LOG` on; `debug.log` scanned |
| Outbound | No destinations configured, no real conversions sent, no external requests made by the checks |

## Upgrade path (DB v5 to v6)

1. Base code (`95172ec`, DB v5): one CF7 submission after `?utm_source=e2e-google&utm_medium=cpc&utm_campaign=pre-upgrade&gclid=…`
   stored exactly 1 `form_submission` row with the right first and last touch.
2. Branch code loaded: `clicutcl_db_version` moved to 6; `intake`, `integration`, `landing_path` and key
   `blog_event_created` were added; the pre-upgrade rows were kept (`intake` NULL).

## Capture (branch code)

| Journey | Result |
|---|---|
| `utm_campaign=Promoção verão =1+1` then CF7 submit | row `intake=server`, `integration=contact-form-7`, `landing_path=/`, campaign stored as correct UTF-8 |
| `utm_source=newsletter&utm_campaign=dec-digest` | row, status Attributed (source plus campaign) |
| `utm_source==cmd&utm_medium=+email&utm_campaign==HYPERLINK("http://x.test")&gclid=E2E-SECRET-GCLID-123` | row stored with the raw values |
| No UTMs | **no row**: the form adapters skip dispatch when attribution is empty (existing behaviour in `class-abstract-form-adapter.php`). Unattributed form submissions therefore do not appear on the screen. |
| Consent mode on, `ct_consent` denied before landing | no attribution cookie, no row |
| Consent mode on, `ct_consent` granted before landing (control) | row stored |

The consent-denied case stops at browser capture, so this run does not exercise the separate store-level consent gate in
`Touch_Events_Store::record()`; unit tests cover that gate.

## Admin screen and export (`admin.js`, 22 of 22 checks passed)

- `ClickTrail > Conversions` renders for an administrator with heading "Conversions" and 5 rows (3 branch rows plus the 2
  legacy `form_submission` rows, which count as trusted).
- Unicode campaign rendered; the formula-like values rendered as escaped text; the click ID `E2E-SECRET-GCLID-123` appears
  nowhere in the HTML; integration shows "Contact Form 7"; legacy rows show "Not recorded".
- Search filter `dec-digest` narrows the list to 1 row.
- Export CSV: UTF-8 BOM; header `conversion_id,created_at_utc,conversion_type,integration,attribution_status,ft_source,…`;
  Unicode preserved; `'=cmd`, `'+email`, `"'=HYPERLINK(""http://x.test"")"` escaped; no click ID; no visitor or session
  column; 5 data rows.
- Export with a bad nonce as administrator: HTTP 403.
- Subscriber: Conversions screen 403, export 403 (no CSV body), review-request action 403.
- Review request: notice shown on the Conversions screen after an attributed conversion; Dismiss stores
  `{"state":"dismissed",…}`; the notice is gone on reload. It did not show on the Dashboard (checked after dismissal only,
  so this run does not prove absence on non-ClickTrail screens before dismissal; the unit tests cover the screen check).
- The "Leave a review" link was not followed (it redirects to wordpress.org).

## Trust and deduplication (`server-checks.php`, real DB through `Dispatcher::dispatch_from_v2`)

- A `lead` dispatched with intake `browser` and a payload claiming `source_channel=server` was stored with `intake=browser`
  and is **not** listed by `Conversions_Query::page()` (total 0 for its campaign).
- The same trusted `lead` event dispatched twice stored 1 row (unique `blog_id, event_key`).
- This calls the dispatcher directly; it does not go through the REST browser route (that route needs the v2 browser
  pipeline flag and a signed token, which this run did not set up).

## After review fixes (same day)

- `preempt-check.php`: a browser `sign_up` with event ID `um_registration_e2e_<n>` stored `intake=browser`; the
  server dispatch with the same ID then replaced it in place (same row id, `intake=server`, `integration=ultimate-member`,
  genuine campaign); a second browser post left the trusted row unchanged. MariaDB 10.11, no SQL error.
- Personal-data export of a touch row returned `Landing Page Path`, `Integration` and `First Touch Source`.
- `admin.js` rerun: 23 of 23 (adds an expired filter link check: filters dropped, warning shown; CSV rows equal
  rows on screen, 9).

## Query timing (`bench.php`, 100 000 synthetic rows, about 53 000 trusted conversions)

| Query | Time |
|---|---|
| page 1 + page 200, no filters | 79 ms |
| search `camp-7` (LIKE on four columns) | 342 ms |
| status `unattributed` | 380 ms |
| date range (5 days) | 31 ms |
| `each()` over the 50 000-row export cap | 6.1 s |
| `has_attributed_conversion()` | 0.7 ms |

`EXPLAIN` of the unfiltered page uses the `created_at` index with `Using where`. One local machine, one run, warm cache:
these are indications, not guarantees. A 50 000-row export on a slow host may approach a 30 s PHP time limit.

## debug.log

No warnings, notices or deprecations from the plugin. The only entries are from a mistyped call in the benchmark script
itself (`each()` without its callback), fixed and rerun.
