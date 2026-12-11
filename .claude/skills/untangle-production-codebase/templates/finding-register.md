# Finding register

Scope: <paths or subsystem>  
Commit: <short sha>  
History: <full, or shallow from YYYY-MM-DD>  
BASELINE: <checks run and which already failed>  
Not checked: <what was out of reach and why>

## F<n>: <one-line title>

- Kind: hidden link | needless link | surplus | special case
- Observed evidence: <file:line, command and its output; no paraphrase of what you did not see>
- Hypothesis: <what you think is true, stated so it can be wrong>
- Confidence: high | medium | low, because <reason>
- Counterevidence searched: <the search that would show the opposite, and what it returned>
- Affected invariant: <row from references/wordpress.md, or "none">
- Risk class: R0 | R1 | R2 | R3
- Falsification step: <the command or test that would prove the hypothesis wrong>
- Smallest slice: <one claim, or "none: record only">
- Status: open | refuted | accepted (reason) | planned as S<n>

## Proposed slices

| Slice | Finding | Claim | Risk | Value | Oracle test |
|---|---|---|---|---|---|
| S1 | F<n> | <move X behind Y; Z unchanged> | R<n> | <why it matters> | <existing or to add> |

Which slice, if any, should be planned? (Stop here in AUDIT_ONLY.)
