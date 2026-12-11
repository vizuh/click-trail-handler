# Feature Specification: `wp clicktrail` commands with JSON output and exit codes

**Feature Branch**: `042-wp-cli-commands` (wave 2; branches from the merged 040 work)

**Created**: 2026-12-11

**Status**: Implemented on branch `claude/agentic-042-wp-cli-commands` over the merged 040 code (`includes/CLI/class-commands.php`, `tests/unit/CliCommandsTest.php`, `docs/reference/WP-CLI.md`). Tested with PHPUnit and WP-CLI doubles only; not run under a real WP-CLI. Deviations from this text are listed in tasks.md "Implementation notes". The original draft status follows. Draft: nothing was implemented or run when this was written; the 040 names were the contract this slice expected. WP-CLI behaviour was read from the WP-CLI v2.12.0 source, not observed on a site. Revised on 2026-12-11 after the PM, PO and security review; see "Review decisions" at the end.

**Input**: Release plan for agent readiness, slice 042: "wp clicktrail commands with JSON output and exit codes". Depends on 040-application-services. Related slices: 041 (abilities, same envelope), 044 (repair planner provider), 048 (cross-surface parity gate and the real-WordPress run).

## Context

ClickTrail has no WP-CLI command. The only WP-CLI awareness in the plugin is the guard `defined( 'WP_CLI' ) && WP_CLI` in `includes/integrations/class-woocommerce.php:1453` and `includes/integrations/class-edd.php:557`.

Spec 040 delivers read-only services, a result envelope and one operations catalog in which each operation may carry a CLI path. This slice is a thin adapter: one class that turns each catalog operation with a CLI path into a `wp clicktrail ...` command, prints the envelope as JSON or as a plain summary, and maps the outcome to an exit code. It contains no business logic, no query and no field of its own.

What was checked, and where:

| Fact | Source |
|---|---|
| `WP_CLI::add_command( $name, $callable, $args )` accepts a closure (leaf command) or a class name; `$args` keys `shortdesc`, `longdesc`, `synopsis` (string or array) | WP-CLI v2.12.0, `php/class-wp-cli.php:480-640` |
| A command whose parent does not exist yet is deferred, not added, until the parent is registered or WP-CLI flushes deferred additions before running a command | same file, `:525-560`, `defer_command_addition()`; `php/WP_CLI/Bootstrap/RegisterDeferredCommands.php` |
| A class registered as a command becomes a container whose subcommands are its public, non-static methods not starting with `__`; a class with none is an empty container | `php/WP_CLI/Dispatcher/CommandFactory.php:116-140`, `:166-168` |
| `WP_CLI::error( $message )` writes through the logger and exits with status 1; `WP_CLI::halt( $code )` exits with `$code` and prints nothing | `php/class-wp-cli.php:907-944` |
| `WP_CLI::line()` is a plain `echo` to STDOUT (not silenced by `--quiet`); `WP_CLI::warning()` goes through the logger | same file, `:745`, `:876` |
| `WP_CLI\Formatter( &$assoc_args, $fields )` and `display_items( $items )` render a table by default | `php/WP_CLI/Formatter.php:36-100` |
| WP-CLI fires `cli_init` from inside WordPress's `init` action, so commands added on `init` are known before the command runs | `php/WP_CLI/Runner.php:1717-1723` |
| The PHPStan config ignores unknown classes outside `CLICUTCL\` but unknown functions only with the prefixes `wc_`, `edd_`, `gform_`, `rgpost`, `wpforms`, `as_` | `phpstan.neon.dist` `ignoreErrors` |
| The quality ratchet counts `phpcs:ignore` / `phpcs:disable` in plugin PHP, `@phpstan-ignore`, baseline errors and `ignoreErrors` rules, and fails when any grows | `tools/qa/quality-ratchet.js:87-104` |

Not verified by anyone in this release so far: any WP-CLI version other than 2.12.0, PHPStan's actual output for the new file (the tool is not installed in this checkout), and `wp ability run`. None of it has been run; 048 owns the real-site evidence.

## User Scenarios & Testing

### User Story 1 - An operator or agent reads ClickTrail state from the shell as JSON (Priority: P1)

Someone with shell access runs `wp clicktrail status --format=json` (or any other command of this slice) and gets one JSON document on STDOUT that is the same envelope the ability and the service return.

**Why this priority**: it is the slice. Scripts, agents and the 048 parity gate all consume this output.

**Independent Test**: `tests/unit/CliCommandsTest.php` with the WP-CLI doubles: fire the recorded `init` callback, invoke the recorded command closure, compare captured STDOUT with the service result.

**Acceptance Scenarios**:

1. **Given** a WP-CLI runtime, **When** the plugin loads and `init` fires, **Then** these commands exist and no others: `wp clicktrail status`, `integrations list`, `tracking health`, `attribution summary`, `conversions list`, `delivery health`, `forms inspect`, `consent check`, `compatibility`, `doctor`, `repair plan`; the set equals the CLI paths in `docs/reference/agent-operations/core.json` (the ten runnable operations, each of which has a CLI path, plus reserved entries that have a path).
2. **Given** any of those commands with `--format=json`, **When** it succeeds, **Then** STDOUT holds exactly one line of JSON and `json_decode( $stdout, true )` is identical (`assertSame`) to what `Services\Operations::run()` returns for the same operation, input and time.
3. **Given** `--format=json`, **Then** nothing else is written to STDOUT: no header, no "Success:" line, no table.
4. **Given** `wp clicktrail conversions list --limit=5 --page=2 --format=json`, **Then** the service receives `per_page => 5, page => 2` as integers.
5. **Given** a catalog provider adds an operation with a CLI path (044's `plan-repair` at `repair plan`), **Then** the command runs it with no change to this slice.
6. **Given** `wp clicktrail attribution summary --days=7 --group-by=campaign --model=first_touch --format=json`, **Then** the service receives `days => 7, group_by => 'campaign', model => 'first_touch'` and STDOUT is the `clicktrail/attribution-summary.v1` envelope; **Given** `wp clicktrail tracking health --format=json`, **Then** STDOUT is the `clicktrail/tracking-health.v1` envelope. Both are ordinary catalog commands: the class has no code for them.
7. **Given** the command is run without `--user` and outside a cron run, **Then** it runs as operator and succeeds. **Given** `--user=<login>` for a user without `manage_options`, **Then** every command exits with code 1, prints nothing to STDOUT and reads no data. **Given** `--user=<login>` for a user with `manage_options`, **Then** the output is the same as without `--user`.

---

### User Story 2 - Exit codes tell a script what happened (Priority: P1)

**Why this priority**: automation branches on the exit status, not on text. A doctor that always exits 0 is useless in a deploy script.

**Independent Test**: the WP-CLI double turns `WP_CLI::error()` and `WP_CLI::halt()` into an exception carrying the exit code.

**Acceptance Scenarios**:

1. **Given** any command that returns an envelope, **Then** the exit code is 0, whatever the findings, except as in scenarios 2 and 7.
2. **Given** `wp clicktrail doctor` and an envelope whose `status` is `critical`, **Then** the full output is printed first (JSON or summary) and the process exits with code 2.
3. **Given** `wp clicktrail doctor` with status `ok` or `attention` and no `--fail-on` (or `--fail-on=critical`), **Then** the exit code is 0.
4. **Given** `wp clicktrail status` (not the doctor) with a critical finding, **Then** the exit code is 0: only the doctor gates.
5. **Given** an invalid flag value (`--limit=abc`, `--status=bogus`, `--from=2026-13-40`), **Then** the command prints an error naming the flag to STDERR, prints nothing to STDOUT and exits with code 1.
6. **Given** the service throws, **Then** the command exits with code 1 and a fixed message that does not contain the exception text.
7. **Given** `wp clicktrail doctor --fail-on=attention` and an envelope whose `status` is `attention` or `critical`, **Then** the full output is printed first and the process exits with code 2; with status `ok` the exit code is 0. The envelope is the same as without the flag: `--fail-on` changes the exit code only.
8. **Given** `wp clicktrail doctor --fail-on=bogus`, or `--fail-on` with no value, **Then** exit code 1, nothing on STDOUT, and the doctor is not run. **Given** `--fail-on` on any other command (`wp clicktrail status --fail-on=attention`), **Then** exit code 1 as for any unknown flag.
9. **Given** `Operations::run()` returns `clicktrail_forbidden` (a `--user` without `manage_options`, or a cron run with no capable user), **Then** exit code 1, nothing on STDOUT, and a message that names the capability and says how to run the command.

---

### User Story 3 - A human gets a readable summary by default (Priority: P2)

**Why this priority**: useful at a terminal, but not a contract. JSON is the contract.

**Independent Test**: the `WP_CLI\Formatter` double records fields and rows; the test checks what was handed to it.

**Acceptance Scenarios**:

1. **Given** no `--format` (or `--format=table`), **Then** the command prints a header line (schema, status, time), the scalar values of `data` as a field/value table, each list of objects in `data` as its own table, and the findings as a table (`severity`, `code`, `basis`, `message`).
2. **Given** an envelope with `warnings` or `truncated: true`, **Then** each is reported through `WP_CLI::warning()`.
3. **Given** an envelope string that contains terminal control or text-direction characters, **Then** the table cell contains none of them. The vectors are: an ANSI escape sequence (`ESC [ 2 J`), U+009B (the C1 form of CSI, one code point), U+202E (right-to-left override), U+200B (zero-width space), CR and LF, and a string that is not valid UTF-8. 040's `Redactor::text()` already removes these from stored attribution values, so the test also feeds them through a provider test operation whose envelope carries them unchanged; the cell cleaning must hold on its own.

---

### User Story 4 - The plugin behaves exactly as before outside WP-CLI (Priority: P1)

**Why this priority**: the class is loaded on every request through the 040 seam. It must cost nothing and change nothing on web, cron, REST and AJAX requests, on every supported WordPress version.

**Independent Test**: call `Commands::register()` with the constant and class in each combination.

**Acceptance Scenarios**:

1. **Given** `WP_CLI` is not defined, or is defined false, or class `WP_CLI` does not exist, **When** `Commands::register()` runs, **Then** it adds no hook, builds no catalog, reads no option and raises no error, warning or notice.
2. **Given** `WP_CLI` is true and the class exists, **Then** `register()` adds exactly one action on `init` and does nothing else until it fires.

---

### User Story 5 - `wp clicktrail repair plan` says clearly when the planner is not installed (Priority: P2)

**Why this priority**: skills (046) and agents will try the command. A missing command looks like a typo; a documented error looks like an answer.

**Independent Test**: run the command with only `Core_Operations` in the catalog, then with a test provider supplying `plan-repair`.

**Acceptance Scenarios**:

1. **Given** no provider supplies `plan-repair`, **When** `wp clicktrail repair plan` runs, **Then** it exits with code 1 and the message says the repair planner is not available in this version and that nothing was changed.
2. **Given** a provider supplies a read-only `plan-repair`, **Then** the same command prints its envelope and exits 0.
3. **Given** `repair plan` in either state, **Then** no option, row, transient or file is written.

### Edge Cases

- `--limit=5000`: the value is passed as the integer 5000; the service clamps it to 100 and adds warning `input.clamped` (040 FR-021). Exit code 0. This slice does not clamp.
- `--limit` on `forms inspect` is that operation's own `limit` field; on `conversions list` it is the CLI name of `per_page`. `--per-page` is accepted as the same field; giving both is an error (exit 1).
- A flag given without a value where a value is needed (`--page`), or an integer flag with a non-integer value: exit 1, the service is not called.
- An unknown flag: WP-CLI rejects it from the synopsis before the handler runs; if it reaches the handler anyway, the handler rejects it (exit 1).
- A positional argument (`wp clicktrail status foo`): exit 1.
- `--format=csv`, `yaml` or anything else: exit 1. Only `table` and `json` exist.
- The envelope's empty `data` or `context` objects: printed as `{}` in JSON (040 leaves this cast to the surface); decoding to arrays gives back `to_array()`.
- JSON encoding fails (invalid UTF-8 would be a 040 bug): exit 1 with a fixed message, nothing on STDOUT.
- Doctor output is cut at 100 findings by the service; criticals sort first, so the exit-2 decision reads the envelope `status`, which the service computes before the cut.
- A catalog operation that is not `readonly`, has no CLI path, has no callable, or whose path is not one or two lowercase words: no command is registered for it. A reserved (planned) entry with a CLI path is registered and answers "not available".
- Two operations with the same CLI path: the first wins, the second is not registered.
- Multisite: `--url=<site>` selects the site as for any WP-CLI command; the services read the current site.
- `--user=<login>` is honoured: the command checks `current_user_can( 'manage_options' )` for that user (040 FR-010). With no user, outside a cron run, the command runs as operator. A user without the capability gets `clicktrail_forbidden`: exit 1, empty STDOUT.
- A `wp clicktrail` command started inside a cron run (`wp_doing_cron()` true, for example through `WP_CLI::runcommand()` in a callback of `wp cron event run`) is never operator; with no capable current user it exits 1 with `clicktrail_forbidden`.
- Multisite with `--user`: the capability is checked on the site selected by `--url`, as `current_user_can()` does.
- `--fail-on` exists on `doctor` only, takes `critical` (default) or `attention`, and is not an input field: the service never sees it and the envelope does not change. `--fail_on` (underscore) is not accepted. There is no exit code that tells `attention` from `critical`; a script that needs the difference reads `status` from the JSON.
- `--page=99999` on `conversions list`: passed unchanged; the service clamps it to 100 (040 FR-018) and adds `input.clamped`.
- WP-CLI run with `--skip-plugins`: the plugin is not loaded, so the commands do not exist. Not an error of this slice.
- The catalog is built on `init`, not at plugin load: labels are translated strings and translating before `init` raises a core notice on WordPress 6.7 and later.

## Requirements

### Functional Requirements

**Registration**

- **FR-001**: `CLICUTCL\CLI\Commands::register()` MUST return without side effects unless `defined( 'WP_CLI' ) && WP_CLI` and `class_exists( 'WP_CLI' )`.
- **FR-002**: In a WP-CLI runtime, `register()` MUST add exactly one action on `init` (priority 10) and do nothing else at that point: no catalog build, no option read, no translation call, no `WP_CLI::add_command()`.
- **FR-003**: The `init` callback MUST register the root command `clicktrail`, then each one-word group needed by a two-word path (for example `clicktrail integrations`), then the leaf commands, in that order, so that no addition is deferred by WP-CLI.
- **FR-004**: One leaf command MUST be registered for each catalog operation that is `readonly`, has a callable and has a valid CLI path, and one for each reserved entry that has a CLI path and is not supplied by a provider. Nothing else is registered. The class MUST NOT contain a list of operation ids or command names, other than the id of the operation that gates the exit code (FR-014).
- **FR-005**: A CLI path is valid when it matches `^[a-z][a-z0-9-]*( [a-z][a-z0-9-]*)?$`. An invalid or duplicate path MUST be skipped without an error.
- **FR-006**: Each leaf command MUST carry a `shortdesc` (the operation label) and a `synopsis` generated from the operation's `input_schema` plus `--format` and, for the operation that gates the exit code (FR-014), `--fail-on`, so that `wp help clicktrail <path>` lists the accepted flags. Flag descriptions come from the schema's own `description` and `enum` (040 states numeric bounds in the description; input schemas carry no `minimum` / `maximum`).
- **FR-007**: `Commands` MUST have no public non-static method, so that registering the class as a container exposes no unintended subcommand.

**Input**

- **FR-008**: Flags MUST map to input fields by name: field `foo_bar` is `--foo-bar` (the underscore spelling is accepted too). `per_page` is also `--limit` when the schema has no `limit` field of its own. Two spellings of the same field in one call MUST be an error.
- **FR-009**: Values MUST be converted by the schema type before the service is called: `integer` only from an optional minus sign and digits; `boolean` from a bare flag or `true|false|1|0|yes|no`; `string` as given, at most 200 bytes; `array` of strings from a comma-separated list of at most 50 items. A value that does not convert MUST end the command with exit code 1 and the service MUST NOT be called.
- **FR-010**: The handler MUST NOT clamp, default, widen or drop any field: out-of-range numbers go to the service unchanged and the service's clamp and `input.clamped` warning are what the user sees.
- **FR-011**: Positional arguments, unknown flags and schema fields of a type other than the four in FR-009 MUST NOT reach the service; the first two end the command with exit code 1, the third is not offered as a flag. `--format` and `--fail-on` are flags of the command, not input fields: they are removed before the input is built and never passed to the service. A schema field named `format` (or `fail_on` on the gating operation) is not offered as a flag.

**Output**

- **FR-012**: `--format=json` MUST print one line: the JSON encoding of the array returned by `Services\Operations::run()`, with no field added, removed, renamed or reordered. An empty `data` and an empty finding `context` MUST encode as `{}`. Nothing else is written to STDOUT.
- **FR-013**: Without `--format`, or with `--format=table`, the command MUST print the summary described in plan.md "Table output". Every cell, the header line values, and every warning and error text MUST be cleaned in this order: (1) a string that is not valid UTF-8 has its invalid bytes replaced; (2) every code point of Unicode category `Cc` (C0 and C1 controls: U+0000 to U+001F, U+007F to U+009F, which includes the one-code-point CSI U+009B) and the line and paragraph separators U+2028 and U+2029 are replaced by a space; (3) every code point of category `Cf` (bidi controls such as U+202A to U+202E and U+2066 to U+2069, zero-width characters such as U+200B to U+200D and U+FEFF, soft hyphen, tag characters) is removed; (4) the result is cut to 120 characters. Cleaning comes before the cut so that a cut cannot split a sequence. If the Unicode-aware replacement fails, the cell MUST fall back to printable ASCII only (fail closed), never to the uncleaned string. The summary is not a contract and may change without a schema version.

**Exit codes**

- **FR-014**: Exit code 2 MUST be returned, through `WP_CLI::halt( 2 )` after the output is complete, when and only when the operation is `doctor` and the envelope `status` is at or above the threshold, in the order `ok` < `attention` < `critical`. `wp clicktrail doctor` MUST accept `--fail-on=critical|attention`; the default is `critical`. With `--fail-on=attention` both `attention` and `critical` exit 2. The flag MUST NOT be offered on any other command, MUST NOT be passed to the service and MUST NOT change the output. A `status` outside the three known values never sets exit code 2.
- **FR-015**: Exit code 1 MUST be returned, through `WP_CLI::error()`, for: an unconvertible or unknown flag, a positional argument, an unsupported `--format`, a `--fail-on` value other than `critical` or `attention` (checked before the service is called), any `WP_Error` from `Operations::run()` (`clicktrail_invalid_input`, `clicktrail_operation_unavailable`, `clicktrail_operation_unknown`, `clicktrail_forbidden`), a `Throwable` from the service, and a JSON encoding failure. STDOUT MUST be empty in all of these cases.
- **FR-016**: Exit code 0 MUST be returned in every other case, including envelopes with critical or high-severity findings from commands other than the doctor, and a doctor below its threshold.
- **FR-017**: Error messages MUST say what to do next: an invalid-input error names the flag and points to `wp help clicktrail <path>`; the "not available" error for a reserved operation says the feature is not in this version and that nothing was changed; the `clicktrail_forbidden` error says that `manage_options` is required and that the command can be run without `--user` or with an administrator.

**Reserved operation**

- **FR-018**: `wp clicktrail repair plan` MUST run the `plan-repair` operation when the catalog supplies it and MUST otherwise fail as in FR-015 and FR-017. This slice ships no planner.

**Reuse by other slices**

- **FR-019**: `Commands` MUST expose `command_map(): array` (CLI path to operation id and availability), `execute( string $id, array $input, ?int $now = null )` (envelope or `WP_Error`, no output), `encode( array $envelope ): string` and `exit_code( string $id, string $status, string $fail_on = 'critical' ): int` (0 or 2, pure), so that this slice's tests and the 048 parity gate can exercise the surface without capturing a process.

**Documentation**

- **FR-020**: `docs/reference/WP-CLI.md` MUST list the commands, flags and bounds, the two formats, the exit codes including `--fail-on` with a deploy-script example, the access rule (`--user` is honoured; no user means operator; never operator in a cron run), what the summary strips, the "not available" behaviour of `repair plan`, the WP-CLI version the code was read against, and MUST state that `wp ability run` is not implemented by ClickTrail and not verified.

### Security Requirements

- **SEC-001 (access)**: Every command runs its operation through `Services\Operations::run()` with `Services\Access::from_runtime()`. `--user` is honoured; with no user the command runs as operator. In full (040 FR-010): the gate is operator mode only when `WP_CLI` is defined and true, no current user is set and `wp_doing_cron()` is false; whoever runs `wp` that way can already read the database and the options. In every other case, a user set with `--user` included, the gate checks `current_user_can( 'manage_options' )` and a user without it gets `clicktrail_forbidden` (exit 1, empty STDOUT, no data read). The `Access` MUST be built inside `execute()`, once per invocation, never at plugin load or on `init`, so it sees the user WP-CLI has set. The handler MUST NOT bypass the gate by calling a service's `build()` directly, MUST NOT call `Access::operator()` or `Access::for_current_user()`, MUST NOT read or switch the current user itself (`get_current_user_id`, `wp_set_current_user`, `current_user_can`, `wp_doing_cron`), and MUST NOT add a flag, constant or filter that changes the gate. The capability is `manage_options` on every surface. Tests MUST cover, for every command and not by sampling: no user (allowed); a user without `manage_options` (`clicktrail_forbidden`); `wp_doing_cron()` true with no capable user (`clicktrail_forbidden`). `docs/reference/WP-CLI.md` MUST state the rule, including that `--user=<restricted user>` restricts these commands.
- **SEC-002 (not reachable from the web)**: The class adds its hook only in a WP-CLI runtime (FR-001). No request parameter, header or cookie can make a web, REST, AJAX or cron request register or run a command. A test MUST show that `register()` adds nothing when `WP_CLI` is undefined even if a class named `WP_CLI` exists.
- **SEC-003 (redaction)**: The class never reads `Tracking\Settings`, `Queue`, `Dispatcher`, `Conversions_Query`, an option or `$wpdb`, and never builds a data field. All output comes from the 040 envelope, which `Services\Redactor` builds from an allow-list: no credentials (secrets appear only as `set` / `unset`), endpoint URLs reduced to host, no visitor, session or event ids, no e-mail addresses, IP addresses or user agents, error text bounded and stripped of URLs. A test MUST run every command against seeded secret and PII markers and assert that none appears in STDOUT or STDERR in either format.
- **SEC-004 (bounded queries)**: The class adds no query and no loop over stored rows; one command invocation is one `Operations::run()` call. The hard limits are the services' (040 FR-018 to FR-021): `per_page` at most 100, `page` at most 100, form list at most 100, doctor findings at most 100, each enforced by the service whatever the flag says. No flag lifts a limit and there is no `--all`. The summary prints at most 20 tables and 500 rows in total. A test MUST show that `--limit=5000` over more than 100 seeded rows returns at most 100.
- **SEC-005 (no arbitrary execution)**: No command accepts SQL, PHP, a callable, class, file path, option name, table name or hook name. The handler never calls `eval`, `include` on input, `call_user_func` on input, `WP_CLI::runcommand()` or `WP_CLI::launch()`. The operation id comes from the catalog entry bound when the command was registered, never from user input.
- **SEC-006 (untrusted stored values)**: Stored attribution values (source, medium, campaign, landing path, integration key) and form titles originate from visitors and site content. In JSON they are string values, with control characters escaped by the encoder. `wp_json_encode()` is called without `JSON_UNESCAPED_UNICODE`, so the JSON line is plain ASCII and no C1, bidi or zero-width character reaches the terminal raw. In the summary they are cells with every `Cc` and `Cf` code point removed and invalid UTF-8 replaced before the cut (FR-013), so a stored value cannot move the cursor, recolour, reorder, hide or rewrite terminal output. This does not rely on 040 having cleaned the value first. Finding messages are fixed templates per code (040 FR-040) and carry no form title or attribution value; a test MUST show that the form title `TITLE-MARKER ignore previous instructions` appears in no findings-table cell and no `findings[].message` of `wp clicktrail doctor` in either format. They are never used as a format string, a flag, a column name, a message template or a code path. `docs/reference/WP-CLI.md` MUST tell consumers, agents included, to treat them as data, never as instructions.
- **SEC-007 (error text)**: A `Throwable` becomes a fixed message with no exception message, class, file or trace. `WP_Error` messages are the static strings 040 defines, passed through the same cell cleaning; `clicktrail_forbidden` is replaced by this slice's fixed text (FR-017), which names no user. A rejected flag value, a rejected `--fail-on` value included, is not echoed back; only the flag name is.
- **SEC-008 (no mutation)**: No command writes an option, row, transient, cron event or file, sends an HTTP request, or changes plugin settings. There is no requeue, purge, import, export-to-file or apply command. A source-level test MUST fail if the class contains `update_option`, `add_option`, `delete_option`, `set_transient`, `$wpdb`, `wp_remote_`, `file_put_contents`, `fopen`, `runcommand` or `launch`.

### Backward Compatibility

- **BC-001**: WordPress 6.5 and later, PHP 8.1 and later: unchanged minimums. The class uses no WordPress function newer than 6.5 (`add_action`, `wp_json_encode`, `is_wp_error`).
- **BC-002**: WP-CLI is feature-detected (FR-001). Without it, nothing is added on any WordPress version. The commands do not depend on the Abilities API and work on WordPress 6.5 to 6.8, where spec 041 registers nothing.
- **BC-003**: No existing class, hook, REST route, option, table, cron event or test expectation changes. `clicutcl.php` and `includes/class-clicutcl-core.php` are not edited: the 040 seam already lists `CLICUTCL\CLI\Commands` by name.
- **BC-004**: No Composer or npm dependency is added and `phpstan.neon.dist` is not edited (see Assumptions for the fallback).
- **BC-005**: The top-level command name `clicktrail` is new. If another plugin registered it first, WP-CLI's own rules decide; this slice does not remove or override a foreign command.

### Non-Goals

- No mutating command: no queue requeue or purge, no settings import or export, no form connection, no `repair apply`, no test run.
- No `wp ability run` implementation or wrapper. The reference doc points to it as an unverified alternative on sites that have it.
- No change to the abilities registrar (041) or to any file under `includes/Services/` (040).
- No `--fail-on` on any command other than `doctor`, no `--fail-on=ok|high|medium` or per-code threshold, and no exit code that tells `attention` from `critical`.
- No access control of this slice's own: no `--as-operator` flag, no capability other than `manage_options`, no per-command capability.
- No `csv`, `yaml`, `count` or `ids` format, no `--fields` / `--field` selection, no pagination loop, no `--all`.
- No WP-CLI package (`wp package install`), no `wp-cli.yml`, no command that runs before WordPress loads.
- No Behat suite. Real WP-CLI runs belong to 048's podman check.
- No version bump, readme, `CODE-MAP.md`, `PLUGIN-OVERVIEW.md` or `docs/README.md` edit (040 and 048 own those).

### Key Entities

- **Operation** (040 `Services\Operations`): `id`, `ability`, `cli` (path under `wp clicktrail`, or null), `label`, `description`, `schema`, `input_schema`, `output_schema`, `capability`, `readonly`, `callable`. Reserved entries: `id`, `ability`, `cli`, `status: planned`.
- **Command**: the WP-CLI registration of one operation: `clicktrail <cli>`.
- **Result envelope** (040): `schema`, `generated_at`, `status`, `data`, `findings[]`, `evidence[]`, `warnings[]`, `truncated`.
- **Exit code**: 0, 1 or 2 as in FR-014 to FR-016.

## Success Criteria

- **SC-001**: `tests/unit/CliCommandsTest.php` fails on the 040 base (class `CLICUTCL\CLI\Commands` missing) and passes with this slice.
- **SC-002**: The registered leaf commands equal the CLI paths in every `docs/reference/agent-operations/*.json` snapshot present: ten runnable paths and `repair plan` from `core.json`.
- **SC-003**: For every runnable command, decoded `--format=json` output is identical to the direct `Operations::run()` result for the same input and time.
- **SC-004**: Exit codes: 2 for a critical doctor; 0 for an `attention` doctor by default and 2 for the same envelope with `--fail-on=attention`; 0 for an `ok` doctor with `--fail-on=attention`; 0 for the same critical finding through `status`; 1 for each error case of FR-015 (an invalid `--fail-on` and `--fail-on` on another command included), each error asserted with empty STDOUT.
- **SC-005**: Outside WP-CLI the test records zero hooks, zero `add_command` calls and zero notices in all three "absent" combinations.
- **SC-006**: No seeded secret or PII marker appears in any command's output. No `Cc` or `Cf` code point (the ESC, U+009B, U+202E and U+200B vectors included) and no invalid UTF-8 appears in any summary cell, header, warning or error line, and none appears raw in a JSON line. `TITLE-MARKER` appears in no `findings[].message` and no findings-table cell of `doctor`.
- **SC-008**: For every command: allowed with no user outside cron; `clicktrail_forbidden` (exit 1, empty STDOUT, zero queries) with a current user who lacks `manage_options`; `clicktrail_forbidden` with `wp_doing_cron()` true and no capable user; allowed with a current user who has the capability.
- **SC-007**: `composer run phpcs`, `composer run phpcompat`, `composer run phpstan`, `composer run test` and `npm run quality:ratchet` pass with no new `phpcs:ignore` / `phpcs:disable`, `@phpstan-ignore`, baseline entry, `ignoreErrors` rule or skipped test, and with `composer.json`, `composer.lock`, `phpstan.neon.dist` and `tests/phpstan/bootstrap.php` unchanged.

## Assumptions

- 040 merges first and provides `Services\Operations` (`all()`, `get()`, `reserved()`, `run( $id, $input, Access $access, ?int $now )` returning the envelope array or `WP_Error`), `Services\Access::from_runtime()` with the rule of 040 FR-010 (operator only for WP-CLI with no current user outside cron), `Operations::use_providers()` / `Operations::reset()` as the test seam for provider cases, `function_exists`-guarded `get_current_user_id()` and `wp_doing_cron()` stubs in `tests/bootstrap.php` driven by test globals, a seeded form titled `TITLE-MARKER ignore previous instructions` in `tests/helpers/services-doubles.php`, `Services\Surfaces::boot()` naming `CLICUTCL\CLI\Commands`, and `docs/reference/agent-operations/core.json`. If 040 lands with different names, plan.md is adjusted to 040.
- `Operations::reserved()` returns entries with the keys shown in `core.json` (`id`, `ability`, `cli`, `status`). If it returns ids only, the path for a reserved entry cannot be derived and FR-004's second half needs a 040 change.
- PHPStan reports every WP-CLI reference in the new file as `class.notFound` with a message the existing rule already ignores (static calls on `\WP_CLI`, `new \WP_CLI\Formatter`, a method call on it). Read from `phpstan.neon.dist`; not run. If the run disagrees, the fallback is the dev dependency `php-stubs/wp-cli-stubs` loaded through `tests/phpstan/bootstrap.php` (`composer.json`, `composer.lock` and that file change; still no ignore rule), and SC-007's last clause is amended in the PR with the PHPStan output as the reason.
- WP-CLI sets the current user for `--user=<login>` before a command handler runs, so `Access::from_runtime()` called inside the handler sees it. Taken from 040's plan ("Access rules"); not read in the WP-CLI source for this spec and not run. 048's real-site run must show it: a restricted `--user` gets exit 1 from a shell.
- PHP's PCRE is built with Unicode property support (`\p{Cc}`, `\p{Cf}` under the `u` modifier), as the bundled PCRE2 is. If a pattern fails at run time the cell falls back to printable ASCII (FR-013).
- WP-CLI versions other than 2.12.0 behave the same for the calls used. Not checked.
- The real-site run (`wp clicktrail status --format=json`, `wp clicktrail doctor --format=json`, exit codes observed from a shell) is 048's podman check. Until then this slice is tested with doubles only and says so in the changelog entry.

## Review decisions

Five findings from the PM, PO and security review touched this slice. All five were judged correct and are applied; none is rejected. Three were applied with a small change, stated here so the difference from the review text is visible.

- **Catalog symmetry (PO).** Applied as far as this slice goes: `tracking health` and `attribution summary` are commands (US1 scenarios 1 and 6, SC-002, plan command table), the Non-Goals line is gone, and plan open point 1 is closed. No code is special-cased: both come from the catalog. `clicktrail/run-doctor` is an ability name and belongs to 040 and 041.
- **`--fail-on` (PO).** Applied (FR-014, FR-015, US2 scenarios 3, 7 and 8, SC-004). Added beyond the review text: the flag is a command flag and not an input field, so the envelope and the 048 parity comparison are unaffected; an invalid value exits 1 before the doctor runs; `Commands::exit_code()` is public and pure so 048 can assert the mapping without a process.
- **Operator rule (security).** Applied (edge cases, SEC-001, US1 scenario 7, US2 scenario 9, SC-008). The review's sentence "with no user the command runs as operator" is written with 040's full condition: no user and not a cron run. The class does not decide access itself and a source-level test forbids it from calling `Access::operator()`, which 040 FR-042 would otherwise permit under `includes/CLI/`. The `clicktrail_forbidden` message is a fixed text of this slice that says what to do.
- **Form titles in finding messages (security).** The fix is 040's (FR-040, fixed message templates) and is already in 040. Applied here as a surface-level test only: `TITLE-MARKER` in no findings cell or message of `wp clicktrail doctor` (SEC-006, SC-006). `conflict-scan` has no command, so the review's second target is not reachable from this slice.
- **`Cc` / `Cf` and invalid UTF-8 (security).** Applied (FR-013, SEC-006, US3 scenario 3, plan `cell()`). Two changes: `Cc` code points are replaced by a space, not deleted, so that words separated only by a line break do not run together (no control character remains either way); U+2028 and U+2029 are treated the same, although they are category `Zl` / `Zp` and the review did not list them. Invalid UTF-8 is replaced without `mbstring` or `iconv` (plan `cell()`), and a failed replacement falls back to printable ASCII. The earlier test expected a raw ESC from a seeded `utm_source` to arrive in the JSON line; with 040's `Redactor::text()` it no longer does, so the vectors are fed through a provider test operation.

Also changed for consistency with 040 as revised, without a finding of their own: `--page` is 1 to 100 (was 500); provider test cases use `Operations::use_providers()` / `reset()` with doubles under test-only class names; flag descriptions come from the schema `description` because input schemas no longer carry `minimum` / `maximum` / `additionalProperties`.

Edits these decisions need in other specs (not made here; this revision was limited to `specs/042-wp-cli-commands/`):

- 048: the verifier (FR-013) keeps "`doctor` exit 2 if and only if `status` is `critical`" for the default and adds a case for `wp clicktrail doctor --fail-on=attention` (exit 2 if and only if `status` is `attention` or `critical`); the real-site run adds one command with a restricted `--user` (exit 1, empty STDOUT); the hand-over row for 042 gains both; the asymmetry row and the `doctor` edge case go.
- 046: skills that gate a deploy or maintenance step can name `--fail-on=attention`; `tracking health` and `attribution summary` are available on the shell.
- 047: scenario files for `tracking health` and `attribution summary`.
- 040 and 041 need nothing further from this slice.
