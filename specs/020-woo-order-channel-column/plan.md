# Plan: Woo order channel column

All changes are in `includes/admin/class-clicutcl-woocommerce-admin.php`. `resolve_order_channel()` builds a resolver payload (`utm_source`/`utm_medium` from `_clicutcl_ft_source`/`_medium`; each click ID and the `gad_source`/`oppref` markers from `_clicutcl_ft_<id>`, then `_clicutcl_lt_<id>`, then `_clicutcl_<id>`; `_clicutcl_ft_referrer` as referrer) and calls `Gf_Channel_Resolver::resolve()`. `Unknown` maps to no signal. The panel's click ID rows are generated from the provider's list, keeping the existing labels for Google, Facebook and LinkedIn. The resolver is not modified.

Tests: `tests/unit/WooOrderChannelColumnTest.php`.
