// Event cards, a planned effect, a vote and the admin pages for them (Paywarr
// Seasons 1.7), in the Paymenter that run.sh started (BASE), after
// events.php set up: a card "Halloween <on the server>" for the shop and the
// dashboard (and an older one that it overlaps), New Year planned on the front
// page only, and an open vote (VOTE) with Hat, Scarf and Antlers.
const assert = require('node:assert/strict');
const { chromium } = require('playwright');

const base = process.env.BASE;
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
    // A visitor: the card at the top of the front page, and the planned effect there.
    const visitor = await (await browser.newContext()).newPage();
    watch(visitor, 'visitor');
    await visitor.goto(base + '/', { waitUntil: 'networkidle' });
    const shop = visitor.locator('.pws-event-shop');
    assert.equal(await shop.count(), 1, 'one card in the shop');
    assert.equal((await shop.locator('h2').innerText()).trim(), 'Halloween <on the server>', 'the newest card, its title as text');
    const top = await visitor.evaluate(() => {
      const card = document.querySelector('.pws-event-shop');
      const store = document.querySelector('#subscriptions, .pw-faq');
      return !store || !!(card.compareDocumentPosition(store) & Node.DOCUMENT_POSITION_FOLLOWING);
    });
    assert.ok(top, 'the card is above the subscriptions');
    assert.equal(await visitor.evaluate(() => window.PaywarrSeasons && window.PaywarrSeasons.effect), 'newyear', 'the planned effect on the front page');
    pass('a visitor: the event card right under the top of the front page, and the planned effect there');

    // The customer: the card and the vote on the dashboard; no effect there (planned for the front page only).
    const context = await browser.newContext();
    const page = await context.newPage();
    watch(page, 'customer');
    await signIn(page, 'calendar@example.com');
    await page.goto(base + '/dashboard', { waitUntil: 'networkidle' });
    const ask = page.locator('#paywarr-ask button[data-on="0"]');
    if (await ask.count()) {
      await ask.click();
      await page.locator('#paywarr-ask').waitFor({ state: 'detached' });
    }
    const card = page.locator('.pws-event-dashboard');
    assert.equal(await card.count(), 1);
    assert.equal(await card.locator('a.pws-event-button').getAttribute('href'), '/dashboard', 'a page in the shop opens in place');
    assert.equal(await page.locator('[data-paywarr-seasons]').count(), 0, 'the planned effect is only on the front page');
    pass('the customer: the card on the dashboard; the effect planned for the front page stays there');

    const [posted] = await Promise.all([
      page.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('/paywarr-seasons/vote/')),
      page.getByRole('button', { name: 'Scarf' }).click(),
    ]);
    assert.equal(posted.status(), 302, 'the vote is taken and the customer sent back');
    await page.locator('#pws-vote', { hasText: 'You voted for "Scarf"' }).waitFor();
    assert.match(page.url(), /\/dashboard#pws-vote$/, 'back on the dashboard, at the vote');
    assert.equal(await page.locator('#pws-vote form').count(), 0, 'no form after voting');
    assert.equal(await page.locator('#pws-vote .pws-vote-result').count(), 0, 'no result while it is open');
    pass('the customer votes with one click; thanks, and no result until it closes');

    // What's new (Paywarr): the dashboard says there is news; after looking it is no longer new.
    const news = page.locator('.pw-dash-action', { hasText: 'since your last visit' });
    await news.waitFor();
    await Promise.all([page.waitForURL(/\/paywarr\/whats-new$/), news.getByRole('link', { name: "See what's new" }).click()]);
    const item = page.locator('.pw-news-item').first();
    assert.equal((await item.locator('h2').innerText()).trim(), 'New guide <for Apple TV>', 'the title as text');
    assert.equal(await page.locator('.pw-news-item.pw-news-new').count(), 1, 'marked new');
    await page.goto(base + '/dashboard', { waitUntil: 'networkidle' });
    assert.equal(await page.locator('.pw-dash-action', { hasText: 'since your last visit' }).count(), 0, 'seen: the dashboard no longer says so');
    await page.goto(base + '/paywarr/whats-new', { waitUntil: 'networkidle' });
    assert.equal(await page.locator('.pw-news-new').count(), 0, 'no longer new');
    pass('"What\'s new": the dashboard says there is news; on the page it is marked new, then it is seen');

    // The help page: a QR code to the guides for the customer's media server, only a link.
    await page.goto(base + '/paywarr/help', { waitUntil: 'networkidle' });
    const qr = page.locator('.pw-new-device a[href*="/paywarr/guide/"]').first();
    assert.ok(await page.locator('.pw-new-device svg').count() >= 1, 'a QR code');
    const guide = await qr.getAttribute('href');
    assert.match(guide, /\/paywarr\/guide\/(jellyfin|emby|plex|silo|all)$/, 'only a link to the guide');
    const phone = await (await browser.newContext()).newPage();
    watch(phone, 'phone');
    const opened = await phone.goto(guide, { waitUntil: 'networkidle' });
    assert.equal(opened.status(), 200, 'the guide opens without signing in');
    assert.ok(await phone.locator('main h2, h2').count() >= 1, 'with guides');
    await phone.context().close();
    pass('help: a QR code to the guides for the customer\'s server; it opens on a phone without signing in');

    // Voting again with a form posted by hand is refused.
    const token = await page.evaluate(() => document.querySelector('meta[name=csrf-token]')?.content || '');
    const again = await page.request.post(base + `/paywarr-seasons/vote/${process.env.VOTE}`, { form: { _token: token, option: '0' }, maxRedirects: 0 });
    assert.ok([302, 419].includes(again.status()), `posted again: ${again.status()}`);
    await context.close();

    // The admin pages.
    const admin = await (await browser.newContext()).newPage();
    watch(admin, 'admin');
    await signIn(admin, 'admin@example.com');
    await admin.goto(base + '/admin/paywarr-seasons-event-cards', { waitUntil: 'networkidle' });
    await admin.getByText('Halloween <on the server>').first().waitFor();
    await admin.getByRole('button', { name: 'New event card' }).click();
    await admin.getByLabel('Title').fill('New Year greeting');
    await admin.getByLabel('Button link (optional)').fill('javascript:alert(1)');
    await admin.getByRole('button', { name: 'Save' }).click();
    await admin.getByText('Use https://… or a path starting with /.').waitFor();
    await admin.getByLabel('Button link (optional)').fill('/stats/wrapped');
    await admin.getByRole('button', { name: 'Save' }).click();
    await admin.getByText('Saved: showing now').waitFor();
    await admin.getByText('New Year greeting').first().waitFor();
    pass('"Event cards": the cards with their state; a new card is saved, a bad link refused');

    await admin.goto(base + '/admin/paywarr-whats-new', { waitUntil: 'networkidle' });
    await admin.getByText('New guide <for Apple TV>').first().waitFor();
    await admin.getByRole('button', { name: 'New news' }).click();
    await admin.getByLabel('Title').fill('A second server');
    await admin.getByLabel('Link (optional)').fill('javascript:alert(1)');
    await admin.getByRole('button', { name: 'Save' }).click();
    await admin.getByText('Use https://… or a path starting with /.').waitFor();
    await admin.getByLabel('Link (optional)').fill('https://example.com/news');
    await admin.getByRole('button', { name: 'Save' }).click();
    await admin.getByText('Saved: customers see it now').waitFor();
    await admin.getByText('A second server').first().waitFor();
    pass('"What\'s new" in admin: the news; a new one is saved, a bad link refused');

    await admin.goto(base + '/admin/paywarr-seasons-votes', { waitUntil: 'networkidle' });
    await admin.getByText('1 vote(s): Hat 0 (0%), Scarf 1 (100%), Antlers 0 (0%)').waitFor();
    pass('"Votes": the votes so far');

    await admin.goto(base + '/admin/paywarr-seasons-effects', { waitUntil: 'networkidle' });
    await admin.getByText('Our birthday').first().waitFor();
    await admin.getByRole('button', { name: 'Preview' }).click();
    await admin.getByRole('button', { name: 'Show' }).click();
    const frame = admin.frameLocator('iframe[title="Effect preview"]');
    await frame.locator('canvas[aria-hidden=true]').waitFor({ state: 'attached' });
    assert.match(await admin.locator('iframe[title="Effect preview"]').getAttribute('style'), /width:390px/, 'a phone\'s width');
    assert.equal(await frame.locator('header').innerText().then((t) => t.includes('planned, "Our birthday"')), true, 'it says why that effect');
    if (process.env.SHOT) await admin.screenshot({ path: process.env.SHOT.replace(/\.png$/, '-effects.png'), fullPage: true });
    pass('"Effects": the planned effect, and "Preview" at a phone\'s width with the effect that date has');

    const preview = await (await browser.newContext()).newPage();
    const denied = await preview.request.get(base + '/paywarr-seasons/preview', { maxRedirects: 0 });
    assert.ok([302, 401, 403].includes(denied.status()), `the preview without signing in: ${denied.status()}`);
    pass('the preview is for admins only');

    assert.deepEqual(errors, [], 'no server errors or script errors');
  } finally {
    await browser.close();
  }
})().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
