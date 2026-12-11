# Feature Specification: WordPress Playground blueprints and scenarios for a compatibility lab

**Feature Branch**: `047-playground-compatibility-lab`

**Created**: 2026-12-11

**Status**: Implemented offline on branch `claude/agentic-047-playground-compatibility-lab` (base: spec 040 implemented, `Installer::DB_VERSION` 6, 045 not merged). What was run: `npm run test:playground` (offline gate) and PHPUnit (`tests/unit/PlaygroundLabFixturesTest.php`), both green, plus a dry run of `run.sh` with a stub `npx` (no Playground). The lab itself has not been run: no network to `playground.wordpress.net`, `downloads.wordpress.org` or the npm registry was available to the implementer, so tasks T017 to T023 are not done, no EVIDENCE file is committed, and every supported case is "defined, not run". Deviations from this spec, found in the merged 040 code, are listed under "Implementation notes" in tasks.md. Earlier status (kept for the probe record): Draft, revised after the PM, PO and security review (see Review decisions at the end). Statements about existing code were read from `main` @ `5a77d42` (plugin 1.16.0). One thing was run while writing this spec: a storage probe on WordPress Playground, four runs in all (see "Storage on Playground's SQLite backend").

**Input**: Release plan for agent readiness, slice 047: "WordPress Playground blueprints and scenarios for a compatibility lab". Depends on 040-application-services. Related slices: 041 (abilities) and 042 (WP-CLI) are not needed by this lab; 044 (repair planner) adds `repair.json`, which the lab's gate reads when present; 045 (attribution dimensions) raises the schema to 7, which changes what the lab boots and when its evidence may be recorded (see "Schema 7"); 048 adds ability and CLI scenarios and decides on FEATURE-TEST-MATRIX rows.

## Context

The repository has two kinds of evidence today. PHPUnit (`tests/unit`, 92 files) runs against hand-rolled WordPress stubs, so it cannot say what happens on a real WordPress version or next to a real third-party plugin. The podman harness (`tools/qa/e2e`) runs a real WordPress with MariaDB and Chromium; it is the source of runtime evidence but each run builds a pod, and it is pinned to one WordPress version.

Neither answers a cheap question that the agent-readiness release raises for every read-only operation of 040: does the operation return a valid envelope with the expected findings on the oldest supported WordPress (6.5, no Abilities API), on the latest one, and next to WooCommerce, a form plugin, a consent plugin and an optimizer?

WordPress Playground can boot a pinned WordPress and PHP version from a JSON blueprint without a container. This slice adds a small lab under `tools/qa/playground/`: blueprints for that matrix, a fixture mu-plugin that seeds known data through the plugin's own PHP API, scenario files that state what an operation must return, a runner, and an offline gate that keeps blueprints and scenarios well-formed and tied to the committed operation catalog.

`tools/` is already excluded from the release zip (`.distignore:60`), so nothing in this slice ships.

## Storage on Playground's SQLite backend

Playground runs WordPress on SQLite through the SQLite integration driver. The plugin creates its tables with `dbDelta()` and MySQL DDL (`includes/database/class-installer.php:292-295`), checks readiness with `SHOW TABLES`, `SHOW COLUMNS` and `SHOW INDEX` (`:348`, `:364`, `:378`), and writes conversions with `INSERT ... ON DUPLICATE KEY UPDATE ... IF(..., VALUES(col), col)` (`includes/database/class-touch-events-store.php:265`, `:282-295`). Whether that works on SQLite was an open risk.

**Probe run on 2026-12-11** (this session, not CI): `@wp-playground/cli` 3.1.68, `run-blueprint`, Node 22.23.5, a copy of the plugin at `5a77d42` without `vendor/`, mounted at `wp-content/plugins/click-trail-handler`; one blueprint with `activatePlugin` and a `runPHP` step.

| Check | WordPress 7.2 / PHP 8.3.37 | WordPress 6.5.15 / PHP 8.1.34 |
|---|---|---|
| `$wpdb` class, SQLite driver | `WP_SQLite_DB`, 3.1.3 | `WP_SQLite_DB`, 3.1.3 |
| `wp_register_ability` exists | yes | no |
| `Installer::run()`: `$wpdb->last_error` | empty | empty |
| `clicutcl_db_version` | 6 | 6 |
| Four table-ready options and `clicutcl_db_ready` | all 1 | all 1 |
| `SHOW TABLES LIKE` for the four tables | all found | all found |
| `SHOW INDEX ... WHERE Key_name = 'blog_event_key'` | 2 rows, `blog_id`, `event_key`, `Non_unique` 0 | same |
| `Touch_Events_Store::record()` then a replay with another amount | 1 row, amount kept | same |
| Same event again with intake `server` over a `browser` row | 1 row, amount and intake replaced | same |
| `Conversions_Query::storage_ready()`, `page()`, `integrations()` | `true`, rows returned, `["woocommerce"]`, no error | same |
| `Queue::get_stats()` | `ready: true`, zero counts, no error | same |

A third run (WordPress 6.8.3, PHP 8.2.36, pinned through `preferredVersions`) installed Contact Form 7 6.1.4 from a `downloads.wordpress.org` URL, loaded a mounted `wp-content/mu-plugins` file, and `Setup_Detector::detect_forms()` reported `cf7` active.

**Result**: at schema 6 (`Installer::DB_VERSION` on `5a77d42`), the plugin's storage works on Playground's SQLite backend for install, readiness, upsert, replay, the browser-to-server upgrade and the read path. At schema 6, no scenario is unsupported for storage reasons. This says nothing about schema 7.

**One difference observed**: the `amount` column reads back as `49.99`, where MariaDB returns `49.9900` (`tools/qa/touch-events-db.test.php:56` asserts the latter). Scenarios must compare amounts as numbers, and the lab must not be used to claim MySQL formatting behaviour.

**Schema 7 (045) was not probed.** 045 raises `Installer::DB_VERSION` to 7 and adds four `NOT NULL DEFAULT 'unknown'` columns to the touch-events table. Whether the SQLite driver accepts that DDL through `dbDelta()` is unknown. 045 is written so that a failed column add does not stop recording: the stored version then stays 6, `clicutcl_touch_events_provenance_ready` is 0, and writes and reads use the schema-6 column set (045 FR-028 to FR-030). On Playground the lab can therefore meet three states once 045 is merged:

| State after `Installer::run()` | `clicutcl_db_version` | Touch-events table ready | Provenance marker | What the lab reports |
|---|---|---|---|---|
| Columns added | 7 | true | 1 | cases run; `status` cases pass |
| Columns not added by the SQLite driver | 6 | true | 0 | cases run; conversions are still recorded; the `status` cases fail on `storage.db_version_behind`, and T022 records it as a finding for 045 |
| Table not created or not ready | any | false or never checked | any | every case fails with `lab.error = "storage_not_ready"` (FR-027); no operation is called |

Which state holds is recorded by the seed report (FR-012), not inferred from a passing case. If 045 ships in the same release as this lab, T022 and T023 run on a base that contains 045, and an EVIDENCE file made on a schema-6 base is not used for that release (FR-026).

**Not probed**: schema 7 (above), the upgrade path from an older schema (`ALTER TABLE ... DROP INDEX`), `Queue::enqueue()` and `process()`, the WhatsApp reference store's upsert, multisite, and anything in a browser. The probe files lived in a scratch directory and are not committed; tasks T022 and T023 repeat the probe from the committed lab and record it in an EVIDENCE file.

## User Scenarios & Testing

### User Story 1 - A maintainer reproduces one compatibility case with one command (Priority: P1)

A maintainer who gets a report such as "status says storage is not ready on WordPress 6.5" runs one scenario against the working copy and reads a result file.

**Why this priority**: this is the lab's purpose; everything else supports it.

**Independent Test**: `tools/qa/playground/run.sh status` on a machine with Node and network access.

**Acceptance Scenarios**:

1. **Given** the working copy and network access, **When** `tools/qa/playground/run.sh status` runs, **Then** each case of `scenarios/status.json` boots its blueprint, the fixture seeds its data, the operation runs once, a `result.json` per case is written to the output directory, and the script prints one `PASS`, `FAIL` or `UNSUPPORTED` line per case and exits 1 if any case failed.
2. **Given** a case whose blueprint is `wp-minimum`, **When** it runs, **Then** the result records a WordPress 6.5.x version, `abilities_api: false`, and the same envelope schema id as on `wp-latest`.
3. **Given** the same case run twice, **Then** the two `result.json` files are byte-identical: `generated_at`, row ids, event ids and timestamps are fixed by the fixture. (A blueprint pinned to a WordPress minor instead of a patch release can differ in `lab.wp` after a new patch release; that is the only permitted difference.)
4. **Given** no network access, **When** the runner starts, **Then** it fails with a message naming what it could not download, and exits 2 (distinct from an assertion failure).
5. **Given** a site on which the touch-events table is not ready after `Installer::run()`, **When** any case runs, **Then** the fixture calls no operation, the result carries `lab.error = "storage_not_ready"` with the seed report, and the runner prints `FAIL storage_not_ready` with the stored and expected schema versions. A case with fixture `empty` that expects zero rows does not pass on a missing table.

### User Story 2 - A broken blueprint or scenario is caught without network (Priority: P1)

A contributor edits a scenario and names an operation that does not exist, or a blueprint with an unpinned version. CI rejects it without downloading anything.

**Why this priority**: the lab is not run in CI (it needs network), so the offline gate is the only automated protection against drift.

**Independent Test**: `npm run test:playground`.

**Acceptance Scenarios**:

1. **Given** a scenario case with `"operation": "get-statuz"`, **Then** the gate fails and names the file, the case id and the unknown operation.
2. **Given** a blueprint with `"wp": "latest"` or a plugin installed by slug without a version, **Then** the gate fails and names the unpinned field.
3. **Given** a blueprint with a step type outside the allow-list, or a `runPHP` step whose code is not the lab entry line, **Then** the gate fails.
4. **Given** a case naming a blueprint or fixture that does not exist, **Then** the gate fails.
5. **Given** a case with `"support": "unsupported"` and an empty reason, **Then** the gate fails.
6. **Given** the files committed by this slice, **Then** the gate passes.

### User Story 3 - A reviewer can tell what was actually run (Priority: P1)

A reviewer reading the lab's README or an EVIDENCE file can distinguish "this case passed on 2026-12-14 with these versions" from "this case is defined but has never run" and from "this case cannot run on Playground".

**Why this priority**: the release (048) limits its claims to what evidence supports. A lab that blurs defined and run is worse than no lab.

**Independent Test**: read `tools/qa/playground/README.md` and the EVIDENCE file; run the gate.

**Acceptance Scenarios**:

1. **Given** a case that cannot work on Playground, **Then** it stays in its scenario file with `"support": "unsupported"` and a reason, the runner prints `UNSUPPORTED` with the reason and does not boot it, and the README lists it. It is never removed or skipped silently.
2. **Given** no committed EVIDENCE file, **Then** the README says the scenarios have not been run and makes no runtime claim.
3. **Given** an EVIDENCE file, **Then** it names the date, the commit, the CLI version, the resolved WordPress, PHP and plugin versions per case, and the per-case outcome, and it was produced by the runner (task T023), not written by hand.

### User Story 4 - The lab shows the capability gate and the redaction on a real WordPress (Priority: P2)

**Why this priority**: 040 proves both with doubles; the lab adds a real `current_user_can()` and real stored rows.

**Independent Test**: `tools/qa/playground/run.sh conversions`.

**Acceptance Scenarios**:

1. **Given** a case with `"actor": "anonymous"`, **Then** the result carries `error.code = "clicktrail_forbidden"` and no envelope.
2. **Given** the `baseline` fixture, whose rows carry a marker session id, a marker hashed e-mail and a campaign value containing markup and a leading `=`, **When** `list-conversions` runs as an administrator, **Then** neither identifier marker appears anywhere in the result, and the campaign value appears only inside `data.rows[]` as a bounded plain string.
3. **Given** the `baseline` fixture, which stores one row through the public `browser` intake, **Then** `list-conversions` reports 5 rows, not 6 (`Conversions_Query::where_sql()` trusts only `server` and `webhook`).

### User Story 5 - The lab covers the reads an agency uses (Priority: P2)

An agency asks an agent for an attribution report, tracking health or a doctor run far more often than for a compatibility listing. The lab's claims must cover those operations, and the hostile-value and clamp checks must hold for the aggregate read as well as for the row list.

**Why this priority**: 040 gives all ten operations both an ability name and a CLI path. A lab that covers six of them makes its compatibility statement about the least-used reads.

**Independent Test**: `tools/qa/playground/run.sh attribution-summary doctor tracking-health form-inspection`.

**Acceptance Scenarios**:

1. **Given** the `baseline` fixture, **When** `get-attribution-summary` runs with no input, **Then** `data.totals.conversions` is 5, `data.totals.by_status` is 3 attributed, 1 partial, 1 unattributed, `data.groups` has 4 entries, the first group is `google` / `cpc` with 2 conversions and the second has an empty source, and `data.totals.revenue` holds one EUR entry of 49.99 (the replayed amount 999 is not counted).
2. **Given** the `baseline` fixture and `group_by: "campaign"`, **Then** the hostile campaign value appears under `data.groups` and nowhere else in the result, and no `<script>` text appears anywhere.
3. **Given** `days: 365`, **Then** `data.window.days` is 90 and the warning `input.clamped` is present.
4. **Given** the `empty` fixture, **When** `doctor` runs, **Then** the envelope has schema `clicktrail/doctor.v1`, status `ok` or `attention`, seven sections in the order `get-status`, `get-compatibility`, `get-tracking-health`, `get-delivery-health`, `check-consent`, `list-integrations`, `conflict-scan`, zero critical findings and no `section.unavailable` warning.
5. **Given** the `delivery-no-endpoint` fixture, **When** `doctor` runs, **Then** exactly one finding has the code `delivery.endpoint_missing` (delivery health and the conflict scan both detect it; the doctor keeps one).
6. **Given** the `empty` and `baseline` fixtures, **When** `get-tracking-health` runs, **Then** `tracking.no_attributed_conversion` is present with `empty` and absent with `baseline`.
7. **Given** a site with no form builder, **When** `inspect-form` runs, **Then** it returns a valid envelope with `data.total_forms` 0 and no `forms.*` finding.
8. **Given** 045 is merged and the `schema6-write-path` fixture (stored version 6, provenance marker 0), **When** `list-conversions` runs, **Then** 5 rows come back and every row has interaction type and origin type `unknown`.

### Edge Cases

- 045 is not merged: `Installer::DB_VERSION` is 6 and the provenance marker does not exist. The seed report shows `db_version` 6, `db_expected_version` 6 and `provenance_ready: null`. The `schema6-write-path` case is committed as `unsupported` with the reason "needs schema 7 (045), not merged" and is switched to `supported` by whichever of 045 and 047 merges second; if someone runs it anyway, the fixture answers `lab.error = "fixture_unavailable"` instead of passing (040 returns `unknown` for every row before 045, so a pass would prove nothing).
- 045 is merged after this slice: the `db.version` pin of the `status` cases (6) no longer equals `Installer::DB_VERSION`, and the PHPUnit check of FR-024 fails in 045's pull request until the pin is 7. That is intended: 045's hand-over list already names the pin.
- 045 is merged and the SQLite driver does not add the four columns: see the table under "Schema 7". The lab does not hide this behind an `unsupported` mark; the `status` cases fail and the finding goes to 045.
- 040 is not merged: the fixture finds no `CLICUTCL\Services\Operations` class, writes `lab.error = "services_missing"` and the case fails with that reason. The offline gate fails earlier because `docs/reference/agent-operations/core.json` is absent; it does not pass vacuously.
- 044 is not merged: `repair.json` is absent; the gate reads whichever `agent-operations/*.json` files exist and requires at least `core.json`.
- A scenario names a reserved operation (`plan-repair`, `run-test`, `apply-repair`) that no provider supplies: the gate fails. A reserved name may be used only in a case marked unsupported with a reason.
- The working copy contains a dev `vendor/` directory, which `clicutcl.php:71-74` loads when present. The probe ran without it. T017 records whether mounting the working copy as is behaves the same; if not, the runner mounts a filtered copy and the README says so.
- A pinned plugin zip is removed from wordpress.org, or a pinned WordPress patch release is no longer served: the runner exits 2 (environment), not 1.
- `Queue::enqueue()` stamps `next_attempt_at` from the wall clock (`includes/server-side/class-queue.php`), so the fixture cannot create a deterministic "pending past the retry interval" row through the plugin's API. That finding stays covered by 040's PHPUnit test; the lab's delivery cases cover `delivery.endpoint_missing` and the endpoint redaction only, and the README says so.
- Playground's SQLite returns `DECIMAL` values without trailing zeros; amounts are compared numerically.
- A third-party plugin in a blueprint prints a notice or deprecation during boot: the result file is written by the fixture, not parsed from output, so stray output cannot corrupt it.
- Two cases of one scenario use the same blueprint: each case boots its own site; no state is shared between cases.

## Requirements

### Functional Requirements

**Blueprints**

- **FR-001**: `tools/qa/playground/blueprints/` MUST hold six blueprints: `wp-minimum` (WordPress 6.5.x, PHP 8.1, no Abilities API), `wp-latest` (the newest WordPress the plugin declares in `Tested up to`, pinned), `woocommerce`, `forms-cf7` (Contact Form 7), `consent-plugin` (Complianz, which `Setup_Detector::detect_cmp()` recognises by `CMPLZ_VERSION`) and `optimizer` (Autoptimize, recognised by `AUTOPTIMIZE_PLUGIN_VERSION`).
- **FR-002**: Every blueprint MUST pin `preferredVersions.php` to a `major.minor` and `preferredVersions.wp` to an exact `major.minor.patch` or `major.minor` release (never `latest`, `nightly`, `beta` or a URL), and MUST install third-party plugins only from `https://downloads.wordpress.org/plugin/<slug>.<version>.zip` with an explicit version.
- **FR-003**: Blueprint steps MUST come from the allow-list `installPlugin`, `activatePlugin`, `defineWpConfigConsts`, `runPHP`. A blueprint MUST contain exactly one `runPHP` step, last, whose code is exactly the lab entry line defined in plan.md. No other PHP, SQL or shell appears in a blueprint.
- **FR-004**: No blueprint installs ClickTrail from a zip or URL. The runner mounts the working copy at `wp-content/plugins/click-trail-handler` and the blueprint activates it.

**Fixture mu-plugin**

- **FR-005**: `tools/qa/playground/mu/ct-lab-fixtures.php` MUST do nothing unless the constant `CT_LAB` is true and the file `/lab/scenario.json` exists. Its header states it is lab-only and must never be deployed.
- **FR-006**: The fixture MUST seed data only through the plugin's own PHP API and core option functions: `Installer::run()`, `Touch_Events_Store::record()`, `update_option()` on the plugin's option names (taken from the owning classes' public constants; the one name whose constant is private, 045's `clicutcl_touch_events_provenance_ready`, is a literal that the PHPUnit test of FR-024 looks up in `Installer::UNINSTALL_OPTION_NAMES`). It MUST NOT issue SQL, call `$wpdb` write methods, or write files other than the result file.
- **FR-007**: Fixtures are named sets defined in PHP (`empty`, `baseline`, `delivery-no-endpoint`, `delivery-marker-endpoint`, `consent-mode-on`, `schema6-write-path`). A scenario selects one by name and cannot supply rows, options, PHP or SQL.
- **FR-008**: Seeded data MUST be deterministic: fixed event ids, fixed Unix timestamps, fixed amounts, a fixed `$now` passed to the operation. No value depends on the wall clock or on randomness.
- **FR-009**: The `baseline` fixture MUST include: one attributed purchase (intake `server`, integration `woocommerce`), one attributed and one unattributed form submission (`server`, integration `contact-form-7`: the key conversions are stored with, `Form_Integration_Manager::PLATFORM_KEYS`, not the detector key `cf7`), one partially attributed lead (`webhook`), one sign-up through intake `browser`, one lead whose campaign value contains markup and a leading `=`, a replay of the purchase with a different amount, and one event recorded with consent denied. It MUST include a marker session id and a marker hashed e-mail on at least one row.
- **FR-010**: The fixture MUST call the operation through `CLICUTCL\Services\Operations::run()` with `Access::from_runtime()` after `wp_set_current_user()` for the case's actor (`administrator`: user 1; `anonymous`: user 0). It MUST NOT call a service's `build()` directly and MUST NOT construct `Access` in operator mode.
- **FR-011**: The fixture MUST write exactly one file, `/lab/out/result.json`, with the result contract of plan.md: lab metadata (resolved WordPress, PHP and plugin versions, database engine, Abilities API presence, seed report) and either the envelope or the error code and status.
- **FR-012**: The seed report MUST include: the stored schema version (option `clicutcl_db_version`) and the expected one (`Installer::DB_VERSION`) after `Installer::run()`; `Installer::touch_events_table_ready()` (true, false or null); `Conversions_Query::storage_ready()`; the provenance marker (`Installer::touch_events_provenance_ready()`, or null when the method does not exist because 045 is not merged); the number of `record()` calls; the number of rows the conversions query can see afterwards; and `$wpdb->last_error` after seeding. A storage failure on a given WordPress version or schema is then visible in the result rather than inferred.
- **FR-027**: After `Installer::run()` and before any `record()` call, the fixture MUST check that `Installer::touch_events_table_ready()` is exactly true and that `Conversions_Query::storage_ready()` is true. If either fails, it MUST call no operation and write the result with `lab.error = "storage_not_ready"` and the seed report. This applies to every fixture, `empty` included. The runner reports it as `FAIL` (exit 1), not as an environment failure: the storage not coming up on a pinned WordPress is a compatibility result about the plugin.
- **FR-028**: The `schema6-write-path` fixture MUST, after `Installer::run()`, set the stored schema version to `Installer::TOUCH_EVENTS_MIN_DB_VERSION` and the provenance marker to 0 with `update_option()`, then make the `baseline` `record()` calls. It reproduces the state 045 leaves when the four columns could not be added, as far as the write and read paths see it. It MUST answer `lab.error = "fixture_unavailable"` when `Installer::touch_events_provenance_ready()` does not exist. It issues no DDL: the table keeps the four columns physically, and the README says that this case exercises the column-optional `INSERT` and `SELECT` on SQLite, not an upgrade of a 1.x table.

**Scenarios**

- **FR-013**: `tools/qa/playground/scenarios/` MUST hold ten files, one per core operation of 040: `status.json`, `integrations.json`, `tracking-health.json`, `attribution-summary.json`, `conversions.json`, `delivery-health.json`, `form-inspection.json`, `consent-check.json`, `compatibility.json` and `doctor.json`. (Five of them are additions to the file list of the release plan. `compatibility.json`: caching and optimizer detection is reported by `get-compatibility` only, so without it the `optimizer` blueprint would have no case. The other four close the former open question Q4: 040 gives every operation both an ability name and a CLI path, and these are the reads an agency uses most.) Each file holds cases; each case names a blueprint, a fixture, an actor, one operation id, a JSON input object, a support state and expectations.
- **FR-014**: Expectations are limited to: expected error code or none; envelope `schema`; allowed `status` values; `truncated`; finding codes that must be present and that must be absent, and the exact number of findings with a given code; warning codes that must be present and that must be absent; evidence bases that must and must not appear; assertions on `data` paths (`equals`, `type`, `min`, `max`, `length`); strings that must not appear anywhere in the result; strings that must appear under one named `data` path and nowhere else in the result. Finding messages, labels and other translated text are never asserted.
- **FR-015**: Every operation id in a scenario MUST exist under `operations[]` of a `docs/reference/agent-operations/*.json` file with `readonly: true`. Every expected `schema` MUST equal that operation's `schema`.
- **FR-016**: Together the committed cases MUST cover: each of the ten operations on `wp-minimum` and on `wp-latest`; `list-integrations` on `woocommerce` and `forms-cf7` (states `detected_not_runtime_tested` with fixture `empty` and `runtime_observed` with `baseline`); `check-consent` on `consent-plugin`; `get-compatibility` on `optimizer` (`compat.caching_detected`) and on `wp-minimum` (`compat.abilities_api_unavailable`); `get-attribution-summary` with the `baseline` fixture (totals, `by_status`, group order, revenue), with `group_by: "campaign"` (the hostile campaign confined to `data.groups`) and with `days: 365` (clamp to 90); `doctor` with the `empty` fixture (status and the seven section ids), with `delivery-no-endpoint` (`delivery.endpoint_missing` exactly once) and with `delivery-marker-endpoint` (endpoint markers absent); `get-tracking-health` with `empty` and `baseline`, and on `woocommerce`; `inspect-form` on a site without a form builder; `list-conversions` with `schema6-write-path` (rows returned, interaction and origin `unknown`); one `anonymous` denial; redaction cases for conversions, delivery and the doctor; two clamp cases (`per_page`, `days`).
- **FR-017**: A case that cannot run on Playground, or that needs a slice that is not merged yet, MUST stay in its file with `support: "unsupported"` and a non-empty `unsupported_reason`. The runner reports it and does not boot it. As of the probe above (schema 6), no case is unsupported for storage reasons; a storage failure found later is reported by FR-027 as a failing case, not converted into an `unsupported` mark; the delivery "pending past retry interval" finding is recorded in the README as not covered rather than as an unsupported case, because no case can be written for it.

**Runner**

- **FR-018**: `tools/qa/playground/run.sh [scenario-id ...]` MUST run the named scenarios (all when none is named) with a pinned `@wp-playground/cli` version, one site per case, and write `<out>/<case-id>/result.json`. `CT_LAB_OUT` selects the output directory; the default is a fresh temporary directory whose path is printed.
- **FR-019**: The runner MUST print one line per case (`PASS`, `FAIL` with the first failed expectation, `UNSUPPORTED` with the reason) and exit 0 when no case failed, 1 when an expectation failed or a case reported `storage_not_ready`, 2 when the environment failed (download, boot, missing result file, `services_missing`, `fixture_unavailable`).
- **FR-020**: The runner MUST NOT write inside the repository. `--evidence <file>` writes an EVIDENCE Markdown file from the results of the run just made, at the path given.

**Offline gate**

- **FR-021**: `tools/qa/playground-lab.test.js` MUST validate, with Node built-ins only and no network: every blueprint against FR-002 to FR-004; every scenario against FR-013 to FR-017; that every blueprint and fixture referenced exists (fixture names are read from the fixture file's declared list); that every blueprint is used by at least one case; that case ids are unique; that the runner's pinned CLI version is an exact version.
- **FR-022**: The gate MUST include negative cases built in memory (unknown operation, unpinned WordPress, slug-only plugin, forbidden step, foreign `runPHP` code, missing fixture, unsupported without reason) and MUST fail if any of them is accepted.
- **FR-023**: `package.json` MUST gain a script `test:playground` that runs the gate, and `.github/workflows/quality-gates.yml` MUST run it. The step needs no dependency install and no network.
- **FR-024**: A PHPUnit test MUST load the fixture file in the unit bootstrap (it defines functions only) and assert the properties of FR-006 to FR-009 that do not need a database, that every finding and warning code named in a scenario occurs as a string literal under `includes/Services/`, that every `db.version` value a `status` case pins equals `Installer::DB_VERSION`, and that every option name a fixture writes is in `Installer::UNINSTALL_OPTION_NAMES` or is the value of a public constant of its owning class.

**Documentation and evidence**

- **FR-025**: `tools/qa/playground/README.md` MUST state: what the lab is and is not; prerequisites; how to run one case and all cases; the matrix with pinned versions; the scenario and result contracts in brief; the storage finding of this spec with its date and versions; what is not covered; and, until an EVIDENCE file is committed, that the scenarios have not been run.
- **FR-026**: An EVIDENCE file is committed only if produced by an actual run of the runner. It MUST state the stored and expected schema version and the provenance marker per case, taken from the seed reports. If 045 ships in the same release, the run that produces the committed EVIDENCE file (T022, T023) is made on a base that contains 045; an EVIDENCE file from a schema-6 base says "schema 6" in its header, is replaced after 045 merges, and is not cited for a schema-7 release. If the implementer cannot run the lab (no network, 040 not merged), no EVIDENCE file is committed and the README and the Status line of this spec say so.

### Security Requirements

- **SR-001** (capability): operations are reached only through `Operations::run()` with a runtime `Access`; the lab adds no path that bypasses the `manage_options` check, and one committed case proves the denial.
- **SR-002** (no arbitrary code): scenario and blueprint files cannot carry PHP, SQL or shell. The gate enforces the step allow-list and the single fixed `runPHP` line; the fixture reads from a scenario only the keys `operation`, `input`, `fixture`, `actor` and `id`, validates `operation` against `Operations::get()`, `fixture` and `actor` against fixed lists, and passes `input` to the operation unchanged (the operation validates it).
- **SR-003** (deployment guard): the fixture is inert without `CT_LAB` and the mounted scenario file, registers no hook, route, shortcode or admin page, and never runs on a normal request even inside the lab (it runs only from the blueprint's entry line).
- **SR-004** (redaction): fixtures seed markers for a session id, a hashed e-mail, a provider secret and an endpoint URL with a path and query; committed cases assert none of them appears in any result. Marker values are obviously synthetic (`ct-lab-marker-…`, `capture.invalid`) and no real credential, token or personal data is committed.
- **SR-005** (bounded queries): the lab issues no query of its own. Seed sets are fixed and small (at most 10 `record()` calls). Scenario inputs go through the services' clamps; one case passes `per_page: 5000` and expects the clamp (`data.per_page` 100 and warning `input.clamped`), and one passes `days: 365` to `get-attribution-summary` and expects `data.window.days` 90 with the same warning. The doctor cases run on sites with no form builder, so the unbounded form read 040 lists under Known limitations is not exercised.
- **SR-006** (untrusted stored values): the hostile campaign value of FR-009 is asserted to come back as data only: under `data.rows` for `list-conversions` and under `data.groups` for `get-attribution-summary`, and nowhere else in either result (not in a finding message, a warning, evidence or a group key outside `data`). The runner and the gate treat every result file as data: they parse JSON and compare values, never evaluate, never interpolate a result value into a shell command or a file path. Case ids used in paths match `^[a-z0-9][a-z0-9.-]{0,79}$`.
- **SR-007** (supply chain): third-party code is fetched only from `downloads.wordpress.org` and the npm registry at pinned versions, only when a maintainer runs the lab. CI downloads nothing for this slice.
- **SR-008** (no outbound traffic from the site): no fixture enables delivery with a reachable endpoint: the endpoint is either empty or a URL on the reserved `.invalid` top-level domain. The fixture dispatches no event (it calls `Touch_Events_Store::record()` directly, never `Dispatcher::dispatch()`). No case calls `Dispatcher::health_check()` or processes the queue.

### Backward Compatibility

- **BC-001**: No file under `includes/`, `assets/`, `clicutcl.php` or `uninstall.php` changes. Plugin behaviour on WordPress 6.5 and later is untouched.
- **BC-002**: The lab itself covers WordPress 6.5: `wp-minimum` pins it, and the fixture uses only functions present there. The Abilities API is feature-detected (`function_exists( 'wp_register_ability' )`) and only reported in lab metadata; no case requires it.
- **BC-003**: Existing npm scripts, PHPUnit suites and the podman harness are unchanged. `REQUIRED_CI_COMMANDS` in `tools/qa/quality-ratchet.js` is not edited.
- **BC-004**: The release zip is unchanged: `tools/`, `docs/`, `specs/` and `tests/` are already excluded.

### Non-Goals

- Replacing PHPUnit or the podman E2E harness. The harness stays the source of runtime evidence for browser, form, checkout and MariaDB behaviour.
- Browser scenarios, form submissions, checkouts, front-end script checks.
- Ability or WP-CLI scenarios (048).
- A CI job that boots Playground. It needs network access and has not been shown running in CI.
- Rows in `docs/guides/FEATURE-TEST-MATRIX.md`, `config/feature-test-matrix.json` or `docs/reference/integration-capabilities.json`: a lab case is not a new evidence level, and those files are owned by 048 or by integration slices.
- Multisite, MySQL-specific behaviour, performance measurement.
- A real schema upgrade (a table created by 1.x and altered by 2.0). It needs either an older ClickTrail zip in a blueprint (FR-004 forbids installing ClickTrail from anywhere but the working copy) or DDL in the fixture (FR-006, SR-002). That path is tested on MariaDB by 045 (`tools/qa/touch-events-db.test.php`, its tasks T013 and T014, a merge gate there). The lab covers only the column-optional write and read path (FR-028).
- Forms with fields for `inspect-form`. Creating a form needs a builder's own API, which the fixture may not call; the lab covers the operation on a site with no builder.
- Any plugin runtime code, option, hook or setting.

### Key Entities

- **Blueprint**: a Playground blueprint (v1 JSON) pinning WordPress, PHP and third-party plugin versions.
- **Fixture**: a named, fixed seed set defined in the mu-plugin.
- **Scenario file**: cases for one operation.
- **Case**: blueprint + fixture + actor + operation + input + expectations + support state.
- **Result**: the JSON file the fixture writes for one case.
- **EVIDENCE file**: a dated record generated from results of one real run.

## Success Criteria

- **SC-001**: `npm run test:playground` passes on the slice and fails on the base commit (file absent), offline, in under 5 seconds, with no `npm install`.
- **SC-002**: Each of the seven negative cases of FR-022 is rejected with a message naming the file and field.
- **SC-003**: With 040 merged and network access, `tools/qa/playground/run.sh` completes every supported case; two consecutive runs produce byte-identical `result.json` files per case.
- **SC-004**: Every case defined is in exactly one of three states visible in the runner output and the README: passed in a recorded run, defined but not yet run, unsupported with a reason. None is silently skipped.
- **SC-005**: `git diff --stat` shows only the files listed in plan.md; the quality ratchet reports no growth; no file under `includes/` changes.
- **SC-006**: No README or EVIDENCE sentence claims a result for a case that has no result file from a real run.

## Assumptions

- **A1**: 040 delivers `Operations::run( string $id, array $input, Access $access, ?int $now )`, `Access::from_runtime()`, the envelope and the snapshot `docs/reference/agent-operations/core.json` as its plan describes. If names differ at merge, the fixture and the gate follow the merged code and this spec is corrected in the same PR.
- **A2**: Finding codes and `data` paths used in expectations are those of 040's plan (`storage.table_not_ready`, `integrations.detected_not_runtime_tested`, `delivery.endpoint_missing`, `consent.needs_verification`, `tracking.no_attributed_conversion`, the doctor's section order and its one-copy-per-code rule, the summary's group order, ...). They are confirmed against merged code in T001 and by the PHPUnit literal check of FR-024.
- **A3**: `@wp-playground/cli` 3.1.68 options used here (`run-blueprint`, `--blueprint`, `--mount`, `--define-bool`, `--php`, `--wp`) were read from its `--help` output and exercised in the probe runs. Its exit code when a blueprint step throws, and its behaviour without network, were not exercised (plan.md, assumptions P1 and P2).
- **A4**: Complianz 7.5.9 and Autoptimize 3.1.18 (current on wordpress.org on 2026-12-11) and the versions the podman harness pins (Contact Form 7 6.2.2, WooCommerce 11.2.2) boot on Playground with the pinned WordPress. Only Contact Form 7 6.1.4 on WordPress 6.8.3 was actually booted. T020 confirms or replaces each pin.
- **A5**: `preferredVersions.wp` accepts an exact patch release. `6.8.3` was exercised; `6.5` resolved to 6.5.15.
- **A6**: Adding one test step to `quality-gates.yml` is a test, not a new quality gate in the sense of `AGENTS.md` ("new check, new metric, changed threshold"), because it changes no threshold and is not added to the ratchet's required commands. See Open questions in plan.md.
- **A7**: 045 delivers `Installer::TOUCH_EVENTS_MIN_DB_VERSION`, `Installer::touch_events_provenance_ready()` and the marker option `clicutcl_touch_events_provenance_ready` (listed in `UNINSTALL_OPTION_NAMES`) as its plan describes, and `Conversions_Query::storage_ready()` keeps meaning "the touch write path can record". Read from `specs/045-agentic-attribution-dimensions/`, not from code. Whether 045 ships in 2.0.0 is the maintainer's decision (045 Review decisions); this spec works either way and says what differs.

## Review decisions

Three findings were reviewed (PM, PO). All three are applied; two with a change.

Applied:

- **Storage probe ran at schema 6 (PM, minor).** Applied (section "Schema 7", US1 scenario 5, FR-012, FR-026, FR-027, T022, T023). Two changes to the proposal. (a) The seed report records more than the two values named: stored and expected version, `touch_events_table_ready()`, `storage_ready()` and 045's provenance marker, because 045 as revised has a third state on SQLite (columns not added, version stays 6, conversions still recorded) that the two values alone would not tell apart from "045 not merged". (b) `storage_not_ready` is reported as `FAIL` (exit 1), not as an environment failure (exit 2) like the other `lab.error` values: it is a result about the plugin on that WordPress, and exit 2 would let it be read as "the lab could not run".
- **Catalog symmetry (PO, major, "all").** The 047 part is applied: plan Q4 is closed (the entry stays, marked closed, so that "047 Q4" in 040, 042 and 048 still resolves) and the four missing scenario files are added (FR-013). 040 already closes its open question 1 (ten operations, each with both names); nothing else in this spec depended on the asymmetry, because the lab calls `Operations::run()` and names no ability or CLI path. Ability and CLI scenarios stay with 048.
- **Lab leaves out the agency reads and the 1.x upgrade (PO, minor).** Applied with two changes. (a) Besides `attribution-summary.json` and `doctor.json`, `tracking-health.json` and `form-inspection.json` are added, so that FR-016 can say "each of the ten operations" and Q4 goes entirely; 040's and 042's hand-over lists ask for the tracking-health file. `inspect-form` is covered only on a site with no form builder (Non-Goals). "Present once" and "returned as data" were not expressible in the scenario contract, so it gains three expectation kinds (a finding count, absent warnings, a string confined to one `data` path); the last two also back two assertions the earlier draft's case table made without a contract field for them. (b) The schema-6 case is added, since 045 adopted the column-optional write path, but under the name `schema6-write-path` instead of `schema6-table`: the fixture may not issue DDL (FR-006, SR-002), so it sets the stored version and the marker through `update_option()` and the table keeps its columns. The case proves that the marker-off `INSERT` and `SELECT` work on SQLite and that rows read `unknown`. It does not prove an upgrade of a real 1.x table; that stays a non-goal here and is 045's MariaDB test.

Rejected: none.

Corrections made in the same pass, not raised by the review:

- The `baseline` fixture stored form submissions with integration `cf7`. That is `Setup_Detector`'s key; conversions are stored with `contact-form-7` (`Form_Integration_Manager::PLATFORM_KEYS`), which is what 040's `list-integrations` matches and what 045 classifies as a form origin. With `cf7` the case `integrations.forms-cf7.baseline` could not have reached `runtime_observed`.
- Case ids in three files did not start with the file id although the contract requires it (`delivery.…`, `consent.…`, `compat.…`). They are now `delivery-health.…`, `consent-check.…`, `compatibility.…`.

Edits these decisions need in other specs (not made here; this revision was limited to `specs/047-playground-compatibility-lab/`):

- 045: if it merges after 047, bump the `db.version` pin in `tools/qa/playground/scenarios/status.json` to 7 (the PHPUnit check of FR-024 fails until then) and switch `conversions.wp-latest.schema6-write-path` to `supported`. Its plan's risk row "What the driver does is 047's to record" is met by T022.
- 048: an EVIDENCE file of this lab is cited only if its header names the schema version of the release. `cli.json` and `abilities.json` can now mirror ten operations without a special case.
