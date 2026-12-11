#!/usr/bin/env bash
# Agent surfaces on a real WordPress (spec 048 US2, US5): every `wp clicktrail` command, the abilities
# WordPress registers with the flag off / on / off, core REST as administrator, subscriber and anonymous,
# the per_page 5000 clamp through WP_Ability::execute(). Usage: agent-surfaces.sh [plugin-root]
# Needs podman, curl, python3. CT_E2E_WP_IMAGE picks the WordPress image (setup.sh). Raw outputs land in
# $CT_E2E_OUT (default: a temp dir). Installs no MCP adapter and never calls `wp ability run`.
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
export CT_E2E_PLUGIN="${1:-${CT_E2E_PLUGIN:-$(cd "$HERE/../../.." && pwd)}}"
OUT="${CT_E2E_OUT:-$(mktemp -d)}"
mkdir -p "$OUT"
cleanup() {
  podman logs ct-e2e-wp > "$OUT/wordpress.log" 2>&1 || true
  podman pod rm -f ct-e2e >/dev/null 2>&1 || true
  podman volume rm -f ct-e2e-wp ct-e2e-db >/dev/null 2>&1 || true
}
trap cleanup EXIT
wp() { "$HERE/wp.sh" "$@"; }
PROBE=/var/www/html/wp-content/plugins/click-trail-handler/tools/qa/e2e/agent-surfaces-probe.php
SEED=/var/www/html/wp-content/plugins/click-trail-handler/tools/qa/e2e/agent-surfaces-seed.php

# 1-2. Pod, the doing-it-wrong log, 120 conversions, one subscriber.
"$HERE/setup.sh"
wp option update ct_e2e_log_doing_it_wrong 1 >/dev/null
wp eval-file "$SEED" > "$OUT/seed.json"
wp user create ct-sub ct-sub@example.test --role=subscriber --porcelain > /dev/null

# 3. Versions as the pod reports them.
{
  printf '{"wordpress":"%s",' "$(wp core version)"
  printf '"wp_cli":"%s",' "$(wp cli version | sed 's/^WP-CLI //')"
  printf '"php":"%s",' "$(wp eval 'echo PHP_VERSION;')"
  printf '"database":"%s",' "$(wp db query 'SELECT VERSION()' --skip-column-names | tr -d '\r\n')"
  printf '"plugin":"%s"}\n' "$(wp plugin get click-trail-handler --field=version)"
} > "$OUT/versions.json"

# 4. Commands: STDOUT, STDERR and exit code captured separately; exit 1 and 2 are expected results.
run() {
  local name="$1"; shift
  set +e
  "$HERE/wp.sh" "$@" > "$OUT/$name.out" 2> "$OUT/$name.err"
  echo $? > "$OUT/$name.exit"
  set -e
}
run status clicktrail status --format=json
run doctor clicktrail doctor --format=json
run doctor-attention clicktrail doctor --fail-on=attention --format=json
run integrations clicktrail integrations list --format=json
run tracking-health clicktrail tracking health --format=json
run attribution-summary clicktrail attribution summary --format=json
run conversions clicktrail conversions list --format=json
run conversions-clamp clicktrail conversions list --limit=5000 --format=json
run conversions-bad clicktrail conversions list --limit=abc --format=json
run delivery clicktrail delivery health --format=json
run forms clicktrail forms inspect --format=json
run consent clicktrail consent check --format=json
run compatibility clicktrail compatibility --format=json
run repair-plan clicktrail repair plan --format=json
run status-subscriber clicktrail status --format=json --user=ct-sub
run help help clicktrail

# 5-7. Probe with the flag off (setup leaves it at 0), anonymous list request, flag on, flag off again.
flag() {
  wp eval "\$s = CLICUTCL\\Tracking\\Settings::get(); \$s['feature_flags']['abilities_enabled'] = $1; update_option( CLICUTCL\\Tracking\\Settings::OPTION, \$s );"
}
wp eval-file "$PROBE" > "$OUT/probe-flag-off.json"
curl -s -o "$OUT/anon-list.body" -w '%{http_code}' 'http://127.0.0.1:8088/?rest_route=/wp-abilities/v1/abilities' > "$OUT/anon-list.code" || true
flag 1
wp eval-file "$PROBE" > "$OUT/probe-flag-on.json"
curl -s -o "$OUT/anon-list-on.body" -w '%{http_code}' 'http://127.0.0.1:8088/?rest_route=/wp-abilities/v1/abilities' > "$OUT/anon-list-on.code" || true
flag 0
wp eval-file "$PROBE" > "$OUT/probe-flag-off-again.json"

# 8. Whether this WP-CLI has a top-level `ability` command (recorded, never asserted), and the plugins.
run ability-help help ability
wp plugin list --format=json > "$OUT/plugins.json"

# 9. `_doing_it_wrong()` notices recorded by mu/ct-e2e-doing-it-wrong.php.
podman exec ct-e2e-wp cat /var/www/html/wp-content/ct-doing-it-wrong.jsonl > "$OUT/doing-it-wrong.jsonl" 2>/dev/null || : > "$OUT/doing-it-wrong.jsonl"

# 10. Verify.
python3 "$HERE/verify_agent_surfaces.py" "$OUT"
cat "$OUT/agent-surfaces-summary.json"
echo "evidence: $OUT"
