# ClickTrail Technical Documentation

- **Audience**: implementers, contributors, maintainers, support teams, reviewers, and AI agents
- **Canonical for**: engineering navigation, adoption guidance, and source-of-truth lookup
- **Update when**: docs move, ownership changes, or a new subsystem or rollout pattern needs a canonical reference
- **Current release baseline**: plugin code `1.15.0` on GitHub and WordPress.org (1.15.0: CookieYes and WP Consent API consent sources, AI assistant labels from utm_source, Conflict Scan failure reasons. 1.14.0: whole last-touch replacement, gad_source/gad_campaignid/oppref paid markers, sensitive query redaction, FlyingPress warning. 1.13.1: audit fixes for consent source, delivery resilience, settings save and privacy; see `changelog.txt`). 1.13.0 added new integrations (Easy Digital Downloads order attribution and purchase event, Ultimate Member registration attribution, Formidable Forms, Forminator, SureForms and MetForm adapters), the WhatsApp click event with reference code (still off by default), Safari ITP attribution-cookie re-issue, the cookie scope setting, GA4 GS2 session-cookie parsing, ClickTrail dataLayer fields renamed to `ct_*` (behaviour change for GTM variables), security hardening (rightmost-untrusted client IP, WhatsApp reference flood bounds, sGTM probe SSRF guard) and privacy fixes (exact-match exporter/eraser, WooCommerce HPOS eraser, no purchase pushed for orders older than retention), on top of 1.12.0, which added `window.ClickTrail.decorateEmbedUrl()` for allow-listed embedded widget hosts, Contact Form 7 hidden fields only for the `ct_*` keys the form or mail references, atomic form-submission dedupe, and optimizer-exclusion fixes (the LiteSpeed filter name was previously a no-op; renamed plugin folders; FlyingPress JS minification), on top of 1.11.3: making server-rendered `ct_*` form fields empty by default with a stricter submit-time rule (cache-safe hidden fields), deduplicating form submissions and carrying `event_id` / `lead_id` on provider entries, rebuilding the GTM starter kit with GA4 attribution parameters and Meta consent settings, and fixing the events-logger `setcookie()` after output and the Fluent Forms deprecated-alias notice found by the throwaway-WordPress E2E run, on top of 1.11.2's submit-time refresh for the Contact Form 7, Fluent Forms, Elementor Pro and WPForms adapters, per-order thank-you purchase lock, default `event_id` on the Woo purchase dataLayer, E.164 phone normalisation, consent default before the GTM bootstrap and optimizer exclusions on every site, 1.11.1's Gravity Forms `ct_*` fix, and 1.11.0's payment-return referrer exclusion, pre-redirect Checkout Block order meta, HubSpot embedded form lead capture and HubSpot v3 webhook signatures, on top of the 1.10.5 last-touch click IDs with the D3 newest-click selection, consent-safe link and form handoffs, CMP decision-transition handling, the Calendly booking handoff, and the refreshed admin screens recorded in the changelog
- **Automated verification**: PHP 8.1–8.3, PHPCS, PHP compatibility, Node contract checks, and smoke checks pass for the release PRs
- **Live verification boundary**: WordPress, browser/CMP, WooCommerce classic/HPOS staging, and provider E2E remain separate release gates

This is the docs home for GitHub readers. Use it to find the right document by role, task, or rollout goal. Canonical docs live under `docs/architecture`, `docs/guides`, and `docs/reference`.

> **Current verification boundary:** the integration registry proves source wiring, not production provider support. Read the [integration capability ledger](reference/integration-capabilities.json) and [integration reference](reference/INTEGRATIONS.md) before treating any adapter or destination as available. The 1.10.1 consent, queue, WooCommerce privacy, CF7 outcome, and touch-event contracts have automated coverage; live WordPress/browser/provider behavior remains separately gated. Reddit is relay-only; GTM-mediated platform tags are not native ClickTrail adapters.

## Start Here

If you are new to the plugin, read these in order:

1. [MASTER-SPECIFICATION.md](MASTER-SPECIFICATION.md): complete product, technical, semantic, safety, business, roadmap, and version source of truth
2. [guides/COMPETITIVE-POSITIONING-AND-ACQUISITION-ROADMAP-2026-08-22.md](guides/COMPETITIVE-POSITIONING-AND-ACQUISITION-ROADMAP-2026-08-22.md#4-cross-repository-message-constitution): cross-repository message, claim, vocabulary, and translation contract
3. [MASTER-SPECIFICATION-SUMMARY.md](MASTER-SPECIFICATION-SUMMARY.md): compressed executive view
4. [MASTER-SPECIFICATION-CHANGE-RECORD.md](MASTER-SPECIFICATION-CHANGE-RECORD.md): permanent version and specification change record
5. [guides/PHASE-EXECUTION-LEDGER.md](guides/PHASE-EXECUTION-LEDGER.md): evidence-gated M1–M12 implementation and phase-version record
6. [architecture/PLUGIN-OVERVIEW.md](architecture/PLUGIN-OVERVIEW.md): what ClickTrail does, how the runtime is divided, and where value shows up
7. [guides/IMPLEMENTATION-PLAYBOOK.md](guides/IMPLEMENTATION-PLAYBOOK.md): how teams usually roll out Capture, Forms, Events, and Delivery in practice
8. [guides/SETTINGS-AND-ADMIN.md](guides/SETTINGS-AND-ADMIN.md): how the current admin UI maps to stored settings and operational surfaces
9. [guides/USE-CASES.md](guides/USE-CASES.md): choose a rollout pattern by conversion surface
10. [tutorials/README.md](tutorials/README.md): follow a bounded setup tutorial

## Choose Docs by Goal

## I want to deploy the plugin on a real site

- [guides/IMPLEMENTATION-PLAYBOOK.md](guides/IMPLEMENTATION-PLAYBOOK.md): phased rollout patterns for lead-gen, WooCommerce, cross-domain, consent-aware, and server-side setups
- [guides/USE-CASES.md](guides/USE-CASES.md): public use-case matrix with enable, validate, and boundary notes
- [tutorials/README.md](tutorials/README.md): short implementation tutorials for forms, WooCommerce, consent-aware events, and GTM setup
- [guides/SETTINGS-AND-ADMIN.md](guides/SETTINGS-AND-ADMIN.md): current settings IA and option mapping
- [reference/INTEGRATIONS.md](reference/INTEGRATIONS.md): evidence-labelled forms, commerce, consent, webhook, GTM, platform, and delivery integration paths
- [reference/integration-capabilities.json](reference/integration-capabilities.json): machine-readable status, source evidence, smoke IDs, and known limitations
- [guides/COMPETITOR-MAP-2026-08-22.md](guides/COMPETITOR-MAP-2026-08-22.md): five-competitor features, reviews, complaints, discussions, and issue signals
- [guides/COMPETITOR-ROADMAP-2026-08-22.md](guides/COMPETITOR-ROADMAP-2026-08-22.md): public competitor signals, integration patterns, and consulting-first roadmap
- [guides/COMPETITOR-GTM-2026-08-22.md](guides/COMPETITOR-GTM-2026-08-22.md): public acquisition, activation, agency, and partner motions
- [guides/COMPETITIVE-POSITIONING-AND-ACQUISITION-ROADMAP-2026-08-22.md](guides/COMPETITIVE-POSITIONING-AND-ACQUISITION-ROADMAP-2026-08-22.md): proposition, README copy, twelve-month commercial overlay, and client-acquisition plan
- [guides/COPY-AND-VOICE-GUIDE.md](guides/COPY-AND-VOICE-GUIDE.md): voice, evidence-to-wording ladder, verified WordPress.org readme limits, editorial checklist, and in-product copy audit
- [RELEASE-PHASING-AND-INTEGRATION-DOCS.md](guides/RELEASE-PHASING-AND-INTEGRATION-DOCS.md): separately gated documentation, privacy, delivery, adapter, and reach releases
- [guides/TRANSLATIONS.md](guides/TRANSLATIONS.md): verified locale status, GlotPress workflow, and translation release gates

## I want to understand the runtime architecture

- [architecture/PLUGIN-OVERVIEW.md](architecture/PLUGIN-OVERVIEW.md): plugin scope, bootstrap flow, capability model, and active vs compatibility paths
- [architecture/EVENT-PIPELINE.md](architecture/EVENT-PIPELINE.md): browser, form, webhook, lifecycle, WooCommerce, and delivery flow
- [architecture/DATA-MODEL.md](architecture/DATA-MODEL.md): options, tables, cookies, transients, cron hooks, and persistence surfaces
- [architecture/CODE-MAP.md](architecture/CODE-MAP.md): active file layout and compatibility leftovers
- `.understand-anything/knowledge-graph.json`: machine-readable knowledge graph of the codebase (nodes, edges, architectural layers, guided tour); open with `/understand-dashboard`

## I want to change admin UI, settings, or UX behavior

- [guides/SETTINGS-AND-ADMIN.md](guides/SETTINGS-AND-ADMIN.md): admin IA, tab responsibilities, option stores, and compatibility URLs
- [guides/FEATURE-TEST-MATRIX.md](guides/FEATURE-TEST-MATRIX.md): smoke coverage map for admin, WooCommerce, delivery, and diagnostics capabilities
- [guides/CODE-QUALITY.md](guides/CODE-QUALITY.md): enforced quality gates, maintenance hotspots and known cleanup risks
- [adr/0001-enforceable-quality-gates.md](adr/0001-enforceable-quality-gates.md): why the CI quality gates and the ratchet exist, and what they measure

## I want to benchmark ClickTrail against another tracking plugin

- [reference/INTEGRATIONS.md](reference/INTEGRATIONS.md): current evidence-labelled capability boundaries and adapter roles
- [guides/RELEASE-PHASING-AND-INTEGRATION-DOCS.md](guides/RELEASE-PHASING-AND-INTEGRATION-DOCS.md): release gates before making comparative or reach claims

## I want to extend routes, hooks, or integrations

- [reference/REST-API.md](reference/REST-API.md): active routes, auth model, and diagnostics endpoints
- [reference/HOOKS-REFERENCE.md](reference/HOOKS-REFERENCE.md): public actions and filters
- [reference/APPLICATION-SERVICES.md](reference/APPLICATION-SERVICES.md): read-only application services, operations catalog, envelope, finding codes, access, redaction and data classification
- [reference/agent-operations/](reference/agent-operations/): exported operation catalogs (`core.json`, `repair.json`), compared by `OperationsCatalogSnapshotTest`
- [reference/ABILITIES.md](reference/ABILITIES.md): the `clicktrail/*` abilities (WordPress 6.9+), the enable flag and what enabling opens
- [reference/WP-CLI.md](reference/WP-CLI.md): `wp clicktrail` commands, JSON output and exit codes
- [reference/REPAIR-PLANS.md](reference/REPAIR-PLANS.md): `plan-repair` proposals, rule table and the write guarantee
- [reference/AGENT-SKILLS.md](reference/AGENT-SKILLS.md): the `clicktrail-*` agent skills under `skills/` and their contract test
- [reference/COMPATIBILITY-LAB.md](reference/COMPATIBILITY-LAB.md): the WordPress Playground compatibility lab under `tools/qa/playground/`
- [reference/INTEGRATIONS.md](reference/INTEGRATIONS.md): current evidence-labelled integration model and implementation notes
- [reference/integration-capabilities.json](reference/integration-capabilities.json): capability/evidence ledger used before public claims
- [reference/FEATURE-REGISTRY.md](reference/FEATURE-REGISTRY.md): internal capability and destination registry used by admin, dispatcher, docs, and smoke coverage

## I need to operate, debug, or support a live install

- [guides/OPERATIONS-RUNBOOK.md](guides/OPERATIONS-RUNBOOK.md): queue behavior, endpoint tests, diagnostics, and common failure patterns
- [guides/SECURITY-PRIVACY.md](guides/SECURITY-PRIVACY.md): consent, token auth, replay protection, privacy boundaries, and secret handling
- [guides/CONSENT-DECISION-V1.md](guides/CONSENT-DECISION-V1.md): unreferenced M7-A decision vocabulary, precedence, and conformance boundary
- [architecture/DATA-MODEL.md](architecture/DATA-MODEL.md): storage surfaces and persisted state

## I want to reuse the model in another project

- [guides/TRACKING-ATTRIBUTION-PORTABLE-PROMPT.md](guides/TRACKING-ATTRIBUTION-PORTABLE-PROMPT.md): copy-paste prompt for porting the tracking, attribution, privacy, and settings model into another codebase

## Choose Docs by Role

- implementation engineer: start with [guides/IMPLEMENTATION-PLAYBOOK.md](guides/IMPLEMENTATION-PLAYBOOK.md)
- solution architect or technical PM: start with [architecture/PLUGIN-OVERVIEW.md](architecture/PLUGIN-OVERVIEW.md)
- support or operations: start with [guides/OPERATIONS-RUNBOOK.md](guides/OPERATIONS-RUNBOOK.md)
- contributor or reviewer: start with [architecture/CODE-MAP.md](architecture/CODE-MAP.md) and [../CONTRIBUTING.md](../CONTRIBUTING.md)

## Prepare a Pull Request

- [../CONTRIBUTING.md](../CONTRIBUTING.md): contributor workflow and docs update matrix
- [../CONTRIBUTING.pt-BR.md](../CONTRIBUTING.pt-BR.md): contributor workflow in Brazilian Portuguese
- [../.github/PULL_REQUEST_TEMPLATE.md](../.github/PULL_REQUEST_TEMPLATE.md): PR checklist

## Source of Truth Rules

- Product passport, scope, functional requirements, semantic contract, safety gates, business unknowns, 12-month roadmap, and specification history belong in the [master specification set](MASTER-SPECIFICATION.md), with the summary and change record kept alongside it.
- Cross-repository message and claim rules belong in the [positioning roadmap](guides/COMPETITIVE-POSITIONING-AND-ACQUISITION-ROADMAP-2026-08-22.md#4-cross-repository-message-constitution).
- Repository-specific product positioning belongs in the repo and WordPress readmes.
- Rollout guidance belongs in `guides/IMPLEMENTATION-PLAYBOOK.md`.
- Admin truth belongs in `guides/SETTINGS-AND-ADMIN.md`.
- API truth belongs in `reference/REST-API.md`.
- Storage truth belongs in `architecture/DATA-MODEL.md`.
- Integration truth belongs in `reference/INTEGRATIONS.md` and its machine-readable evidence ledger.
- Public integration claims must not outrun the ledger's runtime status or the release gates in the phasing plan.
