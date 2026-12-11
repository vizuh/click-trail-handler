// Abilities API switch in the settings app (spec 048 FR-022 to FR-025, FR-043).
//
// Source contract over assets/js/admin-settings-app.js, includes/admin/class-admin.php,
// includes/tracking/class-settings.php and uninstall.php: the switch lives in its own visible
// card on the Delivery tab, is off by default, names what it opens without "MCP" or "AI client",
// links to ABILITIES.md on GitHub, and the PHP side maps and resets the same flag.
const assert = require('assert');
const fs = require('fs');
const path = require('path');

const ROOT = path.join(__dirname, '..', '..');
const read = (file) => fs.readFileSync(path.join(ROOT, file), 'utf8');

const JS = read('assets/js/admin-settings-app.js');
const ADMIN = read('includes/admin/class-admin.php');
const SETTINGS = read('includes/tracking/class-settings.php');
const UNINSTALL = read('uninstall.php');

const FIELD = 'delivery.agents.abilities_enabled';
const LABEL = 'Allow remote read-only access through the WordPress Abilities API';
const DOC_URL = 'https://github.com/vizuh/click-trail-handler/blob/main/docs/reference/ABILITIES.md';

// The source of the el(AppCard, { ... }, [ ... ]) call that carries the given sectionId: from the
// `el(AppCard` before it to the bracket that closes the call.
function cardSource(sectionId) {
  const marker = "sectionId: '" + sectionId + "'";
  const at = JS.indexOf(marker);
  assert.notStrictEqual(at, -1, 'card ' + sectionId + ' exists');
  const start = JS.lastIndexOf('el(AppCard', at);
  assert.notStrictEqual(start, -1, 'card ' + sectionId + ' is an AppCard');
  let depth = 0;
  for (let i = start + 2; i < JS.length; i++) {
    const c = JS[i];
    if (c === '(') depth++;
    if (c === ')') {
      depth--;
      if (depth === 0) return JS.slice(start, i + 1);
    }
  }
  throw new Error('unbalanced card ' + sectionId);
}

function propsOf(card) {
  return card.slice(0, card.indexOf('}, ['));
}

const tests = [];
const test = (name, fn) => tests.push([name, fn]);

test('the field occurs once, inside the delivery-agents card', () => {
  assert.strictEqual(JS.split("'" + FIELD + "'").length - 1, 1);
  assert.ok(cardSource('delivery-agents').includes("'" + FIELD + "'"));
});

test('the card is neither collapsible nor collapsed', () => {
  const props = propsOf(cardSource('delivery-agents'));
  assert.ok(!/collapsible/.test(props), props);
  assert.ok(!/collapsed/.test(props), props);
  assert.ok(props.includes("__('Automation & agent access', 'click-trail-handler')"));
});

test('the field is not in the delivery-advanced card, and that card comes after the new one', () => {
  assert.ok(!cardSource('delivery-advanced').includes(FIELD));
  assert.ok(JS.indexOf('renderDeliveryAgents(),') < JS.indexOf("key: 'delivery-advanced'"));
  assert.ok(JS.indexOf('renderDeliveryAgents(),') > JS.indexOf('renderDeliveryHealth(),'));
});

test('the card holds one control: the toggle, disabled without the Abilities API', () => {
  const card = cardSource('delivery-agents');
  assert.strictEqual((card.match(/render(Toggle|Text|Textarea|Select)\(/g) || []).length, 1);
  assert.ok(card.includes('{ disabled: !abilitiesApiAvailable }'));
  assert.ok(JS.includes('!!(config.environment && config.environment.abilities_api)'));
  assert.ok(card.includes("__('Requires WordPress 6.9 or later. WP-CLI commands (wp clicktrail …) work on this site.', 'click-trail-handler')"));
});

test('the label is the FR-025 label', () => {
  assert.ok(cardSource('delivery-agents').includes("__('" + LABEL + "', 'click-trail-handler')"));
});

test('the card text states what the switch opens and never says MCP or AI client', () => {
  const card = cardSource('delivery-agents');
  assert.ok(!/MCP/.test(card));
  assert.ok(!/AI client/i.test(card));
  for (const phrase of [
    'Off by default.',
    'any logged-in user can see that these read-only operations exist',
    'only administrators can run them',
    'Nothing can be changed through them.',
    'never secrets or visitor IDs',
    'work whether this is on or off',
    'every Application Password of every administrator',
    'other plugins on this site that use the Abilities API',
    'leaves the site for the agent host and its model provider',
    'include_order_id',
    'Uninstalling ClickTrail with data preserved turns this off again.',
  ]) {
    assert.ok(card.includes(phrase), phrase);
  }
});

test('the link opens the GitHub copy of ABILITIES.md with rel noopener noreferrer', () => {
  const card = cardSource('delivery-agents');
  assert.ok(card.includes("href: '" + DOC_URL + "'"));
  assert.ok(card.includes("rel: 'noopener noreferrer'"));
  assert.ok(card.includes("target: '_blank'"));
});

test('both PHP mappings name the key and the settings config reports the Abilities API', () => {
  assert.ok(/'agents'\s*=>\s*array\(\s*'abilities_enabled'\s*=>\s*! empty\( \$feature_flags\['abilities_enabled'\] \) \? 1 : 0,/.test(ADMIN));
  assert.ok(ADMIN.includes("'abilities_enabled'             => array( $delivery_agents, 'abilities_enabled', ! empty( $delivery_agents['abilities_enabled'] ) ? 1 : 0 ),"));
  assert.ok(ADMIN.includes("'abilities_api' => Registrar::available(),"));
  assert.ok(!ADMIN.includes("'abilities_api' => function_exists("), 'the toggle must use the registrar answer, not a bare function_exists check');
});

test('the flag defaults to off', () => {
  assert.ok(/'abilities_enabled'\s*=>\s*0,/.test(SETTINGS));
});

test('a preserve-data uninstall resets the flag', () => {
  assert.ok(UNINSTALL.includes("$clicutcl_tracking['feature_flags']['abilities_enabled'] = 0;"));
});

let failed = 0;
for (const [name, fn] of tests) {
  try {
    fn();
    console.log('ok - ' + name);
  } catch (e) {
    failed++;
    console.log('not ok - ' + name + '\n  ' + String(e.message).split('\n').join('\n  '));
  }
}
console.log(tests.length - failed + '/' + tests.length + ' abilities-exposure-toggle checks passed');
process.exit(failed ? 1 : 0);
