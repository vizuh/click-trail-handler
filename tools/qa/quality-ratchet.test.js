/**
 * Tests for tools/qa/quality-ratchet.js against throwaway git repositories.
 */
'use strict';

const assert = require('assert');
const { execFileSync, spawnSync } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');

const SCRIPT = path.join(__dirname, 'quality-ratchet.js');
const WORKFLOW = [
    'jobs:',
    '  a:',
    '    steps:',
    '      - run: composer run phpcs',
    '      - run: composer run phpstan',
    '      - run: composer run test',
    '      - run: npm run test:consent',
    '      - run: npm run test:attribution',
    '      - run: npm run test:admin',
    '      - run: npm run test:quality',
    '      - run: node tools/qa/smoke.js',
    '      - run: node tools/qa/quality-ratchet.js',
    '',
].join('\n');

const BASE_FILES = {
    'includes/a.php': "<?php\n$x = 1; // phpcs:ignore WordPress.Foo\n",
    'tests/unit/ATest.php': '<?php\nfunction test_one() {}\nfunction test_two() {}\n',
    'assets/js/app.js': 'var a = 1;\n',
    'phpstan.neon.dist': 'parameters:\n\tlevel: 5\n\tignoreErrors:\n\t\t-\n\t\t\tidentifier: class.notFound\n',
    'phpstan-baseline.neon': 'parameters:\n\tignoreErrors:\n\t\t-\n\t\t\tmessage: x\n\t\t\tcount: 2\n',
    'phpcs.xml.dist': '<ruleset><rule ref="WordPress-Core" /><exclude-pattern>*/vendor/*</exclude-pattern></ruleset>\n',
    'phpunit.xml.dist': '<phpunit failOnWarning="true" failOnRisky="true"></phpunit>\n',
    '.github/workflows/ci.yml': WORKFLOW,
    'tools/qa/quality-ratchet.js': fs.readFileSync(SCRIPT, 'utf8'),
};

function sh(cwd, ...args) {
    return execFileSync('git', args, { cwd, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] });
}

function repo() {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'ratchet-'));
    sh(dir, 'init', '-q');
    sh(dir, 'config', 'user.email', 'ratchet@example.invalid');
    sh(dir, 'config', 'user.name', 'ratchet');
    for (const [file, text] of Object.entries(BASE_FILES)) {
        fs.mkdirSync(path.dirname(path.join(dir, file)), { recursive: true });
        fs.writeFileSync(path.join(dir, file), text);
    }
    sh(dir, 'add', '-A');
    sh(dir, 'commit', '-q', '-m', 'base');
    return dir;
}

function run(dir, env = {}) {
    const res = spawnSync(process.execPath, [SCRIPT, '--base', 'HEAD', '--root', dir], {
        cwd: dir,
        encoding: 'utf8',
        env: { ...process.env, GITHUB_STEP_SUMMARY: '', QUALITY_EXCEPTION: '', ...env },
    });
    return { code: res.status, out: res.stdout + res.stderr };
}

function edit(dir, file, fn) {
    const p = path.join(dir, file);
    fs.mkdirSync(path.dirname(p), { recursive: true });
    const before = fs.existsSync(p) ? fs.readFileSync(p, 'utf8') : '';
    const after = fn(before);
    if (after === null) fs.unlinkSync(p);
    else fs.writeFileSync(p, after);
}

const cases = [
    ['unchanged tree passes', () => {}, 0],
    ['removing a suppression passes', (d) => edit(d, 'includes/a.php', () => '<?php\n$x = 1;\n'), 0],
    ['adding a test passes', (d) => edit(d, 'tests/unit/ATest.php', (s) => `${s}function test_three() {}\n`), 0],
    ['new phpcs:ignore fails', (d) => edit(d, 'includes/b.php', () => '<?php\n// phpcs:disable\n'), 1],
    ['new @phpstan-ignore fails', (d) => edit(d, 'includes/a.php', (s) => `${s}// @phpstan-ignore-next-line\n`), 1],
    ['growing the PHPStan baseline fails', (d) => edit(d, 'phpstan-baseline.neon', (s) => s.replace('count: 2', 'count: 3')), 1],
    ['lowering the PHPStan level fails', (d) => edit(d, 'phpstan.neon.dist', (s) => s.replace('level: 5', 'level: 4')), 1],
    ['adding a PHPStan ignore rule fails', (d) => edit(d, 'phpstan.neon.dist', (s) => `${s}\t\t-\n\t\t\tmessage: '#x#'\n`), 1],
    ['deleting phpstan.neon.dist fails', (d) => edit(d, 'phpstan.neon.dist', () => null), 1],
    ['excluding a phpcs sniff fails', (d) => edit(d, 'phpcs.xml.dist', (s) => s.replace('<rule ref="WordPress-Core" />', '<rule ref="WordPress-Core"><exclude name="X" /></rule>')), 1],
    ['dropping failOnRisky fails', (d) => edit(d, 'phpunit.xml.dist', (s) => s.replace(' failOnRisky="true"', '')), 1],
    ['skipping a test fails', (d) => edit(d, 'tests/unit/ATest.php', (s) => s.replace('function test_one() {}', 'function test_one() { $this->markTestSkipped(); }')), 1],
    ['deleting a test fails', (d) => edit(d, 'tests/unit/ATest.php', (s) => s.replace('function test_two() {}\n', '')), 1],
    ['eslint-disable fails', (d) => edit(d, 'assets/js/app.js', (s) => `/* eslint-disable */\n${s}`), 1],
    ['TODO in shipped code fails', (d) => edit(d, 'assets/js/app.js', (s) => `${s}// TODO later\n`), 1],
    ['continue-on-error fails', (d) => edit(d, '.github/workflows/ci.yml', (s) => s.replace('  a:\n', '  a:\n    continue-on-error: true\n')), 1],
    ['removing a CI gate fails', (d) => edit(d, '.github/workflows/ci.yml', (s) => s.replace('      - run: composer run phpstan\n', '')), 1],
    ['editing the ratchet fails', (d) => edit(d, 'tools/qa/quality-ratchet.js', (s) => `${s}\n// tweak\n`), 1],
    ['quality-exception reports without failing', (d) => edit(d, 'includes/b.php', () => '<?php\n// phpcs:ignore X\n'), 0, { QUALITY_EXCEPTION: '1' }],
];

let failed = 0;
for (const [name, mutate, expected, env] of cases) {
    const dir = repo();
    try {
        mutate(dir);
        const { code, out } = run(dir, env);
        assert.strictEqual(code, expected, `${name}: exit ${code}, expected ${expected}\n${out}`);
        if (env && env.QUALITY_EXCEPTION) assert.match(out, /reported only/);
        process.stdout.write(`ok - ${name}\n`);
    } catch (e) {
        failed++;
        process.stdout.write(`not ok - ${e.message}\n`);
    } finally {
        fs.rmSync(dir, { recursive: true, force: true });
    }
}

const bad = spawnSync(process.execPath, [SCRIPT, '--base', 'no-such-ref', '--root', path.join(__dirname, '..', '..')], { encoding: 'utf8' });
if (bad.status !== 2) {
    failed++;
    process.stdout.write(`not ok - unknown base exits 2 (got ${bad.status})\n`);
} else {
    process.stdout.write('ok - unknown base exits 2\n');
}

if (failed) {
    process.stdout.write(`${failed} quality-ratchet test(s) failed\n`);
    process.exit(1);
}
process.stdout.write('quality-ratchet tests passed\n');
