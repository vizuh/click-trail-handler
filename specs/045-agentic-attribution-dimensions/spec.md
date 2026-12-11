# Feature Specification: interaction_type and conversion_origin dimensions with provenance

**Feature Branch**: `045-agentic-attribution-dimensions`

**Created**: 2026-12-11

**Status**: Draft, revised after the PM, PO and security review (see Review decisions at the end). Nothing in this spec has been implemented or run.

**Input**: Release plan for the agent-readiness release (specs 040 to 048), slice 045. Depends on `specs/040-application-services` (the conversions contract already carries `interaction { type, provenance }` and `origin { type, provenance }` and returns `unknown` for both until this slice lands).

**Release target**: written for the 2.0.0 cut, as 048 lists it. No other slice needs it: 040's conversions contract returns `unknown` without it. Whether it ships in 2.0.0 or moves to 2.1.0 is the maintainer's decision; Review decisions lists what each choice needs.

## Context

`wp_clicutcl_touch_events` records where a visitor came from (`touch_*` / `ft_*` source, medium, campaign) and which code path wrote the row (`intake`, `integration`). It does not record two things an operator or an agent reading the conversions list now needs:

- **how the converting party interacted**: a person in a browser, an automated client driving the site's pages, or a program calling an API;
- **which kind of system produced the conversion**: a form, a checkout, a REST call, a commerce protocol, a booking system.

Neither can be known with certainty from most requests, and both are easy to fake from the client side. This slice therefore stores each value together with a **provenance** that says how the value was obtained, and fixes the rules for what each provenance level may rest on.

Read on `main` @ `5a77d42`:

- `Touch_Events_Store::build_row()` (`includes/database/class-touch-events-store.php`) is pure and already receives the server-set `$intake` and `$integration`.
- The integration key can come from the payload (`form.platform`, else `meta.platform`) when the caller supplies none, so on the public browser route it is client-controlled.
- `EventV2::sanitize_array()` (`includes/tracking/class-eventv2.php`) keeps unknown `meta` keys, so a browser-route client can send any `meta.*` value.
- `Touch_Events_Store::on_duplicate_clause()` replaces every non-key column when a `server` or `webhook` write follows a `browser` row with the same event key.
- `Conversions_Query::COLUMNS` (`includes/admin/class-conversions-query.php`) is the only select list used by `page()` and `each()`; it leaves out `visitor_id`, `session_id` and `event_id`.
- `Conversions_Query::TRUSTED_INTAKES` is `server` and `webhook`. Rows with intake `browser`, `lifecycle` or `unknown` are stored but never listed.
- `Bot_Request::matched_token()` (`includes/tracking/class-bot-request.php`) returns the token found in the current request's user agent, or `''`. It reads the list through the filter `clicutcl_thank_you_bot_user_agents`. The built-in list (`DEFAULT_TOKENS`, a private constant) holds ten search-crawler and link-preview tokens (`googlebot`, `slackbot`, `facebookexternalhit` and so on); none of them is a browser-driving agent.
- The WooCommerce purchase payload's `meta` carries `platform` but not the order's `created_via` (`Woocommerce::build_purchase_meta()`). `Generic_Collector_Adapter` and `Sgtm_Adapter` send the whole event, `meta` included, to their endpoints.
- `Installer::maybe_upgrade()` is called from `Queue::register()` (`includes/server-side/class-queue.php:89`), which `class-clicutcl-core.php` runs on every request, front-end requests included.
- `Touch_Events_Store::insert()` returns without writing while `clicutcl_db_version` is below `Installer::DB_VERSION`, and when `Installer::touch_events_table_ready()` is false. `Conversions_Query::storage_ready()` applies the same two tests. A failed upgrade is retried at most once an hour (`clicutcl_db_upgrade_attempt`).
- `Privacy_Handler::export_touch_events_items()` (`includes/privacy/class-privacy-handler.php`) selects an explicit column list for the personal-data export.

## Vocabulary

| Term | Values |
|---|---|
| `interaction_type` | `human_browser`, `browser_agent`, `api_client`, `unknown` |
| `conversion_origin` | `web_form`, `checkout`, `rest_api`, `commerce_protocol`, `booking_system`, `unknown` |
| provenance | `declared`, `observed`, `verified`, `unknown` |

Provenance levels, weakest to strongest:

- `unknown`: no usable signal. The value is `unknown` too.
- `declared`: the value was read from the event payload. Whoever built the payload chose it.
- `observed`: the server derived the value from the request it received (a listed user-agent token, an in-process hook firing). Nothing authenticates it.
- `verified`: the value follows from a server-side fact the client cannot set (a signed webhook, the lifecycle token, a form plugin's server-side hook, `created_via`); it does not mean the sender was authenticated, except for webhook and lifecycle intakes.

`verified` describes how the value was established. It does not say a human was present, it does not say the person was identified, and it is not a fraud verdict. A form plugin's hook also fires for a submission sent to that plugin's public REST endpoint by an unauthenticated client.

`browser_agent` means an automated client that requests the site's pages. That includes search crawlers and link-preview fetchers, which are the only clients this slice can observe (the ten built-in `Bot_Request` tokens), as well as browser-driving agents, which this slice can only see when they declare themselves. A `browser_agent` row is not evidence of an AI agent.

## User Scenarios & Testing

### User Story 1 - A stored value never claims more certainty than its source allows (Priority: P1)

Someone reading the conversions list (in the admin, over an ability, or from WP-CLI) can tell a value a client asserted from one the server saw and from one an authenticated channel established, and a client cannot raise its own value above `declared`.

**Why this priority**: without the ceiling rules the two columns are just more spoofable strings, and an agent reading them would treat a forged value as fact.

**Independent Test**: `tests/unit/InteractionClassifierTest.php` runs every case in `tests/fixtures/interaction-provenance/cases.json` through `Interaction_Classifier::classify()`.

**Acceptance Scenarios**:

1. **Given** a browser-route event whose `meta.interaction_type` is `human_browser`, **Then** the result is `human_browser` / `declared`.
2. **Given** a browser-route event that sends `meta.interaction_provenance = verified` and `meta.conversion_origin_provenance = verified`, **Then** both provenance values are whatever the rules produce; the two payload keys are not read.
3. **Given** a browser-route event from a request whose user agent contains a built-in token, with `meta.interaction_type = human_browser`, **Then** the result is `browser_agent` / `observed`; the declared value is discarded.
4. **Given** a browser-route event from an automated client that sends a desktop Chrome user agent and declares nothing, **Then** the interaction is `unknown` / `unknown`. The absence of a bot token is not evidence of a person.
5. **Given** any event whose attribution referrer is an AI assistant domain, **Then** the interaction result is the same as without that referrer.
6. **Given** a browser-route `purchase` payload with `meta.platform = woocommerce` and `meta.created_via = checkout`, **Then** the origin is not `verified` and not `observed`; it is `unknown` unless `meta.conversion_origin` declares a value, in which case it is that value / `declared`.
7. **Given** a `webhook` intake from provider `calendly`, **Then** the origin is `booking_system` / `verified`.
8. **Given** a `lifecycle` intake, **Then** the interaction is `api_client` / `verified` and the origin is `rest_api` / `verified`.
9. **Given** a `server` intake with integration `gravityforms`, **Then** the origin is `web_form` / `verified`.
10. **Given** a `server` intake, integration `woocommerce`, event `purchase`, `meta.created_via = store-api`, **Then** the origin is `checkout` / `verified`; with `meta.created_via = rest-api` it is `rest_api` / `verified`; with no `created_via` it is `checkout` / `observed`.
11. **Given** `meta.interaction_type = robot` (not in the enum), an array, or the string `unknown`, **Then** the interaction is `unknown` / `unknown`.
12. **Given** a WooCommerce order whose `get_created_via()` returns `checkout`, `store-api` or `rest-api`, **When** the plugin builds its purchase payload, **Then** `meta.created_via` holds that value and the stored row is `checkout` / `verified`, `checkout` / `verified` or `rest_api` / `verified` respectively. An EDD purchase carries no `created_via` and is `checkout` / `observed`.
13. **Given** a site filter on `clicutcl_thank_you_bot_user_agents` that adds the token `chrome`, **When** a desktop Chrome request dispatches an event, **Then** the interaction is still `unknown` / `unknown`. **Given** the same filter returns an empty list, **When** a Googlebot request dispatches an event on the `browser` or `server` intake, **Then** the interaction is still `browser_agent` / `observed`.

---

### User Story 2 - The values are stored per row and old rows stay readable (Priority: P1)

Every new touch row carries the four values once the columns exist. A site upgrading from schema 6 keeps every row, rows written before the upgrade read as `unknown`, and no conversion goes unrecorded because the four columns are missing or the upgrade has not run yet.

**Why this priority**: the data-model change is the deliverable; it must not lose or relabel history, and four optional columns must not become a precondition for recording a lead or an order.

**Independent Test**: `tests/unit/TouchEventsProvenanceColumnsTest.php` (row building, schema source assertions) and `tools/qa/touch-events-db.test.php` on a disposable database (the real `dbDelta` upgrade).

**Acceptance Scenarios**:

1. **Given** `build_row()` called with the five arguments callers pass today, **Then** the row has `interaction_type`, `interaction_provenance`, `conversion_origin` and `conversion_origin_provenance`, each a member of its enum.
2. **Given** an event with no signal, **Then** all four are `unknown`.
3. **Given** a schema-6 table holding a row, **When** the installer runs, **Then** `clicutcl_db_version` is `7`, the row is still there with its other columns unchanged, and its four new columns read `unknown`.
4. **Given** the four columns are missing after `dbDelta` on a schema-6 table, **Then** `clicutcl_touch_events_table_ready` is still `1`, `clicutcl_touch_events_provenance_ready` is `0`, `clicutcl_db_version` stays `6`, and the upgrade is retried under the existing hourly throttle.
5. **Given** a `browser` row and a later `server` write with the same event key, **Then** the stored four values are the server write's, together with its `intake`.
6. **Given** a row with `touch_source = google`, `ft_source = newsletter`, **Then** classifying and storing the two dimensions changes none of the `touch_*`, `ft_*`, `source_channel`, `intake` or `integration` values.
7. **Given** `dbDelta` failed to add the four columns, **When** an attributed form submission is dispatched, **Then** the row is written with the schema-6 columns and list-conversions returns interaction and origin `unknown`.
8. **Given** a schema-6 site mid-upgrade (plugin files are the new version, `clicutcl_db_version` is still `6`, whether the upgrade has not run yet, is running, or failed), **Then** no conversion is dropped: every dispatched event that schema 6 would have recorded is recorded, and the Conversions screen keeps listing rows.
9. **Given** a schema-6 site and a front-end, REST or `admin-ajax.php` request, **Then** `Installer::maybe_upgrade()` issues no `dbDelta()` call and no `ALTER TABLE`. **Given** the same site and a `wp-admin` screen request, a cron run or a WP-CLI command, **Then** the upgrade runs.
10. **Given** a site whose stored version is below `6`, **Then** `maybe_upgrade()` runs on any request, as today (touch writes are already paused on such a site until schema 6 is reached).
11. **Given** `clicutcl_touch_events_provenance_ready` is `1`, **Then** the `INSERT` names the four columns; **given** it is `0` or absent, **Then** the `INSERT` names exactly the schema-6 columns.

---

### User Story 3 - The conversions contract returns real values (Priority: P2)

The 040 conversions service, and through it the `clicktrail/list-conversions` ability (041) and `wp clicktrail conversions list` (042), return the stored values without any change to those slices.

**Why this priority**: it is the reason the columns exist, but it only needs the select list to carry them.

What a reader gets in this release is narrower than the column list suggests; see Known limitations.

**Independent Test**: `tests/unit/TouchEventsProvenanceColumnsTest.php` asserts the SQL `Conversions_Query::page()` and `each()` issue.

**Acceptance Scenarios**:

1. **Given** `clicutcl_touch_events_provenance_ready` is `1` and `Conversions_Query::page()` or `each()`, **Then** the select list names the four columns under exactly the names in `specs/040-application-services/plan.md`.
2. **Given** the same queries, **Then** the select list still does not name `visitor_id`, `session_id` or `event_id`.
3. **Given** `csv_header()` and `csv_row()`, **Then** their output is what it is on the base commit (15 cells, no new column).
4. **Given** a row whose stored value is not in the enum (written by other code, or edited in the database), **When** a reader passes it through `Interaction_Classifier::from_row()`, **Then** the value and its provenance both come back as `unknown`.
5. **Given** `clicutcl_touch_events_provenance_ready` is `0` or absent, **Then** the select list is the base commit's, the query succeeds, and the 040 service returns `unknown` for both dimensions.

---

### User Story 4 - The personal-data export includes the four values (Priority: P2)

A person who asks for their data gets the interaction type and conversion origin recorded on their own events, with the provenance of each.

**Why this priority**: rows are tied to `visitor_id`, and `interaction_type` is an inference about the data subject. An access request must return it.

**Independent Test**: the exporter cases in `tests/unit/TouchEventsProvenanceColumnsTest.php`.

**Acceptance Scenarios**:

1. **Given** a touch row of the data subject with `interaction_type = browser_agent`, `interaction_provenance = observed`, `conversion_origin = web_form`, `conversion_origin_provenance = verified`, **When** the WordPress personal-data export runs, **Then** the row's export item has four more labelled entries with those values.
2. **Given** a row written before the upgrade, **Then** the four entries read `unknown`.
3. **Given** `clicutcl_touch_events_provenance_ready` is `0` or absent, **Then** the export query does not name the four columns, the export completes, and the four entries read `unknown`.
4. **Given** a stored value that is not an enum member, **Then** the exported value is `unknown`.

### Edge Cases

- A declared value with capitals or surrounding spaces (`Browser_Agent`) is normalised with `sanitize_key()` and accepted if the result is an enum member.
- A value and its provenance are always consistent: value `unknown` if and only if provenance `unknown`.
- A built-in user-agent token on a `webhook` or `lifecycle` request has no effect; those requests come from a provider's server, not from the converting party.
- A signed webhook proves who sent it, not how the person behind the event interacted. Webhook rows have interaction `unknown` unless a later slice adds provider-specific evidence.
- The HubSpot webhook adapter emits `lead` and `qualified_lead`; this slice has no evidence that those come from a form, so their origin is `unknown`.
- `commerce_protocol` has no producer in the plugin. In this slice it can only be `declared`.
- `human_browser` has no server-side evidence in this slice, so it can only be `declared`, and the attribution script does not declare it (non-goal). Until a later slice adds a signal, most rows have interaction `unknown`.
- A WooCommerce or EDD event other than `purchase` (cart and checkout milestones) gets no origin from the integration rule.
- In-process PHP that calls `Dispatcher::dispatch()` with the default `server` intake is trusted to the same degree it already is for `intake`: it can produce `verified` rows. A remote client cannot reach that path.
- Multisite: each site's table is upgraded on that site's own upgrade run, as for earlier schema versions.
- While the schema-7 upgrade has not completed on a schema-6 site, `Touch_Events_Store` keeps writing rows with the schema-6 columns and `Conversions_Query::storage_ready()` stays true. The four values for those rows are not stored and read `unknown` afterwards; they are not backfilled.
- A site whose stored version is below `6` behaves as today: touch writes and the Conversions screen wait until the schema-6 columns and unique key exist.
- The four columns exist but the marker is `0` (for example the option was deleted): rows are written without the four values until the next `create_tables()` run sets the marker again. Nothing fails.
- The marker is `1` but a column was dropped by hand: the `INSERT` fails as any write to a damaged table does today. Not handled by this slice.
- A WooCommerce order created in the admin has `created_via = admin`: no origin from the commerce rule, so `unknown` unless declared. An order created by other code with an empty `created_via` is `checkout` / `observed`.
- A site jumping from schema 5 or lower straight to 7: since the 2.0.0 release review the context rule covers every existing install (any stored version), and a site at schema 5 keeps writing touch rows with the 1.x column set until the upgrade runs. Only a fresh install (no stored version) upgrades in whatever request comes first.

## Requirements

### Functional Requirements

Classifier:

- **FR-001**: `CLICUTCL\Tracking\Interaction_Classifier::classify()` MUST be pure: no superglobal, option, database, filter, clock or HTTP access. Its result depends only on its arguments.
- **FR-002**: It MUST return exactly four string keys, `interaction_type`, `interaction_provenance`, `conversion_origin`, `conversion_origin_provenance`, each a member of its enum, for any input including empty arrays and non-string values.
- **FR-003**: A value read from the event payload (`meta.interaction_type`, `meta.conversion_origin`) MUST get provenance `declared` and never more, on every intake.
- **FR-004**: Provenance MUST never be read from the payload.
- **FR-005**: `observed` MUST come only from server-side request facts passed by the caller (the `signals` argument) or from an in-process hook; `verified` only from the rules in FR-007 to FR-010. No filter result may feed either level.
- **FR-006**: Every `verified` or `observed` rule MUST test `intake` first. The integration key alone MUST NOT yield either level, because on the browser route it can come from the payload.
- **FR-007**: `webhook` intake: origin is `booking_system` / `verified` for provider `calendly` and `web_form` / `verified` for provider `typeform`; other providers get no origin from this rule. Interaction gets no value from this rule.
- **FR-008**: `lifecycle` intake: interaction `api_client` / `verified`, origin `rest_api` / `verified`.
- **FR-009**: `server` intake with an integration key in the form list (the thirteen `Form_Integration_Manager::PLATFORM_KEYS` values and `ultimate-member`): origin `web_form` / `verified`.
- **FR-010**: `server` intake, integration `woocommerce` or `edd`, event `purchase`: with `meta.created_via` of `checkout` or `store-api`, origin `checkout` / `verified`; with `rest-api`, `rest_api` / `verified`; with any other non-empty value, no origin from this rule; with no `created_via`, `checkout` / `observed`.
- **FR-011**: `browser` or `server` intake with `signals.listed_automation_ua === true`: interaction `browser_agent` / `observed`. The same signal on `webhook`, `lifecycle` or `unknown` intake MUST have no effect.
- **FR-012**: The user agent MUST NOT produce `human_browser` at any level, and MUST NOT produce `verified` for anything.
- **FR-013**: The referrer, the attribution payload (`touch_*`, `ft_*`, click IDs, landing page) and `source` MUST NOT be read by the classifier.
- **FR-014**: Per dimension, the strongest level that yields a value wins (`verified`, then `observed`, then `declared`). A weaker value that disagrees is discarded and not stored. When no rule yields a value, value and provenance are both `unknown`.
- **FR-015**: A declared value is normalised with `sanitize_key()` and accepted only if it is an enum member other than `unknown`.

Storage:

- **FR-016**: `Installer::DB_VERSION` MUST be `7`. The `clicutcl_touch_events` definition MUST add `interaction_type`, `interaction_provenance`, `conversion_origin` and `conversion_origin_provenance`, each `NOT NULL DEFAULT 'unknown'`.
- **FR-017**: The touch-events readiness check (`clicutcl_touch_events_table_ready`) MUST keep the schema-6 column set and MUST NOT test the four columns. `create_tables()` MUST record a separate marker option, `clicutcl_touch_events_provenance_ready`: `1` when the table is ready and all four columns exist, `0` otherwise. `Installer::touch_events_provenance_ready()` returns true only for a stored `1`.
- **FR-028**: `Installer::TOUCH_EVENTS_MIN_DB_VERSION` MUST be `6`. `Touch_Events_Store::insert()` and `Conversions_Query::storage_ready()` MUST compare the stored version with that constant, not with `DB_VERSION`. Touch writes and the Conversions screen MUST NOT depend on the four columns, on the marker, or on the stored version reaching `7`.
- **FR-029**: `create_tables()` MUST record `clicutcl_db_version` `7` only when the schema-6 conditions hold and the four columns exist. When the schema-6 conditions hold and a column is missing it MUST record `6` if the stored version is lower, so that writes proceed, and leave the upgrade to be retried. It MUST never lower a stored version.
- **FR-030**: `Touch_Events_Store::record()` MUST remove the four keys from the row before the insert when `Installer::touch_events_provenance_ready()` is false. `build_row()` stays pure and always returns them.
- **FR-031**: When the stored version is `6` or higher and below `DB_VERSION`, `Installer::maybe_upgrade()` MUST run `create_tables()` only in a `wp-admin` request that is not an AJAX or `admin-post.php` request and comes from a logged-in user with `manage_options`, in a cron run, or under WP-CLI. It MUST NOT run it on a front-end, REST, `admin-ajax.php` or `admin-post.php` request, nor on an unauthenticated `wp-admin` request (WordPress fires `init` before `auth_redirect()`). When the stored version is below `6` it runs on any request, as today. The activation path (`Installer::run()`) is unchanged.
- **FR-018**: The upgrade MUST keep every existing row; rows written before it read `unknown` in all four columns.
- **FR-019**: `Touch_Events_Store::build_row()` MUST add the four keys from the classifier, clamped to the enums again at the point of writing. Its existing keys and their values MUST NOT change.
- **FR-020**: `build_row()` and `record()` MUST keep working when called with today's five arguments. The request signals are a sixth optional argument.
- **FR-021**: `Dispatcher::dispatch()` MUST pass `listed_automation_ua` for `browser` and `server` intakes, from a new `Bot_Request::matched_default_token()` that tests the user agent against the built-in `DEFAULT_TOKENS` only and applies no filter. `Bot_Request::matched_token()`, `tokens()` and the thank-you gate MUST behave as on the base commit. The user-agent string and the matched token MUST NOT be stored or logged by this slice.
- **FR-032**: `Woocommerce::build_purchase_meta()` MUST add `created_via`: the order's `get_created_via()` through `sanitize_key()`, or `''` when the method is missing. The key rides in `meta` like `customer_id` and `order_created_at` do today, so it is also in the queue payload and in what the sGTM and generic-collector destinations receive; `INTEGRATIONS.md` and the changelog MUST say so. EDD is not changed.
- **FR-022**: The four columns MUST follow the existing replay rule: replaced as a group, together with `intake`, only when a `server` or `webhook` write follows a `browser` row.
- **FR-023**: No acquisition column (`touch_source`, `touch_medium`, `touch_campaign`, `ft_source`, `ft_medium`, `ft_campaign`, `source_channel`) is read or written by the new code paths. The three dimensions (acquisition source, interaction type, conversion origin) live in separate columns and none is derived from another.

Reading:

- **FR-024**: `Conversions_Query::page()` and `each()` MUST select the four columns by the names above when `Installer::touch_events_provenance_ready()` is true and MUST issue the base commit's select list when it is false. Both lists MUST still exclude `visitor_id`, `session_id` and `event_id`.
- **FR-025**: `Interaction_Classifier::from_row()` MUST clamp a stored row to the enums and return `unknown` / `unknown` for a dimension whose value or provenance is missing, NULL or not an enum member.
- **FR-026**: `csv_header()`, `csv_row()`, `where_sql()`, `normalize_filters()`, `status_for()` and the admin list table MUST behave as on the base commit.
- **FR-027**: No file under `includes/Services/` changes. The 040 snapshot `docs/reference/agent-operations/core.json` and its test stay unedited and green.
- **FR-033**: `Privacy_Handler::export_touch_events_items()` (called by `export_user_data()`) MUST add the four columns to its select list when `Installer::touch_events_provenance_ready()` is true, and MUST export four labelled entries per row in both cases ("Interaction Type", "Interaction Type Provenance", "Conversion Origin", "Conversion Origin Provenance"), with values taken through `Interaction_Classifier::from_row()`.
- **FR-034**: The filter `clicutcl_thank_you_bot_user_agents` MUST have no effect on any of the four stored values. Its docblock and its `HOOKS-REFERENCE.md` entry MUST say so in one sentence.

### Security Requirements

- **SEC-001** (capability checks): this slice adds no route, AJAX action, ability, command or screen. The columns are read only through `Conversions_Query`, whose callers already gate on `manage_options` (Conversions screen and export) or on `Services\Access` (040). The classifier is not callable from any request by name.
- **SEC-002** (no PII, no credentials): the four columns hold enum constants only. The user agent, the matched bot token, the referrer, webhook secrets, the lifecycle token and signatures are never written to the table, an option, a transient or a log by this slice.
- **SEC-003** (bounded queries, hard limits): no query is added. `Conversions_Query::MAX_PER_PAGE` (100) and `MAX_EXPORT_ROWS` (50 000) and the exporter's `PAGE_SIZE` are unchanged; the only SQL edits are four names appended to two existing select lists (`Conversions_Query`, the personal-data exporter), each only when the marker says the columns exist. No index is added.
- **SEC-004** (no arbitrary SQL or PHP): column names are class constants; values are written through the existing prepared `INSERT`. No `eval`, no callable or class name taken from data, no dynamic column name.
- **SEC-005** (stored values are untrusted data): values are clamped to the enum on write (FR-019) and readers clamp again (FR-025; 040 does so with `Redactor::enum()`). A stored value is displayed or counted; it never selects a code path, a capability or a trust decision. `Conversions_Query::TRUSTED_INTAKES` keeps deciding which rows are listed; provenance does not.
- **SEC-006** (no escalation): FR-003, FR-004, FR-006 and FR-012. The fixture has a case for each route by which a client could try to reach `observed` or `verified`: payload provenance keys, payload `platform` and `created_via`, a spoofed user agent, a spoofed referrer, payload `source`.
- **SEC-007** (no filter reaches a classification): no hook, new or existing, lets site code set or change any of the four values. The classifier applies no filter, and its one request signal comes from `Bot_Request`'s built-in constant, not from the filtered list (FR-021, FR-034). A filter able to set `verified` or `observed` would defeat the ceiling rules.
- **SEC-008** (personal data): the four values describe the data subject's own event and `interaction_type` is an inference about them. They are included in the personal-data export (FR-033) and removed with the row on erasure and retention cleanup (BC-006).

### Backward Compatibility

- **BC-001**: WordPress 6.5 and PHP 8.1 remain the floor. Nothing here uses a function added after 6.5; there is nothing to feature-detect. The Abilities API (6.9+) is not touched by this slice.
- **BC-002**: Public signatures keep their existing parameters; new parameters are optional and last.
- **BC-003**: Existing rows are kept. No backfill is run: historical rows stay `unknown` rather than being classified from data that was not collected for the purpose.
- **BC-004**: The Conversions screen, its filters and the CSV export show and export what they do today.
- **BC-005**: `tests/unit/ConversionsQueryTest.php` and `TouchEventsConversionFieldsTest.php` pass unedited. Three existing assertions change because the requirement changed, and the PR names each: `tests/unit/WhatsappRefTest.php` pins the source text `public const DB_VERSION = 6;`; `tests/unit/TouchEventsStoreTest.php` (`test_insert_issues_no_query_while_the_schema_upgrade_is_incomplete`) and `tests/unit/ReviewRequestTest.php` (`test_no_query_runs_before_the_schema_upgrade`) use `Installer::DB_VERSION - 1` as "upgrade incomplete", which under FR-028 becomes `Installer::TOUCH_EVENTS_MIN_DB_VERSION - 1`. Every other case in those files passes unedited.
- **BC-006**: Retention cleanup and personal-data erasure work on whole rows and need no change. Uninstall removes the new marker option: it is added to `Installer::UNINSTALL_OPTION_NAMES`.
- **BC-007**: A site at schema 6 records and lists conversions exactly as before from the moment the new plugin files are in place, whatever happens to the schema-7 upgrade (FR-028 to FR-030).
- **BC-008**: The filter `clicutcl_thank_you_bot_user_agents` and the thank-you gate behave as on the base commit. Sites that customised the filter see no change in stored data.

### Non-Goals

- Admin columns or filters for the new values.
- CSV export columns.
- Browser-side detection in `clicutcl-attribution.js`, or any change to that script.
- New intake routes, or new fields in any route's documented request schema.
- Sending the four classified values to any destination adapter, the queue payload or the data layer. (`meta.created_via`, an input, does travel with the WooCommerce payload: FR-032.)
- A backfill of existing rows.
- A filter or setting to override or disable classification.
- An index on the new columns, or SQL aggregates over them. Counts per value in `get-attribution-summary` are a 040 change (Review decisions).
- Changing `Bot_Request`'s token list or filter, or the browser `BotDetector`.
- Detecting AI agents by user agent beyond the built-in token list, by IP, or by behaviour. No new enum value such as `crawler`.
- Listing `lifecycle` or `browser` rows in `Conversions_Query` (`TRUSTED_INTAKES` is unchanged).
- `created_via` for EDD.
- Any change under `includes/Services/`, `includes/Abilities/` or `includes/CLI/`.

### Key Entities

- **Classification**: `{ interaction_type, interaction_provenance, conversion_origin, conversion_origin_provenance }`, all enum strings.
- **Signals**: server-side request facts the caller passes to the classifier. One key in this slice: `listed_automation_ua` (bool).
- **Touch event row**: gains the four columns; everything else is unchanged.
- **Provenance-ready marker**: option `clicutcl_touch_events_provenance_ready` (`1` / `0`, not autoloaded), written by `create_tables()`. It decides whether writers and readers name the four columns. It gates nothing else.

## Success Criteria

- **SC-001**: Every case in `tests/fixtures/interaction-provenance/cases.json` passes, and no case whose intake is `browser` or `unknown` ends above `declared` except through `listed_automation_ua`, which ends at `observed`.
- **SC-002**: `tests/unit/InteractionClassifierTest.php` and `tests/unit/TouchEventsProvenanceColumnsTest.php` fail on the base commit and pass with the change. The second file covers the marker, the version rules, the upgrade-context rule, the unfiltered token signal, the WooCommerce `created_via` key and the exporter.
- **SC-003**: `composer test`, `composer phpstan`, `composer phpcs`, `composer phpcompat`, `npm run smoke` and `npm run quality:ratchet` pass with no new suppression, baseline entry or skipped test.
- **SC-004** (merge gate): `tools/qa/touch-events-db.test.php` passes on a disposable MySQL or MariaDB database, including the schema-6 to schema-7 step and the "columns missing" step, and the PR says on which database version it ran. The slice is not merged without this run; "not run" is not an accepted result.
- **SC-006**: In the unit tests and in the disposable-database script, a `record()` call on a schema-6 table without the four columns writes a row, and `Conversions_Query::page()` returns it.
- **SC-007**: The exporter test seeds a row with four non-`unknown` values and finds them in the export; with the marker off the export query does not name the columns.
- **SC-005**: With 040 merged, the conversions service returns the stored values for a seeded row and `unknown` for a pre-upgrade row, with no diff under `includes/Services/`.

## Known limitations

- `Conversions_Query` lists only `server` and `webhook` rows. `lifecycle` rows (`api_client` / `verified`, `rest_api` / `verified`) and `browser` rows (every `declared` value sent over the public route, and `browser_agent` / `observed` on that route) are stored but are not returned by list-conversions, the Conversions screen or the CSV. In this release they are visible only in the personal-data export and in the database.
- What list-conversions can therefore show: origin `web_form`, `checkout`, `rest_api`, `booking_system` on `server` and `webhook` rows; interaction `browser_agent` / `observed` when a built-in crawler or link-preview token made a server-side form or order hook fire; values declared by in-process PHP. Interaction is `unknown` on almost every listed row.
- `human_browser` is never set by the plugin in this release.
- `browser_agent` / `observed` rests on ten crawler and link-preview tokens. It is not a count of AI agents and must not be reported as one.
- EDD purchases are `checkout` / `observed`; only WooCommerce carries `created_via`.
- There is no admin column, CSV column or filter. An aggregate view needs `data.by_interaction` and `data.by_origin` in 040's `get-attribution-summary` (Review decisions); until 040 adds them the values can only be read row by row.
- Rows recorded between the plugin update and the completed schema-7 upgrade carry no values and read `unknown`.
- The cost of `ALTER TABLE ... ADD COLUMN` on a large `clicutcl_touch_events` table depends on the database version and engine and has not been measured. It no longer runs inside a visitor's request on a schema-6 site, but it does run inside an admin, cron or WP-CLI request, and what concurrent inserts do meanwhile was not measured either. The runbook tells operators of large sites to back up first and to run the upgrade from WP-CLI.

## Assumptions

- 040 is merged first and reads the four row keys named here, falling back to `unknown` when a key is absent.
- `dbDelta()` adds a missing `NOT NULL DEFAULT` column to an existing table. The queue `status` column was added the same way; the disposable-database script is the evidence for this table and is a merge gate (SC-004).
- `WC_Order::get_created_via()` returns `checkout`, `store-api`, `rest-api` or `admin` for the four common paths. Read from WooCommerce's source, not run here; T017 pins what the plugin does with the value, not what WooCommerce returns.
- `Meta`, `Google Ads`, `LinkedIn`, `Pinterest` and `TikTok` adapters build their payloads field by field and do not forward `meta.created_via`. Only `class-generic-collector-adapter.php` and `class-sgtm-adapter.php` were read; T001 confirms the other five.

## Review decisions

Eight findings were reviewed (PM, PO, security). The problems they describe are real. Most proposed changes are applied, some with a change noted below. Three proposals are not applied: two because another finding in the same review contradicts them, one because the decision is the maintainer's. One finding concerns other specs only.

Applied:

- **Conversion capture must not depend on the four columns (PO, blocker).** Applied as proposed: readiness keeps the schema-6 set, a separate marker, version 7 only when the columns exist, writes never gated on them (FR-017, FR-028 to FR-030, FR-024, US2 scenarios 4, 7, 8, 11, US3 scenario 5, runbook backup line). One change: the four keys are removed in `record()`, not in `build_row()`, so that `build_row()` stays pure. One addition the proposal implies: `insert()` and `storage_ready()` compare with a new `TOUCH_EVENTS_MIN_DB_VERSION` (6) instead of `DB_VERSION`, which changes one assertion each in `TouchEventsStoreTest` and `ReviewRequestTest` (BC-005).
- **Runtime risk of the upgrade (PM, major), the "if kept" list.** (a) FR-031: on a schema-6 site the upgrade runs only in a non-AJAX admin request, cron or WP-CLI. `is_admin()` alone is not enough because it is true for `admin-ajax.php`, which visitors call. (b) T014 is a merge gate (SC-004). (c) T017 and T018 are in scope; US1 scenario 10 holds in production for WooCommerce. (d) Known limitations states that `lifecycle` rows are not listed, and adds that `browser` rows are not listed either.
- **`created_via` in the WooCommerce payload (PO, major, part 1).** Applied (FR-032). The proposal called it one line plus a test; it also has an effect the old T018 treated as a stop condition: the generic-collector and sGTM adapters send the whole event, so the value reaches those destinations and the queue payload. It is a non-personal order attribute and `meta` already carries `customer_id` there, so the change is accepted and documented in `INTEGRATIONS.md` and the changelog.
- **Personal-data export (security, major; PO, minor, question 2).** Applied (US4, FR-033, SEC-008, SC-007). The finding names `export_user_data()`; the select list is in `export_touch_events_items()`, which it calls. The select is conditional on the marker so that an export cannot fail on a site where the columns are missing.
- **Unfiltered token source (security, minor).** Applied (FR-021, FR-034, SEC-007, US1 scenario 13). Of the two vocabulary options, the definition is taken: `browser_agent` is "an automated client that requests the site's pages, including crawlers and link previewers". A new `crawler` value was not added: 040's enum would clamp it to `unknown` until 040 is edited too, and the conversions list would gain nothing a reader can act on.
- **Definition of `verified` (security, minor).** Applied with the proposed sentence, in the Vocabulary and in the `DATA-MODEL.md` and `SECURITY-PRIVACY.md` rows of plan.md.

Accepted, but the edit lies in another spec:

- **`data.by_interaction` and `data.by_origin` in `get-attribution-summary` (PO, major, part 2).** Correct: without an aggregate the dimension can only be read row by row. The change is to 040's service and its frozen contract, so it is handed over (list below). On this side nothing more is needed: `Conversions_Query::each()` yields the four keys once the columns exist.

Rejected, with reasons:

- **Move 045 out of 2.0.0 to 2.1.0 (PM, major, first option).** Not decided here. It is a release-scope decision for the maintainer, and it needs edits in 048 (its Depends line, its FR-031 and FR-032, its US4 scenario 3 and its BC-003) and in 040's merge-order note that this revision could not make; changing only this spec would leave the set inconsistent. The reasons given for the move are addressed in place: the upgrade no longer runs in a visitor's request on a schema-6 site, a failed or pending upgrade no longer stops conversion capture, the real-database run is a merge gate, and WooCommerce purchases get a `verified` origin. What remains true is that interaction is `unknown` on almost every listed row (Known limitations). If the maintainer still moves the slice, nothing in 040 to 047 breaks; 048 needs the five edits above and its schema-7 statements removed.
- **Rename `verified` to `authenticated` (PO, major, part 3).** Rejected. The security review shows the opposite problem: a form-hook row and a `created_via` row are not authenticated at all, so `authenticated` would overstate two of the four rule families more than `verified` does. The concern behind the rename is met by the reworded definition and by the sentence "`verified` describes how the value was established, not the person" in both docs. 040 should put the same sentence in the description of its `provenance` output property (hand-over below). If a rename is still wanted before `core.json` is frozen, it needs a neutral word, and 040 and 045 must change together.
- **Document that `clicutcl_thank_you_bot_user_agents` now changes `interaction_type`, with a changelog line (PO, minor, question 4).** Superseded by the security finding: the filter no longer reaches the classifier, so there is no change for existing users to be told about. The docblock and `HOOKS-REFERENCE.md` get the opposite sentence (FR-034).

Not applicable to this spec:

- **Catalog symmetry (PO, major, "all").** Already closed in 040 (its open question 1 and Review decisions): ten operations, each with an ability name and a CLI path. 045 names no operation set and needs no edit; the values it stores reach both surfaces through the same 040 service.

Edits these decisions need in other specs (not made here; this revision was limited to `specs/045-agentic-attribution-dimensions/`):

- 040: add `data.by_interaction` and `data.by_origin` to `get-attribution-summary` (counts per enum value including `unknown`, counted in PHP from the rows `Conversions_Query::each()` already yields; no SQL change, and all `unknown` until 045 merges). This is the PO's aggregate view; it belongs in 040 because 045 changes nothing under `includes/Services/` and the contract is frozen in `core.json` there. Add to the description of the conversions `provenance` property: "`verified` describes how the value was established, not the person"; and to `interaction.type`: "`browser_agent` includes crawlers and link previewers". The status finding `storage.db_version_behind` should not read as "conversions are not being recorded" when the stored version is 6 or higher.
- 043: the Site Health debug example `"6 (expected 6)"` becomes `7` after this slice; a stored `6` with expected `7` means "upgrade pending", not "capture stopped".
- 047: the pins `db_version: 6` and `db.version = 6` become `7` once 045 is merged before it. If Playground's SQLite driver does not add the columns, the lab now still records conversions and reports version 6 with the marker `0`; 047 records which.
- 048: the upgrade notice (its FR-031) should say that conversions keep being recorded during the schema upgrade and that large sites should back up first; the translation catalog gains four exporter labels; `INTEGRATIONS.md` final pass keeps the `created_via` line. If the maintainer moves 045 to 2.1.0, the edits listed under the first rejected item apply instead.
