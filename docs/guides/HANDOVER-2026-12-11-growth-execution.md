# Handover: growth execution, 2026-12-11

Branch `claude/focused-lamport-r5dknl`, based on `main` @ `95172ec`. Nothing is merged or released.

## A. Executive summary

**Implemented (P0):**

- Free `ClickTrail > Conversions` screen: recent trusted conversions with date, type, integration, first and last touch
  source / medium / campaign, landing path and attribution status; filters (date, integration, type, status, search),
  pagination, guided empty states.
- CSV export of the same rows (capability and nonce checked, formula-injection safe, no click or visitor IDs).
- Touch-events schema 6 (`intake`, `integration`, `landing_path`, index) so the screen can tell server-side conversions
  from browser-posted ones and show the integration and landing page.
- One-time WordPress.org review request after the first trusted attributed conversion (ClickTrail screens only,
  permanent dismissal, no outbound request, no incentive).
- Setup wizard: saves before showing success, opens the Conversions screen, lists form plugins that still need fields.
- WordPress.org tag `utm` replaces `woocommerce` (takes effect only with a release).
- Roadmap and master specification record decisions A–E; M12 now covers advanced reporting only.
- Audits turned into docs: integration verification matrix, lifecycle contract review, HandL migration spec, wizard audit.

**Customer problem solved:** after setup, a site owner can see in one place which campaigns produced conversions,
without Pro, GA4 or a spreadsheet, and can prove the plugin works with a test URL.

**Incomplete:** wizard step 2 answers are still unused; unattributed form submissions are not listed (they are never
dispatched); the CI E2E harness does not yet cover the Conversions screen; lifecycle endpoint issues found in the audit
are not fixed; HandL detection is spec only; PHPStan and PHPCS could not be run here.

**Ready for human review:** yes, see F.

## B. Code and architecture

- Branch: `claude/focused-lamport-r5dknl`. Pull request: see the PR opened from this branch (draft until reviewed).
- Commits (oldest first): schema 6; Conversions screen, export and review request; setup wizard; readme/changelog;
  docs; QA evidence; this handover.
- New files: `includes/admin/class-conversions-page.php`, `class-conversions-list-table.php`,
  `class-conversions-query.php`, `class-review-request.php`; tests `ConversionsQueryTest`, `ReviewRequestTest`,
  `TouchEventsConversionFieldsTest`, `SetupWizardCompletionTest`.
- Changed runtime files: `includes/database/class-installer.php` (DB_VERSION 6, columns, index, uninstall option),
  `includes/database/class-touch-events-store.php` (new columns), `includes/server-side/class-dispatcher.php`
  (optional `$intake`, `$integration` arguments), `includes/api/class-tracking-controller.php` (passes `browser`,
  `webhook` + provider, `lifecycle`), `includes/integrations/class-woocommerce.php` (`platform: woocommerce` in purchase
  meta), `includes/admin/class-setup-wizard.php`, `clicutcl.php` (boots the two admin classes).
- Database: `wp_clicutcl_touch_events` gains three nullable columns and one index through the existing dbDelta upgrade.
  Old rows keep NULLs. No data backfill. No new table.
- New dependencies: none.
- Architectural decisions:
  - Trust is a server-set column (`intake`), not the payload's `source_channel`, because `/events/batch` accepts
    `lead`, `sign_up` and `book_appointment` from any visitor.
  - All SQL lives in `Conversions_Query`; the list table and page only render.
  - Export uses keyset batches (`id < last`) instead of OFFSET, capped at 50 000 rows.
  - `landing_path` stores the path only; query strings can carry click IDs or personal data.

## C. Test evidence

| Command | Result |
|---|---|
| PHPUnit full suite (`tools/phpunit.phar` 9.6.39, PHP 8.3.6) | OK, 1315 tests, 5755 assertions (baseline before the branch: 1260 OK) |
| `npm run smoke` | passed |
| `npm run test:attribution`, `test:consent`, `test:admin` | passed (baseline and final branch) |
| `php -l` on changed PHP | clean |
| `tools/qa/quality-ratchet.js` | **fails by one**: `phpcs:ignore/disable` 250 → 251 (see Quality exception in the PR) |
| `tools/qa/check-typing-policy.php` | fails, **identically on the base commit** (pre-existing `strict_types` files); no new violations |
| `tools/qa/touch-events-db.test.php` (disposable DB) | PASS with schema 6 |
| PHPStan, PHPCS | **blocked**: Composer could not download from GitHub in this environment; CI will run them |
| Real-WordPress run (WordPress 7.2, MariaDB 10.11, CF7 6.2.6, Chromium) | see `tools/qa/e2e/EVIDENCE-2026-12-11-conversions.md`: upgrade v5 → v6, capture, consent denied/granted, screen render, filters, CSV (Unicode, formula escaping, no click ID), bad nonce 403, subscriber 403 on screen/export/review action, review dismissal, browser-intake spoof not listed, browser pre-emption replaced by the trusted write, privacy export columns, duplicate event stored once, 100 000-row timing |

Runtime-verified integrations: **Contact Form 7 only** (local, not CI). WooCommerce, EDD, Gravity Forms, the webhooks
and every other adapter are covered by unit tests for the new columns but were not run against a real install here.
Screenshot of the screen: produced during the run (not committed; reproducible with `tools/qa/e2e/conversions/admin.js`).

## D. Product decisions

- Changed: decision A moves row-level conversion visibility (list, filters, CSV) to free now. Decision B keeps
  aggregates, charts, revenue by channel, FT vs LT comparison, rates, cohorts and LTV behind the M12 gate.
- M12 interpretation: M12 still decides advanced reporting and requires data-quality and ownership evidence. The free
  list does not count as passing M12 and does not show totals or rates.
- Free vs Pro: privacy controls stay free (E); no feature needs an external account (D); new integrations need demand
  evidence (C).
- Deliberately not built: dashboards and charts, multi-touch models, HandL import, new integrations, AI features, any
  telemetry or phone-home, listing unattributed submissions, wizard step-2 rework.

## E. Risk register

| Area | Risk | Mitigation / status |
|---|---|---|
| Security | CSV opened in a spreadsheet could execute formulas from UTM values | Leading `= + - @ \t \r \n` (and full-width forms, after spaces) prefixed with `'`; tested in unit and runtime |
| Security | Visitors posting fake conversions through `/events/batch` | Stored with `intake=browser`, not listed; runtime check through the dispatcher (not through the REST route) |
| Security | Visitor pre-empting a trusted event ID to hide a real conversion (found in review) | Fixed: a trusted write replaces a browser row with the same key; unit and real-DB checks. Uses `VALUES()` in `ON DUPLICATE KEY UPDATE`, deprecated (still supported) in MySQL 8.0.20+ |
| Migration | Failed schema-6 ALTER on a very large table pauses all touch writes until the hourly retry succeeds | Existing design of the version gate; not changed here |
| Performance | COUNT and DISTINCT integration queries scan all trusted rows per page view | Not cached yet; acceptable at 100 000 rows locally |
| Security | Lifecycle endpoint: setting not enforced, no rate limit, token hashed into `event_id` | Pre-existing, **not fixed**; documented in `docs/reference/LIFECYCLE-CONTRACT-REVIEW.md`; separate task suggested |
| Privacy | UTM values can contain personal data and now appear in a CSV | Admin-only, documented in SECURITY-PRIVACY; no new data collected; retention/erasure unchanged |
| Privacy | Full landing URLs could leak click IDs | Only the path is stored |
| Migration | dbDelta fails to add columns on some hosts | Table is reported not ready and touch writes pause (existing behaviour); Conversions shows the storage empty state; migration verified locally only |
| Migration | Spec 011 planned `DB_VERSION` 6 | It must now use 7; noted in the lifecycle review |
| Performance | Search and status filters scan many rows (about 350 ms on 100 000 rows locally); 50 000-row export about 6 s | Index added for the main path; export capped; runbook advises date filtering on slow hosts |
| Compatibility | Third-party code calling `Dispatcher::dispatch()` | New arguments are optional with defaults; no signature break |
| WordPress.org | Review notices are a common guideline complaint | Shown only on ClickTrail screens, once, dismissible, no incentive, expires after 14 days |
| WordPress.org | Tag change could lose WooCommerce discovery | Baseline and rollback criterion recorded in ROADMAP.md |
| Release | Stable tag `1.16.0` vs live `1.15.0` | Not touched; no release made |

## F. Release readiness

**Ready for review.** Not ready for release consideration until CI (PHPStan, PHPCS, the E2E job) passes, the quality
exception is accepted or removed by a maintainer, and at least WooCommerce is run once against a real store.

## G. Next actions

1. **Run CI and resolve PHPStan / PHPCS findings.** Blocker: not runnable here. Acceptance: quality-gates workflow green
   except the labelled ratchet exception. Files: the four new `includes/admin/class-*.php`.
2. **WooCommerce runtime check.** Acceptance: a paid test order appears on the Conversions screen with
   `integration=woocommerce`, value and currency, and in the CSV; evidence file under `tools/qa/e2e/`. Harness:
   `tools/qa/e2e/woo-privacy-ci.sh` as a starting point.
3. **Add the Conversions checks to the CI E2E job.** Acceptance: `tools/qa/e2e/ci.sh` asserts one touch-events row with
   `intake=server`, `integration=contact-form-7` after its CF7 submit, and that `admin.php?page=clicutcl-conversions`
   lists it. Reference: `tools/qa/e2e/conversions/admin.js`.
4. **Lifecycle endpoint hardening** (separate PR). Acceptance: tests that fail on base for the disabled setting, the
   rate limit and token-free `event_id`. File: `includes/api/class-tracking-controller.php`.
5. **Wizard step 2.** Decide: remove it or store its answers. Acceptance: no question whose answer is discarded.
   File: `includes/admin/class-setup-wizard.php`; audit in `docs/guides/SETUP-WIZARD-AUDIT-2026-12-11.md`.
6. **Measure the tag experiment** 14 and 28 days after the release that carries it, with the same API queries as the
   baseline in ROADMAP.md; apply the rollback criterion recorded there.
7. **HandL read-only detection** (P2). Acceptance per `docs/guides/HANDL-MIGRATION-SPEC.md`: detect, report, never
   modify HandL data.
