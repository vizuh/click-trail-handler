# Tasks: Woo order channel column

- [x] T001 Resolve the column label with `Gf_Channel_Resolver`; keep source/medium and Direct fallbacks. — `includes/admin/class-clicutcl-woocommerce-admin.php`
- [x] T002 Build the resolver payload from one touch only: first touch, else latest touch, else top-level click IDs. — same file
- [x] T003 Panel lists all provider click IDs and the `gad_source`, `gad_campaignid`, `oppref` markers that are stored. — same file
- [x] T004 PHPUnit `WooOrderChannelColumnTest`: first touch wins over a later or leftover click, mirrored journeys, fallbacks, every click ID alone. — `tests/unit/`
