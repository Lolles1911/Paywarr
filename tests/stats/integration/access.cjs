// Who may open what, by direct URL, in a running Paymenter (tests/integration/run.sh).
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');

const base = process.env.BASE;
const tinker = (code) => execFileSync('docker', ['exec', '-w', '/app', process.env.CONTAINER, 'sh', '-ec',
  '. /usr/local/bin/paywarr-env; exec su-exec nginx php artisan tinker --execute="$0"', code]).toString().trim();

const pages = ['/admin/paywarr-stats-customers', '/admin/paywarr-stats-servers', '/admin/paywarr-stats-trends'];
const allowed = (status) => status === 200;
// Refused: Laravel's 404/403, or sent to sign in.
const refused = (status, url) => status === 404 || status === 403 || new URL(url).pathname === '/login';

(async () => {
  const browser = await chromium.launch();
  const errors = [];
  const check = (who, path, status, url, want) => {
    const ok = want === 'open' ? allowed(status) && new URL(url).pathname === path : refused(status, url);
    console.log(`${ok ? 'ok  ' : 'FAIL'} ${who.padEnd(9)} ${String(status).padEnd(4)} ${path} (${want})`);
    if (!ok) errors.push(`${who}: ${path} answered ${status} at ${url}, expected ${want}`);
  };
  const visit = async (page, path) => {
    const r = await page.goto(base + path, { waitUntil: 'domcontentloaded' });
    return [r ? r.status() : 0, page.url()];
  };
  const signIn = async (page, email) => {
    await page.goto(base + '/login', { waitUntil: 'networkidle' });
    await page.fill('input[type=email]', email);
    await page.fill('input[type=password]', 'Stats-pass-12345');
    await page.click('form button[type=submit]');
    await page.waitForURL((url) => url.pathname !== '/login');
  };

  // Signed out: everything sends to sign in.
  {
    const page = await browser.newPage();
    for (const path of ['/stats', '/stats/history', '/stats/playback', '/stats/poster/1', '/stats/admin', '/stats/admin/poster/1', ...pages]) check('anonymous', path, ...(await visit(page, path)), 'refused');
    await page.close();
  }

  // [account, may see viewing data]
  for (const [who, staff] of [['customer', false], ['services', false], ['viewing', false], ['both', true], ['admin', true]]) {
    const context = await browser.newContext();
    const page = await context.newPage();
    page.on('response', (r) => { if (r.status() >= 500) errors.push(`${who}: ${r.status()} ${r.url()}`); });
    await signIn(page, who + '@example.com');
    check(who, '/stats', ...(await visit(page, '/stats')), 'open'); // everyone signed in sees their own (here: nothing yet)
    check(who, '/stats/history', ...(await visit(page, '/stats/history?q=%3Cscript%3E&period=nope&page=-3')), 'open'); // their own history; odd filters ignored
    if (!(await page.locator('#paywarr-stats h1').innerText()).includes('Everything you watched')) errors.push(`${who}: /stats/history has no heading`);
    check(who, '/stats/playback', ...(await visit(page, '/stats/playback')), 'open'); // their own streams only (here: no user yet)
    if (!(await page.locator('#paywarr-stats h1').innerText()).includes('Check my playback')) errors.push(`${who}: /stats/playback has no heading`);
    const [posterStatus, posterUrl] = await visit(page, '/stats/poster/1');
    check(who, '/stats/poster/1', posterStatus, posterUrl, 'refused'); // no poster of their own: 404, never someone else's
    for (const path of ['/stats/admin', '/stats/admin/poster/1', ...pages]) {
      const [status, url] = await visit(page, path);
      // The overview's poster 1 doesn't exist here: 404 for staff too, but not 403 or a sign-in.
      const want = path === '/stats/admin/poster/1' ? 'refused' : (staff ? 'open' : 'refused');
      check(who, path, status, url, want);
    }
    if (staff) {
      // The menu item is there for them.
      await visit(page, '/admin/paywarr-stats-customers');
      if (!(await page.locator('a[href$="/admin/paywarr-stats-customers"]').count())) errors.push(`${who}: no menu item for the Viewing pages`);
    }
    await context.close();
  }

  // A customer's card: "Check account" runs the account check and shows it on the card.
  {
    const context = await browser.newContext();
    const page = await context.newPage();
    page.on('response', (r) => { if (r.status() >= 500) errors.push(`check: ${r.status()} ${r.url()}`); });
    await signIn(page, 'admin@example.com');
    const id = tinker('echo \\App\\Models\\User::where("email", "customer@example.com")->value("id");');
    await page.goto(`${base}/admin/paywarr-stats-customers?customer=${id}`, { waitUntil: 'networkidle' });
    await page.getByRole('button', { name: 'Check account' }).first().click();
    let text = '';
    try {
      await page.getByText('2. Subscriptions').waitFor({ timeout: 15000 });
      text = await page.locator('main').innerText();
    } catch (e) {
      text = String(e);
    }
    const ok = text.includes('Account check') && text.includes('1. Settings') && text.includes('No active or suspended Paywarr subscription');
    console.log(`${ok ? 'ok  ' : 'FAIL'} admin     Check account on a customer's card (no subscription here)`);
    if (!ok) errors.push(`Check account showed: ${text.slice(0, 500)}`);
    await context.close();
  }

  // A role changed while the page is open: its next Livewire request (Refresh) is refused.
  {
    const context = await browser.newContext();
    const page = await context.newPage();
    await signIn(page, 'both@example.com');
    await visit(page, '/admin/paywarr-stats-customers');
    tinker('$r = \\App\\Models\\Role::where("name", "Stats both")->first(); $r->permissions = ["admin.services.view", "admin.services.viewAny"]; $r->save(); echo "revoked";');
    // Livewire's endpoint ("/livewire/update", in Paymenter "/paymenter/update").
    const answer = page.waitForResponse((r) => r.request().method() === 'POST' && /\/update$/.test(new URL(r.url()).pathname), { timeout: 15000 });
    await page.getByRole('button', { name: 'Refresh' }).first().click();
    const status = (await answer).status();
    const ok = status === 403;
    console.log(`${ok ? 'ok  ' : 'FAIL'} both      ${status}  Refresh after the permission was taken away (refused)`);
    if (!ok) errors.push(`Refresh after losing the permission answered ${status}, expected 403`);
    await context.close();
  }

  await browser.close();
  if (errors.length) { console.error('Integration test failed:\n' + errors.join('\n')); process.exit(1); }
  console.log('All access checks passed.');
})().catch((e) => { console.error(e); process.exit(1); });
