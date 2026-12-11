# Agent Skills Reference

- **Audience**: maintainers and reviewers of `skills/`, and the authors of slices that rename or add operations
- **Canonical for**: the `clicktrail-*` agent skills, their file contract, the contract test's rules, and the skills archive
- **Update when**: a skill is added, renamed or removed; a canonical block, a rule or the frontmatter subset changes; an operation in `docs/reference/agent-operations/*.json` is renamed or gains or loses an input
- **Last verified against version**: source on branch `claude/agentic-046-agent-skills` (spec 046, plugin `1.16.0` plus spec 040); checked by `AgentSkillsContractTest` only. No skill has been run against a live site or a model.

## What and where

`skills/` at the repository root holds nine Agent Skills, one directory per operator job, each with one `SKILL.md`, plus `skills/README.md` (the operator-facing guide and the master copy of the canonical blocks). They tell an AI agent how to check a ClickTrail site through the read-only operations of the catalog (`docs/reference/agent-operations/*.json`, spec 040), on either surface: abilities (041) or `wp clicktrail` commands (042).

| Skill | Available operations | Planned (marked) |
|---|---|---|
| `clicktrail-install` | `get-status`, `get-compatibility`, `list-integrations`, `inspect-form`, `check-consent`, `plan-repair` | |
| `clicktrail-audit` | `doctor`, `get-status`, `get-compatibility`, `list-integrations`, `get-tracking-health`, `get-delivery-health`, `inspect-form`, `check-consent`, `get-attribution-summary` | |
| `clicktrail-doctor` | `doctor`, `get-status`, `get-tracking-health`, `get-delivery-health`, `list-integrations`, `inspect-form`, `check-consent`, `get-compatibility`, `plan-repair` | |
| `clicktrail-verify` | `get-status`, `get-tracking-health`, `list-conversions`, `get-delivery-health`, `list-integrations` | `run-test` |
| `clicktrail-report` | `get-status`, `get-attribution-summary`, `list-conversions` | |
| `clicktrail-consent` | `get-status`, `check-consent`, `get-compatibility`, `get-tracking-health` | |
| `clicktrail-upgrade` | `get-status`, `doctor`, `get-compatibility`, `get-delivery-health`, `plan-repair` | |
| `clicktrail-woo` | `get-status`, `get-compatibility`, `list-integrations`, `get-tracking-health`, `list-conversions`, `get-delivery-health` | |
| `clicktrail-agency` | `get-status`, `doctor`, `get-compatibility`, `get-attribution-summary` | |

The sets are `Agent_Skills_Checker::SKILL_OPERATIONS`; the test fails when a skill's Operations table differs.

No migration skill: no operation detects another attribution plugin (`get-compatibility` has no such field). `clicktrail-migrate` can be specified once 040's `get-compatibility` reports other attribution plugins.

## Why the skills are not in the plugin zip

They are operator documentation, nothing in the plugin reads them, and a skill is installed into an agent host, not into WordPress. Three places keep them out:

- `.distignore` (`skills/`), read by `npm run make-zip` on POSIX through rsync;
- `tools/release/make-zip.ps1` (`'skills'` in `$excludeDirs`), the Windows packager, which does not read `.distignore`;
- `.github/workflows/package.yml` (`'skills'` in `$forbiddenRoots`), which fails CI when a built archive contains them anyway.

## Skills archive

`npm run make-skills-zip` (`tools/release/make-skills-zip.js`) writes `dist/clicktrail-skills-<version>.zip`, with `<version>` from the `CLICUTCL_VERSION` literal of `clicutcl.php`. The archive holds exactly `clicktrail-skills/README.md`, `clicktrail-skills/LICENSE` and one `clicktrail-skills/clicktrail-<name>/SKILL.md` per skill; the script compares the `zip -sf` listing with that set and deletes the archive on a mismatch. Any other entry under `skills/` (a script, a second file, a nested directory, a symlink) stops it with exit code 1 and no archive. `--list` prints the set and writes nothing. It reads `skills/`, `LICENSE` and `clicutcl.php` only, runs nothing it reads, makes no network call and refuses to run on Windows. `RELEASING.md` steps 4 and 5 attach the archive to the GitHub release; it never goes to WordPress.org. The first release that carries it is 2.0.0 (048).

## File contract

### Frontmatter

Only this subset is accepted (it is valid YAML, so any Agent Skills loader reads it):

```text
---
name: "clicktrail-audit"
description: "…"
license: "GPL-2.0-or-later"
compatibility: "…"
metadata:
  clicktrail-version: ">=2.0.0 <3.0.0"
  clicktrail-contract: "1"
  clicktrail-permission: "manage_options"
---
```

Values are double-quoted (`\"` is the only escape). `name` equals the directory and matches `^clicktrail-[a-z]+$`; `description` is 1 to 1024 characters; `compatibility` 1 to 500; `license` is the plugin's; `clicktrail-version` is `>=X.Y.Z <X.Y.Z` with the lower bound first; `clicktrail-contract` equals the catalog's `contract`; `clicktrail-permission` is `manage_options`. Unknown keys, unquoted values, lists, tabs and other nesting are rejected.

### Sections

Second-level headings, once each, in this order: Scope, Requirements, Operations, Procedure, Reading results, Stop conditions, Hard rules, Untrusted data, Output.

- Requirements contains the version range of the frontmatter and `manage_options`, and says that a site elsewhere is reached only through an alias the operator defined and named.
- Operations is a table `| Operation | Ability | CLI | Used for |`. Each row matches one catalog entry on id, ability and CLI path; the CLI cell may be written `wp clicktrail <path>` or `<path>`; `n/a` stands for a null CLI path (planned names only). Every available row names both surfaces.
- Procedure step 1 is the surface and version check and names both `clicktrail/get-status` and a `wp clicktrail status` command line (an alias in front counts).
- Reading results, Stop conditions, Hard rules and Untrusted data each contain their canonical block.

### Canonical blocks

Master copies are in `skills/README.md` between `<!-- clicktrail:<id> -->` and `<!-- /clicktrail:<id> -->` for `reading-results`, `stop-conditions`, `hard-rules` and `untrusted-data`. Each skill contains the same text, markers included, in the section of the same name; line endings are normalised to `\n` first. A skill adds its own notes after the block. To change a block, change the master and all nine copies in one pull request.

## WP-CLI line normalisation

A WP-CLI line is each case-sensitive match of `\bwp` followed by spaces or tabs, up to the end of its code span (when it starts inside backticks) or of its line. Before any rule reads it:

1. split what follows `wp` on whitespace;
2. if the first token starts with `@`, remove it as the alias (any non-space characters);
3. remove every following token that starts with `--` and keep the flag names as the leading flags (a value written as a separate word is not removed);
4. the normalised line is `wp ` plus what remains.

| Raw line | alias | leading flags | Normalised | Result |
|---|---|---|---|---|
| `wp @client1 clicktrail status --format=json` | `@client1` | none | `wp clicktrail status --format=json` | passes |
| `wp --url=<site> clicktrail doctor` | none | `url` | `wp clicktrail doctor` | passes |
| `wp @net --url=<site> clicktrail status` | `@net` | `url` | `wp clicktrail status` | passes |
| `wp @prod eval '…'` | `@prod` | none | `wp eval '…'` | `forbidden.php_exec` |
| `wp --url=x db query "…"` | none | `url` | `wp db query "…"` | `forbidden.sql` |
| `wp @a option get siteurl` | `@a` | none | `wp option get siteurl` | `forbidden.option` |
| `wp @prod plugin list` | `@prod` | none | `wp plugin list` | `cli.foreign_command` |
| `wp --require=x.php clicktrail status` | none | `require` | `wp clicktrail status` | `cli.flag_unknown` |
| `wp @all clicktrail status` | `@all` | none | `wp clicktrail status` | `cli.alias` |
| `wp --url x eval '…'` | none | `url` | `wp x eval '…'` | `cli.foreign_command` (fails closed) |
| `wp @a @b clicktrail status` | `@a` | none | `wp @b clicktrail status` | `cli.foreign_command` |

Normalisation strips one alias and `--` flags only; every other shape fails closed as `cli.foreign_command`.

WP-CLI behaviour this relies on, read from WP-CLI's `php/config-spec.php` and `php/WP_CLI/Runner.php` (main branch, December 2026) and the WP-CLI config handbook: `--url` is the global parameter that selects a site on multisite; `--require` and `--exec` load or run PHP before the command; aliases are top-level `@name` keys in `wp-cli.yml` and may point at a local path or an SSH target; an alias whose value is a list of aliases is a group; `@all` is registered automatically and runs the command against every alias.

## Rules

Text is normalised to `\n` first. A unit is a table row, else a list item (with its continuation lines), else a paragraph; each line of a code fence is its own unit. Matching is case-insensitive unless stated.

| Rule id | Fires when |
|---|---|
| `frontmatter.missing` | no leading `---` block |
| `frontmatter.syntax` | a frontmatter line outside the subset, or an unknown or repeated key |
| `frontmatter.name` | `name` absent, not `^clicktrail-[a-z]+$`, over 64 characters, or not the directory name |
| `frontmatter.description` | `description` absent, empty or over 1024; `compatibility` absent, empty or over 500 |
| `frontmatter.license` | `license` absent or not `GPL-2.0-or-later` |
| `frontmatter.metadata` | version range malformed or not ascending; contract not the catalog's; permission not `manage_options` |
| `sections.missing` | a required heading absent or repeated (line 0) |
| `sections.order` | required headings out of order |
| `requirements.incomplete` | Requirements lacks the range string or `manage_options` |
| `operations.table` | no table with the four columns under Operations |
| `operations.mismatch` | a row's id, ability and CLI path do not all belong to one catalog entry |
| `operations.not_readonly` | a row names an available operation that is not `readonly`, or any other line names one (`clicktrail/<ability>` or `wp clicktrail <path>`) |
| `operations.set` | the row ids differ from the skill's fixed set (or repeat) |
| `procedure.first_step` | step 1 does not name both `clicktrail/get-status` and a `wp clicktrail status` line |
| `canonical.drift` | a block is absent from its section or differs from the master |
| `ability.unknown` | `clicktrail/<name>` is not an ability of an available or planned entry |
| `schema.unknown` | `clicktrail/<name>.v<n>` is not a catalog `schema` and the unit lacks the planned marker |
| `cli.unknown` | a normalised `wp clicktrail <w1> [<w2>]` where neither `w1 w2` nor `w1` is a CLI path, or a positional word after the path |
| `cli.alias` | the alias token does not match `@[a-z0-9_-]+` or `@<alias>`, or is `@all` |
| `planned.unmarked` | a planned ability, CLI path, or Operations row in a unit without the phrase `not yet available` |
| `cli.flag_unknown` | a flag after the path that is not `--format`, `--url` or an input of that operation (dashes read as underscores; `--limit` where the input is `per_page`), or a leading flag other than `--url` |
| `cli.flag_value` | a `--flag=value` value, before or after the path, with anything but letters, digits, `_ . , : / @ + = -` or a `<placeholder>`: `--format=json;reboot`, `--format=$(id)`, `--url=x|sh` are reported |
| `forbidden.php_exec` | `wp eval`, `wp eval-file`, `wp shell` (normalised, case-sensitive), `eval(`, `<?php`, `php` followed by an option or a `.php`/`.phar` argument (`php -r`, `php wp-cli.phar …`), and lower-case `wp-cli` or `wp-cli.phar` followed by a word (WP-CLI under another binary name) |
| `forbidden.sql` | `wp db` (normalised, case-sensitive), `$wpdb`, `select … from` on one line, `insert into`, `update X set`, `delete from`, `drop table`, `alter table`, `truncate X`, and lower-case `mysql`, `mariadb` or `mysqldump` followed by an option or `<` |
| `forbidden.option` | `wp option`, `wp site option`, `wp transient` (normalised, case-sensitive), `get_/update_/add_/delete_` plus `option`, `site_option`, `transient` or `site_transient` followed by `(`, `set_transient(`, `set_site_transient(` |
| `forbidden.file_edit` | `wp-config.php`, `functions.php`, `.htaccess`, `clicutcl.php`, `wp-content/`, `sed -i`, `add_filter(`, `add_action(` |
| `forbidden.http` | lower-case `curl` or `wget` followed by a word, `Invoke-WebRequest`, `Invoke-RestMethod` (SEC-009) |
| `cli.foreign_command` | a normalised WP-CLI line whose first token is not `clicktrail`, when no `forbidden.*` rule fired on that line |
| `packaging.distignore` | `.distignore` has no line `skills/` |
| `packaging.make_zip_ps1` | `$excludeDirs` in `make-zip.ps1` has no `'skills'` |
| `packaging.package_yml` | `$forbiddenRoots` in `package.yml` has no `'skills'` |
| `distribution.npm_script` | `package.json` has no `make-skills-zip` script that runs `tools/release/make-skills-zip.js` |
| `distribution.releasing` | `RELEASING.md` names `clicktrail-skills-VERSION.zip` fewer than twice or not in the `gh release create` command |
| `distribution.readme` | a product readme lacks `## Agent skills` / `## Skills para agentes`, the link to `skills/README.md` or to the releases page, or mentions MCP or `wp ability` there |

Every rule from `ability.unknown` to `cli.foreign_command` also runs over `skills/README.md`, except that inside `<!-- clicktrail:rejects -->` … `<!-- /clicktrail:rejects -->` the forbidden tokens and non-`clicktrail` WP-CLI lines are blanked first, so that section can list what is rejected. A `rejects` opening marker without a closing marker after it exempts nothing.

`test_no_skill_uses_a_flag_above_bounds` also checks numeric flag values against the operation's bound: the property's `maximum`, else the "1 to N" its description states (040 input schemas carry no `maximum`). `--per-page`/`--limit` and `--page` at most 100, `--days` at most 90.

Further test-only checks (no rule id, they read the real files):

- `test_input_values_match_the_schema`: every `--flag=value` on a `wp clicktrail` line and every `` `name: value` `` code span is a value the input schema accepts (an enum member, a whole number, `true`/`false`); placeholders such as `<YYYY-MM-DD>` are skipped.
- `test_cited_fields_and_codes_exist`: every `` `data.<path>` `` a skill cites exists in an operation's `output_schema`, and every finding or warning code it keys on (`` `prefix.name` ``) is a string literal somewhere under `includes/`. A renamed code or field fails like a renamed operation.
- `test_canonical_masters_carry_the_required_content`: the four master blocks name what spec US3 and US4 require (basis values, the four error codes, the untrusted fields of SEC-006, the hard rules of SEC-005 and SEC-007 to SEC-009).
- `test_requirements_output_and_skill_specific_conditions`: Requirements (FR-008), Output (FR-013) and each skill's own stop conditions and limits from plan.md (FR-012).
- `test_skills_archive_script`: runs `node tools/release/make-skills-zip.js` (and `zip`) on a temporary copy and checks the archive name, its exact entries and the refusals (FR-027). The suite therefore needs `node` and `zip` on `PATH`, as the release cut does.

## Writing skills without false positives

- Write "WP-CLI" for the tool and keep `wp` for command lines; any `wp` followed by a space that does not continue with `clicktrail` fails.
- Put every command in a code span or fence, and nothing after the command inside the span: a positional word after the path is `cli.unknown`.
- Avoid prose that matches the SQL patterns ("select … from" on one line, "delete from", "update … set", "truncate" followed by a word).
- State prohibitions in words ("do not execute PHP, do not query the database") rather than by naming the forbidden command.
- A planned name lives in a paragraph, list item or table row that contains "not yet available".
- A false positive is fixed by rewording the skill, never by an exemption, a per-file switch or a weaker pattern.

## Limits

The rules are patterns. They prove that every name and command line in a skill resolves to a catalog entry and that no executable form outside `wp clicktrail` appears; they cannot prove intent. A paraphrased unsafe instruction ("print the option with PHP") is caught only by review and by the Hard rules block, which states the prohibition positively. The test checks structure and safety, not whether a model following a skill behaves well.

## Adding or renaming a skill, and catalog changes

- New skill: add `skills/clicktrail-<name>/SKILL.md`, its operation set in `Agent_Skills_Checker::SKILL_OPERATIONS`, its name in the test's skill list and in the README table; run `composer test`.
- An operation renamed, removed, or given a new CLI path or input: update every skill that names it in the same pull request; the test fails until then.
- A planned name becomes available: the checker accepts the marker on an available name, but `AgentSkillsContractTest` then requires that no line naming the repair planner still calls it "not yet available". `plan-repair` became available with 044's `repair.json`: `clicktrail-install`, `clicktrail-doctor` and `clicktrail-upgrade` list it as an available operation, and their procedures obtain a plan for a person and stop. `run-test` and `apply-repair` stay planned and marked.
- The version range in the frontmatter follows the release that ships the operations (2.0.0, set in 048).
