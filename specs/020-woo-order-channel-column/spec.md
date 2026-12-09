# Spec: Woo orders list shows the resolved channel and every click ID (#256, steps 1-2)

**Status**: Implemented. Closes #256 for steps 1 and 2 only; the Channel filter and "purchase sent" display are out of scope.

## Requirements

- FR-001: The Source column of the WooCommerce orders list shows the channel computed by the existing `Gf_Channel_Resolver` from the order's stored first-touch values, click IDs and paid markers. An order with only a gclid, msclkid or oppref no longer reads Direct.
- FR-002: When the resolver finds no signal, the column keeps the previous `source / medium` text, and `Direct` only when neither exists.
- FR-003: The order panel lists every click ID in `Attribution_Provider::get_click_id_fields()` that is stored as `_clicutcl_ft_<id>`. No new meta keys. All output escaped.
- FR-004: Works on HPOS and legacy order screens (existing hooks unchanged).
