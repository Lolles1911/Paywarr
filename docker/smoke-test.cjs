// Signs in as the smoke-test admin and opens the pages; fails on any error.
const { chromium } = require('playwright');
(async () => {
  const base = process.env.BASE;
  const fresh = process.env.PAYWARR_FRESH === '1';
  const browser = await chromium.launch();
  const page = await browser.newPage(fresh ? { viewport: { width: 390, height: 844 }, colorScheme: 'dark' } : {});
  const errors = [];
  page.on('response', (r) => { if (r.status() >= 500) errors.push(`${r.status()} ${r.url()}`); });
  page.on('pageerror', (e) => errors.push('script: ' + e.message));
  async function signIn(target, email) {
    await target.goto(base + '/login', { waitUntil: 'networkidle' });
    await target.fill('input[type=email]', email);
    await target.fill('input[type=password]', 'Smoke-pass-12345');
    await target.click('form button[type=submit]');
    await target.waitForURL(url => url.pathname !== '/login');
  }
  await signIn(page, 'smoke@example.com');
  const paths = fresh ? ['/admin'] : ['/', '/admin', '/admin/extensions', '/admin/settings', '/admin/servers', '/admin/products',
    '/admin/paywarr-overview', '/admin/paywarr-settings', '/admin/paywarr-customers', '/admin/paywarr-invitations', '/admin/paywarr-libraries',
    '/admin/paywarr-plex', '/admin/paywarr-media-operations', '/admin/paywarr-updates', '/admin/paywarr-checks', '/admin/paywarr-notices'];
  for (const path of paths) {
    const r = await page.goto(base + path, { waitUntil: 'networkidle' });
    const status = r ? r.status() : 0;
    console.log(`${status} ${path}`);
    if (status !== 200 || new URL(page.url()).pathname === '/login') errors.push(`${status} ${path} at ${page.url()}`);
    if (path === '/admin' && status === 200) {
      const prompt = page.locator('[data-paywarr-dashboard-setup]');
      if (await prompt.isVisible() !== fresh) errors.push('Dashboard setup must only be visible before the first Paywarr server');
      if (!fresh) {
        const next = page.locator('[data-paywarr-setup-next]');
        await next.getByRole('link', { name: 'Open setup checks' }).waitFor();
        await next.getByRole('link', { name: 'Create a product' }).waitFor();
      }
      if (fresh && await prompt.isVisible()) {
        if (await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth)) {
          errors.push('The dashboard overflows on mobile');
        }
        await prompt.getByRole('link', { name: 'Add a media server' }).click();
        await page.waitForURL('**/admin/servers/create');
        await prompt.waitFor({ state: 'detached' });
        await page.getByText('Connection type*', { exact: true }).waitFor();
        const serverField = page.getByRole('combobox', { name: 'Server*', exact: true });
        await serverField.click();
        const dropdownId = await serverField.getAttribute('aria-controls');
        const serverOptions = page.locator(`#${dropdownId}`).getByRole('option');
        await serverOptions.getByText('Paywarr', { exact: true }).waitFor();
        if (await serverOptions.count() !== 1) errors.push('Paywarr must be the only option for a new server');
        await serverField.press('Escape');

        await page.getByPlaceholder('Enter the name of the server').fill('Smoke media server');
        const connectionType = page.getByLabel(/Connection type/);
        await connectionType.selectOption('plex');
        const plexSignIn = page.getByText('Sign in with Plex', { exact: true });
        await plexSignIn.waitFor();
        await page.getByLabel(/Plex token/).waitFor();
        await connectionType.selectOption('jellyfin');
        await plexSignIn.waitFor({ state: 'detached' });
        await page.getByLabel(/Internal URL/).fill('http://127.0.0.1:9');
        await page.getByLabel(/Customer URL/).fill('https://media.example.com');
        await page.getByLabel(/API key/).fill('smoke-test-key');
        await page.getByRole('button', { name: 'Create', exact: true }).click();
        await page.waitForURL(url => url.pathname !== '/admin/servers/create');
        await page.goto(base + '/admin/servers', { waitUntil: 'networkidle' });
        await page.getByText('Smoke media server', { exact: true }).waitFor({ state: 'visible' });
      }
    }
    if (path === '/admin/paywarr-invitations' && status === 200) {
      await page.getByRole('button', { name: 'Create shared link' }).waitFor({ timeout: 10000 });
    }
    if (path === '/admin/paywarr-checks' && status === 200) {
      await page.getByRole('button', { name: 'Setup guide' }).click();
      await page.getByText('Send a test invitation.', { exact: true }).waitFor();
      await page.getByRole('link', { name: 'Open Invitations' }).waitFor();
    }
    if ((path === '/admin/paywarr-overview' || path === '/admin') && status === 200 && !fresh) {
      // The Paywarr groups as open sections of links (also on the dashboard), the same groups as the sidebar.
      const section = page.locator('section.fi-section').filter({ has: page.getByRole('heading', { name: 'Paywarr: Customers', exact: true }) });
      await section.getByRole('link', { name: 'Invitations', exact: true }).waitFor({ state: 'visible' });
      const group = page.locator('.fi-sidebar-group').filter({ hasText: 'Paywarr: Status and maintenance' });
      await group.getByRole('link', { name: 'Connection status' }).waitFor({ state: 'visible' });
    }
    if (path === '/admin/paywarr-settings' && status === 200) {
      for (const [tab, help] of [
        ['Shop', 'Control the storefront'],
        ['Reminders', 'Choose when Paywarr sends reminders'],
        ['Loyalty', 'Manage subscription pauses'],
        ['Discord', 'Connect Discord for sign-in'],
        ['Connections', 'Open an integration to edit it'],
        ['Alerts and clean-up', 'Set up service alerts'],
      ]) {
        await page.getByRole('tab', { name: tab, exact: true }).click();
        await page.getByText(help, { exact: false }).waitFor({ state: 'visible' });
      }
      await page.getByRole('tab', { name: 'Connections', exact: true }).click();
      for (const [title, label] of [['Sonarr', 'Sonarr URL (internal)'], ['Radarr', 'Root folder for movie requests']]) {
        const section = page.locator('section.fi-section').filter({ has: page.getByRole('heading', { name: title, exact: true }) });
        // Open from the start: nothing is folded away (CLAUDE.md).
        await section.getByLabel(label, { exact: true }).waitFor({ state: 'visible' });
        if (await section.locator('button[aria-expanded]').count()) errors.push(`${title} must not be foldable`);
      }
    }
  }
  if (!fresh) {
    const reader = await browser.newPage();
    await signIn(reader, 'reader@example.com');
    const invitations = await reader.goto(base + '/admin/paywarr-invitations', { waitUntil: 'networkidle' });
    if (invitations?.status() !== 200 || new URL(reader.url()).pathname !== '/admin/paywarr-invitations') {
      errors.push('View Services must allow staff to open Invitations');
    } else if (await reader.getByRole('button', { name: 'Create shared link' }).count() ||
      await reader.getByText('Shared invitation links', { exact: true }).count()) {
      errors.push('View Services must not expose shared links or invite management');
    }
    const customer = await browser.newPage();
    await signIn(customer, 'customer@example.com');
    const forbidden = await customer.goto(base + '/admin/paywarr-invitations');
    if (forbidden?.status() !== 403) errors.push('Customer accounts must be denied access to admin invitations');
  }
  await browser.close();
  if (errors.length) {
    console.error('Smoke test failed:\n' + errors.join('\n'));
    process.exit(1);
  }
})();
