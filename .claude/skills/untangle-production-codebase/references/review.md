# Review

A slice is reviewed by someone whose job is to prove it wrong. Agreement is not the goal.

## Independent reviewer (subagent)

Give the reviewer the diff, the claim, the invariants and the checks already run. Do not give it
your reasoning or your conclusion: a reviewer handed a conclusion tends to confirm it.

```text
You are reviewing one refactor slice in this repository. Your job is to refute it.

Claim: <the one-sentence claim from the slice plan>
Invariants it must keep, and the tests that pin them: <rows from references/wordpress.md>
Diff: <git diff BASE..HEAD, or the PR number>
Checks already run: <commands and their results>

1. Find any input, caller, hook order, stored-data shape or environment (multisite, persistent
   object cache, page cache, PHP version, consent state, optimizer plugin) where behaviour before
   and after the diff differs. Give the concrete scenario and the command or test that would show it.
2. Find callers or names the diff missed: string references, hooks, AJAX actions, REST routes,
   JS globals, form field names, docs.
3. Say whether the named tests execute the changed lines and would fail if the change were wrong.
4. Report only what you can support with file:line or command output; list anything else as an
   open question.

Return three lists: CONFIRMED defects (reproduced), PLAUSIBLE risks (with the check that would
settle each), and open questions. Nothing else.
```

Run the reviewer read-only. If several reviewers run in parallel, give each a different lens
(behaviour, missed callers, test strength) rather than the same prompt.

## Refute-first self-review (no subagent available)

1. Before rereading the diff, write the strongest case that the slice changed behaviour.
2. For each case, run the command or test that would show it, and record the result.
3. Mutation check, in a throwaway worktree (`git worktree add ../mutant HEAD`): break the changed
   line on purpose and run the oracle test. If it still passes, the oracle does not cover the
   change; strengthen it before going on. Remove the worktree afterwards.
4. Run `scripts/find-references.sh` again for every name the slice renamed, moved or deleted.
5. Diff the public contracts: `git diff BASE -- docs/reference/ docs/architecture/DATA-MODEL.md`,
   and search the diff for changed hook, option, cookie, route and field names.

## Verdicts

| Verdict | Meaning | Action |
|---|---|---|
| CONFIRMED | Reproduced by a command or test | Fix inside the slice, or stop (SKILL.md stop rules) |
| PLAUSIBLE | Supported by reading, not reproduced | Run the settling check, or record it as a risk the user accepted |
| REFUTED | The settling check came back clean | Record the check in the verification report |

Keep the reviewer's raw output with the verification report so the next reader can see what was
checked, not only what was concluded.
