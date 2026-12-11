// Admin-side acceptance checks for the Conversions screen, CSV export and review request.
const { chromium } = require('playwright');
const fs = require('fs');
const base = 'http://127.0.0.1:8099';
const out = process.argv[2] || '.';
const results = [];
const check = (name, ok, detail = '') => { results.push({ name, ok: !!ok, detail }); };

async function login(browser, user, pass) {
  const ctx = await browser.newContext({ acceptDownloads: true });
  const page = await ctx.newPage();
  await page.goto(`${base}/wp-login.php`);
  await page.fill('#user_login', user);
  await page.fill('#user_pass', pass);
  await Promise.all([page.waitForNavigation(), page.click('#wp-submit')]);
  return { ctx, page };
}

(async () => {
  const browser = await chromium.launch();
  const { ctx, page } = await login(browser, 'admin', 'e2e-admin-pass');
  const url = `${base}/wp-admin/admin.php?page=clicutcl-conversions`;
  await page.goto(url);
  await page.screenshot({ path: `${out}/conversions-admin.png`, fullPage: true });
  const html = await page.content();
  check('heading Conversions', (await page.textContent('h1')).includes('Conversions'));
  const rows = await page.$$('table.wp-list-table tbody tr');
  check('list shows rows', rows.length >= 3, `rows=${rows.length}`);
  check('unicode campaign rendered', html.includes('Promoção verão =1+1'));
  check('formula value rendered as text (escaped)', html.includes('=HYPERLINK(&quot;http://x.test&quot;)') || html.includes('=HYPERLINK("http://x.test")'));
  check('no raw <script> from data', !html.includes('<script>alert'));
  check('click id not shown', !html.includes('E2E-SECRET-GCLID-123'));
  check('integration label', html.includes('Contact Form 7'));
  check('review notice visible on ClickTrail screen', await page.isVisible('.clicutcl-review-request'));

  // Search filter via the form (nonce-gated GET).
  await page.fill('input[name="ct_search"]', 'dec-digest');
  await Promise.all([page.waitForNavigation(), page.click('form.clicutcl-conv-filters input[type=submit]')]);
  const filteredRows = await page.$$('table.wp-list-table tbody tr');
  const fhtml = await page.content();
  check('search filter narrows to 1 row', filteredRows.length === 1 && fhtml.includes('dec-digest'), `rows=${filteredRows.length}`);

  // Unfiltered export.
  await page.goto(url);
  const [dl] = await Promise.all([page.waitForEvent('download'), page.click('#clicutcl_export, input[name="clicutcl_export"]')]);
  const csvPath = `${out}/export.csv`;
  await dl.saveAs(csvPath);
  const csv = fs.readFileSync(csvPath, 'utf8');
  check('csv has BOM', csv.charCodeAt(0) === 0xfeff);
  check('csv header', csv.includes('conversion_id,created_at_utc,conversion_type,integration,attribution_status'));
  check('csv unicode', csv.includes('Promoção verão =1+1'));
  check('csv formula escaped', csv.includes(`"'=HYPERLINK(""http://x.test"")"`) && csv.includes("'=cmd") && csv.includes("'+email"));
  check('csv no click id', !csv.includes('E2E-SECRET-GCLID-123'));
  check('csv no visitor/session ids', !/visitor|session/i.test(csv.split('\n')[0]));
  const lines = csv.trim().split('\n');
  check('csv row count = rows on screen', lines.length - 1 === rows.length, `csv=${lines.length - 1} screen=${rows.length}`);

  // Expired filter link: filters dropped, warning shown.
  await page.goto(`${url}&ct_status=unattributed&_ctnonce=deadbeef00`);
  check('expired filter link warns', (await page.content()).includes('This filtered link has expired'));

  // Bad nonce on export as admin.
  const bad = await page.request.post(`${base}/wp-admin/admin-post.php`, { form: { action: 'clicutcl_export_conversions', _wpnonce: 'bad' } });
  check('export with bad nonce rejected', bad.status() === 403, `status=${bad.status()}`);

  // Review dismissal persists.
  await page.goto(url);
  await Promise.all([page.waitForNavigation(), page.click('.clicutcl-review-request a.button:not(.button-primary)')]);
  await page.goto(url);
  check('review notice gone after dismiss', !(await page.isVisible('.clicutcl-review-request')));
  await page.goto(`${base}/wp-admin/index.php`);
  check('review notice never on dashboard', !(await page.isVisible('.clicutcl-review-request')));

  // Subscriber.
  const sub = await login(browser, 'sub', 'e2e-sub-pass');
  const sresp = await sub.page.goto(url);
  const stext = await sub.page.content();
  check('subscriber blocked from screen', sresp.status() === 403 || /not allowed/i.test(stext), `status=${sresp.status()}`);
  // Subscriber with the admin's form nonce still fails capability (nonce is per-user anyway).
  const sexp = await sub.page.request.post(`${base}/wp-admin/admin-post.php`, { form: { action: 'clicutcl_export_conversions', _wpnonce: 'x' } });
  const sbody = await sexp.text();
  check('subscriber export rejected', sexp.status() === 403 && !sbody.includes('conversion_id'), `status=${sexp.status()}`);
  const sdis = await sub.page.request.get(`${base}/wp-admin/admin-post.php?action=clicutcl_review_request&do=dismiss`);
  check('subscriber review action rejected', sdis.status() === 403, `status=${sdis.status()}`);

  console.log(JSON.stringify(results, null, 1));
  await browser.close();
  process.exit(results.every(r => r.ok) ? 0 : 2);
})().catch(e => { console.error(e); process.exit(1); });
