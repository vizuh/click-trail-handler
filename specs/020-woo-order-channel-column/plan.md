# Plan: Woo order channel column

All changes are in `includes/admin/class-clicutcl-woocommerce-admin.php`. `resolve_order_channel()` reads one touch at a time through `read_touch_payload()` in this order and stops at the first touch that has a value: `_clicutcl_ft_*` (source, medium, referrer, click IDs, markers), then `_clicutcl_lt_*` (same keys), then the top-level `_clicutcl_<id>` click IDs and markers. It passes that single payload to `Gf_Channel_Resolver::resolve()`; `Unknown` maps to no signal and the caller keeps the `source / medium` text, then `Direct`. Values of different touches are never combined. The panel's click ID rows are generated from the provider's list (existing labels for Google, Facebook, LinkedIn) plus the `gad_source`, `gad_campaignid` and `oppref` markers under their raw key. The resolver is not modified.

A referrer on the first touch counts as first-touch signal, so an organic first visit is not replaced by a later click ID.

Tests: `tests/unit/WooOrderChannelColumnTest.php` (single-touch cases, mirrored journeys, fallbacks, one case per provider click ID plus `oppref` and `gad_source`, panel markers).
