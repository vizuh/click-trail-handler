# Evidence method

How to turn a suspicion into a finding someone else can check. Every command here only reads.

## Co-change (hidden links)

```bash
# Source only; the default also drops changelogs and lockfiles.
.claude/skills/untangle-production-codebase/scripts/co-change.sh --include '^(includes|assets/js|clicutcl\.php|uninstall\.php)'
# Everything, including docs (shows facts repeated across documents).
.claude/skills/untangle-production-codebase/scripts/co-change.sh --top 30
```

Columns: `pairs` (commits that touched both files), `support` (pairs divided by the commit count of
the less frequently changed file), `scope` (`same-dir` or `cross-dir`).

Expected pairs, not findings by themselves:

- translations of one document (`README.en.md` and `README.pt-BR.md`);
- a parent class and its children after a signature change (the form adapters and
  `class-abstract-form-adapter.php`);
- a file and its test.

Interesting pairs are cross-directory, high support, and have no static reference between them.
For each one:

1. Look for a static link: `git grep -n -w '<ClassOrFunctionOfA>' -- <fileB>` and the reverse. A
   link makes the coupling explicit; then only ask whether it is needless.
2. Read the shared commits and name the rule both files follow:

   ```bash
   # --min-parents=1 drops the root commit, which "adds" every file (in a shallow clone, the
   # boundary commit does the same).
   comm -12 <(git log --no-merges --min-parents=1 --format=%h -- <fileA> | sort) \
            <(git log --no-merges --min-parents=1 --format=%h -- <fileB> | sort) \
     | xargs -r -n1 git show --stat --format='%h %s'
   ```

3. Pick one outcome and say why: one source of truth (extract the rule); a contract or parity test
   that pins the copies together (when they must live apart, for example in PHP and in browser
   JS); colocation; or accept the pair because the reasons are independent and coincided.

Limits: a shallow clone hides older pairs (`preflight.sh` reports it). Squash merges turn a
feature into one commit and inflate pairs. Bulk commits are skipped (`--max-files`, default 25).

## Duplication

| Situation | Decision |
|---|---|
| One policy, one runtime | One source of truth. The copies call it. |
| One policy, two runtimes (PHP and browser JS) | Keep both. Add one shared fixture that both test suites run, so drift fails a test. Example: `tests/unit/AiChannelParityTest.php` and `tools/qa/ai-channel.test.js`. |
| Two policies that look alike | Keep both apart. Write the reason where the next reader looks, so nobody "fixes" it by merging. Example: the browser `BotDetector` list in `assets/js/clicutcl-attribution.js` decides whether to capture attribution; `Bot_Request::DEFAULT_TOKENS` decides whether a thank-you request is the buyer and must not match in-app browsers (see the class docblock and `specs/031-thank-you-bot-gate/spec.md`). |

To find copies: search for a distinctive literal from one copy (a list entry, an error string, a
regular expression) across the tree with `git grep -n -F '<literal>'`.

## Surplus ("unused")

"Unused" stays a hypothesis until all of these come back empty:

1. `scripts/find-references.sh <name>`: definitions, calls, string references, docs and names
   built from a prefix.
2. The dynamic entry points in `references/wordpress.md` that could reach it.
3. Public contract status: a hook, filter, route or function documented in
   `docs/reference/HOOKS-REFERENCE.md` or `docs/reference/REST-API.md` is API for other people's
   code, even with no caller in this repository.
4. Stored data: an option, meta key, cookie or table that nothing reads may still exist on live
   sites. Removing the reader is not enough; uninstall and migration need a decision
   (`tests/unit/UninstallCompletenessTest.php` pins uninstall).
5. History: `git log -S'<name>' --oneline` shows when the last caller went away and why.

Only when all five are empty is "unused" high confidence. Say which steps you could not run.

## Special cases

- Find repeated conditions: `git grep -n -E "<condition>" -- includes assets/js` and count them with
  `git grep -c`. Platform checks (`class_exists( 'GFAPI' )`, `defined( 'WPCF7_VERSION' )`) spread
  across files are the usual form here.
- Find the origin: `git log -S'<condition>' --oneline`, then the commit body. Is the original cause
  still possible?
- Outcomes: move the case into the code that owns the platform (here, the form adapter for that
  plugin), replace a chain of cases with a table, or keep it when it really is one place.

## Retries and failure handling (delivery code)

For each failure path, check and record:

- Classification: retryable (timeouts, connection errors, HTTP 408, 429, 5xx), not retryable (other
  4xx, malformed payload, missing credentials), or unknown (decide on purpose, write it down).
- Bounded retries with backoff, and a terminal state for exhausted items.
- Idempotency: a retry or a duplicate request cannot double count. Look for the event id or dedupe
  key and whether the receiver honours it.
- Storm protection: repeated failures pause delivery instead of hammering the endpoint.
- Observability without leaking personal data.

Read the code and its tests before claiming any of this about this repository: `includes/server-side/`
with `tests/unit/QueueRetryTest.php`, `tests/unit/QueueProcessTest.php` and
`tests/unit/DeliveryBreakerTest.php`.

## Confidence and counterevidence

| Level | Means | Example |
|---|---|---|
| High | Reproduced, or shown by a test or command you ran | A failing test on the base commit; a PHPStan error at the line |
| Medium | Two independent sources agree, nothing reproduced | Co-change support 1.00 plus a duplicated literal in both files |
| Low | One signal | A large file; one co-change pair; a suspicious name |

For every finding, write the search that would have shown the opposite and what it returned, for
example "searched tests for a parity check: `git grep -l BotDetector tests tools/qa` found only
`tools/qa/bot-detector.test.js`, which tests the JS list alone".

## Metrics are signals

```bash
# Churn in the last six months (signal only).
git log --no-merges --since='6 months ago' --name-only --format= -- includes assets/js \
  | sed '/^$/d' | sort | uniq -c | sort -rn | head -20
```

A file that is both large (`preflight.sh` lists sizes) and high churn is a place to read first. It
is not a finding until the reading produces evidence of one of the four kinds.
