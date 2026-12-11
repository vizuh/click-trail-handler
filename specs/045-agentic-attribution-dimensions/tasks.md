---

description: "Task list for 045-agentic-attribution-dimensions"
---

# Tasks: interaction_type and conversion_origin dimensions with provenance

**Input**: [spec.md](spec.md), [plan.md](plan.md)

**Prerequisites**: spec 040 merged into the base branch. "Base" below means that branch (`main` @ `5a77d42` plus 040).

**Tests**: required. Each test task says whether it passes or fails on the base and why.

**Organization**: by user story. US1 (classifier) has no dependency on the storage work; US2 to US4 depend on US1.

**Task IDs**: T001 to T027 keep the meaning they had before the review, because the review findings cite them. T028 to T040 were added by the review and sit in the phase they belong to, so the numbers are not in order.

## Format: `[ID] [P?] [Story] Description. — files`

- **[P]**: different file, no dependency on an unfinished task
- **[Story]**: US1 to US4 from spec.md

## Quality gates (apply to every task)

- No new `phpcs:ignore` / `phpcs:disable`, `@phpstan-ignore`, PHPStan baseline entry, `ignoreErrors` rule, `markTestSkipped` or `markTestIncomplete`. `npm run quality:ratchet` must report no growth.
- No new SQL statement in any PHP file under `includes/`. The only SQL text edits are the four DDL lines in `Installer` and the four column names appended, when the marker is set, to the existing select lists of `Conversions_Query` and `Privacy_Handler::export_touch_events_items()`.
- No `$_SERVER` read outside `Bot_Request`. No new hook, filter, transient, route or setting. One new option: `clicutcl_touch_events_provenance_ready`.
- No `apply_filters()` result may reach `Interaction_Classifier::classify()`.
- Not edited: `tests/bootstrap.php`, `tests/unit/ConversionsQueryTest.php`, `tests/unit/TouchEventsConversionFieldsTest.php`, `tests/unit/UninstallCompletenessTest.php`, any file under `includes/Services/`, `includes/Abilities/`, `includes/CLI/`, `docs/reference/agent-operations/`, `includes/integrations/class-edd.php`, `assets/js/clicutcl-attribution.js`, `clicutcl.php`, `includes/class-clicutcl-core.php`, readmes, `docs/README.md`, `docs/architecture/CODE-MAP.md`, `docs/architecture/PLUGIN-OVERVIEW.md`, `docs/reference/REST-API.md`, the version constants.
- Edits to existing tests are exactly three lines (T009, T029), each a requirement change named in the PR description.
- A failing gate means the change is wrong: fix the code, not the gate.

---

## Phase 1: Setup

- [X] T001 Read, as merged on the base: `includes/Services/` conversions service (confirm it reads the row keys `interaction_type`, `interaction_provenance`, `conversion_origin`, `conversion_origin_provenance`, clamps them, and returns `unknown` when a key is absent from the row); `includes/api/class-tracking-controller.php` batch route (confirm unknown `meta` keys reach `Dispatcher::dispatch_from_v2()`; if they are stripped, the declared path is reachable only from in-process callers: record that in `DATA-MODEL.md` in T019 and keep the rules as specified); every caller of `Installer::maybe_upgrade()` and `Installer::run()` (`includes/server-side/class-queue.php:89` and `:688`, `clicutcl.php:147`, and any added since); every reader of `Installer::DB_VERSION` outside the installer (`class-touch-events-store.php`, `class-conversions-query.php`, and any added by 040); the five destination adapters other than sGTM and generic collector (confirm none forwards `meta` wholesale); `includes/tracking/webhooks/class-hubspotwebhookadapter.php` (what its events represent, for plan Open question 3). If 040 uses different row keys or fails on an absent key, stop and raise it against 040; do not edit `includes/Services/`. If 040 added a reader that compares with `DB_VERSION` to decide whether conversions are recorded, raise it (spec Review decisions, hand-over to 040).
- [X] T002 Run `composer test`, `composer phpstan`, `composer phpcs`, `composer phpcompat`, `npm run smoke` and `npm run quality:ratchet` on the base and record the results.

---

## Phase 2: User Story 1 - Ceiling rules in a pure classifier (P1)

**Goal**: `Interaction_Classifier::classify()` and `from_row()` exist and satisfy FR-001 to FR-015 and FR-025.

**Independent Test**: `vendor/bin/phpunit tests/unit/InteractionClassifierTest.php`

- [X] T003 [P] [US1] Write the fixture: one object per case with `name`, `group`, `event`, `intake`, `integration`, `signals`, `expect`, covering every row of the "Required cases" table in plan.md (defaults, declared, ceiling, user agent, referrer, webhook, lifecycle, forms, commerce). Expected values are derived from the rule tables in plan.md, not from running the code. — `tests/fixtures/interaction-provenance/cases.json`
- [X] T004 [US1] Write the test: data provider over the fixture (`assertSame` on the four keys); fixture integrity (unique names, enum-only expectations, every required group present); property check (no `verified` on `browser` or `unknown` intake; `observed` there only with `listed_automation_ua`); `FORM_INTEGRATIONS` equals `Form_Integration_Manager::PLATFORM_KEYS` values plus `Ultimate_Member::PLATFORM`; `WEBHOOK_ORIGINS` keys are provider keys of `Tracking_Controller::provider_adapter()`; `from_row()` cases (valid, NULL, missing, non-enum, half-unknown pairs); purity guard on the class source (no `apply_filters` among others). **Fails on base**: class `CLICUTCL\Tracking\Interaction_Classifier` does not exist. — `tests/unit/InteractionClassifierTest.php`
- [X] T005 [US1] Implement the class exactly as in plan.md ("Class", "Rules"): constants, `classify()`, `from_row()`, private helpers for reading a scalar `meta` value and clamping. Docblocks carry the provenance definitions from spec.md "Vocabulary", including the `verified` sentence verbatim and the definition of `browser_agent`. No `use` of other plugin classes; only `sanitize_key()` from WordPress. — `includes/tracking/class-interaction-classifier.php`
- [X] T006 [US1] Run T004 green, then `composer phpstan` and `composer phpcs` on the new file. If a fixture case fails, check the rule table first; change the fixture only if the case contradicts plan.md, and say so in the PR.

**Checkpoint**: US1's classifier is complete and nothing else in the plugin calls the class yet.

---

## Phase 3: User Story 2 - Columns, marker, write path and upgrade (P1)

**Goal**: schema 7 with the four columns and the provenance-ready marker; touch writes and the Conversions screen gate on schema 6; `record()` writes the four values only when the marker is set; on a schema-6 site the upgrade runs only in admin, cron and WP-CLI requests; the dispatcher passes the unfiltered request signal.

**Independent Test**: `vendor/bin/phpunit tests/unit/TouchEventsProvenanceColumnsTest.php` and, on a disposable database, `tools/qa/touch-events-db.test.php`.

- [X] T007 [US2] Write the row-building and schema cases of plan.md "Test design": `build_row()` with five arguments returns the four keys; defaults are all `unknown`; cases for `lifecycle`, `server` + `gravityforms`, `server` Woo purchase with and without `created_via`, `browser` with declared values, `browser` with `listed_automation_ua`; out-of-enum declared value stored as `unknown`; separation (acquisition, `intake` and `integration` values equal literals regardless of classification); key order ending `landing_path`, the four columns, `created_at`; `on_duplicate_clause( array_keys( $row ) )` has an `IF(` assignment for each new column and assigns `intake` last; schema source assertions (`Installer::DB_VERSION === 7`, `Installer::TOUCH_EVENTS_MIN_DB_VERSION === 6`, four DDL lines with `NOT NULL DEFAULT 'unknown'`, the `$touch_events_ready` expression names none of the four columns, the `$provenance_ready` expression has four `column_exists` terms, the marker option is in `UNINSTALL_OPTION_NAMES`). **Fails on base**: `build_row()` returns no such keys, `DB_VERSION` is 6, the constant does not exist. — `tests/unit/TouchEventsProvenanceColumnsTest.php`
- [X] T028 [US2] Add the marker and gate cases with a recording `$wpdb` double: version 7 + marker 1 → one `INSERT` naming the four columns; version 6 + readiness 1 + marker 0 → one `INSERT` without them (US2 scenario 7); version 6 + marker absent → the same (US2 scenario 8); version 5 → no query; `Conversions_Query::storage_ready()` true at 6, false at 5. **Fails on base**: `Installer::TOUCH_EVENTS_MIN_DB_VERSION` does not exist and no `INSERT` names the four columns. — `tests/unit/TouchEventsProvenanceColumnsTest.php`
- [X] T030 [US2] Add the upgrade-context cases: source-level assertions on `maybe_upgrade()` and `is_upgrade_context()` (plan.md "Test design"), plus the behaviour cases (stored 6 + front-end → zero `dbDelta()` calls and no transient write; stored 6 + admin non-AJAX → calls; stored 6 + admin AJAX → zero; stored 5 + front-end → calls) if the installer can run under the bootstrap with doubles in `tests/helpers/interaction-provenance-doubles.php`. If it cannot, keep the source-level assertions, say so in the test docblock, and rely on T013 for behaviour. **Fails on base**: no context test exists in `maybe_upgrade()`. — `tests/unit/TouchEventsProvenanceColumnsTest.php`, `tests/helpers/interaction-provenance-doubles.php` (only if needed)
- [X] T008 [US2] Installer, as in plan.md: `DB_VERSION = 7`; `TOUCH_EVENTS_MIN_DB_VERSION = 6`; the marker option constant, its `UNINSTALL_OPTION_NAMES` entry and `touch_events_provenance_ready()`; four column lines after `landing_path` in the touch-events DDL (one field per line, `dbDelta()` format); `$touch_events_ready` unchanged; `$provenance_ready` and its `update_option()`; the version rule (7 only with the columns, 6 when the schema-6 conditions hold and the stored version is lower, never lowered); the early return and `is_upgrade_context()` in `maybe_upgrade()`. Update the class docblock comment for the version if it lists schema history. Run `tests/unit/PurchaseTriggerSettingsTest.php` and `tests/unit/UninstallCompletenessTest.php` unedited: both green. — `includes/database/class-installer.php`
- [X] T009 [US2] Change the literal `public const DB_VERSION = 6;` to `7`. Requirement change (spec FR-016, BC-005); list it in the PR description. **On base this assertion passes with 6 and would fail after T008.** — `tests/unit/WhatsappRefTest.php`
- [X] T010 [US2] `record()` and `build_row()` take `array $signals = array()` as a sixth parameter; `build_row()` computes the integration key once, calls `Interaction_Classifier::classify()` with the clamped intake, passes the result through `from_row()`, and adds the four keys after `landing_path`; `record()` removes the four keys when `Installer::touch_events_provenance_ready()` is false; `insert()` compares the stored version with `Installer::TOUCH_EVENTS_MIN_DB_VERSION`. Update the docblocks. Do not edit `on_duplicate_clause()` or anything else in `insert()`. Run `tests/unit/TouchEventsConversionFieldsTest.php` unedited and `tests/unit/TouchEventsStoreTest.php` with only the T029 line changed: both green. — `includes/database/class-touch-events-store.php`
- [X] T029 [US2] In `test_insert_issues_no_query_while_the_schema_upgrade_is_incomplete` (`TouchEventsStoreTest`) and `test_no_query_runs_before_the_schema_upgrade` (`ReviewRequestTest`), replace `Installer::DB_VERSION - 1` with `Installer::TOUCH_EVENTS_MIN_DB_VERSION - 1`. Requirement change (spec FR-028, BC-005); list both in the PR description. **On base both pass; after T010 and T016 and without this edit both fail**, because version 6 is then a version at which writes and reads proceed. Same commit as T010 and T016. — `tests/unit/TouchEventsStoreTest.php`, `tests/unit/ReviewRequestTest.php`
- [X] T011 [US2] Add the dispatcher wiring and filter cases to the T007 file (marker 1 in each): Googlebot user agent + `dispatch_from_v2( $event, 'browser' )` produces an `INSERT` carrying `browser_agent` and `observed`; the same with intake `webhook` does not; a Chrome user agent on `browser` leaves interaction `unknown`; with the filter `clicutcl_thank_you_bot_user_agents` returning `array( 'chrome' )` a Chrome request still gives `unknown` while `Bot_Request::matched_token()` returns `chrome`; with the filter returning `array()` a Googlebot request still gives `browser_agent` / `observed` while `matched_token()` returns `''`; `class-dispatcher.php` contains `matched_default_token(` and no `matched_token(`. Restore `$_SERVER` and unset the filter double in `tearDown()`. Doubles the bootstrap lacks go in `tests/helpers/interaction-provenance-doubles.php` (loaded from inside the test), never in `tests/bootstrap.php`. **Fails on base**: no such values in the `INSERT`, no such method. — `tests/unit/TouchEventsProvenanceColumnsTest.php`, `tests/helpers/interaction-provenance-doubles.php` (only if needed)
- [X] T031 [US2] Add `Bot_Request::matched_default_token()` (built-in list, no filter) sharing a private matching helper with `matched_token()`; add the one sentence to the filter docblock in `tokens()` (spec FR-034). `DEFAULT_TOKENS` and the behaviour of `matched_token()`, `tokens()`, `is_non_buyer()` and `log_gated()` do not change; the existing `Bot_Request` and thank-you gate tests pass unedited. — `includes/tracking/class-bot-request.php`
- [X] T012 [US2] In `dispatch()`, pass the sixth argument to `Touch_Events_Store::record()`: `array( 'listed_automation_ua' => '' !== Bot_Request::matched_default_token() )` for `browser` and `server` intakes, `array()` otherwise. Update the comment above the call only if it would otherwise be wrong. — `includes/server-side/class-dispatcher.php`
- [X] T013 [P] [US2] Add the three blocks described in plan.md: (1) schema-6 upgrade: drop the four columns, delete the marker, insert a row, set the version option to 6, run the installer; check version 7, marker 1, row kept, four columns `unknown`; (2) `lifecycle` write stores `api_client` / `verified` / `rest_api` / `verified`; `browser` then `server` (form integration) ends `web_form` / `verified` with `intake = 'server'`; `server` then `browser` keeps the server values; (3) columns missing: drop the four columns, version 6, marker 0; `record()` of an attributed `server` form event writes a row; `storage_ready()` is true; `Conversions_Query::page()` returns the row with no database error; then the installer brings the site to version 7, marker 1, and the row reads `unknown`. Update the `PASS` line. — `tools/qa/touch-events-db.test.php`
- [X] T014 [US2] **Merge gate (spec SC-004).** Run T013's script on a disposable local WordPress with MySQL or MariaDB (`CLICKTRAIL_DISPOSABLE_DB_TEST=1 wp eval-file tools/qa/touch-events-db.test.php`). Record the database product and version and the result for the PR and the changelog line. The PR is not merged without a passing run; if no such database is available to the implementer, the PR stays open and says who runs it. On the same site, note how long the `ALTER TABLE` took and the row count of the table, and state in the PR that this is one observation on a small table, not a measurement for large sites.

**Checkpoint**: new rows carry the four values when the columns exist; a site without them keeps recording.

---

## Phase 4: User Story 3 - The conversions contract returns real values (P2)

**Goal**: `Conversions_Query` selects the four columns when the marker is set, reads at schema 6, and nothing else about it changes.

**Independent Test**: the `Conversions_Query` cases in `tests/unit/TouchEventsProvenanceColumnsTest.php`.

- [X] T015 [US3] Add cases with a recording `$wpdb` double: with marker 1 the `SELECT` issued by `page()` and by `each()` names the four columns; with marker 0 and with the marker absent it equals the base select list; in every case it does not contain `visitor_id`, `session_id` or `event_id`; `csv_header()` has 15 entries and none of the four names; `csv_row()` of a row carrying the four keys has 15 cells. **Fails on base** for the marker-1 assertions; the marker-off and CSV assertions pass on base and are pins. — `tests/unit/TouchEventsProvenanceColumnsTest.php`
- [X] T016 [US3] Add `PROVENANCE_COLUMNS` and the private `columns()`; use it in `page()` and `each()`; `storage_ready()` compares with `Installer::TOUCH_EVENTS_MIN_DB_VERSION`. `COLUMNS` and `TRUSTED_INTAKES` are unchanged. Run `tests/unit/ConversionsQueryTest.php` unedited and the 040 conversions-service and snapshot tests: all green, no diff under `includes/Services/` or `docs/reference/agent-operations/`. — `includes/admin/class-conversions-query.php`

---

## Phase 5: WooCommerce `created_via` (US1 scenarios 10 and 12; in scope since the review)

- [X] T017 [US1] Test that the Woo purchase payload's `meta.created_via` equals the order's `get_created_via()` passed through `sanitize_key()`, is `''` for an order object without the method, and that the resulting row is `checkout` / `verified` for `checkout` and `store-api`, `rest_api` / `verified` for `rest-api`, and has no origin from the commerce rule for `admin`. **Fails on base**: the key is absent. Use the existing Woo test doubles; if none can build the payload, add what is missing to `tests/helpers/interaction-provenance-doubles.php`, not to `tests/bootstrap.php`. — `tests/unit/TouchEventsProvenanceColumnsTest.php`
- [X] T018 [US1] Add `created_via` to `build_purchase_meta()` as in plan.md. Using T001's reading of the adapters, list in the PR which destinations receive the key (expected: sGTM and generic collector, through the whole-event body; none of the five mapped adapters). If a mapped adapter turns out to forward it to an ad platform, stop and report: that would be a new data flow to a third party, which this slice does not accept without a decision. Run the existing `WooCommerce*Test` files unedited: green. — `includes/integrations/class-woocommerce.php`

---

## Phase 6: User Story 4 - Personal-data export (P2)

**Goal**: the export contains the four values for each of the data subject's touch rows and never fails because the columns are missing.

**Independent Test**: the exporter cases in `tests/unit/TouchEventsProvenanceColumnsTest.php`.

- [X] T032 [US4] Exporter cases with a recording `$wpdb` double that returns seeded rows: marker 1 and a row holding `browser_agent`, `observed`, `web_form`, `verified` → the item's `data` has the four labelled entries with those values and the issued `SELECT` names the four columns; marker 0 → the `SELECT` equals the base statement and the four entries read `unknown`; a seeded non-enum value → `unknown`. **Fails on base**: no such entries. If `Privacy_Handler` needs doubles the bootstrap lacks, they go in the helper file. — `tests/unit/TouchEventsProvenanceColumnsTest.php`
- [X] T033 [US4] In `export_touch_events_items()`: conditional column names as in plan.md (no new suppression; stop and report if `composer phpcs` flags the statement); pass each row through `Interaction_Classifier::from_row()`; append the four entries after "Integration". `erase_touch_events()` is not edited. Existing privacy tests pass unedited. — `includes/privacy/class-privacy-handler.php`

---

## Phase 7: Documentation (AGENTS.md storage, integration and hooks triggers)

- [X] T019 [P] Add the four columns (schema 7) to the `wp_clicutcl_touch_events` column list: enums, provenance levels and what each may rest on, the `verified` sentence verbatim from plan.md "Documentation", the interaction and origin rules, the definitions of `web_form`, `checkout` and `browser_agent`, that `human_browser` and `commerce_protocol` are `declared`-only in this release, that existing rows read `unknown` with no backfill, that the replay rule covers the columns, that acquisition source, interaction type and conversion origin are separate dimensions, and which rows `Conversions_Query` lists (spec Known limitations). Add the option `clicutcl_touch_events_provenance_ready` and the statement that touch writes need schema 6. Include any T001 finding about the browser route and `meta`. — `docs/architecture/DATA-MODEL.md`
- [X] T020 [P] Add a short section: enum constants only; no user agent, token or referrer stored; a client reaches at most `declared`; no filter can change a value; the `verified` sentence verbatim and "describes how the value was established, not the person, and is not a fraud verdict"; values are data and must not drive trust decisions; included in the personal-data export and erased with the row; not in the CSV export. Link to `DATA-MODEL.md` for the rules. — `docs/guides/SECURITY-PRIVACY.md`
- [X] T021 [P] In the upgrade-verification line: version 7 and `clicutcl_touch_events_provenance_ready = 1`; when the schema-7 step runs on a schema-6 site (first `wp-admin` screen load, cron run or WP-CLI command; not a visitor request); "back up the database before updating a site with a large touch-events table, and run the upgrade from WP-CLI there"; what a version that stays at 6 means (columns not added, conversions still recorded and listed, four values not stored, hourly retry). Under "Conversions screen shows nothing": "the schema is 6 or higher". Touch only those two places; 043 edits other sections. — `docs/guides/OPERATIONS-RUNBOOK.md`
- [X] T034 [P] WooCommerce section: the purchase event's `meta.created_via`, what it is used for, and that sGTM and generic-collector endpoints receive it with the rest of `meta`. — `docs/reference/INTEGRATIONS.md`
- [X] T035 [P] One sentence in the `clicutcl_thank_you_bot_user_agents` entry: the filter does not affect the `interaction_type` stored on touch events. — `docs/reference/HOOKS-REFERENCE.md`
- [X] T022 [P] Lines under `= Unreleased =`: `Database:` schema 7, the four columns and their defaults, no backfill, conversions keep being recorded while the upgrade is pending or if it fails, back up large sites first, the two test files, and the T014 result (database product and version); `Changed:` WooCommerce purchase payload carries `meta.created_via`, also received by sGTM and generic-collector endpoints; `Privacy:` the personal-data export includes the four values. — `changelog.txt`
- [X] T023 No edit to `docs/reference/REST-API.md` or `docs/reference/agent-operations/*.json`: confirm by diff that neither changed and that no route or hook was added or changed. If T001 or review shows the declared `meta` keys should be documented as request fields, that is a scope change to raise, not a doc edit to slip in.

---

## Phase 8: Verification

- [X] T024 Run `composer test`, `composer phpstan`, `composer phpcs`, `composer phpcompat`, `npm run smoke` and `npm run quality:ratchet`; compare with T002. The ratchet must report no growth.
- [X] T025 Confirm on the base commit that `tests/unit/InteractionClassifierTest.php` and `tests/unit/TouchEventsProvenanceColumnsTest.php` fail (CI "New tests on base") and that the pins in T015 pass there.
- [X] T026 `git diff --stat` against the base: only the files named in plan.md "Project Structure" (plus the helper from T011, T017, T030 or T032 if needed). No change under the "Not edited" paths above.
- [ ] T027 PR description: the three existing test lines that changed and why (T009, T029); the T014 result with database product and version; which destinations receive `meta.created_via` (T018); the open questions from plan.md with the decision taken on each; the hand-over list for 040, 043, 047 and 048 from spec.md "Review decisions"; the statements that interaction is `unknown` on almost every listed row in this release and that `lifecycle` and `browser` rows are stored but not listed.

---

## Dependencies & Execution Order

- Phase 1 before everything.
- Phase 2 (US1) before Phase 3: `build_row()` calls the classifier.
- Within Phase 3: T007, T028 and T030 before T008 and T010; T009 in the same commit as T008; T010, T029 and T016 in one commit (the gate constant changes for the writer and the reader together, and the two existing tests change with it); T011 before T031 and T012; T031 before T012; T013 is independent of the unit work but its script passes only after T008, T010 and T016.
- Phase 4: T015 before T016; T016 lands with T010 (see above).
- Phase 5 after T010; T017 before T018.
- Phase 6 after T008 (the marker accessor) and T005; T032 before T033.
- Phase 7 tasks are independent of each other; T022 needs the T014 result.
- Phase 8 last. T014 must have passed before merge.

### Parallel Opportunities

- T003 with T002.
- T013 with T007 to T012.
- Phase 5 with Phase 6.
- T019 to T022, T034 and T035 with each other.

### Other slices

- 040: reads the four row keys and falls back to `unknown`; no edit there by this slice. Hand-over (spec Review decisions): `data.by_interaction` / `data.by_origin` in `get-attribution-summary`, two description sentences, and the wording of `storage.db_version_behind`.
- 041, 042: surface the values through the 040 service; no edit there.
- 043: also edits `docs/guides/OPERATIONS-RUNBOOK.md`, in other sections. Its debug example `"6 (expected 6)"` becomes 7 after this slice.
- 047: its fixture mu-plugin seeds rows through `Touch_Events_Store::record()`; the sixth parameter is optional, so its calls are unaffected. Its `db_version` pins change from 6 to 7 once this slice is merged before it.
- 048: owns the `CODE-MAP.md` entry for `class-interaction-classifier.php`, the release changelog wording, the upgrade-notice sentence about the schema step, the translation catalog (four new exporter labels) and the version bump.

## Notes

- Commit tests before the code they cover, so the "fails on base" claim can be checked per commit.
- Do not backfill existing rows and do not add a filter to override classification, even if review asks for convenience: both are non-goals with reasons in spec.md.
- Do not make touch writes, `storage_ready()` or the exporter depend on the four columns, the marker or version 7 in any later fix-up. That is the blocker the review raised.
- Stop when Phase 8 is verified. Anything else found on the way goes in the PR description as remaining debt.

---

## Implementation notes

Written by the implementing engineer after the code, on branch `claude/agentic-045-agentic-attribution-dimensions` (base: 040a + 040b). Where the spec and the code disagreed, the code was followed; each case is listed here.

### What was run

- PHPUnit (full suite, 2127 tests, green), phpcs, PHPStan (no errors), the quality ratchet (no gate loosened; phpcs suppressions in plugin PHP 246 to 246), `npm run smoke`, `node tools/qa/quality-ratchet.test.js`. `composer phpcompat` could not be run (no `composer install` in the build environment); CI runs it. T002 and T024 are marked done with that exception; T002's base run was not recorded separately, the ratchet compares against `origin/main` itself.
- T014 (merge gate, SC-004): `CLICKTRAIL_DISPOSABLE_DB_TEST=1 wp eval-file tools/qa/touch-events-db.test.php` passed on a disposable **MariaDB 10.11.14** (Ubuntu 24.04 package) with **WordPress 6.7**, PHP 8.3.6, WP-CLI, `WP_ENVIRONMENT_TYPE=local`, plugin inactive (the script loads the classes itself). The schema 6 to 7 `ALTER` on a 9-row table took 0.031 s: one observation on a tiny table, not a measurement for large sites. Not run on MySQL.
- T025: with every file under `includes/` reverted to the base, `InteractionClassifierTest` fails (class not found) and `TouchEventsProvenanceColumnsTest` fails (45 errors, 14 failures); the csv and marker-off pins pass there.
- T027 not done: this run opens no PR. The content it asks for is in these notes and in the commit messages.

### Deviations from spec / plan

- **Class loading.** The unit bootstrap registers no autoloader, and `TouchEventsStoreTest`, `TouchEventsConversionFieldsTest` and the privacy tests must pass unedited. `class-touch-events-store.php` and `class-privacy-handler.php` therefore `require_once` `includes/tracking/class-interaction-classifier.php`, and `class-dispatcher.php` `require_once`s `class-bot-request.php`, after the `ABSPATH` guard, as `class-event.php` already does for `Attribution_Provider`. In production the autoloader would load them anyway.
- **`Privacy_Handler` marker read** goes through `is_callable( array( 'CLICUTCL\Database\Installer', 'touch_events_provenance_ready' ) )`, so a test double of `Installer` without the method (as in `tests/helpers/delivery-resilience-doubles.php`) reads as "marker off" instead of a fatal. `Conversions_Query::columns()` uses the same `class_exists` guard `storage_ready()` already uses.
- **Declared values are lowercased before `sanitize_key()`** (`sanitize_key( strtolower( trim( $value ) ) )`). Real `sanitize_key()` lowercases first; the bootstrap stub strips capitals before lowercasing, so without this the `Browser_Agent` edge case would depend on the stub. Behaviour on WordPress is identical. Only strings and integers count as scalar `meta` values; floats, booleans, arrays and null are treated as absent (FR-002, "non-scalar treated as absent"; a float or boolean could never be an enum member anyway).
- **Existing test edits beyond BC-005's three.** Raising `DB_VERSION` to 7 also changed two 040 test lines, both requirement changes: `tests/unit/ServicesReadOnlyContractTest.php` pinned `storage.db_version_behind`'s `expected` as `6` (now `7`), and `tests/helpers/services-doubles.php` seeds a healthy site with `clicutcl_db_version => 6` (now `7`; with 6 the status service raises `storage.db_version_behind` and `doctor` reports `attention`). No file under `includes/Services/` and nothing under `docs/reference/agent-operations/` changed; `OperationsCatalogSnapshotTest` is green. The three BC-005 edits were made as specified (`WhatsappRefTest`, `TouchEventsStoreTest`, `ReviewRequestTest`).
- **Installer behaviour is tested, not only source-pinned (T030).** `create_tables()` requires `ABSPATH . 'wp-admin/includes/upgrade.php'`, which the bootstrap cannot provide, so `TouchEventsProvenanceColumnsTest` runs `tests/helpers/installer-schema-probe.php` in a child PHP process with `ABSPATH` pointing at a temporary directory holding a recording `dbDelta()`. It covers the version rule (7 only with the columns, 6 otherwise, never lowered, nothing below the schema-6 conditions), the marker, the throttle on a failed attempt, and every `maybe_upgrade()` context (front end, admin-ajax, wp-admin screen, cron, WP-CLI, stored 5, never installed, stored 7). The source-level assertions are kept as well.
- **Destinations of `meta.created_via` (T018, spec Assumptions).** The assumption that the Meta, Google Ads, LinkedIn, Pinterest and TikTok adapters build their payloads field by field is wrong: all seven delivery adapters `send()` `$event->to_array()` (meta included) plus a `collector` marker to the operator-configured endpoint URL. None calls an ad platform's API itself (INTEGRATIONS.md "Important platform boundary"); they post to the site operator's collector or relay, which already receives `customer_id` and `order_created_at` the same way. This was judged not to be the "new data flow to a third party" stop condition of T018, because the receiver is the same operator-chosen endpoint that already gets the whole event, but it is wider than the spec states. `INTEGRATIONS.md` and the changelog name all seven. **Maintainer decision needed** if `created_via` must not reach the platform-named relays.
- **Filters can still reach `meta` on the server intake.** `clicutcl_woocommerce_purchase_payload` (and other payload filters on server-built events) can set `meta.created_via`, `meta.platform` or a declared value before dispatch. That is in-process PHP on the `server` intake, which the spec's edge case already trusts to the same degree as `intake`; SEC-007's "no hook" is true of the classifier and its request signal, not of payload filters that existed before this slice. Not changed.
- **Upgrade-context test for "REST".** Under the probe a REST request is the same context as a front-end one (`is_admin()` false); both rows of the provider assert no `dbDelta()`.
- **`touch_events_provenance_ready()`** returns true for a stored `1` or `'1'` (`absint()` of the option); any other value, including `2`, is false.
- **No `CODE-MAP.md` entry** for `class-interaction-classifier.php` (owned by 048, plan Open question 2). `docs/reference/REST-API.md` and `docs/reference/agent-operations/` are unchanged (T023).

### QA pass

Run after the implementation, on the same branch.

- **Fixed: the upgrade could run in a visitor's `admin-post.php` request.** `is_admin()` is true for `admin-post.php`, which front-end forms post to (`admin_post_nopriv_*`), so on a schema-6 site a visitor's form post could run the schema-7 `ALTER TABLE`, which FR-031 and its review decision rule out for the same reason they rule out `admin-ajax.php`. `Installer::is_upgrade_context()` now also excludes `$pagenow === 'admin-post.php'`. Test: `admin-post.php` rows in `TouchEventsProvenanceColumnsTest::upgradeContextProvider` (the probe takes a `pagenow` context); the schema-6 row fails without the fix. An unauthenticated request for a `wp-admin` screen counted as an upgrade context too (it loads the plugin before `auth_redirect()`); see the next fix.
- **Fixed: an anonymous `wp-admin` request could start the upgrade.** `init` fires before `wp-admin/admin.php` calls `auth_redirect()`, so `is_admin()` is already true for an unauthenticated `GET /wp-admin/`, and anyone could trigger the schema-7 `ALTER TABLE` on a schema-6 site. `Installer::is_upgrade_context()` now also requires `is_user_logged_in()` and `current_user_can( 'manage_options' )` for the wp-admin branch; cron and WP-CLI are unchanged. FR-031 now says so. Test: anonymous and subscriber `wp-admin` rows in `TouchEventsProvenanceColumnsTest::upgradeContextProvider` (the probe takes a `user` context); they fail without the fix.
- **Added tests.** `tests/unit/InteractionClassifierEdgeCasesTest.php` (in process): payload provenance / signal / intake keys never change any fixture result (FR-004, FR-005); an exhaustive sweep of 10 public or malformed intakes x 20 integrations x 4 event names x 15 hostile metas x 2 signal states never reaches `observed` or `verified` except `browser_agent` / `observed` on `browser` with the signal (FR-003, FR-006, SEC-006); non-boolean truthy signals have no effect and the signal on `webhook` / `lifecycle` / `unknown` changes nothing (FR-011); the signal only ever changes a result to `browser_agent` / `observed` and never touches the origin (FR-012); precedence between levels (FR-014); declared-value normalisation including 1 MB strings (FR-015); hostile stored values in `from_row()` (FR-025, SEC-005); the HOOKS-REFERENCE sentence (FR-034). `tests/unit/InteractionProvenanceWiringTest.php` (separate processes): the real Dispatcher stores `browser_agent` / `observed` for a built-in token on the `server` intake and ignores it on `lifecycle` and `unknown` (FR-011, FR-021); the 040 `list-conversions` operation selects the four columns and returns the stored values with the marker, and issues the base select and returns `unknown` without it (SC-005, US3 scenario 5).
- **Proved to fail without the change** in a scratch copy: with `includes/` at the base and only the classifier file kept, four of the six wiring tests fail; with the classifier mutated (form rule without the intake test, a truthy instead of strict signal, the signal on every intake, declared beating `observed`, trimming stored values) the edge-case file fails each time.
- **Not changed, noted:** 040's `Conversions_Service` clamps value and provenance separately, so a stored pair such as `commerce_protocol` / `invented` reads `commerce_protocol` / `unknown` there (pinned by `ServicesReadOnlyContractTest`); 045 writes only consistent pairs and FR-027 forbids edits under `includes/Services/`. A non-scalar `meta.created_via` on a server-intake commerce purchase (only reachable through a PHP payload filter) is treated as absent (`checkout` / `observed`).

### T001 findings

- 040's `Conversions_Service` reads exactly `interaction_type`, `interaction_provenance`, `conversion_origin`, `conversion_origin_provenance` through `Redactor::enum()` and falls back to `unknown` when a key is absent; it clamps value and provenance independently (it does not enforce "value unknown iff provenance unknown"; the writer and `from_row()` do).
- 040's `Status_Service` compares the stored version with `Installer::DB_VERSION` and raises `storage.db_version_behind` (high) at stored 6 / expected 7. It does not decide whether conversions are recorded, but it will read as a high finding on every site whose schema-7 step is pending or failed: this is the hand-over to 040 the spec already lists (`storage.db_version_behind` wording when the stored version is 6 or higher).
- `/events/batch` keeps unknown `meta` keys (`EventV2::sanitize_array()`), and `dispatch_from_v2()` forwards `meta`, so `meta.interaction_type` / `meta.conversion_origin` reach the classifier from the public route and are capped at `declared`.
- Callers of `maybe_upgrade()`: `includes/server-side/class-queue.php:89` only. `Installer::run()`: `class-queue.php:688` and `clicutcl.php:153`. Readers of `DB_VERSION` outside the installer: the touch store and `Conversions_Query` (both now compare with `TOUCH_EVENTS_MIN_DB_VERSION`) and 040's `Status_Service` (unchanged, see above).
- HubSpot webhook events are CRM object events (`lead`, or `qualified_lead` by lifecycle stage), not form submissions: origin stays `unknown` (plan Open question 3).

### Open questions answered

1. Release target: not decided here.
2. Changelog / CODE-MAP: changelog lines added under `= Unreleased =`, prefixed `045:`; CODE-MAP left to 048.
3. HubSpot origin: `unknown` (above).
4. Aggregate view: handed to 040, no change here.
5. Empty `created_via`: kept as specified (`checkout` / `observed`).

