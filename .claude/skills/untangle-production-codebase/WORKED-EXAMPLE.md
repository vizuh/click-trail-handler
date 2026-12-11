# Worked example

Two real cases from this repository, written the way the finding register asks for them, and a
third showing why "unused" needs the reference script. All facts below can be checked with the
commands given.

## Case 1: the Conflict Scan kept its own copy of the form rules (#272)

- Kind: hidden link, which also hid a crash.
- Observed evidence: before commit `24d4946`, the Conflict Scan in
  `includes/admin/traits/trait-admin-diagnostics-ajax.php` decided for itself which Gravity Forms
  and WPForms fields counted as correctly marked, while the form adapters in
  `includes/integrations/forms/` applied their own rules at submit time. The scan also called
  `GFAPI`, `FrmForm`, `FrmField` and `Forminator_API` without a leading backslash inside
  `namespace CLICUTCL\Admin`, so PHP looked for `CLICUTCL\Admin\GFAPI` and the scan died with
  "Class not found" on any site running those plugins
  (`git show 24d4946`).
- Hypothesis (as it would have been written before the fix): two places define "a correctly
  marked field"; they can disagree, and only the adapters' version is exercised by tests.
- Falsification step: a test that runs the scan's check and the adapter's check on the same field
  list and expects the same answer. `tests/unit/ConflictScanFormFieldsTest.php` is that test; the
  commit message records that 5 of its 6 tests erred or failed on the parent commit.
- Slice taken: the scan calls the adapters' `is_marked_field()` methods instead of its own copy,
  and the third-party classes are fully qualified. One source of truth, one claim.
- Ratchet afterwards: PHPStan now runs in CI (`docs/adr/0001-enforceable-quality-gates.md`). Its
  rule that ignores missing third-party classes applies only to names outside `CLICUTCL\`, so an
  unqualified `GFAPI` inside the plugin namespace is reported as `CLICUTCL\Admin\GFAPI` not found
  instead of passing silently.

## Case 2: adding a form adapter means editing lists that nothing ties together

- Kind: hidden link.
- Observed evidence: `tests/unit/FormPlatformRegistryContractTest.php` records that adding an
  adapter touches five lists (adapter file, register map, `PLATFORM_KEYS`, the `form_capture`
  defaults, three doc lines), and that Everest Forms, JetFormBuilder and Kadence each landed with a
  doc list the next merge had to repair by hand.
- Slice taken: the contract test above. The lists stay where they are (they live in different
  layers: PHP constants, settings defaults, docs), and drift now fails a test.
- What the co-change script adds today (6 shared commits, support 1.00):

  ```bash
  .claude/skills/untangle-production-codebase/scripts/co-change.sh --include '^includes/'
  ```

  at commit `95172ec` lists `includes/Intelligence/class-form-readiness-analyzer.php` and
  `includes/admin/class-setup-detector.php` with support 1.00. Neither file names the other
  (`git grep -n -w Setup_Detector -- includes/Intelligence/class-form-readiness-analyzer.php`
  returns nothing, and the reverse search too), and every commit they share is an "add a form
  adapter" commit (the `comm` command in `references/evidence-method.md`). The contract test does
  not cover those two files. That is a low-to-medium confidence lead for an audit, not yet a
  finding: the next step is to read what each adapter commit changed in them.

## Case 3: a name with no literal reference is still used

```bash
.claude/skills/untangle-production-codebase/scripts/find-references.sh ct_source_summary includes assets
```

At commit `95172ec` this finds no definition, no call and no string literal `ct_source_summary` in
`includes/` or `assets/`; only comments name it (the "Other code mentions" section). Yet the field
is live: `source_summary` is a derived key
(`includes/integrations/forms/class-abstract-form-adapter.php`) and hidden field names are built as
`'ct_' . $key` (nine places, listed by the script under "Names possibly built at runtime from a
prefix"). A search for the literal finds only comments, so without the prefix check the field
looks unused.

## Replaying cases to test the skill

To check whether the skill finds real problems, without claiming results nobody measured:

1. Pick a fixed bug whose cause was a hidden link, for example `24d4946`.
2. `git worktree add ../replay 24d4946^` and run the skill in AUDIT_ONLY there, scoped to the
   files the fix touched, without showing the agent the fix.
3. Score the register: was the cause found, at what confidence, and how many findings were false?
4. Run the same scoped request without the skill on the same snapshot and compare.
5. Remove the worktree. Report both registers, the model and the date; one replay is an anecdote,
   not a benchmark.

No replay results exist for this skill yet.
