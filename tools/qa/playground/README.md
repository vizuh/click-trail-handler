# Playground compatibility lab (local, throwaway)

**Run status: not run.** No EVIDENCE file is committed. The blueprints, the fixture and the 38 scenario
cases are defined and validated offline (`npm run test:playground`, PHPUnit
`tests/unit/PlaygroundLabFixturesTest.php`); none has booted on WordPress Playground from this directory.
The gate also runs `run.sh` with a stub in place of the Playground CLI (canned result files, no WordPress) to
check its output lines, exit codes, out-directory refusal and evidence file; that is not a lab run.
Nothing below is a runtime result unless it names a dated probe.

Spec: `specs/047-playground-compatibility-lab/`. Reference (contracts, matrix, storage finding):
[`docs/reference/COMPATIBILITY-LAB.md`](../../../docs/reference/COMPATIBILITY-LAB.md).

## What it is, and what it is not

A cheap answer to one question per read-only operation of `CLICUTCL\Services` (spec 040): does it return a
valid envelope with the expected findings on the oldest supported WordPress (6.5, no Abilities API), on the
newest declared one, and next to WooCommerce, a form plugin, a consent plugin and an optimizer?

Each case boots one fresh [WordPress Playground](https://wordpress.github.io/wordpress-playground/) site from
a pinned blueprint, mounts this working copy as the plugin, lets a fixture mu-plugin seed fixed data through
the plugin's own PHP API, calls one operation through `Operations::run()` with a runtime `Access`, and
compares the written `result.json` with the case's expectations.

It is not:

- PHPUnit: PHPUnit runs against hand-written WordPress stubs; the lab runs real WordPress and real plugins.
- the podman harness (`tools/qa/e2e/`): that harness is the source of runtime evidence for the browser, form
  submissions, checkouts and MariaDB. The lab runs no browser, submits no form and places no order.
- MySQL evidence: Playground stores data in SQLite through the SQLite integration driver. A lab pass says
  nothing about MySQL or MariaDB formatting (see "Storage on SQLite" below).
- an integration evidence level: a lab pass is not `staged_e2e` in `docs/reference/integration-capabilities.json`
  terms, and this lab edits no matrix or capability file.

Nothing here ships: `tools/` is excluded from the release zip by `.distignore`.

## Prerequisites

- Node 20 or later with `npx`.
- Network access to the npm registry (`@wp-playground/cli`, fetched by `npx` at the pinned version) and to
  `downloads.wordpress.org` / Playground's WordPress builds. CI has neither for this lab and never boots it.
- No container, no database, no `npm install`.

## Running

```sh
tools/qa/playground/run.sh status                  # the three cases of scenarios/status.json
tools/qa/playground/run.sh                         # every scenario file
tools/qa/playground/run.sh attribution-summary doctor tracking-health form-inspection
CT_LAB_OUT=/tmp/lab-1 tools/qa/playground/run.sh --evidence /tmp/EVIDENCE.md
```

One line per case:

| Line | Meaning | Exit |
|---|---|---|
| `PASS <case>` | every expectation held | 0 |
| `FAIL <case> <first failed expectation>` | an expectation failed | 1 |
| `FAIL <case> storage_not_ready (db_version n, expected m, touch_events_ready v)` | the touch-events table did not come up after `Installer::run()`; no operation was called. A result about the plugin on that WordPress, not about the machine | 1 |
| `UNSUPPORTED <case> <reason>` | the case cannot run yet; it is not booted | 0 |
| `ENV <case> <detail>` | the environment failed: download, boot, a blueprint step, missing result file, `services_missing`, `fixture_unavailable` | 2 |

The run exits with the highest code (2 wins over 1). Per case the output directory holds `<case>/scenario.json`
(what the fixture reads), `<case>/out/result.json` (what it wrote) and `<case>/playground.log` (CLI output);
`cases-run.txt` lists the cases this run booted. A directory inside the repository is refused before anything
is created, also when it is reached through a symbolic link. Every command the runner starts per case reads
`/dev/null`, so a CLI that reads standard input cannot swallow the remaining cases.

Environment:

| Variable | Default | Meaning |
|---|---|---|
| `CT_LAB_OUT` | a new temporary directory, printed | output directory; refused when inside the repository |
| `CT_LAB_PLUGIN` | the repository root | plugin root mounted at `wp-content/plugins/click-trail-handler` |
| `CT_LAB_CLI_VERSION` | `3.1.68` | `@wp-playground/cli` version; must be exact `x.y.z` |

`--evidence <file>` renders an EVIDENCE Markdown file from the result files of the run just made (per case:
outcome, WordPress, PHP, plugin version, stored and expected schema version, provenance marker; header
`Schema: <n>` from the seed reports, the commit, whether the working copy was dirty, the CLI version, the
date). Only the cases listed in `cases-run.txt` are read: a supported case this run did not boot is
`NOT RUN`, even when a reused `CT_LAB_OUT` still holds its result file from an earlier run. The runner writes
nothing inside the repository unless `--evidence` points there.

The working copy is mounted as is, including a dev `vendor/` directory if present (`clicutcl.php` loads
`vendor/autoload.php` when it exists). Whether that changes a result has not been checked (spec task T017).
Mounts are writable; the fixture writes only under `/lab`.

`npx` locks only the CLI's own version; its transitive dependencies are resolved at run time. The EVIDENCE
file records the date for that reason.

## Matrix

Pins as committed. None of the blueprints has booted from this directory yet (spec task T020).

| Blueprint | WordPress | PHP | Third-party plugin | Purpose |
|---|---|---|---|---|
| `wp-minimum` | `6.5` (resolved to 6.5.15 in the 2026-12-11 probe) | `8.1` | none | oldest supported pair; no Abilities API |
| `wp-latest` | `7.2` (`Tested up to` in `readme.txt`) | `8.3` | none | newest declared; Abilities API present |
| `woocommerce` | `7.2` | `8.3` | WooCommerce 11.2.2 (the pin of `tools/qa/e2e/woo-setup.sh`) | commerce detection, order coverage, HPOS field |
| `forms-cf7` | `7.2` | `8.3` | Contact Form 7 6.2.2 (the pin of `tools/qa/e2e/setup.sh`) | form detection and capture state |
| `consent-plugin` | `7.2` | `8.3` | Complianz 7.5.9 | CMP detection (`CMPLZ_VERSION`) |
| `optimizer` | `7.2` | `8.3` | Autoptimize 3.1.18 | caching detection (`AUTOPTIMIZE_PLUGIN_VERSION`) |

Every blueprint has the same four step kinds and nothing else: `defineWpConfigConsts` (`CT_LAB: true`),
`installPlugin` (third-party plugins, pinned `downloads.wordpress.org` zip URLs only), `activatePlugin`
(ClickTrail, mounted, never installed from a zip) and one last `runPHP` whose code is exactly
`<?php require '/wordpress/wp-load.php'; ct_lab_run();`.

## Scenario files

One file per core operation of `docs/reference/agent-operations/core.json`; 38 cases.

| File | Operation | Cases |
|---|---|---|
| `status.json` | `get-status` | `wp-minimum`, `wp-latest`, an anonymous denial (`clicktrail_forbidden`); `db.version` pinned to 6 |
| `integrations.json` | `list-integrations` | `wp-minimum`, `wp-latest`, `forms-cf7` and `woocommerce` with `empty` (`detected_not_runtime_tested`) and `baseline` (`runtime_observed`) |
| `tracking-health.json` | `get-tracking-health` | `empty` on `wp-minimum`, `baseline` on `wp-latest`, `woocommerce` (order coverage available) |
| `attribution-summary.json` | `get-attribution-summary` | `baseline` totals, status counts, group order and revenue on both WordPress versions; `group_by: campaign` (hostile value confined to `data.groups`); `days: 365` clamped to 90 |
| `conversions.json` | `list-conversions` | `baseline` on both versions (identifier markers absent, hostile value confined to `data.rows`); `per_page: 5000` clamped to 100; `empty`; `schema6-write-path` |
| `delivery-health.json` | `get-delivery-health` | delivery off; enabled without endpoint; marker endpoint (only the host comes back) |
| `form-inspection.json` | `inspect-form` | a site without a form builder, both versions |
| `consent-check.json` | `check-consent` | off and on, without a CMP and with Complianz |
| `compatibility.json` | `get-compatibility` | Abilities API absent on 6.5 and present on 7.2; Autoptimize as caching; WooCommerce active |
| `doctor.json` | `doctor` | seven sections in order on both versions; `delivery.endpoint_missing` exactly once; endpoint markers absent |

## Fixtures

Defined in `mu/ct-lab-fixtures.php` (`CT_LAB_FIXTURES`). A scenario picks one by name and cannot supply rows,
options, PHP or SQL. Every value is fixed; the operation runs at the fixed instant `2027-01-01T00:00:00Z`.

| Fixture | Writes |
|---|---|
| `empty` | nothing beyond `Installer::run()` |
| `baseline` | eight `Touch_Events_Store::record()` calls: a WooCommerce purchase (marker session id and hashed e-mail), two Contact Form 7 submissions (attributed, unattributed), a partially attributed Calendly webhook lead, a browser-intake sign-up (not listed by the conversions query), a lead whose campaign is `=HYPERLINK("http://capture.invalid")<script>ct-lab</script>`, a replay of the purchase with amount 999 (not stored), and a purchase with consent denied (not stored). Expected: 6 rows stored, 5 visible |
| `delivery-no-endpoint` | server-side delivery enabled, endpoint empty |
| `delivery-marker-endpoint` | server-side delivery enabled, endpoint `https://capture.invalid/collect/ct-lab-marker-path?key=ct-lab-marker-secret` (`.invalid` never resolves) |
| `consent-mode-on` | consent mode enabled, CMP source `auto` |
| `schema6-write-path` | stored schema version set to `Installer::TOUCH_EVENTS_MIN_DB_VERSION` and the 045 provenance marker to 0 with `update_option()`, then the `baseline` calls |

`schema6-write-path` sets two options and issues no DDL: the table keeps its columns. It shows the
column-optional `INSERT` and `SELECT` of spec 045 on SQLite, not an upgrade of a 1.x table (that is 045's
MariaDB test). It needs 045 (`Installer::touch_events_provenance_ready()`); on a base without it the fixture
answers `fixture_unavailable`. 045 is merged, so the case is supported.

Before any `record()` call and before any operation, the fixture checks `Installer::touch_events_table_ready()`
and `Conversions_Query::storage_ready()`. If either is not true it writes `lab.error = "storage_not_ready"`
with the seed report and calls nothing, so no case (not even an `empty` one expecting zero rows) passes on a
missing table.

## Schema version

The status cases pin `db.version` 7, the `Installer::DB_VERSION` of this base (045 raised it from 6 and added
four columns); whether Playground's SQLite driver accepts that DDL is not known. The lab can meet three states, which the seed report of every result tells apart (`db_version`, `db_expected_version`,
`touch_events_ready`, `storage_ready`, `provenance_ready`):

| After `Installer::run()` | Stored version | Table ready | Provenance marker | What the lab reports |
|---|---|---|---|---|
| columns added | 7 | true | 1 | cases run; `status` cases pass |
| columns not added by the SQLite driver | 6 | true | 0 | cases run; the `status` cases fail on `storage.db_version_behind` (a finding for 045) |
| table not created or not ready | any | false or null | any | every case `FAIL storage_not_ready` |

No run has been recorded, so no schema version has been run yet.

## Contracts in brief

- Scenario file (`contract: 1`): `id` (file name), `operation` (one read-only operation id of the catalog),
  `cases[]` with `id` (starts with the file id and a dot), `blueprint`, `fixture`, `actor`
  (`administrator` or `anonymous`), `input` (keys of the operation's input schema), `support`,
  `unsupported_reason`, `expect`. Expectations: error code; schema; allowed statuses; `truncated`; findings
  present, absent and counted; warnings present and absent; evidence bases included and excluded; `data`
  path assertions (`equals`, `type`, `min`, `max`, `length`); `must_not_contain`; `confined` (a text allowed
  under one `data` path and nowhere else). Messages and labels are never asserted. Unknown keys are rejected.
- Result file (`contract: 1`): `case`, `lab` (WordPress, PHP and plugin versions, database engine, `$wpdb`
  class, Abilities API presence, the fixed instant, `error`, and the seed report), and either `error`
  (`code`, `status`) or `result` (the 040 envelope, unchanged).

Field tables: [`docs/reference/COMPATIBILITY-LAB.md`](../../../docs/reference/COMPATIBILITY-LAB.md).

## Storage on SQLite

**Probe, 2026-12-11** (spec 047, not from this directory, not CI): `@wp-playground/cli` 3.1.68, Node 22, the
plugin at `5a77d42` (1.16.0, schema 6) without `vendor/`, on WordPress 7.2 / PHP 8.3.37 and WordPress 6.5.15 /
PHP 8.1.34 (`WP_SQLite_DB`, driver 3.1.3). `Installer::run()` created the four tables with no `$wpdb` error,
the readiness options were 1, the `blog_event_key` unique index existed, `Touch_Events_Store::record()`
upserted (replay kept the amount; a server write replaced a browser row), and `Conversions_Query` and
`Queue::get_stats()` read without error. A third run on WordPress 6.8.3 / PHP 8.2.36 installed Contact Form 7
6.1.4 and `Setup_Detector` reported it.

One difference: `amount` reads back as `49.99` where MariaDB returns `49.9900`. Amounts are compared as
numbers; the lab is not used to claim MySQL formatting.

Not probed: schema 7, the upgrade from an older schema, `Queue::enqueue()` / `process()`, the WhatsApp
reference store, multisite, anything in a browser.

## Not covered

- `delivery.pending_past_retry_interval` and `delivery.failed_rows_present`: `Queue::enqueue()` stamps
  `next_attempt_at` from the wall clock, so no fixture can make a deterministic overdue row through the
  plugin's API. 040's PHPUnit tests cover them. The lab's delivery cases cover `delivery.endpoint_missing`
  and the endpoint redaction only.
- Order coverage findings (need real orders), the browser heartbeat (needs a browser).
- Forms with fields for `inspect-form` and the doctor's form findings: creating a form needs a builder's own
  API, which the fixture may not call. The lab covers `inspect-form` on a site with no builder.
- The attribution summary's 5 000-row truncation and its `other` group (fixtures make at most 10 `record()` calls).
- A real 1.x table upgraded by `ALTER TABLE` (045's MariaDB test).
- Ability and WP-CLI surfaces (spec 048).

## Unsupported cases

None. The runner and the evidence still list a case marked unsupported with its reason, and never boot it.

## Unverified assumptions

Recorded so the first real run checks them (spec 047 tasks T017 to T022):

- The CLI exits non-zero when a blueprint step throws, and prints the failed download when offline. The runner
  treats any non-zero exit as `ENV`.
- The third-party pins boot on SQLite with the pinned WordPress (only Contact Form 7 6.1.4 on 6.8.3 was booted).
- `Server_Side\Settings::get()` memoizes the delivery option for the request. If anything reads it during
  WordPress boot, before the fixture's `update_option()`, the delivery cases see the earlier value and fail;
  that failure is to be recorded, not worked around in a scenario.
- The stored campaign of `baseline` row 6 is expected to be `=HYPERLINK("http://capture.invalid")`
  (`sanitize_text_field()` removes the script element with its content).

## Adding a case

1. Add the case to the scenario file of its operation (`id` = `<file>.<blueprint>.<what>`), using an existing
   blueprint and fixture. Expectations follow the 040 contract (`docs/reference/APPLICATION-SERVICES.md`);
   assert codes and values, never messages.
2. A new fixture is a new name in `CT_LAB_FIXTURES` plus its options and `record()` calls in the mu-plugin,
   through the plugin's API only.
3. `npm run test:playground` and `composer run test` (the PHPUnit test checks the fixture and that every
   finding code you name exists under `includes/Services/`).
4. Run the case. A case that cannot run stays in the file as `unsupported` with a reason; it is never deleted
   to make a run pass.

The mu-plugin `mu/ct-lab-fixtures.php` is lab only. Never deploy it.
