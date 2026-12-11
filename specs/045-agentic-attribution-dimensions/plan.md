# Implementation Plan: interaction_type and conversion_origin dimensions with provenance

**Branch**: `045-agentic-attribution-dimensions` | **Date**: 2026-12-11 | **Spec**: [spec.md](spec.md)

**Input**: [spec.md](spec.md); `specs/040-application-services/plan.md` (conversions contract, row key names); the files named below on `main` @ `5a77d42`; WordPress 7.2 stubs (`php-stubs/wordpress-stubs`).

## Summary

One new pure class, `CLICUTCL\Tracking\Interaction_Classifier`, decides two enum values and a provenance for each from an event payload, the server-set intake, the integration key and a small array of request signals. `Touch_Events_Store::build_row()` calls it; `Installer` adds four columns at schema 7 and records a separate marker when they exist; `record()` writes the four values only when the marker is set, and touch writes never wait for the columns. On a schema-6 site the upgrade runs only in admin, cron or WP-CLI requests. `Dispatcher::dispatch()` passes one request signal taken from `Bot_Request`'s built-in token list, without the filter. `Conversions_Query` and the personal-data exporter select the columns when the marker is set. The WooCommerce purchase payload gains `meta.created_via`. One option is added (the marker); no hook, filter, route, setting or query is added.

## Technical Context

**Language/Version**: PHP >= 8.1; WordPress >= 6.5

**Primary Dependencies**: spec 040 merged first (it reads the four row keys). Nothing new in `composer.json` or `package.json`.

**Storage**: `{prefix}clicutcl_touch_events`, four new columns, `Installer::DB_VERSION` 6 to 7. One new option, `clicutcl_touch_events_provenance_ready` (not autoloaded, removed on uninstall). No new transient or table.

**Testing**: PHPUnit 9.6 with `tests/bootstrap.php` (not edited); one JSON fixture; `tools/qa/touch-events-db.test.php` for the real upgrade on a disposable database (manual, not in CI, and a merge gate: spec SC-004).

**Target Platform**: every request that dispatches an event (public REST intake, form and commerce hooks, webhooks, lifecycle).

**Project Type**: single WordPress plugin.

**Performance Goals**: `classify()` is array lookups and string comparisons, no I/O. One `Bot_Request::matched_default_token()` call per `browser` or `server` dispatch (at most ten `strpos()` calls on the user agent, no filter). One `get_option()` read of the marker per touch write, per `Conversions_Query` read and per export page. The `INSERT` gains four short string values. A schema-6 site's front-end requests do no upgrade work beyond the existing version read.

**Constraints**: quality ratchet (no new `phpcs:ignore` / `phpcs:disable`, `@phpstan-ignore`, baseline entry, `ignoreErrors` rule or skipped test); no new SQL statement (two existing select lists gain four names each); no file under `includes/Services/`, `includes/Abilities/`, `includes/CLI/`; `clicutcl.php`, `class-clicutcl-core.php`, readmes, `docs/README.md`, `CODE-MAP.md`, `PLUGIN-OVERVIEW.md` and the version constants are not touched (owned by 040 and 048).

**Scale/Scope**: 1 new production file (about 200 lines), 7 touched production files (installer about 30 lines, the others a few lines each), 2 new test files, 1 fixture, 1 QA script extended, 3 existing test lines updated, 5 docs and the changelog.

## Constitution Check

`.specify/memory/constitution.md` is the unfilled template. The gates that apply are in `AGENTS.md`:

| Gate | How this plan meets it |
|---|---|
| Do not edit test expectations to fit | Three existing lines change, each because a requirement changed (spec BC-005), and the PR names them. `WhatsappRefTest` pins the literal `DB_VERSION = 6` (FR-016). `TouchEventsStoreTest` and `ReviewRequestTest` each express "upgrade incomplete" as `Installer::DB_VERSION - 1`; the write and read gate is now `TOUCH_EVENTS_MIN_DB_VERSION` (FR-028), so the expression becomes `Installer::TOUCH_EVENTS_MIN_DB_VERSION - 1`. The assertions themselves (no query below the gate) stay. |
| Tests fail on the base | Both new test files reference a class and columns that do not exist on the base (tasks T004, T007). |
| No loosened checks | No new SQL statement, so no new `phpcs:ignore`: the two select lists that gain names are already annotated and are extended with class constants. `Dispatcher` reads the user agent only through `Bot_Request`, which already owns the one suppressed superglobal read. |
| Docs triggers: storage | `DATA-MODEL.md`, `SECURITY-PRIVACY.md`, `OPERATIONS-RUNBOOK.md`, `changelog.txt`. |
| Docs triggers: integration behaviour | `INTEGRATIONS.md`: the WooCommerce purchase payload carries `meta.created_via`, which the sGTM and generic-collector destinations receive. |
| Docs triggers: hooks | `HOOKS-REFERENCE.md`: one sentence in the existing `clicutcl_thank_you_bot_user_agents` entry (it does not affect the stored dimensions). No hook is added or changed. |
| Docs triggers not hit | No route, auth, setting or file-layout doc change in this slice: `REST-API.md` and `SETTINGS-AND-ADMIN.md` are not touched. The new file under `includes/tracking/` is a `CODE-MAP.md` entry, which 048 owns (see Open questions). |

## Decisions

| Decision | Reason |
|---|---|
| The classifier takes `signals` as an argument instead of reading the request | Keeps it pure and lets the fixture state every input. `Dispatcher` is the one place that knows a request exists. |
| The only signal is `listed_automation_ua` (bool) | Passing a bool rather than the token or the user agent means neither can leak into storage. |
| The signal comes from `Bot_Request::matched_default_token()`, which reads `DEFAULT_TOKENS` without the filter | `matched_token()` applies `clicutcl_thank_you_bot_user_agents`. Feeding it to the classifier would let site code produce `observed` rows, against SEC-007, and would silently change stored data on sites that already customise the filter for the thank-you gate. A dedicated second token list was not added: the built-in list is the only tested one, and the classifier itself only sees a bool. |
| `browser_agent` is defined as "automated client that requests the site's pages, including crawlers and link previewers"; no `crawler` value | The ten built-in tokens are crawlers and link-preview fetchers. A new enum value would need 040's enum and `core.json` to change with it, and until then 040's clamp would turn it into `unknown`. The definition goes into `DATA-MODEL.md`; 040 is asked to repeat it in its property description. |
| Provenance keeps the name `verified` | Renaming it `authenticated` (PO review) would be wrong for form-hook and `created_via` rows, which are not authenticated (security review). The definition says what the value rests on; both docs carry "describes how the value was established, not the person". |
| No bot token does not mean `human_browser` | Any script can send a Chrome user agent. Treating the absence of a token as an observation would let a spoofed user agent produce `human_browser` / `observed`. Cost: `human_browser` appears only as `declared` until a later slice adds real evidence. |
| Signed webhooks set origin, not interaction | The signature authenticates the provider's server. It says nothing about how the person booked or filled the form on the provider's side. |
| `lifecycle` sets interaction `api_client` / `verified` | A lifecycle update has no end-user request at all: the event is created by a program holding the token. |
| Woo/EDD `purchase` without `created_via` is `checkout` / `observed`, not `verified` | Orders are also created from the admin and over the REST API, and outside `paid` trigger mode those can dispatch `purchase`. The hook firing shows an order exists, not that a shopper checkout made it. `verified` needs `meta.created_via`, which this slice adds to the WooCommerce payload (spec FR-032). EDD has no equivalent and stays `observed`. |
| `meta.created_via` rides in the event's `meta` | It is the path the classifier already reads, and it needs no new parameter through `Dispatcher::dispatch_commerce_event()`. Cost: the generic-collector and sGTM adapters send the whole event, so the value reaches those destinations and the queue payload, as `customer_id` and `order_created_at` already do. It is one of a handful of WooCommerce constants and says nothing about the buyer. Documented in `INTEGRATIONS.md`. |
| Form hooks give `web_form` / `verified` | Here `web_form` means "a supported form plugin's server-side submission hook fired", which is what the adapter proves. It does not claim the submission came from a rendered page rather than that plugin's own API. `DATA-MODEL.md` states the definition. |
| Verified rules key on `intake`, then integration | `Touch_Events_Store::integration_key()` falls back to `form.platform` and `meta.platform`, both client-controlled on the browser route. |
| `meta.created_via` is read only on `server` intake | On that intake the payload was built by PHP in this process. On any other intake it is client data. |
| Strongest level wins; the losing value is dropped | One value and one provenance per dimension keeps the columns and the 040 contract as they are. Storing both would need more columns. |
| Columns are `NOT NULL DEFAULT 'unknown'` | Existing rows then read `unknown` with no backfill and no NULL handling in readers, unlike `intake`. |
| The four columns are not part of touch-events readiness; a separate marker says whether they exist | Readiness and the stored version gate every touch write and the Conversions screen. Four optional columns must not be able to stop a lead or an order from being recorded when `dbDelta()` cannot add them (no `ALTER` privilege, a timeout on a large table, the SQLite driver). |
| Writes and reads gate on `TOUCH_EVENTS_MIN_DB_VERSION` (6), not on `DB_VERSION` | With `DB_VERSION` 7 and the old comparison, a schema-6 site would stop recording from the moment the plugin files change until the upgrade completes. Schema 6 has every column and the unique key the write path needs. |
| The four keys are dropped in `record()`, not in `build_row()` | `build_row()` is pure and its tests call it without options; the marker read belongs next to the insert. |
| On a schema-6 site, `maybe_upgrade()` runs only in non-AJAX admin, cron and WP-CLI requests | `Queue::register()` calls it on every request, so today the `ALTER TABLE` would run inside whichever visitor request comes first after the update. `is_admin()` alone is true for `admin-ajax.php` and `admin-post.php`, which visitors call, and for an anonymous `wp-admin` request before `auth_redirect()`, hence the `wp_doing_ajax()` and `admin-post.php` exclusions and the logged-in `manage_options` check. Below schema 6 the old rule stays, because there the write path is already paused and waiting is worse. |
| The exporter always emits the four entries and selects the columns only when the marker is set | An access request must not fail on a site where the columns are missing; such a site has no values to export, so `unknown` is the true answer. |
| The four columns ride the existing replay rule unchanged | `on_duplicate_clause()` already assigns every non-key column under the `browser` to `server`/`webhook` condition, so the values always describe the same write as `intake`. No edit to that method. When the marker is off the keys are absent from the row and from the clause. |
| Form integration keys are a constant in the classifier, pinned by a test | The classifier must not load `Form_Integration_Manager`. A test compares the constant with `PLATFORM_KEYS` plus `Ultimate_Member::PLATFORM`, the pattern `FormPlatformRegistryContractTest` uses. |
| No filter, and no existing filter feeds the classifier | spec SEC-007. |
| No reader helper in `Conversions_Query` | 040 clamps with `Redactor::enum()`. `Interaction_Classifier::from_row()` is the clamp for any other reader (the exporter uses it), so `Conversions_Query` changes by one constant, one private method and one comparison. |

## Class

### `CLICUTCL\Tracking\Interaction_Classifier` (new)

File: `includes/tracking/class-interaction-classifier.php`. The autoloader already resolves `CLICUTCL\Tracking\Foo_Bar` to `includes/tracking/class-foo-bar.php` (as for `Bot_Request`). `final`, static methods only, `ABSPATH` guard, no `use` of any other plugin class.

```php
public const INTERACTION_TYPES  = array( 'human_browser', 'browser_agent', 'api_client', 'unknown' );
public const CONVERSION_ORIGINS = array( 'web_form', 'checkout', 'rest_api', 'commerce_protocol', 'booking_system', 'unknown' );
public const PROVENANCES        = array( 'declared', 'observed', 'verified', 'unknown' );

public const COLUMNS = array( 'interaction_type', 'interaction_provenance', 'conversion_origin', 'conversion_origin_provenance' );

/** Integration keys whose server-side hook is a form submission. */
public const FORM_INTEGRATIONS = array(
	'contact-form-7', 'elementor_forms', 'everestforms', 'fluentform', 'formidable', 'forminator',
	'gravityforms', 'jetformbuilder', 'kadence_forms', 'metform', 'ninjaforms', 'sureforms', 'wpforms',
	'ultimate-member',
);

/** Webhook provider key => origin established by its signed webhook. */
public const WEBHOOK_ORIGINS = array( 'calendly' => 'booking_system', 'typeform' => 'web_form' );

/** Order `created_via` => origin, read on `server` intake only. */
public const CREATED_VIA_ORIGINS = array( 'checkout' => 'checkout', 'store-api' => 'checkout', 'rest-api' => 'rest_api' );

/**
 * @param array<string,mixed>                 $event_data  Event::to_array() payload.
 * @param string                              $intake      Touch_Events_Store::INTAKES key, set by the server.
 * @param string                              $integration Resolved integration key, '' when none.
 * @param array{listed_automation_ua?:bool}   $signals     Server-side request facts.
 * @return array{interaction_type:string,interaction_provenance:string,conversion_origin:string,conversion_origin_provenance:string}
 */
public static function classify( array $event_data, string $intake, string $integration = '', array $signals = array() ): array;

/** Clamp a classification or a stored row to the enums. Missing, NULL or invalid => unknown/unknown for that dimension. */
public static function from_row( array $row ): array;
```

WordPress functions used: `sanitize_key()` only (in the 7.2 stubs; present since 3.0).

### Rules

Each dimension is decided on its own. Within a dimension the first matching row of the table wins; the tables are ordered strongest level first.

Interaction:

| # | Condition | Value | Provenance |
|---|---|---|---|
| I1 | `intake === 'lifecycle'` | `api_client` | `verified` |
| I2 | `intake` is `browser` or `server`, and `signals['listed_automation_ua'] === true` | `browser_agent` | `observed` |
| I3 | `sanitize_key( meta.interaction_type )` is in `INTERACTION_TYPES` and is not `unknown` | that value | `declared` |
| I4 | otherwise | `unknown` | `unknown` |

Origin:

| # | Condition | Value | Provenance |
|---|---|---|---|
| O1 | `intake === 'webhook'` and `integration` is a key of `WEBHOOK_ORIGINS` | mapped value | `verified` |
| O2 | `intake === 'lifecycle'` | `rest_api` | `verified` |
| O3 | `intake === 'server'` and `integration` is in `FORM_INTEGRATIONS` | `web_form` | `verified` |
| O4 | `intake === 'server'`, `integration` is `woocommerce` or `edd`, `event_name === 'purchase'`, and `sanitize_key( meta.created_via )` is a key of `CREATED_VIA_ORIGINS` | mapped value | `verified` |
| O5 | as O4 but `meta.created_via` absent or empty | `checkout` | `observed` |
| O6 | `sanitize_key( meta.conversion_origin )` is in `CONVERSION_ORIGINS` and is not `unknown` | that value | `declared` |
| O7 | otherwise | `unknown` | `unknown` |

Notes:

- O4/O5: a non-empty `created_via` that is not a key of the map (for example `admin`) matches neither row and falls through to O6.
- `meta.*` values that are not scalar are treated as absent.
- `event_data['source']`, `attribution`, `page`, `identity`, `consent` and the referrer are not read.
- `meta.interaction_provenance` and `meta.conversion_origin_provenance` are not read.

### Data contracts

Input (`classify()`), JSON-shaped:

```text
event_data                    object
  .event_name                 string            read for O4/O5 only
  .meta                       object, optional
    .interaction_type         string, optional  declared value
    .conversion_origin        string, optional  declared value
    .created_via              string, optional  read on server intake only
intake                        string            server | webhook | lifecycle | browser | unknown
integration                   string            '' or a key of at most 40 chars (already sanitize_key'd by the store)
signals                       object
  .listed_automation_ua       bool, optional    default false
```

Output (`classify()` and `from_row()`):

```text
interaction_type              string  human_browser | browser_agent | api_client | unknown
interaction_provenance        string  declared | observed | verified | unknown
conversion_origin             string  web_form | checkout | rest_api | commerce_protocol | booking_system | unknown
conversion_origin_provenance  string  declared | observed | verified | unknown
```

Invariant: a value is `unknown` if and only if its provenance is `unknown`. `from_row()` enforces it by resetting both when either is invalid or when only one of the two is `unknown`.

Declared-value keys are `meta.interaction_type` and `meta.conversion_origin`. They are not added to any route's documented schema (non-goal); `EventV2::sanitize_array()` already carries unknown `meta` keys through. Whether a browser-route payload with these keys reaches `build_row()` unchanged through `Tracking_Controller` is an **assumption** to confirm in T001 (only `EventV2::sanitize_array()` and `Dispatcher::dispatch_from_v2()` were read).

Fixture `tests/fixtures/interaction-provenance/cases.json`:

```text
[
  {
    "name":        string, unique,
    "event":       object   (event_data),
    "intake":      string,
    "integration": string,
    "signals":     object,
    "expect":      { the four output keys }
  }
]
```

Required cases (names are free; one per line at least):

| Group | Cases |
|---|---|
| Defaults | empty event on each of the five intakes; unknown intake string |
| Declared | each non-`unknown` enum value for both dimensions on `browser`; capitals and spaces; invalid string; array; number; the string `unknown` |
| Ceiling | payload provenance keys set to `verified`; `meta.platform = woocommerce` + `meta.created_via = checkout` + `purchase` on `browser`; `form.platform = gravityforms` on `browser`; `source = server` on `browser`; integration `calendly` on `browser`; the same on `unknown` |
| User agent | listed token on `browser` with nothing declared; with `human_browser` declared; with `api_client` declared; listed token on `server`; on `webhook`; on `lifecycle`; on `unknown`; no token with nothing declared (stays `unknown`); no token with `human_browser` declared (stays `declared`) |
| Referrer | attribution referrer set to an AI assistant host, with and without a declared value: result equal to the same case without the referrer |
| Webhook | `calendly`, `typeform`, `hubspot`, unknown provider; `calendly` with a conflicting declared origin (verified wins) |
| Lifecycle | plain; with conflicting declared values (verified wins on both) |
| Forms | each `FORM_INTEGRATIONS` key on `server`; the same key on `browser` |
| Commerce | `woocommerce` and `edd` `purchase` with `created_via` of `checkout`, `store-api`, `rest-api`, `admin`, absent; `woocommerce` `add_to_cart`; `commerce_protocol` declared on a `server` Woo purchase without `created_via` (observed `checkout` wins) |

## Touched files

### `includes/database/class-installer.php`

- `DB_VERSION = 7`.
- New `public const TOUCH_EVENTS_MIN_DB_VERSION = 6;`: the schema level the touch write path and the Conversions screen need.
- New `private const TOUCH_EVENTS_PROVENANCE_READY_OPTION = 'clicutcl_touch_events_provenance_ready';`, added to `UNINSTALL_OPTION_NAMES`.
- New `public static function touch_events_provenance_ready(): bool`: true only when the option holds `1`.
- In the `$touch_events_sql` definition, after `landing_path`, four lines in `dbDelta()` format (one field per line):

```text
interaction_type varchar(20) NOT NULL DEFAULT 'unknown',
interaction_provenance varchar(10) NOT NULL DEFAULT 'unknown',
conversion_origin varchar(20) NOT NULL DEFAULT 'unknown',
conversion_origin_provenance varchar(10) NOT NULL DEFAULT 'unknown',
```

  The longest values are `commerce_protocol` (17) and `declared` / `verified` (8).
- `$touch_events_ready` is **not** changed: it keeps the schema-6 column set and the unique key.
- After it, in `create_tables()`:

```php
$provenance_ready = $touch_events_ready
	&& self::column_exists( $touch_events_table, 'interaction_type' )
	&& self::column_exists( $touch_events_table, 'interaction_provenance' )
	&& self::column_exists( $touch_events_table, 'conversion_origin' )
	&& self::column_exists( $touch_events_table, 'conversion_origin_provenance' );
update_option( self::TOUCH_EVENTS_PROVENANCE_READY_OPTION, $provenance_ready ? 1 : 0, false );
```

- Version recording. Today's condition (`$queue_ready`, the queue `status` column, `$touch_events_ready`, `$whatsapp_refs_ready`) is the schema-6 condition. When it holds:

```php
$reached = $provenance_ready ? self::DB_VERSION : self::TOUCH_EVENTS_MIN_DB_VERSION;
if ( $reached > (int) get_option( self::DB_VERSION_OPTION, 0 ) ) {
	update_option( self::DB_VERSION_OPTION, $reached, false );
}
```

  So `7` is recorded only when the four columns exist; a site whose columns could not be added sits at `6`, keeps recording, and retries. A stored version is never lowered.
- `maybe_upgrade()` gains one early return after the existing `$installed >= self::DB_VERSION` test:

```php
if ( $installed >= self::TOUCH_EVENTS_MIN_DB_VERSION && ! self::is_upgrade_context() ) {
	return;
}
```

  with `private static function is_upgrade_context(): bool` returning `( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() || ( is_admin() && ! wp_doing_ajax() )`. The hourly throttle (`clicutcl_db_upgrade_attempt`) and everything after it are unchanged, so a failing upgrade is attempted at most once an hour and only in those contexts.
- `run()` (activation, and `Queue`'s repair path at `class-queue.php:688`) is unchanged and runs in whatever context calls it.

Functions relied on, all in the 7.2 stubs: `dbDelta()`, `get_option()`, `update_option()`, `get_transient()`, `set_transient()`, `delete_transient()`, `is_admin()`, `wp_doing_ajax()` (4.7), `wp_doing_cron()` (4.8).

Upgrade behaviour after this change, for a site updating from schema 6:

| Moment | Stored version | Marker | Touch writes | Conversions screen | Four values |
|---|---|---|---|---|---|
| New files in place, no admin, cron or WP-CLI request yet | 6 | absent | yes, schema-6 columns | lists rows | not stored |
| Upgrade ran, columns added | 7 | 1 | yes, all columns | lists rows | stored |
| Upgrade ran, columns not added | 6 | 0 | yes, schema-6 columns | lists rows | not stored; retried hourly in the three contexts |

The only call to `maybe_upgrade()` found by grep in `includes/` and `clicutcl.php` is `includes/server-side/class-queue.php:89`, inside `Queue::register()`, which `includes/class-clicutcl-core.php:186` calls on every request. T001 confirms no caller was added since. `tests/unit/PurchaseTriggerSettingsTest.php` reads 2000 characters of source from `function maybe_upgrade` and asserts they do not contain `purchase_trigger`; the edit keeps that true.

### `includes/database/class-touch-events-store.php`

- `record()` and `build_row()` gain a sixth parameter `array $signals = array()`; `record()` forwards it.
- In `build_row()`, the integration key is computed once into a local, then:

```php
$classification = \CLICUTCL\Tracking\Interaction_Classifier::from_row(
	\CLICUTCL\Tracking\Interaction_Classifier::classify( $event_data, $row_intake, (string) $integration_key, $signals )
);
```

  where `$row_intake` is the already-clamped intake. The four keys are added to the returned array after `landing_path` and before `created_at`. `from_row()` is the write-time clamp (spec FR-019). `build_row()` reads no option.
- In `record()`, between `build_row()` and `insert()`:

```php
if ( ! Installer::touch_events_provenance_ready() ) {
	$row = array_diff_key( $row, array_flip( \CLICUTCL\Tracking\Interaction_Classifier::COLUMNS ) );
}
```

- In `insert()`, the version test compares with `Installer::TOUCH_EVENTS_MIN_DB_VERSION` instead of `Installer::DB_VERSION`. Its comment ("Do not write an unkeyed row while a schema upgrade is incomplete") stays true: the unique key is part of schema 6. Nothing else in `insert()` and nothing in `on_duplicate_clause()` changes: both work from `array_keys( $row )`.

### `includes/server-side/class-dispatcher.php`

In `dispatch()`, the `Touch_Events_Store::record()` call gains the sixth argument:

```php
in_array( $intake, array( 'browser', 'server' ), true )
	? array( 'listed_automation_ua' => '' !== \CLICUTCL\Tracking\Bot_Request::matched_default_token() )
	: array()
```

Nothing else in the class changes. `dispatch_from_v2()` already forwards `meta` and `$intake`. `dispatch()` does not call `Bot_Request::matched_token()` or `tokens()`.

### `includes/tracking/class-bot-request.php`

- New `public static function matched_default_token(): string`: the first entry of `DEFAULT_TOKENS` found in the current request's user agent, or `''`. No `apply_filters()` call. It shares the user-agent read and the `strpos()` loop with `matched_token()` through a private helper; `matched_token()`, `tokens()`, `is_non_buyer()` and `log_gated()` return what they return on the base commit.
- `DEFAULT_TOKENS` stays private and unchanged.
- The filter docblock in `tokens()` gains one sentence: the filter does not affect the `interaction_type` stored on touch events, which uses the built-in list only.

### `includes/admin/class-conversions-query.php`

- `COLUMNS` is unchanged. New `private const PROVENANCE_COLUMNS = ', interaction_type, interaction_provenance, conversion_origin, conversion_origin_provenance';` and `private static function columns(): string` returning `COLUMNS`, plus `PROVENANCE_COLUMNS` when `Installer::touch_events_provenance_ready()` is true. `page()` and `each()` interpolate `self::columns()` where they interpolate `self::COLUMNS` today. Both strings are class constants, so the existing `phpcs` annotations on those two statements still describe them; no new suppression.
- `storage_ready()` compares the stored version with `Installer::TOUCH_EVENTS_MIN_DB_VERSION`.
- Nothing else: `csv_header()` and `csv_row()` name their cells explicitly and are unaffected; `TRUSTED_INTAKES` is unchanged.

### `includes/privacy/class-privacy-handler.php`

In `export_touch_events_items()`:

- the select list gains the four names when `Installer::touch_events_provenance_ready()` is true. They come from `Interaction_Classifier::COLUMNS` (class constants, no request data) in a local `$provenance_columns` string that is `''` when the marker is off, interpolated into the same string literal that already interpolates `{$table_escaped}`, so the existing `InterpolatedNotPrepared` annotation on that line covers it. If `composer phpcs` reports anything new there, stop and report; do not add a suppression;
- each row is passed through `Interaction_Classifier::from_row()` and four entries are appended to the item's `data`, after "Integration": `__( 'Interaction Type', … )`, `__( 'Interaction Type Provenance', … )`, `__( 'Conversion Origin', … )`, `__( 'Conversion Origin Provenance', … )`, each value an enum string.

`erase_touch_events()` deletes whole rows and is not edited. Four new translatable strings; 048 refreshes the catalogs.

### `includes/integrations/class-woocommerce.php`

`build_purchase_meta()` returns one more key, following the method's existing `method_exists()` pattern:

```php
'created_via' => method_exists( $order, 'get_created_via' ) ? sanitize_key( (string) $order->get_created_via() ) : '',
```

`includes/integrations/class-edd.php` is not edited.

### `tools/qa/touch-events-db.test.php`

After the existing v3 migration block, add:

1. Schema-6 block: drop the four columns with `ALTER TABLE`, delete the marker option, insert a row, set the version option to 6, run `Installer::run()`, then check: version is 7; marker is 1; the row is present; its four columns are `unknown`.
2. A `record()` with `intake = 'lifecycle'` stores `api_client` / `verified` / `rest_api` / `verified`; a `browser` row followed by a `server` write with the same event key and a form integration ends with `web_form` / `verified` and `intake = 'server'`; a `server` row followed by a `browser` replay keeps the server values.
3. Columns-missing block: drop the four columns again, set the version to 6 and the marker to 0 (the state `create_tables()` leaves when `dbDelta()` cannot add them), call `Touch_Events_Store::record()` for an attributed `server` form event, and check that the row exists, that `Conversions_Query::storage_ready()` is true and that `Conversions_Query::page()` returns the row without a database error. Then run `Installer::run()` and check version 7, marker 1 and that the row reads `unknown`.

Update the final `PASS` line.

### Existing tests

- `tests/unit/WhatsappRefTest.php`: `public const DB_VERSION = 6;` becomes `public const DB_VERSION = 7;`.
- `tests/unit/TouchEventsStoreTest.php`, `test_insert_issues_no_query_while_the_schema_upgrade_is_incomplete`: `\CLICUTCL\Database\Installer::DB_VERSION - 1` becomes `\CLICUTCL\Database\Installer::TOUCH_EVENTS_MIN_DB_VERSION - 1`.
- `tests/unit/ReviewRequestTest.php`, `test_no_query_runs_before_the_schema_upgrade`: the same replacement.

All three are requirement changes named in the PR. `tests/unit/UninstallCompletenessTest.php` is not edited; it must stay green with the new option in `UNINSTALL_OPTION_NAMES`.

## Project Structure

### Documentation (this feature)

```text
specs/045-agentic-attribution-dimensions/
├── spec.md
├── plan.md
└── tasks.md
```

### Source Code (repository root)

```text
includes/
├── tracking/class-interaction-classifier.php      new
├── tracking/class-bot-request.php                 matched_default_token(), one docblock sentence
├── database/class-installer.php                   DB_VERSION 7, DDL, marker, version rule, upgrade context
├── database/class-touch-events-store.php          build_row(), record(), insert() version gate
├── server-side/class-dispatcher.php               one argument in dispatch()
├── admin/class-conversions-query.php              columns(), storage_ready()
├── privacy/class-privacy-handler.php              export_touch_events_items()
└── integrations/class-woocommerce.php             created_via in build_purchase_meta()
tests/
├── fixtures/interaction-provenance/cases.json     new
├── unit/InteractionClassifierTest.php             new
├── unit/TouchEventsProvenanceColumnsTest.php      new
├── unit/WhatsappRefTest.php                       one literal
├── unit/TouchEventsStoreTest.php                  one expression
└── unit/ReviewRequestTest.php                     one expression
tools/qa/touch-events-db.test.php                  schema-6 upgrade and columns-missing blocks
docs/
├── architecture/DATA-MODEL.md
├── guides/SECURITY-PRIVACY.md
├── guides/OPERATIONS-RUNBOOK.md
├── reference/INTEGRATIONS.md                      WooCommerce meta.created_via
└── reference/HOOKS-REFERENCE.md                   one sentence in an existing entry
changelog.txt                                      Unreleased
```

**Structure Decision**: the classifier sits beside `Bot_Request` in `includes/tracking/`, the namespace that already holds request-level tracking policy. No new directory.

## Test design

`tests/unit/InteractionClassifierTest.php`

- Data provider over the fixture; asserts the four keys with `assertSame`.
- Fixture integrity: unique names; every `expect` value is an enum member; every required group in the table above has at least one case (by a `group` key or name prefix).
- Property check over the whole fixture: no case with intake `browser` or `unknown` has a `verified` value; `observed` appears on those intakes only with `listed_automation_ua`.
- `FORM_INTEGRATIONS` equals the values of `Form_Integration_Manager::PLATFORM_KEYS` plus `Ultimate_Member::PLATFORM` (read the constants; if loading those classes needs doubles the bootstrap lacks, compare against the source text as `WhatsappRefTest` does and say so in the test docblock).
- `WEBHOOK_ORIGINS` keys are a subset of the provider keys in `Tracking_Controller::provider_adapter()` (source-level).
- `from_row()`: valid row passes through; NULL, missing key, non-enum string, value set with provenance `unknown`, and `unknown` value with provenance `verified` all give `unknown` / `unknown` for that dimension.
- Purity guard: the class file contains none of `$_SERVER`, `$_GET`, `$_POST`, `get_option`, `apply_filters`, `$wpdb`, `time(`.

`tests/unit/TouchEventsProvenanceColumnsTest.php`

Row building:

- `build_row()` with five arguments returns the four keys, all `unknown` for an empty-signal `unknown`-intake event, whatever the marker option holds.
- `build_row()` for: `lifecycle`; `server` + `gravityforms`; `server` Woo purchase with and without `created_via`; `browser` with declared values; `browser` with `listed_automation_ua`.
- Clamping: a declared out-of-enum value is stored as `unknown`.
- Separation: for an event with full first- and last-touch attribution, the `touch_*`, `ft_*`, `source_channel`, `intake`, `integration` values equal those of the same event built on the base expectations (literals in the test), whatever the classification.
- Key order: the row's keys end `..., landing_path, interaction_type, interaction_provenance, conversion_origin, conversion_origin_provenance, created_at`.
- `on_duplicate_clause( array_keys( $row ) )` contains an `IF(` assignment for each of the four columns and still assigns `intake` last.

Marker and version gate (recording `$wpdb` double, options through `$GLOBALS['clicktrail_test_options']`, as `TouchEventsStoreTest` does):

- version 7, marker 1: `record()` issues one `INSERT` naming the four columns.
- version 6, readiness 1, marker 0: one `INSERT`, none of the four names in it (spec US2 scenario 7).
- version 6, readiness 1, marker absent: the same (US2 scenario 8).
- version 5: no query.
- `Conversions_Query::storage_ready()` is true at version 6 and false at version 5.
- `Conversions_Query::page()` and `each()`: with marker 1 the issued `SELECT` names the four columns; with marker 0 or absent it equals the base select list; in both it does not contain `visitor_id`, `session_id` or `event_id`.
- `csv_header()` has 15 entries and none of the four names; `csv_row()` of a row carrying the four keys has 15 cells.

Schema and upgrade (source-level where the installer cannot run under the unit bootstrap, as `WhatsappRefTest` and `PurchaseTriggerSettingsTest` do for this file):

- `Installer::DB_VERSION === 7`, `Installer::TOUCH_EVENTS_MIN_DB_VERSION === 6`.
- The DDL text contains the four column lines with `NOT NULL DEFAULT 'unknown'`.
- The `$touch_events_ready` expression does not name any of the four columns; the `$provenance_ready` expression calls `column_exists` for each.
- `clicutcl_touch_events_provenance_ready` is in `UNINSTALL_OPTION_NAMES`.
- `maybe_upgrade()` source contains the `TOUCH_EVENTS_MIN_DB_VERSION` test and the `is_upgrade_context()` call before `create_tables()`; `is_upgrade_context()` names `WP_CLI`, `wp_doing_cron`, `is_admin` and `wp_doing_ajax`.
- If `Installer::maybe_upgrade()` can run under the bootstrap with a `dbDelta()` double (helper file, not `tests/bootstrap.php`): stored version 6 and a front-end context gives zero `dbDelta()` calls and no transient write; stored version 6 and an admin non-AJAX context gives the calls; stored version 6 and admin + AJAX gives zero; stored version 5 and a front-end context gives the calls. If it cannot, the source-level assertions above stand alone and the disposable-database script covers the behaviour; the test docblock says which.

Dispatcher wiring and the filter (`$_SERVER['HTTP_USER_AGENT']` set in the test, restored in `tearDown()`; filter doubles through `$GLOBALS['clicktrail_test_filters']`, unset in `tearDown()`):

- Googlebot user agent, `Dispatcher::dispatch_from_v2( $event, 'browser' )`: the `INSERT` values include `browser_agent` and `observed`. The same call with intake `webhook`: they do not.
- Chrome user agent on `browser`: interaction `unknown`.
- Filter `clicutcl_thank_you_bot_user_agents` returning `array( 'chrome' )`, Chrome user agent, `browser`: interaction still `unknown`, while `Bot_Request::matched_token()` returns `chrome` (the gate still honours the filter).
- The filter returning `array()`, Googlebot user agent, `browser`: still `browser_agent` / `observed`, while `Bot_Request::matched_token()` returns `''`.
- Source-level: `class-dispatcher.php` contains `matched_default_token(` and no `matched_token(`.
- The real `Dispatcher` is already loaded by `DeliveryBreakerTest` and others; doubles those tests define privately go in `tests/helpers/interaction-provenance-doubles.php`, not in `tests/bootstrap.php`.

WooCommerce:

- The purchase payload's `meta.created_via` equals the order double's `get_created_via()` through `sanitize_key()`; an order double without the method gives `''`.
- The row built from that payload on `server` intake is `checkout` / `verified` for `checkout` and `store-api`, `rest_api` / `verified` for `rest-api`, and has no origin from the commerce rule for `admin`.

Personal-data export:

- Marker 1, one seeded row with `browser_agent`, `observed`, `web_form`, `verified`: the export item's `data` contains the four labelled entries with those values, and the issued `SELECT` names the four columns.
- Marker 0: the `SELECT` equals the base statement; the four entries are present and read `unknown`.
- A seeded non-enum value is exported as `unknown`.

Both new files fail on the base: the class does not exist, and `build_row()` returns no such keys.

Not covered by PHPUnit: the real `dbDelta()` upgrade, the `ON DUPLICATE KEY` replacement on a real server, a real `INSERT` and `SELECT` against a table without the four columns, and `ALTER TABLE` cost. The first three are covered by `tools/qa/touch-events-db.test.php`, whose run is a merge gate (T014); the fourth is not measured.

## Documentation

| File | Change |
|---|---|
| `docs/architecture/DATA-MODEL.md` | In the `wp_clicutcl_touch_events` column list: the four columns (schema 7), the enums, the provenance levels and what each may rest on, the rule tables in prose, the definition of `web_form`, `checkout` and `browser_agent` ("an automated client that requests the site's pages, including crawlers and link previewers; not evidence of an AI agent"), "existing rows read `unknown`, no backfill", and that the replay rule covers them. For `verified`, this sentence verbatim: "the value follows from a server-side fact the client cannot set (a signed webhook, the lifecycle token, a form plugin's server-side hook, `created_via`); it does not mean the sender was authenticated, except for webhook and lifecycle intakes." State that acquisition source, interaction type and conversion origin are three separate dimensions. Add the option `clicutcl_touch_events_provenance_ready` to the options list, and state that touch writes need schema 6, not 7. State which rows `Conversions_Query` lists (spec Known limitations). This file is the one source of truth for the definitions. |
| `docs/guides/SECURITY-PRIVACY.md` | Short section: the columns hold enum constants, no user agent or token is stored; a client can reach at most `declared`; no filter can change a value; the same `verified` sentence verbatim, followed by "`verified` describes how the value was established, not the person, and is not a fraud verdict"; values are data for display and must not drive trust decisions; they are included in the personal-data export and erased with the row; they are not in the CSV export. Link to `DATA-MODEL.md` instead of repeating the tables. |
| `docs/guides/OPERATIONS-RUNBOOK.md` | The "Verify `clicutcl_db_version = 6`" line becomes 7 and adds `clicutcl_touch_events_provenance_ready = 1`. New text in the same place: the schema-7 step adds four columns to `clicutcl_touch_events`; on a site already at schema 6 it runs on the first `wp-admin` screen load, cron run or WP-CLI command after the update, not on a visitor request; back up the database before updating a site with a large touch-events table, and prefer running the upgrade from WP-CLI there (any `wp` command that loads the plugin triggers it); if the version stays at 6 the columns could not be added, conversions are still recorded and listed, the four values are not stored, and the attempt repeats hourly. Under "Conversions screen shows nothing", "the schema is 6" becomes "the schema is 6 or higher". 043 edits other sections of this file. |
| `docs/reference/INTEGRATIONS.md` | WooCommerce section: the purchase event's `meta` carries `created_via` (the order's own value); it is used for the conversion origin and, like the rest of `meta`, is part of what the sGTM and generic-collector destinations receive. |
| `docs/reference/HOOKS-REFERENCE.md` | In the `clicutcl_thank_you_bot_user_agents` entry, one sentence: the filter does not affect the `interaction_type` stored on touch events; that uses the built-in list only. |
| `changelog.txt` | Lines under `= Unreleased =`: `Database:` schema 7, the four columns, defaults, no backfill, conversions keep being recorded while the upgrade is pending or if it fails, large sites should back up first, the database version the disposable-database script ran on; `Changed:` WooCommerce purchase payload carries `meta.created_via` (also received by sGTM and generic-collector endpoints); `Privacy:` the personal-data export includes the four values. |

Historical statements such as "(schema 6)" beside `intake` in `DATA-MODEL.md`, `INTEGRATIONS.md` and `SETTINGS-AND-ADMIN.md` describe when those columns were added and stay as they are.

## Risks

| Risk | Handling |
|---|---|
| `dbDelta()` fails to add the columns on some host | Conversions keep being recorded with the schema-6 columns; the marker stays 0, the version stays 6, the attempt repeats hourly in admin, cron and WP-CLI requests. Covered by unit cases and the columns-missing block of the QA script. |
| `ALTER TABLE` rebuilds a large table on older MySQL/MariaDB | Not measured. It no longer runs in a visitor request on a schema-6 site. Runbook and changelog tell operators to back up and to use WP-CLI on large sites. An admin screen load can still be the request that waits. |
| A site never gets an admin, cron or WP-CLI request | It stays at schema 6 and loses nothing but the four values. WordPress spawns cron from front-end traffic unless it is disabled, in which case a system cron calls `wp-cron.php`. |
| The marker and the table disagree (option deleted, column dropped by hand) | Marker lost: rows are written without the values until the next `create_tables()` run. Column dropped with marker 1: inserts fail like any write to a damaged table; not handled. |
| Readers treat `verified` as "a real customer" or "authenticated" | The reworded definition in `DATA-MODEL.md` and `SECURITY-PRIVACY.md`; 040 is asked to repeat it in the property description; 046 skills repeat that stored values are data. |
| Readers report `browser_agent` rows as AI-agent conversions | Definition in the Vocabulary and `DATA-MODEL.md`; spec Known limitations; 040 is asked to repeat it. |
| Most rows are `unknown` for interaction, and `lifecycle` and `browser` rows are not listed | Stated in spec Known limitations and in `DATA-MODEL.md`. It is the honest result of having no browser-side signal in this slice. |
| `meta.created_via` reaches sGTM and generic-collector endpoints | Accepted: a non-personal order attribute beside values already sent. Documented in `INTEGRATIONS.md` and the changelog. |
| The gate change lets a write through that the old gate stopped | Only for stored version 6 with `DB_VERSION` 7, which is the intended case. Below 6 nothing changes. Pinned by the version-5 cases. |
| Playground's SQLite backend (047) may not accept the DDL or the upsert | With the marker, a failed column add no longer stops recording there. What the driver does is 047's to record. |

## Open questions

1. **Release target.** The PM review proposes moving this slice from 2.0.0 to 2.1.0. Not decided here (spec Review decisions). The slice is written so that either choice works; moving it needs edits in 048 only.
2. **`changelog.txt` and `CODE-MAP.md` ownership.** The release plan gives both to 040 and 048, while this slice's requirements ask for changelog entries. The plan adds its lines under `= Unreleased =` (a merge conflict there is a few lines) and leaves the `CODE-MAP.md` entry for `class-interaction-classifier.php` to 048. Confirm.
3. **HubSpot webhook origin.** Left `unknown`. If its events are known to come from HubSpot forms, `web_form` could be mapped; that needs evidence from the adapter's payloads.
4. **Aggregate view.** `data.by_interaction` and `data.by_origin` in 040's `get-attribution-summary` are handed to 040 (spec Review decisions). Until 040 takes them, the dimension is readable only row by row.
5. **Empty `created_via`.** An order created by other code with an empty `created_via` is `checkout` / `observed` under rule O5. Now that WooCommerce orders always carry the key, an empty value could instead give no origin. Left as specified; raise it if T017 shows it matters.

Closed by the review (kept here so earlier references resolve): `created_via` in the WooCommerce payload is in scope (was question 1); the personal-data export includes the columns (was question 2); the bot filter does not feed the classifier, and its docblock says so (was question 4).
