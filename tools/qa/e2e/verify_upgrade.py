#!/usr/bin/env python3
"""Assertions over the outputs of upgrade-from-1x.sh (spec 048 FR-040, plan.md "Upgrade from 1.x"
assertions 1 to 10). Usage: verify_upgrade.py <out-dir> [plugin-root]

The expected schema version is Installer::DB_VERSION of the checkout. Option differences are printed by
option name and key path, never by value. Writes <out-dir>/upgrade-summary.json; exits 1 on any failure.
"""
import fnmatch
import glob
import json
import os
import re
import sys

OUT = sys.argv[1]
ROOT = sys.argv[2] if len(sys.argv) > 2 else os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..', '..'))

# Options the installer may change or add (spec 048 FR-040). Anything else that differs fails the run.
ALLOWED = [
    'clicutcl_db_version',
    'clicutcl_db_ready',
    'clicutcl_db_ready_checked_at',
    'clicutcl_*_table_ready',
    'clicutcl_*_checked_at',
    'clicutcl_touch_events_provenance_ready',
    'clicutcl_db_upgrade_attempt',
]
PROVENANCE = ['interaction_type', 'interaction_provenance', 'conversion_origin', 'conversion_origin_provenance']
FIXTURE_SECRETS = ['e2e-secret', 'capture.invalid/collect']
JOURNEY_CAMPAIGNS = ['m1', 'g1']

checks = []


def check(cid, ok, detail=''):
    checks.append({'id': cid, 'ok': bool(ok), 'detail': detail})
    print(('ok    ' if ok else 'FAIL  ') + cid + (': ' + detail if detail else ''))


def read(name):
    path = os.path.join(OUT, name)
    if not os.path.exists(path):
        return ''
    with open(path, encoding='utf-8', errors='replace') as handle:
        return handle.read()


def load(name):
    try:
        return json.loads(read(name))
    except ValueError:
        return {}


def differences(before, after, path):
    """Key paths where after differs from before; keys only in after are additions."""
    if isinstance(before, dict) and isinstance(after, dict):
        out = []
        for key in sorted(set(before) | set(after), key=str):
            sub = path + '.' + str(key)
            if key not in after:
                out.append(sub + ' (removed)')
            elif key not in before:
                out.append(sub + ' (added)')
            else:
                out.extend(differences(before[key], after[key], sub))
        return out
    if before != after:
        # A scalar stored as a string by one version and as a number by another is the same setting.
        if not isinstance(before, (dict, list)) and not isinstance(after, (dict, list)) and str(before) == str(after):
            return []
        return [path + ' (changed)']
    return []


with open(os.path.join(ROOT, 'includes', 'database', 'class-installer.php'), encoding='utf-8') as handle:
    match = re.search(r'const DB_VERSION\s*=\s*(\d+)', handle.read())
expected = int(match.group(1)) if match else None

baseline = load('baseline.json')
before = load('before/snapshot.json')
after = load('after/snapshot.json')
after2 = load('after2/snapshot.json')

# 1. Both page loads answered.
check('1.front', read('front.code').strip() == '200', 'HTTP ' + read('front.code').strip())
check('1.admin', read('admin.code').strip() == '200', 'HTTP ' + read('admin.code').strip())

# 2. Schema version reached by web requests.
check('2.db_version', after.get('db_version') == expected, 'before %s, after %s, expected %s' % (before.get('db_version'), after.get('db_version'), expected))

# 3. No table lost rows; touch events equal; every old id present.
tables_b, tables_a = before.get('tables') or {}, after.get('tables') or {}
shrunk = [t for t, n in tables_b.items() if tables_a.get(t, -1) < n]
check('3.no_table_shrank', not shrunk, ', '.join(shrunk))
touch = next((t for t in tables_b if t.endswith('clicutcl_touch_events')), None)
check('3.touch_count_equal', touch is not None and tables_a.get(touch) == tables_b.get(touch), '%s: %s -> %s' % (touch, tables_b.get(touch), tables_a.get(touch)))
missing_ids = sorted(set(before.get('touch_ids') or []) - set(after.get('touch_ids') or []))
check('3.old_ids_present', not missing_ids, 'missing %s' % missing_ids[:10])

# 4. Schema 7: four columns, old rows read unknown.
if expected is not None and expected >= 7:
    columns = after.get('touch_columns') or []
    check('4.provenance_columns', all(c in columns for c in PROVENANCE), 'columns %s' % [c for c in PROVENANCE if c not in columns])
    old_rows = after.get('old_rows') or []
    check('4.old_rows_unknown', len(old_rows) == len(before.get('touch_ids') or []) and all(row.get(c) == 'unknown' for row in old_rows for c in PROVENANCE),
          '%d old row(s)' % len(old_rows))
else:
    check('4.provenance_columns', True, 'not applicable (045 not in this build)')

# 5. Journey 2 recorded one more conversion.
tables_2 = after2.get('tables') or {}
check('5.new_conversion', touch is not None and tables_2.get(touch, 0) >= tables_a.get(touch, 0) + 1, '%s -> %s' % (tables_a.get(touch), tables_2.get(touch)))

# 6. Conversions screen lists the pre-upgrade rows.
html = read('conversions.html')
if not before.get('touch_ids'):
    check('6.conversions_screen', False, 'no pre-upgrade row to list: the baseline wrote no touch-event row')
    listed = False
else:
    listed = any(campaign in html for campaign in JOURNEY_CAMPAIGNS)
    check('6.conversions_screen', read('conversions.code').strip() == '200' and listed, 'HTTP %s, journey campaign listed: %s' % (read('conversions.code').strip(), listed))

# 7. No existing option changed apart from the allow-list.
opts_b, opts_a = before.get('options') or {}, after.get('options') or {}
changed = []
for name in sorted(opts_b):
    if any(fnmatch.fnmatchcase(name, pattern) for pattern in ALLOWED):
        continue
    if name not in opts_a:
        changed.append(name + ' (removed)')
        continue
    changed.extend(differences(opts_b[name], opts_a[name], name))
check('7.options_unchanged', not changed, ', '.join(changed))

# 8. The abilities flag is off.
check('8.flag_off', after.get('flag') == 0, 'flag %s' % after.get('flag'))

# 9. No PHP error from the plugin in the web-server log.
bad = [line for line in read('wordpress.log').splitlines()
       if re.search(r'PHP (Fatal|Warning|Notice|Deprecated)', line) and 'click-trail-handler' in line]
check('9.php_log', not bad, '%d line(s)' % len(bad))

# 10. No fixture secret outside the option snapshots.
leaks = []
for path in sorted(glob.glob(os.path.join(OUT, '**', '*'), recursive=True)):
    if not os.path.isfile(path) or os.path.basename(path) in ('snapshot.json', 'upgrade-summary.json', 'cookies.txt'):
        continue
    with open(path, encoding='utf-8', errors='replace') as handle:
        text = handle.read()
    leaks.extend('%s:%s' % (os.path.relpath(path, OUT), s) for s in FIXTURE_SECRETS if s in text)
check('10.no_fixture_secret', not leaks, ', '.join(leaks))

summary = {
    'baseline': {'version': baseline.get('version'), 'requested': baseline.get('requested'), 'source': baseline.get('source')},
    'db_version': {'before': before.get('db_version'), 'after': after.get('db_version'), 'expected': expected},
    'tables': {t: [tables_b.get(t), tables_a.get(t), tables_2.get(t)] for t in sorted(set(tables_b) | set(tables_a))},
    'option_differences': changed,
    'options_added': sorted(set(opts_a) - set(opts_b)),
    'conversions_screen': {'code': read('conversions.code').strip(), 'old_row_listed': listed},
    'flag': after.get('flag'),
    'checks': checks,
}
with open(os.path.join(OUT, 'upgrade-summary.json'), 'w', encoding='utf-8') as handle:
    json.dump(summary, handle, indent=2, sort_keys=True)
failed = [c for c in checks if not c['ok']]
print('%d check(s), %d failure(s)' % (len(checks), len(failed)))
sys.exit(1 if failed else 0)
