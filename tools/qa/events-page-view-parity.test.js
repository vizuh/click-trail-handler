// Events-script parity with ct_page_view on one page.
//
// Runs the real attribution and events scripts in one vm page and compares what the events
// script reports (dataLayer push and the server copy posted to the batch route) with the
// ct_page_view push of the same page. The marketing_trail landing page and referrer are the
// stored touch's (docs/reference/MARKETING-TRAIL-ENVELOPE.md); without a stored touch both
// scripts fall back to the current path and the redacted browser referrer.
const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const ROOT = path.join(__dirname, '..', '..');
const SOURCE = fs.readFileSync(path.join(ROOT, 'assets/js/clicutcl-attribution.js'), 'utf8');
const EVENTS_SOURCE = fs.readFileSync(path.join(ROOT, 'assets/js/clicutcl-events.js'), 'utf8');
const BASE = 'https://shop.example.test';
const EVENTS_CONFIG = { enabled: true, transportEnabled: true, eventsBatchUrl: BASE + '/wp-json/clicutcl/v2/events/batch', eventsToken: 'tok', iframeOrigins: [] };

// The visitor landed on /landing/ from a Google ad, then moved on to /quote/.
const GOOGLE_LANDING = BASE + '/landing/?utm_source=google&utm_medium=cpc';
const GOOGLE_TOUCH = {
  ft_source: 'google', ft_medium: 'cpc', ft_landing_page: GOOGLE_LANDING, ft_referrer: 'https://www.google.com/',
  lt_source: 'google', lt_medium: 'cpc', lt_landing_page: GOOGLE_LANDING, lt_referrer: 'https://www.google.com/',
};

function phpSensitiveKeys() {
  const php = fs.readFileSync(path.join(ROOT, 'includes/Core/class-attribution-provider.php'), 'utf8');
  const match = php.match(/const SENSITIVE_QUERY_KEYS = array\(([\s\S]*?)\);/);
  assert.ok(match, 'Attribution_Provider::SENSITIVE_QUERY_KEYS must exist');
  return [...match[1].matchAll(/'([^']+)'/g)].map((m) => m[1]);
}

// `stored` goes into the attribution cookie; `serverEvents` is the queue the events script
// pushes at start (window.clicutclServerEvents); `attribution: false` loads the events script alone.
function boot({ url, referrer = '', stored = null, serverEvents = [], attribution = true }) {
  const jar = Object.create(null);
  const sent = [];
  const listeners = { document: Object.create(null), window: Object.create(null) };
  const bus = (name) => ({
    addEventListener(type, fn) { if (typeof fn === 'function') (listeners[name][type] = listeners[name][type] || []).push(fn); },
    removeEventListener() {},
    dispatchEvent(event) { (listeners[name][event.type] || []).slice().forEach((fn) => fn(event)); return true; },
  });
  if (stored) jar.attribution = encodeURIComponent(JSON.stringify(stored));

  const document = {
    readyState: 'complete',
    referrer,
    title: 'Page',
    visibilityState: 'visible',
    body: { appendChild() {} },
    head: { appendChild() {} },
    documentElement: {},
    ...bus('document'),
    querySelectorAll: () => [],
    querySelector: () => null,
    getElementsByTagName: () => [],
    createElement: () => ({ setAttribute() {}, appendChild() {}, style: {} }),
  };
  Object.defineProperty(document, 'cookie', {
    get: () => Object.keys(jar).map((name) => name + '=' + jar[name]).join('; '),
    set: (raw) => {
      const [pair, ...attrs] = String(raw).split(';');
      const split = pair.indexOf('=');
      if (split === -1) return;
      const name = pair.slice(0, split).trim();
      const value = pair.slice(split + 1);
      if (value === '' || /max-age=0|expires=thu, 01 jan 1970/i.test(attrs.join(';'))) delete jar[name];
      else jar[name] = value;
    },
  });

  const storage = () => {
    const values = Object.create(null);
    return {
      getItem: (key) => (key in values ? values[key] : null),
      setItem: (key, value) => { values[key] = String(value); },
      removeItem: (key) => { delete values[key]; },
      key: (index) => Object.keys(values)[index] || null,
      get length() { return Object.keys(values).length; },
    };
  };

  const location = new URL(url);
  const dataLayer = [];
  const window = {
    document,
    localStorage: storage(),
    sessionStorage: storage(),
    location: {
      href: location.href,
      search: location.search,
      hash: location.hash,
      protocol: location.protocol,
      hostname: location.hostname,
      origin: location.origin,
      pathname: location.pathname,
    },
    navigator: { userAgent: 'Mozilla/5.0 Chrome/140', webdriver: false, language: 'en', sendBeacon: () => true, maxTouchPoints: 0 },
    screen: { width: 1280, height: 800 },
    innerWidth: 1280,
    innerHeight: 800,
    crypto: require('crypto').webcrypto,
    dataLayer,
    console: { log() {}, warn() {}, error() {} },
    setTimeout: () => 0,
    clearTimeout() {},
    setInterval: () => 0,
    clearInterval() {},
    ...bus('window'),
    fetch: (target, init) => {
      if (String(target) === EVENTS_CONFIG.eventsBatchUrl) sent.push(JSON.parse(init.body).events[0]);
      return Promise.resolve({ ok: true, json: () => ({}) });
    },
    CSS: { escape: (value) => String(value) },
    CustomEvent: class CustomEvent {
      constructor(type, options) { this.type = type; this.detail = options && options.detail; }
    },
    URL,
    URLSearchParams,
    Event: class Event { constructor(type) { this.type = type; } },
    TextEncoder,
    btoa,
    atob,
    clicutcl_config: {
      cookieName: 'attribution',
      cookieDays: 90,
      requireConsent: false,
      ignoredReferrerHosts: [],
      sensitiveQueryKeys: phpSensitiveKeys(),
    },
    clicutclEventsConfig: EVENTS_CONFIG,
    clicutclServerEvents: serverEvents,
    ClickTrailConsent: { isResolved: () => true, isGranted: () => true, getState: () => ({ marketing: true, analytics: true }) },
  };
  window.window = window;
  window.self = window;

  const context = vm.createContext(window);
  if (attribution) vm.runInContext(SOURCE, context, { filename: 'clicutcl-attribution.js' });
  vm.runInContext(EVENTS_SOURCE, context, { filename: 'clicutcl-events.js' });
  return {
    window,
    sent,
    pushed: (name) => dataLayer.filter((entry) => entry.event === name),
    submitLead: () => document.dispatchEvent({ type: 'wpcf7mailsent', detail: { contactFormId: 12, unitTag: 'wpcf7-f12-p3-o1' } }),
  };
}

function only(list, label) {
  assert.strictEqual(list.length, 1, label + ': expected exactly one, got ' + list.length);
  return list[0];
}

// Landing page and referrer of one envelope.
const trail = (envelope) => ({ landing_page: envelope.landing_page, referrer: envelope.referrer });

const tests = {
  'a lead on a later page reports the stored touch landing page and referrer, as ct_page_view does'() {
    const page = boot({ url: BASE + '/quote/', referrer: GOOGLE_LANDING, stored: GOOGLE_TOUCH });
    page.submitLead();
    const pageView = only(page.pushed('ct_page_view'), 'ct_page_view');
    const lead = only(page.pushed('lead'), 'lead');
    const serverCopy = only(page.sent, 'server copy');

    assert.deepStrictEqual(trail(pageView.marketing_trail), { landing_page: GOOGLE_LANDING, referrer: 'https://www.google.com/' });
    assert.deepStrictEqual(trail(lead.marketing_trail), trail(pageView.marketing_trail), 'lead dataLayer envelope');
    assert.deepStrictEqual(trail(serverCopy.marketing_trail), trail(pageView.marketing_trail), 'lead server copy envelope');
    // The page context still describes the page the lead happened on, not the touch.
    assert.strictEqual(serverCopy.page_context.path, '/quote/');
    assert.strictEqual(serverCopy.page_context.referrer, GOOGLE_LANDING);
  },

  'events other than a lead report the stored touch too'() {
    const page = boot({
      url: BASE + '/quote/',
      referrer: GOOGLE_LANDING,
      stored: GOOGLE_TOUCH,
      serverEvents: [{ event: 'cta_click', params: { cta_text: 'Get a quote' } }],
    });
    const pageView = only(page.pushed('ct_page_view'), 'ct_page_view');
    const click = only(page.pushed('cta_click'), 'cta_click');
    assert.deepStrictEqual(trail(click.marketing_trail), trail(pageView.marketing_trail), 'dataLayer envelope');
    assert.deepStrictEqual(trail(only(page.sent, 'server copy').marketing_trail), trail(pageView.marketing_trail), 'server copy envelope');
  },

  'a stored URL with sensitive parameters is redacted the same way as in ct_page_view'() {
    // A cookie written before #232 can still hold a raw URL.
    const page = boot({
      url: BASE + '/quote/',
      referrer: BASE + '/landing/',
      stored: Object.assign({}, GOOGLE_TOUCH, {
        lt_landing_page: BASE + '/landing/?utm_source=google&email=jane%40example.com&token=SECRET123#frag',
        lt_referrer: 'https://partner.example.org/r?id=7&token=SECRET123',
      }),
    });
    page.submitLead();
    const pageView = only(page.pushed('ct_page_view'), 'ct_page_view');
    const lead = only(page.pushed('lead'), 'lead');
    const serverCopy = only(page.sent, 'server copy');

    assert.deepStrictEqual(trail(pageView.marketing_trail), { landing_page: BASE + '/landing/?utm_source=google', referrer: 'https://partner.example.org/r?id=7' });
    assert.deepStrictEqual(trail(lead.marketing_trail), trail(pageView.marketing_trail), 'lead dataLayer envelope');
    assert.deepStrictEqual(trail(serverCopy.marketing_trail), trail(pageView.marketing_trail), 'lead server copy envelope');
    ['jane', 'SECRET123', 'frag'].forEach((secret) => {
      assert.ok(!JSON.stringify(lead.marketing_trail).includes(secret), secret + ' in the lead envelope');
      assert.ok(!JSON.stringify(serverCopy).includes(secret), secret + ' in the server copy');
    });
  },

  'a last touch without a referrer falls back to the first-touch referrer, as ct_page_view does'() {
    const offer = BASE + '/offer/?utm_source=newsletter&utm_medium=email';
    const page = boot({
      url: BASE + '/quote/',
      referrer: offer,
      stored: {
        ft_source: 'google', ft_medium: 'organic', ft_landing_page: BASE + '/', ft_referrer: 'https://www.google.com/',
        lt_source: 'newsletter', lt_medium: 'email', lt_landing_page: offer,
      },
    });
    page.submitLead();
    const pageView = only(page.pushed('ct_page_view'), 'ct_page_view');
    assert.deepStrictEqual(trail(pageView.marketing_trail), { landing_page: offer, referrer: 'https://www.google.com/' });
    assert.deepStrictEqual(trail(only(page.pushed('lead'), 'lead').marketing_trail), trail(pageView.marketing_trail));
  },

  'without a stored touch both report the current path and the redacted browser referrer'() {
    const page = boot({ url: BASE + '/quote/', referrer: BASE + '/pricing/?utm_source=x&email=jane%40example.com' });
    page.submitLead();
    const pageView = only(page.pushed('ct_page_view'), 'ct_page_view');
    const expected = { landing_page: '/quote/', referrer: BASE + '/pricing/?utm_source=x' };
    assert.deepStrictEqual(trail(pageView.marketing_trail), expected);
    assert.deepStrictEqual(trail(only(page.pushed('lead'), 'lead').marketing_trail), expected);
    assert.deepStrictEqual(trail(only(page.sent, 'server copy').marketing_trail), expected);
  },

  'a landing page and referrer the caller supplies still win over the stored touch'() {
    const page = boot({
      url: BASE + '/quote/',
      referrer: GOOGLE_LANDING,
      stored: GOOGLE_TOUCH,
      serverEvents: [{ event: 'cta_click', params: { marketing_trail: { landing_page: '/supplied/', referrer: 'https://supplied.example.org/' } } }],
    });
    const click = only(page.pushed('cta_click'), 'cta_click');
    assert.deepStrictEqual(trail(click.marketing_trail), { landing_page: '/supplied/', referrer: 'https://supplied.example.org/' });
  },

  // The session is the attribution script's `ct_session` (window.ClickTrailSession), which
  // ct_page_view and the PHP form and order readers use (docs/architecture/DATA-MODEL.md).
  'a lead carries the ct_page_view session id in the dataLayer and in the server copy'() {
    const page = boot({ url: BASE + '/quote/', referrer: GOOGLE_LANDING, stored: GOOGLE_TOUCH });
    page.submitLead();
    const pageView = only(page.pushed('ct_page_view'), 'ct_page_view');
    const session = page.window.ClickTrailSession;
    assert.ok(session && session.session_id, 'the attribution script exposes its session');
    assert.strictEqual(pageView.ct_session_id, session.session_id);
    assert.strictEqual(only(page.pushed('lead'), 'lead').ct_session_id, pageView.ct_session_id, 'lead dataLayer ct_session_id');
    assert.strictEqual(only(page.sent, 'server copy').session_id, pageView.ct_session_id, 'lead server copy session_id');
  },

  'a session the attribution script announces later is used from then on'() {
    const page = boot({ url: BASE + '/quote/', stored: GOOGLE_TOUCH });
    page.submitLead();
    // API.install() replaces the global when attribution runs again (consent granted again, token merge).
    page.window.ClickTrailSession = { session_id: 'sess-announced-later', session_number: 2 };
    page.window.document.dispatchEvent({ type: 'wpcf7mailsent', detail: { contactFormId: 13, unitTag: 'wpcf7-f13-p3-o1' } });
    const leads = page.pushed('lead');
    assert.strictEqual(leads.length, 2);
    assert.strictEqual(leads[1].ct_session_id, 'sess-announced-later');
    assert.strictEqual(page.sent[1].session_id, 'sess-announced-later');
  },

  'without the attribution script the events script keeps its per-tab ct_session_id'() {
    const page = boot({ url: BASE + '/quote/', attribution: false });
    page.submitLead();
    const perTab = page.window.sessionStorage.getItem('ct_session_id');
    assert.ok(perTab, 'a per-tab session id was minted');
    assert.strictEqual(only(page.pushed('lead'), 'lead').ct_session_id, perTab);
    assert.strictEqual(only(page.sent, 'server copy').session_id, perTab);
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
  console.error(failed + ' events and page view parity check(s) failed.');
  process.exit(1);
}
console.log('Events and page view parity checks passed.');
