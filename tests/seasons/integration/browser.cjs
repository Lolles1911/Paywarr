// The Christmas calendar and the effects in a browser, in the Paymenter that
// tests/seasons/integration/run.sh started (BASE). The customer there opened
// doors 1, 2, 4, 5, 6 and 9 (door 5: a friend code); the effect is "winter" on
// every page except paying.
const assert = require('node:assert/strict');
const { chromium } = require('playwright');

const base = process.env.BASE;
const year = new Date().getFullYear();
const december = new Date().getMonth() === 11;
const pass = (what) => console.log(`  ok    ${what}`);

(async () => {
  const browser = await chromium.launch();
  const errors = [];
  const watch = (page, who) => {
    page.on('response', (r) => { if (r.status() >= 500) errors.push(`${who}: ${r.status()} ${r.url()}`); });
    page.on('pageerror', (e) => errors.push(`${who}: ${e.message}`));
  };
  const signIn = async (page, email) => {
    await page.goto(base + '/login', { waitUntil: 'networkidle' });
    await page.fill('input[type=email]', email);
    await page.fill('input[type=password]', 'Calendar-pass-12345');
    await page.click('form button[type=submit]');
    await page.waitForURL((url) => url.pathname !== '/login');
  };
  try {
    // The customer.
    const context = await browser.newContext();
    await context.grantPermissions(['clipboard-read', 'clipboard-write'], { origin: base });
    const page = await context.newPage();
    watch(page, 'customer');
    await signIn(page, 'calendar@example.com');
    await page.goto(base + '/christmas-calendar', { waitUntil: 'networkidle' });
    // Paywarr asks a new customer about mail in the bottom corner: answer it first.
    const ask = page.locator('#paywarr-ask button[data-on="0"]');
    if (await ask.count()) {
      await ask.click();
      await page.locator('#paywarr-ask').waitFor({ state: 'detached' });
    }

    // The gift as stored, after a reload, and copying its code.
    const code = (await page.locator('.xc-won code').first().innerText()).trim();
    assert.match(code, /^XMAS-[A-Z0-9]{4}-[A-Z0-9]{4}$/, 'the friend code from door 5 is shown');
    await page.getByRole('button', { name: 'Copy code' }).first().click();
    await page.locator('.xc-copied', { hasText: 'Copied' }).first().waitFor();
    assert.equal(await page.evaluate(() => navigator.clipboard.readText()), code);
    pass('the gifts opened are on the page; "Copy code" copies the code and says so');

    if (december) {
      // A door with the keyboard: focus it, Enter, the gift shows and stays after a reload.
      const door = page.locator('form.xc-ready button[type=submit]').first();
      const label = await door.getAttribute('aria-label');
      const day = Number(label.replace(/\D+/g, ''));
      await door.focus();
      await Promise.all([page.waitForURL(/opened=/), page.keyboard.press('Enter')]);
      await page.locator('.xc-msg-ok').waitFor();
      await page.reload({ waitUntil: 'networkidle' });
      assert.equal(await page.locator(`#xc-door-${day}.xc-open`).count(), 1, `door ${day} is open after a reload`);
      assert.equal(await page.getByRole('button', { name: label }).count(), 0, 'and no longer a button');
      pass(`door ${day} opened with the keyboard; its gift is there after a reload`);
      const jump = page.locator('.xc-jump a');
      if (await jump.count()) {
        await jump.click();
        assert.match(page.url(), /#xc-door-\d+$/);
        pass('"Go to today\'s door" goes to it');
      }
    } else {
      console.log('  -     not December: opening a door in the browser is left out (the doors are locked); the scenarios cover opening');
    }

    // The effect: its own file, kept by the browser; the visitor's choice is remembered.
    const src = await page.locator('script[src*="/paywarr-seasons/"]').getAttribute('src');
    assert.match(src, /^\/paywarr-seasons\/[a-f0-9]{16}\/seasons\.js$/);
    const script = await page.request.get(base + src);
    assert.equal(script.status(), 200);
    assert.match(script.headers()['cache-control'], /immutable/);
    assert.match(script.headers()['content-type'], /javascript/);
    const toggle = page.locator('.paywarr-seasons-toggle');
    await toggle.waitFor();
    assert.equal(await page.locator('canvas[aria-hidden=true]').count(), 1);
    await toggle.click();
    assert.equal(await toggle.getAttribute('aria-pressed'), 'false');
    await page.goto(base + '/dashboard', { waitUntil: 'networkidle' });
    await toggle.waitFor();
    assert.equal(await toggle.getAttribute('aria-pressed'), 'false', 'turned off stays off on the next page');
    await toggle.click();
    pass('the effect script is its own file, kept a year; turning it off is remembered');

    await page.goto(base + '/cart', { waitUntil: 'networkidle' });
    assert.equal(await page.locator('[data-paywarr-seasons]').count(), 0, 'no effect in the cart');
    assert.equal(await page.locator('.paywarr-seasons-toggle').count(), 0);
    pass('"every page except paying": nothing in the cart');

    await page.goto(base + '/dashboard', { waitUntil: 'networkidle' });
    await toggle.waitFor();
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await toggle.waitFor({ state: 'detached' });
    await page.reload({ waitUntil: 'networkidle' });
    assert.equal(await page.locator('.paywarr-seasons-toggle').count(), 0, 'less motion: no button after a reload either');
    pass('asking for less motion takes the effect and its button away');
    await context.close();

    // The admin page.
    const admin = await (await browser.newContext()).newPage();
    watch(admin, 'admin');
    await signIn(admin, 'admin@example.com');
    await admin.goto(base + '/admin/paywarr-seasons-calendar', { waitUntil: 'networkidle' });
    if (process.env.SHOT) await admin.screenshot({ path: process.env.SHOT, fullPage: false });
    await admin.getByRole('button', { name: 'Preview' }).click();
    await admin.getByLabel('December').selectOption('4');
    await admin.getByRole('button', { name: 'Show' }).click();
    await admin.getByText('On December 4 customers can open doors 1 to 4').waitFor();
    assert.ok((await admin.content()).includes('Discount on the next invoice'), 'the preview has the estimate');
    pass('"Preview": the doors open on December 4 and what a customer can expect');

    await admin.getByRole('button', { name: 'Customer\'s gifts' }).click();
    await admin.getByPlaceholder('ID or email').fill('calendar@example.com');
    await admin.getByRole('button', { name: 'Show' }).click();
    await admin.getByText(`seasons_calendar_${year}`).waitFor();
    if (process.env.SHOT) await admin.screenshot({ path: process.env.SHOT.replace(/\.png$/, '-gifts.png'), fullPage: true });
    const gifts = await admin.content();
    assert.ok(gifts.includes(code) && gifts.includes('15% used on invoice'), 'the customer\'s code and used discount');
    pass('"Customer\'s gifts": the doors, the code, the discount used on its invoice, and where it is kept');

    await admin.getByRole('button', { name: `Year: ${year}` }).click();
    await admin.getByLabel('Show the plan for').selectOption(String(year + 1));
    await admin.getByRole('button', { name: 'Show' }).click();
    await admin.getByText(`The plan for ${year + 1}: customers see it from December 1, ${year + 1}`).waitFor();
    pass('"Year": next year\'s plan can be shown and made ready');

    // Next year's plan (nothing opened there): the gift pool, then Shuffle into Random doors.
    await admin.getByRole('button', { name: 'Gift pool' }).click();
    await admin.getByRole('heading', { name: 'Gift pool' }).waitFor();
    await admin.getByRole('button', { name: 'Save' }).click();
    await admin.getByText('Saved').first().waitFor();
    pass('"Gift pool": the ready pool opens and saves');
    await admin.getByRole('button', { name: 'Shuffle' }).click();
    await admin.getByLabel('Behind the doors').selectOption('random');
    await admin.getByRole('dialog').getByRole('button', { name: 'Shuffle' }).click();
    await admin.getByText('Shuffled 21 door(s)').waitFor();
    assert.equal(await admin.getByText('Random from the gift pool, for each customer').count(), 21, 'every door but the 3 greetings is Random');
    pass('"Shuffle": next year\'s doors become Random doors, the greetings stay');

    assert.deepEqual(errors, [], 'no server errors or script errors');
  } finally {
    await browser.close();
  }
})().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
