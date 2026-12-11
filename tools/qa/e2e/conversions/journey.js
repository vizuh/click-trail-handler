// Usage: node journey.js <label> <query> [consent: none|deny|grant]
const { chromium } = require('playwright');
(async () => {
  const [label, query, consent] = process.argv.slice(2);
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ userAgent: 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36' });
  // ClickTrail skips automated browsers by design (navigator.webdriver); same mask as tools/qa/e2e.
  await ctx.addInitScript("Object.defineProperty(navigator, 'webdriver', { get: () => false })");
  const page = await ctx.newPage();
  const base = 'http://127.0.0.1:8099';
  if (consent === 'predeny' || consent === 'pregrant') {
    const ok = consent === 'pregrant';
    await ctx.addCookies([{ name: 'ct_consent', value: encodeURIComponent(JSON.stringify({ marketing: ok, analytics: ok })), url: base }]);
  }
  await page.goto(`${base}/?${query}`, { waitUntil: 'load' });
  if (consent === 'deny' || consent === 'grant') {
    await page.evaluate((c) => { document.cookie = 'ct_consent=' + encodeURIComponent(JSON.stringify({ marketing: c === 'grant', analytics: c === 'grant' })) + '; path=/'; }, consent);
  }
  await page.waitForTimeout(1500);
  await page.goto(`${base}/pricing/`, { waitUntil: 'load' });
  await page.goto(`${base}/contact/`, { waitUntil: 'load' });
  const cookies = (await ctx.cookies()).map(c => c.name);
  await page.fill('input[name="your-name"]', 'E2E ' + label);
  await page.fill('input[name="your-email"]', `e2e-${label}@example.test`);
  if (await page.$('input[name="your-subject"]')) await page.fill('input[name="your-subject"]', 'Subject ' + label);
  if (await page.$('textarea[name="your-message"]')) await page.fill('textarea[name="your-message"]', 'Message ' + label);
  const resp = page.waitForResponse(r => r.url().includes('/feedback') && r.request().method() === 'POST', { timeout: 20000 });
  await page.click('input[type="submit"], button[type="submit"]');
  const r = await resp;
  const body = await r.json().catch(() => ({}));
  console.log(JSON.stringify({ label, cf7_status: body.status, cookies }));
  await browser.close();
})().catch(e => { console.error(e); process.exit(1); });
