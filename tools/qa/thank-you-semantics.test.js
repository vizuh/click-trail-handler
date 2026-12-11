// Thank-you page semantics (specs/014-conversion-semantics, US6).
//
// Runs the real events script in a vm with a stubbed consent bridge and asserts that a matched
// thank-you page pushes the `ct_thank_you_view` funnel step (dataLayer only, never the server
// route), that `thank_you_lead` decides whether the page is also a `lead`, that the session
// evidence markers are written only with consent and cleared on withdrawal, and that the
// WooCommerce order-received page defers to the step PHP prints there.
const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const source = fs.readFileSync(path.join(__dirname, '..', '..', 'assets/js/clicutcl-events.js'), 'utf8');

class Bus {
  constructor() { this.listeners = Object.create(null); }
  addEventListener(type, fn) {
    if (typeof fn !== 'function') return;
    (this.listeners[type] || (this.listeners[type] = [])).push(fn);
  }
  removeEventListener(type, fn) {
    this.listeners[type] = (this.listeners[type] || []).filter((entry) => entry !== fn);
  }
  dispatchEvent(event) {
    (this.listeners[event.type] || []).slice().forEach((fn) => fn.call(this, event));
    return true;
  }
}

class FakeStorage {
  constructor(seed = {}) { this.values = Object.assign(Object.create(null), seed); }
  getItem(key) { return key in this.values ? this.values[key] : null; }
  setItem(key, value) { this.values[key] = String(value); }
  removeItem(key) { delete this.values[key]; }
  key(index) { return Object.keys(this.values)[index] || null; }
  get length() { return Object.keys(this.values).length; }
}

function boot({ granted = true, pathname = '/thanks', thankYouLead, orderReceived = false, session = {}, matchers = ['/thanks'] } = {}) {
  const consent = { granted };
  const sent = [];
  const document = new Bus();
  Object.assign(document, {
    readyState: 'complete',
    referrer: '',
    title: 'Thanks',
    cookie: '',
    querySelectorAll: () => [],
    querySelector: () => null,
  });
  const config = {
    enabled: true,
    transportEnabled: true,
    eventsBatchUrl: 'https://example.test/wp-json/clicutcl/v2/events/batch',
    eventsToken: 'token',
    thankYouMatchers: matchers,
    wooCommerce: { orderReceived },
    iframeOrigins: [],
  };
  if (thankYouLead !== undefined) config.thankYouLead = thankYouLead;
  const window = new Bus();
  Object.assign(window, {
    document,
    location: { href: 'https://example.test' + pathname, search: '', protocol: 'https:', hostname: 'example.test', origin: 'https://example.test', pathname },
    navigator: { userAgent: 'Mozilla/5.0', maxTouchPoints: 0 },
    innerWidth: 1280,
    innerHeight: 800,
    crypto: require('crypto').webcrypto,
    localStorage: new FakeStorage(),
    sessionStorage: new FakeStorage(session),
    dataLayer: [],
    console: { log() {}, warn() {}, error() {} },
    setTimeout: () => 0,
    clearTimeout() {},
    fetch: (url, init) => { sent.push({ url, body: JSON.parse(init.body) }); return Promise.resolve({ ok: true }); },
    URL,
    URLSearchParams,
    clicutclEventsConfig: config,
    ClickTrailConsent: {
      isResolved: () => true,
      isGranted: () => consent.granted,
      getState: () => ({ marketing: consent.granted, analytics: consent.granted }),
    },
  });
  window.window = window;
  vm.runInContext(source, vm.createContext(window), { filename: 'clicutcl-events.js' });

  const pushed = (name) => window.dataLayer.filter((entry) => !name || entry.event === name);
  const sentNames = () => sent.flatMap((request) => request.body.events.map((event) => event.meta && event.meta.source_event));
  const storage = () => Object.keys(window.sessionStorage.values).sort();
  const submit = () => {
    const form = { getAttribute: () => null, dataset: {}, className: '' };
    document.dispatchEvent({ type: 'submit', target: { closest: () => form } });
  };
  const cf7 = (contactFormId) => document.dispatchEvent({ type: 'wpcf7mailsent', detail: { contactFormId, unitTag: 'u' + contactFormId } });
  const withdraw = () => {
    consent.granted = false;
    document.dispatchEvent({ type: 'ct:consentResolved', detail: { marketing: false } });
  };
  return { window, consent, pushed, sent, sentNames, storage, submit, cf7, withdraw };
}

// The legacy thank-you lead as 1.16.0 pushed it, minus the generated IDs.
function legacyLeadShape(entry) {
  const copy = JSON.parse(JSON.stringify(entry));
  delete copy.event_id;
  delete copy.ct_session_id;
  delete copy.visitor_id;
  delete copy.marketing_trail;
  return copy;
}

const tests = {
  'never: one step event, no lead, and no server send for the step'() {
    const page = boot({ thankYouLead: 'never' });
    const steps = page.pushed('ct_thank_you_view');
    assert.strictEqual(steps.length, 1);
    assert.strictEqual(JSON.stringify(steps[0].thank_you), JSON.stringify({ context: 'lead_thank_you' }));
    assert.strictEqual(steps[0].datalayer_version, '2.0.0');
    assert.ok(steps[0].event_id, 'step carries an event id');
    assert.strictEqual(page.pushed('lead').length, 0);
    assert.ok(!page.sentNames().includes('ct_thank_you_view'), 'the step never reaches the server route');
    assert.strictEqual(page.window.sessionStorage.getItem('ct_thankyou_view_/thanks'), '1');
  },

  'the step event carries no identifiers, attribution, URL or value'() {
    const page = boot({ thankYouLead: 'never' });
    const step = page.pushed('ct_thank_you_view')[0];
    assert.deepStrictEqual(Object.keys(step).sort(), ['datalayer_version', 'event', 'event_id', 'thank_you']);
    assert.ok(!/example\.test|\/thanks/.test(JSON.stringify(step)), 'no URL or path in the step');
  },

  'a reload in the same tab pushes no second step'() {
    const first = boot({ thankYouLead: 'never' });
    const reload = boot({ thankYouLead: 'never', session: first.window.sessionStorage.values });
    assert.strictEqual(reload.pushed('ct_thank_you_view').length, 0);
  },

  'always (and a missing setting): step, then the legacy lead unchanged, once per path'() {
    [undefined, 'always', 'bogus'].forEach((mode) => {
      const page = boot({ thankYouLead: mode });
      assert.deepStrictEqual(page.pushed().map((entry) => entry.event), ['ct_thank_you_view', 'lead'], String(mode));
      const lead = page.pushed('lead')[0];
      assert.deepStrictEqual(legacyLeadShape(lead), {
        lead_context: { provider: 'redirect_thank_you', submit_status: 'success' },
        event: 'lead',
        datalayer_version: '2.0.0',
      });
      assert.ok(lead.marketing_trail && lead.event_id && lead.ct_session_id, 'the lead keeps its pushEvent() envelope');
      assert.ok(page.sentNames().includes('lead'), 'the legacy lead still reaches the server route');
      assert.strictEqual(page.window.sessionStorage.getItem('ct_lead_seen'), null, 'the thank-you lead is not evidence of a form lead');

      const reload = boot({ thankYouLead: mode, session: page.window.sessionStorage.values });
      assert.strictEqual(reload.pushed().length, 0, 'ct_thankyou_lead_<path> and ct_thankyou_view_<path> stop a reload');
    });
  },

  'fallback with an earlier form lead in the tab: step only'() {
    const page = boot({ thankYouLead: 'fallback', session: { ct_lead_seen: '1' } });
    assert.deepStrictEqual(page.pushed().map((entry) => entry.event), ['ct_thank_you_view']);
  },

  'fallback with an earlier form submit in the tab: step only'() {
    const page = boot({ thankYouLead: 'fallback', session: { ct_form_submit_seen: '1' } });
    assert.deepStrictEqual(page.pushed().map((entry) => entry.event), ['ct_thank_you_view']);
  },

  'fallback without evidence: step and one lead'() {
    const page = boot({ thankYouLead: 'fallback' });
    assert.deepStrictEqual(page.pushed().map((entry) => entry.event), ['ct_thank_you_view', 'lead']);
    assert.strictEqual(page.window.sessionStorage.getItem('ct_thankyou_lead_/thanks'), '1');
  },

  'a form lead and a form submit write the session evidence'() {
    const page = boot({ pathname: '/contact', thankYouLead: 'fallback' });
    page.cf7(12);
    assert.strictEqual(page.pushed('lead').length, 1);
    assert.strictEqual(page.window.sessionStorage.getItem('ct_lead_seen'), '1');
    page.submit();
    assert.strictEqual(page.window.sessionStorage.getItem('ct_form_submit_seen'), '1');
  },

  'consent denied: nothing pushed and nothing written'() {
    const page = boot({ granted: false, thankYouLead: 'always' });
    page.submit();
    page.cf7(12);
    assert.strictEqual(page.pushed().length, 0);
    assert.deepStrictEqual(page.storage(), []);
  },

  'withdrawal clears the step, lead and evidence markers'() {
    const page = boot({ thankYouLead: 'always', session: { ct_thankyou_view_4815: '1', ct_thankyou_view_edd_7: '1' } });
    page.submit();
    page.cf7(12);
    assert.ok(page.storage().includes('ct_lead_seen'));
    assert.ok(page.storage().includes('ct_form_submit_seen'));
    page.withdraw();
    assert.deepStrictEqual(page.storage().filter((key) => /^ct_(thankyou_|lead_seen|form_submit_seen)/.test(key)), []);
  },

  'order-received page: no JS step (PHP prints the order_confirmation step), never and fallback push nothing'() {
    ['never', 'fallback'].forEach((mode) => {
      const page = boot({ thankYouLead: mode, orderReceived: true });
      assert.strictEqual(page.pushed().length, 0, mode);
      assert.strictEqual(page.window.sessionStorage.getItem('ct_thankyou_view_/thanks'), null, mode);
    });
  },

  'order-received page in legacy always mode: no JS step, the legacy lead is unchanged'() {
    const page = boot({ thankYouLead: 'always', orderReceived: true });
    assert.deepStrictEqual(page.pushed().map((entry) => entry.event), ['lead']);
  },

  'an unmatched page pushes no step'() {
    const page = boot({ pathname: '/about', thankYouLead: 'never' });
    assert.strictEqual(page.pushed('ct_thank_you_view').length, 0);
  },
};

let failed = 0;
Object.entries(tests).forEach(([name, run]) => {
  try {
    run();
    console.log('ok - ' + name);
  } catch (error) {
    failed += 1;
    console.log('not ok - ' + name + '\n  ' + String(error && error.stack).split('\n').slice(0, 4).join('\n  '));
  }
});
if (failed) {
  console.error(failed + ' thank-you semantics check(s) failed.');
  process.exit(1);
}
console.log('Thank-you semantics checks passed.');
