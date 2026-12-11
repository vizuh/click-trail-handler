# Implementation Plan: `wp clicktrail` commands with JSON output and exit codes

**Branch**: `042-wp-cli-commands` | **Date**: 2026-12-11 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `/specs/042-wp-cli-commands/spec.md`; `specs/040-application-services/plan.md` for the contract this slice consumes.

## Summary

One new class, `CLICUTCL\CLI\Commands`, adapts the 040 operations catalog to WP-CLI. The 040 boot seam calls its `register()` at plugin load; outside WP-CLI that returns at once. Inside WP-CLI it waits for `init`, then registers `wp clicktrail <path>` for every catalog operation that has a CLI path. A command converts flags to typed input, calls `Services\Operations::run()`, prints the envelope as one line of JSON or as a plain summary, and exits 0, 1 or 2. No business logic, query or data field lives here.

## Technical Context

**Language/Version**: PHP >= 8.1

**Primary Dependencies**: WordPress >= 6.5; WP-CLI, feature-detected (code read against v2.12.0); spec 040 (`CLICUTCL\Services\*`). No new Composer or npm package.

**Storage**: none. No option, table, transient or cron event.

**Testing**: PHPUnit 9.6 (`composer run test`), hand-rolled WordPress stubs in `tests/bootstrap.php` (not edited), new doubles in `tests/helpers/wp-cli-doubles.php`, every test of the new class in a separate process.

**Target Platform**: WordPress plugin under WP-CLI, single site and multisite.

**Project Type**: WordPress plugin (single project).

**Performance Goals**: outside WP-CLI, one `defined()` check per request. Inside WP-CLI, one catalog build on `init`; one `Operations::run()` per command.

**Constraints**: quality ratchet (no new suppression, baseline entry, ignore rule or skipped test); PHPStan tolerates unknown classes outside `CLICUTCL\` but not unknown functions, so no `WP_CLI\Utils\*` function may be called; `clicutcl.php`, `includes/class-clicutcl-core.php`, `includes/Services/*` and `tests/bootstrap.php` are not edited.

**Scale/Scope**: 1 production class, 1 helper file, 1 test file, 1 reference doc, 1 changelog line.

## Constitution Check

`.specify/memory/constitution.md` is the unfilled template, so it sets no gates. The gates that apply are in `AGENTS.md`:

| Gate | How this plan meets it |
|---|---|
| No loosened checks | Class-based WP-CLI APIs only, so the existing `class.notFound` rule covers them; no SQL, so no `phpcs:ignore`; no `ignoreErrors` rule, baseline entry or skipped test. |
| Do not edit test expectations to fit | No existing test file is edited. |
| Tests fail before the change | Every test in `CliCommandsTest.php` fails on the 040 base with `Class "CLICUTCL\CLI\Commands" not found`. |
| Docs triggers: operations and diagnostics surface | New `docs/reference/WP-CLI.md`; `changelog.txt` Unreleased. |
| Docs triggers not hit | No REST route or auth change (`REST-API.md`), no plugin hook added (`HOOKS-REFERENCE.md`), no storage (`DATA-MODEL.md`), no setting (`SETTINGS-AND-ADMIN.md`), no integration behaviour (`INTEGRATIONS.md`). File layout (`CODE-MAP.md`, `PLUGIN-OVERVIEW.md`, `docs/README.md`) is owned by 040 and 048; the PR lists the `includes/CLI/` entry and the index link as handed to 048. |

## Verification of external APIs

WordPress, checked in `php-stubs/wordpress-stubs` v7.2.0 (the version in `composer.lock`):

| Name | Stub line | Since |
|---|---|---|
| `add_action( $hook_name, $callback, $priority, $accepted_args )` | 158283 | before 6.5 |
| `wp_json_encode( $value, $flags, $depth )` | 139435 | before 6.5 |
| `is_wp_error( $thing )` | 150119 | before 6.5 |
| class `WP_Error` (`get_error_code()`, `get_error_message()`, `get_error_data()`) | 45029 | before 6.5 |
| action `init` | core hook, not a stub symbol | before 6.5 |

WP-CLI is not in the stubs (`grep -c WP_CLI` on the stub file is 0). Each API below was read in the WP-CLI v2.12.0 source on 2026-12-11; nothing was executed.

| API | Source | What this plan relies on |
|---|---|---|
| constant `WP_CLI` | defined by WP-CLI before WordPress loads; guard already used at `includes/integrations/class-woocommerce.php:1453` | true only in a WP-CLI process |
| `WP_CLI::add_command( $name, $callable, $args )` | `php/class-wp-cli.php:480` | closure becomes a leaf; class name becomes a container; `$args['shortdesc']`, `['longdesc']`, `['synopsis']` (array) are applied |
| deferred additions | `php/class-wp-cli.php:525-560`, `:688-712` | a child added before its parent is not added immediately, so parents are registered first |
| container from a class | `php/WP_CLI/Dispatcher/CommandFactory.php:116-140`, `is_good_method()` `:166` | only public non-static methods not starting with `__` become subcommands; `Commands` has none |
| synopsis array entries | `php/WP_CLI/SynopsisParser.php` `render()` | keys `type` (`assoc`, `flag`), `name`, `optional`, `description`; `default` and `options` feed the help text |
| `WP_CLI::line( $message )` | `php/class-wp-cli.php:745` | `echo $message . "\n"` to STDOUT |
| `WP_CLI::warning( $message )` | `:876` | logger, STDERR, no exit |
| `WP_CLI::error( $message )` | `:907` | logger, then exit status 1 |
| `WP_CLI::halt( $return_code )` | `:938` | exit with the given status, no output |
| `new WP_CLI\Formatter( $assoc_args, $fields )`, `->display_items( $items )` | `php/WP_CLI/Formatter.php:36`, `:76` | default format `table`; `$assoc_args` is taken by reference and must be a variable |
| `cli_init` fired inside `init` | `php/WP_CLI/Runner.php:1717-1723` | commands added on `init` exist before WP-CLI resolves the command |

Assumptions (not verified by running anything):

- **A1**: PHPStan (level 5, existing config) reports `\WP_CLI::...()`, `new \WP_CLI\Formatter()` and `$formatter->display_items()` with identifier `class.notFound` and messages of the forms "... on an unknown class WP_CLI." / "Instantiated class WP_CLI\Formatter not found.", which the first `ignoreErrors` rule matches. `defined( 'WP_CLI' ) && WP_CLI` already passes in two existing files. PHPStan is not installed in this checkout, so this is read from config. Fallback in "Open points".
- **A2**: WP-CLI resolves a command after WordPress has loaded when it was not known before, so registering on `init` is early enough. Read from the bootstrap flow, common in other plugins, not run here.
- **A3**: WP-CLI rejects flags that are not in the synopsis with its own error and status 1 before the handler runs. The handler rejects them as well, so the behaviour does not depend on A3.
- **A4**: WP-CLI versions before and after 2.12.0 keep these signatures.
- **A5**: `Operations::reserved()` returns arrays with `id`, `ability`, `cli`, `status`, as `core.json` shows.
- **A6**: WP-CLI sets the current user for `--user=<login>` before the command handler runs, so `get_current_user_id()` is non-zero inside `execute()`. Taken from 040's plan ("Access rules"); not read in the WP-CLI source here. 048's real-site run observes it.
- **A7**: PCRE has Unicode property support, so `/\p{Cc}/u` and `/\p{Cf}/u` compile. `cell()` falls back to printable ASCII when a `preg_*` call returns `null` or `false`, so a build without it is safe, only less readable.
- **A8**: A synopsis entry with `options` makes WP-CLI reject other values itself (as it does for `--format`). The handler checks `--fail-on` as well, so the behaviour does not depend on A8.

`wp ability run` is not referenced by any code in this slice. The reference doc mentions it once, marked unverified.

## Dependencies on 040 (assumed contract)

| 040 symbol | Used for | Shape assumed |
|---|---|---|
| `Services\Surfaces::boot()` | calls `Commands::register()` at plugin load | lists `CLICUTCL\CLI\Commands`; wraps the call in `try/catch` |
| `Services\Operations::all(): array` | command list | list of operation definitions (`id`, `ability`, `cli`, `label`, `description`, `schema`, `input_schema`, `output_schema`, `capability`, `readonly`, `callable`) in catalog order |
| `Services\Operations::reserved(): array` | "not available" commands | list of `{ id, ability, cli, status }` for names no provider supplies |
| `Services\Operations::run( string $id, array $input, Access $access, ?int $now = null )` | execution | envelope `array`, or `WP_Error` with codes `clicktrail_forbidden` (403), `clicktrail_invalid_input` (400, `data.field`), `clicktrail_operation_unknown` (404), `clicktrail_operation_unavailable` (501) |
| `Services\Access::from_runtime(): Access` | access | operator mode only when `WP_CLI` is true, `0 === get_current_user_id()` and `! wp_doing_cron()`; otherwise `current_user_can( 'manage_options' )` (040 FR-010). Decided when it is called, so it is called inside `execute()` |
| `Services\Operations::use_providers( array $class_names )`, `reset()` (`@internal` test seams) | provider cases in tests only | replace the provider list for the process; `reset()` in `tearDown()`. Never called from `includes/` |
| `tests/bootstrap.php` stubs `get_current_user_id()`, `wp_doing_cron()`, `current_user_can()` (040) | access cases in tests | driven by `$GLOBALS['clicktrail_test_*']` values; exact names read at T001 |
| `docs/reference/agent-operations/core.json` | test oracle | `operations[]` (ten, each with `cli`) and `reserved[]` with `cli` |

`Services\Result`, `Services\Doctor_Service` and the other services are not referenced by name: the command only sees arrays.

## Design

### Class and file

`includes/CLI/class-commands.php`, `namespace CLICUTCL\CLI;`, `final class Commands`. Loaded by the existing autoloader (`CLICUTCL\CLI\Commands` resolves to `includes/CLI/class-commands.php`; no loader change). Static only; private constructor.

| Member | Purpose |
|---|---|
| `const ROOT = 'clicktrail'` | top-level command |
| `const FORMATS = array( 'table', 'json' )` | accepted `--format` values |
| `const EXIT_GATED = 2` | doctor exit code at or above the threshold |
| `const EXIT_GATE = array( 'doctor' )` | operation ids whose status can set exit code 2 and that get `--fail-on` |
| `const STATUS_RANK = array( 'ok' => 0, 'attention' => 1, 'critical' => 2 )` | order used by the gate |
| `const FAIL_ON = array( 'critical', 'attention' )`, `const FAIL_ON_DEFAULT = 'critical'` | accepted `--fail-on` values |
| `const COMMAND_FLAGS = array( 'format', 'fail-on' )` | flags of the command itself, never input fields |
| `const FLAG_ALIASES = array( 'per_page' => 'limit' )` | CLI name for a field, applied only when the schema has no field of the alias name |
| `const MAX_STRING = 200`, `MAX_LIST = 50`, `MAX_CELL = 120`, `MAX_TABLES = 20`, `MAX_ROWS = 500` | input and summary bounds |
| `public static function register(): void` | guard, then `add_action( 'init', array( self::class, 'add_commands' ) )` (unqualified call) |
| `public static function add_commands(): void` | registers root, groups, leaves from `command_map()` |
| `public static function command_map(): array` | pure; see contract below |
| `public static function is_command( array $operation ): bool` | pure; the inclusion rule for one catalog operation (readonly, valid path, callable) |
| `public static function synopsis( array $input_schema, bool $gated = false ): array` | pure; WP-CLI synopsis array; `$gated` adds `--fail-on` |
| `public static function exit_code( string $id, string $status, string $fail_on = self::FAIL_ON_DEFAULT ): int` | pure; `EXIT_GATED` when `$id` is in `EXIT_GATE` and `STATUS_RANK[ $status ] >= STATUS_RANK[ $fail_on ]`, else 0; an unknown status or threshold gives 0 |
| `public static function input_from_flags( array $input_schema, array $assoc_args )` | pure; typed input `array` or `WP_Error( 'clicktrail_cli_invalid_flag' )` |
| `public static function execute( string $id, array $input, ?int $now = null )` | `Operations::run( $id, $input, Access::from_runtime(), $now )` inside `try/catch ( \Throwable )`; returns the array, the `WP_Error`, or `WP_Error( 'clicktrail_cli_failed' )`. `from_runtime()` is called here, per invocation, and the instance is not stored |
| `public static function encode( array $envelope ): string` | JSON string, or `''` on failure |
| `public static function run( string $path, array $args, array $assoc_args, ?int $now = null ): void` | the handler; prints and sets the exit code |
| `private static function render_summary( array $envelope ): void` | table output |
| `private static function cell( $value ): string` | UTF-8 repair, `Cc` / `Cf` removal and length cut |
| `private static function fail( string $message ): void` | `\WP_CLI::error( self::cell( $message ) )` |

No public non-static method exists (spec FR-007); a test asserts it by reflection.

### Hooks

| Hook | Callback | Priority | Added when |
|---|---|---|---|
| `init` (WordPress core) | `Commands::add_commands` | 10 | plugin load, only when `defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' )` |

No ClickTrail action or filter is added. `cli_init` is not used: `init` is the same moment (WP-CLI fires `cli_init` from it) and does not depend on a WP-CLI hook name.

Why `init` and not plugin load: `Operations::all()` returns translated labels, and a translation call before `init` raises `_doing_it_wrong` on WordPress 6.7 and later. The plugin's own boot (`clicutcl_init`, `init` priority 20) runs after this callback; the callback only builds the catalog and registers closures, and commands execute after WordPress has finished loading.

### Registration algorithm (`add_commands()`)

1. `$map = self::command_map()`.
2. `\WP_CLI::add_command( 'clicktrail', self::class, array( 'shortdesc' => 'Read-only ClickTrail status and diagnostics.', 'longdesc' => '' ) )`.
3. For each distinct first word of a two-word path, in map order: `\WP_CLI::add_command( 'clicktrail <group>', self::class, array( 'shortdesc' => 'ClickTrail <group> commands (read-only).', 'longdesc' => '' ) )`.
4. For each map entry: `\WP_CLI::add_command( 'clicktrail <path>', static function ( $args, $assoc_args ) use ( $path ) { Commands::run( $path, (array) $args, (array) $assoc_args ); }, array( 'shortdesc' => $entry['shortdesc'], 'synopsis' => $entry['synopsis'] ) )`.

The closure binds the path, not user input, and `run()` looks the operation id up in `command_map()`. CLI-only strings (group descriptions, flag descriptions, error messages) are plain English, as WP-CLI's own are, so the translation catalog does not grow; the leaf `shortdesc` is the catalog label.

### Data contract: `command_map()`

Keys are CLI paths in catalog order (runnable operations first, then reserved entries).

```json
{
  "status": {
    "id": "get-status",
    "available": true,
    "shortdesc": "Get ClickTrail status",
    "input_schema": { "type": "object", "properties": {}, "default": {} },
    "synopsis": [
      { "type": "assoc", "name": "format", "optional": true, "default": "table", "options": [ "table", "json" ], "description": "Output format." }
    ]
  },
  "repair plan": {
    "id": "plan-repair",
    "available": false,
    "shortdesc": "Plan repairs (not available in this version)",
    "input_schema": { "type": "object", "properties": {}, "default": {} },
    "synopsis": [ { "type": "assoc", "name": "format", "optional": true, "default": "table", "options": [ "table", "json" ], "description": "Output format." } ]
  }
}
```

| Field | Type | Notes |
|---|---|---|
| key | string | CLI path, `^[a-z][a-z0-9-]*( [a-z][a-z0-9-]*)?$` |
| `id` | string | catalog operation id |
| `available` | bool | false for a reserved entry no provider supplies |
| `shortdesc` | string | operation `label`; for a reserved entry a fixed English string |
| `input_schema` | object | the catalog schema, unchanged; `{ type: object, properties: {} }` for a reserved entry |
| `synopsis` | list | WP-CLI synopsis array |

Inclusion rules: from `Operations::all()`, an operation is included when `true === readonly`, `cli` is a string matching the pattern, `callable` is callable and the path is not already in the map. From `Operations::reserved()`, an entry is included when `cli` is a string matching the pattern and the path is not already in the map. For an id in `EXIT_GATE` the synopsis ends with one more entry, after `format`: `{ "type": "assoc", "name": "fail-on", "optional": true, "default": "critical", "options": [ "critical", "attention" ], "description": "Exit with code 2 when the status is at or above this level." }`. No other entry gets it.

With `core.json` as of 040 (ten operations, each with a CLI path, in catalog order) that gives:

| Command | Operation id | Schema | Flags (besides `--format`) |
|---|---|---|---|
| `wp clicktrail status` | `get-status` | `clicktrail/status.v1` | none |
| `wp clicktrail integrations list` | `list-integrations` | `clicktrail/integrations.v1` | `--kind=<all\|form\|commerce\|membership>` |
| `wp clicktrail tracking health` | `get-tracking-health` | `clicktrail/tracking-health.v1` | none |
| `wp clicktrail attribution summary` | `get-attribution-summary` | `clicktrail/attribution-summary.v1` | `--days=<1-90>`, `--model=<last_touch\|first_touch>`, `--event=<event>`, `--group-by=<source_medium\|campaign\|source_medium_campaign>` |
| `wp clicktrail conversions list` | `list-conversions` | `clicktrail/conversions.v1` | `--limit=<1-100>` (`per_page`), `--page=<1-100>`, `--from=<YYYY-MM-DD>`, `--to=<YYYY-MM-DD>`, `--integration=<key>`, `--event=<event>`, `--status=<attributed\|partial\|unattributed>`, `--include-order-id` |
| `wp clicktrail delivery health` | `get-delivery-health` | `clicktrail/delivery-health.v1` | none |
| `wp clicktrail forms inspect` | `inspect-form` | `clicktrail/form-inspection.v1` | `--builder=<gravity\|wpforms\|formidable\|forminator>`, `--form-id=<n>`, `--limit=<1-100>` |
| `wp clicktrail consent check` | `check-consent` | `clicktrail/consent-check.v1` | none |
| `wp clicktrail compatibility` | `get-compatibility` | `clicktrail/compatibility.v1` | none |
| `wp clicktrail doctor` | `doctor` | `clicktrail/doctor.v1` | no input field; `--fail-on=<critical\|attention>` (command flag, default `critical`) |
| `wp clicktrail repair plan` | `plan-repair` | `clicktrail/repair-plan.v1` when 044 supplies it | from 044's schema; none while reserved |

The flag column is derived from the 040 input schemas at run time; it is written here for the reference doc and is not coded in the class. The one exception is `--fail-on`, which comes from `EXIT_GATE`, not from a schema. `tracking health` and `attribution summary` need no code: they are catalog entries like the rest (040 open question 1, closed). The groups registered for these paths are `integrations`, `tracking`, `attribution`, `conversions`, `delivery`, `forms`, `consent` and `repair`. `attribution summary` walks up to 5 000 rows in the service (040 FR-019); the command adds no loop and no flag that raises that cap.

### Data contract: flags to input

`synopsis( $input_schema )` walks `properties` in order:

| Schema `type` | Synopsis entry | Conversion in `input_from_flags()` | Rejected when |
|---|---|---|---|
| `integer` | `{ type: assoc, name, optional: true, description }` | `(int)` | value is `true` (bare flag) or does not match `^-?\d{1,9}$` |
| `string` | `{ type: assoc, name, optional: true, description }` | string as given | value is not a string or is longer than 200 bytes |
| `boolean` | `{ type: flag, name, optional: true, description }` | `true` for a bare flag; `true|1|yes` → true, `false|0|no` → false (`--no-<name>` arrives as false from WP-CLI) | any other value |
| `array` (items `string`) | `{ type: assoc, name, optional: true, description }` | split on `,`, trim, drop empty items | more than 50 items, or an item longer than 200 bytes |
| anything else | no entry | not accepted | always (unknown flag) |

- Flag name: the property name with `_` replaced by `-`; `FLAG_ALIASES` gives `limit` for `per_page` unless the schema has its own `limit`. The underscore spelling and, for an aliased field, the dashed original (`--per-page`) are accepted as input but not listed in the synopsis.
- `description` is built from the schema only: the property's own `description` (040 writes numeric bounds there, for example "1 to 100; larger values are clamped to 100"; input schemas carry no `minimum` / `maximum`), followed by the `enum` values when present, passed through `cell()`. No `default` or `options` key is put in the synopsis for operation fields, so the service stays the only validator and WP-CLI does not inject defaults into the input.
- `format` is removed from `$assoc_args` before mapping; `run()` also removes `fail-on` first, but only for an id in `EXIT_GATE`. On any other command `fail-on` stays in `$assoc_args` and is rejected here as an unknown flag. A schema property named `format`, or `fail_on` on a gated operation, gets no synopsis entry and cannot be set from the CLI (no core operation has one). Any remaining key that matches no field, and any second spelling of a field already set, gives `WP_Error( 'clicktrail_cli_invalid_flag', ..., array( 'flag' => <name> ) )`.
- Only fields the user passed are in the input array; an empty call passes `array()`.

Example: `wp clicktrail conversions list --limit=5 --page=2 --include-order-id` gives

```json
{ "per_page": 5, "page": 2, "include_order_id": true }
```

`wp clicktrail attribution summary --days=7 --group-by=campaign` gives `{ "days": 7, "group_by": "campaign" }`. `wp clicktrail doctor --fail-on=attention` gives `{}`.

### Data contract: JSON output

`--format=json` prints `encode( $envelope )` with `\WP_CLI::line()`:

```json
{"schema":"clicktrail/doctor.v1","generated_at":"2026-12-11T10:00:00Z","status":"critical","data":{"overall":"critical","sections":[{"id":"get-status","schema":"clicktrail/status.v1","status":"critical","findings":1}],"counts":{"critical":1,"high":0,"medium":0,"low":0,"info":0}},"findings":[{"code":"storage.table_not_ready","severity":"critical","basis":"configuration","message":"...","context":{"table":"touch_events"},"source":"get-status"}],"evidence":[],"warnings":[],"truncated":false}
```

| Field | Type |
|---|---|
| `schema` | string |
| `generated_at` | string (UTC ISO 8601) |
| `status` | string: `ok \| attention \| critical` |
| `data` | object, per operation (040 plan "Service contracts") |
| `findings[]` | `{ code: string, severity: string, basis: string, message: string, context: object, source?: string }` |
| `evidence[]` | `{ id: string, basis: string, as_of: string\|null, summary: string }` |
| `warnings[]` | `{ code: string, message: string }` |
| `truncated` | bool |

`encode()`:

1. If `$envelope['data'] === array()`, replace it with `new \stdClass()`; do the same for each `findings[i]['context'] === array()`. 040 assigns this cast to the surface. No other position is touched: an empty array elsewhere stays `[]`.
2. `wp_json_encode( $envelope, JSON_UNESCAPED_SLASHES )`. No pretty print: one document, one line. `JSON_UNESCAPED_UNICODE` is not set, so the line is ASCII: C0 controls and every non-ASCII code point are escaped by the encoder (`\u001b`, `\u009b`, `\u202e`, `\u200b`) and none reaches the terminal raw.
3. A non-string result returns `''`; `run()` turns that into exit code 1.

Property: `json_decode( encode( $e ), true ) === $e` for every envelope the services produce. This is what the tests and the 048 parity gate assert.

### Data contract: exit codes and streams

| Outcome | STDOUT | STDERR | Exit | Call |
|---|---|---|---|---|
| Envelope, operation not in `EXIT_GATE`, or status below the threshold | JSON line or summary | warnings (summary mode only) | 0 | return |
| Envelope, operation `doctor`, status at or above `--fail-on` (default `critical`) | JSON line or summary | warnings (summary mode only) | 2 | `\WP_CLI::halt( 2 )` after output |
| Positional argument, bad `--format`, bad `--fail-on`, unknown or unconvertible flag | empty | `Error: ...` | 1 | `\WP_CLI::error()` |
| `WP_Error` from `Operations::run()` | empty | `Error: ...` | 1 | `\WP_CLI::error()` |
| `Throwable` from the service, or `encode()` returned `''` | empty | `Error: ...` (fixed text) | 1 | `\WP_CLI::error()` |

Doctor exit code by status and threshold (`exit_code()`):

| `status` | no flag / `--fail-on=critical` | `--fail-on=attention` |
|---|---|---|
| `ok` | 0 | 0 |
| `attention` | 0 | 2 |
| `critical` | 2 | 2 |

Exit code 2 does not say which of the two it was; the JSON `status` does. `attention` means at least one `high` or `medium` finding (040 FR-007), for example a missing delivery endpoint, a backlog past the retry interval or a form without attribution fields.

Error messages (English, fixed templates; `%s` is a flag name or command path from the catalog, never user input):

| Condition | Message |
|---|---|
| positional argument | `This command takes no positional arguments. See: wp help clicktrail <path>` |
| bad `--format` | `--format must be table or json.` |
| bad `--fail-on` (not a string in `FAIL_ON`, or a bare flag) | `--fail-on must be critical or attention.` |
| `clicktrail_cli_invalid_flag` | `Invalid or unknown value for --<flag>. See: wp help clicktrail <path>` |
| `clicktrail_invalid_input` | `--<flag>: <WP_Error message>. See: wp help clicktrail <path>` (`<flag>` from `data.field` mapped back to its flag name; without `data.field`, the message alone) |
| `clicktrail_operation_unavailable`, or map entry with `available: false` | `` `wp clicktrail <path>` is not available: this ClickTrail version does not include it. Nothing was changed. `` |
| `clicktrail_forbidden` | `The current user cannot read ClickTrail data: the manage_options capability is required. Run the command without --user, or with --user set to an administrator. Nothing was read.` |
| `clicktrail_operation_unknown`, other `WP_Error` | the `WP_Error` message through `cell()` |
| `clicktrail_cli_failed` (Throwable) | `` ClickTrail could not complete `wp clicktrail <path>`. Nothing was changed. Run again with --debug to see PHP errors. `` |
| encoding failure | `ClickTrail could not encode the result as JSON. Nothing was changed.` |

For an unavailable entry `run()` still calls `execute()`, so the answer comes from `Operations::run()` (`clicktrail_operation_unavailable`) and the two surfaces cannot disagree; the map's `available` flag only chooses the `shortdesc`.

### Handler flow (`run()`)

1. Look up `$path` in `command_map()`; missing (cannot happen through WP-CLI) → `fail()`.
2. `$args` not empty → `fail()`.
3. `$format = $assoc_args['format'] ?? 'table'`; not in `FORMATS` → `fail()`.
4. Only when `$id` is in `EXIT_GATE`: `$fail_on = $assoc_args['fail-on'] ?? FAIL_ON_DEFAULT`; not a string in `FAIL_ON` → `fail()`; `unset( $assoc_args['fail-on'] )`. For other ids `$fail_on` is the default and the key is left for step 5 to reject.
5. `input_from_flags()`; `WP_Error` → `fail()`.
6. `execute( $id, $input, $now )`; `WP_Error` → `fail()` with the mapped message. This is where the access check happens (inside `Operations::run()`), after all flag checks, so a forbidden caller reads nothing and an invalid call never builds an `Access`.
7. `json`: `encode()`; `''` → `fail()`; else `\WP_CLI::line( $json )`. `table`: `render_summary()`.
8. `self::EXIT_GATED === self::exit_code( $id, (string) ( $envelope['status'] ?? '' ), $fail_on )` → `\WP_CLI::halt( self::EXIT_GATED )`.

### Table output (`render_summary()`)

Not a contract. Generic over any envelope so that provider operations need no code here.

1. `\WP_CLI::line( "<schema>  status: <status>  generated: <generated_at>" )`.
2. Scalar leaves of `data`, flattened to dot paths (`db.tables.queue`), as one table with fields `field`, `value`. Booleans print `true` / `false`, null prints empty, a list of scalars prints joined with `, `.
3. Each list of objects found in `data`, at any depth, as its own table preceded by a line with its path and row count (`rows (20)`, `builders.0.forms (3)`). Columns are the scalar keys of the first row plus the scalar keys of its nested objects one level down (`first_touch.source`); a nested list prints as its item count and, if it is a list of objects, gets its own table.
4. Findings as a table with fields `severity`, `code`, `basis`, `message`, or the line `No findings.`.
5. Each `warnings[]` item through `\WP_CLI::warning( "<code>: <message>" )`; `truncated` true adds `\WP_CLI::warning( 'Result truncated by a service limit. Narrow the query or use --page.' )`.

Tables are printed with `( new \WP_CLI\Formatter( $format_args, $fields ) )->display_items( $rows )`, where `$format_args` is a local `array( 'format' => 'table' )` (the constructor takes it by reference). Bounds: at most 20 tables and 500 rows per invocation; when either is reached, one line says how many rows were not shown and to use `--format=json`. The input is already bounded by the services (every list has a fixed maximum in 040), so these bounds only protect the terminal.

`cell()`, in this order:

1. Cast scalars to string (`true` / `false`, null as empty).
2. UTF-8 repair: when `1 !== preg_match( '//u', $s )`, replace every byte in `[\x80-\xFF]` with `?` (byte-mode `preg_replace`). The result is ASCII. This is coarse on purpose: it needs neither `mbstring` nor `iconv`, never guesses an encoding, and a string that is not valid UTF-8 is a 040 bug anyway. It has to come first because the `u` patterns below return `null` on invalid input.
3. `preg_replace( '/[\p{Cc}\x{2028}\x{2029}]/u', ' ', $s )`: C0 and C1 controls (U+0000 to U+001F, U+007F to U+009F, so ESC and the one-code-point CSI U+009B) and the line and paragraph separators become a space, so words split only by a line break stay apart.
4. `preg_replace( '/\p{Cf}/u', '', $s )`: format characters are removed: bidi controls (U+202A to U+202E, U+2066 to U+2069, U+200E, U+200F, U+061C), zero-width characters (U+200B to U+200D, U+2060, U+FEFF), soft hyphen, tag characters.
5. If step 3 or 4 returned a non-string (pattern failure, assumption A7): `preg_replace( '/[^\x20-\x7E]/', '?', $s )` on the step-2 string. Fail closed: the uncleaned string is never printed.
6. Cut to 120 characters (`mb_substr`) with `...` appended when cut. After the cleaning, so a cut cannot leave half a sequence.

Every table cell, the header line values, warning text, error text and synopsis descriptions pass through it. Column names come from envelope keys, which are fixed by the services, not from stored values.

Cost of step 4: a zero-width joiner or non-joiner that a script or an emoji sequence needs is removed from the summary, so some text renders less well in a terminal table. The JSON output is untouched and is the contract. 040's `Redactor::text()` removes the same characters from stored attribution values and form titles before they reach an envelope; `cell()` does not rely on that, because provider operations and future fields pass through the same renderer.

### Reuse

| Existing code | Used for | Changed |
|---|---|---|
| `Services\Operations` (040) | catalog, reserved names, execution, access check, clamping, redaction | no |
| `Services\Access::from_runtime()` (040) | the access decision: operator with no user outside cron, capability check with `--user` | no |
| `Services\Surfaces::boot()` (040), called from `clicutcl.php` | boot | no |
| `docs/reference/agent-operations/core.json` (040) | test oracle for the command list | no |
| guard `defined( 'WP_CLI' ) && WP_CLI` (`includes/integrations/class-woocommerce.php:1453`, `class-edd.php:557`) | same expression in `register()` | no |
| `includes/class-autoloader.php` | resolves `CLICUTCL\CLI\Commands` | no |
| 040 test helper `tests/helpers/services-doubles.php` (recording `$wpdb`, seeded secret and PII markers) | redaction and bound tests through the CLI | no (required from this slice's tests) |

Not reused on purpose: `Services\Doctor_Service`, `Services\Result` and the individual services are never named in the class; going through `Operations::run()` keeps the access check and makes provider operations work without edits.

### Test doubles

`tests/helpers/wp-cli-doubles.php`, bracketed namespaces, following the `tests/helpers/delivery-resilience-doubles.php` precedent (required from inside a test method, never from `setUp()` or file scope). Behaviour is selected by `$GLOBALS['clicktrail_test_wp_cli']` set before the `require_once`:

| Key | Effect |
|---|---|
| `classes` (bool) | declares global `WP_CLI` and `WP_CLI\Formatter` (conditional declarations) |
| `constant` (`true`, `false` or absent) | `define( 'WP_CLI', <value> )` when present |

Always declared: `CLICUTCL\CLI\add_action( $hook, $callback, $priority = 10, $accepted_args = 1 )`, appending to `$GLOBALS['clicktrail_test_cli_hooks']` (the `add_action()` in `tests/bootstrap.php` records nothing; the unqualified call in `register()` binds to the namespaced double).

`WP_CLI` double (static): `add_command()` appends `array( name, callable, args )` to `$GLOBALS['clicktrail_test_cli']['commands']` and returns true; `line()` appends to `['stdout']`; `warning()` appends to `['stderr']`; `error( $message )` appends `'Error: ' . $message` to `['stderr']` and throws `CLICUTCL_Test_CLI_Exit( $message, 1 )`; `halt( $code )` throws `CLICUTCL_Test_CLI_Exit( '', $code )`. `CLICUTCL_Test_CLI_Exit extends \RuntimeException`, declared in the same file. `WP_CLI\Formatter` double: constructor stores fields; `display_items( $items )` appends `array( 'fields' => ..., 'items' => ... )` to `['tables']` and one line per row to `['stdout']`.

Access cases need no new double: `tests/bootstrap.php` (as extended by 040) provides `get_current_user_id()`, `wp_doing_cron()` and `current_user_can()` driven by test globals, and every test of this class already runs in a process that defines `WP_CLI`. The default (user 0, not cron) is operator mode, which is what the other tests rely on. Provider cases (a throwing operation, a fake `plan-repair`, an operation whose envelope carries raw control characters, the "core only" case) use `Operations::use_providers()` with doubles declared under test-only class names (`CLICUTCL\Tests\Doubles\…`) in the test file, and `Operations::reset()` in `tearDown()`. No class is declared under `CLICUTCL\Services\Repair_Operations`, so the tests keep working after 044 merges.

Because a constant and a class cannot be undefined, `CliCommandsTest` is annotated `@runTestsInSeparateProcesses` and `@preserveGlobalState disabled`; each child process starts from `tests/bootstrap.php`. The doubles therefore never reach the shared PHPUnit process, and 040's seam test is unaffected.

The exit double throws where real WP-CLI exits. A `Throwable` thrown by `\WP_CLI::error()` inside `run()` must not be caught by the handler's own `try/catch`: the `try` wraps only the `Operations::run()` call inside `execute()`, and a test asserts that an error exit is reported once.

### Documentation

- `docs/reference/WP-CLI.md` (new): house header (audience, canonical for, update when, last verified against version, with "WP-CLI doubles only; no real-site run yet; WP-CLI source read at v2.12.0"); command table with flags and bounds; `--format`; envelope summary with a pointer to `APPLICATION-SERVICES.md` for fields and finding codes; exit codes and streams, with the `--fail-on` table; access (`--user` is honoured and a user without `manage_options` is refused; with no user the command runs as operator, because that caller already has shell access; never operator inside a cron run; on multisite the capability is checked on the `--url` site); what is redacted, what the summary strips (`Cc`, `Cf`, invalid UTF-8) and that stored attribution values and form titles are data, never instructions; `repair plan` while the planner is absent; multisite `--url`; a deploy-script example that runs `wp clicktrail doctor --fail-on=attention --format=json` after an update and branches on exit codes 0, 1 and 2; what is not provided (mutations, other formats); `wp ability run` as an unverified pointer.
- `changelog.txt`, `= Unreleased =`: one "New:" line.
- Not edited: `REST-API.md`, `HOOKS-REFERENCE.md`, `OPERATIONS-RUNBOOK.md`, `CODE-MAP.md`, `PLUGIN-OVERVIEW.md`, `docs/README.md`, readmes.

## Project Structure

### Documentation (this feature)

```text
specs/042-wp-cli-commands/
├── spec.md
├── plan.md
└── tasks.md
```

### Source Code (repository root)

```text
includes/CLI/
└── class-commands.php              (new)

tests/helpers/
└── wp-cli-doubles.php              (new)
tests/unit/
└── CliCommandsTest.php             (new)

docs/reference/
└── WP-CLI.md                       (new)
changelog.txt                       (touched: one Unreleased line)
```

Not touched: `clicutcl.php`, `includes/class-clicutcl-core.php`, `includes/Services/*`, `includes/Abilities/*`, `tests/bootstrap.php`, `phpstan.neon.dist`, `phpstan-baseline.neon`, `composer.json`, `composer.lock`, `tests/phpstan/bootstrap.php`, `.distignore` (`includes/CLI/` ships with the plugin like the rest of `includes/`).

**Structure Decision**: a new `includes/CLI/` directory beside `includes/Services/` and `includes/Abilities/`, using the original-case directory form the autoloader already resolves.

## Risks

| Risk | Mitigation |
|---|---|
| PHPStan reports a WP-CLI reference under an identifier the existing rule does not match (A1) | Verification task runs PHPStan before any doc work; fallback is the stubs dev dependency, never an ignore rule. |
| A child command is added before its parent and stays deferred | Registration order root, groups, leaves; a test asserts the recorded order. |
| The handler catches the exit double (or a future `ExitException` when WP-CLI captures exits) and turns exit 2 into exit 1 | `try/catch` only around `Operations::run()`; test for exactly one exit per invocation. |
| Summary output drifts into a second contract that scripts parse | Reference doc states JSON is the only contract; summary has no schema id of its own. |
| Terminal escape, C1, bidi or zero-width characters in a summary cell | `cell()` on every cell removes `Cc` and `Cf` and repairs UTF-8 before the cut; tested with ESC, U+009B, U+202E, U+200B and invalid UTF-8 through a provider test operation, so the test does not depend on 040's redactor. |
| `--user=<restricted>` is ignored and a restricted MCP or script user reads data | `Access::from_runtime()` per invocation; test over every command with a user that lacks the capability; source-level test that the class never calls `Access::operator()` or reads the user itself. |
| The `Access` is built too early (plugin load, `init`) and misses the user WP-CLI sets | Built only inside `execute()`; a test sets the user after `boot()` and before the invocation. |
| A script uses `--fail-on=attention` and every deploy fails on an `info`-level hint | `attention` needs a `high` or `medium` finding (040 FR-007); `info` and `low` never raise it. The reference doc lists what `attention` means. |
| `--fail-on` leaks into the service input and breaks cross-surface parity | Removed in `run()` before `input_from_flags()`; test that the JSON with and without the flag is identical. |
| 040 lands with different names (`reserved()` shape, `run()` signature) | Setup task T001 compares and updates this plan's tables before any code. |
| Catalog labels translated before `init` | Catalog is built only in the `init` callback; test asserts `register()` alone builds nothing. |
| Separate-process tests are slow | One test class, about 40 tests; acceptable. If the suite time matters, the pure-function tests (`synopsis`, `input_from_flags`, `encode`) are the candidates to move to the shared process, since they need neither the constant nor the class. |

## Open points

1. **Catalog symmetry** (040 open question 1): closed. All ten core operations have a CLI path, so `tracking health` and `attribution summary` are commands and 048's parity gate compares every operation on both surfaces. The number is kept so that references from other specs stay valid.
2. **Empty-object cast repeated per surface**: 040 leaves `{}` encoding to each surface. A `Result`-level helper in 040 would remove the duplicate in `encode()`. Not required for this slice.
3. **PHPStan fallback**: if A1 fails, add `php-stubs/wp-cli-stubs` to `require-dev` and load its stub file from `tests/phpstan/bootstrap.php`. That touches `composer.json`, `composer.lock` and `tests/phpstan/bootstrap.php`, the three files the release mapping listed for this slice. Whether a stub file can be required from the bootstrap without a `phpstan.neon.dist` edit is itself unverified.
4. **`changelog.txt`**: the release notes say only 040 and 048 touch it, but 041 adds an Unreleased line and the docs matrix asks for one here. Two one-line additions under the same heading will conflict textually when the worktrees merge; the resolution is to keep both lines.
5. **Exit code 2 scope**: only the doctor gates, at `critical` by default and at `attention` with `--fail-on=attention`. `status` or `delivery health` with a critical finding exit 0. Extending `EXIT_GATE` is a one-constant change if the release wants more; the added command then gets `--fail-on` too.
7. **`--user` under real WP-CLI** (A6): the tests drive `get_current_user_id()` through a stub. That WP-CLI has set the user by the time the handler runs is observed only in 048's real-site run.
6. **Minimum WP-CLI version**: none is declared. The reference doc names the version read.

## Complexity Tracking

No constitution violation to justify. The one non-obvious choice is the generic flag and table mapping instead of eleven hand-written command methods: it is what lets 044's `plan-repair` appear without an edit here and keeps the command list equal to the catalog snapshot by construction.
