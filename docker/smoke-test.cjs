// Signs in as the smoke-test admin and opens the pages; fails on any error.
const { chromium } = require('playwright');
(async () => {
  const base = process.env.BASE;
  const browser = await chromium.launch();
  const page = await browser.newPage();
  const errors = [];
  page.on('response', (r) => { if (r.status() >= 500) errors.push(`${r.status()} ${r.url()}`); });
  page.on('pageerror', (e) => errors.push('script: ' + e.message));
  await page.goto(base + '/login', { waitUntil: 'networkidle' });
  await page.fill('input[type=email]', 'smoke@example.com');
  await page.fill('input[type=password]', 'Smoke-pass-12345');
  await page.click('form button[type=submit]');
  await page.waitForLoadState('networkidle');
  const paths = ['/', '/admin', '/admin/extensions', '/admin/settings', '/admin/servers', '/admin/products',
    '/admin/paywarr-settings', '/admin/paywarr-customers', '/admin/paywarr-plex', '/admin/paywarr-updates', '/admin/paywarr-checks', '/admin/paywarr-notices'];
  for (const path of paths) {
    const r = await page.goto(base + path, { waitUntil: 'networkidle' });
    const status = r ? r.status() : 0;
    console.log(`${status} ${path}`);
    if (status !== 200) errors.push(`${status} ${path}`);
  }
  await browser.close();
  if (errors.length) {
    console.error('Smoke test failed:\n' + errors.join('\n'));
    process.exit(1);
  }
})();
