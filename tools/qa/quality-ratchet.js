#!/usr/bin/env node
/**
 * Quality ratchet: fails when a change loosens a quality gate compared with its base commit.
 *
 * Each metric is computed twice, on the base commit (read through git) and on the working tree,
 * so there is no baseline file to edit: the base commit is the baseline. "max" metrics (suppressions,
 * skips, baselined PHPStan errors, ignore rules) may not grow; "min" metrics (PHPStan level, test
 * count, strict PHPUnit flags, required CI gates) may not shrink. See
 * docs/adr/0001-enforceable-quality-gates.md.
 *
 * Usage: node tools/qa/quality-ratchet.js [--base <git ref>]
 *   --base defaults to $QUALITY_BASE, else the merge base with origin/main.
 *   QUALITY_EXCEPTION=1 reports violations without failing (set by CI only for a PR that carries
 *   the `quality-exception` label, which a maintainer applies after reading the reason in the PR).
 *
 * Exit codes: 0 pass, 1 a gate was loosened, 2 usage or git error.
 */
'use strict';

const { execFileSync } = require('child_process');
const fs = require('fs');
const path = require('path');

const SELF = 'tools/qa/quality-ratchet.js';

// Commands that must stay in .github/workflows. Removing one from CI is loosening a gate.
const REQUIRED_CI_COMMANDS = [
    'composer run phpcs',
    'composer run phpstan',
    'composer run test',
    'npm run test:consent',
    'npm run test:attribution',
    'npm run test:admin',
    'npm run test:quality',
    'node tools/qa/smoke.js',
    'node tools/qa/quality-ratchet.js',
];

function git(args, cwd) {
    return execFileSync('git', args, { cwd, encoding: 'utf8', maxBuffer: 256 * 1024 * 1024, stdio: ['ignore', 'pipe', 'pipe'] });
}

/** File access at a git revision, or the working tree when rev is null. */
function tree(root, rev) {
    const files = rev
        ? git(['ls-tree', '-r', '--name-only', rev], root).split('\n').filter(Boolean)
        : git(['ls-files', '--cached', '--others', '--exclude-standard'], root).split('\n').filter(Boolean)
            .filter((f) => fs.existsSync(path.join(root, f)));
    const cache = new Map();
    return {
        files,
        read(file) {
            if (!cache.has(file)) {
                let text = null;
                try {
                    text = rev ? git(['show', `${rev}:${file}`], root) : fs.readFileSync(path.join(root, file), 'utf8');
                } catch (e) {
                    text = null;
                }
                cache.set(file, text);
            }
            return cache.get(file);
        },
    };
}

function countIn(t, filter, regex) {
    let n = 0;
    for (const f of t.files.filter(filter)) {
        const text = t.read(f);
        if (text) n += (text.match(regex) || []).length;
    }
    return n;
}

const isSrcPhp = (f) => f === 'clicutcl.php' || f === 'uninstall.php' || (f.startsWith('includes/') && f.endsWith('.php'));
const isTestPhp = (f) => f.startsWith('tests/') && f.endsWith('.php');
const isSrcJs = (f) => f.startsWith('assets/js/') && f.endsWith('.js') && !f.endsWith('.min.js');
const isToolJs = (f) => f.startsWith('tools/') && f.endsWith('.js') && f !== SELF && !f.endsWith('quality-ratchet.test.js');
const isWorkflow = (f) => f.startsWith('.github/workflows/') && /\.ya?ml$/.test(f);

/** null when the file does not exist at that revision, so the metric is not compared. */
function fromFile(t, file, fn) {
    const text = t.read(file);
    return text === null ? null : fn(text);
}

const METRICS = [
    {
        id: 'phpcs_suppressions', kind: 'max', label: 'phpcs:ignore / phpcs:disable in plugin PHP',
        value: (t) => countIn(t, isSrcPhp, /phpcs:(?:ignore|disable)|@codingStandardsIgnore/g),
    },
    {
        id: 'phpstan_inline_ignores', kind: 'max', label: '@phpstan-ignore in PHP',
        value: (t) => countIn(t, (f) => isSrcPhp(f) || isTestPhp(f), /@phpstan-ignore/g),
    },
    {
        id: 'phpstan_baseline_errors', kind: 'max', label: 'errors in phpstan-baseline.neon',
        value: (t) => fromFile(t, 'phpstan-baseline.neon', (s) => (s.match(/^\s*count:\s*(\d+)/gm) || [])
            .reduce((sum, line) => sum + Number(line.replace(/\D+/g, '')), 0)),
    },
    {
        id: 'phpstan_ignore_rules', kind: 'max', label: 'ignoreErrors rules in phpstan.neon.dist',
        value: (t) => fromFile(t, 'phpstan.neon.dist', (s) => (s.match(/^\s+(?:message|messages|identifier|rawMessage):/gm) || []).length),
    },
    {
        id: 'phpstan_level', kind: 'min', label: 'PHPStan level',
        value: (t) => fromFile(t, 'phpstan.neon.dist', (s) => {
            const m = s.match(/^\s*level:\s*(\d+|max)\s*$/m);
            return m ? (m[1] === 'max' ? 99 : Number(m[1])) : 0;
        }),
    },
    {
        id: 'phpcs_exclusions', kind: 'max', label: 'rule exclusions and severity overrides in phpcs.xml.dist',
        value: (t) => fromFile(t, 'phpcs.xml.dist', (s) => (s.match(/<exclude[\s>-]|<severity>|<type>warning/g) || []).length),
    },
    {
        id: 'phpcs_rulesets', kind: 'min', label: '<rule ref> entries in phpcs.xml.dist',
        value: (t) => fromFile(t, 'phpcs.xml.dist', (s) => (s.match(/<rule ref=/g) || []).length),
    },
    {
        id: 'phpunit_strict_flags', kind: 'min', label: 'strict flags set to true in phpunit.xml.dist',
        value: (t) => fromFile(t, 'phpunit.xml.dist', (s) => (s.match(/\b(?:failOn\w+|beStrictAbout\w+)="true"/g) || []).length),
    },
    {
        id: 'php_test_skips', kind: 'max', label: 'markTestSkipped / markTestIncomplete in tests',
        value: (t) => countIn(t, isTestPhp, /markTestSkipped|markTestIncomplete/g),
    },
    {
        id: 'php_test_methods', kind: 'min', label: 'PHPUnit test methods',
        value: (t) => countIn(t, (f) => f.startsWith('tests/unit/') && f.endsWith('.php'), /function\s+test\w*\s*\(|@test\b/g),
    },
    {
        id: 'js_suppressions', kind: 'max', label: 'eslint-disable / @ts-ignore / @ts-nocheck in JS',
        value: (t) => countIn(t, (f) => isSrcJs(f) || isToolJs(f), /eslint-disable|@ts-ignore|@ts-nocheck/g),
    },
    {
        id: 'work_markers', kind: 'max', label: 'TODO / FIXME / HACK in shipped code',
        value: (t) => countIn(t, (f) => isSrcPhp(f) || isSrcJs(f), /\b(?:TODO|FIXME|HACK)\b/g),
    },
    {
        id: 'ci_continue_on_error', kind: 'max', label: 'continue-on-error: true in workflows',
        value: (t) => countIn(t, isWorkflow, /continue-on-error:\s*true/g),
    },
    {
        id: 'ci_required_gates', kind: 'min', label: `required gate commands present in workflows (of ${REQUIRED_CI_COMMANDS.length})`,
        value: (t) => {
            const all = t.files.filter(isWorkflow).map((f) => t.read(f) || '').join('\n');
            return REQUIRED_CI_COMMANDS.filter((c) => all.includes(c)).length;
        },
    },
];

function parseArgs(argv) {
    const out = { base: process.env.QUALITY_BASE || '' };
    for (let i = 0; i < argv.length; i++) {
        if (argv[i] === '--base') out.base = argv[++i] || '';
        else if (argv[i] === '--root') out.root = argv[++i] || '';
        else {
            process.stderr.write(`unknown argument: ${argv[i]}\n`);
            process.exit(2);
        }
    }
    return out;
}

function main() {
    const args = parseArgs(process.argv.slice(2));
    const root = args.root || git(['rev-parse', '--show-toplevel'], process.cwd()).trim();
    let base = args.base;
    try {
        if (!base) base = git(['merge-base', 'HEAD', 'origin/main'], root).trim();
        base = git(['rev-parse', '--verify', `${base}^{commit}`], root).trim();
    } catch (e) {
        process.stderr.write(`quality-ratchet: cannot resolve base commit (${base || 'merge-base with origin/main'}). Fetch it or pass --base.\n`);
        process.exit(2);
    }

    const before = tree(root, base);
    const after = tree(root, null);
    const rows = [];
    const violations = [];

    for (const m of METRICS) {
        const b = m.value(before);
        const a = m.value(after);
        let status = 'ok';
        if (a === null && b !== null) {
            status = 'removed';
        } else if (b !== null && a !== null) {
            if (m.kind === 'max' && a > b) status = 'loosened';
            if (m.kind === 'min' && a < b) status = 'loosened';
            if (status === 'ok' && a !== b) status = 'tightened';
        } else if (b === null && a !== null) {
            status = 'new';
        }
        if (status === 'loosened' || status === 'removed') violations.push(`${m.label}: ${b} -> ${a === null ? 'file removed' : a}`);
        rows.push({ metric: m.id, label: m.label, kind: m.kind, base: b, head: a, status });
    }

    const selfBefore = before.read(SELF);
    const selfAfter = after.read(SELF);
    if (selfBefore !== null && selfBefore !== selfAfter) {
        violations.push(`${SELF} changed: the ratchet itself is a protected file`);
        rows.push({ metric: 'ratchet_script', label: SELF, kind: 'protected', base: 'present', head: selfAfter === null ? 'removed' : 'changed', status: 'loosened' });
    }

    const exception = process.env.QUALITY_EXCEPTION === '1';
    const table = [
        `Quality ratchet against ${base.slice(0, 12)}${exception ? ' (quality-exception label: report only)' : ''}`,
        '',
        '| Metric | Rule | Base | Head | Status |',
        '|---|---|---:|---:|---|',
        ...rows.map((r) => `| ${r.label} | ${r.kind === 'max' ? 'may not grow' : r.kind === 'min' ? 'may not shrink' : 'unchanged'} | ${r.base ?? 'n/a'} | ${r.head ?? 'n/a'} | ${r.status} |`),
        '',
    ].join('\n');

    process.stdout.write(`${table}\n`);
    if (process.env.GITHUB_STEP_SUMMARY) {
        try {
            fs.appendFileSync(process.env.GITHUB_STEP_SUMMARY, `${table}\n`);
        } catch (e) {
            // The summary is a convenience; the exit code is the gate.
        }
    }

    if (violations.length === 0) {
        process.stdout.write('quality-ratchet: no gate was loosened.\n');
        return 0;
    }
    process.stdout.write(`quality-ratchet: ${violations.length} gate(s) loosened:\n${violations.map((v) => `  - ${v}`).join('\n')}\n`);
    if (exception) {
        process.stdout.write('quality-ratchet: reported only, the PR carries the quality-exception label.\n');
        return 0;
    }
    process.stdout.write('Fix the implementation instead of the gate. A justified exception needs a maintainer to add the\n'
        + 'quality-exception label after reading the reason in the PR description (AGENTS.md, Quality gates).\n');
    return 1;
}

if (require.main === module) {
    process.exit(main());
}

module.exports = { METRICS, REQUIRED_CI_COMMANDS };
