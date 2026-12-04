const assert = require('node:assert/strict');
const { chromium } = require('playwright');

(async () => {
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage();
    page.setDefaultTimeout(15000);
    const base = process.env.BASE;
    assert.equal((await page.goto(base + '/login')).status(), 200);
    await page.locator('input[type=email]').fill('smoke@example.com');
    await page.locator('input[type=password]').fill('Smoke-pass-12345');
    await page.locator('form button[type=submit]').click();
    await page.waitForURL(url => url.pathname !== '/login');
    assert.equal((await page.goto(base + '/admin')).status(), 200);
    assert.equal(new URL(page.url()).pathname, '/admin');
    // Images with the sign-in fixes (2.11.1+) say who is signed in when started with PAYWARR_TEST_WHOAMI=1.
    const who = await page.request.get(base + '/paywarr-test/whoami');
    if (who.status() === 200) assert.equal((await who.json()).user, 1, 'signed in as the admin (user 1)');
  } finally {
    await browser.close();
  }
})().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
