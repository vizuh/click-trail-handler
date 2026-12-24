// Consent cookie values across the four browser readers.
//
// Runs the real scripts in a vm for every case in tests/fixtures/consent-token/cases.json: the consent
// bridge, the banner script, which passes its own reading on to the bridge, and the cookie fallbacks clicutcl-attribution.js and clicutcl-events.js use while the bridge
// has no decision. The same file drives tests/unit/ConsentTokenParityTest.php for the two PHP readers.
const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const ROOT = path.join(__dirname, '..', '..');
const source = (name) => fs.readFileSync(path.join(ROOT, 'assets/js', name), 'utf8');
const BRIDGE = source('clicutcl-consent-bridge.js');
const BANNER = source('clicutcl-consent.js');
const ATTRIBUTION = source('clicutcl-attribution.js');
const EVENTS = source('clicutcl-events.js');
const FIXTURE = JSON.parse(fs.readFileSync(path.join(ROOT, 'tests/fixtures/consent-token/cases.json'), 'utf8'));
const URL_LANDING = 'https://shop.example.test/landing/?utm_source=google&utm_medium=cpc&gclid=GCL1';
const BATCH_URL = 'https://shop.example.test/wp-json/clicutcl/v2/events/batch';

function page(value, extra = {}) {
  const jar = { ct_consent: encodeURIComponent(value) };
  const sent = [];
  const listeners = { document: Object.create(null), window: Object.create(null) };
  const bus = (name) => ({
    addEventListener(type, fn) { if (typeof fn === 'function') (listeners[name][type] = listeners[name][type] || []).push(fn); },
    removeEventListener() {},
    dispatchEvent(event) { (listeners[name][event.type] || []).slice().forEach((fn) => fn(event)); return true; },
  });
  const document = {
    readyState: 'complete',
    referrer: '',
    title: 'Landing',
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
      const name = pair.slice(0, split).trim();
      if (/max-age=0|expires=thu, 01 jan 1970/i.test(attrs.join(';'))) delete jar[name];
      else jar[name] = pair.slice(split + 1);
    },
  });
  const storage = () => {
    const values = Object.create(null);
    return {
      getItem: (key) => (key in values ? values[key] : null),
      setItem: (key, item) => { values[key] = String(item); },
      removeItem: (key) => { delete values[key]; },
      key: (index) => Object.keys(values)[index] || null,
      get length() { return Object.keys(values).length; },
    };
  };
  const location = new URL(URL_LANDING);
  const window = {
    document,
    localStorage: storage(),
    sessionStorage: storage(),
    location: {
      href: location.href, search: location.search, hash: '', protocol: location.protocol,
      hostname: location.hostname, origin: location.origin, pathname: location.pathname,
    },
    navigator: { userAgent: 'Mozilla/5.0 Chrome/140', webdriver: false, language: 'en', sendBeacon: () => true, maxTouchPoints: 0 },
    screen: { width: 1280, height: 800 },
    innerWidth: 1280,
    innerHeight: 800,
    crypto: require('crypto').webcrypto,
    dataLayer: [],
    console: { log() {}, warn() {}, error() {} },
    setTimeout: () => 0,
    clearTimeout() {},
    setInterval: () => 0,
    clearInterval() {},
    ...bus('window'),
    fetch: (target, init) => {
      if (String(target) === BATCH_URL) sent.push(JSON.parse(init.body).events[0]);
      return Promise.resolve({ ok: true, json: () => ({}) });
    },
    CSS: { escape: (text) => String(text) },
    CustomEvent: class CustomEvent {
      constructor(type, options) { this.type = type; this.detail = options && options.detail; }
    },
    Event: class Event { constructor(type) { this.type = type; } },
    URL, URLSearchParams, TextEncoder, btoa, atob,
    ctConsentBridgeConfig: { enabled: true, cookieName: 'ct_consent', serverCookieName: 'ct_consent_state', cmpSource: 'plugin', timeout: 3000, mode: 'strict', fallbackGranted: false },
    ...extra,
  };
  window.window = window;
  window.self = window;
  const context = vm.createContext(window);
  return { window, document, jar, sent, run: (code, filename) => vm.runInContext(code, context, { filename }) };
}

const READERS = {
  bridge(value) {
    const p = page(value);
    p.run(BRIDGE, 'clicutcl-consent-bridge.js');
    const state = p.window.ClickTrailConsent.getState();
    if (!state.resolved) return { decision: 'none' };
    return { decision: state.marketing ? 'granted' : 'denied', analytics: state.analytics };
  },

  // The banner script reads a value it does not know as a refusal, so it never answers `none`.
  banner(value) {
    const p = page(value);
    p.run(BRIDGE, 'clicutcl-consent-bridge.js');
    p.run(BANNER, 'clicutcl-consent.js');
    const push = p.window.dataLayer.map((entry) => Array.from(entry)).find((entry) => entry[0] === 'consent' && entry[1] === 'update');
    const state = p.window.ClickTrailConsent.getState();
    assert.strictEqual(push[2].ad_storage === 'granted', !!state.marketing, 'Consent Mode update and bridge agree');
    return { decision: state.marketing ? 'granted' : 'denied', analytics: state.analytics };
  },

  // Without the bridge, a decision wins over requireConsent; no decision leaves requireConsent in charge.
  attribution(value) {
    const captures = (requireConsent) => {
      const p = page(value, {
        clicutcl_config: { cookieName: 'attribution', cookieDays: 90, consentCookieName: 'ct_consent', requireConsent, ignoredReferrerHosts: [] },
      });
      p.run(ATTRIBUTION, 'clicutcl-attribution.js');
      return 'attribution' in p.jar;
    };
    const required = captures(true);
    const optional = captures(false);
    if (required) return { decision: optional ? 'granted' : 'inconsistent' };
    return { decision: optional ? 'none' : 'denied' };
  },

  // The tracker starts on a granted bridge; the fallback answers once the bridge reports no decision.
  events(value) {
    let resolved = true;
    const p = page(value, {
      clicutclEventsConfig: { enabled: true, transportEnabled: true, eventsBatchUrl: BATCH_URL, eventsToken: 'tok', iframeOrigins: [] },
      ClickTrailConsent: { isResolved: () => resolved, isGranted: () => true, getState: () => ({ marketing: true, analytics: true }) },
    });
    p.run(EVENTS, 'clicutcl-events.js');
    resolved = false;
    p.document.dispatchEvent({ type: 'wpcf7mailsent', detail: { contactFormId: 12, unitTag: 'wpcf7-f12-p3-o1' } });
    assert.strictEqual(p.sent.length, 1, 'expected one server copy, got ' + p.sent.length);
    const consent = p.sent[0].consent;
    if (!('marketing' in consent)) return { decision: 'none' };
    return { decision: consent.marketing ? 'granted' : 'denied', analytics: consent.analytics };
  },
};

let failed = 0;
function check(label, fn) {
  try {
    fn();
    console.log('ok - ' + label);
  } catch (err) {
    failed++;
    console.log('not ok - ' + label + '\n  ' + err.message);
  }
}

FIXTURE.cases.forEach((c) => {
  const analytics = 'analytics' in c ? c.analytics : c.expected === 'granted';
  Object.keys(READERS).forEach((name) => check(name + ': ' + c.id, () => {
    const got = READERS[name](c.value);
    const undecided = name === 'banner' && c.expected === 'none';
    assert.strictEqual(got.decision, undecided ? 'denied' : c.expected);
    if ('analytics' in got && !undecided) assert.strictEqual(got.analytics, analytics, 'analytics');
  }));
});
FIXTURE.never_granted.forEach((c) => {
  Object.keys(READERS).forEach((name) => {
    check(name + ' never granted: ' + c.id, () => assert.notStrictEqual(READERS[name](c.value).decision, 'granted'));
  });
});

if (failed) {
  console.log(failed + ' failing');
  process.exit(1);
}
