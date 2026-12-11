#!/usr/bin/env node
/**
 * ClickTrail Playground compatibility lab: shared module for the runner (run.sh) and the offline gate
 * (tools/qa/playground-lab.test.js). Spec: specs/047-playground-compatibility-lab/.
 *
 * Loads blueprints and scenario files, validates them against the committed operation catalog
 * (docs/reference/agent-operations/*.json), compares a result file with a case's expectations and
 * renders an EVIDENCE file. Node built-ins only (fs, path); no network, no child processes. Result
 * files are data: they are parsed with JSON.parse and compared, never evaluated or passed to a shell.
 *
 * CLI (used by run.sh):
 *   node lab.js validate                 problems, one per line; exit 1 when any
 *   node lab.js cases [scenario-id ...]  id<TAB>blueprint<TAB>support per case; exit 2 on unknown id
 *   node lab.js case <case-id>           the scenario.json the fixture reads
 *   node lab.js reason <case-id>         unsupported_reason of a case, one line
 *   node lab.js check <case-id> <file>   PASS | FAIL <detail> | ENV <detail>; exit 0 | 1 | 2
 *   node lab.js evidence <out-dir> [--ran <file>] [--commit <sha>] [--dirty <n>] [--cli <version>] [--date <yyyy-mm-dd>]
 */
'use strict';

const fs = require('fs');
const path = require('path');

const LAB_DIR = __dirname;
const REPO_ROOT = path.join(__dirname, '..', '..', '..');

const LAB_ENTRY = "<?php require '/wordpress/wp-load.php'; ct_lab_run();";
const BLUEPRINT_SCHEMA = 'https://playground.wordpress.net/blueprint-schema.json';
const CLICKTRAIL_PLUGIN_PATH = 'click-trail-handler/clicutcl.php';
const STEP_TYPES = ['installPlugin', 'activatePlugin', 'defineWpConfigConsts', 'runPHP'];
const PLUGIN_URL = /^https:\/\/downloads\.wordpress\.org\/plugin\/[a-z0-9-]+\.\d+(\.\d+){1,3}\.zip$/;
const PHP_PIN = /^\d+\.\d+$/;
const WP_PIN = /^\d+\.\d+(\.\d+)?$/;
const NAME = /^[a-z0-9][a-z0-9-]{0,39}$/;
const CASE_ID = /^[a-z0-9][a-z0-9.-]{0,79}$/;
const CODE = /^[a-z0-9_]+(\.[a-z0-9_]+)+$/;
const ERROR_CODE = /^clicktrail_[a-z_]+$/;
const SEGMENT = /^[A-Za-z0-9_]{1,64}$/;
const FORBIDDEN_SEGMENTS = ['__proto__', 'constructor', 'prototype'];
const ACTORS = ['administrator', 'anonymous'];
const SUPPORT = ['supported', 'unsupported'];
const STATUSES = ['ok', 'attention', 'critical'];
const BASES = ['runtime', 'configuration', 'inference'];
const TYPES = ['string', 'int', 'float', 'bool', 'null', 'array', 'object'];
const VERSION = /^\d+\.\d+\.\d+$/;
// The fixture's declared list; the PHPUnit test asserts this expression reads the same list as the constant.
const FIXTURES_LINE = /const\s+CT_LAB_FIXTURES\s*=\s*array\(([^)]*)\);/;
const CLI_DEFAULT = /CT_LAB_CLI_VERSION:-([^}"\s]+)\}/;

const own = (object, key) => Object.prototype.hasOwnProperty.call(object, key);
const isObject = (value) => value !== null && typeof value === 'object' && !Array.isArray(value);
const isStringArray = (value) => Array.isArray(value) && value.every((item) => typeof item === 'string');

/* ------------------------------------------------------------------------------------------------ */
/* Loading                                                                                           */
/* ------------------------------------------------------------------------------------------------ */

/**
 * Operation catalog from docs/reference/agent-operations/*.json.
 * @returns {{ operations: Map<string, {schema: string, readonly: boolean, inputKeys: string[], provider: string}>, reserved: Set<string> }}
 */
function loadCatalog(repoRoot = REPO_ROOT) {
    const dir = path.join(repoRoot, 'docs', 'reference', 'agent-operations');
    if (!fs.existsSync(path.join(dir, 'core.json'))) {
        throw new Error(`docs/reference/agent-operations/core.json is missing: the lab needs the operation catalog of spec 040 (looked in ${dir})`);
    }
    const operations = new Map();
    const reserved = new Set();
    for (const file of fs.readdirSync(dir).filter((f) => f.endsWith('.json')).sort()) {
        const json = JSON.parse(fs.readFileSync(path.join(dir, file), 'utf8'));
        const provider = typeof json.provider === 'string' ? json.provider : file.replace(/\.json$/, '');
        for (const op of Array.isArray(json.operations) ? json.operations : []) {
            if (!isObject(op) || typeof op.id !== 'string' || operations.has(op.id)) continue;
            const props = isObject(op.input_schema) && isObject(op.input_schema.properties) ? op.input_schema.properties : {};
            operations.set(op.id, {
                schema: typeof op.schema === 'string' ? op.schema : '',
                readonly: op.readonly === true,
                inputKeys: Object.keys(props),
                provider,
            });
        }
        for (const item of Array.isArray(json.reserved) ? json.reserved : []) {
            if (isObject(item) && typeof item.id === 'string') reserved.add(item.id);
        }
    }
    for (const id of operations.keys()) reserved.delete(id);
    return { operations, reserved };
}

function readJson(file) {
    try {
        return { json: JSON.parse(fs.readFileSync(file, 'utf8')) };
    } catch (e) {
        return { error: e.message };
    }
}

/** Fixture names declared by the mu-plugin's CT_LAB_FIXTURES line. */
function parseFixtureNames(phpText) {
    const match = FIXTURES_LINE.exec(phpText);
    if (!match) return [];
    return match[1].split(',').map((s) => s.trim()).filter(Boolean).map((s) => s.replace(/^'(.*)'$/, '$1'));
}

/** Default Playground CLI version of run.sh, or '' when none is found. */
function parseCliVersion(runnerText) {
    const match = CLI_DEFAULT.exec(runnerText);
    return match ? match[1] : '';
}

/**
 * The committed lab.
 * @returns {{ blueprints: Map<string, any>, scenarios: Map<string, any>, fixtures: string[], cliVersion: string, runner: string, loadErrors: string[] }}
 */
function loadLab(labDir = LAB_DIR) {
    const blueprints = new Map();
    const scenarios = new Map();
    const loadErrors = [];
    for (const [kind, map] of [['blueprints', blueprints], ['scenarios', scenarios]]) {
        const dir = path.join(labDir, kind);
        const files = fs.existsSync(dir) ? fs.readdirSync(dir).filter((f) => f.endsWith('.json')).sort() : [];
        for (const file of files) {
            const loaded = readJson(path.join(dir, file));
            if (loaded.error) {
                loadErrors.push(`${kind}/${file}: $: not valid JSON (${loaded.error})`);
                continue;
            }
            map.set(file.replace(/\.json$/, ''), loaded.json);
        }
    }
    const fixtureFile = path.join(labDir, 'mu', 'ct-lab-fixtures.php');
    const fixtures = fs.existsSync(fixtureFile) ? parseFixtureNames(fs.readFileSync(fixtureFile, 'utf8')) : [];
    const runnerFile = path.join(labDir, 'run.sh');
    const runner = fs.existsSync(runnerFile) ? fs.readFileSync(runnerFile, 'utf8') : '';
    return { blueprints, scenarios, fixtures, cliVersion: parseCliVersion(runner), runner, loadErrors };
}

/* ------------------------------------------------------------------------------------------------ */
/* Validation                                                                                        */
/* ------------------------------------------------------------------------------------------------ */

function unknownKeys(problems, where, object, allowed) {
    for (const key of Object.keys(object)) {
        if (!allowed.includes(key)) problems.push(`${where}.${key}: unknown key`);
    }
}

/**
 * Problems of one blueprint (spec FR-002 to FR-004). Empty array = valid.
 * @param {string} name file name without .json
 * @param {any} json parsed blueprint
 * @returns {string[]}
 */
function validateBlueprint(name, json) {
    const file = `blueprints/${name}.json`;
    const p = [];
    if (!NAME.test(name)) p.push(`${file}: $: file name must match ${NAME}`);
    if (!isObject(json)) return p.concat(`${file}: $: must be an object`);
    unknownKeys(p, `${file}: $`, json, ['$schema', 'meta', 'preferredVersions', 'steps']);
    if (json.$schema !== BLUEPRINT_SCHEMA) p.push(`${file}: $.$schema: must be ${BLUEPRINT_SCHEMA}`);
    if (!isObject(json.meta) || typeof json.meta.title !== 'string' || json.meta.title === '') {
        p.push(`${file}: $.meta.title: must be a non-empty string`);
    } else {
        unknownKeys(p, `${file}: $.meta`, json.meta, ['title']);
    }

    const pv = json.preferredVersions;
    if (!isObject(pv)) {
        p.push(`${file}: $.preferredVersions: must be an object with php and wp`);
    } else {
        unknownKeys(p, `${file}: $.preferredVersions`, pv, ['php', 'wp']);
        if (typeof pv.php !== 'string' || !PHP_PIN.test(pv.php)) p.push(`${file}: $.preferredVersions.php: must be pinned to major.minor, got ${JSON.stringify(pv.php)}`);
        if (typeof pv.wp !== 'string' || !WP_PIN.test(pv.wp)) p.push(`${file}: $.preferredVersions.wp: must be pinned to major.minor or major.minor.patch, got ${JSON.stringify(pv.wp)}`);
    }

    if (!Array.isArray(json.steps) || json.steps.length === 0) return p.concat(`${file}: $.steps: must be a non-empty array`);
    let activations = 0;
    let defines = 0;
    let runs = 0;
    json.steps.forEach((step, i) => {
        const at = `${file}: $.steps[${i}]`;
        if (!isObject(step)) {
            p.push(`${at}: must be an object`);
            return;
        }
        if (!STEP_TYPES.includes(step.step)) {
            p.push(`${at}.step: ${JSON.stringify(step.step)} is not an allowed step (${STEP_TYPES.join(', ')})`);
            return;
        }
        if (step.step === 'installPlugin') {
            unknownKeys(p, at, step, ['step', 'pluginData', 'options']);
            const data = step.pluginData;
            if (!isObject(data) || Object.keys(data).sort().join(',') !== 'resource,url' || data.resource !== 'url') {
                p.push(`${at}.pluginData: must be exactly { resource: "url", url } (a plugin by slug is not pinned)`);
            } else if (typeof data.url !== 'string' || !PLUGIN_URL.test(data.url)) {
                p.push(`${at}.pluginData.url: must be a pinned https://downloads.wordpress.org/plugin/<slug>.<version>.zip, got ${JSON.stringify(data.url)}`);
            } else if (/^https:\/\/downloads\.wordpress\.org\/plugin\/click-trail-handler\./.test(data.url)) {
                p.push(`${at}.pluginData.url: ClickTrail is mounted from the working copy, never installed`);
            }
            if (own(step, 'options') && (!isObject(step.options) || Object.keys(step.options).join(',') !== 'activate' || typeof step.options.activate !== 'boolean')) {
                p.push(`${at}.options: must be exactly { activate: <bool> }`);
            }
        } else if (step.step === 'activatePlugin') {
            unknownKeys(p, at, step, ['step', 'pluginPath']);
            activations += 1;
            if (step.pluginPath !== CLICKTRAIL_PLUGIN_PATH) p.push(`${at}.pluginPath: must be ${CLICKTRAIL_PLUGIN_PATH} (third-party plugins are activated by installPlugin)`);
        } else if (step.step === 'defineWpConfigConsts') {
            unknownKeys(p, at, step, ['step', 'consts']);
            defines += 1;
            if (!isObject(step.consts) || Object.keys(step.consts).join(',') !== 'CT_LAB' || step.consts.CT_LAB !== true) {
                p.push(`${at}.consts: must be exactly { "CT_LAB": true }`);
            }
        } else if (step.step === 'runPHP') {
            unknownKeys(p, at, step, ['step', 'code']);
            runs += 1;
            if (step.code !== LAB_ENTRY) p.push(`${at}.code: must be exactly the lab entry line ${JSON.stringify(LAB_ENTRY)}`);
            if (i !== json.steps.length - 1) p.push(`${at}: runPHP must be the last step`);
        }
    });
    if (activations !== 1) p.push(`${file}: $.steps: exactly one activatePlugin step for ClickTrail is required, found ${activations}`);
    if (defines !== 1) p.push(`${file}: $.steps: exactly one defineWpConfigConsts step is required, found ${defines}`);
    if (runs !== 1) p.push(`${file}: $.steps: exactly one runPHP step is required, found ${runs}`);
    return p;
}

function validatePath(p, at, value) {
    if (typeof value !== 'string' || value === '') {
        p.push(`${at}: must be a non-empty dot path under data`);
        return;
    }
    for (const segment of value.split('.')) {
        if (FORBIDDEN_SEGMENTS.includes(segment)) {
            p.push(`${at}: segment ${JSON.stringify(segment)} is not allowed`);
        } else if (!SEGMENT.test(segment)) {
            p.push(`${at}: segment ${JSON.stringify(segment)} must match ${SEGMENT}`);
        }
    }
}

function validateCodeLists(p, at, object, extraKeys = []) {
    if (!isObject(object)) {
        p.push(`${at}: must be an object`);
        return { present: [], absent: [] };
    }
    unknownKeys(p, at, object, ['present', 'absent', ...extraKeys]);
    const lists = {};
    for (const key of ['present', 'absent']) {
        const list = own(object, key) ? object[key] : [];
        if (!isStringArray(list)) {
            p.push(`${at}.${key}: must be an array of codes`);
            lists[key] = [];
            continue;
        }
        list.forEach((code, i) => {
            if (!CODE.test(code)) p.push(`${at}.${key}[${i}]: ${JSON.stringify(code)} is not a finding or warning code`);
        });
        lists[key] = list;
    }
    for (const code of lists.present) {
        if (lists.absent.includes(code)) p.push(`${at}: ${code} is both present and absent`);
    }
    return lists;
}

function validateExpect(p, at, expect, op) {
    if (!isObject(expect)) {
        p.push(`${at}: must be an object`);
        return;
    }
    unknownKeys(p, at, expect, ['error', 'schema', 'status', 'truncated', 'findings', 'warnings', 'evidence', 'data', 'must_not_contain', 'confined']);
    if (!own(expect, 'error')) {
        p.push(`${at}.error: required (null or an error code)`);
    } else if (expect.error !== null && (typeof expect.error !== 'string' || !ERROR_CODE.test(expect.error))) {
        p.push(`${at}.error: must be null or match ${ERROR_CODE}`);
    }

    if (typeof expect.error === 'string') {
        for (const key of ['schema', 'status', 'truncated', 'findings', 'warnings', 'evidence', 'data', 'confined']) {
            if (own(expect, key)) p.push(`${at}.${key}: must be absent when expect.error is set`);
        }
    } else {
        if (typeof expect.schema !== 'string') {
            p.push(`${at}.schema: required`);
        } else if (op && expect.schema !== op.schema) {
            p.push(`${at}.schema: ${JSON.stringify(expect.schema)} differs from the catalog schema ${JSON.stringify(op.schema)}`);
        }
        if (!isStringArray(expect.status) || expect.status.length === 0 || !expect.status.every((s) => STATUSES.includes(s))) {
            p.push(`${at}.status: must be a non-empty subset of ${STATUSES.join(', ')}`);
        }
    }
    if (own(expect, 'truncated') && typeof expect.truncated !== 'boolean') p.push(`${at}.truncated: must be a boolean`);

    if (own(expect, 'findings')) {
        const f = expect.findings;
        const lists = validateCodeLists(p, `${at}.findings`, f, ['count']);
        if (isObject(f) && own(f, 'count')) {
            if (!isObject(f.count)) {
                p.push(`${at}.findings.count: must be an object of code to integer`);
            } else {
                const codes = Object.keys(f.count);
                if (codes.length > 5) p.push(`${at}.findings.count: at most 5 codes`);
                for (const code of codes) {
                    const n = f.count[code];
                    if (!CODE.test(code)) p.push(`${at}.findings.count.${code}: not a finding code`);
                    if (!Number.isInteger(n) || n < 0 || n > 100) p.push(`${at}.findings.count.${code}: must be an integer 0 to 100`);
                    if (n === 0 && lists.present.includes(code)) p.push(`${at}.findings.count.${code}: count 0 contradicts findings.present`);
                    if (Number.isInteger(n) && n > 0 && lists.absent.includes(code)) p.push(`${at}.findings.count.${code}: count ${n} contradicts findings.absent`);
                }
            }
        }
    }
    if (own(expect, 'warnings')) validateCodeLists(p, `${at}.warnings`, expect.warnings);

    if (own(expect, 'evidence')) {
        const e = expect.evidence;
        if (!isObject(e)) {
            p.push(`${at}.evidence: must be an object`);
        } else {
            unknownKeys(p, `${at}.evidence`, e, ['include', 'exclude']);
            const inc = own(e, 'include') ? e.include : [];
            const exc = own(e, 'exclude') ? e.exclude : [];
            for (const [key, list] of [['include', inc], ['exclude', exc]]) {
                if (!isStringArray(list) || !list.every((b) => BASES.includes(b))) p.push(`${at}.evidence.${key}: must be a subset of ${BASES.join(', ')}`);
            }
            if (isStringArray(inc) && isStringArray(exc) && inc.some((b) => exc.includes(b))) p.push(`${at}.evidence: include and exclude overlap`);
        }
    }

    if (own(expect, 'data')) {
        if (!Array.isArray(expect.data)) {
            p.push(`${at}.data: must be an array`);
        } else {
            if (expect.data.length > 20) p.push(`${at}.data: at most 20 assertions`);
            expect.data.forEach((item, i) => {
                const where = `${at}.data[${i}]`;
                if (!isObject(item)) {
                    p.push(`${where}: must be an object`);
                    return;
                }
                unknownKeys(p, where, item, ['path', 'equals', 'type', 'min', 'max', 'length']);
                validatePath(p, `${where}.path`, item.path);
                const kinds = ['equals', 'type', 'min', 'max', 'length'].filter((k) => own(item, k));
                if (kinds.length !== 1) {
                    p.push(`${where}: exactly one of equals, type, min, max, length is required`);
                    return;
                }
                const v = item[kinds[0]];
                if (kinds[0] === 'equals' && v !== null && !['string', 'number', 'boolean'].includes(typeof v)) p.push(`${where}.equals: must be a scalar or null`);
                if (kinds[0] === 'type' && !TYPES.includes(v)) p.push(`${where}.type: must be one of ${TYPES.join(', ')}`);
                if ((kinds[0] === 'min' || kinds[0] === 'max') && (typeof v !== 'number' || !Number.isFinite(v))) p.push(`${where}.${kinds[0]}: must be a number`);
                if (kinds[0] === 'length' && (!Number.isInteger(v) || v < 0)) p.push(`${where}.length: must be a non-negative integer`);
            });
        }
    }

    if (own(expect, 'must_not_contain')) {
        if (!isStringArray(expect.must_not_contain)) {
            p.push(`${at}.must_not_contain: must be an array of strings`);
        } else {
            expect.must_not_contain.forEach((s, i) => {
                if (s.length < 8) p.push(`${at}.must_not_contain[${i}]: at least 8 characters`);
            });
        }
    }

    if (own(expect, 'confined')) {
        if (!Array.isArray(expect.confined)) {
            p.push(`${at}.confined: must be an array`);
        } else {
            if (expect.confined.length > 3) p.push(`${at}.confined: at most 3 entries`);
            expect.confined.forEach((item, i) => {
                const where = `${at}.confined[${i}]`;
                if (!isObject(item)) {
                    p.push(`${where}: must be an object`);
                    return;
                }
                unknownKeys(p, where, item, ['text', 'under']);
                if (typeof item.text !== 'string' || item.text.length < 8 || /["\\]/.test(item.text)) {
                    p.push(`${where}.text: at least 8 characters, without " or \\`);
                }
                validatePath(p, `${where}.under`, item.under);
            });
        }
    }
}

/**
 * Problems of one scenario file (spec FR-013 to FR-017). Empty array = valid.
 * @param {string} name file name without .json
 * @param {any} json parsed scenario file
 * @param {{ catalog: ReturnType<typeof loadCatalog>, blueprints: Set<string>|string[], fixtures: string[] }} ctx
 * @returns {string[]}
 */
function validateScenario(name, json, ctx) {
    const file = `scenarios/${name}.json`;
    const p = [];
    const blueprints = new Set(ctx.blueprints);
    if (!isObject(json)) return [`${file}: $: must be an object`];
    unknownKeys(p, `${file}: $`, json, ['contract', 'id', 'operation', 'cases']);
    if (json.contract !== 1) p.push(`${file}: $.contract: must be 1`);
    if (json.id !== name) p.push(`${file}: $.id: must equal the file name ${JSON.stringify(name)}`);

    let op = null;
    let reserved = false;
    if (typeof json.operation !== 'string') {
        p.push(`${file}: $.operation: required`);
    } else if (ctx.catalog.operations.has(json.operation)) {
        op = ctx.catalog.operations.get(json.operation);
        if (!op.readonly) p.push(`${file}: $.operation: ${json.operation} is not readonly`);
    } else if (ctx.catalog.reserved.has(json.operation)) {
        reserved = true;
    } else {
        p.push(`${file}: $.operation: unknown operation ${JSON.stringify(json.operation)}`);
    }

    if (!Array.isArray(json.cases) || json.cases.length === 0) return p.concat(`${file}: $.cases: must be a non-empty array`);
    json.cases.forEach((kase, i) => {
        const at = `${file}: $.cases[${i}]`;
        if (!isObject(kase)) {
            p.push(`${at}: must be an object`);
            return;
        }
        unknownKeys(p, at, kase, ['id', 'blueprint', 'fixture', 'actor', 'input', 'support', 'unsupported_reason', 'expect']);
        if (typeof kase.id !== 'string' || !CASE_ID.test(kase.id)) {
            p.push(`${at}.id: must match ${CASE_ID}`);
        } else if (!kase.id.startsWith(`${name}.`)) {
            p.push(`${at}.id: ${kase.id} must start with ${JSON.stringify(`${name}.`)}`);
        }
        if (!blueprints.has(kase.blueprint)) p.push(`${at}.blueprint: no blueprint named ${JSON.stringify(kase.blueprint)}`);
        if (!ctx.fixtures.includes(kase.fixture)) p.push(`${at}.fixture: no fixture named ${JSON.stringify(kase.fixture)} in CT_LAB_FIXTURES`);
        if (!ACTORS.includes(kase.actor)) p.push(`${at}.actor: must be one of ${ACTORS.join(', ')}`);
        if (!isObject(kase.input)) {
            p.push(`${at}.input: must be a JSON object`);
        } else if (op) {
            for (const key of Object.keys(kase.input)) {
                if (!op.inputKeys.includes(key)) p.push(`${at}.input.${key}: not an input of ${json.operation}`);
            }
        }
        if (!SUPPORT.includes(kase.support)) p.push(`${at}.support: must be supported or unsupported`);
        const reason = kase.unsupported_reason;
        if (typeof reason !== 'string' || reason.length > 300 || /[\u0000-\u001f\u007f]/.test(reason)) {
            p.push(`${at}.unsupported_reason: must be a single-line string of at most 300 characters`);
        } else if (kase.support === 'unsupported' && reason.trim() === '') {
            p.push(`${at}.unsupported_reason: required when support is unsupported`);
        } else if (kase.support === 'supported' && reason !== '') {
            p.push(`${at}.unsupported_reason: must be empty when support is supported`);
        }
        if (reserved && kase.support !== 'unsupported') {
            p.push(`${at}.support: ${json.operation} is a reserved operation that no provider supplies; only an unsupported case may name it`);
        }
        validateExpect(p, `${at}.expect`, kase.expect, op);
    });
    return p;
}

/**
 * Every problem of the lab: each file plus the cross-file rules (unique case ids, every blueprint used,
 * one scenario file per readonly core operation with a supported case on wp-minimum and wp-latest,
 * runner pin).
 */
function validateLab(lab, catalog) {
    const problems = [...(lab.loadErrors || [])];
    for (const [name, json] of lab.blueprints) problems.push(...validateBlueprint(name, json));
    if (lab.fixtures.length === 0) problems.push('mu/ct-lab-fixtures.php: CT_LAB_FIXTURES: no fixture list found');
    const ctx = { catalog, blueprints: [...lab.blueprints.keys()], fixtures: lab.fixtures };
    const ids = new Map();
    const used = new Set();
    const byOperation = new Map();
    for (const [name, json] of lab.scenarios) {
        problems.push(...validateScenario(name, json, ctx));
        if (!isObject(json) || !Array.isArray(json.cases)) continue;
        if (typeof json.operation === 'string') {
            if (!byOperation.has(json.operation)) byOperation.set(json.operation, []);
            byOperation.get(json.operation).push({ name, json });
        }
        json.cases.forEach((kase, i) => {
            if (!isObject(kase)) return;
            if (typeof kase.blueprint === 'string') used.add(kase.blueprint);
            if (typeof kase.id !== 'string') return;
            if (ids.has(kase.id)) problems.push(`scenarios/${name}.json: $.cases[${i}].id: duplicate case id ${kase.id} (also in ${ids.get(kase.id)})`);
            else ids.set(kase.id, `scenarios/${name}.json`);
        });
    }
    for (const name of lab.blueprints.keys()) {
        if (!used.has(name)) problems.push(`blueprints/${name}.json: $: used by no case`);
    }
    for (const [id, op] of catalog.operations) {
        if (op.provider !== 'core' || !op.readonly) continue;
        const files = byOperation.get(id) || [];
        if (files.length !== 1) {
            problems.push(`scenarios: $: readonly core operation ${id} must be the operation of exactly one scenario file, found ${files.length}`);
            continue;
        }
        for (const blueprint of ['wp-minimum', 'wp-latest']) {
            const covered = files[0].json.cases.some((k) => isObject(k) && k.blueprint === blueprint && k.support === 'supported');
            if (!covered) problems.push(`scenarios/${files[0].name}.json: $.cases: ${id} needs a supported case on ${blueprint}`);
        }
    }
    if (!VERSION.test(lab.cliVersion)) problems.push(`run.sh: CT_LAB_CLI_VERSION: default must be an exact version, got ${JSON.stringify(lab.cliVersion)}`);
    return problems;
}

/* ------------------------------------------------------------------------------------------------ */
/* Result comparison                                                                                 */
/* ------------------------------------------------------------------------------------------------ */

/** Value at a dot path, own properties only; { found: false } when any segment is missing. */
function walk(root, dotPath) {
    let node = root;
    for (const segment of dotPath.split('.')) {
        if (FORBIDDEN_SEGMENTS.includes(segment)) return { found: false };
        if (Array.isArray(node)) {
            if (!/^\d+$/.test(segment) || Number(segment) >= node.length) return { found: false };
            node = node[Number(segment)];
        } else if (isObject(node) && own(node, segment)) {
            node = node[segment];
        } else {
            return { found: false };
        }
    }
    return { found: true, value: node };
}

function typeOf(value) {
    if (value === null) return 'null';
    if (Array.isArray(value)) return 'array';
    if (typeof value === 'boolean') return 'bool';
    if (typeof value === 'string') return 'string';
    if (typeof value === 'number') return Number.isInteger(value) ? 'int' : 'float';
    return 'object';
}

const asNumber = (value) => (typeof value === 'number' ? value : (typeof value === 'string' && value.trim() !== '' && Number.isFinite(Number(value)) ? Number(value) : null));

function equalsValue(expected, actual) {
    if (typeof expected === 'number') {
        const n = asNumber(actual);
        return n !== null && n === expected;
    }
    return expected === actual;
}

/** Strings found in keys and string values of a parsed value; `skip` is a node not to enter. */
function collectText(node, skip, out = []) {
    if (node === skip) return out;
    if (typeof node === 'string') {
        out.push(node);
    } else if (Array.isArray(node)) {
        node.forEach((item) => collectText(item, skip, out));
    } else if (isObject(node)) {
        for (const key of Object.keys(node)) {
            out.push(key);
            collectText(node[key], skip, out);
        }
    }
    return out;
}

/** String values (not keys) of a parsed value. */
function stringValues(node, out = []) {
    if (typeof node === 'string') out.push(node);
    else if (Array.isArray(node)) node.forEach((item) => stringValues(item, out));
    else if (isObject(node)) Object.keys(node).forEach((key) => stringValues(node[key], out));
    return out;
}

function checkAssertion(data, item) {
    const where = `data.${item.path}`;
    const at = walk(data, item.path);
    if (!at.found) return `${where}: missing`;
    const v = at.value;
    if (own(item, 'equals') && !equalsValue(item.equals, v)) return `${where}: expected ${JSON.stringify(item.equals)}, got ${JSON.stringify(v)}`;
    if (own(item, 'type')) {
        const t = typeOf(v);
        const ok = item.type === t || (item.type === 'float' && t === 'int');
        if (!ok) return `${where}: expected type ${item.type}, got ${t}`;
    }
    if (own(item, 'min') || own(item, 'max')) {
        const n = asNumber(v);
        if (n === null) return `${where}: expected a number, got ${typeOf(v)}`;
        if (own(item, 'min') && n < item.min) return `${where}: ${n} is below ${item.min}`;
        if (own(item, 'max') && n > item.max) return `${where}: ${n} is above ${item.max}`;
    }
    if (own(item, 'length')) {
        if (!Array.isArray(v) && typeof v !== 'string') return `${where}: expected an array or string, got ${typeOf(v)}`;
        if (v.length !== item.length) return `${where}: expected length ${item.length}, got ${v.length}`;
    }
    return '';
}

/**
 * Compare one result file with a case. `pass`: every expectation held. `fail`: an expectation failed,
 * or the fixture reported storage_not_ready (a result about the plugin). `env`: the lab could not
 * produce a result (unparsable file, any other lab.error).
 * @param {any} kase case object of a scenario file
 * @param {string} resultText raw result.json text
 * @returns {{ outcome: 'pass'|'fail'|'env', detail: string }}
 */
function checkResult(kase, resultText) {
    const env = (detail) => ({ outcome: 'env', detail });
    const fail = (detail) => ({ outcome: 'fail', detail });
    let file;
    try {
        file = JSON.parse(resultText);
    } catch (e) {
        return env(`result file is not valid JSON (${e.message})`);
    }
    if (!isObject(file) || file.contract !== 1 || !isObject(file.lab)) return env('result file does not follow contract 1');
    // A lab error raised before the case was read (scenario_invalid, encode_failed) carries no case id.
    if (file.case !== null && file.case !== undefined && file.case !== kase.id) return env(`result is for case ${JSON.stringify(file.case)}, not ${kase.id}`);
    const labError = file.lab.error;
    if (labError === 'storage_not_ready') {
        const seed = isObject(file.lab.seed) ? file.lab.seed : {};
        const show = (key) => JSON.stringify(own(seed, key) ? seed[key] : null);
        return fail(`storage_not_ready (db_version ${show('db_version')}, expected ${show('db_expected_version')}, touch_events_ready ${show('touch_events_ready')})`);
    }
    if (labError !== null && labError !== undefined) return env(`lab.error ${typeof labError === 'string' ? labError : JSON.stringify(labError)}`);
    if (file.case !== kase.id) return env(`result is for case ${JSON.stringify(file.case)}, not ${kase.id}`);

    const expect = kase.expect;
    const error = isObject(file.error) ? file.error : null;
    const envelope = isObject(file.result) ? file.result : null;
    if (typeof expect.error === 'string') {
        if (!error) return fail(`expected error ${expect.error}, got ${envelope ? 'an envelope' : 'nothing'}`);
        if (error.code !== expect.error) return fail(`expected error ${expect.error}, got ${JSON.stringify(error.code)}`);
        if (envelope) return fail(`expected error ${expect.error}, but an envelope came back too`);
    } else {
        if (error) return fail(`unexpected error ${JSON.stringify(error.code)}`);
        if (!envelope) return env('result has neither an envelope nor an error');
        if (envelope.schema !== expect.schema) return fail(`schema: expected ${expect.schema}, got ${JSON.stringify(envelope.schema)}`);
        if (!expect.status.includes(envelope.status)) return fail(`status: expected ${expect.status.join(' or ')}, got ${JSON.stringify(envelope.status)}`);
        if (own(expect, 'truncated') && envelope.truncated !== expect.truncated) return fail(`truncated: expected ${expect.truncated}, got ${JSON.stringify(envelope.truncated)}`);

        const codes = (Array.isArray(envelope.findings) ? envelope.findings : []).map((f) => (isObject(f) ? f.code : undefined));
        const f = expect.findings || {};
        for (const code of f.present || []) if (!codes.includes(code)) return fail(`finding ${code}: expected, missing`);
        for (const code of f.absent || []) if (codes.includes(code)) return fail(`finding ${code}: must be absent, present`);
        for (const [code, n] of Object.entries(f.count || {})) {
            const got = codes.filter((c) => c === code).length;
            if (got !== n) return fail(`finding ${code}: expected ${n}, got ${got}`);
        }

        const warnings = (Array.isArray(envelope.warnings) ? envelope.warnings : []).map((w) => (isObject(w) ? w.code : undefined));
        const w = expect.warnings || {};
        for (const code of w.present || []) if (!warnings.includes(code)) return fail(`warning ${code}: expected, missing`);
        for (const code of w.absent || []) if (warnings.includes(code)) return fail(`warning ${code}: must be absent, present`);

        const bases = (Array.isArray(envelope.evidence) ? envelope.evidence : []).map((e) => (isObject(e) ? e.basis : undefined));
        const e = expect.evidence || {};
        for (const basis of e.include || []) if (!bases.includes(basis)) return fail(`evidence ${basis}: expected, missing`);
        for (const basis of e.exclude || []) if (bases.includes(basis)) return fail(`evidence ${basis}: must be absent, present`);

        const data = own(envelope, 'data') ? envelope.data : undefined;
        for (const item of expect.data || []) {
            const problem = checkAssertion(data, item);
            if (problem) return fail(problem);
        }
    }

    const parsedText = collectText(file, undefined);
    for (const marker of expect.must_not_contain || []) {
        if (resultText.includes(marker) || parsedText.some((s) => s.includes(marker))) return fail(`must not contain ${JSON.stringify(marker)}: found`);
    }

    for (const item of expect.confined || []) {
        const data = envelope && own(envelope, 'data') ? envelope.data : undefined;
        const at = walk(data, item.under);
        if (!at.found) return fail(`confined ${JSON.stringify(item.text)}: data.${item.under} missing`);
        // The subtree is skipped by identity, which is only sound for an object or array.
        if (at.value === null || typeof at.value !== 'object') return fail(`confined ${JSON.stringify(item.text)}: data.${item.under} is not an array or object`);
        if (!stringValues(at.value).some((s) => s.includes(item.text))) return fail(`confined ${JSON.stringify(item.text)}: not found under data.${item.under}`);
        const outside = collectText(file, at.value);
        if (outside.some((s) => s.includes(item.text))) return fail(`confined ${JSON.stringify(item.text)}: also found outside data.${item.under}`);
    }

    return { outcome: 'pass', detail: '' };
}

/* ------------------------------------------------------------------------------------------------ */
/* Evidence                                                                                          */
/* ------------------------------------------------------------------------------------------------ */

const cell = (value) => String(value === undefined || value === null ? '' : value).replace(/[|\r\n]/g, ' ').slice(0, 120);

/**
 * EVIDENCE Markdown from the result files of one run (spec US3).
 * @param {string} outDir run output directory (<outDir>/<case-id>/out/result.json)
 * @param {{ commit?: string, dirty?: string, cliVersion?: string, date?: string, lab?: any, ran?: Iterable<string> }} meta
 *   `ran`: ids of the cases this run booted (run.sh writes them to <outDir>/cases-run.txt). When given,
 *   a supported case outside it is NOT RUN and its result file, left by an earlier run, is not read.
 * @returns {string}
 */
function renderEvidence(outDir, meta = {}) {
    const lab = meta.lab || loadLab();
    const rows = [];
    const schemas = new Set();
    const ran = meta.ran === undefined ? null : new Set(meta.ran);
    const counts = { pass: 0, fail: 0, env: 0, unsupported: 0, noResult: 0 };
    for (const [, scenario] of lab.scenarios) {
        for (const kase of scenario.cases) {
            if (kase.support === 'unsupported') {
                counts.unsupported += 1;
                rows.push(`| ${cell(kase.id)} | UNSUPPORTED | | | | | | ${cell(kase.unsupported_reason)} |`);
                continue;
            }
            if (ran && !ran.has(kase.id)) {
                counts.noResult += 1;
                rows.push(`| ${cell(kase.id)} | NOT RUN | | | | | | |`);
                continue;
            }
            const file = path.join(outDir, kase.id, 'out', 'result.json');
            if (!fs.existsSync(file)) {
                counts.noResult += 1;
                rows.push(`| ${cell(kase.id)} | NO RESULT | | | | | | |`);
                continue;
            }
            const text = fs.readFileSync(file, 'utf8');
            const verdict = checkResult(kase, text);
            counts[verdict.outcome] += 1;
            let parsed = {};
            try {
                parsed = JSON.parse(text);
            } catch (e) {
                parsed = {};
            }
            const l = isObject(parsed) && isObject(parsed.lab) ? parsed.lab : {};
            const seed = isObject(l.seed) ? l.seed : {};
            if (own(seed, 'db_expected_version')) schemas.add(String(seed.db_expected_version));
            rows.push(`| ${cell(kase.id)} | ${verdict.outcome.toUpperCase()} | ${cell(l.wp)} | ${cell(l.php)} | ${cell(l.plugin)} | ${cell(seed.db_version)} / ${cell(seed.db_expected_version)} | ${cell(JSON.stringify(own(seed, 'provenance_ready') ? seed.provenance_ready : null))} | ${cell(verdict.detail)} |`);
        }
    }
    const schema = schemas.size === 1 ? [...schemas][0] : (schemas.size === 0 ? 'unknown' : 'mixed');
    return [
        `# Playground compatibility lab evidence, ${cell(meta.date || '')}`,
        '',
        `Schema: ${schema}`,
        '',
        `- Commit: ${cell(meta.commit || 'unknown')} (${meta.dirty && meta.dirty !== '0' ? `working copy with ${cell(meta.dirty)} changed files` : 'clean working copy'})`,
        `- Playground CLI: @wp-playground/cli ${cell(meta.cliVersion || lab.cliVersion)}`,
        '- Backend: WordPress Playground, SQLite. Not MySQL or MariaDB evidence.',
        '- Generated by `tools/qa/playground/run.sh --evidence` from the result files of this run; not edited by hand.',
        `- Cases: ${counts.pass} pass, ${counts.fail} fail, ${counts.env} environment failure, ${counts.unsupported} unsupported, ${counts.noResult} without a result file (not run, or the environment failed).`,
        '',
        '| Case | Outcome | WordPress | PHP | Plugin | Schema stored / expected | Provenance marker | Detail |',
        '|---|---|---|---|---|---|---|---|',
        ...rows,
        '',
    ].join('\n');
}

/* ------------------------------------------------------------------------------------------------ */
/* CLI                                                                                               */
/* ------------------------------------------------------------------------------------------------ */

function allCases(lab) {
    const out = [];
    for (const [name, scenario] of lab.scenarios) {
        for (const kase of scenario.cases) out.push({ scenario: name, operation: scenario.operation, kase });
    }
    return out;
}

function findCase(lab, id) {
    return allCases(lab).find((c) => c.kase.id === id) || null;
}

function main(argv) {
    const [verb, ...args] = argv;
    const lab = loadLab();
    const say = (line) => process.stdout.write(`${line}\n`);
    const complain = (line) => process.stderr.write(`${line}\n`);
    const needValid = () => {
        let problems;
        try {
            problems = validateLab(lab, loadCatalog());
        } catch (e) {
            problems = [e.message];
        }
        if (problems.length) {
            problems.forEach(complain);
            process.exit(2);
        }
    };

    if (verb === 'validate') {
        let problems;
        try {
            problems = validateLab(lab, loadCatalog());
        } catch (e) {
            complain(e.message);
            return 1;
        }
        problems.forEach(complain);
        if (problems.length === 0) say(`lab valid: ${lab.blueprints.size} blueprints, ${lab.scenarios.size} scenario files, ${allCases(lab).length} cases`);
        return problems.length ? 1 : 0;
    }
    if (verb === 'cases') {
        needValid();
        for (const id of args) {
            if (!lab.scenarios.has(id)) {
                complain(`unknown scenario ${JSON.stringify(id)}; known: ${[...lab.scenarios.keys()].join(', ')}`);
                return 2;
            }
        }
        for (const c of allCases(lab)) {
            if (args.length === 0 || args.includes(c.scenario)) say(`${c.kase.id}\t${c.kase.blueprint}\t${c.kase.support}`);
        }
        return 0;
    }
    if (verb === 'case' || verb === 'reason') {
        needValid();
        const found = findCase(lab, args[0]);
        if (!found) {
            complain(`unknown case ${JSON.stringify(args[0])}`);
            return 2;
        }
        if (verb === 'reason') {
            say(found.kase.unsupported_reason);
            return 0;
        }
        say(JSON.stringify({
            id: found.kase.id,
            operation: found.operation,
            input: found.kase.input,
            fixture: found.kase.fixture,
            actor: found.kase.actor,
        }, null, 2));
        return 0;
    }
    if (verb === 'check') {
        needValid();
        const found = findCase(lab, args[0]);
        if (!found) {
            complain(`unknown case ${JSON.stringify(args[0])}`);
            return 2;
        }
        if (!args[1] || !fs.existsSync(args[1])) {
            say('ENV result file missing');
            return 2;
        }
        const verdict = checkResult(found.kase, fs.readFileSync(args[1], 'utf8'));
        if (verdict.outcome === 'pass') {
            say('PASS');
            return 0;
        }
        say(`${verdict.outcome === 'fail' ? 'FAIL' : 'ENV'} ${verdict.detail}`);
        return verdict.outcome === 'fail' ? 1 : 2;
    }
    if (verb === 'evidence') {
        needValid();
        const meta = { lab };
        for (let i = 1; i < args.length; i += 2) {
            const key = { '--commit': 'commit', '--dirty': 'dirty', '--cli': 'cliVersion', '--date': 'date' }[args[i]];
            if (key) meta[key] = args[i + 1];
            if (args[i] === '--ran') {
                if (!args[i + 1] || !fs.existsSync(args[i + 1])) {
                    complain(`--ran: no such file ${JSON.stringify(args[i + 1] || '')}`);
                    return 2;
                }
                meta.ran = fs.readFileSync(args[i + 1], 'utf8').split('\n').map((l) => l.trim()).filter(Boolean);
            }
        }
        process.stdout.write(renderEvidence(args[0], meta));
        return 0;
    }
    complain('usage: lab.js validate | cases [scenario-id ...] | case <id> | reason <id> | check <id> <result.json> | evidence <out-dir> [--ran <file>] [--commit <sha>] [--dirty <n>] [--cli <version>] [--date <yyyy-mm-dd>]');
    return 2;
}

module.exports = {
    LAB_DIR,
    REPO_ROOT,
    LAB_ENTRY,
    FIXTURES_LINE,
    loadCatalog,
    loadLab,
    parseFixtureNames,
    parseCliVersion,
    validateBlueprint,
    validateScenario,
    validateLab,
    checkResult,
    renderEvidence,
};

if (require.main === module) {
    process.exitCode = main(process.argv.slice(2));
}
