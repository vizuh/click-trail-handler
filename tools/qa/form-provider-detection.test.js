// Per-platform form capture switch in the browser events script.
//
// Runs the real events script in a vm against the opening tags each form plugin renders, and
// asserts that focusing and submitting a form pushes `form_start` / `form_submit_attempt` while
// the platform is on, and pushes nothing while it is off. The key list for `disabledForms` is read
// from disabled_form_capture_providers() in includes/class-clicutcl-core.php.
const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const root = path.join(__dirname, '..', '..');
const source = fs.readFileSync(path.join(root, 'assets/js/clicutcl-events.js'), 'utf8');
const core = fs.readFileSync(path.join(root, 'includes/class-clicutcl-core.php'), 'utf8');

const phpMap = /function disabled_form_capture_providers\(\)[\s\S]*?\$slugs\s*=\s*array\(([\s\S]*?)\);/.exec(core)[1];
const SLUG_TO_KEY = {};
for (const [, key, slug] of phpMap.matchAll(/'([a-z0-9_]+)'\s*=>\s*'([a-z0-9_-]+)'/g)) SLUG_TO_KEY[slug] = key;

// Opening tags from the outermost relevant element to the <form>, as rendered by the plugin.
const PLATFORMS = [
  // contact-form-7 6.2.6 includes/contact-form.php:586, :607
  ['contact-form-7', 'cf7', '<div class="wpcf7 no-js" id="wpcf7-f12-p3-o1"><form action="/#wpcf7-f12-p3-o1" method="post" class="wpcf7-form init" aria-label="Contact form" novalidate="novalidate" data-status="init">'],
  // Elementor Pro (not on WordPress.org; class name as the existing detection has it)
  ['elementor_forms', 'elementor_forms', '<div class="elementor-element elementor-widget elementor-widget-form"><form class="elementor-form" method="post" name="New Form">'],
  // everest-forms 3.7.1 includes/shortcodes/class-evf-shortcode-form.php:1255, :1329
  ['everestforms', 'everest_forms', '<div class="evf-container default" id="evf-7"><form id="evf-form-7" class="everest-form" data-formid="7" data-ajax_submission="0" method="post" enctype="multipart/form-data" action="/">'],
  // fluentform 7.0.1 app/Services/FormBuilder/FormBuilder.php:64, :168
  ['fluentform', 'fluent_forms', "<div class='fluentform ff-default fluentform_wrapper_3 ffs_default_wrap'><form data-form_id=\"3\" id=\"fluentform_3\" class=\"frm-fluent-form fluent_form_3 ff-el-form-top ff_form_instance_3_1 ffs_default\" data-form_instance=\"ff_form_instance_3_1\" method=\"POST\">"],
  // formidable 7.3 classes/views/frm-entries/new.php:19
  ['formidable', 'formidable', '<div class="frm_forms with_frm_style frm_style_formidable-style" id="frm_form_2_container"><form enctype="multipart/form-data" method="post" class="frm-show-form  " id="form_contact-form">'],
  // forminator 1.59.1 library/render/class-render-form.php:503
  ['forminator', 'forminator', '<form id="forminator-module-9" class="forminator-ui forminator-custom-form forminator-custom-form-9 forminator-design--default forminator-enclosed " method="post" data-forminator-render="0" data-form-id="9">'],
  // forminator 1.59.1 library/render/class-render-form.php:623 (placeholder of an AJAX-loaded form)
  ['forminator', 'forminator', '<form id="forminator-module-9" class="forminator-custom-form forminator-custom-form-9" method="post" data-forminator-render="0" data-uid="a1">'],
  // forminator 1.59.1 library/modules/polls/front/front-render.php:983
  ['forminator', 'forminator', '<form id="forminator-module-4" class="forminator-ui forminator-poll forminator-poll-4 forminator-design--default" method="post">'],
  // Gravity Forms, as rendered on docs.gravityforms.com/gform_form_tag/: the <form> has no class
  ['gravityforms', 'gravity_forms', "<div class='gf_browser_chrome gform_wrapper gravity-theme gform-theme--no-framework' data-form-index='0' id='gform_wrapper_1'><form method='post' enctype='multipart/form-data' target='gform_ajax_frame_1' id='gform_1' action='/' data-formid='1' novalidate>"],
  // jetformbuilder 3.6.9.2 includes/blocks/render/form-builder.php
  ['jetformbuilder', 'jetformbuilder', '<form class="jet-form-builder layout-column submit-type-ajax" action="/?jet_form_builder_submit=submit" method="POST" data-form-id="21" data-layout="column" enctype="multipart/form-data" novalidate>'],
  // kadence-blocks 3.9.5 includes/blocks/class-kadence-blocks-advanced-form-block.php:422, :453
  ['kadence_forms', 'kadence_forms', '<div class="wp-block-kadence-advanced-form wp-block-kadence-advanced-form5_a-b kb-form-basic-style"><form id="kb-adv-form-5_a-b" class="kb-advanced-form" method="post">'],
  // kadence-blocks 3.9.5 dist/blocks-form.js (save of the older Form block)
  ['kadence_forms', 'kadence_forms', '<div class="wp-block-kadence-form kadence-form-5_a-b kb-form-wrap"><form class="kb-form" action="" method="post">'],
  // metform 4.4.0 core/form-builder/rendering/form-renderer.php:65; same class in utils/util.php
  ['metform', 'metform', '<div id="metform-wrap-8-1" class="mf-form-wrapper mfb-form" data-metform-form="8" data-form-id="8"><form class="metform-form-content" method="post" enctype="multipart/form-data" novalidate>'],
  // ninja-forms 3.16.4 includes/Templates/display-form-container.html.php:13, app-layout.html:9,
  // form-layout.html:2: the <form> has no attributes at all
  ['ninjaforms', 'ninja_forms', '<div id="nf-form-1-cont" class="nf-form-cont" aria-live="polite" role="form"><div class="nf-form-wrap ninja-forms-form-wrap"><div class="nf-form-layout"><form>'],
  // sureforms 2.14.7 inc/generate-form-markup.php:983
  ['sureforms', 'sureforms', '<div class="srfm-form-container srfm-form-container-5"><form method="post" enctype="multipart/form-data" id="srfm-form-5" class="srfm-form " form-id="5" after-submission="reset">'],
  // wpforms-lite 2.0.6 src/Frontend/Frontend.php:283, :327
  ['wpforms', 'wpforms', '<div class="wpforms-container wpforms-container-full" id="wpforms-6"><form id="wpforms-form-6" class="wpforms-validate wpforms-form wpforms-ajax-form" data-formid="6" method="post" enctype="multipart/form-data">'],
];

// Forms of themes and other plugins whose class only resembles one of the names above.
const UNRELATED = [
  '<form class="search-form" role="search" method="get">',
  '<div class="wp-block-kadence-search"><form class="kb-search-form" role="search" method="get">',
  '<div class="elementor-widget-search"><form class="elementor-search-form" role="search">',
  '<form class="bookingform">',
  '<form class="mailingform newsletter">',
  '<form class="everest-theme-form">',
  '<form class="jet-form jet-form-builder-lookalike">',
  '<form class="platform-form metform">',
  '<form class="kb-form-search">',
  '<form class="srfm-formatted">',
  '<form class="contact-form wp-block-form form">',
  '<form class="woocommerce-form woocommerce-form-login login">',
  '<form>',
];

class Bus {
  constructor() { this.listeners = Object.create(null); }
  addEventListener(type, fn) { if (typeof fn === 'function') (this.listeners[type] || (this.listeners[type] = [])).push(fn); }
  removeEventListener() {}
  dispatchEvent(event) { (this.listeners[event.type] || []).slice().forEach((fn) => fn.call(this, event)); return true; }
}

class FakeStorage {
  constructor() { this.values = Object.create(null); }
  getItem(key) { return key in this.values ? this.values[key] : null; }
  setItem(key, value) { this.values[key] = String(value); }
  removeItem(key) { delete this.values[key]; }
  key(index) { return Object.keys(this.values)[index] || null; }
  get length() { return Object.keys(this.values).length; }
}

class El {
  constructor(tag, attrs, parent) { this.tagName = tag.toUpperCase(); this.attrs = attrs; this.parent = parent; }
  get className() { return this.attrs.class || ''; }
  get dataset() {
    const out = {};
    Object.keys(this.attrs).filter((name) => name.startsWith('data-')).forEach((name) => {
      out[name.slice(5).replace(/-([a-z])/g, (all, letter) => letter.toUpperCase())] = this.attrs[name];
    });
    return out;
  }
  getAttribute(name) { return name in this.attrs ? this.attrs[name] : null; }
  hasAttribute(name) { return name in this.attrs; }
  matches(selector) {
    if (/^[a-z]+$/.test(selector)) return this.tagName === selector.toUpperCase();
    assert.match(selector, /^\.[\w-]+$/, 'the test DOM knows tag and single-class selectors only');
    return this.className.split(/\s+/).includes(selector.slice(1));
  }
  closest(selector) {
    for (let node = this; node; node = node.parent) if (node.matches(selector)) return node;
    return null;
  }
}

/** An input inside the element chain described by the opening tags. */
function inputIn(tags) {
  let node = null;
  for (const [, tag, rest] of tags.matchAll(/<([a-z]+)((?:\s+[\w-]+(?:=(?:"[^"]*"|'[^']*'))?)*)\s*>/g)) {
    const attrs = {};
    for (const [, name, dq, sq] of rest.matchAll(/([\w-]+)(?:=(?:"([^"]*)"|'([^']*)'))?/g)) attrs[name] = dq !== undefined ? dq : (sq || '');
    node = new El(tag, attrs, node);
  }
  assert.ok(node && node.tagName === 'FORM', 'markup must end with a form: ' + tags);
  return new El('input', { type: 'text' }, node);
}

function use(tags, disabledForms) {
  const document = Object.assign(new Bus(), {
    readyState: 'complete', referrer: '', title: 'Contact', cookie: '',
    querySelectorAll: () => [], querySelector: () => null,
  });
  const window = Object.assign(new Bus(), {
    document,
    location: { href: 'https://example.test/contact', search: '', protocol: 'https:', hostname: 'example.test', origin: 'https://example.test', pathname: '/contact' },
    navigator: { userAgent: 'Mozilla/5.0', maxTouchPoints: 0 },
    innerWidth: 1280, innerHeight: 800,
    crypto: require('crypto').webcrypto,
    localStorage: new FakeStorage(), sessionStorage: new FakeStorage(),
    dataLayer: [],
    console: { log() {}, warn() {}, error() {} },
    setTimeout: () => 0, clearTimeout() {},
    URL, URLSearchParams,
    clicutclEventsConfig: { enabled: true, disabledForms },
    ClickTrailConsent: { isResolved: () => true, isGranted: () => true, getState: () => ({ marketing: true, analytics: true }) },
  });
  window.window = window;
  vm.runInContext(source, vm.createContext(window), { filename: 'clicutcl-events.js' });

  const input = inputIn(tags);
  document.dispatchEvent({ type: 'focusin', target: input });
  document.dispatchEvent({ type: 'submit', target: input.closest('form') });
  const events = window.dataLayer.filter((entry) => ['form_start', 'form_submit_attempt'].includes(entry.event));
  events.submitSeen = window.sessionStorage.getItem('ct_form_submit_seen');
  return events;
}

const names = (events) => events.map((entry) => entry.event);
const providers = (events) => [...new Set(events.map((entry) => entry.lead_context.provider))];
const BOTH = ['form_start', 'form_submit_attempt'];
const allKeys = Object.values(SLUG_TO_KEY);
const tests = {
  'the PHP map names the 13 platforms this file has markup for'() {
    const expected = {};
    PLATFORMS.forEach(([slug, key]) => { expected[slug] = key; });
    assert.strictEqual(Object.keys(expected).length, 13);
    assert.deepStrictEqual(
      Object.entries(SLUG_TO_KEY).sort(),
      Object.entries(expected).sort()
    );
  },
};

PLATFORMS.forEach(([slug, key, tags], index) => {
  const label = slug + ' (' + index + ')';
  tests[label + ': on, both events are pushed with the provider name'] = () => {
    const events = use(tags, []);
    assert.deepStrictEqual(names(events), BOTH);
    assert.deepStrictEqual(providers(events), [key]);
  };
  tests[label + ': off, nothing is pushed'] = () => {
    const events = use(tags, [SLUG_TO_KEY[slug] || key]);
    assert.deepStrictEqual(names(events), []);
    // Without the marker, `thank_you_lead = fallback` would count the submit as a lead after all.
    assert.strictEqual(events.submitSeen, '1', 'the tab remembers that a form was submitted');
  };
  tests[label + ': still pushed when only the other platforms are off'] = () => {
    assert.deepStrictEqual(names(use(tags, allKeys.filter((other) => other !== key))), BOTH);
  };
});

UNRELATED.forEach((tags) => {
  tests['unrelated form keeps an empty provider with every platform off: ' + tags] = () => {
    const events = use(tags, allKeys);
    assert.deepStrictEqual(names(events), BOTH);
    assert.deepStrictEqual(providers(events), ['']);
  };
});

tests['data-form-provider on the form still wins over the detected name'] = () => {
  assert.deepStrictEqual(providers(use('<form class="wpforms-form" data-form-provider="custom">', [])), ['custom']);
};

let failed = 0;
Object.entries(tests).forEach(([name, run]) => {
  try {
    run();
    console.log('ok   ' + name);
  } catch (error) {
    failed += 1;
    console.error('FAIL ' + name + '\n' + (error && error.message ? error.message : error));
  }
});
if (failed) {
  console.error(failed + ' form provider detection check(s) failed.');
  process.exit(1);
}
console.log('Form provider detection checks passed.');
