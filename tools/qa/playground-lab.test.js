// Offline gate for the Playground compatibility lab (specs/047-playground-compatibility-lab).
//
// Validates the committed blueprints and scenario files against the operation catalog
// (docs/reference/agent-operations/*.json), rejects in-memory variants that break a rule, checks the
// result comparison of tools/qa/playground/lab.js on literal result objects, and checks the runner's
// hygiene. Node built-ins only; no network, nothing boots. Run: npm run test:playground.
'use strict';

const assert = require('assert');
const fs = require('fs');
const path = require('path');

const ROOT = path.join(__dirname, '..', '..');
const LAB_DIR = path.join(ROOT, 'tools', 'qa', 'playground');
const lab = require(path.join(LAB_DIR, 'lab.js'));

let passed = 0;
const failures = [];
function test(name, fn) {
    try {
        fn();
        passed += 1;
    } catch (e) {
        failures.push(`${name}\n    ${e && e.message ? e.message.split('\n').join('\n    ') : e}`);
    }
}

const clone = (value) => JSON.parse(JSON.stringify(value));
const catalog = lab.loadCatalog(ROOT);
const committed = lab.loadLab(LAB_DIR);

function ctx(over = {}) {
    return { catalog, blueprints: [...committed.blueprints.keys()], fixtures: committed.fixtures, ...over };
}

/** Asserts that `problems` holds an entry containing every fragment. */
function assertProblem(problems, ...fragments) {
    const hit = problems.find((p) => fragments.every((f) => p.includes(f)));
    assert.ok(hit, `expected a problem naming ${fragments.map((f) => JSON.stringify(f)).join(' and ')}; got:\n${problems.join('\n') || '(none)'}`);
}

/** A copy of the committed lab with one scenario or blueprint replaced. */
function labWith({ scenario, blueprint, dropScenario, dropBlueprint } = {}) {
    const copy = {
        blueprints: new Map([...committed.blueprints].map(([k, v]) => [k, clone(v)])),
        scenarios: new Map([...committed.scenarios].map(([k, v]) => [k, clone(v)])),
        fixtures: [...committed.fixtures],
        cliVersion: committed.cliVersion,
        loadErrors: [],
    };
    if (scenario) copy.scenarios.set(scenario[0], scenario[1]);
    if (blueprint) copy.blueprints.set(blueprint[0], blueprint[1]);
    if (dropScenario) copy.scenarios.delete(dropScenario);
    if (dropBlueprint) copy.blueprints.delete(dropBlueprint);
    return copy;
}

const scenario = (id) => clone(committed.scenarios.get(id));
const blueprint = (id) => clone(committed.blueprints.get(id));
// The committed lab has no unsupported case since 045 merged; these marks keep the unsupported paths
// of the evidence and the runner under test.
const UNSUPPORTED_ID = 'conversions.wp-latest.schema6-write-path';
const UNSUPPORTED_REASON = 'lab gate: marked unsupported';
function markUnsupported(conversions) {
    const k = conversions.cases.find((c) => c.id === UNSUPPORTED_ID);
    k.support = 'unsupported';
    k.unsupported_reason = UNSUPPORTED_REASON;
    return conversions;
}
function labWithUnsupported() {
    const l = lab.loadLab(LAB_DIR);
    markUnsupported(l.scenarios.get('conversions'));
    return l;
}
const CORE = JSON.parse(fs.readFileSync(path.join(ROOT, 'docs/reference/agent-operations/core.json'), 'utf8'));

/* 1. The committed lab is valid -------------------------------------------------------------------- */

test('committed lab validates without problems', () => {
    assert.deepStrictEqual(lab.validateLab(committed, catalog), []);
});

test('committed lab has 6 blueprints, 10 scenario files and at least 36 cases', () => {
    assert.ok(committed.blueprints.size >= 6, `blueprints: ${committed.blueprints.size}`);
    for (const name of ['wp-minimum', 'wp-latest', 'woocommerce', 'forms-cf7', 'consent-plugin', 'optimizer']) {
        assert.ok(committed.blueprints.has(name), `missing blueprint ${name}`);
    }
    assert.strictEqual(committed.scenarios.size, 10);
    const cases = [...committed.scenarios.values()].reduce((n, s) => n + s.cases.length, 0);
    assert.ok(cases >= 36, `cases: ${cases}`);
});

test('every readonly core operation has exactly one scenario file with supported cases on wp-minimum and wp-latest', () => {
    for (const op of CORE.operations.filter((o) => o.readonly === true)) {
        const files = [...committed.scenarios.values()].filter((s) => s.operation === op.id);
        assert.strictEqual(files.length, 1, `${op.id}: ${files.length} scenario files`);
        for (const bp of ['wp-minimum', 'wp-latest']) {
            assert.ok(files[0].cases.some((k) => k.blueprint === bp && k.support === 'supported'), `${op.id} on ${bp}`);
        }
    }
});

test('spec FR-016 coverage: matrix cases, denial, redaction and clamp cases are committed', () => {
    const all = new Map();
    for (const s of committed.scenarios.values()) for (const k of s.cases) all.set(k.id, { ...k, operation: s.operation });
    const has = (id) => assert.ok(all.has(id), `missing case ${id}`);
    ['integrations.woocommerce.empty', 'integrations.woocommerce.baseline', 'integrations.forms-cf7.empty', 'integrations.forms-cf7.baseline',
        'consent-check.consent-plugin.default', 'compatibility.optimizer.empty', 'compatibility.wp-minimum.empty',
        'attribution-summary.wp-latest.campaign', 'attribution-summary.wp-latest.clamp', 'doctor.wp-latest.no-endpoint',
        'doctor.wp-latest.marker-endpoint', 'tracking-health.woocommerce.empty', 'conversions.wp-latest.schema6-write-path',
        'conversions.wp-latest.clamp', 'delivery-health.wp-latest.marker-endpoint'].forEach(has);
    assert.ok([...all.values()].some((k) => k.actor === 'anonymous' && k.expect.error === 'clicktrail_forbidden'), 'no anonymous denial');
    assert.strictEqual(all.get('conversions.wp-latest.clamp').input.per_page, 5000);
    assert.strictEqual(all.get('attribution-summary.wp-latest.clamp').input.days, 365);
    for (const id of ['conversions.wp-latest.baseline', 'delivery-health.wp-latest.marker-endpoint', 'doctor.wp-latest.marker-endpoint']) {
        assert.ok((all.get(id).expect.must_not_contain || []).length > 0, `${id} carries no redaction marker`);
    }
    assert.deepStrictEqual(all.get('doctor.wp-latest.no-endpoint').expect.findings.count, { 'delivery.endpoint_missing': 1 });
});

test('the schema-6 write-path case is supported now that 045 is merged (Installer::DB_VERSION 7)', () => {
    const installer = fs.readFileSync(path.join(ROOT, 'includes/database/class-installer.php'), 'utf8');
    assert.match(installer, /function\s+touch_events_provenance_ready\s*\(/, '045 provides the provenance marker the fixture clears');
    assert.match(installer, /const\s+DB_VERSION\s*=\s*7\s*;/);
    const kase = scenario('conversions').cases.find((k) => k.id === 'conversions.wp-latest.schema6-write-path');
    assert.strictEqual(kase.support, 'supported');
    assert.strictEqual(kase.unsupported_reason, '');
});

test('fixture names are read from the CT_LAB_FIXTURES line of the mu-plugin', () => {
    assert.deepStrictEqual(committed.fixtures, ['empty', 'baseline', 'delivery-no-endpoint', 'delivery-marker-endpoint', 'consent-mode-on', 'schema6-write-path']);
});

/* 2. Catalog link ------------------------------------------------------------------------------------ */

test('every scenario operation is in the catalog, readonly, with the catalog schema', () => {
    for (const s of committed.scenarios.values()) {
        const op = catalog.operations.get(s.operation);
        assert.ok(op, `${s.id}: ${s.operation} not in the catalog`);
        assert.strictEqual(op.readonly, true);
        for (const k of s.cases) {
            if (k.expect.error === null) assert.strictEqual(k.expect.schema, op.schema, k.id);
        }
    }
});

test('the catalog loader throws a clear error when core.json is missing', () => {
    assert.throws(() => lab.loadCatalog(path.join(ROOT, 'tools')), /core\.json is missing/);
});

test('reserved operation names are known to the catalog and not operations', () => {
    for (const id of ['plan-repair', 'run-test', 'apply-repair']) {
        if (!catalog.operations.has(id)) assert.ok(catalog.reserved.has(id), id);
    }
});

/* 3. Negative cases built in memory (spec FR-022 and T003) --------------------------------------------- */

test('negative: unknown operation', () => {
    const s = scenario('status');
    s.operation = 'get-statuz';
    assertProblem(lab.validateScenario('status', s, ctx()), 'scenarios/status.json', '$.operation', 'get-statuz');
});

test('negative: unpinned WordPress ("latest")', () => {
    const b = blueprint('wp-latest');
    b.preferredVersions.wp = 'latest';
    assertProblem(lab.validateBlueprint('wp-latest', b), 'blueprints/wp-latest.json', 'preferredVersions.wp');
});

test('negative: unpinned PHP', () => {
    const b = blueprint('wp-latest');
    b.preferredVersions.php = '8';
    assertProblem(lab.validateBlueprint('wp-latest', b), 'preferredVersions.php');
});

test('negative: plugin installed by slug without a version', () => {
    const b = blueprint('forms-cf7');
    b.steps[1].pluginData = { resource: 'wordpress.org/plugins', slug: 'contact-form-7' };
    assertProblem(lab.validateBlueprint('forms-cf7', b), 'blueprints/forms-cf7.json', 'steps[1].pluginData');
});

test('negative: plugin zip URL without a version or off wordpress.org', () => {
    for (const url of ['https://downloads.wordpress.org/plugin/contact-form-7.zip', 'https://example.com/plugin/contact-form-7.6.2.2.zip']) {
        const b = blueprint('forms-cf7');
        b.steps[1].pluginData.url = url;
        assertProblem(lab.validateBlueprint('forms-cf7', b), 'steps[1].pluginData.url');
    }
});

test('negative: forbidden step type', () => {
    const b = blueprint('wp-minimum');
    b.steps.splice(1, 0, { step: 'runSql', sql: { resource: 'literal', name: 'x.sql', contents: 'DELETE FROM wp_options' } });
    assertProblem(lab.validateBlueprint('wp-minimum', b), 'steps[1].step', 'runSql');
});

test('negative: foreign runPHP code', () => {
    const b = blueprint('wp-minimum');
    b.steps[b.steps.length - 1].code = "<?php require '/wordpress/wp-load.php'; update_option('x', 1); ct_lab_run();";
    assertProblem(lab.validateBlueprint('wp-minimum', b), 'code', 'lab entry line');
});

test('negative: second runPHP step or runPHP not last', () => {
    const b = blueprint('wp-minimum');
    b.steps.push(clone(b.steps[b.steps.length - 1]));
    assertProblem(lab.validateBlueprint('wp-minimum', b), 'exactly one runPHP');
    assertProblem(lab.validateBlueprint('wp-minimum', b), 'must be the last step');
});

test('negative: shorthand top-level key and extra constant', () => {
    const b = blueprint('wp-minimum');
    b.plugins = ['contact-form-7'];
    b.steps[0].consts.WP_DEBUG = true;
    const problems = lab.validateBlueprint('wp-minimum', b);
    assertProblem(problems, '$.plugins', 'unknown key');
    assertProblem(problems, 'consts');
});

test('negative: missing fixture', () => {
    const s = scenario('status');
    s.cases[0].fixture = 'no-such-fixture';
    assertProblem(lab.validateScenario('status', s, ctx()), 'scenarios/status.json', '$.cases[0].fixture', 'no-such-fixture');
});

test('negative: missing blueprint', () => {
    const s = scenario('status');
    s.cases[0].blueprint = 'wp-nine';
    assertProblem(lab.validateScenario('status', s, ctx()), '$.cases[0].blueprint', 'wp-nine');
});

test('negative: unsupported without a reason', () => {
    const s = scenario('status');
    s.cases[0].support = 'unsupported';
    s.cases[0].unsupported_reason = '';
    assertProblem(lab.validateScenario('status', s, ctx()), '$.cases[0].unsupported_reason');
});

test('negative: reserved operation in a supported case; accepted only when unsupported with a reason', () => {
    const s = scenario('status');
    s.id = 'run-test';
    s.operation = 'run-test';
    s.cases = [s.cases[2]];
    s.cases[0].id = 'run-test.wp-latest.anonymous';
    assertProblem(lab.validateScenario('run-test', s, ctx()), '$.cases[0].support', 'run-test');
    s.cases[0].support = 'unsupported';
    s.cases[0].unsupported_reason = 'needs a run-test provider';
    assert.deepStrictEqual(lab.validateScenario('run-test', s, ctx()), []);
});

test('plan-repair is a catalog operation (044 repair.json), no longer reserved', () => {
    assert.ok(catalog.operations.has('plan-repair'));
    assert.strictEqual(catalog.operations.get('plan-repair').provider, 'repair');
    assert.strictEqual(catalog.operations.get('plan-repair').readonly, true);
    assert.ok(!catalog.reserved.has('plan-repair'));
    assert.ok(catalog.reserved.has('run-test') && catalog.reserved.has('apply-repair'));
});

test('negative: duplicate case id across files', () => {
    const s = scenario('integrations');
    s.cases[0].id = 'integrations.wp-latest.empty';
    assertProblem(lab.validateLab(labWith({ scenario: ['integrations', s] }), catalog), 'duplicate case id', 'integrations.wp-latest.empty');
});

test('negative: blueprint used by no case', () => {
    const extra = blueprint('wp-latest');
    assertProblem(lab.validateLab(labWith({ blueprint: ['wp-spare', extra] }), catalog), 'blueprints/wp-spare.json', 'used by no case');
});

test('negative: __proto__ path segment', () => {
    const s = scenario('status');
    s.cases[0].expect.data.push({ path: '__proto__.polluted', equals: 1 });
    assertProblem(lab.validateScenario('status', s, ctx()), 'data[4].path', '__proto__');
});

test('negative: unknown key in a case and in expect', () => {
    const s = scenario('status');
    s.cases[0].php = '<?php phpinfo();';
    s.cases[1].expect.sql = 'SELECT 1';
    const problems = lab.validateScenario('status', s, ctx());
    assertProblem(problems, '$.cases[0].php', 'unknown key');
    assertProblem(problems, '$.cases[1].expect.sql', 'unknown key');
});

test('negative: expect.error together with expect.schema', () => {
    const s = scenario('status');
    s.cases[2].expect.schema = 'clicktrail/status.v1';
    assertProblem(lab.validateScenario('status', s, ctx()), '$.cases[2].expect.schema', 'absent when expect.error');
});

test('negative: findings.count code also in findings.absent with a count above 0', () => {
    const s = scenario('status');
    s.cases[0].expect.findings.count = { 'storage.table_not_ready': 2 };
    assertProblem(lab.validateScenario('status', s, ctx()), 'findings.count.storage.table_not_ready', 'contradicts findings.absent');
});

test('negative: findings.count 0 for a code in findings.present', () => {
    const s = scenario('doctor');
    s.cases[2].expect.findings.count = { 'delivery.endpoint_missing': 0 };
    assertProblem(lab.validateScenario('doctor', s, ctx()), 'contradicts findings.present');
});

test('negative: confined.text shorter than 8 characters or containing a quote', () => {
    for (const text of ['=HYP', '=HYPERLINK("']) {
        const s = scenario('conversions');
        s.cases[0].expect.confined[0].text = text;
        assertProblem(lab.validateScenario('conversions', s, ctx()), 'confined[0].text');
    }
});

test('negative: case id that does not start with its file id and a dot', () => {
    const s = scenario('status');
    s.cases[0].id = 'statuswp-minimum.empty';
    assertProblem(lab.validateScenario('status', s, ctx()), '$.cases[0].id', 'must start with');
});

test('negative: a readonly core operation with no scenario file', () => {
    assertProblem(lab.validateLab(labWith({ dropScenario: 'doctor' }), catalog), 'doctor', 'exactly one scenario file');
});

test('negative: an operation with no supported case on wp-minimum', () => {
    const s = scenario('form-inspection');
    s.cases[0].support = 'unsupported';
    s.cases[0].unsupported_reason = 'test';
    assertProblem(lab.validateLab(labWith({ scenario: ['form-inspection', s] }), catalog), 'inspect-form needs a supported case on wp-minimum');
});

test('negative: expected schema differs from the catalog', () => {
    const s = scenario('status');
    s.cases[0].expect.schema = 'clicktrail/status.v2';
    assertProblem(lab.validateScenario('status', s, ctx()), '$.cases[0].expect.schema', 'catalog schema');
});

test('negative: input key not in the operation input schema', () => {
    const s = scenario('conversions');
    s.cases[0].input = { sql: 'DROP TABLE' };
    assertProblem(lab.validateScenario('conversions', s, ctx()), '$.cases[0].input.sql');
});

test('negative: a data assertion with two kinds, and a status outside the envelope statuses', () => {
    const s = scenario('status');
    s.cases[0].expect.data[0] = { path: 'db.version', equals: 6, type: 'int' };
    s.cases[1].expect.status = ['fine'];
    const problems = lab.validateScenario('status', s, ctx());
    assertProblem(problems, 'data[0]', 'exactly one of');
    assertProblem(problems, '$.cases[1].expect.status');
});

test('negative: runner default CLI version not exact', () => {
    const copy = labWith();
    copy.cliVersion = '3';
    assertProblem(lab.validateLab(copy, catalog), 'run.sh', 'CT_LAB_CLI_VERSION');
});

/* 4. checkResult ------------------------------------------------------------------------------------ */

function kase(expect, id = 'conversions.wp-latest.baseline') {
    return { id, expect: { error: null, schema: 'clicktrail/conversions.v1', status: ['ok', 'attention'], ...expect } };
}

function resultText({ envelope, error = null, labError = null, seed, id = 'conversions.wp-latest.baseline' } = {}) {
    const out = {
        contract: 1,
        case: id,
        lab: { wp: '7.2', php: '8.3.37', plugin: '1.16.0', db_engine: 'sqlite', wpdb_class: 'WP_SQLite_DB', abilities_api: true, now: '2027-01-01T00:00:00Z', error: labError },
        error: labError ? null : error,
        result: labError || error ? null : envelope,
    };
    if (seed) out.lab.seed = seed;
    return JSON.stringify(out, null, 2);
}

const ENVELOPE = {
    schema: 'clicktrail/conversions.v1',
    generated_at: '2027-01-01T00:00:00Z',
    status: 'ok',
    data: {
        page: 1,
        per_page: 20,
        total: 5,
        amount: 49.99,
        rows: [
            { id: 1, status: 'attributed', last_touch: { source: 'google', medium: 'cpc', campaign: '=HYPERLINK("http://capture.invalid")' } },
            { id: 2, status: 'partial', last_touch: { source: 'partner', medium: '', campaign: '' } },
        ],
        groups: [{ campaign: 'brand' }],
    },
    findings: [
        { code: 'tracking.heartbeat_missing', severity: 'info', basis: 'runtime', message: 'No heartbeat.', context: {} },
    ],
    evidence: [{ id: 'conversions.page', basis: 'runtime', as_of: null, summary: 'Stored.' }],
    warnings: [],
    truncated: false,
};
const envelope = (mutate) => {
    const e = clone(ENVELOPE);
    if (mutate) mutate(e);
    return e;
};
const check = (expect, text) => lab.checkResult(kase(expect), text);
const assertOutcome = (verdict, outcome, fragment = '') => {
    assert.strictEqual(verdict.outcome, outcome, JSON.stringify(verdict));
    assert.ok(verdict.detail.includes(fragment), `detail ${JSON.stringify(verdict.detail)} lacks ${JSON.stringify(fragment)}`);
};

test('checkResult: every expectation met passes', () => {
    const verdict = check({
        truncated: false,
        findings: { present: ['tracking.heartbeat_missing'], absent: ['storage.table_not_ready'], count: { 'tracking.heartbeat_missing': 1, 'delivery.endpoint_missing': 0 } },
        warnings: { present: [], absent: ['storage.not_ready'] },
        evidence: { include: ['runtime'], exclude: ['inference'] },
        data: [
            { path: 'total', equals: 5 }, { path: 'rows', length: 2 }, { path: 'rows.0.status', type: 'string' },
            { path: 'total', min: 5 }, { path: 'total', max: 5 }, { path: 'amount', type: 'float' }, { path: 'page', type: 'int' },
        ],
        must_not_contain: ['ct-lab-marker-session'],
        confined: [{ text: '=HYPERLINK(', under: 'rows' }],
    }, resultText({ envelope: envelope() }));
    assertOutcome(verdict, 'pass');
});

test('checkResult: required finding missing', () => {
    assertOutcome(check({ findings: { present: ['delivery.endpoint_missing'], absent: [] } }, resultText({ envelope: envelope() })), 'fail', 'delivery.endpoint_missing');
});

test('checkResult: forbidden finding present', () => {
    assertOutcome(check({ findings: { present: [], absent: ['tracking.heartbeat_missing'] } }, resultText({ envelope: envelope() })), 'fail', 'tracking.heartbeat_missing');
});

test('checkResult: excluded evidence basis present', () => {
    assertOutcome(check({ evidence: { include: [], exclude: ['runtime'] } }, resultText({ envelope: envelope() })), 'fail', 'evidence runtime');
});

test('checkResult: data path missing', () => {
    assertOutcome(check({ data: [{ path: 'rows.5.status', type: 'string' }] }, resultText({ envelope: envelope() })), 'fail', 'data.rows.5.status: missing');
});

test('checkResult: equals compares 49.99 with 49.9900 as numbers, as a number and as a numeric string', () => {
    const asNumber = resultText({ envelope: envelope() }).replace('"amount": 49.99', '"amount": 49.9900');
    assert.ok(asNumber.includes('49.9900'));
    assertOutcome(check({ data: [{ path: 'amount', equals: 49.99 }] }, asNumber), 'pass');
    const asString = resultText({ envelope: envelope((e) => { e.data.amount = '49.9900'; }) });
    assertOutcome(check({ data: [{ path: 'amount', equals: 49.99 }] }, asString), 'pass');
    assertOutcome(check({ data: [{ path: 'amount', equals: 49.98 }] }, asString), 'fail', 'data.amount');
    assertOutcome(check({ data: [{ path: 'rows.0.status', equals: 5 }] }, asString), 'fail', 'data.rows.0.status');
});

test('checkResult: length, min, max and type failures', () => {
    const text = resultText({ envelope: envelope() });
    assertOutcome(check({ data: [{ path: 'rows', length: 3 }] }, text), 'fail', 'expected length 3');
    assertOutcome(check({ data: [{ path: 'total', min: 6 }] }, text), 'fail', 'below 6');
    assertOutcome(check({ data: [{ path: 'total', max: 4 }] }, text), 'fail', 'above 4');
    assertOutcome(check({ data: [{ path: 'total', type: 'string' }] }, text), 'fail', 'expected type string');
    assertOutcome(check({ data: [{ path: 'amount', type: 'int' }] }, text), 'fail', 'expected type int');
});

test('checkResult: a path through an inherited property is missing, not followed', () => {
    assertOutcome(check({ data: [{ path: 'rows.constructor', type: 'object' }] }, resultText({ envelope: envelope() })), 'fail', 'missing');
    assertOutcome(check({ data: [{ path: 'total.toString', type: 'object' }] }, resultText({ envelope: envelope() })), 'fail', 'missing');
});

test('checkResult: marker found in the raw text', () => {
    const text = resultText({ envelope: envelope((e) => { e.findings[0].message = 'visitor ct-lab-marker-session'; }) });
    assertOutcome(check({ must_not_contain: ['ct-lab-marker-session'] }, text), 'fail', 'ct-lab-marker-session');
});

test('checkResult: findings.count met, exceeded and expected 0 with one present', () => {
    const twice = resultText({ envelope: envelope((e) => {
        e.findings.push({ code: 'delivery.endpoint_missing', severity: 'high', basis: 'configuration', message: 'x', context: {} });
        e.findings.push({ code: 'delivery.endpoint_missing', severity: 'high', basis: 'configuration', message: 'y', context: {} });
    }) });
    const once = resultText({ envelope: envelope((e) => {
        e.findings.push({ code: 'delivery.endpoint_missing', severity: 'high', basis: 'configuration', message: 'x', context: {} });
    }) });
    assertOutcome(check({ findings: { present: [], absent: [], count: { 'delivery.endpoint_missing': 1 } } }, once), 'pass');
    assertOutcome(check({ findings: { present: [], absent: [], count: { 'delivery.endpoint_missing': 1 } } }, twice), 'fail', 'expected 1, got 2');
    assertOutcome(check({ findings: { present: [], absent: [], count: { 'delivery.endpoint_missing': 0 } } }, once), 'fail', 'expected 0, got 1');
});

test('checkResult: a code of warnings.absent present, and a warning of warnings.present missing', () => {
    const text = resultText({ envelope: envelope((e) => { e.warnings.push({ code: 'input.clamped', message: 'clamped' }); }) });
    assertOutcome(check({ warnings: { present: [], absent: ['input.clamped'] } }, text), 'fail', 'warning input.clamped');
    assertOutcome(check({ warnings: { present: ['input.clamped'], absent: [] } }, text), 'pass');
    assertOutcome(check({ warnings: { present: ['input.clamped'], absent: [] } }, resultText({ envelope: envelope() })), 'fail', 'warning input.clamped');
});

test('checkResult: confined text also in a finding message', () => {
    const text = resultText({ envelope: envelope((e) => { e.findings[0].message = 'campaign =HYPERLINK("x")'; }) });
    assertOutcome(check({ confined: [{ text: '=HYPERLINK(', under: 'rows' }] }, text), 'fail', 'also found outside data.rows');
});

test('checkResult: confined text also in an object key outside the subtree', () => {
    const text = resultText({ envelope: envelope((e) => { e.data.groups[0]['=HYPERLINK("x")'] = 1; }) });
    assertOutcome(check({ confined: [{ text: '=HYPERLINK(', under: 'rows' }] }, text), 'fail', 'also found outside data.rows');
});

test('checkResult: confined text missing under the path', () => {
    assertOutcome(check({ confined: [{ text: '=HYPERLINK(', under: 'groups' }] }, resultText({ envelope: envelope() })), 'fail', 'not found under data.groups');
});

test('checkResult: lab.error other than storage_not_ready is an environment failure', () => {
    for (const code of ['services_missing', 'fixture_unavailable', 'plugin_missing', 'encode_failed']) {
        assertOutcome(check({}, resultText({ labError: code })), 'env', code);
    }
});

test('checkResult: storage_not_ready fails the case with the versions of the seed report', () => {
    const verdict = check({}, resultText({ labError: 'storage_not_ready', seed: { fixture: 'empty', db_version: 6, db_expected_version: 7, touch_events_ready: false, storage_ready: false, provenance_ready: false } }));
    assertOutcome(verdict, 'fail', 'storage_not_ready');
    assert.ok(verdict.detail.includes('db_version 6'), verdict.detail);
    assert.ok(verdict.detail.includes('expected 7'), verdict.detail);
    assert.ok(verdict.detail.includes('touch_events_ready false'), verdict.detail);
});

test('checkResult: storage_not_ready written for another case is an environment failure, not a result of this case', () => {
    const text = resultText({ id: 'conversions.wp-minimum.baseline', labError: 'storage_not_ready', seed: { db_version: 6, db_expected_version: 6, touch_events_ready: false } });
    assertOutcome(check({}, text), 'env', 'not conversions.wp-latest.baseline');
    // A lab error raised before the case was read carries no case id and stays an environment failure.
    assertOutcome(check({}, resultText({ id: null, labError: 'scenario_invalid' })), 'env', 'scenario_invalid');
});

test('renderEvidence: with the list of cases run, a supported case outside it is NOT RUN even when an old result file exists', () => {
    const tmp = fs.mkdtempSync(path.join(require('os').tmpdir(), 'ct-lab-gate-'));
    try {
        const old = 'status.wp-latest.empty';
        fs.mkdirSync(path.join(tmp, old, 'out'), { recursive: true });
        const statusEnvelope = { schema: 'clicktrail/status.v1', status: 'ok', data: { db: { version: 7, expected_version: 7, tables: { touch_events: true } }, site: { multisite: false } }, findings: [], evidence: [{ basis: 'runtime' }, { basis: 'configuration' }], warnings: [], truncated: false };
        fs.writeFileSync(path.join(tmp, old, 'out', 'result.json'), resultText({ id: old, envelope: statusEnvelope, seed: { db_version: 7, db_expected_version: 7, provenance_ready: true } }));
        assert.ok(lab.renderEvidence(tmp, { lab: committed }).includes(`| ${old} | PASS |`), 'without a list every result file is read');
        const md = lab.renderEvidence(tmp, { lab: labWithUnsupported(), ran: ['status.wp-minimum.empty'] });
        assert.ok(md.includes(`| ${old} | NOT RUN |`), md);
        assert.ok(md.includes('| status.wp-minimum.empty | NO RESULT |'), md);
        assert.ok(md.includes('- Cases: 0 pass,'), md);
        assert.ok(md.includes(`| ${UNSUPPORTED_ID} | UNSUPPORTED |`), md);
    } finally {
        fs.rmSync(tmp, { recursive: true, force: true });
    }
});

test('checkResult: unparsable text and a foreign contract are environment failures', () => {
    assertOutcome(check({}, '{ "contract": 1, '), 'env', 'not valid JSON');
    assertOutcome(check({}, JSON.stringify({ contract: 2, lab: {} })), 'env', 'contract 1');
    assertOutcome(check({}, resultText({ envelope: envelope(), id: 'conversions.wp-minimum.baseline' })), 'env', 'not conversions.wp-latest.baseline');
});

test('checkResult: expected error matched', () => {
    const k = { id: 'status.wp-latest.anonymous', expect: { error: 'clicktrail_forbidden', must_not_contain: ['clicktrail/status.v1'] } };
    const text = resultText({ id: 'status.wp-latest.anonymous', error: { code: 'clicktrail_forbidden', status: 403 } });
    assertOutcome(lab.checkResult(k, text), 'pass');
});

test('checkResult: expected error but an envelope came back', () => {
    const k = { id: 'conversions.wp-latest.baseline', expect: { error: 'clicktrail_forbidden' } };
    assertOutcome(lab.checkResult(k, resultText({ envelope: envelope() })), 'fail', 'expected error clicktrail_forbidden, got an envelope');
});

test('checkResult: unexpected error', () => {
    assertOutcome(check({}, resultText({ error: { code: 'clicktrail_forbidden', status: 403 } })), 'fail', 'unexpected error');
});

test('checkResult: schema, status and truncated mismatches', () => {
    assertOutcome(check({ schema: 'clicktrail/status.v1' }, resultText({ envelope: envelope() })), 'fail', 'schema');
    assertOutcome(check({ status: ['critical'] }, resultText({ envelope: envelope() })), 'fail', 'status');
    assertOutcome(check({ truncated: true }, resultText({ envelope: envelope() })), 'fail', 'truncated');
});

test('renderEvidence: header carries the schema from the seed reports; unsupported and unrun cases are listed', () => {
    const tmp = fs.mkdtempSync(path.join(require('os').tmpdir(), 'ct-lab-gate-'));
    try {
        const id = 'status.wp-latest.empty';
        fs.mkdirSync(path.join(tmp, id, 'out'), { recursive: true });
        const statusEnvelope = { schema: 'clicktrail/status.v1', status: 'ok', data: { db: { version: 7, expected_version: 7, tables: { touch_events: true } }, site: { multisite: false } }, findings: [], evidence: [{ basis: 'runtime' }, { basis: 'configuration' }], warnings: [], truncated: false };
        fs.writeFileSync(path.join(tmp, id, 'out', 'result.json'), resultText({ id, envelope: statusEnvelope, seed: { db_version: 7, db_expected_version: 7, provenance_ready: true } }));
        const md = lab.renderEvidence(tmp, { commit: 'abc123', dirty: '0', cliVersion: '3.1.68', date: '2027-01-01', lab: labWithUnsupported() });
        assert.ok(md.includes('Schema: 7'), md);
        assert.ok(md.includes('| status.wp-latest.empty | PASS | 7.2 | 8.3.37 | 1.16.0 | 7 / 7 | true |'), md);
        assert.ok(md.includes(`| ${UNSUPPORTED_ID} | UNSUPPORTED |`), md);
        assert.ok(md.includes('| status.wp-minimum.empty | NO RESULT |'), md);
        assert.ok(md.includes('abc123'), md);
    } finally {
        fs.rmSync(tmp, { recursive: true, force: true });
    }
});

/* 5. Runner hygiene --------------------------------------------------------------------------------- */

const RUNNER = fs.readFileSync(path.join(LAB_DIR, 'run.sh'), 'utf8');

test('runner: default CLI version is exact and is the one loadLab reports', () => {
    assert.match(committed.cliVersion, /^\d+\.\d+\.\d+$/);
    assert.ok(RUNNER.includes(`CT_LAB_CLI_VERSION:-${committed.cliVersion}}`));
});

test('runner: no eval, no floating version words, strict mode, executable', () => {
    assert.ok(!/\beval\b/.test(RUNNER), 'eval');
    assert.ok(!/\b(latest|nightly|beta)\b/i.test(RUNNER), 'floating version word');
    assert.ok(RUNNER.includes('set -euo pipefail'));
    assert.ok((fs.statSync(path.join(LAB_DIR, 'run.sh')).mode & 0o111) !== 0, 'run.sh is not executable');
});

test('runner: every expansion in the npx call is quoted, and the mounts are exactly the three of the plan', () => {
    const lines = RUNNER.split('\n');
    const start = lines.findIndex((l) => /\bnpx\b/.test(l) && !l.trim().startsWith('#') && !l.includes('command -v'));
    assert.ok(start >= 0, 'no npx call');
    const call = [];
    for (let i = start; i < lines.length; i += 1) {
        call.push(lines[i]);
        if (!lines[i].trimEnd().endsWith('\\')) break;
    }
    for (const line of call) {
        const unquoted = line.replace(/"(?:[^"\\]|\\.)*"/g, '""');
        assert.ok(!unquoted.includes('$'), `unquoted expansion: ${line.trim()}`);
    }
    const mounts = call.filter((l) => l.includes('--mount='));
    assert.deepStrictEqual(mounts.map((l) => l.trim().replace(/ \\$/, '')), [
        '--mount="$PLUGIN:/wordpress/wp-content/plugins/click-trail-handler"',
        '--mount="$HERE/mu:/wordpress/wp-content/mu-plugins"',
        '--mount="$case_dir:/lab"',
    ]);
    assert.ok(call.some((l) => l.includes('"@wp-playground/cli@${CLI_VERSION}" run-blueprint')));
});

test('lab.js uses no child process and no evaluation', () => {
    const source = fs.readFileSync(path.join(LAB_DIR, 'lab.js'), 'utf8');
    assert.ok(!/require\(['"]child_process['"]\)/.test(source), 'child_process');
    assert.ok(!/\beval\s*\(|new Function\s*\(/.test(source), 'eval');
});

/* 6. Runner dry run with a stub Playground CLI (spec FR-018 to FR-020, SC-004) ------------------------ */
//
// run.sh is run for real with an `npx` stub first on PATH: the stub copies a canned result file into the
// mounted /lab directory instead of booting WordPress. No network; bash and the system tools run.sh uses.

const { spawnSync } = require('child_process');
const os = require('os');

const REAL_ROOT = fs.realpathSync(ROOT);
const STUB_NPX = `#!/usr/bin/env bash
# Stub of the Playground CLI for the lab gate. Like a CLI that reads standard input, it drains it.
cat >/dev/null
printf '%s\\n' "$*" >>"$CT_STUB_LOG"
case_dir=""
for a in "$@"; do
	case "$a" in
		--mount=*:/lab) case_dir="\${a#--mount=}"; case_dir="\${case_dir%:/lab}" ;;
	esac
done
id="$(basename "$case_dir")"
[ "$id" != "\${CT_STUB_FAIL_BOOT:-}" ] || { echo "boot failed" >&2; exit 1; }
if [ -f "$CT_STUB_RESULTS/$id.json" ]; then cp "$CT_STUB_RESULTS/$id.json" "$case_dir/out/result.json"; fi
exit 0
`;

const FORM_OK = {
    schema: 'clicktrail/form-inspection.v1',
    generated_at: '2027-01-01T00:00:00Z',
    status: 'ok',
    data: { total_forms: 0, builders: [] },
    findings: [],
    evidence: [{ id: 'forms.scan', basis: 'configuration', as_of: null, summary: 'x' }],
    warnings: [],
    truncated: false,
};

function withRunnerSandbox(fn) {
    const tmp = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'ct-lab-runner-')));
    try {
        const bin = path.join(tmp, 'bin');
        const results = path.join(tmp, 'results');
        fs.mkdirSync(bin);
        fs.mkdirSync(results);
        fs.writeFileSync(path.join(bin, 'npx'), STUB_NPX, { mode: 0o755 });
        const sandbox = {
            tmp,
            log: path.join(tmp, 'npx.log'),
            canned(id, text) {
                fs.writeFileSync(path.join(results, `${id}.json`), text);
            },
            // A copy of the files run.sh and lab.js read, with one case marked unsupported; returns its run.sh.
            mirrorWithUnsupported() {
                const repo = path.join(tmp, 'mirror');
                const labCopy = path.join(repo, 'tools', 'qa', 'playground');
                fs.cpSync(LAB_DIR, labCopy, { recursive: true });
                fs.cpSync(path.join(ROOT, 'docs', 'reference', 'agent-operations'), path.join(repo, 'docs', 'reference', 'agent-operations'), { recursive: true });
                fs.copyFileSync(path.join(ROOT, 'clicutcl.php'), path.join(repo, 'clicutcl.php'));
                const file = path.join(labCopy, 'scenarios', 'conversions.json');
                fs.writeFileSync(file, `${JSON.stringify(markUnsupported(JSON.parse(fs.readFileSync(file, 'utf8'))), null, 2)}\n`);
                return path.join(labCopy, 'run.sh');
            },
            run(args, { out = path.join(tmp, 'out'), env = {}, script = path.join(LAB_DIR, 'run.sh') } = {}) {
                const baseEnv = { ...process.env };
                delete baseEnv.CT_LAB_CLI_VERSION;
                delete baseEnv.CT_LAB_PLUGIN;
                const res = spawnSync('bash', [script, ...args], {
                    cwd: tmp,
                    encoding: 'utf8',
                    timeout: 20000,
                    env: { ...baseEnv, PATH: `${bin}${path.delimiter}${process.env.PATH}`, TMPDIR: tmp, CT_LAB_OUT: out, CT_STUB_RESULTS: results, CT_STUB_LOG: path.join(tmp, 'npx.log'), ...env },
                });
                return { code: res.status, stdout: res.stdout || '', stderr: res.stderr || '', lines: (res.stdout || '').split('\n').filter((l) => /^(PASS|FAIL|ENV|UNSUPPORTED) /.test(l)) };
            },
        };
        fn(sandbox);
    } finally {
        fs.rmSync(tmp, { recursive: true, force: true });
    }
}

const formOk = (id) => resultText({ id, envelope: clone(FORM_OK) });

test('runner dry run: every case gets a line, exit 0 when all pass, the pinned CLI and the three mounts', () => {
    withRunnerSandbox((s) => {
        s.canned('form-inspection.wp-minimum.empty', formOk('form-inspection.wp-minimum.empty'));
        s.canned('form-inspection.wp-latest.empty', formOk('form-inspection.wp-latest.empty'));
        const r = s.run(['form-inspection']);
        assert.strictEqual(r.code, 0, r.stdout + r.stderr);
        // The stub drains standard input: a CLI that reads it must not swallow the remaining cases.
        assert.deepStrictEqual(r.lines, ['PASS form-inspection.wp-minimum.empty', 'PASS form-inspection.wp-latest.empty'], r.stdout + r.stderr);
        const log = fs.readFileSync(s.log, 'utf8');
        assert.strictEqual(log.trim().split('\n').length, 2, log);
        assert.ok(log.includes(`@wp-playground/cli@${committed.cliVersion} run-blueprint --blueprint=${LAB_DIR}/blueprints/wp-minimum.json`), log);
        assert.ok(log.includes(`--mount=${LAB_DIR}/mu:/wordpress/wp-content/mu-plugins`), log);
        assert.ok(log.includes(':/wordpress/wp-content/plugins/click-trail-handler'), log);
        const written = JSON.parse(fs.readFileSync(path.join(s.tmp, 'out', 'form-inspection.wp-latest.empty', 'scenario.json'), 'utf8'));
        assert.deepStrictEqual(Object.keys(written), ['id', 'operation', 'input', 'fixture', 'actor']);
        assert.strictEqual(written.operation, 'inspect-form');
    });
});

test('runner dry run: a failed expectation and storage_not_ready exit 1 with FAIL and the first failed expectation', () => {
    withRunnerSandbox((s) => {
        s.canned('form-inspection.wp-minimum.empty', resultText({ id: 'form-inspection.wp-minimum.empty', envelope: { ...clone(FORM_OK), data: { total_forms: 1, builders: [] } } }));
        s.canned('form-inspection.wp-latest.empty', resultText({ id: 'form-inspection.wp-latest.empty', labError: 'storage_not_ready', seed: { db_version: 6, db_expected_version: 6, touch_events_ready: false } }));
        const r = s.run(['form-inspection']);
        assert.strictEqual(r.code, 1, r.stdout + r.stderr);
        assert.deepStrictEqual(r.lines, [
            'FAIL form-inspection.wp-minimum.empty data.total_forms: expected 0, got 1',
            'FAIL form-inspection.wp-latest.empty storage_not_ready (db_version 6, expected 6, touch_events_ready false)',
        ]);
    });
});

test('runner dry run: a missing result file, a failed boot and a lab error exit 2 (2 wins over 1); unsupported cases are listed, not booted', () => {
    withRunnerSandbox((s) => {
        s.canned('form-inspection.wp-minimum.empty', resultText({ id: 'form-inspection.wp-minimum.empty', envelope: { ...clone(FORM_OK), status: 'critical' } }));
        s.canned('status.wp-minimum.empty', resultText({ id: 'status.wp-minimum.empty', labError: 'services_missing' }));
        const r = s.run(['form-inspection', 'status', 'conversions'], { env: { CT_STUB_FAIL_BOOT: 'status.wp-latest.empty' }, script: s.mirrorWithUnsupported() });
        assert.strictEqual(r.code, 2, r.stdout + r.stderr);
        const byCase = new Map(r.lines.map((l) => [l.split(' ')[1], l]));
        assert.strictEqual(byCase.get('form-inspection.wp-minimum.empty'), 'FAIL form-inspection.wp-minimum.empty status: expected ok, got "critical"');
        assert.strictEqual(byCase.get('form-inspection.wp-latest.empty'), 'ENV form-inspection.wp-latest.empty result file missing');
        assert.strictEqual(byCase.get('status.wp-minimum.empty'), 'ENV status.wp-minimum.empty lab.error services_missing');
        assert.ok(byCase.get('status.wp-latest.empty').startsWith('ENV status.wp-latest.empty the Playground CLI failed'), byCase.get('status.wp-latest.empty'));
        assert.strictEqual(byCase.get(UNSUPPORTED_ID), `UNSUPPORTED ${UNSUPPORTED_ID} ${UNSUPPORTED_REASON}`);
        const expected = ['form-inspection', 'status', 'conversions'].flatMap((id) => scenario(id).cases.map((k) => k.id));
        assert.deepStrictEqual([...byCase.keys()].sort(), expected.sort(), 'every case has exactly one line');
        assert.ok(!fs.readFileSync(s.log, 'utf8').includes(`/${UNSUPPORTED_ID}:/lab`), 'an unsupported case was booted');
        assert.ok(fs.readFileSync(s.log, 'utf8').includes('/conversions.wp-latest.baseline:/lab'), 'the supported cases of the scenario were booted');
    });
});

test('runner dry run: an unknown scenario id, a bad CLI version and an out directory inside the repository exit 2 before any boot', () => {
    withRunnerSandbox((s) => {
        assert.strictEqual(s.run(['no-such-scenario']).code, 2);
        assert.strictEqual(s.run(['status'], { env: { CT_LAB_CLI_VERSION: '3' } }).code, 2);
        assert.strictEqual(s.run(['status'], { out: path.join(REAL_ROOT, 'tools') }).code, 2);
        assert.ok(!fs.existsSync(s.log), 'the CLI was called');
    });
});

test('runner dry run: an out directory that reaches the repository through a symbolic link is refused and nothing is created in the repository', () => {
    withRunnerSandbox((s) => {
        const name = `ct-lab-gate-out-${process.pid}`;
        const inRepo = path.join(REAL_ROOT, name);
        try {
            fs.symlinkSync(REAL_ROOT, path.join(s.tmp, 'repo-link'));
            const viaLink = s.run(['form-inspection'], { out: path.join(s.tmp, 'repo-link', name) });
            assert.strictEqual(viaLink.code, 2, viaLink.stdout + viaLink.stderr);
            assert.ok(!fs.existsSync(inRepo), `${name} was created in the repository`);

            // The runner itself reached through a link: the repository's physical path is still refused.
            const viaLinkedRunner = s.run(['form-inspection'], { out: inRepo, script: path.join(s.tmp, 'repo-link', 'tools', 'qa', 'playground', 'run.sh') });
            assert.strictEqual(viaLinkedRunner.code, 2, viaLinkedRunner.stdout + viaLinkedRunner.stderr);
            assert.ok(!fs.existsSync(inRepo), `${name} was created in the repository`);
            assert.ok(!fs.existsSync(s.log), 'the CLI was called');
        } finally {
            fs.rmSync(inRepo, { recursive: true, force: true });
        }
    });
});

test('runner dry run: --evidence reports only the cases of the run just made, not older results in a reused out directory', () => {
    withRunnerSandbox((s) => {
        s.canned('form-inspection.wp-minimum.empty', formOk('form-inspection.wp-minimum.empty'));
        s.canned('form-inspection.wp-latest.empty', formOk('form-inspection.wp-latest.empty'));
        const first = path.join(s.tmp, 'first.md');
        assert.strictEqual(s.run(['--evidence', first, 'form-inspection']).code, 0);
        assert.ok(fs.readFileSync(first, 'utf8').includes('| form-inspection.wp-latest.empty | PASS |'));

        const second = path.join(s.tmp, 'second.md');
        s.run(['--evidence', second, 'status']);
        const md = fs.readFileSync(second, 'utf8');
        assert.ok(!md.includes('| form-inspection.wp-latest.empty | PASS |'), 'a result of an earlier run is reported as this run');
        assert.ok(md.includes('| form-inspection.wp-latest.empty | NOT RUN |'), md);
        assert.ok(md.includes('0 pass'), md);
    });
});

/* 7. Scenario content behind FR-016 ------------------------------------------------------------------ */

function caseById(id) {
    for (const s of committed.scenarios.values()) {
        const k = s.cases.find((c) => c.id === id);
        if (k) return k;
    }
    assert.fail(`missing case ${id}`);
    return null;
}
const dataAssertion = (k, pathName, kind) => (k.expect.data || []).find((d) => d.path === pathName && Object.prototype.hasOwnProperty.call(d, kind));
function assertData(id, pathName, kind, value) {
    const hit = dataAssertion(caseById(id), pathName, kind);
    assert.ok(hit, `${id}: no ${kind} assertion on data.${pathName}`);
    if (value !== undefined) assert.deepStrictEqual(hit[kind], value, `${id}: data.${pathName}`);
}
const findings = (id, list) => ((caseById(id).expect.findings || {})[list] || []);

test('FR-016: integration states on woocommerce and forms-cf7 (detected_not_runtime_tested with empty, runtime_observed with baseline)', () => {
    for (const [bp, index, key] of [['forms-cf7', 0, 'contact-form-7'], ['woocommerce', 13, 'woocommerce']]) {
        assertData(`integrations.${bp}.empty`, `items.${index}.key`, 'equals', key);
        assertData(`integrations.${bp}.empty`, `items.${index}.state`, 'equals', 'detected_not_runtime_tested');
        assert.ok(findings(`integrations.${bp}.empty`, 'present').includes('integrations.detected_not_runtime_tested'));
        assertData(`integrations.${bp}.baseline`, `items.${index}.key`, 'equals', key);
        assertData(`integrations.${bp}.baseline`, `items.${index}.state`, 'equals', 'runtime_observed');
        assert.strictEqual(caseById(`integrations.${bp}.baseline`).fixture, 'baseline');
    }
});

test('FR-016: consent plugin, optimizer and wp-minimum compatibility, form inspection without a builder', () => {
    assert.ok(findings('consent-check.consent-plugin.default', 'present').includes('consent.disabled_with_cmp_detected'));
    assertData('consent-check.consent-plugin.default', 'detected_cmps.0.key', 'equals', 'complianz');
    assert.ok(findings('compatibility.optimizer.empty', 'present').includes('compat.caching_detected'));
    assert.ok(findings('compatibility.wp-minimum.empty', 'present').includes('compat.abilities_api_unavailable'));
    assertData('compatibility.wp-minimum.empty', 'abilities_api.available', 'equals', false);
    for (const id of ['form-inspection.wp-minimum.empty', 'form-inspection.wp-latest.empty']) {
        assert.ok(['wp-minimum', 'wp-latest'].includes(caseById(id).blueprint));
        assertData(id, 'total_forms', 'equals', 0);
    }
});

test('FR-016: attribution summary totals, by_status, group order, revenue, campaign confinement and the days clamp', () => {
    const id = 'attribution-summary.wp-latest.baseline';
    assertData(id, 'totals.conversions', 'equals', 5);
    for (const status of ['attributed', 'partial', 'unattributed']) assertData(id, `totals.by_status.${status}`, 'equals');
    assertData(id, 'groups.0.source', 'equals', 'google');
    assertData(id, 'totals.revenue.0.amount', 'equals', 49.99);
    const campaign = caseById('attribution-summary.wp-latest.campaign');
    assert.strictEqual(campaign.input.group_by, 'campaign');
    assert.deepStrictEqual(campaign.expect.confined.map((c) => c.under), ['groups']);
    const clamp = caseById('attribution-summary.wp-latest.clamp');
    assert.strictEqual(clamp.input.days, 365);
    assert.ok(clamp.expect.warnings.present.includes('input.clamped'));
    assertData(clamp.id, 'window.days', 'equals', 90);
});

test('FR-016: doctor sections, endpoint_missing once, endpoint markers absent; conversions clamp and redaction', () => {
    const empty = caseById('doctor.wp-latest.empty');
    assert.strictEqual(empty.fixture, 'empty');
    assertData(empty.id, 'sections', 'length', 7);
    for (let i = 0; i < 7; i += 1) assertData(empty.id, `sections.${i}.id`, 'equals');
    assert.strictEqual(caseById('doctor.wp-latest.no-endpoint').fixture, 'delivery-no-endpoint');
    for (const id of ['doctor.wp-latest.marker-endpoint', 'delivery-health.wp-latest.marker-endpoint']) {
        const k = caseById(id);
        assert.strictEqual(k.fixture, 'delivery-marker-endpoint');
        for (const marker of ['ct-lab-marker-path', 'ct-lab-marker-secret']) assert.ok(k.expect.must_not_contain.includes(marker), `${id}: ${marker}`);
    }
    const clamp = caseById('conversions.wp-latest.clamp');
    assert.ok(clamp.expect.warnings.present.includes('input.clamped'));
    assertData(clamp.id, 'per_page', 'equals', 100);
    for (const marker of ['ct-lab-marker-session', 'ct-lab-marker-hashed-email']) assert.ok(caseById('conversions.wp-latest.baseline').expect.must_not_contain.includes(marker));
});

test('FR-016: tracking health with empty, baseline and on woocommerce; list-conversions with schema6-write-path (rows, interaction and origin unknown)', () => {
    const fixtures = ['tracking-health.wp-minimum.empty', 'tracking-health.wp-latest.baseline', 'tracking-health.woocommerce.empty'].map((id) => caseById(id).fixture);
    assert.deepStrictEqual(fixtures, ['empty', 'baseline', 'empty']);
    const k = caseById('conversions.wp-latest.schema6-write-path');
    assert.strictEqual(k.fixture, 'schema6-write-path');
    assert.ok(dataAssertion(k, 'rows', 'length').length > 0);
    assertData(k.id, 'rows.0.interaction.type', 'equals', 'unknown');
    assertData(k.id, 'rows.0.origin.type', 'equals', 'unknown');
});

/* Summary ------------------------------------------------------------------------------------------- */

if (failures.length) {
    console.error(`playground lab gate: ${failures.length} failed, ${passed} passed`);
    failures.forEach((f) => console.error(`  FAIL ${f}`));
    process.exit(1);
}
console.log(`playground lab gate: ${passed} passed`);
