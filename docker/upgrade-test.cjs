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
  } finally {
    await browser.close();
  }
})().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
