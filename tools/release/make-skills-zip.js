#!/usr/bin/env node
/**
 * Build dist/clicktrail-skills-<version>.zip from skills/ and LICENSE (spec 046).
 *
 * The archive is a GitHub release asset, never part of the WordPress.org plugin zip. It holds exactly
 * clicktrail-skills/README.md, clicktrail-skills/LICENSE and one
 * clicktrail-skills/clicktrail-<name>/SKILL.md per skill. Any other entry under skills/ (a script, a
 * second file, a nested directory, a symlink) is an error: the script exits 1 and writes no archive.
 *
 * Reads skills/, LICENSE and the CLICUTCL_VERSION literal of clicutcl.php only. Runs nothing it reads
 * and makes no network call. POSIX only (uses `zip`), like the release cut in RELEASING.md.
 *
 * Usage: node tools/release/make-skills-zip.js [--list]
 *   --list  print the file set and write nothing.
 */
'use strict';

const fs = require('fs');
const os = require('os');
const path = require('path');
const { spawnSync } = require('child_process');

const root = path.resolve(__dirname, '..', '..');
const ROOT_DIR = 'clicktrail-skills';
const SKILL_DIR = /^clicktrail-[a-z]+$/;

function run(command, args, cwd) {
  const result = spawnSync(command, args, { cwd, encoding: 'utf8' });
  if (result.error) {
    throw new Error(`Could not run required command "${command}": ${result.error.message}`);
  }
  if (result.status !== 0) {
    if (result.stderr) process.stderr.write(result.stderr);
    throw new Error(`${command} exited with code ${result.status}`);
  }
  return result.stdout;
}

function readVersion() {
  const source = fs.readFileSync(path.join(root, 'clicutcl.php'), 'utf8');
  const match = source.match(/define\(\s*'CLICUTCL_VERSION'\s*,\s*'([0-9A-Za-z.+-]+)'\s*\)/);
  if (!match) {
    throw new Error('Could not read the CLICUTCL_VERSION literal from clicutcl.php');
  }
  return match[1];
}

/** The fixed file set: [source path relative to root, archive path]. Throws on any other entry. */
function fileSet() {
  const skillsDir = path.join(root, 'skills');
  const files = [];
  const errors = [];

  for (const entry of fs.readdirSync(skillsDir, { withFileTypes: true }).sort((a, b) => a.name.localeCompare(b.name))) {
    const rel = `skills/${entry.name}`;
    if (entry.name === 'README.md' && entry.isFile()) {
      files.push([rel, `${ROOT_DIR}/README.md`]);
      continue;
    }
    if (!entry.isDirectory() || !SKILL_DIR.test(entry.name)) {
      errors.push(rel);
      continue;
    }
    const inner = fs.readdirSync(path.join(skillsDir, entry.name), { withFileTypes: true });
    for (const file of inner) {
      if (file.name === 'SKILL.md' && file.isFile()) {
        files.push([`${rel}/SKILL.md`, `${ROOT_DIR}/${entry.name}/SKILL.md`]);
      } else {
        errors.push(`${rel}/${file.name}`);
      }
    }
    if (!inner.some((file) => file.name === 'SKILL.md' && file.isFile())) {
      errors.push(`${rel} (no SKILL.md)`);
    }
  }

  if (!files.some(([, target]) => target === `${ROOT_DIR}/README.md`)) {
    errors.push('skills/README.md (missing)');
  }
  if (!fs.statSync(path.join(root, 'LICENSE'), { throwIfNoEntry: false })?.isFile()) {
    errors.push('LICENSE (missing)');
  }
  if (errors.length > 0) {
    throw new Error(`Unexpected entries under skills/ (only README.md and clicktrail-<name>/SKILL.md are allowed): ${errors.join(', ')}`);
  }

  files.push(['LICENSE', `${ROOT_DIR}/LICENSE`]);
  return files;
}

function build() {
  const files = fileSet();

  if (process.argv.includes('--list')) {
    for (const [, target] of files) console.log(target);
    return;
  }
  if (process.platform === 'win32') {
    throw new Error('make-skills-zip is POSIX only; cut releases on Linux or macOS (RELEASING.md).');
  }

  const version = readVersion();
  const outputDir = path.join(root, 'dist');
  const zipPath = path.join(outputDir, `clicktrail-skills-${version}.zip`);
  const tempRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'clicktrail-skills-build-'));

  fs.mkdirSync(outputDir, { recursive: true });
  fs.rmSync(zipPath, { force: true });

  try {
    for (const [source, target] of files) {
      const dest = path.join(tempRoot, target);
      fs.mkdirSync(path.dirname(dest), { recursive: true });
      fs.copyFileSync(path.join(root, source), dest);
    }
    run('zip', ['-qr', zipPath, ROOT_DIR], tempRoot);

    const listed = run('zip', ['-sf', zipPath], root)
      .split(/\r?\n/)
      .map((line) => line.trim())
      .filter((line) => line.startsWith(`${ROOT_DIR}/`) && !line.endsWith('/'))
      .sort();
    const expected = files.map(([, target]) => target).sort();
    if (JSON.stringify(listed) !== JSON.stringify(expected)) {
      throw new Error(`Archive manifest validation failed: ${listed.join(', ')}`);
    }
  } catch (error) {
    fs.rmSync(zipPath, { force: true });
    throw error;
  } finally {
    fs.rmSync(tempRoot, { recursive: true, force: true });
  }

  console.log(`ZIP created: ${zipPath}`);
}

try {
  build();
} catch (error) {
  console.error(`Skills packaging failed: ${error.message}`);
  process.exitCode = 1;
}
