// Sign-in and session regression tests against a running Paywarr container
// (docker/auth-test.sh starts it with PAYWARR_TEST_WHOAMI=1). Every check
// looks at the HTTP status and at the account that is actually signed in.
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { chromium } = require('playwright');

const base = process.env.BASE;
const container = process.env.CONTAINER;
const ids = JSON.parse(process.env.IDS); // {admin, customer, dupLower, dupUpper}
const phase = process.env.PHASE || 'all';

function php(code) {
  return execFileSync('docker', ['exec', '-w', '/app', container, 'sh', '-ec',
    '. /usr/local/bin/paywarr-env; exec su-exec nginx php artisan tinker --execute="$0"', code], { encoding: 'utf8' }).trim().split('\n').pop();
}

async function whoami(page) {
  const r = await page.request.get(base + '/paywarr-test/whoami', { maxRedirects: 0 });
  assert.equal(r.status(), 200, 'whoami answers');
  return (await r.json()).user;
}

async function status(page, path) {
  return (await page.request.get(base + path, { maxRedirects: 0 })).status();
}

async function login(page, email, password, remember = false) {
  await page.goto(base + '/login', { waitUntil: 'networkidle' });
  await page.locator('input[type=email]').fill(email);
  await page.locator('input[type=password]').fill(password);
  if (remember) await page.locator('input[name=remember]').check();
  await page.locator('form button[type=submit]').click();
  await page.waitForLoadState('networkidle');
  await page.waitForTimeout(500);
}

async function logout(page) {
  await page.goto(base + '/', { waitUntil: 'networkidle' });
  await page.evaluate(() => document.querySelector('button[wire\\:click="logout"]').click());
  await page.waitForLoadState('networkidle');
  await page.waitForTimeout(500);
}

async function cookie(context, name) {
  return (await context.cookies(base)).find(c => c.name === name);
}

const ADMIN = ['admin@example.com', 'Admin-pass-12345'];
const CUSTOMER = ['customer@example.com', 'Customer-pass-1'];
const results = [];
async function check(name, fn, browser) {
  if (process.env.ONLY && !name.includes(process.env.ONLY)) return;
  const context = await browser.newContext();
  const page = await context.newPage();
  page.setDefaultTimeout(20000);
  try {
    await fn(page, context);
    results.push('ok    ' + name);
  } catch (e) {
    results.push('FAIL  ' + name + '\n      ' + (e && e.message ? e.message.split('\n')[0] : e));
  } finally {
    await context.close();
  }
}

(async () => {
  const browser = await chromium.launch();
  try {
    if (phase === 'all') {
      await check('admin signs in: /admin 200, signed in as the admin', async page => {
        await login(page, ...ADMIN);
        assert.equal(await whoami(page), ids.admin);
        assert.equal(await status(page, '/admin'), 200);
      }, browser);

      await check('customer signs in: /admin 403, signed in as the customer', async page => {
        await login(page, ...CUSTOMER);
        assert.equal(await whoami(page), ids.customer);
        assert.equal(await status(page, '/admin'), 403);
      }, browser);

      await check('the address in another case and with spaces signs in to the same account', async page => {
        await login(page, '  ADMIN@Example.COM ', ADMIN[1]);
        assert.equal(await whoami(page), ids.admin);
      }, browser);

      await check('registering a new address in mixed case stores it in lower case and signs in', async page => {
        await page.goto(base + '/register', { waitUntil: 'networkidle' });
        await page.locator('input[name=first_name]').fill('New');
        await page.locator('input[name=last_name]').fill('Person');
        await page.locator('input[name=email]').fill(' New.Person@Example.com');
        await page.locator('input[name=password]').fill('New-person-12345');
        await page.locator('input[name=password_confirm]').fill('New-person-12345');
        const tos = page.locator('input[name=tos]');
        if (await tos.count()) await tos.check();
        await page.locator('form#register button').last().click();
        await page.waitForLoadState('networkidle');
        await page.waitForTimeout(800);
        const id = php('echo \\App\\Models\\User::where("email", "new.person@example.com")->value("id");');
        assert.ok(/^\d+$/.test(id), 'stored in lower case');
        assert.equal(await whoami(page), Number(id), 'signed in as the new account');
      }, browser);

      await check('registering an address that exists in another case is refused', async page => {
        await page.goto(base + '/register', { waitUntil: 'networkidle' });
        await page.locator('input[name=first_name]').fill('Copy');
        await page.locator('input[name=last_name]').fill('Cat');
        await page.locator('input[name=email]').fill('Customer@Example.com');
        await page.locator('input[name=password]').fill('Copy-cat-12345');
        await page.locator('input[name=password_confirm]').fill('Copy-cat-12345');
        const tos = page.locator('input[name=tos]');
        if (await tos.count()) await tos.check();
        await page.locator('form#register button').last().click();
        await page.waitForLoadState('networkidle');
        await page.waitForTimeout(800);
        assert.equal(php('echo \\App\\Models\\User::whereRaw("LOWER(email) = ?", ["customer@example.com"])->count();'), '1', 'still one account');
        assert.equal(await whoami(page), null, 'not signed in');
      }, browser);

      await check('changing to an address another account has (in another case) is refused', async page => {
        await login(page, ...CUSTOMER);
        await page.goto(base + '/account', { waitUntil: 'networkidle' });
        await page.locator('input[name=email]').fill('ADMIN@example.com');
        await page.locator('button[wire\\:click="submit"]').first().click();
        await page.waitForLoadState('networkidle');
        await page.waitForTimeout(800);
        assert.equal(php('echo \\App\\Models\\User::find(' + ids.customer + ')->email;'), 'customer@example.com');
        assert.equal(await whoami(page), ids.customer);
      }, browser);

      if (ids.dupUpper) await check('an existing pair apart from case: the exact address signs in to its own account, another case is refused', async page => {
        await login(page, 'Dup@Example.com', 'Dup-pass-12345');
        assert.equal(await whoami(page), ids.dupUpper);
        await logout(page);
        await login(page, 'dup@example.com', 'Dup-pass-12345');
        assert.equal(await whoami(page), ids.dupLower);
        await logout(page);
        await login(page, 'DUP@EXAMPLE.COM', 'Dup-pass-12345');
        assert.equal(await whoami(page), null, 'refused');
      }, browser);

      await check('THE BUG: an old "remember me" cookie of another account never takes over the admin', async (page, context) => {
        const other = await (await page.context().browser()).newContext();
        const otherPage = await other.newPage();
        await login(otherPage, CUSTOMER[0], CUSTOMER[1], true);
        const remembered = await cookie(other, 'paymenter_remember');
        assert.ok(remembered, 'the customer was remembered');
        await other.close();

        await login(page, ...ADMIN);
        assert.equal(await whoami(page), ids.admin);
        await context.addCookies([{ name: remembered.name, value: remembered.value, url: base }]);
        // The admin's sign-in has been idle for 3 hours.
        php('\\App\\Models\\UserSession::where("user_id", ' + ids.admin + ')->whereNull("expires_at")->update(["last_activity" => now()->subHours(3)]);');
        const code = await status(page, '/admin');
        const now = await whoami(page);
        assert.notEqual(now, ids.customer, 'switched to the customer (the bug)');
        assert.equal(now, null, 'signed out instead');
        assert.notEqual(code, 200, '/admin answered 200 to someone');
        await login(page, ...ADMIN);
        assert.equal(await whoami(page), ids.admin, 'signs in again as the admin');
        assert.equal(await status(page, '/admin'), 200);
      }, browser);

      await check('"remember me" keeps the same account after the session cookie is gone', async (page, context) => {
        await login(page, ADMIN[0], ADMIN[1], true);
        const all = await context.cookies(base);
        await context.clearCookies();
        await context.addCookies(all.filter(c => c.name === 'paymenter_remember').map(c => ({ ...c })));
        assert.equal(await status(page, '/admin'), 200);
        assert.equal(await whoami(page), ids.admin);
      }, browser);

      await check('a remembered sign-in that signed out can\'t be used again from a copied cookie', async (page, context) => {
        await login(page, CUSTOMER[0], CUSTOMER[1], true);
        const copied = await cookie(context, 'paymenter_remember');
        assert.ok(copied, 'remembered');
        await logout(page);
        assert.equal(await cookie(context, 'paymenter_remember'), undefined, 'the cookie is gone');
        await context.clearCookies();
        await context.addCookies([{ name: copied.name, value: copied.value, url: base }]);
        assert.equal(await whoami(page), null, 'the copy signs nobody in');
        await login(page, ...ADMIN);
        assert.equal(await cookie(context, 'paymenter_remember'), undefined, 'a sign-in without remember leaves no remember cookie');
        assert.equal(await whoami(page), ids.admin);
      }, browser);

      await check('signing in and out three times', async (page, context) => {
        for (let i = 0; i < 3; i++) {
          await login(page, ADMIN[0], ADMIN[1], i === 1);
          assert.equal(await whoami(page), ids.admin, 'in, round ' + i);
          await logout(page);
          assert.equal(await whoami(page), null, 'out, round ' + i);
          assert.equal(await cookie(context, 'paymenter_remember'), undefined, 'no remember cookie left, round ' + i);
          assert.notEqual(await status(page, '/admin'), 200, '/admin closed, round ' + i);
        }
      }, browser);

      await check('switching between the admin and a customer in one browser', async page => {
        await login(page, ...ADMIN);
        assert.equal(await whoami(page), ids.admin);
        await logout(page);
        await login(page, ...CUSTOMER);
        assert.equal(await whoami(page), ids.customer);
        assert.equal(await status(page, '/admin'), 403);
        await logout(page);
        await login(page, ...ADMIN);
        assert.equal(await whoami(page), ids.admin);
        assert.equal(await status(page, '/admin'), 200);
      }, browser);

      await check('impersonation ends on /admin and on /admin/*', async page => {
        await login(page, ...ADMIN);
        for (const path of ['/admin', '/admin/users']) {
          await page.goto(base + '/admin/users/' + ids.customer + '/edit', { waitUntil: 'networkidle' });
          await page.getByRole('button', { name: /impersonate/i }).first().click();
          await page.waitForLoadState('networkidle');
          await page.waitForTimeout(800);
          assert.equal(await whoami(page), ids.customer, 'impersonating the customer');
          assert.equal(await status(page, path), 200, path + ' opens');
          assert.equal(await whoami(page), ids.admin, 'back as the admin after ' + path);
        }
      }, browser);
    }

    if (phase === 'all' || phase === 'restart') {
      // Signed in before the restart (storage state saved by auth-test.sh's first phase).
      const fs = require('node:fs');
      const state = process.env.STATE;
      if (phase === 'all') {
        const context = await browser.newContext();
        const page = await context.newPage();
        await login(page, ...ADMIN);
        assert.equal(await whoami(page), ids.admin);
        await context.storageState({ path: state });
        await context.close();
      } else {
        await check('after a container restart the admin is still signed in as the admin', async page => {
          assert.equal(await status(page, '/admin'), 200);
          assert.equal(await whoami(page), ids.admin);
        }, { newContext: () => browser.newContext({ storageState: state }) });
        await check('after a restart the admin signs in again', async page => {
          await login(page, ...ADMIN);
          assert.equal(await whoami(page), ids.admin);
          assert.equal(await status(page, '/admin'), 200);
        }, browser);
        fs.rmSync(state, { force: true });
      }
    }
  } finally {
    await browser.close();
  }
  console.log(results.join('\n'));
  if (results.some(r => r.startsWith('FAIL'))) process.exitCode = 1;
})().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
