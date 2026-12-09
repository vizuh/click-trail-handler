# Tasks: WooCommerce order attribution coverage

**Input**: [spec.md](spec.md), [plan.md](plan.md)

- [x] T001 PHPUnit `OrderAttributionCoverageTest` (counts on both storages, refunds and drafts excluded, legacy `WP_Query` path, HPOS query shape without REGEXP, cache, threshold and minimum, consent exclusion, Site Health `test` key, widget capability, inactive WooCommerce). — `tests/unit/OrderAttributionCoverageTest.php`
- [x] T002 `Order_Attribution_Coverage` class. — `includes/Intelligence/class-order-attribution-coverage.php`
- [x] T003 Dashboard widget rows. — `includes/admin/class-admin.php`
- [x] T004 Diagnostics card. — `includes/admin/traits/trait-admin-pages.php`
- [x] T005 Site Health test. — `includes/admin/class-sitehealth.php`
- [x] T006 Docs. — `docs/guides/SETTINGS-AND-ADMIN.md`, `docs/guides/OPERATIONS-RUNBOOK.md`, `docs/reference/HOOKS-REFERENCE.md`, `docs/architecture/DATA-MODEL.md`, `docs/architecture/CODE-MAP.md`

## Dependencies

T001 first. T002 → T003, T004, T005. All → T006.

PHPUnit and phpcs were not run locally (no PHP runtime in the authoring sandbox); they run in CI.
