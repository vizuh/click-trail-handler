# Feature Specification: WooCommerce order attribution coverage

**Feature Branch**: `Atroci/ct-r3-3-coverage-widget`

**Created**: 2026-12-09

**Status**: Implemented (PHPUnit `OrderAttributionCoverageTest`). Source-present / runtime-unverified: the query shapes were checked against WooCommerce and WordPress source and exercised only against test doubles; no live WooCommerce store (legacy or HPOS) and no MySQL 8 was queried.

**Input**: GitHub issue [#260](https://github.com/vizuh/click-trail-handler/issues/260), step 1 only (WooCommerce, read-only, no new table). When capture silently stops (cache, consent, a theme change) nothing tells the site owner. Step 2 (forms coverage, optional alert or email) is not part of this feature.

## User Scenarios & Testing

### User Story 1 - Owner sees how many recent orders carry attribution (Priority: P1)

On a WooCommerce site the dashboard widget and Diagnostics show "x of y orders carry attribution (last 7 days)" and the same for 30 days.

**Independent Test**: PHPUnit `tests/unit/OrderAttributionCoverageTest.php`.

**Acceptance Scenarios**:

1. **Given** orders in the last 7 and 30 days with a stored `_clicutcl_ft_source`, a stored click ID, neither, and a checkout consent snapshot with `marketing:false`, **Then** each window reports total, attributed, consent-denied and unattributed counts that add up to the total.
2. **Given** an order outside a window, **Then** it is not counted in that window.
3. **Given** WooCommerce is inactive, or a window has no orders, **Then** nothing new is shown and no Site Health test is registered.

### User Story 2 - Owner is warned when capture stops (Priority: P1)

A Site Health test recommends action when the share of eligible orders that carry attribution in the last 7 days is below a threshold while orders keep arriving.

**Acceptance Scenarios**:

1. **Given** at least 10 eligible orders and a share below 50%, **Then** the test reports `recommended`; at exactly 50% or above it reports `good`.
2. **Given** fewer than 10 eligible orders, **Then** the test reports `good` and says there are too few orders to judge.
3. **Given** consent-denied orders, **Then** they are left out of the denominator and of the minimum.

## Requirements

- **FR-001**: `CLICUTCL\Intelligence\Order_Attribution_Coverage` counts orders per storage, because WooCommerce ignores `meta_query` in `wc_get_orders()` on legacy post storage (every count would equal the total, and WooCommerce 9.2+ warns): on HPOS (`OrderUtil::custom_orders_table_usage_is_enabled()`, guarded with `class_exists`) through `wc_get_orders()` count queries (`paginate`, `return => ids`, `date_created`); on legacy post storage through a count-only `WP_Query` (`post_type => shop_order`, `fields => ids`, `posts_per_page => 1`, a `post_date_gmt` date query and the meta query). Both count only `shop_order` (never refunds) in the statuses `wc_get_order_statuses()` lists except `wc-checkout-draft`, so abandoned Checkout-block drafts and refund rows do not inflate the total. No table, no external call, no write other than one transient.
- **FR-002**: An order is attributed when it stores a non-empty `_clicutcl_ft_source` or any click ID (`_clicutcl_<id>`, `_clicutcl_ft_<id>`, `_clicutcl_lt_<id>` for the canonical click IDs of `Attribution_Provider`). The key match is one `meta_key IN (...)` clause (`'key' => $keys`, `'compare_key' => 'IN'`) over that explicit list: one join on both engines, to stay under the 61-table join limit (same reason as `Woo_Order_Privacy::managed_meta_query()`), and no `REGEXP`, which MySQL 8.0.22+ rejects (error 3995) against the binary-cast key column HPOS generates.
- **FR-003**: Consent-denied is read from the consent snapshot `_clicutcl_consent`, which ClickTrail stores on every order it sees before the consent gate that skips attribution. A snapshot containing `"marketing":false` counts as consent-denied, which covers an explicit denial and a checkout where no choice was made yet. An order that also stores attribution counts as attributed, never as denied. Orders without a snapshot (created before the snapshot existed or before ClickTrail was active) have no consent marker: their consent state is unknown and they count as unattributed.
- **FR-004**: The result is cached in the transient `clicutcl_order_attribution_coverage` for 5 minutes. Uninstall already removes it through the `_transient_clicutcl_*` sweep; `uninstall.php` is unchanged.
- **FR-005**: Site Health test `clicutcl_order_attribution_coverage` (registered only when `wc_get_orders` exists). Every result carries `'test' => 'clicutcl_order_attribution_coverage'` (and a badge); the Site Health screen discards a result without a string `test` key. Threshold and minimum are filterable: `clicutcl_attribution_coverage_threshold` (default 50, clamped 1-100) and `clicutcl_attribution_coverage_min_orders` (default 10, minimum 1). No settings screen.
- **FR-006**: All output is escaped. The dashboard widget (visible to every role that reaches wp-admin) shows the order rows only to users with `manage_woocommerce`; the Diagnostics page is already `manage_options`.
- **FR-007**: Docs: `docs/guides/SETTINGS-AND-ADMIN.md`, `docs/guides/OPERATIONS-RUNBOOK.md`, `docs/reference/HOOKS-REFERENCE.md`, `docs/architecture/DATA-MODEL.md`, `docs/architecture/CODE-MAP.md`.

## Known limitations

- Only real orders in non-draft statuses are counted (pending, failed and cancelled included), because attribution is written when the order is created.
- Orders from before ClickTrail was installed lower the 30-day share until they age out.
- The `"marketing":false` match is a substring match on the stored JSON snapshot; a future snapshot shape that drops the `marketing` key would need this updated.
- A buyer who only ever arrived direct (no UTM, click ID or external referrer) gets no first-touch source, so the order counts as unattributed while capture works. Stores with mostly direct buyers can sit under the threshold.
- Orders not placed through the storefront checkout (admin-created, REST, subscription renewals) carry no consent snapshot and count as unattributed. Existing code does not read `created_via`, so they are not excluded here.
- Cleanup (`cookie_days` retention) purges ClickTrail order meta, including the consent snapshot, from old orders, so with a short retention the older part of the 30-day window reads as unattributed.
