# Feature Specification: Woo orders list shows the first-touch channel and every click ID

**Feature Branch**: `Atroci/ct-r3-2-woo-order-channel`

**Created**: 2026-12-08

**Status**: Implemented (PHPUnit `WooOrderChannelColumnTest`). Source-present / runtime-unverified: not run on a live WooCommerce admin.

**Input**: GitHub issue [#256](https://github.com/vizuh/click-trail-handler/issues/256), steps 1 and 2 only. The Source column of the WooCommerce orders list read `Direct` for an order that carried only a click ID (gclid, msclkid, oppref), and the order panel listed only gclid, fbclid and li_fat_id. The Channel filter (step 3) and the "purchase sent" display (step 4) are not built; issue #256 stays open for them.

## User Scenarios & Testing

### User Story 1 - Merchant reads the first-touch channel of an order (Priority: P1)

A merchant opens the orders list. The Source column shows the channel of the order's first touch, from the same classifier the Gravity Forms fallback uses.

**Independent Test**: PHPUnit `tests/unit/WooOrderChannelColumnTest.php`.

**Acceptance Scenarios**:

1. **Given** an order whose first touch stored only a click ID (any ID in `Attribution_Provider::get_click_id_fields()`, or `oppref` / `gad_source`), **Then** the column shows that network's channel, not `Direct`.
2. **Given** a first touch from Microsoft Ads (`_clicutcl_ft_msclkid`, or source `bing` / medium `cpc`) and a later Google click (`_clicutcl_lt_gclid` or top-level `_clicutcl_gclid`), **Then** the column does not show `Google Ads`. A first touch from a newsletter (`newsletter` / `email`) followed by a Google click shows `newsletter / email`.
3. **Given** two mirrored journeys (first msclkid then gclid; first gclid then msclkid), **Then** each label follows its own first touch.
4. **Given** an order with no first-touch signal, **Then** the column falls back to the latest touch as a whole, then to the top-level click IDs.

### User Story 2 - Merchant sees every stored click ID and paid marker on the order (Priority: P2)

The Marketing Attribution panel lists each stored first-touch click ID and the `gad_source`, `gad_campaignid` and `oppref` markers (labelled with their raw key), escaped.

**Independent Test**: same PHPUnit file.

## Requirements

- **FR-001**: The column is a first-touch column. `resolve_order_channel()` builds one resolver payload from ONE touch: the first touch (`_clicutcl_ft_*`: source, medium, referrer, every click ID, `gad_source`, `gad_campaignid`, `oppref`) when it has any of those values. Keys of different touches are never mixed in one payload, so a later or leftover click ID cannot override the first touch.
- **FR-002**: Only when the first touch has no signal at all, the payload is the latest touch as a whole (`_clicutcl_lt_*`, same keys). Only when that has none either, the top-level click IDs and markers (`_clicutcl_<id>`) are used. The source, medium and referrer exist only on the first and latest touch.
- **FR-003**: The classifier is `Gf_Channel_Resolver` (not modified). When it finds no channel the column keeps the previous `first-touch source / medium` text, and `Direct` only when neither exists.
- **FR-004**: The order panel lists every click ID in `Attribution_Provider::get_click_id_fields()` stored as `_clicutcl_ft_<id>`, plus `gad_source`, `gad_campaignid` and `oppref` stored as `_clicutcl_ft_<marker>`, labelled with their raw key. No new meta keys. All output escaped.
- **FR-005**: Works on HPOS and legacy order screens (existing hooks unchanged).

### Decision table (touch used for the column)

| First touch (`ft_*`) has source, medium, referrer, click ID or marker | Latest touch (`lt_*`) has any | Payload |
|---|---|---|
| yes | any | `ft_*` only |
| no | yes | `lt_*` only |
| no | no | top-level `_clicutcl_<id>` click IDs and markers |
| no | no (and no top-level) | nothing: `Direct` |
