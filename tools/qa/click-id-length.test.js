// Click ID length checks.
//
// A click ID that is cut short matches no click. Meta's `fbclid` passes 128 characters, the limit for
// campaign values, so click IDs keep up to 255 (the server cookie sanitizer's limit) on every path.
const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const ROOT = path.join(__dirname, '..', '..');
const SOURCE = fs.readFileSync(path.join(ROOT, 'assets/js/clicutcl-attribution.js'), 'utf8');
const EVENTS_SOURCE = fs.readFileSync(path.join(ROOT, 'assets/js/clicutcl-events.js'), 'utf8');
const LANDING = 'https://shop.example.test/landing/';
const LONG = 'IwAR' + 'x'.repeat(196);

function storage() {
  const values = Object.create(null);
  return {
    getItem: (key) => (key in values ? values[key] : null),
    setItem: (key, value) => { values[key] = String(value); },
    removeItem: (key) => { delete values[key]; },
    key: (index) => Object.keys(values)[index] || null,
    get length() { return Object.keys(values).length; },
  };
}


function boot({ referrer = '', url, jar = Object.create(null), localStorage = storage(), config = {}, sent = [] }) {
  const document = {
    readyState: 'complete',
    referrer,
    title: 'Landing',
    visibilityState: 'visible',
    body: { appendChild() {} },
    head: { appendChild() {} },
    documentElement: {},
    addEventListener() {},
    removeEventListener() {},
    dispatchEvent() { return true; },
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

  const location = new URL(url);
  const window = {
    document,
    localStorage,
    sessionStorage: storage(),
    location: {
      href: location.href,
      search: location.search,
      protocol: location.protocol,
      hostname: location.hostname,
      origin: location.origin,
      pathname: location.pathname,
    },
    navigator: { userAgent: 'Mozilla/5.0 Chrome/140', webdriver: false, language: 'en', sendBeacon: () => true },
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
    addEventListener() {},
    removeEventListener() {},
    dispatchEvent() { return true; },
    fetch: (target, options) => {
      sent.push({ target: String(target), body: JSON.parse(options.body) });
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
      ...config,
    },
  };
  window.window = window;
  window.self = window;

  vm.runInContext(SOURCE, vm.createContext(window), { filename: 'clicutcl-attribution.js' });
  return { data: window.ClickTrail.getData(), cookie: jar.attribution || '' };
}

const tests = {
  'a 200-character fbclid is stored whole on every key'() {
    const { data } = boot({ url: LANDING + '?fbclid=' + LONG });
    ['fbclid', 'ft_fbclid', 'lt_fbclid', 'attribution_selected_click_id'].forEach((key) => assert.strictEqual(data[key], LONG, key));
    assert.ok(/^fb\.1\.\d+\.IwARx{196}$/.test(data.fbc), 'fbc carries the whole fbclid');
  },

  'a later click with another ID leaves the first one whole'() {
    const jar = Object.create(null);
    const localStorage = storage();
    boot({ url: LANDING + '?fbclid=' + LONG, jar, localStorage });
    const { data } = boot({ url: LANDING + '?gclid=G2', jar, localStorage });
    assert.strictEqual(data.fbclid, LONG);
    assert.strictEqual(data.ft_fbclid, LONG);
    assert.strictEqual(data.attribution_selected_click_id, 'G2');
    const again = boot({ url: LANDING + '?fbclid=' + LONG, jar, localStorage }).data;
    assert.strictEqual(again.attribution_selected_click_id, LONG);
  },

  'an existing _fbc cookie is stored whole'() {
    const jar = Object.create(null);
    jar._fbc = 'fb.1.1700000000000.' + LONG;
    assert.strictEqual(boot({ url: LANDING + '?utm_source=a', jar }).data.fbc, jar._fbc);
  },

  'an fbc that does not fit is left out, never cut'() {
    const { data } = boot({ url: LANDING + '?fbclid=' + 'y'.repeat(250) });
    assert.strictEqual(data.fbclid.length, 250);
    assert.strictEqual(data.fbc, undefined);
  },

  'campaign values keep the 128 limit'() {
    assert.strictEqual(boot({ url: LANDING + '?utm_campaign=' + 'c'.repeat(200) }).data.lt_campaign.length, 128);
  },

  'the cross-domain token request carries the whole ID'() {
    const sent = [];
    boot({
      url: LANDING + '?fbclid=' + LONG + '&utm_campaign=' + 'c'.repeat(200),
      sent,
      config: { linkAppendToken: true, tokenSignUrl: LANDING + 'sign', eventsToken: 'e' },
    });
    const sign = sent.find((request) => request.target === LANDING + 'sign');
    assert.strictEqual(sign.body.data.fbclid, LONG);
    assert.strictEqual(sign.body.data.lt_campaign.length, 128);
  },

  // Over MAX_COOKIE_VALUE_BYTES the server cookie is dropped and the server sees no attribution at all.
  'long IDs from two platforms with full UTMs still fit the server cookie'() {
    const jar = Object.create(null);
    const localStorage = storage();
    const utms = (n) => ['source', 'medium', 'campaign', 'term', 'content', 'id'].map((k) => 'utm_' + k + '=' + (k + n).padEnd(24, 'z')).join('&');
    boot({ url: LANDING + '?' + utms(1) + '&gclid=' + 'G'.repeat(100), jar, localStorage });
    const { cookie } = boot({ url: LANDING + '?' + utms(2) + '&fbclid=' + LONG, jar, localStorage });
    console.log('  cookie bytes: ' + cookie.length);
    assert.ok(cookie.length > 0 && cookie.length <= 3800, 'cookie bytes: ' + cookie.length);
  },

  'the events script sends the whole ID'() {
    const body = EVENTS_SOURCE.match(/sanitizeAttribution\(data\) \{([\s\S]*?)\n        \}/);
    assert.ok(body, 'sanitizeAttribution must exist');
    const safeText = (value, max) => String(value).slice(0, max);
    const fbc = 'fb.1.1700000000000.' + LONG;
    const out = new Function('data', body[1]).call({ safeText }, { lt_fbclid: LONG, fbc, lt_campaign: 'c'.repeat(200) });
    assert.strictEqual(out.lt_fbclid, LONG);
    assert.strictEqual(out.fbc, fbc);
    assert.strictEqual(out.lt_campaign.length, 128);
  },
};

let failed = 0;
Object.entries(tests).forEach(([name, run]) => {
  try {
    run();
    console.log('ok - ' + name);
  } catch (error) {
    failed += 1;
    console.log('not ok - ' + name + '\n  ' + String(error && error.message).split('\n').join('\n  '));
  }
});
if (failed) {
  console.error(failed + ' click ID length check(s) failed.');
  process.exit(1);
}
console.log('Click ID length checks passed.');
