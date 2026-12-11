# Verification report S<n>

- Claim: <from the slice plan>
- Base: <sha>  Head: <sha>

## Oracle

| Test | On base | On head |
|---|---|---|
| <path::method> | pass | pass |

Mutation check: <what was broken on purpose, which test failed, or "not run" with the reason>

## Checks

| Check | BASELINE | After | Note |
|---|---|---|---|
| `vendor/bin/phpunit` | | | |
| `npm run smoke` | | | |
| `npm run test:consent` | | | |
| `npm run test:attribution` | | | |
| `npm run test:admin` | | | |
| `npm run test:quality` | | | |
| `composer run phpcs` | | | |
| `composer run phpstan` | | | |
| `node tools/qa/quality-ratchet.js --base <sha>` | | | |

## Review

- Reviewer: <subagent, or refute-first self-review>
- CONFIRMED: <list, each with its fix>
- PLAUSIBLE: <list, each with its settling check and result>
- REFUTED: <list, each with the check>

## Not verified

- <runtime behaviour no test reaches, environments not tried; say so plainly>
