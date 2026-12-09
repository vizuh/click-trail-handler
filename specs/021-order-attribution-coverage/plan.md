# Implementation Plan: WooCommerce order attribution coverage

**Spec**: [spec.md](spec.md) | **Issue**: [#260](https://github.com/vizuh/click-trail-handler/issues/260)

## Summary

New `Order_Attribution_Coverage` (`includes/Intelligence/`) computes per-window counts; `Admin::display_dashboard_widget()`, `Admin_Pages_Trait::diagnostics_page()` and a new `SiteHealth::test_order_attribution_coverage()` consume it.

## Decisions

| Decision | Reason |
|---|---|
| `wc_get_orders()` count queries on HPOS, a count-only `WP_Query` on legacy post storage | `wc_get_orders()` drops `meta_query` on post-backed orders, so on legacy storage it would return the total for every count. HPOS stays on the supported API. |
| Four counts per window (total, attributed, denied, denied and attributed) | Exclusive buckets without loading orders into PHP; a denied order that carries attribution is not double counted. |
| Consent marker is `_clicutcl_consent` `"marketing":false` | The only consent marker an order carries; orders without it are reported as unattributed rather than guessed. |
| One `meta_key IN (...)` clause over the explicit key list, no REGEXP | Per-key `EXISTS` clauses exceed the MySQL join limit on HPOS; `REGEXP` on the binary-cast key column is rejected by MySQL 8.0.22+. |
| Explicit `type` and status list without `wc-checkout-draft` | Refunds and Checkout-block drafts never carry ClickTrail meta and would read as unattributed orders. |
| Widget rows gated by `manage_woocommerce` | The dashboard widget has no capability check of its own. |
| Reuse `Order_Attribution_Coverage::summary_lines()` for widget and Diagnostics | One wording, one escape point per surface. |
| Transient prefix `clicutcl_` | Uninstall's existing `_transient_clicutcl_*` sweep removes it; no `uninstall.php` change. |

## Repo gates

AGENTS.md docs triggers (admin, diagnostics, file layout, transient, new filter): see FR-007. Changelog is proposed in the PR body, not edited here.
