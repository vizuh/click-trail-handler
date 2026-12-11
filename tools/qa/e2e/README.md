# Attribution round trip (local, throwaway)

Proves Google A, then Meta B, then a Contact Form 7 submit and a Calendly booking end up with the right
attribution in what ClickTrail stores and dispatches, not only in the URL or `dataLayer`.

```sh
tools/qa/e2e/ci.sh [plugin-root]      # whole round trip + assertions; tears the pod down; exit 1 on any mismatch
```

CI runs the same script on every pull request and push to `main`
(`.github/workflows/e2e-attribution.yml`, `ubuntu-24.04`, podman + Playwright 1.59.0). Against plugin
1.10.4 code 10 of its 15 checks fail; against 1.10.5 all pass.

`ci.sh` runs, in order: `setup.sh` (podman pod `ct-e2e` on 127.0.0.1:8088, plugin mounted read-only, Contact
Form 7 pinned), `run.py` (Google A then Meta B, links, CF7 submit), `webhook.py` (signed Calendly
`invitee.created` with the browser's stamp), `dual.py` (both cookies with different click IDs), then
`verify.py` over the browser JSON, the stored `wp_clicutcl_events` rows and the captured dispatches. Set
`CT_E2E_OUT` to keep the evidence directory. `wp.sh` runs wp-cli inside the pod for manual digging.

Expected for 1.10.5: stamp `ct1;fbclid=FB`; stored and dispatched lead `lt_campaign=m1`, `fbclid=FB`,
`attribution_selected_click_id=FB`; dispatched `book_appointment` with `fbclid=FB` and no `gclid`; with both
cookies present the canonical one wins in the browser, the rendered field and the stored lead.

## Cookie scope across hosts (#154)

```sh
flock /tmp/ct-e2e.lock tools/qa/e2e/cookie-scope.sh [plugin-root]   # own pod run, tears down; exit 1 on any mismatch
```

Serves the one WordPress as `www.example.test` and `example.test` (`mu/ct-e2e-dynamic-host.php` answers
`home`/`siteurl` with the request Host while option `ct_e2e_dynamic_host` is set; Chromium maps both names to
127.0.0.1 with `--host-resolver-rules`). `cookie_scope.py` lands on `www` with `?gclid=GA`, opens `example.test`,
reads the CF7 hidden `ct_gclid` and submits; the script runs it once with `cookie_scope=registrable` (cookie
`domain=.example.test`, apex field `GA`, stored lead carries it) and once with `host` (cookie host-only, apex field empty).

## Attribution cookie re-issue (#141)

```sh
flock /tmp/ct-e2e.lock tools/qa/e2e/cookie-reissue.sh [plugin-root]   # own pod run, tears down; exit 1 on any mismatch
```

Same two-host pod as the cookie-scope run. `cookie_reissue.py` proves on the wire that page GET/HEAD responses never carry `Set-Cookie`
(with or without a valid `attribution` cookie and consent cookie), that `POST /clicutcl/v2/cookie-refresh` answers with exactly one
`Set-Cookie: attribution=<same value>; Max-Age=7776000; Path=/; Domain=example.test; SameSite=Lax` (and the gates: token, consent from the
request cookie, setting, invalid and oversized values), and that Chromium ends with one `attribution` cookie of the right domain and a 90-day
lifetime although every script write of that cookie is capped to 24 hours by an init script (Safari's cap, emulated: the browser does not
cap, so an uncapped lifetime is only possible if the server's cookie was applied). A control run with the setting off keeps the 24-hour cap.
Chromium reports no response for a `keepalive` fetch, so the server-side view comes from `mu/ct-e2e-set-cookie-log.php` (`shutdown` hook
recording status and the `Set-Cookie` headers PHP sent). Raw requests are rate limited (60 a minute per IP, scope `cookie_reissue`): wait a
minute between manual reruns against one pod. Safari itself is not exercised.

## Form adapters (Fluent Forms, WPForms Lite, Formidable Forms, Forminator, SureForms, Contact Form 7, MetForm)

```sh
tools/qa/e2e/adapters-ci.sh [plugin-root]   # same pod + Fluent Forms 6.2.16 + WPForms Lite 2.0.3.1 + Formidable Forms 7.0 + Forminator 1.58.4 + SureForms 2.13.0 + Elementor 4.3.5 + MetForm 4.3.4, WP_DEBUG_LOG on
```

`adapters-setup.sh` extends `setup.sh` (pinned plugins, `fixtures.php` forms and one page per provider,
`mu/ct-e2e-provider-capture.php` recording the CF7 posted data and the WPForms processed fields, because CF7 has no
storage and WPForms Lite has no entries table; SureForms entries are read from `wp_srfm_entries`, its notification mail is captured by the same `pre_wp_mail` observer). `adapters.py` drives Chromium through the scenarios and writes
`adapters.json`; `verify_adapters.py` judges it (`PASS`, `FAIL` exits 1, `FINDING` is a recorded known defect such as
the cache leak of #152 or the double submit of #140). Run a subset with
`python3 tools/qa/e2e/adapters.py <out-dir> landing returning` against a pod from `adapters-setup.sh`.
`mu/ct-e2e-render-toggle.php` (option `ct_e2e_render_values`) forces the #152 render filter on so the cache scenario can build
the stale-snapshot vector and prove the submit layer blanks it.
Formidable Forms (free) keeps its entries in `frm_items` / `frm_item_metas`, so no provider capture is needed: `delta()` reads the entry
fields (by field key `ct_<key>`) and the ClickTrail meta row (`field_id` 0) straight from the database. `adapters-setup.sh` skips
Formidable's first-admin-request redirect to its onboarding wizard (it would turn the first `admin-ajax.php` call of a run into a 302)
and `fixtures.php` runs Formidable's installer, since wp-cli never fires `admin_init`. Scenario `formidable_utm_content` (S9) lands with
`utm_source`, `utm_content` and `gclid`, submits, and checks the entry, its meta, the lead and the email notification.

Forminator (AJAX mode) has three forms from `fixtures-forminator.php` (providers `forminator`, `forminator_label`, `forminator_custom`: the
Hidden fields marked by custom CSS class, by label, and by Default value "Custom value"); its provider record is the `frmt_form_entry` / `frmt_form_entry_meta`
rows, and the notification mail (`GCLID: {hidden-1}`) is read from the `pre_wp_mail` capture.
MetForm is driven in both builders (`metform` = the standalone block builder, `metform_el` = the Elementor builder), each with
six `ct_<key>` hidden inputs. Its entries are `metform-entry` posts, so `adapters_lib.delta()` reads them (form data plus the
`ct_*` post meta ClickTrail writes) straight from the database, and the observer in `mu/ct-e2e-provider-capture.php` logs the
raw posted `ct_*` data on `metform_before_store_form_data`, i.e. what the browser sent before the refresh. The Elementor builder
posts its Preact state, not the DOM, so the cache scenario plants visitor A's values in the served template for it.
Results of a run: `EVIDENCE-<date>.md` (`EVIDENCE-2026-11-02-sureforms.md` for SureForms, `EVIDENCE-2026-11-02-formidable.md` for Formidable Forms, `EVIDENCE-2026-11-02-forminator.md` for Forminator).

## Ultimate Member registration (#174)

```sh
flock /tmp/ct-e2e.lock tools/qa/e2e/um-ci.sh [plugin-root]   # own pod run (Ultimate Member 2.14.1 free), tears down; exit 1 on any FAIL
```

`um-setup.sh` extends `setup.sh` with the pinned plugin, `WP_DEBUG_LOG` and UM's default registration form and pages
(UM creates those only for a user who can `manage_options`, so the script runs its setup as `--user=admin`). `um.py`
drives Chromium through the real UM registration form and judges what it finds, printing `PASS` / `FAIL` / `INFO`
(any FAIL exits 1): S1 landing with `?utm_source=test&gclid=...` (user meta, one `sign_up` with `um_registration_<id>`
across the server call and the browser events route, core `ct_event_signup` cookie and printed event share the ID),
S2 consent required with accept, deny and undecided, S3 direct registration, S4 `um_registration_complete` replayed,
S5 wp-admin "Add user", S6 the real WordPress exporter and eraser callbacks plus retention and purge-all through the real
user query, S7 `WP_DEBUG_LOG`. Observations are written to `um.json`, verdicts to `results.json`. Run it with
`flock` when other agents share the pod. Results: `EVIDENCE-<date>-ultimate-member.md`.

Notes:

- `mu/ct-e2e-capture.php` intercepts the server-side dispatch to `https://capture.invalid/collect` and
  short-circuits `wp_mail`. Never install it on a real site.
- The browser masks `navigator.webdriver`; ClickTrail skips automated browsers by design.
- Consent is not required in this setup; consent transitions are covered by `tools/qa/cmp-transition.test.js`.
- On SELinux hosts mount this checkout into other containers with `:z`, not `:Z`. A private label locks the
  WordPress container out of the plugin files (Apache 403).
- A replayed webhook proves ClickTrail's mapping only. Whether Calendly keeps `salesforce_uuid` through a real
  booking still needs a live booking.

## Easy Digital Downloads (#173)

```sh
flock /tmp/ct-e2e.lock tools/qa/e2e/edd-ci.sh [plugin-root]   # same pod + EDD 3.7.3, Store (manual) gateway, WP_DEBUG_LOG on
```

`edd-setup.sh` extends `setup.sh` with EDD pinned to 3.7.3. `edd-fixtures.php` installs EDD's component tables
(`edd_install_component_database_tables()`: WP-CLI activation never fires `admin_init`, where EDD creates them, and
without them the cart session fails silently), enables only the Store gateway, and creates one priced download.
`edd.py` drives Chromium through add to cart, checkout and the receipt and writes `edd.json`; `verify_edd.py` judges it
(`PASS` / `FAIL`, exit 1 on any FAIL) and scans `debug.log` for PHP or database errors raised by ClickTrail.
Scenarios: `landing` (gclid landing, buy, two receipt reloads; order meta, one dataLayer purchase, one dispatch),
`consent_denied`, `consent_accepted`, `consent_withdrawn` (consent cookie flipped to denied after capture, attribution
cookie still sent) and `privacy` (WordPress exporter and eraser, retention on an aged order, manual purge, against real
`edd_get_orders()` queries). Run a subset with `python3 tools/qa/e2e/edd.py <out-dir> landing` against a pod from
`edd-setup.sh`. Results of a run: `EVIDENCE-<date>-edd.md`.

## WooCommerce privacy lifecycle (#206)

```sh
flock /tmp/ct-e2e.lock tools/qa/e2e/woo-privacy-ci.sh [plugin-root]   # same pod + WooCommerce 11.2.2, wp-cli only (no browser)
```

`woo-setup.sh` extends `setup.sh` with WooCommerce. `woo_privacy.py` creates orders through the WooCommerce CRUD API in
HPOS and in posts storage (switching `woocommerce_custom_orders_table_enabled`), then runs the real `Woo_Order_Privacy`
export, retention, erase, Diagnostics purge and uninstall purge against freshly seeded orders and records results, the
database error and the widest JOIN of the ClickTrail meta query. `verify_woo_privacy.py` judges it (exit 1 on any FAIL).


## Agent surfaces (spec 048 US2, US5)

```sh
tools/qa/e2e/agent-surfaces.sh [plugin-root]                                  # exit 1 on any mismatch
CT_E2E_WP_IMAGE=docker.io/library/wordpress:<6.5-6.8 tag> tools/qa/e2e/agent-surfaces.sh   # pre-6.9 run
```

Starts the pod with `setup.sh` (`CT_E2E_WP_IMAGE` picks the web image; default unchanged), turns on the
`_doing_it_wrong()` log of `mu/ct-e2e-doing-it-wrong.php`, records 120 fixture conversions with
`agent-surfaces-seed.php` and creates the subscriber `ct-sub`. Then it runs every `wp clicktrail` command with
`--format=json` (plus `doctor --fail-on=attention`, `conversions list --limit=5000`, `--limit=abc`, `status
--user=ct-sub` and `wp help clicktrail`), capturing STDOUT, STDERR and the exit code of each separately, and
runs `agent-surfaces-probe.php` with `wp eval-file` three times: abilities flag off, on, off again. The probe
reports what WordPress registered (names, category, annotations, `show_in_rest`, `public`), the
`check_permissions()` result with no user and as the subscriber, `execute()` as the administrator, the
`per_page: 5000` call through `WP_Ability::execute()`, and the core list and run routes as administrator and
subscriber via `rest_do_request()`. One `curl` asks the list route without a login. `wp help ability` is
recorded (whether this WP-CLI has an `ability` command), never asserted.

`verify_agent_surfaces.py` asserts (plan.md "Verifier assertions" 1 to 13): one JSON document per command with
the snapshot schema; exit codes (doctor 2 only for `critical`, or with `--fail-on=attention` also for
`attention`; the invalid and subscriber calls 1 with empty STDOUT); `status` reports the checkout's version;
`--limit=5000` gives 100 rows and `input.clamped`; every snapshot CLI path ran; flag off: no `clicktrail/*`
ability or category, none listed; flag on: exactly the snapshot ability names, read-only annotations,
`show_in_rest` true, `public` false, each ability's envelope equal to its command's apart from `generated_at`,
the ability clamp equal to the command clamp; no capability, no run; no `_doing_it_wrong()` line naming
ClickTrail; no fixture secret in any output. Without the Abilities API (WordPress before 6.9) the ability
checks are reported as absent and the probes must show nothing registered.

Outputs in `$CT_E2E_OUT`: `<command>.out/.err/.exit`, `probe-flag-*.json`, `anon-list*.{code,body}`,
`versions.json`, `plugins.json`, `doing-it-wrong.jsonl`, `wordpress.log`, `agent-surfaces-summary.json`. The
harness installs no MCP adapter and never calls `wp ability run`. CI: job `agent-surfaces` of
`e2e-attribution.yml`.

## Upgrade from 1.x (spec 048 US7)

```sh
tools/qa/e2e/upgrade-from-1x.sh [plugin-root]                                  # baseline 1.15.0 from WordPress.org
CT_E2E_UPGRADE_FROM=1.14.0 tools/qa/e2e/upgrade-from-1x.sh                    # another published baseline
CT_E2E_UPGRADE_FROM=1.16.0 CT_E2E_UPGRADE_ZIP=/path/click-trail-handler-1.16.0.zip tools/qa/e2e/upgrade-from-1x.sh   # 1.16.0 was never published
```

Own pod, web container started without the checkout mounted. Installs the baseline with `wp plugin install
click-trail-handler --version=<x>` (downloads the zip from WordPress.org inside the pod; falls back to
`CT_E2E_UPGRADE_ZIP`, else exits 1), applies the fixture settings of `setup.sh`, runs the `run.py` journey (CF7
submit with campaign `m1`), and snapshots every `clicutcl_*` option, the row count of every `clicutcl_` table
and the touch-event ids with `upgrade-snapshot.php`. Then it restarts the web container on the same volumes
with the checkout mounted over the installed plugin (a file swap; no activation step), loads one front-end
page and the dashboard as the administrator before any `wp` command, snapshots again, runs the journey once
more and requests the Conversions screen.

`verify_upgrade.py` asserts: both page loads 200; `clicutcl_db_version` equals `Installer::DB_VERSION` of the
checkout; no table lost rows, the touch-event count and ids are unchanged; with schema 7 the four new columns
exist and every pre-upgrade row reads `unknown`; the second journey adds a row; the Conversions screen answers
200 and lists the journey campaign (fails when the baseline wrote no touch-event row); no pre-existing option
changed except the installer's version, readiness and marker options (differences printed by name and key
path, never by value); the abilities flag is off; no PHP fatal, warning, notice or deprecation naming the
plugin in the web-server log; no fixture secret outside the option snapshots. Outputs: `baseline.json`,
`before/`, `after/`, `after2/` snapshots, `*.code`, `conversions.html`, `wordpress.log`,
`upgrade-summary.json`. CI: job `upgrade-from-1x`.
