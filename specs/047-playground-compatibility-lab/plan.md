# Implementation Plan: WordPress Playground blueprints and scenarios for a compatibility lab

**Branch**: `047-playground-compatibility-lab` | **Date**: 2026-12-11 | **Spec**: [spec.md](spec.md)

**Input**: [spec.md](spec.md); read-only mapping of `main` @ `5a77d42` (1.16.0); `specs/040-application-services/plan.md` for the contracts the lab calls; `specs/045-agentic-attribution-dimensions/` for schema 7 and the provenance marker; four Playground probe runs made on 2026-12-11 (listed under Verification).

## Summary

A dev-only directory `tools/qa/playground/` holds six pinned blueprints, one fixture mu-plugin, ten scenario files (one per core operation of 040, 38 cases), a runner and a README. The fixture seeds fixed data through `Installer::run()`, `Touch_Events_Store::record()` and `update_option()`, checks that storage came up, calls one read-only operation through `CLICUTCL\Services\Operations::run()` and writes one result file that records the schema version it ran on. An offline Node test validates blueprints and scenarios against the committed operation catalog and runs in CI; a PHPUnit test checks the fixture's seed data. No plugin runtime file changes. Booting Playground needs network access and stays a maintainer command.

## Technical Context

**Language/Version**: Bash and Node >= 20 (runner, gate; Node built-ins only); PHP >= 8.1 (fixture mu-plugin); JSON (blueprints, scenarios).

**Primary Dependencies**: `@wp-playground/cli` pinned to `3.1.68`, fetched by `npx` at run time. Not added to `package.json` (the repository commits no lockfile entry for it and CI never installs it).

**Storage**: none added. The lab's sites use Playground's SQLite backend; the plugin's four tables are created there by the plugin's own installer.

**Testing**: `node tools/qa/playground-lab.test.js` (offline gate); PHPUnit 9.6 for the fixture's seed data; the lab run itself (manual, network).

**Target Platform**: maintainer machines and, for the gate only, GitHub Actions `ubuntu-latest`.

**Project Type**: single WordPress plugin; this slice is QA tooling.

**Performance Goals**: gate under 5 seconds. One case boots one site (about 15 to 25 seconds each in the probe runs, on a 4-CPU machine with a warm download cache), so a full run of the 38 cases is expected to take 10 to 16 minutes; not measured.

**Constraints**: quality ratchet (no new suppression, baseline entry or skipped test; the ratchet counts `tools/**/*.js` and `tests/**/*.php`); the fixture must not need a `phpcs:ignore` (`tools/` is outside `phpcs.xml.dist`, and it still carries none); no network in CI for this slice; `REQUIRED_CI_COMMANDS` not edited.

**Scale/Scope**: 22 new lab files, 1 new PHPUnit test, 1 new reference doc; 4 existing files touched (`package.json`, `quality-gates.yml`, `changelog.txt`, `docs/guides/CODE-QUALITY.md`).

## Constitution Check

`.specify/memory/constitution.md` is the unfilled template, so it sets no gates. The gates that apply are in `AGENTS.md`:

| Gate | How this plan meets it |
|---|---|
| No loosened checks | No suppression, no baseline entry, no skipped test, no `continue-on-error`. An unsupported lab case is data in a scenario file reported by the runner, not a skipped test. |
| Do not edit expectations to fit | No existing test, fixture or spec is edited. |
| Quality-gate changes need an ADR | One test step is added to `quality-gates.yml`; no threshold or required command changes. Treated as a test, not a gate (spec A6); Open question Q1 asks the maintainer to confirm. |
| Docs triggers hit | Quality posture: `docs/guides/CODE-QUALITY.md` (one paragraph). Plus this slice's own reference doc and `changelog.txt`. |
| Docs triggers not hit | No REST/auth, storage, admin, integration-behaviour, bootstrap or file-layout change under `includes/`, so `REST-API.md`, `HOOKS-REFERENCE.md`, `DATA-MODEL.md`, `SECURITY-PRIVACY.md`, `OPERATIONS-RUNBOOK.md`, `SETTINGS-AND-ADMIN.md`, `INTEGRATIONS.md`, `CODE-MAP.md` and `PLUGIN-OVERVIEW.md` are not touched. `FEATURE-TEST-MATRIX.md` is left to 048. |

## Verification of external APIs

### Playground CLI (`@wp-playground/cli` 3.1.68)

Read from `--help` and exercised on 2026-12-11 unless marked.

| Item | Status |
|---|---|
| `run-blueprint --blueprint=<file>` (runs steps, no server) | exercised, exit 0 |
| `--mount=/host:/vfs` for the plugin directory, `wp-content/mu-plugins`, and a `/lab` directory holding `scenario.json` and `out/` | exercised; a file written by PHP under the mount appears on the host |
| Blueprint `preferredVersions` `{ "php": "8.1", "wp": "6.5" }` and `{ "php": "8.2", "wp": "6.8.3" }` | exercised; resolved to 6.5.15 / 8.1.34 and 6.8.3 / 8.2.36 |
| Step `activatePlugin` with `pluginPath: "click-trail-handler/clicutcl.php"` on a mounted plugin | exercised |
| Step `installPlugin` with `pluginData: { "resource": "url", "url": "https://downloads.wordpress.org/plugin/contact-form-7.6.1.4.zip" }`, `options.activate` | exercised |
| Step `defineWpConfigConsts` with `consts: { "CT_LAB": true }` | exercised; constant visible after `wp-load.php` |
| Step `runPHP` with `code` requiring `/wordpress/wp-load.php` | exercised |
| `--define-bool NAME true` | exercised; not used by the lab (the blueprint step is enough) |
| Exit code of `run-blueprint` when a step throws, and what it prints | **not exercised: assumption P1** |
| Behaviour with no network, and whether downloads are cached between runs | **not exercised: assumption P2** |
| WooCommerce 11.2.2, Complianz 7.5.9, Autoptimize 3.1.18, Contact Form 7 6.2.2 booting on SQLite with the pinned WordPress | **not exercised: assumption P3** |
| Blueprint JSON schema rejecting unknown top-level keys | not relied on: lab metadata lives in scenario files, blueprints carry only `$schema`, `meta.title`, `preferredVersions`, `steps` |

Facts observed inside Playground that shape the design: `wp_get_environment_type()` returns `production`, so it cannot guard the fixture; user 1 exists and has `manage_options`; no user is logged in during `runPHP`; `WP_CLI` is not defined.

### WordPress functions the fixture calls

Each was found as a function declaration in the 7.2 stubs (`php-stubs/wordpress-stubs`): `wp_set_current_user`, `get_user_by`, `current_user_can`, `update_option`, `get_option`, `delete_option`, `is_wp_error`, `wp_json_encode`, `get_bloginfo`, `get_current_blog_id`. All exist in WordPress 6.5 (none is newer than 3.0 except `wp_json_encode`, 4.1). `function_exists( 'wp_register_ability' )` is a feature test only; the stubs mark `wp_register_ability` `@since 6.9.0`. No hook is added, so no hook name needs verifying.

### Plugin APIs the fixture calls

| API | Source | Status |
|---|---|---|
| `CLICUTCL\Database\Installer::run()`, `DB_VERSION`, `DB_VERSION_OPTION` | `includes/database/class-installer.php` | exists; exercised in the probe |
| `CLICUTCL\Database\Touch_Events_Store::record( array $event_data, bool $consent_allowed, int $blog_id, string $intake, string $integration )` | `includes/database/class-touch-events-store.php:48` | exists; exercised |
| `CLICUTCL\Admin\Conversions_Query::page()`, `normalize_filters()` (for the seed report's visible-row count) | `includes/admin/class-conversions-query.php:265`, `:127` | exists; exercised |
| Option names `CLICUTCL\Server_Side\Settings::OPTION_SITE` (`clicutcl_server_side`; keys `enabled`, `endpoint_url`, `adapter` read by `Dispatcher`), `CLICUTCL\Modules\Consent_Mode\Consent_Mode_Settings::OPTION` (`clicutcl_consent_mode`), `CLICUTCL\Settings\Attribution_Settings::OPTION_NAME` | read from code | exist; the stored shape each `get()` expects is confirmed in T001 (**assumption P4**) |
| `CLICUTCL\Database\Installer::touch_events_table_ready(): ?bool` | `includes/database/class-installer.php:123` | exists; its option was read in the probe |
| `CLICUTCL\Admin\Conversions_Query::storage_ready(): bool` | `includes/admin/class-conversions-query.php:247` | exists; exercised. Today it compares the stored version with `DB_VERSION`; 045 changes that to `TOUCH_EVENTS_MIN_DB_VERSION` |
| `Installer::UNINSTALL_OPTION_NAMES` (public) | `includes/database/class-installer.php:78` | exists |
| `Installer::TOUCH_EVENTS_MIN_DB_VERSION`, `Installer::touch_events_provenance_ready(): bool`, option `clicutcl_touch_events_provenance_ready` (its constant is private) | `specs/045-agentic-attribution-dimensions/plan.md` | **not in code yet: spec A7**; feature-tested with `method_exists()` |
| `CLICUTCL\Services\Operations::run()`, `::get()`, `CLICUTCL\Services\Access::from_runtime()` | `specs/040-application-services/plan.md` | **not in code yet: spec A1** |

## Design

### Directory

```text
tools/qa/playground/
├── README.md
├── run.sh                         # runner (bash): boots one site per case
├── lab.js                         # shared Node module: load, validate, compare, evidence
├── blueprints/
│   ├── wp-minimum.json
│   ├── wp-latest.json
│   ├── woocommerce.json
│   ├── forms-cf7.json
│   ├── consent-plugin.json
│   └── optimizer.json
├── mu/
│   └── ct-lab-fixtures.php
└── scenarios/
    ├── status.json
    ├── integrations.json
    ├── tracking-health.json
    ├── attribution-summary.json
    ├── conversions.json
    ├── delivery-health.json
    ├── form-inspection.json
    ├── consent-check.json
    ├── compatibility.json
    └── doctor.json
tools/qa/playground-lab.test.js    # offline gate
tests/unit/PlaygroundLabFixturesTest.php
docs/reference/COMPATIBILITY-LAB.md
```

Six files are additions to the release plan's list: `lab.js` (the runner and the gate must apply the same validation and the same comparison; one module avoids two copies) and five scenario files, `compatibility.json`, `tracking-health.json`, `attribution-summary.json`, `form-inspection.json` and `doctor.json` (spec FR-013). There is now one scenario file per row of 040's operation table.

### Blueprints

Shape (Playground blueprint v1):

```json
{
  "$schema": "https://playground.wordpress.net/blueprint-schema.json",
  "meta": { "title": "ClickTrail lab: Contact Form 7" },
  "preferredVersions": { "php": "8.3", "wp": "7.2" },
  "steps": [
    { "step": "defineWpConfigConsts", "consts": { "CT_LAB": true } },
    {
      "step": "installPlugin",
      "pluginData": { "resource": "url", "url": "https://downloads.wordpress.org/plugin/contact-form-7.6.2.2.zip" },
      "options": { "activate": true }
    },
    { "step": "activatePlugin", "pluginPath": "click-trail-handler/clicutcl.php" },
    { "step": "runPHP", "code": "<?php require '/wordpress/wp-load.php'; ct_lab_run();" }
  ]
}
```

| Blueprint | WordPress | PHP | Third-party plugin (pin) | Purpose |
|---|---|---|---|---|
| `wp-minimum` | `6.5` (resolved 6.5.15 on 2026-12-11; pin the patch release if T020 shows it is accepted) | `8.1` | none | oldest supported pair; no Abilities API |
| `wp-latest` | `7.2` (`Tested up to` in `readme.txt:7`) | `8.3` | none | newest declared; Abilities API present |
| `woocommerce` | `7.2` | `8.3` | `woocommerce` 11.2.2 (the pin of `tools/qa/e2e/woo-setup.sh:7`) | commerce detection, HPOS field |
| `forms-cf7` | `7.2` | `8.3` | `contact-form-7` 6.2.2 (the pin of `tools/qa/e2e/setup.sh:7`) | form detection and capture state |
| `consent-plugin` | `7.2` | `8.3` | `complianz-gdpr` 7.5.9 | CMP detection (`CMPLZ_VERSION`) |
| `optimizer` | `7.2` | `8.3` | `autoptimize` 3.1.18 | caching detection (`AUTOPTIMIZE_PLUGIN_VERSION`) |

Gate rules for a blueprint (function `validateBlueprint( name, json )` in `lab.js`):

- top-level keys ⊆ `$schema`, `meta`, `preferredVersions`, `steps`; `landingPage`, `login`, `features`, `plugins`, `constants`, `siteOptions` shorthand keys are rejected (one way to say each thing);
- `preferredVersions.php` matches `^\d+\.\d+$`; `preferredVersions.wp` matches `^\d+\.\d+(\.\d+)?$`;
- every step's `step` ∈ `installPlugin | activatePlugin | defineWpConfigConsts | runPHP`;
- `installPlugin.pluginData` is exactly `{ resource: "url", url }` with `url` matching `^https://downloads\.wordpress\.org/plugin/[a-z0-9-]+\.\d+(\.\d+){1,3}\.zip$`;
- `activatePlugin.pluginPath` is `click-trail-handler/clicutcl.php` (third-party plugins are activated by `installPlugin`), exactly once;
- `defineWpConfigConsts.consts` is exactly `{ "CT_LAB": true }`, exactly once;
- exactly one `runPHP`, last, with `code` strictly equal to the constant `LAB_ENTRY` = `<?php require '/wordpress/wp-load.php'; ct_lab_run();`.

### Scenario file contract (`contract: 1`)

```json
{
  "contract": 1,
  "id": "conversions",
  "operation": "list-conversions",
  "cases": [
    {
      "id": "conversions.wp-latest.baseline",
      "blueprint": "wp-latest",
      "fixture": "baseline",
      "actor": "administrator",
      "input": { "per_page": 20 },
      "support": "supported",
      "unsupported_reason": "",
      "expect": {
        "error": null,
        "schema": "clicktrail/conversions.v1",
        "status": ["ok", "attention"],
        "truncated": false,
        "findings": { "present": [], "absent": ["storage.table_not_ready"] },
        "evidence": { "include": ["runtime"], "exclude": [] },
        "data": [
          { "path": "total", "equals": 5 },
          { "path": "rows", "length": 5 },
          { "path": "rows.0.interaction.type", "type": "string" }
        ],
        "must_not_contain": ["ct-lab-marker-session", "ct-lab-marker-hashed-email"]
      }
    }
  ]
}
```

| Field | Type | Rule |
|---|---|---|
| `contract` | int | `1` |
| `id` | string | equals the file name without `.json` |
| `operation` | string | operation id; in `operations[]` of an `agent-operations/*.json` file with `readonly: true`; one operation per file |
| `cases[].id` | string | `^[a-z0-9][a-z0-9.-]{0,79}$`, unique across all files, starts with the file id followed by a dot |
| `cases[].blueprint` | string | a file in `blueprints/` |
| `cases[].fixture` | string | a name in the fixture file's `CT_LAB_FIXTURES` list |
| `cases[].actor` | string | `administrator | anonymous` |
| `cases[].input` | object | JSON object; keys ⊆ the operation's `input_schema.properties` (values are not range-checked by the gate: clamp cases need out-of-range values) |
| `cases[].support` | string | `supported | unsupported` |
| `cases[].unsupported_reason` | string | non-empty iff `unsupported`; at most 300 characters |
| `expect.error` | string or null | `^clicktrail_[a-z_]+$`; when set, `schema`, `status`, `findings`, `evidence`, `data` must be absent |
| `expect.schema` | string | equals the catalog operation's `schema` |
| `expect.status` | string[] | subset of `ok | attention | critical`, non-empty |
| `expect.truncated` | bool | optional |
| `expect.findings.present`, `.absent` | string[] | each `^[a-z0-9_]+(\.[a-z0-9_]+)+$`; disjoint |
| `expect.findings.count` | object | optional; finding code (same pattern) → integer 0 to 100; the number of entries of `findings[]` with that code must equal it. A code with count 0 must not also be in `present`; at most 5 codes |
| `expect.warnings.present`, `.absent` | string[] | optional; same pattern; disjoint |
| `expect.evidence.include`, `.exclude` | string[] | subset of `runtime | configuration | inference`; disjoint |
| `expect.data[]` | object[] | `path` (dot path under `data`, numeric segments index lists) plus exactly one of `equals` (scalar or null), `type` (`string | int | float | bool | null | array | object`), `min`, `max` (number), `length` (int); at most 20 per case |
| `expect.must_not_contain` | string[] | optional; each at least 8 characters; searched in the raw result text |
| `expect.confined[]` | object[] | optional; `{ "text": string, "under": path }`; `text` at least 8 characters and free of `"` and `\`, `under` a dot path under `data` (same segment rules as `expect.data[].path`). Passes when `text` occurs in at least one string value below `data.<under>` and, after that subtree is removed from the parsed result, in no key or string value of what remains. At most 3 per case |

Unknown keys at any level are rejected by the gate.

### Result file contract (`/lab/out/result.json`, `contract: 1`)

```json
{
  "contract": 1,
  "case": "conversions.wp-latest.baseline",
  "lab": {
    "wp": "7.2",
    "php": "8.3.37",
    "plugin": "1.16.0",
    "db_engine": "sqlite",
    "wpdb_class": "WP_SQLite_DB",
    "abilities_api": true,
    "now": "2027-01-01T00:00:00Z",
    "error": null,
    "seed": {
      "fixture": "baseline",
      "db_version": 6,
      "db_expected_version": 6,
      "touch_events_ready": true,
      "storage_ready": true,
      "provenance_ready": null,
      "options_written": 0,
      "record_calls": 8,
      "rows_visible": 5,
      "db_error": ""
    }
  },
  "error": null,
  "result": { "schema": "clicktrail/conversions.v1", "…": "the 040 envelope, unchanged" }
}
```

| Field | Type | Notes |
|---|---|---|
| `contract` | int | `1` |
| `case` | string | the case id, after validation against the pattern |
| `lab.wp`, `.php`, `.plugin` | string | `get_bloginfo( 'version' )`, `PHP_VERSION`, `CLICUTCL_VERSION` |
| `lab.db_engine` | string | `DB_ENGINE` when defined, else `mysql` |
| `lab.wpdb_class` | string | `get_class( $wpdb )` |
| `lab.abilities_api` | bool | `function_exists( 'wp_register_ability' )` |
| `lab.now` | string | the fixed instant, UTC ISO 8601 |
| `lab.error` | string or null | `plugin_missing | services_missing | scenario_invalid | fixture_unknown | actor_unknown | operation_unknown | fixture_unavailable | storage_not_ready`; when set, `result` and `error` are null. `lab.seed` is present for `storage_not_ready` and absent for the others, which are raised before seeding |
| `lab.seed.fixture` | string | fixture name |
| `lab.seed.db_version` | int | option `clicutcl_db_version` after `Installer::run()` and after the fixture's option writes |
| `lab.seed.db_expected_version` | int | `Installer::DB_VERSION` (6 on `5a77d42`, 7 once 045 is merged) |
| `lab.seed.touch_events_ready` | bool or null | `Installer::touch_events_table_ready()`; null = never checked |
| `lab.seed.storage_ready` | bool | `Conversions_Query::storage_ready()` |
| `lab.seed.provenance_ready` | bool or null | `Installer::touch_events_provenance_ready()` when the method exists, else null (045 not merged) |
| `lab.seed.options_written` | int | count of `update_option()` calls made |
| `lab.seed.record_calls` | int | count of `Touch_Events_Store::record()` calls made |
| `lab.seed.rows_visible` | int | `Conversions_Query::page( normalize_filters( array() ), 1, 100 )['total']` |
| `lab.seed.db_error` | string | `$wpdb->last_error` after seeding, cut to 200 characters |
| `error` | object or null | `{ "code": string, "status": int }` from the `WP_Error`; the message is not copied |
| `result` | object or null | `Operations::run()`'s array, unchanged |

Written with `wp_json_encode( $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES )`. If encoding fails the fixture writes `{ "contract": 1, "lab": { "error": "encode_failed" } }`.

### Fixture mu-plugin (`tools/qa/playground/mu/ct-lab-fixtures.php`)

Global functions, prefix `ct_lab_`, no class, no hook, no top-level side effect: loading the file only defines constants and functions, which is what lets PHPUnit include it.

```text
const CT_LAB_NOW      = 1798761600;            // 2027-01-01T00:00:00Z
const CT_LAB_FIXTURES = array( 'empty', 'baseline', 'delivery-no-endpoint', 'delivery-marker-endpoint', 'consent-mode-on', 'schema6-write-path' );
const CT_LAB_ACTORS   = array( 'administrator', 'anonymous' );

ct_lab_run(): void                              // entry; returns at once unless defined( 'CT_LAB' ) && CT_LAB && is_readable( '/lab/scenario.json' )
ct_lab_read_case(): ?array                      // json_decode; keeps only id, operation, input, fixture, actor; validates each
ct_lab_fixture_events( string $fixture ): array // list of { event: array, consent: bool, intake: string, integration: string }; pure
ct_lab_fixture_options( string $fixture ): array// option name => value; pure
ct_lab_fixture_available( string $fixture ): bool // false only for schema6-write-path when Installer::touch_events_provenance_ready() does not exist
ct_lab_seed( string $fixture ): array           // Installer::run(), update_option(), storage check, Touch_Events_Store::record(); returns the seed report
ct_lab_storage_ready( array $seed ): bool       // pure: true === touch_events_ready && true === storage_ready
ct_lab_write( array $out ): void                // the only file write
```

The gate reads the fixture names from the `CT_LAB_FIXTURES` line with a regular expression (it does not run PHP); the PHPUnit test asserts that line parses to the same list as the constant, so the two cannot drift.

`ct_lab_run()` order: read and validate the case → check `class_exists( 'CLICUTCL\Database\Installer' )` (`plugin_missing`) → check `class_exists( 'CLICUTCL\Services\Operations' )` (`services_missing`) → `Operations::get( $operation )` not null and `readonly` true (`operation_unknown`) → `ct_lab_fixture_available()` (`fixture_unavailable`) → seed → `ct_lab_storage_ready()` (`storage_not_ready`: write the result with the seed report and return; no operation is called) → `wp_set_current_user( 'administrator' === $actor ? 1 : 0 )` → `Operations::run( $operation, $input, Access::from_runtime(), CT_LAB_NOW )` → write. Seeding happens before the user is set and does not depend on a user.

`ct_lab_seed()` order: `Installer::run()` → the fixture's `update_option()` calls → read `db_version`, `db_expected_version`, `touch_events_ready`, `storage_ready`, `provenance_ready` → if storage is not ready, stop here with `record_calls` 0 → the fixture's `record()` calls → `rows_visible`, `db_error`. The storage values are read after the option writes, so `schema6-write-path` reports the state its rows were written in (6, expected 7, marker false). The check uses `Conversions_Query::storage_ready()` rather than a version comparison of its own, so it follows whichever gate the write path uses: `DB_VERSION` today, `TOUCH_EVENTS_MIN_DB_VERSION` after 045. `Touch_Events_Store::insert()` applies the same two tests and returns without writing when they fail, which is why a case could otherwise pass on an empty table.

Fixture sets:

| Fixture | Options | `record()` calls |
|---|---|---|
| `empty` | none | none |
| `baseline` | none | the eight calls below |
| `delivery-no-endpoint` | server-side option: `enabled` 1, `endpoint_url` `''`, `adapter` `generic` | none |
| `delivery-marker-endpoint` | server-side option: `enabled` 1, `endpoint_url` `https://capture.invalid/collect/ct-lab-marker-path?key=ct-lab-marker-secret`, `adapter` `generic` | none |
| `consent-mode-on` | consent-mode option: enabled, CMP source `auto` (shape per `Consent_Mode_Settings`, T001) | none |
| `schema6-write-path` | `Installer::DB_VERSION_OPTION` = `Installer::TOUCH_EVENTS_MIN_DB_VERSION` (6); `clicutcl_touch_events_provenance_ready` = 0 | the eight calls below |

`schema6-write-path` needs 045 (spec FR-028, A7). With the marker at 0, 045's `record()` removes the four provenance keys before the `INSERT` and `Conversions_Query::columns()` leaves them out of the `SELECT`, so both statements are the schema-6 ones; the four physical columns take their `DEFAULT 'unknown'`. The fixture runs in the `runPHP` step, which is neither an admin request, cron nor WP-CLI, so 045's `maybe_upgrade()` does not raise the version again during the run (045 FR-031). No DDL is issued, so this is not a schema-6 table.

`baseline` calls, all with blog id `get_current_blog_id()`; `timestamp` = `CT_LAB_NOW` minus the offset shown:

| # | `event_name` | `event_id` | intake | integration | consent | attribution | other | offset |
|---|---|---|---|---|---|---|---|---|
| 1 | `purchase` | `ct-lab-0001` | `server` | `woocommerce` | true | `lt_source` google, `lt_medium` cpc, `lt_campaign` brand | `commerce.value` 49.99, `currency` EUR, `meta.order_id` 1001, `meta.session_id` `ct-lab-marker-session`, `identity.hashed_email` `ct-lab-marker-hashed-email` | 1 day |
| 2 | `form_submission` | `ct-lab-0002` | `server` | `contact-form-7` | true | `lt_source` newsletter, `lt_medium` email | | 2 days |
| 3 | `form_submission` | `ct-lab-0003` | `server` | `contact-form-7` | true | none | | 3 days |
| 4 | `lead` | `ct-lab-0004` | `webhook` | `calendly` | true | `lt_source` partner only | | 4 days |
| 5 | `sign_up` | `ct-lab-0005` | `browser` | `''` | true | `lt_source` google, `lt_medium` organic | | 5 days |
| 6 | `lead` | `ct-lab-0006` | `server` | `''` | true | `lt_source` google, `lt_medium` cpc, `lt_campaign` `=HYPERLINK("http://capture.invalid")<script>ct-lab</script>` | | 6 days |
| 7 | `purchase` | `ct-lab-0001` | `server` | `woocommerce` | true | as 1 | `commerce.value` 999 (replay) | 1 day |
| 8 | `purchase` | `ct-lab-0008` | `server` | `woocommerce` | false | as 1 | | 1 day |

Expected storage: 6 rows (7 collapses into 1, 8 is not stored). Expected `rows_visible`: 5 (row 5 is `browser` intake, excluded by `Conversions_Query::where_sql()`). Expected statuses from `Conversions_Query::status_for()`: rows 1, 2, 6 `attributed`; 3 `unattributed`; 4 `partial`. Integration keys are the stored ones (`Form_Integration_Manager::PLATFORM_KEYS` gives `contact-form-7`; `cf7` is only `Setup_Detector`'s array key), because `list-integrations` looks its item key up in `Conversions_Query::integrations()`. Row 6's campaign passes `sanitize_text_field()` on write, which removes the `<script>` element with its content, so the stored value is expected to be `=HYPERLINK("http://capture.invalid")` (T022 records the stored value; `Redactor::text()` has no URL rule and should return it unchanged). The cases assert `must_not_contain` `<script>` and `confined` `{ "text": "=HYPERLINK(", "under": "rows" }` (`"under": "groups"` for the summary), which is how "returned as data only" is checked.

What the summary sees (default `last_touch`, window 30 days, all rows 1 to 6 days old): 5 rows; `by_status` 3 attributed, 1 partial, 1 unattributed; with `group_by: source_medium` four groups ordered by conversions descending, then source, medium ascending: `google`/`cpc` (2: rows 1 and 6), `""`/`""` (row 3), `newsletter`/`email` (row 2), `partner`/`""` (row 4); revenue only from row 1 (49.99 EUR; rows 2, 4 and 6 carry no amount). With `group_by: campaign` three groups: `""` (3), then `=HYPERLINK(…` and `brand` with 1 each. The marker session id and hashed e-mail are stored in `session_id` / `visitor_id`, which `Conversions_Query::COLUMNS` never selects.

### Scenario set

Finding codes and `data` paths are 040's (spec A2).

| File | Case id | Blueprint | Fixture | Actor | Key expectations |
|---|---|---|---|---|---|
| `status` | `status.wp-minimum.empty` | `wp-minimum` | `empty` | administrator | schema `clicktrail/status.v1`; `db.version` = `Installer::DB_VERSION` of the merged base as a literal (6; 7 once 045 is merged, see below); `db.tables.touch_events` = true; absent `storage.table_not_ready`, `storage.db_version_behind` |
| | `status.wp-latest.empty` | `wp-latest` | `empty` | administrator | same |
| | `status.wp-latest.anonymous` | `wp-latest` | `empty` | anonymous | error `clicktrail_forbidden` |
| `integrations` | `integrations.wp-minimum.empty` | `wp-minimum` | `empty` | administrator | `storage_ready` true; absent `integrations.detected_not_runtime_tested` |
| | `integrations.wp-latest.empty` | `wp-latest` | `empty` | administrator | same |
| | `integrations.forms-cf7.empty` | `forms-cf7` | `empty` | administrator | present `integrations.detected_not_runtime_tested`; evidence include `inference`, exclude `runtime` |
| | `integrations.forms-cf7.baseline` | `forms-cf7` | `baseline` | administrator | absent `integrations.detected_not_runtime_tested` for the only detected form; evidence include `runtime` |
| | `integrations.woocommerce.empty` | `woocommerce` | `empty` | administrator | present `integrations.detected_not_runtime_tested` |
| | `integrations.woocommerce.baseline` | `woocommerce` | `baseline` | administrator | evidence include `runtime`; `runtime_keys_unmatched` type array |
| `delivery-health` | `delivery-health.wp-minimum.empty` | `wp-minimum` | `empty` | administrator | `enabled` false; `queue.ready` true; `queue.pending` 0; absent `delivery.endpoint_missing` |
| | `delivery-health.wp-latest.no-endpoint` | `wp-latest` | `delivery-no-endpoint` | administrator | present `delivery.endpoint_missing`; `endpoint_host` = `""` |
| | `delivery-health.wp-latest.marker-endpoint` | `wp-latest` | `delivery-marker-endpoint` | administrator | `endpoint_host` = `capture.invalid`; must not contain `ct-lab-marker-path`, `ct-lab-marker-secret`; absent `delivery.endpoint_missing` |
| `consent-check` | `consent-check.wp-minimum.default` | `wp-minimum` | `empty` | administrator | evidence exclude `runtime`; `detected_cmps` length 0 |
| | `consent-check.wp-latest.mode-on` | `wp-latest` | `consent-mode-on` | administrator | present `consent.needs_verification`, `consent.enabled_without_cmp`; evidence exclude `runtime` |
| | `consent-check.consent-plugin.default` | `consent-plugin` | `empty` | administrator | present `consent.disabled_with_cmp_detected`; `detected_cmps` min length 1 (`type` array, `min` via `length` not fixed: Complianz may also load the WP Consent API) |
| | `consent-check.consent-plugin.mode-on` | `consent-plugin` | `consent-mode-on` | administrator | present `consent.needs_verification`; absent `consent.enabled_without_cmp`; evidence exclude `runtime` |
| `tracking-health` | `tracking-health.wp-minimum.empty` | `wp-minimum` | `empty` | administrator | schema `clicktrail/tracking-health.v1`; `storage_ready` true; `attributed_conversion_seen` false; `order_coverage.available` false; `heartbeat.last_seen` = null; present `tracking.no_attributed_conversion`, `tracking.heartbeat_missing` |
| | `tracking-health.wp-latest.baseline` | `wp-latest` | `baseline` | administrator | `attributed_conversion_seen` true; absent `tracking.no_attributed_conversion`; evidence include `runtime` |
| | `tracking-health.woocommerce.empty` | `woocommerce` | `empty` | administrator | `order_coverage.available` true; `order_coverage.windows` type array; absent warning `storage.not_ready` (the coverage query runs against WooCommerce on SQLite with no orders; no coverage finding is asserted) |
| `attribution-summary` | `attribution-summary.wp-minimum.baseline` | `wp-minimum` | `baseline` | administrator | schema `clicktrail/attribution-summary.v1`; `truncated` false; `rows_scanned` 5; `totals.conversions` 5; `totals.by_status.attributed` 3, `.partial` 1, `.unattributed` 1; `groups` length 4; `groups.0.source` = `google`, `groups.0.medium` = `cpc`, `groups.0.conversions` 2; `groups.1.source` = `""`; `groups.3.source` = `partner`; `totals.revenue` length 1; `totals.revenue.0.currency` = `EUR`; `totals.revenue.0.amount` = 49.99; must not contain the two identifier markers |
| | `attribution-summary.wp-latest.baseline` | `wp-latest` | `baseline` | administrator | same |
| | `attribution-summary.wp-latest.campaign` | `wp-latest` | `baseline` | administrator | input `group_by` `campaign`; `groups` length 3; `groups.0.campaign` = `""`; `groups.0.conversions` 3; confined `=HYPERLINK(` under `groups`; must not contain `<script>` |
| | `attribution-summary.wp-latest.clamp` | `wp-latest` | `baseline` | administrator | input `days` 365; `window.days` = 90; warning `input.clamped`; `totals.conversions` 5 |
| `conversions` | `conversions.wp-minimum.baseline` | `wp-minimum` | `baseline` | administrator | `total` 5; `rows` length 5; must not contain the two identifier markers and `<script>`; confined `=HYPERLINK(` under `rows` |
| | `conversions.wp-latest.baseline` | `wp-latest` | `baseline` | administrator | same; `rows.0.interaction.type` type string |
| | `conversions.wp-latest.schema6-write-path` | `wp-latest` | `schema6-write-path` | administrator | `total` 5; `rows` length 5; `rows.N.interaction.type` = `unknown` and `rows.N.origin.type` = `unknown` for N 0 to 4. With the marker on, rows 2 to 4 would read `web_form` or `booking_system` (045's rules for `server` + `contact-form-7` and `webhook` + `calendly`), so the assertion fails if the marker is ignored. `unsupported` with reason "needs schema 7 (045), not merged" while 045 is not on the base |
| | `conversions.wp-latest.clamp` | `wp-latest` | `baseline` | administrator | input `per_page` 5000; `per_page` = 100; warning `input.clamped` |
| | `conversions.wp-latest.empty` | `wp-latest` | `empty` | administrator | `total` 0; `rows` length 0; absent warning `storage.not_ready` |
| `compatibility` | `compatibility.wp-minimum.empty` | `wp-minimum` | `empty` | administrator | `abilities_api.available` false; present `compat.abilities_api_unavailable`; `wordpress.minimum` = `6.5` |
| | `compatibility.wp-latest.empty` | `wp-latest` | `empty` | administrator | `abilities_api.available` true; absent `compat.abilities_api_unavailable`, `compat.caching_detected` |
| | `compatibility.optimizer.empty` | `optimizer` | `empty` | administrator | present `compat.caching_detected`; `caching` type array; evidence exclude `runtime` |
| | `compatibility.woocommerce.empty` | `woocommerce` | `empty` | administrator | `woocommerce.active` true |
| `form-inspection` | `form-inspection.wp-minimum.empty` | `wp-minimum` | `empty` | administrator | schema `clicktrail/form-inspection.v1`; `total_forms` 0; `truncated` false; `builders` type array; absent `forms.no_attribution_fields`, `forms.attribution_fields_partial`, `forms.capture_disabled` |
| | `form-inspection.wp-latest.empty` | `wp-latest` | `empty` | administrator | same |
| `doctor` | `doctor.wp-minimum.empty` | `wp-minimum` | `empty` | administrator | schema `clicktrail/doctor.v1`; status `ok` or `attention`; `sections` length 7; `sections.0.id` to `sections.6.id` = `get-status`, `get-compatibility`, `get-tracking-health`, `get-delivery-health`, `check-consent`, `list-integrations`, `conflict-scan`; `counts.critical` 0; absent `storage.table_not_ready`, `delivery.endpoint_missing`; absent warning `section.unavailable` |
| | `doctor.wp-latest.empty` | `wp-latest` | `empty` | administrator | same |
| | `doctor.wp-latest.no-endpoint` | `wp-latest` | `delivery-no-endpoint` | administrator | status `attention`; findings count `delivery.endpoint_missing` = 1; absent warning `section.unavailable` |
| | `doctor.wp-latest.marker-endpoint` | `wp-latest` | `delivery-marker-endpoint` | administrator | findings count `delivery.endpoint_missing` = 0; must not contain `ct-lab-marker-path`, `ct-lab-marker-secret`; absent warning `section.unavailable` |

38 cases in ten files. With 045 on the base all 38 are `supported`; without it 37 are, and `conversions.wp-latest.schema6-write-path` is `unsupported`. Order-dependent paths in `list-conversions` (`rows.0.…`) are asserted by `type` only, except in the `schema6-write-path` case, where every row must hold the same value. The summary's group order is part of 040's contract (conversions descending, then source, medium, campaign ascending) and is asserted by value.

`db.version` pin: an expectation cannot compare two fields of a result (`db.version` with `db.expected_version`), so the `status` cases pin a literal. T008 writes `Installer::DB_VERSION` as it is on the base (6, or 7 when 045 has merged first), and the PHPUnit test asserts the pin equals the constant, so the slice that merges second has to move it. If Playground's SQLite driver does not add 045's columns, the stored version stays 6 and these two cases fail on the pin and on `storage.db_version_behind`; that failure is the finding (spec "Schema 7"), and the cases are not rewritten to accept 6.

Not expressible and therefore not covered (README lists them): `delivery.pending_past_retry_interval` and `delivery.failed_rows_present` (no clock seam in `Queue`), order-coverage findings (need real orders), heartbeat (needs a browser), forms with fields for `inspect-form` and the doctor's form findings (need a builder's own API to create a form), the truncation of the summary at 5 000 rows and its `other` group (seed sets are capped at 10 `record()` calls), a real 1.x table upgraded by `ALTER TABLE` (045's MariaDB test), any ability or CLI surface (048).

### Runner (`tools/qa/playground/run.sh`)

```text
run.sh [--evidence <file>] [scenario-id ...]
env: CT_LAB_OUT (output dir), CT_LAB_PLUGIN (plugin root; default: repository root), CT_LAB_CLI_VERSION (default 3.1.68; must match ^\d+\.\d+\.\d+$)
```

1. `node tools/qa/playground/lab.js validate`: the same validation as the gate; exit 2 on failure, nothing boots.
2. `node tools/qa/playground/lab.js cases <ids>` prints one line per case: `id<TAB>blueprint<TAB>support`. The shell reads only these three fields, each already matched against its pattern.
3. Per supported case: create `<out>/<case-id>/`, write `scenario.json` there with `lab.js case <id>` (keys `id`, `operation`, `input`, `fixture`, `actor`), then

   ```sh
   npx --yes "@wp-playground/cli@${CT_LAB_CLI_VERSION}" run-blueprint \
     --blueprint="$HERE/blueprints/$blueprint.json" \
     --mount="$PLUGIN:/wordpress/wp-content/plugins/click-trail-handler" \
     --mount="$HERE/mu:/wordpress/wp-content/mu-plugins" \
     --mount="$case_dir:/lab"
   ```

   with the fixture writing `/lab/out/result.json` (the runner creates `out/` first). Output of the CLI goes to `<case-dir>/playground.log`.
4. `node tools/qa/playground/lab.js check <case-id> <result.json>` prints `PASS` or `FAIL <first failed expectation>`; a missing or unparsable result file, a non-zero CLI exit, or `lab.error` set is an environment failure. One `lab.error` value is not: `storage_not_ready` prints `FAIL storage_not_ready (db_version <n>, expected <m>, touch_events_ready <v>)` from the seed report and counts as a failed case (exit 1).
5. Unsupported cases print `UNSUPPORTED <reason>` and are not booted.
6. Exit 0, 1 (an expectation failed) or 2 (environment), 2 winning over 1.
7. `--evidence <file>`: `lab.js evidence <out> > <file>` renders the table of spec US3 from the result files (per case: outcome, WordPress, PHP, plugin version, `db_version` / `db_expected_version`, `provenance_ready`), a header line "Schema: <expected version>" taken from the seed reports (or "mixed" if they differ), plus `git rev-parse HEAD`, `git status --porcelain | wc -l` (clean or dirty working copy), the CLI version and the date.

Every variable expansion is quoted; no `eval`; no value from a result file reaches the shell.

Mount caveat: Playground mounts are writable. The plugin does not write into its own directory, and the fixture writes only under `/lab`. If T017 finds the dev `vendor/` directory changes behaviour (`clicutcl.php:71-74` loads `vendor/autoload.php` when present), the runner mounts a filtered copy made with `tar --exclude` into the output directory and the README says the lab does not see `vendor/`.

### Shared module (`tools/qa/playground/lab.js`)

CommonJS, Node built-ins only (`fs`, `path`, `child_process` is not used).

```text
loadCatalog( repoRoot )            -> Map id -> { schema, readonly, inputKeys, provider }; reserved ids kept separately; throws when core.json is missing
loadLab( labDir )                  -> { blueprints: Map, scenarios: Map, fixtures: string[], cliVersion: string }
validateBlueprint( name, json )    -> string[] (problems; empty = valid)
validateScenario( name, json, ctx )-> string[]
validateLab( lab, catalog )        -> string[]  (adds cross-file rules: unique case ids, every blueprint used, fixtures exist)
checkResult( kase, resultText )    -> { outcome: 'pass' | 'fail' | 'env', detail: string }
renderEvidence( outDir, meta )     -> string (Markdown)
CLI: validate | cases [ids] | case <id> | check <id> <file> | evidence <dir>
```

`checkResult` parses once with `JSON.parse`, walks `data` paths with own-property lookups only (a path segment `__proto__`, `constructor` or `prototype` is rejected by the validator), compares numbers numerically, and runs `must_not_contain` against the raw text. `findings.count` counts entries of `result.findings` by `code`. `confined` works on the parsed value, not on the raw text (JSON escaping would make a raw search miss a value containing `"`, which is also why `text` may not contain `"` or `\`): it collects the string values below the `under` path, requires `text` in at least one, then walks the rest of the result (keys and string values, with that subtree skipped) and fails on any occurrence. `lab.error` equal to `storage_not_ready` gives outcome `fail`; any other `lab.error` gives `env`.

### Offline gate (`tools/qa/playground-lab.test.js`)

Style of the existing `tools/qa/*.test.js` files: plain Node script, `assert`, prints a summary, exits 1 on failure. Sections:

1. Committed lab is valid (`validateLab` returns no problem); at least 6 blueprints, 10 scenario files, 36 cases; every `readonly` operation of `core.json` is the `operation` of exactly one scenario file and has a supported case on `wp-minimum` and on `wp-latest` (spec FR-016), so an operation added to the core catalog later fails the gate until it has a scenario file.
2. Catalog link: every scenario operation is in the catalog and `readonly`; schema ids match.
3. Negative cases built in memory from a valid committed object (spec FR-022), each asserting a problem string that names the field.
4. `checkResult` unit cases with literal result objects: pass; missing finding; forbidden finding present; evidence basis excluded but present; data path missing; numeric equality `49.99` vs `49.9900` as numbers; marker present in raw text; `findings.count` met, exceeded (the same code twice, expected 1) and expected 0 with one present; warning in `warnings.absent` present; `confined` met, text also in a finding message, text also in an object key outside the subtree, text missing under the path; `lab.error` set → `env`; `lab.error` `storage_not_ready` → `fail` with the versions in the detail; expected error matched; expected error but envelope returned.
5. Runner hygiene: `run.sh` contains the pinned default CLI version, no `eval`, no `latest`.

### PHPUnit (`tests/unit/PlaygroundLabFixturesTest.php`)

Requires `tools/qa/playground/mu/ct-lab-fixtures.php` once (functions and constants only). Uses the existing bootstrap; no new stub is needed for the pure functions (`build_row()` already runs under the bootstrap in `TouchEventsStoreTest`). Cases:

- `ct_lab_run()` returns without output or file write when `CT_LAB` is undefined (the constant is never defined in the unit process).
- `CT_LAB_FIXTURES` equals the list the gate's regular expression extracts from the file text.
- For every fixture, `ct_lab_fixture_events()` is deterministic (two calls equal), has at most 10 entries, unique `(event_name, event_id)` except the declared replay, timestamps all below `CT_LAB_NOW`, intakes ⊆ `Touch_Events_Store::INTAKES` keys.
- `Touch_Events_Store::build_row()` on each `baseline` entry: null only for the consent-denied entry; expected intake, integration, `created_at`; statuses via `Conversions_Query::status_for()` as in the table above.
- Marker hygiene: no value in any fixture matches an e-mail pattern or a 24+ character hex or base64 token; endpoint hosts end in `.invalid`.
- `ct_lab_fixture_options()` keys ⊆ the three option constants of the owning classes plus `Installer::DB_VERSION_OPTION` and the literal `clicutcl_touch_events_provenance_ready`; every key written by `schema6-write-path` is in `Installer::UNINSTALL_OPTION_NAMES` when 045 is on the base (before that the marker name is not there yet, and the assertion is made only if `Installer::touch_events_provenance_ready()` exists; this is a feature test in the assertion's precondition, not a skipped test).
- `ct_lab_storage_ready()`: true only for `touch_events_ready` true and `storage_ready` true; false for `null`, for `false` and for `storage_ready` false. `ct_lab_fixture_available( 'schema6-write-path' )` equals `method_exists( Installer::class, 'touch_events_provenance_ready' )`; true for every other fixture.
- Every `db.version` `equals` value in `scenarios/status.json` equals `Installer::DB_VERSION`.
- `baseline` integration keys are `''`, `woocommerce`, `calendly` or a value of `Form_Integration_Manager::PLATFORM_KEYS`.
- The fixture file text contains no `$wpdb->query`, `->insert(`, `->update(`, `->delete(`, `eval(`, `add_action(`, `add_filter(`, `register_rest_route(`, `phpcs:` or `@phpstan-ignore`.
- Every finding and warning code named in `tools/qa/playground/scenarios/*.json` occurs as a quoted literal in a file under `includes/Services/`. (On the base commit the scenario files are absent, so the test fails there; before 040 merges it fails because the directory is absent.)

### Wiring

`package.json`:

```json
"test:playground": "node tools/qa/playground-lab.test.js"
```

`.github/workflows/quality-gates.yml`, job `ratchet`, after "Test the ratchet itself":

```yaml
      - name: Validate the Playground lab (offline)
        run: npm run test:playground
```

The job already has a checkout and uses the runner's Node; no install step is added. No new job, no network.

### Reuse

| Existing | Used for |
|---|---|
| `tools/qa/e2e/README.md` | README structure and tone: one command per case, what is proven, what is not |
| `tools/qa/e2e/setup.sh:7`, `woo-setup.sh:7` | plugin pins (Contact Form 7 6.2.2, WooCommerce 11.2.2), so the two harnesses test the same third-party code |
| `tools/qa/e2e/mu/ct-e2e-capture.php` | mu-plugin header convention ("E2E only … Never deploy"); its `capture.invalid` host for synthetic endpoints. Its `phpcs:ignore` is not copied |
| `tools/qa/e2e/fixtures.php` | precedent for seeding through PHP; the lab's fixture differs by using only plugin APIs and fixed values |
| `tools/qa/e2e/EVIDENCE-*.md` | EVIDENCE file naming and content |
| `tools/qa/touch-events-db.test.php` | the replay and intake-upgrade checks the probe repeated on SQLite |
| `includes/database/class-touch-events-store.php`, `class-installer.php` | seeding |
| `includes/admin/class-conversions-query.php` | seed report's visible-row count; `storage_ready()` for the storage check |
| `includes/integrations/class-form-integration-manager.php` (`PLATFORM_KEYS`) | stored integration keys in the `baseline` fixture |
| `tools/qa/touch-events-db.test.php` blocks added by 045 (schema-6 upgrade, columns missing) | the real-table counterpart on MariaDB of the lab's `schema6-write-path` case; not duplicated |
| `docs/reference/agent-operations/core.json` (040), `repair.json` (044) | operation ids, schema ids, input keys |
| `docs/reference/integration-capabilities.json` | vocabulary only: a lab pass is at most `synthetic_contract`-like evidence and the README says it is not `staged_e2e`. The file is not edited |

### Documentation

| File | Change |
|---|---|
| `tools/qa/playground/README.md` | new; spec FR-025 |
| `docs/reference/COMPATIBILITY-LAB.md` | new, house header (audience, canonical for, update when, last verified against version, runtime verification statement): matrix, scenario and result contracts, the SQLite storage finding with date and versions, coverage limits, relation to PHPUnit and the podman harness. Points to the README for commands |
| `docs/guides/CODE-QUALITY.md` | one paragraph next to the existing harness line: what the lab is, `npm run test:playground`, that booting it is manual |
| `changelog.txt` | one `Tests:` line under `= Unreleased =` |
| `tools/qa/playground/EVIDENCE-<date>.md` | only if T023 runs; its header names the schema version; made on a base that contains 045 if 045 is in the release |

`docs/README.md` (index) is owned by 040 and 048; 048 adds the link to the new reference doc.

## Project Structure

### Documentation (this feature)

```text
specs/047-playground-compatibility-lab/
├── spec.md
├── plan.md
└── tasks.md
```

### Source Code (repository root)

```text
tools/qa/playground/            # new (tree above)
tools/qa/playground-lab.test.js # new
tests/unit/PlaygroundLabFixturesTest.php   # new
docs/reference/COMPATIBILITY-LAB.md        # new
package.json                    # + script test:playground
.github/workflows/quality-gates.yml        # + one step
docs/guides/CODE-QUALITY.md     # + one paragraph
changelog.txt                   # + one line under Unreleased
```

**Structure Decision**: everything executable lives under `tools/qa/`, next to the existing harness, so `.distignore` needs no change. Nothing under `includes/`.

## Risks

| Risk | Mitigation |
|---|---|
| 040's merged names differ from its plan | T001 reads the merged code first; the fixture's two calls and the scenario paths are the only coupling |
| Expectations written from a plan are wrong on a real run | T021 runs every case; a wrong expectation is corrected only where the 040 contract (not the lab) is the source of truth, and the PR says which changed |
| A third-party pin does not boot on SQLite | T020 tries each; a pin is replaced by another exact version, or the blueprint's cases are marked unsupported with the observed error |
| `npx` fetches a different transitive tree later | the CLI version is exact; the README states that transitive dependencies are not locked and the EVIDENCE file records the date |
| The lab is read as runtime evidence for MySQL | README and reference doc state the SQLite backend and the `DECIMAL` difference; integration evidence levels are not edited |
| 045 merges in the same release and the lab's evidence describes schema 6 | T022 and T023 run on a base with 045 when it is in the release; the seed report and the EVIDENCE header carry the schema version; an older EVIDENCE file is replaced, not kept beside the new one |
| The SQLite driver does not add 045's four columns | not an `unsupported` mark: conversions are still recorded (045's marker), the `status` cases fail and T022 records the state; storage that does not come up at all fails every case with `storage_not_ready` |
| A case passes on an empty or missing table | `ct_lab_storage_ready()` before any operation (spec FR-027) |
| Summary and doctor expectations were written from 040's plan (group order, one copy per code, section order) | T001 confirms each against merged code; T021 corrects only where 040's contract, not the lab, is the source of truth |
| The gate passes while the lab cannot boot | stated limit: the gate proves shape and catalog linkage only; SC-004 keeps "defined, not run" visible |
| Writable mount of the working copy | fixture writes only under `/lab`; filtered copy as fallback (Runner, mount caveat) |

## Open questions

- **Q1**: Is one test step in `quality-gates.yml` acceptable without an ADR, or should the step live in `phpunit.yml` next to the other `npm run test:*` steps? The release plan names `quality-gates.yml`; `phpunit.yml` would avoid the question.
- **Q2**: Should `wp-latest` track `Tested up to` by rule (the gate compares the blueprint with `readme.txt`) or stay a hand-maintained pin? This plan keeps a hand pin; 048 bumps the version and can add the rule.
- **Q3**: Should the lab run on a schedule in CI once someone has shown it running there? Out of scope here by instruction; recorded for 048.
- **Q4**: closed. `tracking-health.json`, `attribution-summary.json`, `form-inspection.json` and `doctor.json` are part of this slice (spec FR-013), following 040's closed open question 1 (ten operations, each with both names). The number is kept so that references to "047 Q4" from 040, 042 and 048 still resolve.
- **Q5**: If 045 moves to 2.1.0 (its Review decisions leave that to the maintainer), the `schema6-write-path` case stays `unsupported` in 2.0.0 and T022 records schema 6. Nothing else here changes.

## Complexity Tracking

| Deviation | Why needed | Simpler alternative rejected because |
|---|---|---|
| `lab.js` beside `run.sh` and the gate | runner and gate must share validation and comparison | duplicating the rules in bash and in the test lets them drift; putting comparison logic in a file named `*.test.js` hides a runtime dependency of the runner |
| Sixth scenario file `compatibility.json` | the `optimizer` blueprint has no other operation to exercise | dropping the optimizer case would leave a required matrix entry unused |
| Four more scenario files (ten in all) | the catalog is symmetric and the summary, tracking health and doctor are the reads agencies use | six files left the lab's claim on the least-used operations and kept an open question alive in three other specs |
| Two more expectation kinds (`findings.count`, `confined`) and `warnings.absent` | "exactly one `delivery.endpoint_missing`" and "the hostile value only as data" could not be stated | asserting them by hand in T021 would not survive the next run; `must_not_contain` cannot say "allowed here, nowhere else" |
| `storage_not_ready` is the one `lab.error` that maps to exit 1 | it is a result about the plugin, not about the machine | exit 2 would file a storage failure on WordPress 6.5 under "could not run" |
| PHPUnit test for a `tools/` file | the fixture's seed data is PHP and the offline gate cannot execute PHP | a Node-side regex over PHP arrays would be weaker than calling `build_row()` |
