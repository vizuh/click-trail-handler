# Feature Specification: Cross-surface parity gate and 2.0.0 release integration

**Feature Branches**: four pull requests under this one spec, each green on its own (table "Delivery split"): `048a-surface-parity`, `048b-abilities-toggle`, `048c-real-site-evidence`, `048d-release-2.0.0`.

**Created**: 2026-12-11. **Revised**: 2026-12-11 after the PM / PO / security review (see "Review decisions").

**Status**: Implemented on branch `claude/nice-lamport-gljzqh` on 2026-12-11, verified with unit doubles only. 048a (parity gate extended), 048b (admin toggle and uninstall reset) and 048d (2.0.0 version, changelog path B of FR-029, readme, docs, registry) are done; PHPUnit, PHPCS, PHPStan, the quality ratchet and `npm run smoke`, `test:admin`, `test:quality`, `test:playground`, `test:consent`, `test:attribution` pass locally. 048c's scripts and CI jobs are written but have not run (no container runtime here), so there is no EVIDENCE file and no real-site claim; `phpcompat` and the translation refresh (D19) were not run. 045, 046 and 047 shipped in this tree. Open tasks and deviations: tasks.md "Implementation notes". (Original draft status, before implementation: nothing implemented or run; contracts of 040 to 047 read from their specs.)

**Input**: Release plan for agent readiness, slice 048: "Cross-surface parity gate and 2.0.0 release integration".

**Depends**:

- Hard: 041 (abilities), 042 (WP-CLI), 043 (Site Health), 044 (repair planner). 040 is implied by all four.
- Soft: 045 (attribution dimensions, schema 7), 046 (skills), 047 (Playground lab). None of the three puts a new surface in front of a user of the zip that this slice has to gate. If one is merged when 048d starts, its gates run and its FRs here apply; if not, those FRs are skipped and the release copy makes no claim about it (FR-045).

## Context

Slices 040 to 047 each ship one part of the agent-readiness work and each is tested alone, mostly with doubles: read-only services and an operations catalog (040), abilities (041), `wp clicktrail` commands (042), Site Health (043), a repair planner (044), two attribution dimensions (045), agent skills (046) and a Playground lab (047). None of them proves that the parts agree with each other, none has run on a real WordPress, none has checked an upgrade from a 1.x site, and all of them hand their layout docs, the version and the product copy to this slice.

This slice does five things:

1. **Parity gate** (PHPUnit): for every catalog operation, the ability's execute callback, the WP-CLI JSON output and the direct service call return the same envelope for the same input.
2. **Admin toggle** for the abilities flag that 041 introduced without a control. Default off; off means no ability is registered.
3. **Real-WordPress check** (podman harness in `tools/qa/e2e`): the commands and abilities are exercised on a throwaway site, and an upgrade from a published 1.x version to the working copy is exercised with stored data. A dated EVIDENCE file records what ran, including what was not available.
4. **Release 2.0.0**: version, changelogs, product copy limited to the evidence, layout and security docs, feature matrix, translation catalogs.
5. **Final docs pass** over the files several slices appended to.

### Delivery split

The first draft was one change of 61 tasks. It is now four pull requests. Each has its own tasks and verification in tasks.md.

| PR | Scope | Stories | Requirements | Needs merged |
|---|---|---|---|---|
| **048a** parity gate | one PHPUnit file | US1 | FR-001 to FR-010 | 041, 042, 044 |
| **048b** abilities toggle | admin mapping, settings card, uninstall reset, their tests | US3 | FR-020 to FR-025, FR-043 | 041 |
| **048c** real-site evidence | agent-surfaces harness, upgrade-from-1.x script, two CI jobs, EVIDENCE file | US2, US5, US7 | FR-011 to FR-018, FR-040, FR-041 | 041, 042, 044 |
| **048d** release cut | version, changelogs, readmes, docs, registry and matrix, catalogs, skills re-read | US4, US6 | FR-026 to FR-039, FR-042, FR-044, FR-045 | 048a, 048b, 048c, 043; 045, 046, 047 if they ship |

048b depends only on 041 and should merge directly behind it, so that the flag is without a control for as short a time as possible. Moving the toggle into 041 itself was the other option the review gave; it is not taken here (Review decisions).

Items the earlier slices handed over, and where this spec takes them:

| From | Handed over | Here |
|---|---|---|
| 040 | Catalog is symmetric: ten core operations, each with an ability name and a CLI path (`clicktrail/run-doctor`, `tracking health`, `attribution summary` included) | FR-002: every operation is compared on both surfaces; no per-surface special case |
| 040 | Input schemas carry no `minimum` / `maximum` / `pattern` / `additionalProperties`; `Operations::run()` is the single clamp point | FR-006, FR-016 (asserted, not observed) |
| 040 | Data classification: `list-conversions` and `get-attribution-summary` are personal-adjacent; data read by an agent leaves the site | FR-025, FR-033 |
| 040 | Slice-prefixed lines under `= Unreleased =`; final pass over `SETTINGS-AND-ADMIN.md` and `OPERATIONS-RUNBOOK.md` | FR-030, FR-034 |
| 041 A1, A2, A3 | Core accepts the registration arguments; core's output validation accepts a real envelope; hooks added at plugin load are in time | FR-012 to FR-015 (observed on a real site) |
| 041 | Flag `feature_flags.abilities_enabled`: off registers nothing, on registers every ability with `show_in_rest` true; no admin control | FR-020 to FR-025, FR-043 |
| 041 SEC-003 | What enabling opens, statement (a) to be repeated next to the toggle | FR-025 |
| 042 | Real WP-CLI run, exit codes observed from a shell, `--fail-on=attention`, a restricted `--user` | FR-012, FR-013, FR-017 |
| 043 | Release copy for the Site Health changes; Info section line for `SECURITY-PRIVACY.md` | FR-031, FR-033. The `debug_information` line in `HOOKS-REFERENCE.md` is 043's own edit and is not handed over any more |
| 044 | `CODE-MAP.md`, index, security sentence, matrix row; `core.json` still lists `plan-repair` as reserved; one `SETTINGS-AND-ADMIN.md` line (card ids and control labels are referenced by repair plans) | FR-004, FR-032 to FR-035 |
| 045 (if it ships) | `CODE-MAP.md` entry for `class-interaction-classifier.php`; upgrade-notice wording; four exporter labels for the catalogs | FR-031, FR-032, FR-038 |
| 046 (if it ships) | Layout lines for `skills/`; version-range lower bound; markers on names that are now available; the skills archive is attached at the cut | FR-026 to FR-028 |
| 047 (if it ships) | Index link; a lab EVIDENCE file is cited only if its header names the schema version of the release | FR-032, FR-045 |

## User Scenarios & Testing

### User Story 1 - One operation gives one answer on every surface (Priority: P1) — 048a

A maintainer changes a service, the registrar or the command class. The test suite fails if an ability, a command and the service stop returning the same envelope for the same input, or if a surface exposes something the catalog does not list.

**Why this priority**: skills, scripts and agents are written against "the envelope". If the surfaces drift, each consumer has to learn each surface. It is also the only automated check that nothing mutating or unlisted was registered.

**Independent Test**: `tests/unit/AgentSurfaceParityTest.php`, using `Registrar::ability_args()` (041 FR-015), `Commands::command_map()`, `execute()` and `encode()` (042 FR-019) and `Operations::run()` (040).

**Acceptance Scenarios**:

1. **Given** any catalog operation and any input vector of FR-005, **When** the ability's `execute_callback` is called, **Then** its return value is identical (`assertSame`) to `Operations::run()` for the same id, input and second.
2. **Given** the same operation and input, **Then** `json_decode( Commands::encode( Commands::execute( $id, $input, $now ) ), true )` is identical to the same `Operations::run()` result.
3. **Given** any catalog operation, **Then** it has both an ability name and a CLI path, and the two surface results are identical to each other.
4. **Given** an input that the service rejects (an enum value outside the list, a malformed date), **Then** both surfaces return a `WP_Error` with the same code and the same `data.field`.
5. **Given** the catalog after 044 merged, **Then** `plan-repair` is registrable as ability `clicktrail/plan-repair`, is available at CLI path `repair plan`, is `readonly` in the catalog, carries `annotations.readonly === true` and `annotations.destructive === false`, and every proposal in its envelope has `applies === false`.
6. **Given** the flag is `1` and the registrar has run against the Abilities API doubles, **Then** every recorded ability whose name starts with `clicktrail/` matches exactly one catalog operation, and `clicktrail/run-test` and `clicktrail/apply-repair` are not registered. **Given** the flag is `0`, **Then** nothing is recorded: no category and no ability.
7. **Given** `Commands::command_map()`, **Then** every path maps to a catalog operation or to a reserved entry marked unavailable, and no path maps to `run-test` or `apply-repair`.

---

### User Story 2 - The surfaces are shown to work on a real WordPress (Priority: P1) — 048c

A release engineer runs one script. It starts the throwaway pod, runs the commands, asks WordPress which abilities are registered with the flag off and on, and fails on any mismatch. A dated EVIDENCE file states what ran, on which versions, and what was not available.

**Why this priority**: every earlier slice says "doubles only; 048 owns the real-site evidence". Without this run the release copy cannot claim anything about WordPress or WP-CLI.

**Independent Test**: `tools/qa/e2e/agent-surfaces.sh` (exit 1 on any mismatch), verified by `tools/qa/e2e/verify_agent_surfaces.py`.

**Acceptance Scenarios**:

1. **Given** the pod from `setup.sh`, **When** `wp clicktrail status --format=json` runs, **Then** the exit code is 0, STDOUT is one JSON document with `schema` `clicktrail/status.v1`, and `data` reports the plugin version of the checkout.
2. **Given** the same pod, **When** `wp clicktrail doctor --format=json` runs, **Then** STDOUT is one JSON document with `schema` `clicktrail/doctor.v1` and the exit code is 2 when `status` is `critical` and 0 otherwise. With `--fail-on=attention` the exit code is 2 when `status` is `attention` or `critical`, and the document is the same apart from `generated_at`.
3. **Given** `wp clicktrail status --format=json --user=<a subscriber>`, **Then** the exit code is 1 and STDOUT is empty.
4. **Given** a WordPress with the Abilities API and the default settings (flag `0`), **Then** no `clicktrail/*` ability and no `clicktrail` category is registered, the core abilities list route shows no `clicktrail/*` name to an administrator, and an unauthenticated HTTP request to the same route gets no ability list at all.
5. **Given** the flag is switched on, **Then** the registered `clicktrail/*` names equal the ability names of the catalog snapshots, each has category `clicktrail`, `annotations.readonly === true`, `show_in_rest === true` and `public === false`; the list route includes them for an administrator. Switched off again, they are gone.
6. **Given** the flag is on and an administrator, **When** each registered `clicktrail/*` ability is executed through `WP_Ability::execute()`, **Then** each returns an array (core's own input and output validation passed) whose `schema` equals the catalog's, and the decoded output of the command of the same operation is the same envelope apart from `generated_at` (FR-014).
7. **Given** the flag is on, more than 100 seeded conversions, and `clicktrail/list-conversions` executed through `WP_Ability::execute()` with `per_page: 5000`, **Then** the result is an envelope with exactly 100 rows and a warning `input.clamped`. Core does not reject the input.
8. **Given** the flag is on and a user without `manage_options`, **Then** `WP_Ability::check_permissions()` does not return `true` for any `clicktrail/*` ability. A subscriber's request to the list route is recorded (041 reads from source that a user with `read` can list names and schemas); the subscriber cannot run any of them.
9. **Given** the run finished, **Then** the EVIDENCE file names the WordPress, WP-CLI, PHP and database versions, lists every command with its exit code, and states for `wp ability` and for an MCP adapter one of: not available in this environment (not tested), or available with what was observed.

---

### User Story 3 - A site owner decides whether abilities are reachable (Priority: P1) — 048b

An administrator opens ClickTrail settings, Delivery tab, and sees a card "Automation & agent access" that is not collapsed. It holds one toggle. It is off after install and after upgrade. The text next to it says in plain words what turning it on opens, which data becomes readable, and that WP-CLI works either way.

**Why this priority**: 041 ships the flag with no control, so until this change the only way to turn it on is a hand-made settings request. A new remote surface needs a visible, default-off switch with an honest description before the release is cut.

**Independent Test**: `tests/unit/AbilitiesExposureToggleTest.php` and `tests/unit/UninstallAbilitiesFlagTest.php` (PHP), `tools/qa/abilities-exposure-toggle.test.js` (source contract for the settings app).

**Acceptance Scenarios**:

1. **Given** a fresh install or an upgrade from 1.x, **Then** the unified settings report `delivery.agents.abilities_enabled` as `0`.
2. **Given** a settings save whose payload carries `delivery.agents.abilities_enabled: true`, **Then** `clicutcl_tracking_v2.feature_flags.abilities_enabled` is `1`; with `false` it is `0`.
3. **Given** a settings save that does not send the field, **Then** the stored value is unchanged.
4. **Given** a user without `manage_options` or a request without the settings nonce, **Then** the stored value is unchanged.
5. **Given** WordPress older than 6.9, **Then** the card is shown, the toggle is disabled with a note that the feature needs WordPress 6.9 or later and that the WP-CLI commands work on this site, and nothing else on the screen changes.
6. **Given** the settings app source, **Then** the toggle is rendered in a card with `sectionId` `delivery-agents` that is neither `collapsible` nor `collapsed`, and not inside the `delivery-advanced` card.
7. **Given** the flag is `1` and the plugin is uninstalled with `clicutcl_preserve_data_on_uninstall` returning true, **Then** the stored option is kept with `feature_flags.abilities_enabled` set to `0` and every other key unchanged. **Given** a full uninstall, **Then** `clicutcl_tracking_v2` is deleted (it is in `Installer::UNINSTALL_OPTION_NAMES`).

---

### User Story 4 - Version 2.0.0 is cut with copy that matches the evidence (Priority: P1) — 048d

**Why this priority**: it is the release. Copy that claims MCP support or agent "fixes", that hides a behaviour change, or that leaves out what an upgrading site will see would be false.

**Independent Test**: `tests/unit/ReleaseMetadataTest.php` for the version strings, the upgrade notice and the forbidden phrases; review of the copy against the EVIDENCE file for the rest.

**Acceptance Scenarios**:

1. **Given** the release commit, **Then** the plugin header `Version`, `CLICUTCL_VERSION`, the first release heading of `changelog.txt` and an entry under both `== Changelog ==` and `== Upgrade Notice ==` in `readme.txt` name the same version. The test compares the files with each other and names no version literal for this.
2. **Given** `readme.txt`, **Then** the Upgrade Notice for the current version is at most 300 characters, and the `= 2.0.0 =` notice and changelog entry contain the points of FR-031.
3. **Given** `README.md`, `README.en.md`, `README.pt-BR.md`, `readme.txt` and the 2.0.0 changelog block, **Then** every statement about abilities, WP-CLI, Site Health, repair plans or skills is backed by a named test or by the EVIDENCE file, and nothing states or implies that an MCP adapter, `wp ability run`, or any change-applying operation is supported.
4. **Given** `readme.txt`, **Then** the FAQ has the entry "Can I check ClickTrail from WP-CLI?" (FR-042).
5. **Given** `docs/architecture/CODE-MAP.md` and `PLUGIN-OVERVIEW.md`, **Then** `includes/Services/`, `includes/Abilities/` and `includes/CLI/` are listed and the boot section describes the `Surfaces::boot()` seam; `includes/tracking/class-interaction-classifier.php`, `skills/` and `tools/qa/playground/` are listed if and only if they exist in the merged tree.

---

### User Story 5 - The plugin still works where the Abilities API does not exist (Priority: P2) — 048c

**Why this priority**: the minimum stays WordPress 6.5. The unit suite covers absence with doubles; one real run on a pre-6.9 WordPress turns that into evidence.

**Independent Test**: `CT_E2E_WP_IMAGE=<a WordPress 6.5 to 6.8 image> tools/qa/e2e/agent-surfaces.sh`.

**Acceptance Scenarios**:

1. **Given** a WordPress without `wp_register_ability()`, **Then** the commands behave as in User Story 2, the probe reports the Abilities API as absent and zero abilities with the flag off and on, and no PHP error, warning or notice comes from the plugin.
2. **Given** that run, **Then** the EVIDENCE file has its own section with the WordPress version used. If no such image could be pulled, the section says so and BC-002 stays "unit doubles only".

---

### User Story 6 - Skills name surfaces that exist (Priority: P2) — 048d, only if 046 is merged

**Why this priority**: 046 was written against snapshots before 041, 042 and 044 merged.

**Independent Test**: `tests/unit/AgentSkillsContractTest.php` (046, extended by one assertion).

**Acceptance Scenarios**:

1. **Given** the merged tree, **Then** no `SKILL.md` marks as "not yet available" a name that a snapshot now lists as an operation, and every flag a skill shows for a command exists in that operation's `input_schema` or is `--format` or, on `doctor`, `--fail-on`.
2. **Given** each `SKILL.md`, **Then** the lower bound of `clicktrail-version` is not above `CLICUTCL_VERSION`.

(The first draft's scenario 3, Playground `abilities.json` / `cli.json`, is removed with FR-019.)

---

### User Story 7 - An existing 1.x site upgrades without losing data or settings (Priority: P1) — 048c

Most people who install 2.0.0 already run a 1.x version with stored conversions. A release engineer runs one script that installs a published 1.x version, records conversions with it, replaces the plugin files with the working copy, and checks what an upgrading site owner would check.

**Why this priority**: no other slice exercises this path. 045's database test upgrades a table inside one code version, 047 lists schema upgrades as a non-goal, and the agent-surfaces check installs the working copy fresh.

**Independent Test**: `tools/qa/e2e/upgrade-from-1x.sh` (exit 1 on any failed assertion), verified by `tools/qa/e2e/verify_upgrade.py`.

**Acceptance Scenarios**:

1. **Given** a pod with the baseline version installed from WordPress.org and at least one conversion recorded through the existing browser journey, **When** the plugin directory is replaced by the working copy and one front-end page and one admin page are loaded, **Then** `clicutcl_db_version` equals `Installer::DB_VERSION` of the working copy (7 when 045 is in the release).
2. **Then** no `clicutcl_*` table has fewer rows than before the swap, and the touch-event row count is unchanged.
3. **Then**, when 045 is in the release, every pre-upgrade touch-event row reads `unknown` in the four new columns.
4. **Given** the upgraded site, **When** the same journey submits the form once more, **Then** one more conversion is recorded.
5. **Then** the Conversions screen, requested as the administrator, returns HTTP 200 and lists the rows recorded before the upgrade.
6. **Then** no value of any `clicutcl_*` option that existed before the swap has changed, apart from the allow-list of FR-040 (schema version, readiness and marker options, check timestamps), and `clicutcl_tracking_v2.feature_flags.abilities_enabled` is `0` or absent.
7. **Then** the web-server log of the pod has no PHP fatal error, warning or notice from the plugin for the two page loads.
8. **Given** the run finished, **Then** the EVIDENCE file has a section "Upgrade from 1.x" naming the baseline version, where its zip came from, the schema version before and after, the row counts, and what was not covered.

### Edge Cases

- Clock: the ability callback takes no time argument, so it stamps `generated_at` itself. The parity test pins all three calls to one second (plan.md "Clock bracket") and compares whole envelopes; it does not strip fields.
- Out-of-range numbers (`per_page: 5000`): input schemas declare no numeric bound (040 plan "Input schema keywords", 041 FR-018), so core's validator has nothing to reject and `Operations::run()` clamps on every surface. Both surfaces return the same envelope with `input.clamped`; the parity test asserts it with doubles and the real-site check asserts it through `WP_Ability::execute()` (FR-016). A core rejection there is a failure, not an observation.
- An integer input with no upper bound (`inspect-form` `form_id`): 5000 is a valid value and is not clamped. The parity test compares whatever the service returns on both surfaces and does not expect a warning for it.
- `plan-repair` is listed under `reserved` in `core.json` and under `operations` in `repair.json`. The effective catalog is the union of `operations` over all snapshots; `reserved` means "not supplied by this provider".
- Access: an ability always checks `current_user_can()` (041 FR-014, never operator mode); a command with no user outside cron runs as operator, and with `--user` checks that user (040 FR-010). So "no capability" denies the ability, and denies the command only when a user is set. The gate asserts each case explicitly instead of calling it a mismatch.
- Flag off on a real site: there is nothing to execute. All ability observations (annotations, execution, clamping, permissions) are made with the flag on; the flag-off probes assert absence.
- The flag is one switch for core REST and for every other consumer of the Abilities API in the same PHP process (041 SEC-003 c). The toggle text says so; the harness cannot observe a third-party consumer and the EVIDENCE file says that.
- The pod's WordPress image is a floating tag. The EVIDENCE file records the version that actually ran; the script does not assume one.
- `wp ability` may or may not exist in the WP-CLI of the pod. Its absence is a recorded fact, not a failure.
- No MCP adapter is installed by the harness. The EVIDENCE file says "not installed, not tested"; the script never installs one.
- The doctor on a fresh pod may be `critical` (exit 2) or not. Both are valid; the exit code must match the envelope.
- A site that had the flag on before the toggle existed (set by a hand-made request): the toggle shows on. No migration resets it. Only a preserve-data uninstall does (FR-043).
- Multisite: the flag is per site, in `clicutcl_tracking_v2`, like the other feature flags. No network-level control is added. The uninstall reset runs per site, like the rest of `uninstall.php`.
- Upgrade baseline: `readme.txt` says `Stable tag: 1.16.0`, the handover of 2026-12-11 says WordPress.org serves 1.15.0, and the repository has no `v1.16.0` tag. Whether WordPress.org can deliver a 1.16.0 zip was not checked. The script takes the baseline version as a parameter and records where the zip came from (FR-040).
- Upgrade context: a WP-CLI process is itself a context in which the installer may run. The upgrade script therefore runs no `wp` command between the file swap and the two page loads, so that the schema version it asserts was reached by web requests.
- Schema 5 to 7: 1.15.0 has `DB_VERSION` 5; `main` has 6; 045 adds 7. Rows written by the baseline have NULL in the schema-6 columns. Whether the Conversions screen lists such rows is what scenario 5 of User Story 7 finds out; a failure there is a release blocker and belongs to the slice that owns the query.
- Translation: new strings added by 040 to 045 and by this slice are English until the catalogs are refreshed; a missing translation falls back to English and is not a contract (`message` is not part of the envelope contract).

## Requirements

### Functional Requirements

**Parity gate (048a)**

- **FR-001**: `tests/unit/AgentSurfaceParityTest.php` MUST iterate `Services\Operations::all()` and contain no list of operation ids, ability names or CLI paths of its own, other than the three names it asserts about by name (`plan-repair`, `run-test`, `apply-repair`) and the one contract case of FR-006 (`list-conversions`, `per_page`).
- **FR-002**: Every catalog operation MUST have both an ability name and a CLI path; an operation that lacks either fails the test. For each operation and each input vector of FR-005, the test MUST compare, with `assertSame`, the direct result of `Operations::run()` with (a) the ability `execute_callback` result and (b) the decoded `Commands::encode( Commands::execute() )` result.
- **FR-003**: Envelopes MUST be compared whole. The test MUST NOT remove, mask or normalise any field, `generated_at` included.
- **FR-004**: The effective catalog MUST equal the union of `operations` in every `docs/reference/agent-operations/*.json` (ids, ability names, CLI paths, `readonly`, `capability`), and an id listed under `reserved` in one snapshot and under `operations` in another counts as available. No snapshot file is edited by this slice.
- **FR-005**: Input vectors per operation, derived from its `input_schema`: the empty input; the `default` (or `1`) for each `integer` property; `5000` for each `integer` property; `true` for each `boolean` property; one value outside each `enum`; `'not-a-date'` for each string with `format: date`. Properties of other types get the empty input only. The builder reads no `minimum` or `maximum` (the catalog has none).
- **FR-006**: Whatever the service does with a vector, both surfaces MUST do the same: the same envelope including any `input.clamped` warning, or a `WP_Error` with the same code and `data.field`. One contract case is named: `list-conversions` with `per_page: 5000` over more than 100 seeded rows returns exactly 100 rows and the warning `input.clamped` on both surfaces.
- **FR-007**: The test MUST assert that every operation is `readonly`; that no catalog `input_schema` contains `minimum`, `maximum`, `pattern` or `additionalProperties` at any depth; that every `Registrar::ability_args()` result has `annotations.readonly === true`, `destructive === false`, `idempotent === true` and `meta.public === false`; and that `meta.show_in_rest` equals the `$exposed` argument.
- **FR-008**: With the flag stored as `1`, after `Registrar::register_category()` and `register_abilities()` run against the Abilities API doubles, the recorded `clicktrail/*` ability names MUST equal the set of ability names of registrable catalog operations. A recorded name with no catalog entry, a reserved name with no provider, or `run-test` / `apply-repair` on either surface MUST fail the test. With the flag stored as `0` (and with the option absent), the same two calls MUST record no category and no ability.
- **FR-009**: With the capability denied, the ability `permission_callback` MUST return `false`, the ability execute path MUST return `clicktrail_forbidden`, and `Commands::execute()` MUST return `clicktrail_forbidden` too (`WP_CLI` is undefined in the unit process, so `Access::from_runtime()` is not in operator mode); with `Access::operator()` the same operation MUST return an envelope. All four are asserted.
- **FR-010**: With secret and PII markers seeded in every source the services read (as in 040's redaction test), no marker may appear in the encoded output of any surface.

**Real-WordPress check (048c)**

- **FR-011**: `tools/qa/e2e/agent-surfaces.sh` MUST start the pod with the existing `setup.sh`, run through `wp.sh`, tear the pod down on exit, write its raw outputs to `$CT_E2E_OUT`, and exit non-zero when `verify_agent_surfaces.py` reports a mismatch. It MUST capture STDOUT, STDERR and the exit code of each command separately.
- **FR-012**: It MUST seed more than 100 conversions through a fixture file (plan.md), create one subscriber, and run: every command of `Commands::command_map()` with `--format=json`; `wp clicktrail doctor --fail-on=attention --format=json`; `wp clicktrail conversions list --limit=5000 --format=json`; one invalid call (`--limit=abc`); `wp clicktrail status --format=json --user=<the subscriber>`; and `wp help clicktrail`.
- **FR-013**: The verifier MUST assert: each successful command printed exactly one JSON document whose `schema` matches the snapshot; `status` exit 0; `doctor` exit 2 if and only if its `status` is `critical`; `doctor --fail-on=attention` exit 2 if and only if its `status` is `attention` or `critical`; the invalid call exit 1 with empty STDOUT; the subscriber call exit 1 with empty STDOUT; `--limit=5000` returned exactly 100 rows and the warning `input.clamped`; `repair plan` returned `clicktrail/repair-plan.v1` with exit 0; every CLI path of every snapshot was exercised.
- **FR-014**: A probe run inside WordPress MUST report, once with the flag off, once on, once off again: whether `wp_register_ability` exists; every registered ability whose name starts with `clicktrail/` with its category, annotations, `show_in_rest` and `public`; whether a `clicktrail` category is registered; the administrator's view of the core abilities list route; and, with the flag on only: the result of `execute()` per ability as an administrator, the result of `check_permissions()` per ability with no user and as the subscriber, and the subscriber's view of the list route and of one run request. The verifier MUST assert acceptance scenarios 4 to 8 of User Story 2. For each operation the ability envelope and the command envelope MUST be equal after removing `generated_at` and replacing each `evidence[].as_of` that equals that envelope's own `generated_at` (evidence stamped with the time of the read); these are exempt here, and only here, because the two calls are separate processes. An `as_of` holding any other time is compared. For `clicktrail/get-status`, `data.feature_flags.abilities_enabled` is asserted separately (true in the ability run, false in the command run, which runs with the flag off) and then left out of the comparison. *(Changed 2026-12-11: the first real-WordPress CI run showed that read-time `as_of` values and the flag differ between the runs by design; removing `generated_at` alone could never pass.)*
- **FR-015**: The check MUST record every `_doing_it_wrong()` notice raised while the plugin's abilities are registered, and the verifier MUST fail on any that names a `clicktrail/` ability or the `clicktrail` category.
- **FR-016**: With the flag on, the probe MUST call `clicktrail/list-conversions` through `WP_Ability::execute()` with `per_page: 5000`. The verifier MUST assert that the result is an envelope, that it holds exactly 100 rows, that its `warnings` contain `input.clamped`, and that it equals the `--limit=5000` command output apart from `generated_at` and read-time `as_of` values (FR-014). A `WP_Error` from core's input validation fails the run; the fix then belongs to the catalog schema (040), in its own commit.
- **FR-017**: `tools/qa/e2e/EVIDENCE-<YYYY-MM-DD>-agent-surfaces.md` MUST be written from actual runs and MUST state: date, commit, how to reproduce; WordPress, WP-CLI, PHP and database versions as reported by the pod; each command with exit code; the ability list with the flag on and its absence with the flag off; the REST observations (administrator, subscriber, anonymous) with the flag off and on; the clamp result; whether `wp ability` exists in that WP-CLI and, if it does, what its own help says and what one attempt returned; whether any MCP adapter plugin or class was present (the harness installs none); the "Upgrade from 1.x" section of FR-041; and a "not verified" list. If no run happened, the file is not written and the release does not proceed (SC-003).
- **FR-018**: `.github/workflows/e2e-attribution.yml` MUST gain two jobs, one running `agent-surfaces.sh` and one running `upgrade-from-1x.sh`, on the same triggers and runner as the existing job, each with `permissions: contents: read`, no `continue-on-error`, and no change to the existing job.

**Playground scenarios**

- **FR-019**: Removed. The first draft asked for `tools/qa/playground/scenarios/abilities.json` and `cli.json`. 047 FR-003 allows exactly one fixed `runPHP` line that calls `Operations::run()`, so its format cannot express an ability call or a WP-CLI call without widening 047's validator, and the podman harness of User Story 2 already exercises both surfaces on a real WordPress. This slice adds no file under `tools/qa/playground/`.

**Admin toggle and flag lifecycle (048b)**

- **FR-020**: `Admin::get_unified_admin_settings()` MUST return `delivery.agents.abilities_enabled` (`0` or `1`) from `feature_flags.abilities_enabled`.
- **FR-021**: `Admin::save_unified_admin_settings()` MUST map that field to the flag through the existing `sent_fields()` helper, so that a payload without the field keeps the stored value.
- **FR-022**: The settings app MUST render the toggle in its own card on the Delivery tab: `sectionId` `delivery-agents`, title "Automation & agent access", not collapsible and not collapsed, placed before the "Advanced delivery controls" card. The card MUST hold exactly one control, the static text of FR-025 and one link. No other control is added anywhere.
- **FR-023**: The settings app config MUST carry `environment.abilities_api` (`bool`, `function_exists( 'wp_register_ability' )`); when false the toggle is disabled and its help text says that WordPress 6.9 or later is required and that the WP-CLI commands work on this site.
- **FR-024**: The default MUST stay `0` on install and on upgrade. No code path other than a settings save by a user with `manage_options` may set it to `1`: no filter, constant, query parameter, CLI command or ability.
- **FR-025**: The label MUST be "Allow remote read-only access through the WordPress Abilities API". The text in the card (wording in plan.md "Admin toggle") MUST state, without the words "MCP" or "AI client":
  - that it is off by default and that nothing can be changed through these operations;
  - that when on, any logged-in user can see that the operations exist, and only administrators can run them, for example with an Application Password, and that this includes every Application Password of every administrator (041 SEC-003 a);
  - that when on, other plugins on the site that use the Abilities API can offer the same operations to their own clients (041 SEC-003 c);
  - what the operations return: diagnostics, conversion lists and attribution data (source, medium, campaign), never secrets or visitor IDs;
  - that data returned to an agent leaves the site for the agent host and its model provider, and that order numbers (`include_order_id`) should not be requested by third-party agents;
  - that the WP-CLI commands (`wp clicktrail …`) work whether it is on or off;
  - that uninstalling with data preserved turns it off again (FR-043).
  The card MUST link to the public GitHub copy of `docs/reference/ABILITIES.md`, because `docs/` is not in the plugin zip. Every statement about who can list and who can run MUST match what FR-014 observed before the release is cut; a mismatch is fixed in the string (tasks.md, 048d).
- **FR-043**: `uninstall.php`, when `clicutcl_preserve_data_on_uninstall` returns true, MUST set `feature_flags.abilities_enabled` to `0` in the stored `clicutcl_tracking_v2` option of each site and change nothing else in it; when the flag is absent or already `0` the option MUST NOT be written. A full uninstall keeps deleting the option (`Installer::UNINSTALL_OPTION_NAMES` contains `clicutcl_tracking_v2`; a test asserts that it does). `tests/unit/UninstallAbilitiesFlagTest.php` covers the three cases, and `tests/unit/UninstallCompletenessTest.php` passes unedited.

**Upgrade path (048c)**

- **FR-040**: `tools/qa/e2e/upgrade-from-1x.sh` MUST, in a pod of its own:
  1. start WordPress without the working copy mounted and install `click-trail-handler` at the baseline version (`CT_E2E_UPGRADE_FROM`, default `1.15.0`; 1.16.0 was never published) from WordPress.org with `wp plugin install --version`; when WordPress.org does not serve that version, use the zip named by `CT_E2E_UPGRADE_ZIP`, and fail with a clear message when neither is available;
  2. apply the fixture settings of `setup.sh` and record at least one conversion through the existing browser journey (the form flow is required; an order flow is recorded only if it was run);
  3. snapshot every option whose name starts with `clicutcl_`, the row count of every table whose name contains `clicutcl_`, and the `id` list of the touch-event rows;
  4. replace the plugin files with the working copy without running an activation step, and run no `wp` command until step 5 is done;
  5. request one front-end page and, signed in as the administrator, one admin page;
  6. take the same snapshots again, submit the form once more through the same journey, request the Conversions screen as the administrator, and hand everything to `verify_upgrade.py`.
  The verifier MUST assert acceptance scenarios 1 to 7 of User Story 7. Options allowed to differ: `clicutcl_db_version`; the readiness and marker options the installer writes (`clicutcl_db_ready`, `clicutcl_*_table_ready`, `clicutcl_*_checked_at`, `clicutcl_touch_events_provenance_ready`, `clicutcl_db_upgrade_attempt`); and options that did not exist before the swap. Any other difference, a key added inside an existing settings array included, MUST be listed by name in the verifier output and fails the run unless plan.md names it with the code that adds it.
- **FR-041**: The result MUST be recorded in the EVIDENCE file of FR-017 under "Upgrade from 1.x": baseline version and zip source, schema version before and after, row counts before and after, the option differences found, the Conversions screen result, and what was not covered (other baselines, multisite, large tables, WooCommerce orders if no order was seeded). The release needs one passing run from the version WordPress.org serves at the cut and, when that is not the newest GitHub release, one from the newest GitHub release as well. Without them the release does not proceed (SC-003).

**Skills (048d, only if 046 is merged)**

- **FR-026**: Every `skills/clicktrail-*/SKILL.md` (nine in 046 as revised) and `skills/README.md` MUST be re-read against the merged snapshots, `docs/reference/WP-CLI.md` and `docs/reference/ABILITIES.md`: ability names, CLI paths, flags, exit codes. "Not yet available" markers MUST be removed from names a snapshot now lists as an operation and kept on `run-test` and `apply-repair`.
- **FR-027**: `tests/unit/AgentSkillsContractTest.php` MUST gain one assertion: the lower bound of each skill's `clicktrail-version` is less than or equal to `CLICUTCL_VERSION`. No existing assertion in that file is removed or weakened.
- **FR-028**: `skills/README.md` MUST state the plugin version the skills were checked against and link to the EVIDENCE file for what was and was not run. Skills stay out of the WordPress.org package. The skills archive 046 builds (`clicktrail-skills-2.0.0.zip`) is attached at the cut by the maintainer, as `RELEASING.md` says after 046.

**Release (048d)**

- **FR-029**: Version decision, recorded here so that it is made once:
  - The agent-readiness release is **2.0.0**. 043, 045, 046 (version range `>=2.0.0 <3.0.0`) and 047 are written against that number.
  - **Path A (preferred): cut 1.17.0 from the current `= Unreleased =` block before 040 merges.** That block holds non-agent work, including one behaviour change (`lifecycle/update` returns 403 `lifecycle_disabled` while the setting is off), the Woo `Source` column change, the order-coverage Site Health test and database schema 6. This is a maintainer action on `main` and is not part of any 048 pull request. 2.0.0 then contains only 040 to 048, and the first sentence of its changelog entry and of its Upgrade Notice is: "No breaking changes: settings, forms and tracking keep working as before."
  - **Path B (if 1.17.0 was not cut when 048d starts):** 2.0.0 also contains that block. The sentence above would be false and is not used. The Upgrade Notice and the changelog entry instead start by naming the lifecycle change (FR-031), and BC-003 lists it.
  - Known cost of the number, either path: agency dashboards (MainWP, ManageWP and similar) and many operators hold back major versions for manual review, and some never show the Upgrade Notice. The changelog entry therefore carries the same first sentence as the notice, since the changelog is what those tools show.
  - `clicutcl.php` MUST say `2.0.0` in the header `Version` and in `CLICUTCL_VERSION`. No other constant changes.
- **FR-030**: `changelog.txt` MUST rename `= Unreleased =` to `= 2.0.0 =` (the file's heading format, as in `= 1.16.0 =`). The slice-prefixed lines of 040 to 047 are rewritten into release copy, grouped, with the prefixes removed and no fact dropped; this slice's own lines are added. On path B every other existing line is kept as it is and the lifecycle `Security:` line is first. No empty `= Unreleased =` heading is left above it.
- **FR-031**: `readme.txt` MUST gain `= 2.0.0 =` under `== Changelog ==` and under `== Upgrade Notice ==`.
  - The Upgrade Notice MUST be at most 300 characters (the limit WordPress.org recommends; the update screen shows it) and MUST say: read-only WP-CLI commands are added; Site Health shows additional ClickTrail checks; remote (REST) access is off by default; the conversions table is updated and large sites should back up first (only when the release changes the schema: 045 shipped, or path B); and that no setting changes. Path A wording and path B wording are fixed in plan.md "Upgrade notice"; both fit the limit.
  - The changelog entry MUST start with the first sentence of FR-029 (path A) or with the lifecycle change (path B), and MUST include: a Site Health line naming the visible effect (five existing ClickTrail tests are now listed on the Site Health screen, five new tests change the status count and the dashboard widget, the cache test also reports NitroPack, SiteGround Optimizer and W3 Total Cache; wording from 043's PR); the WP-CLI commands; the abilities and their default-off switch; repair plans as proposals; and, when 045 shipped, the schema change with "conversions keep being recorded during the update".
  - `Stable tag` follows `RELEASING.md` step 1: it changes to `2.0.0` only if the maintainer declares this build a WordPress.org release candidate; otherwise it is left as it is (open question 1).
- **FR-042**: `readme.txt` MUST gain the FAQ entry "Can I check ClickTrail from WP-CLI?". It lists the `wp clicktrail` commands of the snapshots, says that `--format=json` prints one JSON document, gives the exit codes (0 success, 1 error, 2 a `doctor` run at or above its `--fail-on` level), says that the commands only read, and links to the GitHub copy of `docs/reference/WP-CLI.md`, because `docs/` is not in the zip. A test compares the command paths in the entry with the snapshots.
- **FR-044**: `tests/unit/ReleaseMetadataTest.php` MUST assert, without naming the current version as a literal:
  - header `Version` = `CLICUTCL_VERSION` = first `= x.y.z =` heading of `changelog.txt` (an `= Unreleased =` heading above it is tolerated) = an entry under `== Changelog ==` and under `== Upgrade Notice ==` in `readme.txt`;
  - `Requires at least: 6.5` and `Requires PHP: 8.1` in `clicutcl.php` and `readme.txt`;
  - the Upgrade Notice of the current version is at most 300 characters;
  - none of the phrases of FR-037 occurs in `readme.txt`, `README.md`, `README.en.md`, `README.pt-BR.md`, the newest release block of `changelog.txt`, and `dist/releases/<version>/CHANGELOG.md` when that file exists;
  - the FAQ entry of FR-042 exists and names exactly the snapshot CLI paths (when `docs/reference/agent-operations/` exists).
  One method concerns 2.0.0 by name and is never edited at a later bump: once `CLICUTCL_VERSION` is 2.0.0 or higher, the `= 2.0.0 =` block of `changelog.txt` MUST exist and start with the path A sentence or name `lifecycle_disabled`, and the `= 2.0.0 =` Upgrade Notice, while `readme.txt` still carries it, MUST contain "WP-CLI", "Site Health" and "off by default".
- **FR-032**: `docs/architecture/CODE-MAP.md` and `docs/architecture/PLUGIN-OVERVIEW.md` MUST list the new namespaces and files (Services, Abilities, CLI, `docs/reference/agent-operations/`, and each of `class-interaction-classifier.php`, `skills/`, `tools/qa/playground/` that exists) and describe the boot seam. `docs/README.md` MUST index `APPLICATION-SERVICES.md`, `ABILITIES.md`, `WP-CLI.md`, `REPAIR-PLANS.md`, `AGENT-SKILLS.md`, the snapshots and the Playground reference doc, each only if the file exists in the merged tree.
- **FR-033**: `docs/guides/SECURITY-PRIVACY.md` MUST gain a section "Agent and automation access" covering: read-only scope; the capability on each surface and the WP-CLI operator rule (no user outside cron; `--user` is honoured); what the redactor removes; query bounds; the flag, its default, that off registers nothing, and what "on" opens (041 SEC-003 a to d, with what FR-014 observed); that the flag survives deactivation, is deleted by a full uninstall and is reset to off by a preserve-data uninstall (FR-043); that stored attribution values are untrusted data; that repair plans are proposals and a plan is not an approval; the Site Health Info section and what it leaves out; what is not provided (mutation, MCP server, external AI services). It MUST also say, with the classification table of `APPLICATION-SERVICES.md` (040 FR-038) as its source: "Data returned to an agent leaves the site for the agent host and its model provider. `list-conversions` and `get-attribution-summary` are personal-adjacent; the other operations return operational data. `include_order_id` should not be used with third-party agents."
- **FR-034**: `docs/guides/SETTINGS-AND-ADMIN.md` MUST document the card and the toggle (location, option path, default, WordPress requirement, the uninstall reset), replace 041's "no UI yet", and carry 044's line that card ids (`sectionId`) and control labels are referenced by repair plans. `docs/reference/REST-API.md` (041's section) MUST say where the flag is set and what the run observed. `docs/reference/ABILITIES.md` and `docs/reference/WP-CLI.md` MUST replace "unit doubles only; no real-site run yet" with a pointer to the EVIDENCE file and its date, and `ABILITIES.md` MUST state the clamp result as a tested fact. `docs/guides/OPERATIONS-RUNBOOK.md` MUST gain a pointer to `wp clicktrail doctor` and `--fail-on`. This slice does the final pass over `SETTINGS-AND-ADMIN.md` and `OPERATIONS-RUNBOOK.md` after the other slices' subsections merged (040 tasks.md). `docs/reference/HOOKS-REFERENCE.md` is not edited: 043 adds the `debug_information` line itself.
- **FR-035**: `config/feature-registry.json` MUST gain feature entries for the agent surfaces with `docs_target` and `smoke_test_ids`, and `config/feature-test-matrix.json` and `docs/guides/FEATURE-TEST-MATRIX.md` the matching rows, so that `npm run smoke` passes (it requires every matrix id to be referenced by the registry). Evidence patterns point at files that exist in the merged tree.
- **FR-036**: `README.en.md` and `README.pt-BR.md` MUST describe the new surfaces in the same terms in both languages, and `README.md` (the GitHub landing page) MUST carry a short statement of the same, all within FR-037.
- **FR-037**: Product copy (`readme.txt`, `README.md`, `README.en.md`, `README.pt-BR.md`, the 2.0.0 block of `changelog.txt`, and the `dist/releases/2.0.0/CHANGELOG.md` the maintainer copies from that block) MUST NOT use: "MCP" as a supported feature, "AI fixes", "auto-repair", "self-healing", "agent can change", their Portuguese equivalents listed in plan.md, or any wording that says a repair is applied. Where MCP or `wp ability run` is mentioned at all, the same sentence says it was not tested.
- **FR-038**: The translation catalogs MUST be refreshed following `docs/guides/TRANSLATIONS.md`: POT regenerated from source, `de_DE` and `pt_BR` merged, `.mo` and JavaScript JSON recompiled, with no fuzzy entry shipped. Strings left untranslated are listed in the PR.
- **FR-039**: `AGENTS.md` "Repository Map" MUST list `skills/` and `tools/qa/playground/`, each only if it exists.
- **FR-045**: Soft dependencies. When 048d starts, for each of 045, 046 and 047: if it is merged, its own gates are part of SC-006 and the FRs that name it apply (045: the schema lines of FR-031, FR-032 and FR-038; 046: FR-026 to FR-028; 047: its index link in FR-032, and its EVIDENCE file is cited only if the header names the schema version of the release). If it is not merged, those FRs are skipped, and `readme.txt`, the readmes and the changelog MUST NOT mention interaction or origin dimensions, skills or the Playground lab respectively. Which of the three shipped is stated in the PR and in the Status line.

### Security Requirements

- **SEC-001 (capability)**: This slice adds no new way to reach an operation. The toggle is read and written only inside `Admin` paths that already require `manage_options` and the `clicutcl_admin_settings` nonce; a test MUST show a save without either leaves the flag unchanged. The parity gate (FR-009) and the real-site check (User Story 2, scenario 8) MUST show that an ability cannot run without the capability, and the real-site check MUST show that a command with a restricted `--user` exits 1. WP-CLI with no user is an operator context; `SECURITY-PRIVACY.md` says so.
- **SEC-002 (default and lifecycle of the flag)**: After install and after upgrade no `clicktrail/*` ability is registered, listed or runnable. This is asserted with doubles (FR-008), observed on a real site (FR-014) and observed after an upgrade from 1.x (FR-040). The flag has exactly one writer that can turn it on (FR-024) and one that can only turn it off (FR-043), so that a site uninstalled with data preserved and reinstalled later does not come back with abilities registered.
- **SEC-003 (redaction)**: No new output field is created by this slice. FR-010 asserts the seeded secret and PII markers on every surface. The harness outputs kept as evidence come from throwaway sites with fixture data only (`admin` / `example.test`, a fixture webhook secret); the EVIDENCE file MUST NOT contain a credential, token, real hostname, e-mail address or IP address of a real site, and both verifiers MUST fail if the fixture secret set by `setup.sh` (`e2e-secret`) or the fixture endpoint path appears in any captured output. The option snapshots of FR-040 are compared inside the verifier and are not copied into the EVIDENCE file; only option names and "changed / unchanged" are.
- **SEC-004 (bounded queries)**: No query is added. The gate asserts that out-of-range input is handled identically on both surfaces (FR-006) and the real-site check asserts exactly 100 rows for `--limit=5000` and for `per_page: 5000` (FR-013, FR-016). The harness runs a fixed list of commands; it has no loop over site data.
- **SEC-005 (no arbitrary SQL or PHP)**: No surface gains an input that is SQL, PHP, a callable, a file path, an option name or a hook name; the gate fails on any catalog `input_schema` property whose type is not `integer`, `boolean`, `string` or `array` of strings. The harness itself uses `wp eval-file`, `wp option` and `wp db query` inside the throwaway pod, as the existing harness does; that is test tooling under `tools/`, is not shipped, and is not offered to agents. Skills keep their ban on `wp eval`, `wp db query` and option writes (046), re-run in this slice when 046 is merged.
- **SEC-006 (untrusted stored values)**: Stored attribution values and form titles stay data on every surface. The parity vectors MUST include a stored `utm_source` that contains an ANSI escape sequence, a line that reads like an instruction, and an HTML tag, and assert that the three surfaces return it as the same JSON string and that it changes no field other than the one it is stored in. `SECURITY-PRIVACY.md` and the readmes tell consumers, agents included, to treat these values as data.
- **SEC-007 (no mutation)**: The gate fails if any catalog operation is not `readonly`, if any ability lacks the read-only annotations, or if `run-test` or `apply-repair` appears on a surface (FR-007, FR-008). This slice adds no operation.
- **SEC-008 (admin output)**: The card's title, label, text and link are static translated strings and one static URL; no stored value is rendered in the card. PHP values sent to the settings app go through the existing localisation call. The link opens with `rel="noopener noreferrer"`.
- **SEC-009 (CI)**: Each new workflow job has `permissions: contents: read`, checks out with `persist-credentials: false`, uses no secret, and adds no third-party action. The upgrade job downloads one plugin zip from WordPress.org inside the pod, as `setup.sh` already does for Contact Form 7.
- **SEC-010 (data leaving the site)**: The card text (FR-025), `SECURITY-PRIVACY.md` (FR-033) and the readmes say that output read by an agent goes to the agent host and its model provider, name the two personal-adjacent operations, and advise against `include_order_id` with third-party agents. No control is added for it; it is disclosure.

### Backward Compatibility

- **BC-001**: Minimums stay WordPress 6.5 and PHP 8.1 (`Requires at least`, `Requires PHP` unchanged in `clicutcl.php` and `readme.txt`).
- **BC-002**: On WordPress 6.5 to 6.8 nothing is registered with the Abilities API, the commands work, and the card is visible with the toggle disabled. `function_exists( 'wp_register_ability' )` is the only detection used. Covered by doubles in 041 and by User Story 5 when an image is available.
- **BC-003**: What an upgrading site will notice in 2.0.0:
  - No option is renamed or removed, no REST route, hook, cookie or `ct_*` field changes, and no stored setting changes value (observed by FR-040).
  - Site Health (043): five existing ClickTrail tests become visible on the Site Health screen, five new tests change the status count and the dashboard "Site Health Status" widget, and the cache test also reports NitroPack, SiteGround Optimizer and W3 Total Cache.
  - Database (when 045 ships): schema 7 adds four columns with `unknown` defaults; conversions keep being recorded while the update is pending.
  - Path B only (FR-029): `POST /clicutcl/v2/lifecycle/update` returns 403 `lifecycle_disabled` while "Enable lifecycle endpoint" is off, so a CRM that posts updates to a site with the setting off starts failing until the setting is turned on. This is the one behaviour change of the release. Path B also brings schema 6 and the other lines of the block.
  The version is 2.0.0 because the release adds a major capability area. On path A nothing breaks and the copy says so in its first sentence; on path B the copy names the lifecycle change first and does not say that nothing breaks.
- **BC-004**: `tests/unit/AdminSettingsPartialSaveTest.php` passes unedited: its full payload does not send the new field, and an unsent field keeps its stored value.
- **BC-005**: Adding entries to `config/feature-registry.json` (a shipped file) MUST NOT change any existing entry or any code path that reads adapters or destinations from it; the PHP suite passes unedited.
- **BC-006**: The existing E2E job and scripts are unchanged except for one optional environment variable in `setup.sh` whose default is the current image (plan.md). `upgrade-from-1x.sh` creates its own pod and does not change `setup.sh` or `wp.sh`.
- **BC-007**: A preserve-data uninstall now changes one stored value (the flag, to `0`) where it changed none before. Nothing else in a preserved option changes, and a site that never turned the flag on sees no write (FR-043).

### Non-Goals

- No `run-test` or `apply-repair`, no operation that writes, no approval, audit or rollback record.
- No MCP server, no MCP adapter dependency, no bundled or recommended adapter, no `wp ability run` wrapper.
- No external AI service, no API key, no outbound request added to the plugin.
- No new ability, command, service, REST route, hook, option, table or cron event. One existing flag gets a control and an uninstall reset.
- No change to envelope fields, schema ids or the catalog to make parity pass. A mismatch is fixed in the slice that owns the code, in a separate commit that names it.
- No network-level (multisite) control for the flag, no per-ability exposure, no role other than `manage_options`.
- No Playground scenario, blueprint or validator change (FR-019 removed).
- No cut of 1.17.0 (FR-029 path A is a maintainer action before 040 merges).
- No new locale. No WordPress.org SVN push (that follows `RELEASING.md` after staging).
- No Behat suite and no browser test of the toggle (open question 5).

### Key Entities

- **Operation** (040): `id`, `ability`, `cli`, `schema`, `input_schema`, `output_schema`, `capability`, `readonly`, `callable`.
- **Surface result**: what one surface returns for one operation and input: an envelope array or a `WP_Error`.
- **Input vector**: one input array derived from an operation's `input_schema` (FR-005).
- **Evidence record**: the dated Markdown file plus the raw outputs of the harness runs (agent surfaces, pre-6.9, upgrade from 1.x).
- **Abilities flag**: `clicutcl_tracking_v2.feature_flags.abilities_enabled`, `0` by default; admin field `delivery.agents.abilities_enabled`; off registers nothing.
- **Baseline version**: the published 1.x version the upgrade script installs first.

## Success Criteria

- **SC-001**: `AgentSurfaceParityTest` passes on the merged tree with every operation of every snapshot covered on both surfaces, and fails when any one of these is done in a scratch copy: a field dropped in `Commands::encode()`, an ability registered under a name not in the catalog, `readonly` set to false on one operation, `meta.public` forced true, an operation's CLI path set to `null`. The five scratch results are listed in the PR; none is committed.
- **SC-002**: `tools/qa/e2e/agent-surfaces.sh` and `tools/qa/e2e/upgrade-from-1x.sh` exit 0 locally or in CI on the release commit's parent, and both new CI jobs are green on the PR.
- **SC-003**: A dated `EVIDENCE-*-agent-surfaces.md` exists, written from those runs, with the "Upgrade from 1.x" section from a passing run of `upgrade-from-1x.sh` (FR-041). Every claim about WordPress, WP-CLI, REST exposure, upgrading, `wp ability` or MCP in `readme.txt`, the readmes, `ABILITIES.md`, `WP-CLI.md` and `SECURITY-PRIVACY.md` can be traced to a line in it or to a named test. No release is cut without both runs.
- **SC-004**: `AbilitiesExposureToggleTest`, `UninstallAbilitiesFlagTest` and `tools/qa/abilities-exposure-toggle.test.js` fail before the 048b change and pass after; `AdminSettingsPartialSaveTest` and `UninstallCompletenessTest` pass unedited.
- **SC-005**: `ReleaseMetadataTest` fails while the files disagree (after the version constant is bumped and before the changelog and readme entries exist), fails on a notice longer than 300 characters, and passes on the release commit. No assertion in it has to change at the next version bump. The skill version-range assertion (046 merged) fails before the bump and passes at 2.0.0.
- **SC-006**: `npm run smoke`, `test:consent`, `test:attribution`, `test:admin`, `test:quality`, the gates of whichever of 046 and 047 are merged, `composer run phpcs`, `phpcompat`, `phpstan`, `test` and `npm run quality:ratchet` pass with no new `phpcs:ignore` / `phpcs:disable`, `@phpstan-ignore`, baseline entry, `ignoreErrors` rule or skipped test, and with no existing test file edited other than the one assertion added by FR-027.
- **SC-007**: `npm run make-zip` produces an archive that contains `includes/Services/`, `includes/Abilities/`, `includes/CLI/` and `config/feature-registry.json`, and does not contain `skills/`, `tools/`, `specs/`, `docs/`, `tests/` or `config/feature-test-matrix.json`.
- **SC-008**: The phrase check of FR-044 finds none of the phrases FR-037 forbids in `readme.txt`, `README.md`, `README.en.md`, `README.pt-BR.md` and the 2.0.0 changelog block; the maintainer runs the same test after creating `dist/releases/2.0.0/CHANGELOG.md` (tasks.md hand-off).
- **SC-009**: Each of the four pull requests is green on its own, and none has more than 25 tasks.

## Assumptions

- 041 to 044 merge first with the names their specs give as revised: `Operations::all()`, `get()`, `reserved()`, `run( $id, $input, Access $access, ?int $now )`; `Access::from_runtime()`, `for_current_user()`, `operator()` with a private constructor (040 FR-042; the source scan allows `Access::operator(` under `tests/`); `Registrar::ability_args( array $operation, bool $exposed )`, `is_registrable()`, `register_category()`, `register_abilities()`; the flag `feature_flags.abilities_enabled`; `Commands::command_map()`, `execute( $id, $input, $now )`, `encode()`, `exit_code()`; `Repair_Operations`; `tests/helpers/abilities-api-doubles.php`. Where a merged name differs, plan.md is adjusted to the code; the requirements above do not change.
- 041's spec and plan still write `new Access( false )` in two places, which 040's private constructor does not allow; `Access::for_current_user()` is the 040 name for the same thing. The parity test uses whichever merged.
- The execute callback cannot receive a time (041 FR-012); the clock bracket covers it.
- 041's Assumptions name the admin field `delivery.advanced.abilities_enabled`. This spec uses `delivery.agents.abilities_enabled` because the review moved the toggle to its own card. Nothing in 041's code depends on the admin path; the line there needs a one-word update.
- 040 keeps catalog input schemas free of `minimum`, `maximum`, `pattern` and `additionalProperties` (its plan "Input schema keywords") and 041 keeps its FR-011 allow-list and FR-018. FR-007 here fails if that does not hold.
- The pod images (`docker.io/library/wordpress:php8.3-apache`, `wordpress:cli-php8.3`, `mariadb:lts`) can be pulled where the check runs. An earlier session in this repository had no registry access (`EVIDENCE-2026-12-11-conversions.md`); if that repeats, the CI jobs are the runs and their logs are the source for the EVIDENCE file.
- The floating WordPress image ships WordPress 6.9 or later. If it does not, User Story 2 scenarios 4 to 8 cannot run and the release waits.
- Core's list route returns only abilities with `show_in_rest` true, requires a logged-in user, and shows names and schemas to any user with `read`. Read by 041 from the 6.9 source; this slice observes it rather than relying on it, and the card text follows the observation.
- WordPress.org serves a zip for the baseline version through `wp plugin install click-trail-handler --version=<x>`. Not checked. 1.15.0 is expected to exist (handover of 2026-12-11); 1.16.0 may exist only as a commit on `main`.
- A container started on the same named volume with the working copy bind-mounted over `wp-content/plugins/click-trail-handler` behaves like a file replacement for WordPress (the plugin stays active, no activation hook runs). Standard container behaviour; not run here.
- The existing journey driver (`tools/qa/e2e/run.py`) can record a form conversion against the baseline version. If its assertions are specific to the current plugin, the upgrade script uses a reduced journey; decided when it is first run.
- `wp i18n make-pot` / `make-json` and `msgfmt` are available to whoever refreshes the catalogs (`docs/guides/TRANSLATIONS.md` names them). They are not installed in this checkout.
- Whether 2.0.0 is a WordPress.org candidate or a GitHub-only mainline release is the maintainer's decision (`docs/guides/HANDOVER-2026-12-11-growth-execution.md` notes `Stable tag 1.16.0` against live `1.15.0`).

## Review decisions

Findings of the 2026-12-11 PM / PO / security review (fifteen). Each is applied as far as it concerns 048, except the parts marked rejected below. The points below are where the applied change differs from the review text, where a part is rejected, or where a part could not be done from this directory.

- **Schema keywords (PM, blocker).** The 048 part is applied: FR-016 is an assertion (100 rows plus `input.clamped` through `WP_Ability::execute()`), and the "clamp or reject" edge case, the hand-over row and the `ABILITIES.md` "observation" are gone. One addition: "returns 100 rows" needs more than 100 stored rows, so the harness seeds them (FR-012). The edits to 040 and 041 are already in those specs as revised (040 plan "Input schema keywords", 041 FR-018); nothing was edited there from here.
- **Split (PM, major).** Applied as four pull requests under this one spec directory (048a to 048d), the way 040 split into 040a and 040b, not as four spec directories: the brief limits this revision to `specs/048-agent-readiness-release/`. The alternative "move the toggle into 041" is not taken for the same reason, and because 041 as revised says the toggle ships in 048; 048b depends only on 041 and merges directly behind it. FR-019, US6 scenario 3 and tasks T037 / T038 are deleted. 047 still says in four places that ability and CLI scenarios are 048's (its Input line, Non-Goals, Review decisions and tasks.md Notes); those lines are now stale and need removing there.
- **Dependencies (PM, major).** Applied. 045 is treated as soft as well: the finding names only 041 to 044 as hard, and 045's own spec leaves its release target to the maintainer. Every schema-7 statement here is conditional on 045 having shipped.
- **Flag name and meaning (PO and security findings on the toggle, upgrade and uninstall).** The findings write `feature_flags.abilities_rest_exposure`. 041 as revised names the flag `abilities_enabled` and registers nothing while it is off. This spec follows 041: the admin path is `delivery.agents.abilities_enabled`, and every "exposure off" assertion became "nothing registered". The file names `AbilitiesExposureToggleTest.php` and `abilities-exposure-toggle.test.js` are kept because other specs and the review cite them.
- **Toggle wording (PO, major).** Card, placement, label and link are applied as proposed. The help text is the proposed text plus three sentences that other specs require: 041 SEC-003 (a) (every Application Password of every administrator) and (c) (other plugins on the site that use the Abilities API get the operations too, since the flag is one switch), and the data-leaves-the-site sentence of the security finding. With (c) in mind the label's "remote" is narrower than what the switch does; the label is kept as proposed and the card text carries the rest. The help text is too long for one `ToggleControl` help string, so it is split into the toggle help and a static paragraph in the same card.
- **2.0.0 contents and number (PM major, PO minor).** The two findings overlap and are answered together in FR-029. The PM's preferred path (cut 1.17.0 from the current Unreleased block before 040 merges) is recorded as path A; it is a maintainer action on `main` and cannot be done by this spec. The PO's first option (ship the agent work as 1.17.0 and keep 2.0.0 for a breaking release) is rejected: 043, 045, 046 and 047 are written against 2.0.0, and 046's skills carry the range `>=2.0.0 <3.0.0`. The PO's second option (first sentence "No breaking changes: …", asserted in the test) is applied on path A only. On path B it is rejected, because the lifecycle 403 change ships in the same release and the sentence would be false; there the copy names that change first.
- **Upgrade Notice content (PM and PO).** Applied with the 300-character limit. The required points of the three findings together do not fit 300 characters as separate sentences, so "No settings change" is carried by the path A first sentence ("settings … keep working as before"), and 045's "conversions keep being recorded during the update" goes into the changelog entry instead of the notice. The table sentence is conditional: on path A without 045 the release changes no table.
- **`ReleaseMetadataTest` pin (PM, minor).** Applied: no version literal in the cross-file assertions. The PO finding asks to assert the 2.0.0 first sentence; that assertion is tied to the `= 2.0.0 =` blocks by name, not to the current version, so it never has to be edited at a later bump. The first draft's argument that the pin makes the test fail before the change is met by order instead: the constant is bumped first, the test is red until the entries exist.
- **`README.md` and the dist changelog (PM, minor).** Applied. The phrase check moved from a manual text search into `ReleaseMetadataTest`, which also reads `dist/releases/<version>/CHANGELOG.md` when present; `dist/` is git-ignored, so in CI that part does not run and the hand-off task tells the maintainer to run the test after creating the file.
- **HOOKS-REFERENCE (PM, minor).** Applied: the clause is removed from FR-034, the plan's docs table and the task list. The 043 edit is in 043 as revised.
- **Upgrade path (PO, major).** Applied (User Story 7, FR-040, FR-041, SC-003) with four changes. (a) The baseline is a parameter with default 1.16.0 and a zip fallback, and the release needs a run from the version WordPress.org actually serves: the repository has no `v1.16.0` tag and the handover says WordPress.org serves 1.15.0, so "1.16.0 from downloads.wordpress.org" may not exist. (b) "`clicutcl_db_version` is 7" is asserted as "equals `Installer::DB_VERSION` of the working copy", which is 7 only if 045 ships. (c) "No settings value changed apart from version and readiness markers" has an explicit allow-list, and options that did not exist before the swap are not counted as changed. (d) No `wp` command runs between the swap and the two page loads, because a WP-CLI request could itself run the upgrade and hide a web-request failure. The 045 part ("not run" no longer acceptable) is already in 045 as revised (T014 is a merge gate).
- **Catalog symmetry (PO, major).** The 048 part is applied (hand-over row, edge case, FR-002, FR-012, decisions table, command list). The edits to 040, 041, 042, 046 and 047 are in those specs as revised.
- **Data classification (security, minor).** Applied in FR-025, FR-033 and SEC-010. The table itself is 040's (its FR-038).
- **Uninstall (security, minor).** Of the two options, the reset is taken (FR-043) and the behaviour is also documented. A write happens only when the flag is on, so `UninstallCompletenessTest` keeps passing unedited.
