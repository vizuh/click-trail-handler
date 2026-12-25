const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const bridgeSource = fs.readFileSync(
  path.join(__dirname, '..', '..', 'assets/js/clicutcl-consent-bridge.js'),
  'utf8'
);

const bannerSource = fs.readFileSync(
  path.join(__dirname, '..', '..', 'assets/js/clicutcl-consent.js'),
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

const ACCEPT = { marketing: true, analytics: true };
const REJECT = { marketing: false, analytics: false };

// A context whose consent timeout can be run on demand.
function timedContext(storage, jar, config, setup = () => {}) {
  const timers = [];
  const tab = makeContext(storage, jar, config, (w) => {
    w.setTimeout = (callback) => timers.push(callback);
    setup(w);
  });
  return Object.assign(tab, { expire: () => timers.splice(0).forEach((callback) => callback()) });
}

function envelope(marketing, source, updatedAt = 1700000000000) {
  return JSON.stringify({ v: 1, updatedAt, source, state: { marketing, analytics: marketing } });
}

function serverCookie(jar) {
  return JSON.parse(decodeURIComponent(jar.ct_consent_state));
}

// What the ClickTrail banner does on a click: write its own cookie, then tell the bridge.
function clickBanner(tab, jar, answer) {
  jar.ct_consent = pluginConsent(answer);
  tab.window.ClickTrailConsent.update(answer, 'plugin-banner');
}

function testBannerAnswersReplaceDefaults() {
  const jar = Object.create(null);
  const storage = new Storage();
  const late = timedContext(storage, jar, { cmpSource: 'plugin' });
  late.expire();
  assert.strictEqual(late.window.ClickTrailConsent.getState().source, 'timeout-fallback-denied');
  clickBanner(late, jar, ACCEPT);
  assert.strictEqual(late.window.ClickTrailConsent.isGranted(), true, 'Accept after the timeout must grant');
  assert.strictEqual(serverCookie(jar).marketing, true, 'and reach the server cookie');
  assert.strictEqual(timedContext(storage, jar, { cmpSource: 'plugin' }).window.ClickTrailConsent.isGranted(), true, 'and survive a reload');

  ['plugin', 'auto'].forEach((cmpSource) => {
    const rejectJar = Object.create(null);
    const rejectStorage = new Storage();
    const relaxed = timedContext(rejectStorage, rejectJar, { cmpSource, fallbackGranted: true });
    relaxed.expire();
    assert.strictEqual(relaxed.window.ClickTrailConsent.isGranted(), true, cmpSource + ': the default grants when consent is not required');
    clickBanner(relaxed, rejectJar, REJECT);
    assert.strictEqual(relaxed.window.ClickTrailConsent.isGranted(), false, cmpSource + ': Reject after a default grant must deny');
    assert.strictEqual(serverCookie(rejectJar).marketing, false);
    const reloaded = timedContext(rejectStorage, rejectJar, { cmpSource, fallbackGranted: true });
    reloaded.expire();
    assert.strictEqual(reloaded.window.ClickTrailConsent.isGranted(), false, cmpSource + ': the refusal must survive a reload');
  });

  // A version that dropped the refusal left it only in the banner cookie.
  const dropped = new Storage();
  dropped.setItem('ct_consent_v1', envelope(true, 'cookiebot'));
  const droppedJar = Object.create(null);
  droppedJar.ct_consent = pluginConsent(REJECT);
  assert.strictEqual(makeContext(dropped, droppedJar, { cmpSource: 'plugin' }).window.ClickTrailConsent.isGranted(), false, 'a refusal left in the banner cookie counts');
}

function testNoGrantUndoesAnotherSourcesRefusal() {
  // PHP reads the banner cookie first, so a banner grant the bridge refuses may not stay there.
  const jar = Object.create(null);
  const tab = makeContext(new Storage(), jar, { cmpSource: 'auto' });
  tab.window.ClickTrailConsent.deny('cookiebot');
  clickBanner(tab, jar, ACCEPT);
  assert.strictEqual(tab.window.ClickTrailConsent.isGranted(), false);
  assert.strictEqual(jar.ct_consent, undefined, 'a rejected banner grant must not reach PHP');

  // The banner script also repeats its cookie as a Google consent update on every page.
  jar.ct_consent = pluginConsent(ACCEPT);
  vm.runInNewContext(bannerSource, { window: tab.window, document: tab.document, CustomEvent: class { constructor(type, options) { this.type = type; this.detail = options.detail; } } });
  assert.strictEqual(tab.window.ClickTrailConsent.isGranted(), false, 'nor may the consent update the banner script repeats');

  // In auto mode a CMP repeats its older grant on every page; the banner refusal stands.
  const storage = new Storage();
  const autoJar = Object.create(null);
  const withCookiebot = (w) => { w.Cookiebot = { hasResponse: true, consent: { statistics: true, marketing: true } }; };
  const first = makeContext(storage, autoJar, { cmpSource: 'auto' }, withCookiebot);
  assert.strictEqual(first.window.ClickTrailConsent.isGranted(), true);
  clickBanner(first, autoJar, REJECT);
  assert.strictEqual(makeContext(storage, autoJar, { cmpSource: 'auto' }, withCookiebot).window.ClickTrailConsent.isGranted(), false, 'a repeated CMP grant must not undo a banner refusal');
}

function testStoredDefaultGrantIsNoDecision() {
  ['mode-default-granted', 'timeout-fallback-granted', 'storage:timeout-fallback-granted', 'storage:storage:mode-default-granted', 'server-cookie', 'gcm-datalayer'].forEach((source) => {
    const storage = new Storage();
    storage.setItem('ct_consent_v1', envelope(true, source));
    const stored = timedContext(storage, Object.create(null), { cmpSource: 'cookiebot' });
    assert.strictEqual(stored.window.ClickTrailConsent.isGranted(), false, source + ' in localStorage must not grant once consent is required');
    stored.expire();
    assert.strictEqual(stored.window.ClickTrailConsent.getState().source, 'timeout-fallback-denied', source);

    const jar = Object.create(null);
    jar.ct_consent_state = encodeURIComponent(JSON.stringify({ marketing: true, analytics: true, updatedAt: 1700000000000, source }));
    assert.strictEqual(makeContext(new UnavailableStorage(), jar, { cmpSource: 'cookiebot' }).window.ClickTrailConsent.isGranted(), false, source + ' in ct_consent_state must not grant once consent is required');
  });

  // Releases 1.8.13 to 1.10.0 stored no source, for defaults and decisions alike.
  const legacyJar = Object.create(null);
  legacyJar.ct_consent_state = pluginConsent(ACCEPT);
  assert.strictEqual(makeContext(new Storage(), legacyJar, { cmpSource: 'cookiebot' }).window.ClickTrailConsent.isGranted(), false, 'a grant without a source must not count once consent is required');
  legacyJar.ct_consent_state = pluginConsent(REJECT);
  legacyJar.ct_consent = pluginConsent(ACCEPT);
  assert.strictEqual(makeContext(new Storage(), legacyJar, { cmpSource: 'cookiebot' }).window.ClickTrailConsent.isGranted(), false, 'a refusal without a source still counts');

  // It still applies where consent is not required, and a decision stored with the prefix still counts.
  const relaxedStorage = new Storage();
  relaxedStorage.setItem('ct_consent_v1', envelope(true, 'timeout-fallback-granted'));
  assert.strictEqual(makeContext(relaxedStorage, Object.create(null), { cmpSource: 'cookiebot', fallbackGranted: true }).window.ClickTrailConsent.isGranted(), true);
  const prefixed = new Storage();
  prefixed.setItem('ct_consent_v1', envelope(true, 'storage:cookiebot'));
  const genuineJar = Object.create(null);
  assert.strictEqual(makeContext(prefixed, genuineJar, { cmpSource: 'cookiebot' }).window.ClickTrailConsent.isGranted(), true, 'a CMP grant stored by another tab counts');
  assert.strictEqual(serverCookie(genuineJar).source, 'cookiebot', 'the prefix is not written to the cookie');
}

function testDefaultsNeverCrossTabsOverADecision() {
  const jar = Object.create(null);
  const storage = new Storage();
  const waiting = timedContext(storage, jar, { cmpSource: 'plugin' });
  const answered = timedContext(storage, jar, { cmpSource: 'plugin' });
  clickBanner(answered, jar, ACCEPT);
  // The storage event has not arrived when the first tab's timeout runs.
  waiting.expire();
  assert.strictEqual(waiting.window.ClickTrailConsent.isGranted(), true, 'the timeout must see the decision of another tab');
  assert.strictEqual(serverCookie(jar).marketing, true, 'the timeout must not overwrite it');

  // The same with a CMP grant, which leaves no banner cookie to fall back on.
  const cmpJar = Object.create(null);
  const cmpStorage = new Storage();
  const cmpWaiting = timedContext(cmpStorage, cmpJar, { cmpSource: 'cookiebot' });
  makeContext(cmpStorage, cmpJar, { cmpSource: 'cookiebot' }).window.ClickTrailConsent.grant('cookiebot');
  cmpWaiting.expire();
  assert.strictEqual(cmpWaiting.window.ClickTrailConsent.isGranted(), true, 'the timeout must see the CMP grant of another tab');
  assert.strictEqual(serverCookie(cmpJar).source, 'cookiebot');

  clickBanner(answered, jar, REJECT);
  answered.window.dispatchEvent({ type: 'storage', key: 'ct_consent_v1', newValue: envelope(true, 'timeout-fallback-granted', Date.now() + 1000) });
  assert.strictEqual(answered.window.ClickTrailConsent.isGranted(), false, 'a newer default from another tab must not undo a refusal');
}

function testGoogleConsentCommands() {
  const command = (...args) => { const list = { length: args.length }; args.forEach((arg, i) => { list[i] = arg; }); return list; };
  const values = (state) => ({ ad_storage: state, analytics_storage: state });
  const gtm = (entries, config = {}, storage = new Storage(), jar = Object.create(null)) => timedContext(storage, jar, Object.assign({ cmpSource: 'gtm' }, config), (w) => { w.dataLayer = entries; });

  const granted = gtm([command('consent', 'default', values('granted'))]);
  assert.strictEqual(granted.window.ClickTrailConsent.isResolved(), false, 'a granted default is no decision');
  granted.expire();
  assert.strictEqual(granted.window.ClickTrailConsent.isGranted(), false, 'without an update the strict timeout applies');

  const regional = gtm([
    command('consent', 'default', Object.assign({ region: ['US'] }, values('granted'))),
    command('consent', 'default', values('denied'))
  ]);
  assert.strictEqual(regional.window.ClickTrailConsent.isGranted(), false, 'a default for one region must not grant everywhere');
  assert.strictEqual(regional.window.ClickTrailConsent.getState().source, 'gcm-default-denied');
  regional.window.ClickTrailConsent.update(ACCEPT, 'plugin-banner');
  assert.strictEqual(regional.window.ClickTrailConsent.isGranted(), true, 'a denied default must not block a later decision');

  const relaxed = gtm([command('consent', 'default', values('denied'))], { fallbackGranted: true });
  relaxed.expire();
  assert.strictEqual(relaxed.window.ClickTrailConsent.isGranted(), false, 'a denied default stays denied where consent is not required');

  const updated = gtm([command('consent', 'default', values('denied')), command('consent', 'update', values('granted'))]);
  assert.strictEqual(updated.window.ClickTrailConsent.isGranted(), true, 'an update after a denied default counts');
  const withdrawn = gtm([command('consent', 'update', values('granted')), command('consent', 'update', { ad_storage: 'denied' })]);
  assert.strictEqual(withdrawn.window.ClickTrailConsent.isGranted(), false, 'the last update wins');

  const storage = new Storage();
  storage.setItem('ct_consent_v1', envelope(true, 'timeout-fallback-granted'));
  assert.strictEqual(gtm([command('consent', 'update', values('denied'))], { fallbackGranted: true }, storage).window.ClickTrailConsent.isGranted(), false, 'a stored default grant must not block an update');
}

function testMoveFromBannerToCmp() {
  [
    ['cookiebot', (w) => { w.Cookiebot = { hasResponse: true, consent: { statistics: false, marketing: false } }; }],
    ['onetrust', (w) => { w.OneTrust = {}; w.OnetrustActiveGroups = ',C0001,'; }],
    ['complianz', (w) => { w.complianz = { consent_data: { statistics: false, marketing: false } }; }],
    ['cookieyes', (w) => { w.getCkyConsent = () => ({ isUserActionCompleted: true, categories: {} }); }],
    ['gtm', (w) => { w.dataLayer = [{ 0: 'consent', 1: 'update', 2: { ad_storage: 'denied', analytics_storage: 'denied' } }]; }]
  ].forEach(([cmpSource, setup]) => {
    const jar = Object.create(null);
    jar.ct_consent = pluginConsent(ACCEPT);
    const tab = makeContext(new Storage(), jar, { cmpSource }, setup);
    assert.strictEqual(tab.window.ClickTrailConsent.isGranted(), false, cmpSource + ': the CMP refusal must beat the old banner grant');
    assert.strictEqual(jar.ct_consent, undefined, cmpSource + ': the old banner cookie must go');
  });

  // OneTrust and Complianz can load after the bridge too. OneTrust calls the wrapper that is in place then.
  const oldGrantJar = () => { const jar = Object.create(null); jar.ct_consent = pluginConsent(ACCEPT); return jar; };
  const oneTrust = makeContext(new Storage(), oldGrantJar(), { cmpSource: 'onetrust' });
  assert.strictEqual(typeof oneTrust.window.OptanonWrapper, 'function', 'the wrapper must wait for OneTrust');
  oneTrust.window.OnetrustActiveGroups = ',C0001,';
  oneTrust.window.OptanonWrapper();
  assert.strictEqual(oneTrust.window.ClickTrailConsent.isGranted(), false, 'a late OneTrust refusal must be heard');
  const complianz = makeContext(new Storage(), oldGrantJar(), { cmpSource: 'complianz' });
  complianz.document.dispatchEvent({ type: 'cmplz_status_change', detail: { categories: ['functional'] } });
  assert.strictEqual(complianz.window.ClickTrailConsent.isGranted(), false, 'a late Complianz refusal must be heard');

  // The chosen CMP can load after the bridge.
  const lateJar = Object.create(null);
  lateJar.ct_consent = pluginConsent(ACCEPT);
  const late = makeContext(new Storage(), lateJar, { cmpSource: 'cookiebot' });
  assert.strictEqual(late.window.ClickTrailConsent.isGranted(), true, 'the banner answer stands until the CMP reports');
  late.window.Cookiebot = { hasResponse: true, consent: { statistics: false, marketing: false } };
  late.window.dispatchEvent({ type: 'CookiebotOnDecline' });
  assert.strictEqual(late.window.ClickTrailConsent.isGranted(), false, 'a CMP that loads late must be heard');

  // PHP reads the banner cookie first, so an old refusal there would hide the CMP grant.
  const oldRefusalJar = Object.create(null);
  oldRefusalJar.ct_consent = pluginConsent(REJECT);
  const regranted = makeContext(new Storage(), oldRefusalJar, { cmpSource: 'cookiebot' }, (w) => {
    w.Cookiebot = { hasResponse: true, consent: { statistics: true, marketing: true } };
  });
  assert.strictEqual(regranted.window.ClickTrailConsent.isGranted(), true);
  assert.strictEqual(oldRefusalJar.ct_consent, undefined);
}

function testBannerAcceptLiftsAStoredRefusal() {
  const refused = (source) => JSON.stringify({ marketing: false, analytics: false, updatedAt: 1700000000000, source });
  // Any of these can be left by an older version's banner, a site link, or a CMP the site no longer runs.
  ['gcm-event', 'manual', 'my-cmp', 'cookiebot', 'onetrust', 'complianz', 'cookieyes', 'wp-consent-api', 'gcm-datalayer',
    'gcm-datalayer-update', 'storage:cookiebot', 'server-cookie', 'timeout-fallback-denied', 'plugin-banner'].forEach((source) => {
    const storage = new Storage();
    storage.setItem('ct_consent_v1', envelope(false, source));
    const jar = Object.create(null);
    jar.ct_consent_state = encodeURIComponent(refused(source));
    const tab = makeContext(storage, jar, { cmpSource: 'auto' });
    assert.strictEqual(tab.window.ClickTrailConsent.isGranted(), false, source + ': the stored refusal applies first');
    clickBanner(tab, jar, ACCEPT);
    assert.strictEqual(tab.window.ClickTrailConsent.isGranted(), true, source + ': Accept must lift a refusal that is only stored');
    assert.strictEqual(serverCookie(jar).marketing, true);
    assert.strictEqual(makeContext(storage, jar, { cmpSource: 'auto' }).window.ClickTrailConsent.isGranted(), true, source + ': and survive a reload');
  });

  // With the banner as consent source its answer replaces a CMP refusal.
  const movedJar = Object.create(null);
  const movedStorage = new Storage();
  movedStorage.setItem('ct_consent_v1', envelope(false, 'cookiebot'));
  const moved = makeContext(movedStorage, movedJar, { cmpSource: 'plugin' });
  clickBanner(moved, movedJar, ACCEPT);
  assert.strictEqual(moved.window.ClickTrailConsent.isGranted(), true, 'after a move from a CMP to the banner');

  // The site's own deny() link, then Accept.
  const linkJar = Object.create(null);
  const link = makeContext(new Storage(), linkJar, { cmpSource: 'auto' });
  link.window.ClickTrailConsent.deny();
  clickBanner(link, linkJar, ACCEPT);
  assert.strictEqual(link.window.ClickTrailConsent.isGranted(), true, 'Accept after deny() is the visitor changing their mind');
}

function testBannerAcceptYieldsToALiveRefusal() {
  // The CMP repeats its stored refusal when the page loads.
  const declined = (w) => { w.Cookiebot = { hasResponse: true, consent: { statistics: false, marketing: false } }; };
  const storage = new Storage();
  const jar = Object.create(null);
  makeContext(storage, jar, { cmpSource: 'auto' }, declined);
  const tab = makeContext(storage, jar, { cmpSource: 'auto' }, declined);
  clickBanner(tab, jar, REJECT);
  clickBanner(tab, jar, ACCEPT);
  assert.strictEqual(tab.window.ClickTrailConsent.isGranted(), false, 'a CMP refusal repeated on this page beats the banner');

  // Another tab reports a CMP refusal while this page is open.
  const otherJar = Object.create(null);
  const other = makeContext(new Storage(), otherJar, { cmpSource: 'auto' });
  other.window.dispatchEvent({ type: 'storage', key: 'ct_consent_v1', newValue: envelope(false, 'cookiebot') });
  clickBanner(other, otherJar, ACCEPT);
  assert.strictEqual(other.window.ClickTrailConsent.isGranted(), false, 'so does one another tab reports now');

  // A CMP grant on this page ends that refusal.
  other.window.ClickTrailConsent.grant('cookiebot');
  other.window.ClickTrailConsent.deny();
  clickBanner(other, otherJar, ACCEPT);
  assert.strictEqual(other.window.ClickTrailConsent.isGranted(), true, 'an earlier CMP refusal on this page ends with the CMP grant');
}

function testSiteGrantReplacesAnOldBannerRefusal() {
  ['plugin', 'auto', 'custom'].forEach((cmpSource) => {
    const jar = Object.create(null);
    jar.ct_consent = pluginConsent(REJECT);
    const storage = new Storage();
    const tab = makeContext(storage, jar, { cmpSource });
    tab.window.ClickTrailConsent.grant('my-cmp');
    assert.strictEqual(jar.ct_consent, undefined, cmpSource + ': the old refusal must not hide the grant from PHP');
    assert.strictEqual(makeContext(storage, jar, { cmpSource }).window.ClickTrailConsent.isGranted(), true, cmpSource + ': the grant must survive a reload');
  });

  // A grant stored before, next to the refusal, is repaired when the site repeats it.
  const jar = Object.create(null);
  jar.ct_consent = pluginConsent(REJECT);
  const storage = new Storage();
  storage.setItem('ct_consent_v1', envelope(true, 'my-cmp'));
  const repaired = makeContext(storage, jar, { cmpSource: 'custom' });
  assert.ok(jar.ct_consent, 'restoring the stored grant alone does not remove the refusal');
  repaired.window.ClickTrailConsent.grant('my-cmp');
  assert.strictEqual(jar.ct_consent, undefined, 'a repeated grant clears it too');

  // An accepted banner answer stays, so the banner does not come back.
  const acceptedJar = Object.create(null);
  acceptedJar.ct_consent = pluginConsent(ACCEPT);
  makeContext(new Storage(), acceptedJar, { cmpSource: 'plugin' }).window.ClickTrailConsent.grant('my-cmp');
  assert.ok(acceptedJar.ct_consent, 'a grant in the banner cookie stays');

  // In auto mode a CMP or a Google consent update repeats its grant on every page. That is no new answer.
  [
    (w) => { w.Cookiebot = { hasResponse: true, consent: { statistics: true, marketing: true } }; },
    (w) => { w.dataLayer = [{ 0: 'consent', 1: 'update', 2: { ad_storage: 'granted', analytics_storage: 'granted' } }]; }
  ].forEach((setup) => {
    const refusedJar = Object.create(null);
    refusedJar.ct_consent = pluginConsent(REJECT);
    const tab = makeContext(new Storage(), refusedJar, { cmpSource: 'auto' }, setup);
    assert.strictEqual(tab.window.ClickTrailConsent.isGranted(), false, 'a repeated grant must not undo a banner refusal');
    assert.ok(refusedJar.ct_consent, 'nor remove it');
  });
}

function testBannerCookieNamedLikeTheServerCookie() {
  const shared = (cmpSource) => ({ cmpSource, cookieName: 'ct_consent_state' });
  const granted = (w) => { w.Cookiebot = { hasResponse: true, consent: { statistics: true, marketing: true } }; };
  const jar = Object.create(null);
  const storage = new Storage();
  for (let page = 1; page <= 3; page += 1) {
    makeContext(storage, jar, shared('cookiebot'), granted);
    assert.strictEqual(jar.ct_consent_state && serverCookie(jar).marketing, true, `page ${page}: the decision must stay in the cookie`);
  }
  const deniedJar = Object.create(null);
  makeContext(new Storage(), deniedJar, shared('custom')).window.ClickTrailConsent.deny('my-cmp');
  assert.strictEqual(serverCookie(deniedJar).marketing, false, 'a refusal must stay in the cookie too');

  // A default grant in that cookie is no banner answer, whoever reads it.
  const defaultJar = Object.create(null);
  defaultJar.ct_consent_state = encodeURIComponent(JSON.stringify({ marketing: true, analytics: true, updatedAt: 1700000000000, source: 'mode-default-granted' }));
  const required = makeContext(new Storage(), defaultJar, shared('plugin'));
  required.window.ClickTrailConsent.update(ACCEPT, 'plugin-cookie');
  assert.strictEqual(required.window.ClickTrailConsent.isGranted(), false, 'a default grant must not count once consent is required');

  // Nor is a default denial: it must not hold off the CMP. A grant without a source is a default where none is required.
  const timeoutJar = Object.create(null);
  timeoutJar.ct_consent_state = encodeURIComponent(JSON.stringify({ marketing: false, analytics: false, updatedAt: 1700000000000, source: 'timeout-fallback-denied' }));
  assert.strictEqual(makeContext(new Storage(), timeoutJar, shared('auto'), granted).window.ClickTrailConsent.isGranted(), true);
  const legacyJar = Object.create(null);
  legacyJar.ct_consent_state = pluginConsent(ACCEPT);
  assert.strictEqual(makeContext(new Storage(), legacyJar, Object.assign(shared('cookiebot'), { fallbackGranted: true })).window.ClickTrailConsent.isGranted(), true);

  // A refusal an older version left there without a source still beats a stored CMP grant.
  const refusedJar = Object.create(null);
  refusedJar.ct_consent_state = pluginConsent(REJECT);
  const refusedStorage = new Storage();
  refusedStorage.setItem('ct_consent_v1', envelope(true, 'cookiebot'));
  assert.strictEqual(makeContext(refusedStorage, refusedJar, shared('plugin')).window.ClickTrailConsent.isGranted(), false);

  // Accept that yields to a live CMP refusal must not leave the banner's grant in the cookie.
  const liveJar = Object.create(null);
  const live = makeContext(new Storage(), liveJar, shared('auto'));
  live.window.ClickTrailConsent.deny('cookiebot');
  liveJar.ct_consent_state = pluginConsent(ACCEPT);
  live.window.ClickTrailConsent.update(ACCEPT, 'plugin-banner');
  assert.strictEqual(serverCookie(liveJar).marketing, false);
}

function testGoogleConsentDefaultsWithoutConsentRequired() {
  const load = (defaults, config) => makeContext(new Storage(), Object.create(null), config, (w) => {
    w.dataLayer = defaults.map((values) => ({ 0: 'consent', 1: 'default', 2: values }));
  }).window.ClickTrailConsent;
  const everywhere = { ad_storage: 'granted', analytics_storage: 'granted' };
  const inEurope = { ad_storage: 'denied', analytics_storage: 'denied', region: ['AT', 'BE'] };
  ['gtm', 'auto'].forEach((cmpSource) => {
    const relaxed = { cmpSource, fallbackGranted: true };
    assert.strictEqual(load([everywhere, inEurope], relaxed).isGranted(), true, cmpSource + ': a denial for some regions must not deny everyone');
    assert.strictEqual(load([inEurope, everywhere], relaxed).isGranted(), false, cmpSource + ': a regional denial listed first still denies');
    assert.strictEqual(load([inEurope], relaxed).isGranted(), false, cmpSource + ': so does a regional denial alone');
    const analyticsOnly = load([{ ad_storage: 'denied', analytics_storage: 'granted' }], relaxed).getState();
    assert.deepStrictEqual([analyticsOnly.marketing, analyticsOnly.analytics], [false, true]);

    const required = { cmpSource, fallbackGranted: false };
    assert.strictEqual(load([everywhere, inEurope], required).isGranted(), false, cmpSource + ': with consent required no default grants');
    assert.strictEqual(load([everywhere], required).isResolved(), false);
  });
}

// Loads a page with the bridge and the banner script.
function bannerShown(storage, jar, config, setup) {
  const tab = makeContext(storage, jar, config, setup);
  let shown = false;
  const element = () => ({ setAttribute() {}, appendChild() {}, addEventListener() {} });
  tab.document.createElement = element;
  tab.document.body = { appendChild() { shown = true; } };
  vm.runInNewContext(bannerSource, { window: tab.window, document: tab.document, CustomEvent: class { constructor(type, options) { this.type = type; this.detail = options.detail; } } });
  return shown;
}

function testBannerStaysAwayAfterRejectWithoutConsentRequired() {
  const reject = (config) => {
    const jar = Object.create(null);
    const storage = new Storage();
    const tab = makeContext(storage, jar, config);
    const other = makeContext(storage, jar, config);
    clickBanner(tab, jar, REJECT);
    other.window.dispatchEvent({ type: 'storage', key: 'ct_consent_v1', newValue: storage.getItem('ct_consent_v1') });
    return [storage, jar];
  };

  const relaxed = { cmpSource: 'plugin', fallbackGranted: true };
  const [storage, jar] = reject(relaxed);
  [1, 2].forEach((page) => assert.strictEqual(bannerShown(storage, jar, relaxed), false, `page ${page}: the banner must not ask again`));
  assert.strictEqual(makeContext(storage, jar, relaxed).window.ClickTrailConsent.isGranted(), false, 'the refusal holds');

  // A stale grant in the banner cookie still goes.
  jar.ct_consent = pluginConsent(ACCEPT);
  makeContext(storage, jar, relaxed);
  assert.strictEqual(jar.ct_consent, undefined, 'only a refusal is kept');

  // Unchanged: these ask again after Reject.
  [{ cmpSource: 'plugin' }, { cmpSource: 'auto' }, { cmpSource: 'auto', fallbackGranted: true }].forEach((config) => {
    assert.strictEqual(bannerShown(...reject(config), config), true, JSON.stringify(config));
  });
}

function testRepeatedUpdateAndStoredStates() {
  const granted = (w) => { w.dataLayer = [{ 0: 'consent', 1: 'update', 2: { ad_storage: 'granted', analytics_storage: 'granted' } }]; };
  const load = (cmpSource, stored, setup = granted) => {
    const storage = new Storage();
    storage.setItem('ct_consent_v1', stored);
    return makeContext(storage, Object.create(null), { cmpSource }, setup).window.ClickTrailConsent;
  };
  // In auto mode the page's Google consent update must not undo a refusal another source stored.
  assert.strictEqual(load('auto', envelope(false, 'cookieyes')).isGranted(), false, 'a repeated update must not undo a stored refusal');
  const withdrawn = (w) => { w.dataLayer = [{ 0: 'consent', 1: 'update', 2: { ad_storage: 'denied', analytics_storage: 'denied' } }]; };
  assert.strictEqual(load('auto', envelope(true, 'cookieyes'), withdrawn).isGranted(), false, 'a refusal always counts');
  assert.strictEqual(load('auto', envelope(false, 'gcm-datalayer-update')).isGranted(), true, 'it replaces an older update');
  assert.strictEqual(load('gtm', envelope(false, 'cookieyes')).isGranted(), true, 'the configured source decides');
  // A stored default is no refusal, so the update fills in for it.
  assert.strictEqual(load('auto', envelope(false, 'timeout-fallback-denied')).isGranted(), true, 'an update replaces a stored default denial');

  // localStorage and the cookie can disagree when another subdomain shares the cookie: the newest decision wins.
  const pair = (storedGrant, storedAt, cookieAt) => {
    const storage = new Storage();
    storage.setItem('ct_consent_v1', envelope(storedGrant, 'cookiebot', storedAt));
    const jar = Object.create(null);
    jar.ct_consent_state = encodeURIComponent(JSON.stringify({ marketing: !storedGrant, analytics: !storedGrant, updatedAt: cookieAt, source: 'cookiebot' }));
    return makeContext(storage, jar, { cmpSource: 'cookiebot' }).window.ClickTrailConsent.isGranted();
  };
  assert.strictEqual(pair(true, 1000, 2000), false, 'a newer refusal in the cookie wins');
  assert.strictEqual(pair(false, 2000, 1000), false, 'a newer refusal in localStorage wins');
}

function testRefusalAnOlderVersionDroppedCanBeChanged() {
  const granted = (w) => { w.Cookiebot = { hasResponse: true, consent: { statistics: true, marketing: true } }; };
  [
    ['plugin', envelope(false, 'timeout-fallback-denied'), undefined],
    ['auto', envelope(false, 'timeout-fallback-denied'), undefined],
    ['auto', envelope(true, 'cookiebot'), granted]
  ].forEach(([cmpSource, stored, setup]) => {
    const storage = new Storage();
    storage.setItem('ct_consent_v1', stored);
    const jar = Object.create(null);
    jar.ct_consent = pluginConsent(REJECT);
    assert.strictEqual(bannerShown(storage, jar, { cmpSource }, setup), true, `${cmpSource} ${stored}: the banner must be there to accept`);
    assert.strictEqual(serverCookie(jar).marketing, false, 'the refusal reaches the server cookie');
    const tab = makeContext(storage, jar, { cmpSource }, setup);
    assert.strictEqual(tab.window.ClickTrailConsent.isGranted(), false, 'and holds');
    clickBanner(tab, jar, ACCEPT);
    assert.strictEqual(tab.window.ClickTrailConsent.isGranted(), true);
  });

  // With the banner as source, one dropped after a CMP grant holds, and the banner stays away as before.
  const movedJar = Object.create(null);
  movedJar.ct_consent = pluginConsent(REJECT);
  const movedStorage = new Storage();
  movedStorage.setItem('ct_consent_v1', envelope(true, 'cookiebot'));
  assert.strictEqual(bannerShown(movedStorage, movedJar, { cmpSource: 'plugin' }), false);
  assert.strictEqual(makeContext(movedStorage, movedJar, { cmpSource: 'plugin' }).window.ClickTrailConsent.isGranted(), false);
  // With a CMP as source, that CMP's stored grant is newer than the old banner's cookie.
  assert.strictEqual(makeContext(movedStorage, movedJar, { cmpSource: 'cookiebot' }).window.ClickTrailConsent.isGranted(), true);

  // A refusal that is only in the banner cookie keeps the banner away, as it always did.
  const jar = Object.create(null);
  jar.ct_consent = pluginConsent(REJECT);
  assert.strictEqual(bannerShown(new Storage(), jar, { cmpSource: 'plugin' }), false);
}

function testBannerAsksAgainWhenItsCookieIsTheServerCookie() {
  const visit = (cmpSource, answer) => {
    const config = { cmpSource, cookieName: 'ct_consent_state' };
    const jar = Object.create(null);
    const storage = new Storage();
    const tab = timedContext(storage, jar, config);
    answer(tab, jar);
    return bannerShown(storage, jar, config);
  };
  const click = (state) => (tab, jar) => {
    jar.ct_consent_state = pluginConsent(state);
    tab.window.ClickTrailConsent.update(state, 'plugin-banner');
  };
  ['plugin', 'auto'].forEach((cmpSource) => {
    assert.strictEqual(visit(cmpSource, (tab) => tab.expire()), true, `${cmpSource}: an ignored banner must come back`);
    assert.strictEqual(visit(cmpSource, click(REJECT)), true, `${cmpSource}: the banner must come back after Reject`);
    assert.strictEqual(visit(cmpSource, click(ACCEPT)), false, `${cmpSource}: Accept is an answer`);
    assert.strictEqual(visit(cmpSource, (tab) => tab.window.ClickTrailConsent.grant('my-cmp')), false, `${cmpSource}: so is a grant by the site`);

    // A default grant kept from when consent was not required is no answer, and Google must not hear of one.
    ['mode-default-granted', 'timeout-fallback-granted'].forEach((source) => {
      const jar = Object.create(null);
      jar.ct_consent_state = encodeURIComponent(JSON.stringify({ marketing: true, analytics: true, updatedAt: 1700000000000, source }));
      let page;
      const shown = bannerShown(new Storage(), jar, { cmpSource, cookieName: 'ct_consent_state' }, (w) => { page = w; });
      const updates = page.dataLayer.filter((entry) => entry && entry[0] === 'consent' && entry[1] === 'update');
      assert.strictEqual(updates.length, 0, `${cmpSource} ${source}: no consent update may reach Google`);
      assert.strictEqual(shown, true, `${cmpSource} ${source}: the banner must ask`);

      // Where consent is not required the default applies, but the visitor has still not answered.
      const relaxed = { cmpSource, cookieName: 'ct_consent_state', fallbackGranted: true };
      const relaxedStorage = new Storage();
      relaxedStorage.setItem('ct_consent_v1', envelope(true, source));
      assert.strictEqual(bannerShown(relaxedStorage, jar, relaxed), true, `${cmpSource} ${source}: consent not required, the banner must ask`);
      assert.strictEqual(makeContext(relaxedStorage, jar, relaxed).window.ClickTrailConsent.isGranted(), true);
    });
  });
}

function testRefusalDroppedAfterADefaultGrantCanBeChanged() {
  ['timeout-fallback-granted', 'mode-default-granted'].forEach((source) => {
    const config = { cmpSource: 'auto', fallbackGranted: true };
    const jar = Object.create(null);
    jar.ct_consent = pluginConsent(REJECT);
    const storage = new Storage();
    storage.setItem('ct_consent_v1', envelope(true, source));
    const cookiebot = { hasResponse: false, consent: {} };
    const setup = (w) => { w.Cookiebot = cookiebot; };

    assert.strictEqual(bannerShown(storage, jar, config, setup), true, `${source}: the banner must be there to change the refusal`);
    const tab = makeContext(storage, jar, config, setup);
    assert.strictEqual(tab.window.ClickTrailConsent.isGranted(), false, `${source}: the refusal holds`);
    assert.strictEqual(serverCookie(jar).marketing, false, `${source}: on the server too`);

    // The CMP declines, then accepts: from its own answer on, it decides.
    cookiebot.hasResponse = true;
    tab.window.dispatchEvent({ type: 'CookiebotOnDecline' });
    cookiebot.consent = { marketing: true, statistics: true };
    tab.window.dispatchEvent({ type: 'CookiebotOnAccept' });
    assert.strictEqual(tab.window.ClickTrailConsent.isGranted(), true, `${source}: the CMP can be answered again`);
  });

  // With the banner as source and consent not required, a visitor who rejected is still not asked again.
  const jar = Object.create(null);
  jar.ct_consent = pluginConsent(REJECT);
  const storage = new Storage();
  storage.setItem('ct_consent_v1', envelope(true, 'mode-default-granted'));
  const relaxed = { cmpSource: 'plugin', fallbackGranted: true };
  [1, 2].forEach((page) => assert.strictEqual(bannerShown(storage, jar, relaxed), false, `page ${page}: the banner stays away`));
  assert.strictEqual(makeContext(storage, jar, relaxed).window.ClickTrailConsent.isGranted(), false);
}

function testAcceptInAnotherTabReplacesReject() {
  ['plugin', 'auto'].forEach((cmpSource) => {
    const jar = Object.create(null);
    const storage = new Storage();
    const tabs = [1, 2].map(() => makeContext(storage, jar, { cmpSource }));
    const answer = (tab, other, state) => {
      clickBanner(tab, jar, state);
      other.window.dispatchEvent({ type: 'storage', key: 'ct_consent_v1', newValue: storage.getItem('ct_consent_v1') });
    };
    const granted = () => tabs.map((tab) => tab.window.ClickTrailConsent.isGranted());

    answer(tabs[0], tabs[1], REJECT);
    assert.deepStrictEqual(granted(), [false, false], `${cmpSource}: Reject reaches both tabs`);
    answer(tabs[1], tabs[0], ACCEPT);
    assert.deepStrictEqual(granted(), [true, true], `${cmpSource}: Accept in the other tab replaces it in both`);
    assert.strictEqual(serverCookie(jar).marketing, true);
    assert.strictEqual(bannerShown(storage, jar, { cmpSource }), false, `${cmpSource}: and stays the answer on the next page`);
    assert.strictEqual(makeContext(storage, jar, { cmpSource }).window.ClickTrailConsent.isGranted(), true);
  });
}

let failures = 0;
[
  testAcceptInAnotherTabReplacesReject,
  testRefusalDroppedAfterADefaultGrantCanBeChanged,
  testBannerAsksAgainWhenItsCookieIsTheServerCookie,
  testRefusalAnOlderVersionDroppedCanBeChanged,
  testRepeatedUpdateAndStoredStates,
  testBannerStaysAwayAfterRejectWithoutConsentRequired,
  testGoogleConsentDefaultsWithoutConsentRequired,
  testBannerCookieNamedLikeTheServerCookie,
  testSiteGrantReplacesAnOldBannerRefusal,
  testBannerAcceptLiftsAStoredRefusal,
  testBannerAcceptYieldsToALiveRefusal,
  testBannerAnswersReplaceDefaults,
  testNoGrantUndoesAnotherSourcesRefusal,
  testStoredDefaultGrantIsNoDecision,
  testDefaultsNeverCrossTabsOverADecision,
  testGoogleConsentCommands,
  testMoveFromBannerToCmp
].forEach((test) => {
  try {
    test();
  } catch (error) {
    failures += 1;
    console.error(`${test.name}: ${error.message}`);
  }
});
assert.strictEqual(failures, 0, `${failures} consent ranking test(s) failed`);

testGrantWithdrawalRetryAndReload();
testServerCookieFallback();
testCrossTabStorageEvent();
testComplianzCategoriesAndChanges();
testCookieYesAndWpConsentApi();
testWpConsentApiServiceConsent();
console.log('Consent bridge browser-boundary tests passed.');
