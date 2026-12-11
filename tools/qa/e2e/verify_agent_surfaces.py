#!/usr/bin/env python3
"""Assertions over the outputs of agent-surfaces.sh (spec 048 FR-013 to FR-016, plan.md "Verifier
assertions" 1 to 13). Usage: verify_agent_surfaces.py <out-dir> [plugin-root]

Reads the expected schemas, CLI paths and ability names from docs/reference/agent-operations/*.json
and the plugin version from clicutcl.php of the checkout. No network access. Writes
<out-dir>/agent-surfaces-summary.json and exits 1 on any failed check.
"""
import glob
import json
import os
import re
import sys

OUT = sys.argv[1]
ROOT = sys.argv[2] if len(sys.argv) > 2 else os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..', '..'))

ENVELOPE_KEYS = ['schema', 'generated_at', 'status', 'data', 'findings', 'evidence', 'warnings', 'truncated']
FIXTURE_SECRETS = ['e2e-secret', 'capture.invalid/collect']

# name -> (CLI path or None, expected exit: int, 'gate:critical' or 'gate:attention')
COMMANDS = {
    'status': ('status', 0),
    'doctor': ('doctor', 'gate:critical'),
    'doctor-attention': ('doctor', 'gate:attention'),
    'integrations': ('integrations list', 0),
    'tracking-health': ('tracking health', 0),
    'attribution-summary': ('attribution summary', 0),
    'conversions': ('conversions list', 0),
    'conversions-clamp': ('conversions list', 0),
    'conversions-bad': (None, 1),
    'delivery': ('delivery health', 0),
    'forms': ('forms inspect', 0),
    'consent': ('consent check', 0),
    'compatibility': ('compatibility', 0),
    'repair-plan': ('repair plan', 0),
    'status-subscriber': (None, 1),
    'help': (None, 0),
}

checks = []


def check(cid, ok, detail=''):
    checks.append({'id': cid, 'ok': bool(ok), 'detail': detail})
    print(('ok    ' if ok else 'FAIL  ') + cid + (': ' + detail if detail else ''))


def read(name, default=''):
    path = os.path.join(OUT, name)
    if not os.path.exists(path):
        return default
    with open(path, encoding='utf-8', errors='replace') as handle:
        return handle.read()


def load_json(name):
    try:
        return json.loads(read(name))
    except ValueError:
        return None


def without_generated_at(envelope):
    """The envelope without its read time: `generated_at`, and each `evidence[].as_of` equal to it.

    Evidence stamped with the time of the read carries the same clock as `generated_at`, so two
    separate processes differ there too (spec 048 FR-014). An `as_of` that is any other time (a stored
    timestamp) is kept and compared.
    """
    if not isinstance(envelope, dict):
        return envelope
    copy = dict(envelope)
    stamp = copy.pop('generated_at', None)
    if isinstance(copy.get('evidence'), list):
        copy['evidence'] = [
            dict(item, as_of='<generated_at>') if isinstance(item, dict) and stamp is not None and item.get('as_of') == stamp else item
            for item in copy['evidence']
        ]
    return copy


def differences(left, right, path='$', limit=8):
    """JSON paths where two documents differ, with short values, so a failed equality says why."""
    found = []
    if isinstance(left, dict) and isinstance(right, dict):
        for key in sorted(set(left) | set(right), key=str):
            if key not in left or key not in right:
                found.append('%s.%s: %s' % (path, key, 'missing on the left' if key not in left else 'missing on the right'))
            else:
                found.extend(differences(left[key], right[key], '%s.%s' % (path, key), limit))
    elif isinstance(left, list) and isinstance(right, list) and len(left) == len(right):
        for index, (a, b) in enumerate(zip(left, right)):
            found.extend(differences(a, b, '%s[%d]' % (path, index), limit))
    elif left != right:
        found.append('%s: %s != %s' % (path, json.dumps(left)[:120], json.dumps(right)[:120]))
    return found[:limit]


def flag_split(left, right):
    """Both envelopes without data.feature_flags.abilities_enabled, and the two values removed."""
    values = []
    copies = []
    for envelope in (left, right):
        envelope = json.loads(json.dumps(envelope)) if isinstance(envelope, dict) else envelope
        flags = ((envelope or {}).get('data') or {}).get('feature_flags') if isinstance(envelope, dict) else None
        values.append(flags.pop('abilities_enabled', None) if isinstance(flags, dict) else None)
        copies.append(envelope)
    return copies[0], copies[1], tuple(values)


def compare(left, right, label):
    """Equality apart from generated_at; the detail names the first differing paths."""
    diff = differences(without_generated_at(left), without_generated_at(right))
    return not diff, label + ('' if not diff else '; ' + ' | '.join(diff))


operations = []
for path in sorted(glob.glob(os.path.join(ROOT, 'docs', 'reference', 'agent-operations', '*.json'))):
    with open(path, encoding='utf-8') as handle:
        operations.extend(json.load(handle)['operations'])
schema_by_cli = {op['cli']: op['schema'] for op in operations}
schema_by_ability = {op['ability']: op['schema'] for op in operations}
cli_by_ability = {op['ability']: op['cli'] for op in operations}
expected_abilities = sorted(schema_by_ability)

with open(os.path.join(ROOT, 'clicutcl.php'), encoding='utf-8') as handle:
    version_match = re.search(r"define\(\s*'CLICUTCL_VERSION',\s*'([^']+)'", handle.read())
plugin_version = version_match.group(1) if version_match else ''

documents = {}
summary_commands = []
for name, (cli, expected) in COMMANDS.items():
    exit_text = read(name + '.exit').strip()
    code = int(exit_text) if exit_text.lstrip('-').isdigit() else None
    out = read(name + '.out')
    doc = None
    if cli is not None:
        lines = [line for line in out.splitlines() if line.strip()]
        try:
            doc = json.loads(out) if len(lines) == 1 else None
        except ValueError:
            doc = None
        documents[name] = doc
        # 1. One JSON document with the snapshot schema and every envelope key.
        check('1.' + name + '.json', isinstance(doc, dict) and all(k in doc for k in ENVELOPE_KEYS),
              '%d line(s) on STDOUT' % len(lines))
        check('1.' + name + '.schema', isinstance(doc, dict) and doc.get('schema') == schema_by_cli.get(cli),
              'expected %s' % schema_by_cli.get(cli))
    # 2. Exit codes.
    if expected == 'gate:critical':
        status = doc.get('status') if isinstance(doc, dict) else None
        want = 2 if status == 'critical' else 0
    elif expected == 'gate:attention':
        status = doc.get('status') if isinstance(doc, dict) else None
        want = 2 if status in ('attention', 'critical') else 0
    else:
        want = expected
    check('2.' + name + '.exit', code == want, 'exit %s, expected %s' % (code, want))
    summary_commands.append({'name': name, 'exit': code, 'schema': doc.get('schema') if isinstance(doc, dict) else None})

for name in ('conversions-bad', 'status-subscriber'):
    check('2.' + name + '.stdout_empty', read(name + '.out').strip() == '')
check('2.doctor.same_as_fail_on', *compare(documents.get('doctor'), documents.get('doctor-attention'),
      'doctor and doctor --fail-on=attention differ only in generated_at'))

# 3. Plugin version of the checkout.
status_doc = documents.get('status') or {}
reported = ((status_doc.get('data') or {}).get('plugin_version') or {})
reported = reported.get('version') if isinstance(reported, dict) else reported
check('3.status.plugin_version', reported == plugin_version, 'reported %r, checkout %r' % (reported, plugin_version))

# 4. --limit=5000 clamps to 100 rows with input.clamped.
clamp_doc = documents.get('conversions-clamp') or {}
clamp_rows = len(((clamp_doc.get('data') or {}).get('rows')) or [])
clamp_codes = [w.get('code') for w in (clamp_doc.get('warnings') or []) if isinstance(w, dict)]
check('4.cli.clamp', clamp_rows == 100 and 'input.clamped' in clamp_codes, '%d rows, warnings %s' % (clamp_rows, clamp_codes))

# 5. Every snapshot CLI path was exercised.
exercised = {cli for cli, _ in COMMANDS.values() if cli}
missing = sorted(set(schema_by_cli) - exercised)
check('5.cli.paths_exercised', not missing, 'missing %s' % missing)

probes = {key: load_json('probe-%s.json' % key) for key in ('flag-off', 'flag-on', 'flag-off-again')}
for key, probe in probes.items():
    check('probe.' + key + '.parsed', isinstance(probe, dict))
probes = {key: probe if isinstance(probe, dict) else {} for key, probe in probes.items()}
api = all(probe.get('abilities_api') is True for probe in probes.values())
anon_code = read('anon-list.code').strip()
anon_body = read('anon-list.body')
summary_rest = {}
summary_clamp = {}

if api:
    # 6. Flag off: nothing registered, nothing listed.
    for key in ('flag-off', 'flag-off-again'):
        probe = probes[key]
        check('6.' + key + '.flag', probe.get('flag') == 0)
        check('6.' + key + '.no_abilities', probe.get('abilities') == [])
        check('6.' + key + '.no_category', probe.get('category_registered') is False)
        check('6.' + key + '.admin_list', ((probe.get('rest_admin_list') or {}).get('clicktrail_names')) == [])
    check('6.anonymous_list', anon_code != '200' or 'clicktrail/' not in anon_body, 'HTTP %s' % anon_code)
    check('6.anonymous_list_flag_on', read('anon-list-on.code').strip() != '200' or 'clicktrail/' not in read('anon-list-on.body'),
          'HTTP %s' % read('anon-list-on.code').strip())

    # 7. Flag on: the catalog, read-only, in REST, not public.
    on = probes['flag-on']
    abilities = on.get('abilities') or []
    names = sorted(a.get('name') for a in abilities)
    check('7.flag', on.get('flag') == 1)
    check('7.names', names == expected_abilities, 'registered %s' % names)
    check('7.category', on.get('category_registered') is True and all(a.get('category') == 'clicktrail' for a in abilities))
    check('7.annotations', all(a.get('annotations') == {'readonly': True, 'destructive': False, 'idempotent': True} for a in abilities))
    check('7.show_in_rest', all(a.get('show_in_rest') is True for a in abilities))
    check('7.not_public', all(a.get('public') is False for a in abilities))
    check('7.admin_list', sorted((on.get('rest_admin_list') or {}).get('clicktrail_names') or []) == expected_abilities)

    # 8. Execute as administrator: an envelope equal to the command's apart from generated_at.
    for ability in abilities:
        name = ability.get('name')
        run = ability.get('execute_admin') or {}
        check('8.' + name + '.ok', run.get('ok') is True and run.get('schema') == schema_by_ability.get(name), str(run.get('error')))
        command = next((n for n, (cli, _) in COMMANDS.items() if cli == cli_by_ability.get(name) and n not in ('doctor-attention', 'conversions-clamp')), None)
        if command:
            left, right = run.get('envelope'), documents.get(command)
            if name == 'clicktrail/get-status':
                # The commands ran with the flag off, the abilities with it on: status reports each
                # truthfully. Assert both values, then compare the rest.
                left, right, flags = flag_split(left, right)
                check('8.' + name + '.abilities_flag', flags == (True, False), 'ability %s, command %s' % flags)
            check('8.' + name + '.equals_command', *compare(left, right, 'ability envelope vs %s.out' % command))

    # 9. per_page 5000 through WP_Ability::execute().
    clamp = on.get('clamp') or {}
    check('9.ability.clamp', clamp.get('ok') is True and clamp.get('rows') == 100 and 'input.clamped' in (clamp.get('warning_codes') or []),
          'ok %s, rows %s, warnings %s, error %s' % (clamp.get('ok'), clamp.get('rows'), clamp.get('warning_codes'), clamp.get('error')))
    check('9.ability.clamp_equals_command', *compare(clamp.get('envelope'), clamp_doc, 'ability clamp vs conversions-clamp.out'))
    summary_clamp = {'rows': clamp.get('rows'), 'warning': 'input.clamped' in (clamp.get('warning_codes') or [])}

    # 10. Without manage_options nothing runs.
    check('10.permission_no_user', all(a.get('permission_no_user') != 'true' for a in abilities))
    check('10.permission_subscriber', all(a.get('permission_subscriber') != 'true' for a in abilities))
    sub_run = on.get('rest_subscriber_run')
    check('10.rest_subscriber_run', sub_run is None or sub_run.get('status') != 200, str(sub_run))
    summary_rest = {
        'flag_off': (probes['flag-off'].get('rest_admin_list') or {}).get('clicktrail_names'),
        'flag_on': (on.get('rest_admin_list') or {}).get('clicktrail_names'),
        'subscriber_list': (on.get('rest_subscriber_list') or {}).get('clicktrail_names'),
        'subscriber_list_status': (on.get('rest_subscriber_list') or {}).get('status'),
        'admin_run_status': (on.get('rest_admin_run') or {}).get('status'),
        'subscriber_run_status': (sub_run or {}).get('status'),
        'anonymous_status': int(anon_code) if anon_code.isdigit() else None,
    }
else:
    # 13. No Abilities API: nothing registered in any probe; 6 to 10 reported as absent.
    for key, probe in probes.items():
        check('13.' + key + '.no_abilities', probe.get('abilities') == [] and probe.get('category_registered') is False)
    check('13.abilities_api_absent', True, 'checks 6 to 10: Abilities API absent')

# 11. No `_doing_it_wrong()` notice about ClickTrail.
noticed = [line for line in read('doing-it-wrong.jsonl').splitlines() if 'clicktrail' in line.lower()]
check('11.doing_it_wrong', not noticed, '%d line(s) mention clicktrail' % len(noticed) + ''.join('; ' + line[:300] for line in noticed[:3]))

# 12. No fixture secret in any captured file.
leaks = []
for path in sorted(glob.glob(os.path.join(OUT, '*'))):
    if os.path.isfile(path) and not path.endswith('agent-surfaces-summary.json'):
        with open(path, encoding='utf-8', errors='replace') as handle:
            text = handle.read()
        leaks.extend('%s:%s' % (os.path.basename(path), secret) for secret in FIXTURE_SECRETS if secret in text)
check('12.no_fixture_secret', not leaks, ', '.join(leaks))

summary = {
    'versions': load_json('versions.json'),
    'commands': summary_commands,
    'abilities': sorted(a.get('name') for a in (probes['flag-on'].get('abilities') or [])),
    'abilities_api': api,
    'rest': summary_rest,
    'clamp': summary_clamp,
    'wp_ability_command': read('ability-help.exit').strip() == '0',
    'mcp_classes_found': (probes['flag-on'].get('mcp') or {}).get('classes_found'),
    'checks': checks,
}
with open(os.path.join(OUT, 'agent-surfaces-summary.json'), 'w', encoding='utf-8') as handle:
    json.dump(summary, handle, indent=2, sort_keys=True)
failed = [c for c in checks if not c['ok']]
print('%d check(s), %d failure(s)' % (len(checks), len(failed)))
sys.exit(1 if failed else 0)
