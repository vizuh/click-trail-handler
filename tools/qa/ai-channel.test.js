// AI assistant channel labels (#246).
//
// Runs the real attribution script in a vm (harness copied from paid-markers.test.js) for every
// case in tests/fixtures/ai-channel/cases.json and checks the stored lt_channel. The same file
// drives tests/unit/AiChannelParityTest.php, so the JS classifier and Gf_Channel_Resolver agree.
const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const ROOT = path.join(__dirname, '..', '..');
const SOURCE = fs.readFileSync(path.join(ROOT, 'assets/js/clicutcl-attribution.js'), 'utf8');
const LANDING = 'https://shop.example.test/landing/';
// tests/fixtures/channel-medium/cases.json (#261) holds utm_medium cases for the UTM link builder's check.
const FIXTURE = {
  cases: ['tests/fixtures/ai-channel/cases.json', 'tests/fixtures/channel-medium/cases.json']
    .flatMap((file) => JSON.parse(fs.readFileSync(path.join(ROOT, file), 'utf8')).cases),
};

function boot({ referrer, url, stored = null }) {
  const jar = Object.create(null);
  if (stored) jar.attribution = encodeURIComponent(JSON.stringify(stored));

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
  const window = {
    document,
    localStorage: storage(),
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
    fetch: () => Promise.resolve({ ok: true, json: () => ({}) }),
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
    },
  };
  window.window = window;
  window.self = window;

  vm.runInContext(SOURCE, vm.createContext(window), { filename: 'clicutcl-attribution.js' });
  return window.ClickTrail ? window.ClickTrail.getData() : {};
}

let failed = 0;
FIXTURE.cases.forEach((c) => {
  const query = new URLSearchParams(c.params).toString();
  try {
    const data = boot({ referrer: c.referrer, url: LANDING + (query ? '?' + query : '') });
    assert.strictEqual(data.lt_channel, c.expected);
    console.log('ok - ' + c.id);
  } catch (err) {
    failed++;
    console.log('not ok - ' + c.id + '\n  ' + err.message);
  }
});
if (failed) {
  console.log(failed + ' failing');
  process.exit(1);
}
