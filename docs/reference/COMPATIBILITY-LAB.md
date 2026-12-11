# Playground Compatibility Lab Reference

- **Audience**: contributors, maintainers, reviewers, and the authors of specs 045 and 048
- **Canonical for**: the WordPress Playground lab under `tools/qa/playground/`: its matrix, the scenario file contract, the result file contract, what a lab result means as evidence, and the SQLite storage finding
- **Update when**: a blueprint pin, a fixture, a scenario expectation kind, the result contract, the runner's exit codes or the lab's run status changes
- **Last verified against version**: `2.0.0` source (spec 047); PHPUnit doubles and offline blueprint validation only; not run on a live site (probe numbers below are from schema 6, before 2.0.0)
- **Runtime verification**: offline validation only. The blueprints and scenarios are checked by `npm run test:playground` and `tests/unit/PlaygroundLabFixturesTest.php`; no case has been run from the committed lab and no EVIDENCE file exists. The storage finding below comes from a probe made while writing spec 047 on 2026-12-11.

Commands, environment variables and how to add a case: [`tools/qa/playground/README.md`](../../tools/qa/playground/README.md).

## Purpose

The lab answers, per read-only operation of `CLICUTCL\Services` (see [APPLICATION-SERVICES.md](APPLICATION-SERVICES.md)), whether the operation returns a valid envelope with the expected findings on real WordPress versions and next to real third-party plugins. PHPUnit cannot (it runs on stubs); the podman harness (`tools/qa/e2e/`) can, but it builds a pod per run and pins one WordPress version.

Each case boots one WordPress Playground site from a pinned blueprint, mounts the working copy as the plugin, seeds fixed data through the plugin's own PHP API, calls one operation through `Operations::run( $id, $input, Access::from_runtime(), $now )` as user 1 (administrator) or user 0 (anonymous), and writes one result file.

## Relation to other evidence

| Source | What it shows | What it does not |
|---|---|---|
| PHPUnit (`tests/unit`) | service logic on stubs | real WordPress, real plugins, real storage |
| Podman harness (`tools/qa/e2e`) | browser, forms, checkout, webhooks, MariaDB | more than one WordPress version per run |
| This lab | read-only operations on WordPress 6.5 and 7.2, next to WooCommerce, Contact Form 7, Complianz and Autoptimize, on SQLite | browser behaviour, form submissions, orders, MySQL formatting, multisite, performance |

A lab pass is not a new evidence level: it is not `staged_e2e` in [`integration-capabilities.json`](integration-capabilities.json) terms, and the lab edits neither that file nor the feature test matrix.

## Relation to the operation catalog

Scenario files are tied to [`agent-operations/*.json`](agent-operations/core.json):

- every scenario `operation` is an `operations[]` entry with `readonly: true`, and every expected `schema` equals that entry's `schema`;
- every `input` key is a key of the operation's `input_schema.properties` (values are not range-checked, so clamp cases can pass out-of-range values);
- every readonly operation of `core.json` is the operation of exactly one scenario file, with a supported case on `wp-minimum` and on `wp-latest`, so an operation added to the core catalog fails the gate until it has a scenario file;
- a reserved name that no provider supplies (`run-test`, `apply-repair`) may appear only in cases marked unsupported with a reason; `repair.json` (044) is read too, and supplies `plan-repair`, which is therefore an operation and not reserved (the lab has no `plan-repair` scenario yet);
- every finding and warning code named in a scenario occurs as a quoted literal under `includes/Services/` (PHPUnit).

The gate fails when `core.json` is missing; it does not pass vacuously.

## Matrix

| Blueprint | WordPress | PHP | Third-party plugin |
|---|---|---|---|
| `wp-minimum` | `6.5` | `8.1` | none (no Abilities API) |
| `wp-latest` | `7.2` | `8.3` | none |
| `woocommerce` | `7.2` | `8.3` | WooCommerce 11.2.2 |
| `forms-cf7` | `7.2` | `8.3` | Contact Form 7 6.2.2 |
| `consent-plugin` | `7.2` | `8.3` | Complianz 7.5.9 |
| `optimizer` | `7.2` | `8.3` | Autoptimize 3.1.18 |

Blueprint rules (enforced by the gate): top-level keys only `$schema`, `meta.title`, `preferredVersions`, `steps`; `preferredVersions.php` is `major.minor`, `preferredVersions.wp` is `major.minor` or `major.minor.patch` (never `latest`, `nightly`, `beta` or a URL); steps only `installPlugin` (exactly `{ resource: "url", url }` with a pinned `https://downloads.wordpress.org/plugin/<slug>.<version>.zip`), `activatePlugin` (exactly once, `click-trail-handler/clicutcl.php`), `defineWpConfigConsts` (exactly once, exactly `{ "CT_LAB": true }`) and one `runPHP`, last, whose code is exactly `<?php require '/wordpress/wp-load.php'; ct_lab_run();`. A blueprint carries no other PHP, SQL or shell, and every blueprint is used by at least one case.

## Scenario file contract (`contract: 1`)

| Field | Type | Rule |
|---|---|---|
| `contract` | int | `1` |
| `id` | string | the file name without `.json` |
| `operation` | string | one operation id of the catalog, `readonly: true` |
| `cases[].id` | string | `^[a-z0-9][a-z0-9.-]{0,79}$`, unique across files, starts with the file id and a dot |
| `cases[].blueprint` | string | a file in `blueprints/` |
| `cases[].fixture` | string | a name in the fixture's `CT_LAB_FIXTURES` |
| `cases[].actor` | string | `administrator` or `anonymous` |
| `cases[].input` | object | keys of the operation's input schema |
| `cases[].support` | string | `supported` or `unsupported` |
| `cases[].unsupported_reason` | string | non-empty iff unsupported; single line, at most 300 characters |
| `expect.error` | string or null | required; `^clicktrail_[a-z_]+$`; when set, `schema`, `status`, `truncated`, `findings`, `warnings`, `evidence`, `data` and `confined` are absent |
| `expect.schema` | string | equals the catalog schema |
| `expect.status` | string[] | non-empty subset of `ok`, `attention`, `critical` |
| `expect.truncated` | bool | optional |
| `expect.findings.present`, `.absent` | string[] | finding codes; disjoint |
| `expect.findings.count` | object | optional; code to integer 0 to 100, the exact number of findings with that code; at most 5 codes; no contradiction with `present` or `absent` |
| `expect.warnings.present`, `.absent` | string[] | warning codes; disjoint |
| `expect.evidence.include`, `.exclude` | string[] | subsets of `runtime`, `configuration`, `inference` (the `basis` of `evidence[]` items); disjoint |
| `expect.data[]` | object[] | `path` (dot path under `data`, numeric segments index lists, `__proto__`, `constructor` and `prototype` rejected) plus exactly one of `equals` (scalar or null; numbers compare numerically, a numeric string counts as its number), `type` (`string`, `int`, `float`, `bool`, `null`, `array`, `object`; `float` accepts any number), `min`, `max` (numbers), `length` (array or string); at most 20 |
| `expect.must_not_contain` | string[] | each at least 8 characters; searched in the raw result text and in every parsed key and string |
| `expect.confined[]` | object[] | `{ text, under }`; `text` at least 8 characters without `"` or `\`; passes when `text` is in a string value below `data.<under>` (an array or object) and in no key or string value of the rest of the result file; at most 3 |

Unknown keys at any level are rejected. Finding messages, labels and other translated text are never asserted.

## Result file contract (`/lab/out/result.json`, `contract: 1`)

| Field | Type | Notes |
|---|---|---|
| `contract` | int | `1` |
| `case` | string or null | the case id after validation; null when the scenario file itself was invalid |
| `lab.wp`, `.php`, `.plugin` | string | `get_bloginfo( 'version' )`, `PHP_VERSION`, `CLICUTCL_VERSION` |
| `lab.db_engine` | string | `DB_ENGINE` when defined, else `mysql` |
| `lab.wpdb_class` | string | `get_class( $wpdb )` |
| `lab.abilities_api` | bool | `function_exists( 'wp_register_ability' )` |
| `lab.now` | string | the fixed instant `2027-01-01T00:00:00Z` |
| `lab.error` | string or null | `scenario_invalid`, `fixture_unknown`, `actor_unknown`, `plugin_missing`, `services_missing`, `operation_unknown`, `fixture_unavailable`, `storage_not_ready` (or `encode_failed`); when set, `error` and `result` are null |
| `lab.seed` | object | present after seeding (every case that reached it, and `storage_not_ready`) |
| `lab.seed.fixture` | string | fixture name |
| `lab.seed.db_version` | int | option `clicutcl_db_version` after `Installer::run()` and the fixture's option writes |
| `lab.seed.db_expected_version` | int | `Installer::DB_VERSION` |
| `lab.seed.touch_events_ready` | bool or null | `Installer::touch_events_table_ready()` |
| `lab.seed.storage_ready` | bool | `Conversions_Query::storage_ready()` |
| `lab.seed.provenance_ready` | bool or null | `Installer::touch_events_provenance_ready()` when it exists (045), else null |
| `lab.seed.options_written` | int | `update_option()` calls made |
| `lab.seed.record_calls` | int | `Touch_Events_Store::record()` calls made |
| `lab.seed.rows_visible` | int | `total` of `Conversions_Query::page()` with no filter |
| `lab.seed.db_error` | string | `$wpdb->last_error` after seeding, at most 200 characters |
| `error` | object or null | `{ code, status }` from the `WP_Error`; the message is not copied |
| `result` | object or null | the envelope of `Operations::run()`, unchanged |

Encoded with `JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION`.

Outcome per case: every expectation held is `PASS`; a failed expectation or `lab.error = "storage_not_ready"` is `FAIL` (exit 1), because storage not coming up on a pinned WordPress is a result about the plugin; any other `lab.error`, a missing or unparsable result file, or a failed CLI run is an environment failure (exit 2).

## Fixture guarantees

`tools/qa/playground/mu/ct-lab-fixtures.php` does nothing unless `CT_LAB` is true and `/lab/scenario.json` exists, and it runs only from the blueprint's entry line. It defines functions and constants only (no hook, route, shortcode or admin page). From a scenario it reads `id`, `operation`, `input`, `fixture` and `actor`; it checks `operation` against `Operations::get()` and the other two against fixed lists, and passes `input` unchanged to `Operations::run()`, which validates and clamps it. It seeds only through `Installer::run()`, `Touch_Events_Store::record()` and `update_option()` on the plugin's option names, issues no SQL, never calls `Dispatcher`, makes at most 10 `record()` calls per fixture, and writes one file. Every value is fixed. Markers (`ct-lab-marker-…`, `capture.invalid`) are synthetic; no endpoint is reachable.

## Storage on Playground's SQLite backend

Probe of 2026-12-11 (spec 047; not from the committed lab, not CI): `@wp-playground/cli` 3.1.68, plugin at `5a77d42` (1.16.0, schema 6) without `vendor/`.

| Check | WordPress 7.2 / PHP 8.3.37 | WordPress 6.5.15 / PHP 8.1.34 |
|---|---|---|
| `$wpdb` class, SQLite driver | `WP_SQLite_DB`, 3.1.3 | same |
| `Installer::run()`: `$wpdb->last_error` | empty | empty |
| `clicutcl_db_version`, readiness options | 6, all 1 | same |
| `blog_event_key` unique index | present | present |
| `record()` replay with another amount | 1 row, amount kept | same |
| Server write over a browser row | intake and amount replaced | same |
| `Conversions_Query` and `Queue::get_stats()` | rows returned, no error | same |

At schema 6 the plugin's storage worked on SQLite for install, readiness, upsert, replay, the browser-to-server upgrade and the read path. One difference: `amount` reads `49.99` where MariaDB returns `49.9900`; the lab compares amounts as numbers and makes no MySQL formatting claim. Not probed: schema 7 (045), the upgrade path from an older schema, the queue's write paths, the WhatsApp reference store, multisite.

## Limits

- No delivery overdue or failed-row finding (no clock seam in `Queue::enqueue()`), no order coverage finding, no heartbeat, no form with fields, no summary truncation, no real 1.x upgrade, no ability or CLI surface (048).
- `wp-minimum` pins the WordPress minor `6.5`; a new 6.5 patch release can change `lab.wp` between runs.
- `@wp-playground/cli` is pinned; its transitive dependencies are not.
- The gate proves shape and catalog linkage only. A case is in exactly one of three states: passed in a recorded run, defined but not run, or unsupported with a reason. Today every supported case is defined but not run.
