const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const bridgeSource = fs.readFileSync(
  path.join(__dirname, '..', '..', 'assets/js/clicutcl-consent-bridge.js'),
  'utf8'
);

class EventTarget {
  constructor() {
    this.listeners = Object.create(null);
  }

  addEventListener(type, listener, options) {
    if (typeof listener !== 'function') return;
    (this.listeners[type] || (this.listeners[type] = [])).push({ listener, once: !!(options && options.once) });
  }

  dispatchEvent(event) {
    const listeners = (this.listeners[event.type] || []).slice();
    listeners.forEach((entry) => {
      entry.listener.call(this, event);
      if (entry.once) {
        this.listeners[event.type] = (this.listeners[event.type] || []).filter((item) => item !== entry);
      }
    });
    return true;
  }
}

class CookieDocument extends EventTarget {
  constructor() {
    super();
    this.jar = Object.create(null);
    this.readyState = 'complete';
    this.referrer = '';
    this.body = { appendChild() {} };
  }

  get cookie() {
    return Object.keys(this.jar).map((name) => `${name}=${this.jar[name]}`).join('; ');
  }

  set cookie(value) {
    const parts = String(value).split(';');
    const separator = parts[0].indexOf('=');
    if (separator === -1) return;
    const name = parts[0].slice(0, separator).trim();
    const cookieValue = parts[0].slice(separator + 1);
    const expired = parts.some((part) => /max-age=0/i.test(part) || /expires=thu, 01 jan 1970/i.test(part));
    if (expired || cookieValue === '') delete this.jar[name];
    else this.jar[name] = cookieValue;
  }
}

class UnavailableStorage {
  getItem() { throw new Error('storage blocked'); }
  setItem() { throw new Error('storage blocked'); }
  removeItem() { throw new Error('storage blocked'); }
}

class Storage {
  constructor() {
    this.values = Object.create(null);
  }

  getItem(key) {
    return Object.prototype.hasOwnProperty.call(this.values, key) ? this.values[key] : null;
  }

  setItem(key, value) {
    this.values[key] = String(value);
  }

  removeItem(key) {
    delete this.values[key];
  }
}

function makeContext(storage, cookieJar, config = {}, setup = () => {}) {
  const document = new CookieDocument();
  document.jar = cookieJar;
  const window = new EventTarget();
  window.ctConsentBridgeConfig = Object.assign({
    enabled: true,
    cookieName: 'ct_consent',
    serverCookieName: 'ct_consent_state',
    cmpSource: 'custom',
    timeout: 3000,
    fallbackGranted: false
  }, config);
  window.localStorage = storage;
  window.location = { protocol: 'https:', hostname: 'example.test', href: 'https://example.test/' };
  window.console = { log() {} };
  window.dataLayer = [];
  window.setTimeout = () => 1;
  window.clearTimeout = () => {};
  const CustomEvent = class CustomEvent {
    constructor(type, options) {
      this.type = type;
      this.detail = options && options.detail;
      this.bubbles = options && options.bubbles;
    }
  };
  setup(window);
  const context = { window, document, CustomEvent, console: window.console };
  vm.runInNewContext(bridgeSource, context, { filename: 'clicutcl-consent-bridge.js' });
  return { window, document };
}

function pluginConsent(value) {
  return encodeURIComponent(JSON.stringify(value));
}

function testGrantWithdrawalRetryAndReload() {
  const storage = new Storage();
  const cookies = Object.create(null);
  cookies.ct_consent = pluginConsent({ marketing: true, analytics: true });
  const tab = makeContext(storage, cookies);
  const resolved = [];
  tab.document.addEventListener('ct:consentResolved', (event) => resolved.push(event.detail));

  tab.window.ClickTrailConsent.grant('cmp');
  assert.strictEqual(tab.window.ClickTrailConsent.isGranted(), true);
  tab.window.ClickTrailConsent.deny('cmp-withdrawal');
  assert.strictEqual(tab.window.ClickTrailConsent.isGranted(), false);
  assert.strictEqual(resolved[resolved.length - 1].granted, false);

  // A retry must be initiated only while the authoritative decision grants marketing.
  let retries = 0;
  const initiateRetry = () => {
    if (!tab.window.ClickTrailConsent.isGranted()) return false;
    retries += 1;
    return true;
  };
  assert.strictEqual(initiateRetry(), false, 'withdrawal must block retry initiation');
  assert.strictEqual(retries, 0);

  // Simulate an old tab/plugin rewriting its stale grant cookie after withdrawal.
  cookies.ct_consent = pluginConsent({ marketing: true, analytics: true });
  const reloaded = makeContext(storage, cookies);
  assert.strictEqual(reloaded.window.ClickTrailConsent.isGranted(), false, 'stale plugin cookie must not resurrect consent');
  assert.strictEqual(reloaded.window.ClickTrailConsent.getState().source, 'cmp-withdrawal');
}

function testServerCookieFallback() {
  const cookies = Object.create(null);
  cookies.ct_consent = pluginConsent({ marketing: false, analytics: false });
  const first = makeContext(new UnavailableStorage(), cookies);
  first.window.ClickTrailConsent.grant('cmp');
  const grantCookie = JSON.parse(decodeURIComponent(cookies.ct_consent_state));
  assert.ok(grantCookie.updatedAt > 0, 'server mirror must retain the authoritative grant timestamp');

  first.window.ClickTrailConsent.deny('cmp-withdrawal');
  const withdrawalCookie = JSON.parse(decodeURIComponent(cookies.ct_consent_state));
  assert.ok(withdrawalCookie.updatedAt >= grantCookie.updatedAt, 'server mirror must retain the later withdrawal timestamp');

  // A stale plugin cookie and delayed plugin-banner callback must not revive the CMP withdrawal.
  cookies.ct_consent = pluginConsent({ marketing: true, analytics: true });
  const reloaded = makeContext(new UnavailableStorage(), cookies);
  assert.strictEqual(reloaded.window.ClickTrailConsent.isGranted(), false, 'server denial must beat a stale plugin cookie when storage is blocked');
  assert.strictEqual(cookies.ct_consent, undefined, 'server denial must clear the stale plugin cookie');
  reloaded.window.ClickTrailConsent.update({ marketing: true, analytics: true }, 'plugin-banner');
  assert.strictEqual(reloaded.window.ClickTrailConsent.isGranted(), false, 'stale plugin-banner state must not overwrite a CMP withdrawal');
}

function testCrossTabStorageEvent() {
  const storage = new Storage();
  const cookies = Object.create(null);
  const first = makeContext(storage, cookies);
  const second = makeContext(storage, cookies);
  const updates = [];
  second.document.addEventListener('ct:consentResolved', (event) => updates.push(event.detail));

  first.window.ClickTrailConsent.grant('cmp');
  let firstEnvelope = storage.getItem('ct_consent_v1');
  second.window.dispatchEvent({ key: 'ct_consent_v1', newValue: firstEnvelope, type: 'storage' });
  assert.strictEqual(second.window.ClickTrailConsent.isGranted(), true);

  first.window.ClickTrailConsent.deny('cmp-withdrawal');
  const withdrawalEnvelope = storage.getItem('ct_consent_v1');
  second.window.dispatchEvent({ key: 'ct_consent_v1', newValue: withdrawalEnvelope, type: 'storage' });
  assert.strictEqual(second.window.ClickTrailConsent.isGranted(), false, 'withdrawal must propagate through storage events');
  assert.strictEqual(updates[updates.length - 1].granted, false);
}

function testComplianzCategoriesAndChanges() {
  // Complianz 6+: accepted categories arrive as event.detail.categories.
  const arrayTab = makeContext(new Storage(), Object.create(null), { cmpSource: 'complianz' }, (w) => { w.complianz = {}; });
  arrayTab.document.dispatchEvent({ type: 'cmplz_fire_categories', detail: { categories: ['functional', 'statistics', 'marketing'] } });
  assert.strictEqual(arrayTab.window.ClickTrailConsent.isGranted(), true, 'detail.categories must grant marketing');

  // cmplz_has_consent() is authoritative and later changes are observed.
  let marketing = true;
  const apiTab = makeContext(new Storage(), Object.create(null), { cmpSource: 'complianz' }, (w) => {
    w.complianz = {};
    w.cmplz_has_consent = (category) => (category === 'marketing' ? marketing : true);
  });
  apiTab.document.dispatchEvent({ type: 'cmplz_fire_categories', detail: { categories: [] } });
  assert.strictEqual(apiTab.window.ClickTrailConsent.isGranted(), true);
  marketing = false;
  apiTab.document.dispatchEvent({ type: 'cmplz_status_change', detail: {} });
  assert.strictEqual(apiTab.window.ClickTrailConsent.isGranted(), false, 'withdrawal via cmplz_status_change must deny');
}

function testCookieYesAndWpConsentApi() {
  // CookieYes can load after the bridge: the listener is bound before getCkyConsent exists.
  const lateTab = makeContext(new Storage(), Object.create(null), { cmpSource: 'cookieyes' });
  assert.strictEqual(lateTab.window.ClickTrailConsent.isResolved(), false);
  lateTab.window.getCkyConsent = () => ({ isUserActionCompleted: true, categories: { advertisement: true, analytics: false } });
  lateTab.document.dispatchEvent({ type: 'cookieyes_consent_update', detail: {} });
  assert.strictEqual(lateTab.window.ClickTrailConsent.isGranted(), true, 'a late CookieYes decision must be read');
  assert.strictEqual(lateTab.window.ClickTrailConsent.getState().analytics, false, 'analytics follows the Analytics category');
  assert.strictEqual(lateTab.window.ClickTrailConsent.getState().source, 'cookieyes');

  // A getCkyConsent() that throws is ignored, not fatal.
  const brokenTab = makeContext(new Storage(), Object.create(null), { cmpSource: 'cookieyes' }, (w) => {
    w.getCkyConsent = () => { throw new Error('not ready'); };
  });
  assert.strictEqual(brokenTab.window.ClickTrailConsent.isResolved(), false);

  // WP Consent API: a custom cookie prefix is read from consent_api.cookie_prefix at load.
  const prefixJar = Object.create(null);
  prefixJar.site_marketing = 'allow';
  const prefixTab = makeContext(new Storage(), prefixJar, { cmpSource: 'wp_consent_api' }, (w) => {
    w.consent_api = { cookie_prefix: 'site' };
  });
  assert.strictEqual(prefixTab.window.ClickTrailConsent.isGranted(), true, 'custom prefix must be honoured');
  assert.strictEqual(prefixTab.window.ClickTrailConsent.getState().source, 'wp-consent-api');

  // wp_has_consent() answers true with no consent type or before an opt-out choice; that is not a decision.
  const undecidedTab = makeContext(new Storage(), Object.create(null), { cmpSource: 'wp_consent_api' }, (w) => {
    w.wp_has_consent = () => true;
    w.consent_api = { cookie_prefix: 'wp_consent' };
  });
  assert.strictEqual(undecidedTab.window.ClickTrailConsent.isResolved(), false, 'wp_has_consent() alone must not grant');

  // Auto mode without CookieYes follows a WP Consent API decision.
  const autoJar = Object.create(null);
  const autoTab = makeContext(new Storage(), autoJar, { cmpSource: 'auto' }, (w) => {
    w.consent_api = { cookie_prefix: 'wp_consent' };
  });
  autoJar.wp_consent_marketing = 'deny';
  autoTab.document.dispatchEvent({ type: 'wp_listen_for_consent_change', detail: { marketing: 'deny' } });
  assert.strictEqual(autoTab.window.ClickTrailConsent.isResolved(), true);
  assert.strictEqual(autoTab.window.ClickTrailConsent.isGranted(), false, 'deny must resolve as denied');
}

// WP Consent API service-level consent (#245, spec 030): `<prefix>_consented_services` holds
// { service: bool }; wp_set_service_consent() writes it, then fires wp_consent_api_status_change_service.
function testWpConsentApiServiceConsent() {
  const wpca = (jar, cmpSource = 'wp_consent_api') => makeContext(new Storage(), jar, { cmpSource }, (w) => {
    w.consent_api = { cookie_prefix: 'wp_consent', services: [{ name: 'ClickTrail', category: 'marketing' }] };
  });

  // 1. An explicit service grant resolves granted with no category cookie, in both modes.
  ['wp_consent_api', 'auto'].forEach((mode) => {
    const jar = Object.create(null);
    jar.wp_consent_consented_services = JSON.stringify({ ClickTrail: true });
    const tab = wpca(jar, mode);
    assert.strictEqual(tab.window.ClickTrailConsent.isGranted(), true, mode + ': service grant must grant');
    assert.strictEqual(tab.window.ClickTrailConsent.getState().analytics, true, 'one service sets both signals');
    assert.strictEqual(tab.window.ClickTrailConsent.getState().source, 'wp-consent-api');
  });

  // 1b. An explicit service grant overrides a denied marketing category (as wp_has_service_consent() does).
  const grantOverDenyJar = Object.create(null);
  grantOverDenyJar.wp_consent_consented_services = JSON.stringify({ ClickTrail: true });
  grantOverDenyJar.wp_consent_marketing = 'deny';
  assert.strictEqual(wpca(grantOverDenyJar).window.ClickTrailConsent.isGranted(), true, 'service grant wins over a denied category');

  // 2. An explicit service denial wins over an allowed category.
  const denyJar = Object.create(null);
  denyJar.wp_consent_consented_services = JSON.stringify({ ClickTrail: false });
  denyJar.wp_consent_marketing = 'allow';
  denyJar.wp_consent_statistics = 'allow';
  const denyTab = wpca(denyJar);
  assert.strictEqual(denyTab.window.ClickTrailConsent.isResolved(), true);
  assert.strictEqual(denyTab.window.ClickTrailConsent.isGranted(), false, 'service denial wins over an allowed category');
  assert.strictEqual(denyTab.window.ClickTrailConsent.getState().analytics, false);

  // 3. Another service's decision, or none, leaves the 1.15.0 category read unchanged.
  const otherJar = Object.create(null);
  otherJar.wp_consent_consented_services = JSON.stringify({ 'Google Maps': false });
  otherJar.wp_consent_marketing = 'allow';
  otherJar.wp_consent_statistics = 'deny';
  const otherTab = wpca(otherJar);
  assert.strictEqual(otherTab.window.ClickTrailConsent.isGranted(), true, 'no ClickTrail key: category read applies');
  assert.strictEqual(otherTab.window.ClickTrailConsent.getState().analytics, false);
  const noneJar = Object.create(null);
  noneJar.wp_consent_consented_services = JSON.stringify({ 'Google Maps': true });
  assert.strictEqual(wpca(noneJar).window.ClickTrailConsent.isResolved(), false, 'no ClickTrail key and no category: undecided');

  // 4. A service withdrawal event denies with force and the withdrawal clears storage; other services are ignored.
  const liveJar = Object.create(null);
  liveJar.wp_consent_marketing = 'allow';
  liveJar.wp_consent_statistics = 'allow';
  const liveTab = wpca(liveJar);
  assert.strictEqual(liveTab.window.ClickTrailConsent.isGranted(), true);
  const updates = [];
  liveTab.window.addEventListener('ct_consent_updated', (event) => { updates.push(event.detail); });
  liveTab.document.dispatchEvent({ type: 'wp_consent_api_status_change_service', detail: { service: 'Google Maps', value: false } });
  assert.strictEqual(liveTab.window.ClickTrailConsent.isGranted(), true, 'another service is ignored');
  liveJar.wp_consent_consented_services = JSON.stringify({ ClickTrail: false });
  liveTab.document.dispatchEvent({ type: 'wp_consent_api_status_change_service', detail: { service: 'ClickTrail', value: false } });
  assert.strictEqual(liveTab.window.ClickTrailConsent.isGranted(), false, 'service withdrawal must deny');
  assert.deepStrictEqual(updates.map((detail) => detail.marketing), [false], 'one withdrawal update reaches the attribution script');
  assert.ok(String(liveJar.ct_consent_state || '').includes('false'), 'server consent cookie records the denial');
  // A later category event cannot re-grant over the explicit service denial.
  liveTab.document.dispatchEvent({ type: 'wp_listen_for_consent_change', detail: { marketing: 'allow' } });
  assert.strictEqual(liveTab.window.ClickTrailConsent.isGranted(), false, 'category event must not override the service denial');
  // A service grant event re-grants.
  liveJar.wp_consent_consented_services = JSON.stringify({ ClickTrail: true });
  liveTab.document.dispatchEvent({ type: 'wp_consent_api_status_change_service', detail: { service: 'ClickTrail', value: true } });
  assert.strictEqual(liveTab.window.ClickTrailConsent.isGranted(), true, 'service grant event must grant');

  // 5. A PHP-set (URL-encoded) cookie parses like a JS-set one; malformed JSON is no service decision.
  const encodedJar = Object.create(null);
  encodedJar.wp_consent_consented_services = encodeURIComponent(JSON.stringify({ ClickTrail: false }));
  encodedJar.wp_consent_marketing = 'allow';
  assert.strictEqual(wpca(encodedJar).window.ClickTrailConsent.isGranted(), false, 'URL-encoded services cookie must parse');
  const malformedJar = Object.create(null);
  malformedJar.wp_consent_consented_services = '{ClickTrail:';
  malformedJar.wp_consent_marketing = 'allow';
  assert.strictEqual(wpca(malformedJar).window.ClickTrailConsent.isGranted(), true, 'malformed JSON falls back to the category');
  const stringJar = Object.create(null);
  stringJar.wp_consent_consented_services = JSON.stringify({ ClickTrail: 'yes' });
  assert.strictEqual(wpca(stringJar).window.ClickTrailConsent.isResolved(), false, 'only a boolean is a service decision');
}

testGrantWithdrawalRetryAndReload();
testServerCookieFallback();
testCrossTabStorageEvent();
testComplianzCategoriesAndChanges();
testCookieYesAndWpConsentApi();
testWpConsentApiServiceConsent();
console.log('Consent bridge browser-boundary tests passed.');
