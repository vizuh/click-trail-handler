#!/usr/bin/env bash
# Upgrade from a published 1.x version to this checkout (spec 048 US7, FR-040). Usage: upgrade-from-1x.sh [plugin-root]
# CT_E2E_UPGRADE_FROM: baseline version (default 1.15.0, the last 1.x on WordPress.org), installed from WordPress.org.
# CT_E2E_UPGRADE_ZIP: path to a zip of the baseline, used when WordPress.org does not serve that version.
# Needs podman, curl, python3 with playwright + chromium. Outputs land in $CT_E2E_OUT (default: a temp dir).
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
export CT_E2E_PLUGIN="${1:-${CT_E2E_PLUGIN:-$(cd "$HERE/../../.." && pwd)}}"
OUT="${CT_E2E_OUT:-$(mktemp -d)}"
FROM="${CT_E2E_UPGRADE_FROM:-1.15.0}"
CF7_VERSION=6.2.2
WP_IMAGE="${CT_E2E_WP_IMAGE:-docker.io/library/wordpress:php8.3-apache}"
DB_ENV=(-e WORDPRESS_DB_HOST=127.0.0.1 -e WORDPRESS_DB_USER=wp -e WORDPRESS_DB_PASSWORD=wp -e WORDPRESS_DB_NAME=wp)
mkdir -p "$OUT/before" "$OUT/after" "$OUT/after2"
cleanup() {
  podman logs ct-e2e-wp > "$OUT/wordpress.log" 2>&1 || true
  podman pod rm -f ct-e2e >/dev/null 2>&1 || true
  podman volume rm -f ct-e2e-wp ct-e2e-db >/dev/null 2>&1 || true
}
trap cleanup EXIT

# WP-CLI without the checkout mounted (the installed baseline is what runs); the harness directory is
# mounted at /ct-e2e for the snapshot file.
wp_base() {
  podman run --rm --pod ct-e2e -v ct-e2e-wp:/var/www/html -v "$HERE/mu":/var/www/html/wp-content/mu-plugins:ro,z \
    -v "$HERE":/ct-e2e:ro,z --user 33:33 "${DB_ENV[@]}" docker.io/library/wordpress:cli-php8.3 wp "$@"
}
# WP-CLI with the checkout mounted over the plugin directory (wp.sh), plus the harness directory.
wp_new() {
  podman run --rm --pod ct-e2e -v ct-e2e-wp:/var/www/html \
    -v "$CT_E2E_PLUGIN":/var/www/html/wp-content/plugins/click-trail-handler:ro,z \
    -v "$HERE/mu":/var/www/html/wp-content/mu-plugins:ro,z -v "$HERE":/ct-e2e:ro,z --user 33:33 "${DB_ENV[@]}" \
    docker.io/library/wordpress:cli-php8.3 wp "$@"
}
start_web() {
  podman run -d --pod ct-e2e --name ct-e2e-wp -v ct-e2e-wp:/var/www/html "$@" \
    -v "$HERE/mu":/var/www/html/wp-content/mu-plugins:ro,z "${DB_ENV[@]}" "$WP_IMAGE" >/dev/null
  for _ in $(seq 1 60); do curl -s -o /dev/null http://127.0.0.1:8088/ && break; sleep 2; done
}

# 1. Pod without the checkout mounted.
podman pod exists ct-e2e && { podman pod rm -f ct-e2e >/dev/null; podman volume rm -f ct-e2e-wp ct-e2e-db >/dev/null 2>&1 || true; }
podman pod create --name ct-e2e -p 127.0.0.1:8088:80 >/dev/null
podman run -d --pod ct-e2e --name ct-e2e-db -v ct-e2e-db:/var/lib/mysql \
  -e MARIADB_ROOT_PASSWORD=root -e MARIADB_DATABASE=wp -e MARIADB_USER=wp -e MARIADB_PASSWORD=wp \
  docker.io/library/mariadb:lts >/dev/null
start_web
for _ in $(seq 1 30); do
  wp_base core is-installed 2>/dev/null && break
  wp_base core install --url=http://127.0.0.1:8088 --title=CT --admin_user=admin --admin_password=admin \
    --admin_email=a@example.test --skip-email >/dev/null 2>&1 && break
  sleep 2
done
wp_base core is-installed

# 2. Baseline from WordPress.org, else the zip.
wp_base plugin install contact-form-7 --version="$CF7_VERSION" --activate >/dev/null
SOURCE=wporg
if ! wp_base plugin install click-trail-handler --version="$FROM" --activate > "$OUT/baseline-install.txt" 2>&1; then
  if [ -n "${CT_E2E_UPGRADE_ZIP:-}" ] && [ -f "$CT_E2E_UPGRADE_ZIP" ]; then
    podman cp "$CT_E2E_UPGRADE_ZIP" ct-e2e-wp:/var/www/html/wp-content/ct-baseline.zip
    podman exec ct-e2e-wp chown 33:33 /var/www/html/wp-content/ct-baseline.zip
    wp_base plugin install /var/www/html/wp-content/ct-baseline.zip --activate >> "$OUT/baseline-install.txt" 2>&1
    SOURCE=file
  else
    echo "baseline $FROM not available from WordPress.org and CT_E2E_UPGRADE_ZIP is not set" >&2
    exit 1
  fi
fi
printf '{"version":"%s","requested":"%s","source":"%s"}\n' "$(wp_base plugin get click-trail-handler --field=version)" "$FROM" "$SOURCE" > "$OUT/baseline.json"

# 3. Fixture settings and landing page as setup.sh; a write the baseline rejects is recorded, not fatal.
{
  wp_base option update clicutcl_attribution_settings '{"enable_attribution":1,"require_consent":0,"cookie_days":90,"enable_js_injection":1,"enable_link_decoration":1,"link_allowed_domains":"example.test,calendly.com"}' --format=json
  wp_base option update clicutcl_server_side '{"enabled":1,"endpoint_url":"https://capture.invalid/collect","adapter":"generic","timeout":5}' --format=json
  wp_base eval '$s = CLICUTCL\Tracking\Settings::get(); $s["external_forms"]["providers"]["calendly"] = array("enabled" => 1, "secret" => "e2e-secret"); update_option(CLICUTCL\Tracking\Settings::OPTION, $s);'
} > "$OUT/fixture-settings.txt" 2>&1 || echo "a fixture setting was rejected by the baseline" >> "$OUT/fixture-settings.txt"
FORM=$(wp_base post list --post_type=wpcf7_contact_form --field=ID | head -1)
wp_base eval "\$cf = wpcf7_contact_form( $FORM ); \$cf->set_properties( array( 'form' => \$cf->prop( 'form' ) . \"\\n[hidden ct_gclid][hidden ct_fbclid][hidden ct_lt_campaign][hidden ct_attribution_selected_click_id]\" ) ); \$cf->save();" >/dev/null
wp_base post create --post_type=page --post_status=publish --post_title=Landing --post_name=landing \
  --post_content="<p><a id=\"apply\" href=\"https://apply.example.test/form?ref=site\">Apply</a> <a id=\"book\" href=\"https://calendly.com/acme/intro\">Book</a></p>[contact-form-7 id=\"$FORM\"]" >/dev/null
wp_base rewrite structure '/%postname%/' >/dev/null

# 4. Journey 1 on the baseline.
python3 "$HERE/run.py" > "$OUT/journey1.json"

# 5. Snapshots before the swap.
wp_base eval-file /ct-e2e/upgrade-snapshot.php > "$OUT/before/snapshot.json"
python3 - "$OUT/before/snapshot.json" <<'PY'
import json, sys
snap = json.load(open(sys.argv[1]))
if not any(snap['tables'].values()):
    sys.exit('no clicutcl table holds a row before the swap: the seed produced nothing')
PY

# 6. Swap: same volumes, checkout mounted over the installed plugin; no activation step. No wp command
#    from here until both page loads are done.
podman rm -f ct-e2e-wp >/dev/null
start_web -v "$CT_E2E_PLUGIN":/var/www/html/wp-content/plugins/click-trail-handler:ro,z

# 7. One front-end page, then the administrator's dashboard.
curl -s -o "$OUT/front.html" -w '%{http_code}' http://127.0.0.1:8088/landing/ > "$OUT/front.code" || true
JAR="$OUT/cookies.txt"
curl -s -c "$JAR" -b 'wordpress_test_cookie=WP%20Cookie%20check' -o /dev/null \
  --data-urlencode log=admin --data-urlencode pwd=admin --data-urlencode testcookie=1 \
  --data-urlencode redirect_to=http://127.0.0.1:8088/wp-admin/ http://127.0.0.1:8088/wp-login.php || true
curl -s -b "$JAR" -o "$OUT/admin.html" -w '%{http_code}' http://127.0.0.1:8088/wp-admin/ > "$OUT/admin.code" || true

# 8. Snapshots after the swap, with the new columns of the pre-upgrade rows.
IDS=$(python3 -c "import json,sys; print(','.join(str(i) for i in json.load(open(sys.argv[1]))['touch_ids']))" "$OUT/before/snapshot.json")
wp_new eval-file /ct-e2e/upgrade-snapshot.php "$IDS" > "$OUT/after/snapshot.json"

# 9. Journey 2 on the upgraded site.
python3 "$HERE/run.py" > "$OUT/journey2.json"
wp_new eval-file /ct-e2e/upgrade-snapshot.php > "$OUT/after2/snapshot.json"

# 10. The Conversions screen as the administrator.
curl -s -b "$JAR" -o "$OUT/conversions.html" -w '%{http_code}' \
  'http://127.0.0.1:8088/wp-admin/admin.php?page=clicutcl-conversions' > "$OUT/conversions.code" || true

# 11-12. Log (written by cleanup as well) and verify.
podman logs ct-e2e-wp > "$OUT/wordpress.log" 2>&1 || true
python3 "$HERE/verify_upgrade.py" "$OUT"
cat "$OUT/upgrade-summary.json"
echo "evidence: $OUT"
