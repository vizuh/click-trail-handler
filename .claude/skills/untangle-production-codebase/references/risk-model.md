# Risk model

Every finding and every slice gets one risk class. The class decides how much verification the
slice needs before anyone may call it done.

## Classes

| Class | Scope | Verification required |
|---|---|---|
| R0 Inert | Docs, comments, tests, dev tooling that does not ship (`.distignore` decides what ships here) | The suites that read those files; link checks by hand |
| R1 Local | Internal code with one caller path, behaviour already pinned by tests | Narrow tests, then every BASELINE check |
| R2 Shared | Code with several callers or platforms: a base class, a settings reader, a shared helper, a script loaded on every page | R1, plus a test per caller family, plus independent review |
| R3 Protected | Touches a protected invariant (below), stored data, or a public contract | R2, plus an oracle test for the invariant that passes on the base commit, plus runtime evidence where unit tests cannot reach, or an explicit "runtime-unverified" note in the PR |

When in doubt, take the higher class. A slice that turns out to be higher than planned goes back to
PLAN.

## Protected invariant categories

The source report framed these for multi-tenant services. For a WordPress plugin the tenant
boundary is the site (and each site of a multisite network), and the data at stake is the site
owner's visitors and customers.

| Category | What must hold | What breaks if it does not |
|---|---|---|
| Isolation | One site's data, options and locks never leak into another site's | Cross-site data exposure on multisite; uninstall that leaves data behind |
| Authorization | Every state-changing entry point checks capability and nonce, or its own signature or token | Any visitor or another site can change settings or read data |
| Credentials | Secrets are stored once, never printed to the front end, logs or diagnostics, and masked in admin responses | Leaked webhook secrets and CRM tokens |
| Attribution | The values the product exists to capture (sources, click ids, touches) are captured, kept and handed over exactly as documented | Silent loss of the value customers pay for |
| Idempotency | One real event produces one record and one delivery, under retries, reloads and races | Double-counted purchases and leads in ad platforms |
| Retries | Failures are classified, retried with bounds and backoff, and end in a visible terminal state | Lost events, or retry storms against third-party APIs |
| Privacy | Consent decides what runs and what is stored; personal data is minimised, redacted, exportable, erasable and expired on schedule | Legal exposure for the site owner |
| Observability | Diagnostics explain failures without exposing personal data or secrets | Undiagnosable failures, or a diagnostics page that leaks |
| Public contracts | Hooks, filters, options, cookies, routes, AJAX actions, tables, meta keys and JS globals keep their names and shapes | Third-party code and stored data break on update |

`references/wordpress.md` maps each category to this repository's code, docs and tests.

## Rating a finding

Value: how much future change the finding blocks or how much risk it carries (a hidden link in a
protected path ranks above a large but stable file). Cost: the slice's risk class and size. Propose
high value at low class first. Never rank by size or churn alone.
