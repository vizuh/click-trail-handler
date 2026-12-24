// Click-id, alias and identifier list parity between the browser scripts and PHP.
//
// These lists are written out by hand in several files. This test reads each one as text (no
// script is run) and compares them, so a key added on one side only fails here. Differences that
// are on purpose are named below, each with where it is decided; any other difference fails. A
// difference marked "unexplained" is pinned as it is today, with no recorded reason found.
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

// ---------------------------------------------------------------------------------------------
// The other hand-written copies. Each one is compared with JS_CLICK_IDS (every captured click ID
// and paid marker), so a new captured key fails here for every list until it is added to that list
// or named in its `omits`. `extras` are keys the list holds that are not captured names. Sources
// are found by function or constant name; a missing or ambiguous anchor fails. The order of the
// priority lists (oneClickId, the Gravity Forms merge tag) is not checked.

// Captured, but never selected (docs/architecture/DATA-MODEL.md, D3).
const NEVER_SELECTED = ['rdt_cid', 'pin_cid', 'snap_cid', 'mc_cid', 'mc_eid', 'dclid'];

// Keys in the mixed lists that are no click IDs. Everything else in a list is compared, so an
// unknown key fails too.
const TOUCH_FIELDS = phpList(PROVIDER_PHP, 'TOUCH_FIELDS');
const NOT_CLICK_IDS = new Set([
  ...TOUCH_FIELDS,
  ...phpList(PROVIDER_PHP, 'BROWSER_IDENTIFIER_FIELDS'),
  'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content',
  'landing_page', 'referrer', 'touch_timestamp', 'source_summary', 'session_count', 'visitor_id', 'trail_id',
  'campaign_id', 'adgroup_id', 'ad_id', 'target_id',
]);
const withoutPrefix = (list, prefix) => list.map((key) => {
  assert.ok(key.startsWith(prefix), key + ' must start with ' + prefix);
  return key.slice(prefix.length);
});
const unprefixed = (list) => list.filter((key) => !/^(ft|lt)_/.test(key));
const ofTouch = (list, touch) => withoutPrefix(list.filter((key) => key.startsWith(touch + '_')), touch + '_');
const LEVELS = [
  ['top level', unprefixed],
  ['ft_', (list) => ofTouch(list, 'ft')],
  ['lt_', (list) => ofTouch(list, 'lt')],
];

// The text of one function: from its only `start` to the first `end` after it.
function body(file, start, end) {
  const parts = read(file).split(start);
  assert.strictEqual(parts.length, 2, file + ' must have exactly one "' + start + '"; update the anchor in this test');
  const stop = parts[1].indexOf(end);
  assert.ok(stop > 0, file + ': end of "' + start + '" not found; update the anchor in this test');
  return parts[1].slice(0, stop);
}
const jsMethod = (name) => body('assets/js/clicutcl-attribution.js', '\n        ' + name + ': function (', '\n        },');
const phpMethod = (file, name) => body(file, 'function ' + name + '(', '\n\t}\n');

function only(text, pattern, label) {
  const found = [...text.matchAll(pattern)];
  assert.strictEqual(found.length, 1, label + ' must match exactly once, found ' + found.length + '; update the anchor in this test');
  return found[0][1];
}

const TOKEN_TRAIT = 'includes/api/traits/trait-tracking-controller-attribution-token.php';
const signAllowlist = () => quoted(only(phpMethod(TOKEN_TRAIT, 'sanitize_attribution_token_data'), /\$allowed_keys = array\(([^)]*)\);/g, 'sign allowlist'));
const decoratorKeys = () => quoted(only(jsMethod('decorateUrl'), /const keys = \[([^\]]*)\];/g, 'decorateUrl keys'));
const oneClickIdOrder = () => quoted(only(jsMethod('oneClickId'), /: \[(\s*'[^\]]*)\];/g, 'oneClickId order'));
const calendlyStampKeys = () => only(phpMethod('includes/tracking/webhooks/class-calendlywebhookadapter.php', 'parse_stamp'), /\$keys = '([^']+)';/g, 'Calendly stamp keys').split('|');
const unique = (list) => [...new Set(list)];

const COPIES = {
  // Paid markers: specs/016 (out of scope) and specs/012 research R12 keep them out of the token.
  'token payload, buildToken()': {
    list: () => {
      const touch = ['ft_', 'lt_'].flatMap((prefix) => TOUCH_FIELDS.map((field) => prefix + field));
      return quoted(only(jsMethod('buildToken'), /const allow = \[([^\]]*)\];/g, 'buildToken allow')).filter((key) => !touch.includes(key));
    },
    omits: PAID_MARKERS,
  },

  // Cross-domain token difference, docs/guides/CODE-QUALITY.md section 5: buildToken() sends these
  // six and the PHP allowlist drops them. The extras are the Snapchat aliases, folded into sccid.
  ...Object.fromEntries(LEVELS.map(([label, pick]) => ['token sign allowlist, ' + label, {
    list: () => pick(signAllowlist()),
    omits: NEVER_SELECTED.concat(PAID_MARKERS),
    extras: ['sc_click_id', 'ScCid'],
  }])),

  // Runs on what the sign allowlist above let through, so the same keys are absent.
  'token normalize, normalize_click_ids_for_token()': {
    list: () => quoted(only(phpMethod(TOKEN_TRAIT, 'normalize_click_ids_for_token'), /\$keys = array\(([^)]*)\);/g, 'token normalize keys')),
    omits: NEVER_SELECTED.concat(PAID_MARKERS),
  },

  // Links carry Snapchat's own parameter name (see decorateEmbedUrl). Paid markers: specs/016 (out
  // of scope) and specs/012 research R12 keep them off outbound links.
  'link decoration, decorateUrl() keys': {
    list: decoratorKeys,
    omits: ['sccid'].concat(PAID_MARKERS),
    extras: ['ScCid'],
  },
  'link decoration, decorateUrl() click-ID check': {
    list: () => quoted(only(jsMethod('decorateUrl'), /if \(\[([^\]]*)\]\.includes\(k\)\)/g, 'decorateUrl click-ID check')),
    omits: ['sccid'].concat(PAID_MARKERS),
    extras: ['ScCid'],
  },

  // The fixed order for payloads saved before the D3 selection (1.10.5), as documented in
  // docs/reference/INTEGRATIONS.md, "Calendly booking handoff". Paid markers: specs/016 FR-004.
  // The document lists the order but gives no reason for leaving out sccid and epik (both in D3),
  // nor the never-selected IDs other than dclid: unexplained.
  'one click ID without a selection, oneClickId()': {
    list: oneClickIdOrder,
    omits: ['sccid', 'epik', 'rdt_cid', 'pin_cid', 'snap_cid', 'mc_cid', 'mc_eid'].concat(PAID_MARKERS),
  },

  // The webhook parses what the stamp can carry: a D3 selection, or the oneClickId() order above,
  // which adds dclid (INTEGRATIONS.md, same section). Paid markers: specs/016 FR-004.
  'Calendly stamp, parse_stamp()': {
    list: calendlyStampKeys,
    omits: NEVER_SELECTED.filter((key) => key !== 'dclid').concat(PAID_MARKERS),
  },

  // No server event or adapter reads the six (docs/guides/CODE-QUALITY.md section 6, #290). Paid
  // markers are not click IDs for EventV2 (specs/016 plan, Summary).
  'server events, EventV2::normalize_click_ids()': {
    list: () => quoted(only(phpMethod('includes/tracking/class-eventv2.php', 'normalize_click_ids'), /\$keys = array\(([^)]*)\);/g, 'EventV2 keys')),
    omits: NEVER_SELECTED.concat(PAID_MARKERS),
  },

  // Same reason for the six as above. Paid markers: unexplained (#231 did not touch this script).
  ...Object.fromEntries(LEVELS.map(([label, pick]) => ['browser events, sanitizeAttribution() ' + label, {
    list: () => pick(quoted(only(EVENTS_JS, /const allow = \[([^\]]*)\];/g, 'events allow'))),
    omits: NEVER_SELECTED.concat(PAID_MARKERS),
    extras: ['sc_click_id'],
  }])),

  // The two user_data lists. Paid markers: specs/016 plan, Summary (Woo click-ID paths). The six
  // never-selected IDs: unexplained.
  'Woo browser user_data, allowedKeys': {
    list: () => quoted(only(EVENTS_JS, /const allowedKeys = \[([^\]]*)\];/g, 'events allowedKeys')),
    omits: NEVER_SELECTED.concat(PAID_MARKERS),
  },
  'WooCommerce purchase user_data': {
    list: () => quoted(only(phpMethod('includes/integrations/class-woocommerce.php', 'build_purchase_datalayer_user_data'), /foreach \( array\(([^)]*'gclid'[^)]*)\)/g, 'Woo user_data keys')),
    omits: NEVER_SELECTED.concat(PAID_MARKERS),
  },

  // Merged with get_field_mapping(), which is what covers the paid markers (specs/016 plan,
  // Summary). This list alone does not cover them, so uninstall.php, which has no autoloader, loads
  // Attribution_Provider before the order purges (pinned by tests/unit/UninstallOrderMetaTest.php).
  'Woo order privacy, FALLBACK_ATTRIBUTION_META_KEYS': {
    list: () => withoutPrefix(phpList(read('includes/privacy/class-woo-order-privacy.php'), 'FALLBACK_ATTRIBUTION_META_KEYS'), '_clicutcl_'),
    omits: PAID_MARKERS,
    extras: ['sc_click_id'],
  },

  // Every captured key is stripped, so nothing is omitted. The extras are the other Snapchat
  // parameter names that reach a URL. Behaviour: tests/unit/CanonicalTrackingParamsTest.php.
  'canonical URL clean-up, clicutcl_strip_tracking_params_from_url()': {
    list: () => quoted(only(body('includes/clicutcl-canonical.php', 'function clicutcl_strip_tracking_params_from_url(', '\n}\n'), /\$tracking_keys = array\(([^)]*)\);/g, 'canonical tracking keys')),
    omits: [],
    extras: ['ScCid', 'sc_click_id'],
  },

  // Paid markers are not click IDs outside the browser store (specs/016 plan, Summary).
  'readiness analyzer, CLICK_ID_SIGNALS': {
    list: () => {
      const block = only(read('includes/Intelligence/class-attribution-readiness-analyzer.php'), /const CLICK_ID_SIGNALS = array\(([\s\S]*?)\n\t\);/g, 'CLICK_ID_SIGNALS');
      return [...block.matchAll(/'([^']+)'\s*=> array\(/g)].map((m) => m[1]);
    },
    omits: PAID_MARKERS,
  },

  // gad_campaignid alone is no signal (specs/016 spec, scenario 4). hs_cta and pi_u are HubSpot and
  // Pardot URL parameters, not captured IDs; the PHP side reads them without $has().
  'channel rules, resolveChannelLabel()': {
    list: () => unique([...body('assets/js/clicutcl-attribution.js', 'function resolveChannelLabel(', '\n    }\n').matchAll(/params\.(\w+)/g)].map((m) => m[1])),
    omits: ['gad_campaignid'],
    extras: ['hs_cta', 'pi_u'],
  },
  'channel rules, Gf_Channel_Resolver::resolve()': {
    list: () => unique([...phpMethod('includes/integrations/forms/class-gf-channel-resolver.php', 'resolve').matchAll(/\$has\( '([^']+)' \)/g)].map((m) => m[1])),
    omits: ['gad_campaignid'],
  },

  // The list was set in docs/PLAN-gf-attribution-update.md (Phase 3) without a reason for the
  // click IDs it leaves out: unexplained.
  'Gravity Forms {clicutcl_click_id}, CLICK_ID_META_KEYS': {
    list: () => withoutPrefix(phpList(read('includes/integrations/forms/class-gf-merge-tags.php'), 'CLICK_ID_META_KEYS'), 'ct_'),
    omits: ['fbclid', 'wbraid', 'gbraid', 'twclid', 'sccid', 'epik', 'mc_eid', 'dclid'].concat(PAID_MARKERS),
  },

  // Labels only: humanize_key() builds a label for any key not listed.
  'Ninja Forms labels, FIELD_LABELS': {
    list: () => Object.keys(phpMap(read('includes/integrations/forms/class-ninja-forms-submission-extra-handler.php'), 'FIELD_LABELS')).map((key) => key.replace(/^(ft|lt)_/, '')),
    omits: ['wbraid', 'gbraid'].concat(NEVER_SELECTED, PAID_MARKERS),
  },

  // Labels only: the loop runs over get_click_id_fields() and shows the raw key without a label.
  'WooCommerce order box labels, $click_id_labels': {
    list: () => [...only(phpMethod('includes/admin/class-clicutcl-woocommerce-admin.php', 'render_attribution_meta_box'), /\$click_id_labels = array\(([\s\S]*?)\n\t\t\);/g, 'click_id_labels').matchAll(/'([^']+)'\s*=>/g)].map((m) => m[1]),
    omits: ['msclkid', 'ttclid', 'wbraid', 'gbraid', 'twclid', 'sccid', 'epik'].concat(NEVER_SELECTED, PAID_MARKERS),
  },

  // A deliberately short set: specs/027-one-click-field-setup/spec.md, FR-002.
  'one-click form fields, STANDARD_KEYS': {
    list: () => unprefixed(phpList(read('includes/admin/class-form-field-connector.php'), 'STANDARD_KEYS')),
    omits: ['ttclid', 'wbraid', 'gbraid', 'twclid', 'li_fat_id', 'sccid', 'epik'].concat(NEVER_SELECTED, PAID_MARKERS),
  },
};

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

  'the Calendly webhook parses every click ID the stamp can carry'() {
    assert.deepStrictEqual(sorted(calendlyStampKeys()), sorted(unique(D3.concat(oneClickIdOrder()))));
  },

  'the Woo order box paid markers match PHP PAID_MARKER_FIELDS'() {
    assert.deepStrictEqual(phpList(read('includes/admin/class-clicutcl-woocommerce-admin.php'), 'MARKER_FIELDS'), PAID_MARKERS);
  },
};

for (const [name, { list, omits, extras = [] }] of Object.entries(COPIES)) {
  tests['copy: ' + name] = () => {
    omits.forEach((key) => assert.ok(JS_CLICK_IDS.includes(key), 'exception for ' + key + ', which is no captured key'));
    const expected = JS_CLICK_IDS.filter((key) => !omits.includes(key)).concat(extras);
    assert.deepStrictEqual(sorted(list().filter((key) => !NOT_CLICK_IDS.has(key))), sorted(expected));
  };
}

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
