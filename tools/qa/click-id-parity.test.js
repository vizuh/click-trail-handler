// Click-id, alias and identifier list parity between the browser scripts and PHP.
//
// These lists are written out by hand in several files. This test reads each one as text (no
// script is run) and compares them, so a key added on one side only fails here. Differences that
// are on purpose are named below, each with where it is decided; any other difference fails.
const assert = require('assert');
const fs = require('fs');
const path = require('path');

const ROOT = path.join(__dirname, '..', '..');
const read = (file) => fs.readFileSync(path.join(ROOT, file), 'utf8');
const ATTRIBUTION_JS = read('assets/js/clicutcl-attribution.js');
const EVENTS_JS = read('assets/js/clicutcl-events.js');
const PROVIDER_PHP = read('includes/Core/class-attribution-provider.php');
const EVENT_PHP = read('includes/server-side/class-event.php');
const REF_STORE_PHP = read('includes/database/class-whatsapp-ref-store.php');

// Paid markers (#231, specs/016-paid-markers-gad-oppref/spec.md, scenario 3): captured like click
// IDs but never selected, so they are absent from every D3 copy and from every list that feeds a
// selection or an ad-platform adapter.
const PAID_MARKERS = ['gad_source', 'gad_campaignid', 'oppref'];

const quoted = (body) => [...body.matchAll(/'([^']+)'/g)].map((m) => m[1]);

function jsList(source, name) {
  const match = source.match(new RegExp('const ' + name + ' = \\[([\\s\\S]*?)\\];'));
  assert.ok(match, name + ' must exist');
  return quoted(match[1].replace(/\/\/.*$/gm, ''));
}

function phpList(source, name) {
  const match = source.match(new RegExp('const ' + name + ' = array\\(([\\s\\S]*?)\\);'));
  assert.ok(match, name + ' must exist');
  return quoted(match[1]);
}

function phpMap(source, name) {
  const match = source.match(new RegExp('const ' + name + ' = array\\(([\\s\\S]*?)\\);'));
  assert.ok(match, name + ' must exist');
  return Object.fromEntries([...match[1].matchAll(/'([^']+)'\s*=>\s*'([^']+)'/g)].map((m) => [m[1], m[2]]));
}

function jsMap(source, name) {
  const match = source.match(new RegExp('const ' + name + ' = \\{([\\s\\S]*?)\\};'));
  assert.ok(match, name + ' must exist');
  return Object.fromEntries([...match[1].matchAll(/(\w+):\s*'([^']+)'/g)].map((m) => [m[1], m[2]]));
}

// Every inline `['gclid', 'wbraid', ...]` literal in a file (the D3 copies).
function inlineD3Copies(source) {
  return [...source.matchAll(/\[\s*'gclid',\s*'wbraid',[^\]]*\]/g)].map((m) => quoted(m[0]));
}

const D3 = jsList(ATTRIBUTION_JS, 'D3_CLICK_ID_KEYS');
const JS_CLICK_IDS = jsList(ATTRIBUTION_JS, 'CLICK_ID_KEYS');
const PHP_CLICK_IDS = phpList(PROVIDER_PHP, 'CLICK_ID_FIELDS');
const sorted = (list) => list.slice().sort();

const tests = {
  'JS CLICK_ID_KEYS is PHP CLICK_ID_FIELDS plus PAID_MARKER_FIELDS'() {
    assert.deepStrictEqual(phpList(PROVIDER_PHP, 'PAID_MARKER_FIELDS'), PAID_MARKERS);
    assert.deepStrictEqual(JS_CLICK_IDS, PHP_CLICK_IDS.concat(PAID_MARKERS));
  },

  'JS click-id aliases match PHP CLICK_ID_FIELD_ALIASES'() {
    const php = phpList(PROVIDER_PHP, 'CLICK_ID_FIELD_ALIASES');
    const block = ATTRIBUTION_JS.match(/const CLICK_ID_ALIASES = \{([\s\S]*?)\n    \};/);
    assert.ok(block, 'CLICK_ID_ALIASES must exist');
    const extras = [];
    for (const m of block[1].matchAll(/(\w+): \[([^\]]*)\]/g)) {
      quoted(m[2]).filter((alias) => alias !== m[1]).forEach((alias) => extras.push(alias));
    }
    assert.deepStrictEqual(extras, php);
    assert.ok(/const CLICK_ID_SIGNAL_KEYS = CLICK_ID_KEYS\.concat\(\['sc_click_id'\]\);/.test(ATTRIBUTION_JS));
    // The alias table covers the canonical click IDs only, not the paid markers.
    const aliasKeys = [...block[1].matchAll(/^\s+(\w+): \[/gm)].map((m) => m[1]);
    assert.deepStrictEqual(aliasKeys, PHP_CLICK_IDS);
  },

  'JS BROWSER_IDENTIFIER_KEYS matches PHP BROWSER_IDENTIFIER_FIELDS'() {
    assert.deepStrictEqual(jsList(ATTRIBUTION_JS, 'BROWSER_IDENTIFIER_KEYS'), phpList(PROVIDER_PHP, 'BROWSER_IDENTIFIER_FIELDS'));
  },

  'JS ATTRIBUTION_KEY_ALIASES matches PHP FIELD_ALIASES'() {
    assert.deepStrictEqual(jsMap(ATTRIBUTION_JS, 'ATTRIBUTION_KEY_ALIASES'), phpMap(PROVIDER_PHP, 'FIELD_ALIASES'));
  },

  'every D3 copy is the same list, in the same order'() {
    assert.strictEqual(D3.length, 10);
    assert.deepStrictEqual(phpList(REF_STORE_PHP, 'SELECTABLE_CLICK_IDS'), D3);
    const copies = {
      'clicutcl-attribution.js': [inlineD3Copies(ATTRIBUTION_JS), 2],
      'clicutcl-events.js': [inlineD3Copies(EVENTS_JS), 1],
    };
    for (const [file, [found, count]] of Object.entries(copies)) {
      assert.strictEqual(found.length, count, file + ' must have ' + count + ' inline D3 list(s); update this test if one was added or removed');
      found.forEach((copy) => assert.deepStrictEqual(copy, D3, file + ' D3 copy'));
    }
    const php = [...EVENT_PHP.matchAll(/array\( 'gclid', 'wbraid',[^)]*\)/g)].map((m) => quoted(m[0]));
    assert.strictEqual(php.length, 1, 'class-event.php must have 1 inline D3 list');
    assert.deepStrictEqual(php[0], D3);
  },

  'D3 copies hold no paid marker (named exception, specs/016 scenario 3)'() {
    PAID_MARKERS.forEach((key) => assert.ok(!D3.includes(key), key + ' must stay out of D3'));
    D3.forEach((key) => assert.ok(PHP_CLICK_IDS.includes(key), key + ' must be a canonical click ID'));
  },

  'WhatsApp ref store captures the click IDs outside D3, and omits paid markers'() {
    // class-whatsapp-ref-store.php, the `elseif` that fills snapshot click_ids: D3 plus this list.
    const line = REF_STORE_PHP.match(/self::SELECTABLE_CLICK_IDS, true \) \|\| in_array\( \$key, array\(([^)]*)\)/);
    assert.ok(line, 'ref store extra click-id list must exist');
    const outsideD3 = JS_CLICK_IDS.filter((key) => !D3.includes(key) && !PAID_MARKERS.includes(key));
    assert.deepStrictEqual(quoted(line[1]), outsideD3);
    // Named exception: the ref store snapshot has no paid markers. #231 (bfeb469) did not touch this
    // file; specs/016 keeps markers out of selection but is silent on the snapshot.
    const snapshotKeys = D3.concat(quoted(line[1]));
    PAID_MARKERS.forEach((key) => assert.ok(!snapshotKeys.includes(key), key + ' is now in the ref store snapshot: update this exception'));
  },

  'events script allowlists hold only known click IDs, and omit a named set'() {
    const universe = new Set(JS_CLICK_IDS.concat(['sc_click_id']));
    const clickIdsIn = (list) => sorted([...new Set(list.map((key) => key.replace(/^(ft|lt)_/, '')).filter((key) => universe.has(key)))]);
    const allowBody = EVENTS_JS.match(/const allow = \[([\s\S]*?)\];/);
    const keysBody = EVENTS_JS.match(/const allowedKeys = \[([\s\S]*?)\];/);
    assert.ok(allowBody && keysBody, 'events allowlists must exist');
    // Named exception: both allowlists carry the D3 click IDs and sc_click_id only. They omit the
    // other click IDs and the paid markers. #231 (bfeb469) did not edit clicutcl-events.js and
    // specs/016 does not mention these lists, so this is not recorded as a decision.
    const expected = sorted(D3.concat(['sc_click_id']));
    assert.deepStrictEqual(clickIdsIn(quoted(allowBody[1])), expected, 'sanitizeAttribution allow list');
    assert.deepStrictEqual(clickIdsIn(quoted(keysBody[1])), sorted(D3), 'allowedKeys list');
  },
};

let failed = 0;
for (const [name, run] of Object.entries(tests)) {
  try {
    run();
    console.log('ok - ' + name);
  } catch (error) {
    failed += 1;
    console.log('not ok - ' + name + '\n  ' + String(error && error.message).split('\n').join('\n  '));
  }
}
if (failed) {
  console.error(failed + ' click-id parity check(s) failed.');
  process.exit(1);
}
console.log('Click-id parity checks passed.');
