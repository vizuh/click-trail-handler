# Implementation Plan: WooCommerce order attribution coverage

**Spec**: [spec.md](spec.md) | **Issue**: [#260](https://github.com/vizuh/click-trail-handler/issues/260)

## Summary

New `Order_Attribution_Coverage` (`includes/Intelligence/`) computes per-window counts; `Admin::display_dashboard_widget()`, `Admin_Pages_Trait::diagnostics_page()` and a new `SiteHealth::test_order_attribution_coverage()` consume it.

## Decisions

| Decision | Reason |
|---|---|
| `wc_get_orders()` count queries, not SQL | HPOS and classic storage through one supported API (same as `Woo_Order_Privacy`). |
| Four counts per window (total, attributed, denied, denied and attributed) | Exclusive buckets without loading orders into PHP; a denied order that carries attribution is not double counted. |
| Consent marker is `_clicutcl_consent` `"marketing":false` | The only consent marker an order carries; orders without it are reported as unattributed rather than guessed. |
| Single anchored `meta_key` REGEXP clause | Per-key `EXISTS` clauses exceed the MySQL join limit on HPOS. |
| Reuse `Order_Attribution_Coverage::summary_lines()` for widget and Diagnostics | One wording, one escape point per surface. |
| Transient prefix `clicutcl_` | Uninstall's existing `_transient_clicutcl_*` sweep removes it; no `uninstall.php` change. |

## Repo gates

AGENTS.md docs triggers (admin, diagnostics, file layout, transient, new filter): see FR-007. Changelog is proposed in the PR body, not edited here.
