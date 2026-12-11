# Slice plan S<n>

- Finding: F<n> (<title>)
- Claim: <one sentence: "Move X behind Y; behaviour Z is unchanged, shown by test T.">
- Risk class: R<n>, because <reason>
- Invariants kept: <rows from references/wordpress.md>
- Public names touched: <none, or each name with its deprecation path>

## Behaviour oracle

- Test: <path::method, existing or new>
- Passes on the base commit: <command and result, run before any change>
- Fails if the change is wrong: <how you know: mutation check, or the case it pins>

## Steps

1. <oracle first, as its own commit when it is new>
2. <the change>

## Out of scope

- <things noticed and deliberately left for later>

## Verification

- Narrow: <commands>
- Full: <every BASELINE check>
- Review: <independent reviewer, or refute-first self-review>

## Rollback

`git revert <slice commits>`. No data migration: <confirm, or describe the reverse migration>.

Approved by the user on: <date, or "not yet">
