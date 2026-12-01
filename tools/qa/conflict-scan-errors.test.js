// Conflict Scan failure messages (#248).
//
// Runs the real admin-diagnostics.js in a vm, clicks "Run Conflict Scan" against a stubbed
// fetch, and checks that each failure names its cause instead of the bare "Conflict scan failed."
const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const SOURCE = fs.readFileSync(path.join(__dirname, '..', '..', 'assets/js/admin-diagnostics.js'), 'utf8');

function element(id) {
  const listeners = {};
  return {
    id, textContent: '', innerHTML: '',
    addEventListener(type, fn) { listeners[type] = fn; },
    click() { listeners.click({ preventDefault() {} }); },
  };
}

// fetchImpl(url, init) returns what fetch would: a Promise of a Response-like object, or a rejection.
async function runScan(fetchImpl, { timers } = {}) {
  const els = {
    // init() bails out unless the Test Endpoint card is on the page too.
    'clicutcl-test-endpoint': element('test'),
    'clicutcl-test-endpoint-status': element('test-status'),
    'clicutcl-run-conflict-scan': element('btn'),
    'clicutcl-conflict-scan-status': element('status'),
    'clicutcl-conflict-scan-results': element('results'),
  };
  const document = {
    readyState: 'complete',
    getElementById: (id) => els[id] || null,
    addEventListener() {},
  };
  const window = {
    clicutclDiagnostics: { ajaxUrl: 'https://example.test/wp-admin/admin-ajax.php', nonce: 'n', strings: {} },
  };
  const context = vm.createContext({
    window, document, URLSearchParams, AbortController, fetch: fetchImpl,
    setTimeout: timers ? timers.setTimeout : setTimeout,
    clearTimeout: timers ? timers.clearTimeout : clearTimeout,
  });
  vm.runInContext(SOURCE, context, { filename: 'admin-diagnostics.js' });

  els['clicutcl-run-conflict-scan'].click();
  assert.strictEqual(els['clicutcl-conflict-scan-status'].textContent, 'Scanning...');
  for (let i = 0; i < 10; i++) await new Promise((r) => setImmediate(r));
  return { status: els['clicutcl-conflict-scan-status'].textContent, results: els['clicutcl-conflict-scan-results'].innerHTML };
}

const respond = (status, body) => () => Promise.resolve({
  status,
  text: () => Promise.resolve(body),
  json: () => Promise.resolve().then(() => JSON.parse(body)),
});

const tests = {
  async 'successful scan renders the report unchanged'() {
    const out = await runScan(respond(200, JSON.stringify({ success: true, data: { message: 'No conflicts found.', html: '<p>ok</p>' } })));
    assert.strictEqual(out.status, 'No conflicts found.');
    assert.strictEqual(out.results, '<p>ok</p>');
  },

  async 'expired nonce (-1, 403) says to reload'() {
    const out = await runScan(respond(403, '-1'));
    assert.match(out.status, /^Conflict scan failed\. HTTP 403: the security check failed/);
    assert.match(out.status, /Reload this page/);
  },

  async 'unknown action (0, 400) says to log in again'() {
    const out = await runScan(respond(400, '0'));
    assert.match(out.status, /^Conflict scan failed\. HTTP 400: WordPress did not run the scan \(response 0\)/);
  },

  async 'JSON error names status, code and server message'() {
    const body = JSON.stringify({ success: false, data: { code: 'conflict_scan_failed', message: 'The scan stopped with a PHP error: boom (x.php:3)' } });
    const out = await runScan(respond(500, body));
    assert.strictEqual(out.status, 'Conflict scan failed. HTTP 500 (conflict_scan_failed): The scan stopped with a PHP error: boom (x.php:3)');
  },

  async 'capability failure shows 403 and the message'() {
    const out = await runScan(respond(403, JSON.stringify({ success: false, data: { code: 'forbidden', message: 'Forbidden' } })));
    assert.strictEqual(out.status, 'Conflict scan failed. HTTP 403 (forbidden): Forbidden');
  },

  async 'HTML error page shows status and a tag-free excerpt'() {
    const html = '<html><body><h1>There has been a critical error on this website.</h1><script>x()</script></body></html>';
    const out = await runScan(respond(500, html));
    assert.match(out.status, /^Conflict scan failed\. HTTP 500: the server sent an unexpected response/);
    assert.match(out.status, /There has been a critical error on this website\./);
    assert.ok(!/[<>]/.test(out.status), 'no markup in the status text');
  },

  async 'network failure names admin-ajax.php being unreachable'() {
    const out = await runScan(() => Promise.reject(new TypeError('Failed to fetch')));
    assert.match(out.status, /^Conflict scan failed\. admin-ajax\.php could not be reached/);
  },

  async 'no response within the timeout is reported, not left on Scanning...'() {
    let fire = null;
    const timers = { setTimeout: (fn) => { fire = fn; return 1; }, clearTimeout() {} };
    const hanging = (url, init) => new Promise((resolve, reject) => {
      init.signal.addEventListener('abort', () => {
        const err = new Error('aborted'); err.name = 'AbortError'; reject(err);
      });
    });
    const pending = runScan(hanging, { timers });
    await new Promise((r) => setImmediate(r));
    assert.ok(fire, 'a timeout was scheduled');
    fire();
    const out = await pending;
    assert.match(out.status, /^Conflict scan failed\. No response after 90 seconds/);
  },
};

(async () => {
  let failed = 0;
  for (const [name, fn] of Object.entries(tests)) {
    try {
      await fn();
      console.log('ok - ' + name);
    } catch (err) {
      failed++;
      console.log('not ok - ' + name + '\n  ' + (err && err.message));
    }
  }
  if (failed) {
    console.log(failed + ' failing');
    process.exit(1);
  }
})();
