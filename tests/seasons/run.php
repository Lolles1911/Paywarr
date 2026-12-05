<?php

/*
 * Scenarios for Paywarr Seasons. Run with: php tests/seasons/run.php
 */

require __DIR__ . '/shims.php';
require __DIR__ . '/../../extensions/Others/PaywarrSeasons/PaywarrSeasons.php';
require __DIR__ . '/../../extensions/Others/PaywarrSeasons/Calendar.php';
require __DIR__ . '/../../extensions/Others/PaywarrSeasons/ChristmasCalendar.php';
require __DIR__ . '/../../extensions/Others/PaywarrSeasons/CalendarReport.php';

use Paymenter\Extensions\Others\PaywarrSeasons\Calendar;
use Paymenter\Extensions\Others\PaywarrSeasons\CalendarReport;
use Paymenter\Extensions\Others\PaywarrSeasons\ChristmasCalendar;
use Paymenter\Extensions\Others\PaywarrSeasons\PaywarrSeasons;

$results = ['pass' => 0, 'fail' => []];

function same($expected, $actual, string $what): void
{
    global $results;
    if ($expected === $actual) {
        $results['pass']++;
    } else {
        $results['fail'][] = $what . "\n      expected: " . json_encode($expected, JSON_UNESCAPED_UNICODE) . "\n      actual:   " . json_encode($actual, JSON_UNESCAPED_UNICODE);
    }
}

function ok(bool $condition, string $what): void
{
    same(true, $condition, $what);
}

function seasons(array $settings = []): PaywarrSeasons
{
    return new PaywarrSeasons($settings);
}

function on(string $date): string
{
    return seasons()->effectFor(new DateTimeImmutable($date, new DateTimeZone('Europe/Copenhagen')));
}

// Automatic, through the year.
foreach ([
    '2026-12-31' => 'newyear', '2027-01-01' => 'newyear', '2027-01-02' => 'winter', '2027-02-06' => 'winter',
    '2027-02-07' => 'valentine', '2027-02-14' => 'valentine', '2027-02-15' => 'winter', '2027-03-01' => 'spring',
    '2026-03-28' => 'spring', '2026-03-29' => 'easter', '2026-04-05' => 'easter', '2026-04-06' => 'easter', '2026-04-07' => 'spring',
    '2027-05-31' => 'spring', '2027-06-01' => 'summer', '2027-08-31' => 'summer', '2027-09-01' => 'autumn',
    '2026-10-23' => 'autumn', '2026-10-24' => 'halloween', '2026-10-31' => 'halloween', '2026-11-01' => 'autumn',
    '2026-11-30' => 'autumn', '2026-12-01' => 'christmas', '2026-12-30' => 'christmas',
] as $date => $effect) {
    same($effect, on($date), "automatic on $date");
}

// Easter Sunday, the Gregorian computus.
foreach (['2024' => '2024-03-31', '2025' => '2025-04-20', '2026' => '2026-04-05', '2027' => '2027-03-28', '2038' => '2038-04-25'] as $year => $sunday) {
    same($sunday, PaywarrSeasons::easterSunday((int) $year)->format('Y-m-d'), "Easter $year");
}

// The setting.
$day = new DateTimeImmutable('2026-12-24');
same('christmas', seasons()->currentEffect($day), 'no setting yet: automatic');
same('christmas', seasons(['effect' => 'auto'])->currentEffect($day), 'automatic');
same('halloween', seasons(['effect' => 'halloween'])->currentEffect($day), 'chosen');
same('', seasons(['effect' => 'off'])->currentEffect($day), 'off');
same('', seasons(['effect' => 'nonsense'])->currentEffect($day), 'an unknown value shows nothing');
same([], seasons(['effect' => 'off'])->footer(), 'off: nothing on the page');

// The page.
$html = seasons(['amount' => 'lots', 'visitor_toggle' => '0'])->html('winter');
preg_match('#window\.PaywarrSeasons = (\{.*?\});</script>#', $html, $m);
$cfg = json_decode($m[1] ?? 'null', true);
same(['winter', 'lots', false], [$cfg['effect'] ?? null, $cfg['amount'] ?? null, $cfg['toggle'] ?? null], 'settings handed to the script');
$cfg = json_decode(preg_replace('#^.*?window\.PaywarrSeasons = (\{.*?\});</script>.*$#s', '$1', seasons()->html('winter')), true);
same([true, true], [$cfg['pile'], $cfg['sweeper']], 'settling and the sweeping waffle are on by default');
$cfg = json_decode(preg_replace('#^.*?window\.PaywarrSeasons = (\{.*?\});</script>.*$#s', '$1', seasons(['pile' => '0', 'sweeper' => '0'])->html('winter')), true);
same([false, false], [$cfg['pile'], $cfg['sweeper']], 'both can be turned off');
ok(preg_match('#<script src="/paywarr-seasons/[a-f0-9]{16}/seasons\.js"></script>$#', $html) === 1 && !str_contains($html, 'requestAnimationFrame'), 'the script is its own file, with its version in the address');
same(substr(hash_file('sha256', __DIR__ . '/../../extensions/Others/PaywarrSeasons/seasons.js'), 0, 16), PaywarrSeasons::scriptVersion(), 'the version follows the file');
ok(str_starts_with($html, '<span hidden data-paywarr-seasons></span>'), 'the page carries the marker the script looks for');
same([true, true, true], array_map(fn ($r) => PaywarrSeasons::showsOn('all', $r), ['home', 'cart', '']), 'every page');
same([true, true, false, false, false, true], array_map(fn ($r) => PaywarrSeasons::showsOn('no_billing', $r), ['home', 'dashboard', 'cart', 'products.checkout', 'invoices.show', 'seasons.calendar']), 'every page except paying');
same([true, false, false], array_map(fn ($r) => PaywarrSeasons::showsOn('home', $r), ['home', 'dashboard', '']), 'the front page only');
same('normal', json_decode(preg_replace('#^.*?window\.PaywarrSeasons = (\{.*?\});</script>.*$#s', '$1', seasons(['amount' => '<x>'])->html('winter')), true)['amount'], 'an unknown amount is normal');
same(true, json_decode(preg_replace('#^.*?window\.PaywarrSeasons = (\{.*?\});</script>.*$#s', '$1', seasons()->html('winter')), true)['toggle'], 'the visitor button is on by default');
$GLOBALS['locale'] = 'da';
ok(str_contains(seasons()->html('winter'), 'Slå sæsoneffekter fra'), 'Danish button text');
$GLOBALS['locale'] = 'en';

// Every effect has a description and a maker in the script.
$script = file_get_contents(__DIR__ . '/../../extensions/Others/PaywarrSeasons/seasons.js');
foreach (array_keys(PaywarrSeasons::EFFECTS) as $effect) {
    ok((bool) preg_match('/\n\s+' . $effect . ': /', $script), "the script draws $effect");
}

// The Christmas calendar: the plan.
$ready = Calendar::plan(null);
same(range(1, 24), array_keys($ready), 'the ready plan has 24 doors');
ok(array_reduce($ready, fn ($ok, $door) => $ok && Calendar::valid($door) && $door['text'] !== '', true), 'every ready door is valid and has a text');
same(count(array_unique(array_column($ready, 'type'))), count(Calendar::TYPES), 'the ready plan uses every kind of gift');
$mine = Calendar::plan(['4' => ['type' => 'days', 'amount' => '3', 'text' => '  Three days  '], 5 => ['type' => 'discount', 'amount' => 150], 6 => ['type' => 'bogus', 'amount' => 1], 7 => 'x']);
same(['type' => 'days', 'amount' => 3, 'text' => 'Three days'], $mine[4], 'a stored door is used, cleaned');
same([$ready[5], $ready[6], $ready[7]], [$mine[5], $mine[6], $mine[7]], 'an invalid stored door falls back to the ready one');
same(0, Calendar::clean(['type' => 'note', 'amount' => 9, 'text' => 'Hi'])['amount'], 'a greeting has no amount');
same(300, mb_strlen(Calendar::clean(['type' => 'note', 'text' => str_repeat('é', 400)])['text']), 'a text is at most 300 characters');
same([false, true, true, false, false], [Calendar::valid(['type' => 'days', 'amount' => 0]), Calendar::valid(['type' => 'days', 'amount' => 365]),
    Calendar::valid(['type' => 'friend', 'amount' => 100]), Calendar::valid(['type' => 'discount', 'amount' => 101]), Calendar::valid([])], 'amounts are checked');
$t = Calendar::totals($ready);
same([array_sum(array_map(fn ($d) => $d['type'] === 'days' ? $d['amount'] : 0, $ready)), 4, 3], [$t['days'], $t['discount'], $t['friend']], 'totals');

// When doors open: door N from December N, all until December 31.
$day = fn (string $date) => new DateTimeImmutable($date . ' 12:00', new DateTimeZone('Europe/Copenhagen'));
same([false, true, false, true, true, true, false, false], [
    Calendar::canOpen(1, $day('2026-11-30')), Calendar::canOpen(1, $day('2026-12-01')), Calendar::canOpen(2, $day('2026-12-01')),
    Calendar::canOpen(5, $day('2026-12-24')), Calendar::canOpen(24, $day('2026-12-24')), Calendar::canOpen(1, $day('2026-12-31')),
    Calendar::canOpen(1, $day('2027-01-01')), Calendar::canOpen(25, $day('2026-12-31')),
], 'door N opens on December N and stays open until the 31st');
same(false, Calendar::canOpen(0, $day('2026-12-24')), 'no door 0');
$order = Calendar::order(2026);
same(range(1, 24), (function () use ($order) { $o = $order; sort($o); return $o; })(), 'the doors are mixed, each once');
ok($order !== range(1, 24) && $order === Calendar::order(2026), 'the mix is the same every time in a year');

// Discounts don't stack: the bigger is kept.
$now = 1_000_000;
same(['percent' => 10, 'until' => 5], Calendar::betterDiscount(null, 10, 5, 0), 'the first discount');
same(['percent' => 20, 'until' => $now + 9], Calendar::betterDiscount(['percent' => 20, 'until' => $now + 9], 10, $now + 99, $now), 'a smaller one keeps the bigger');
same(['percent' => 25, 'until' => $now + 5], Calendar::betterDiscount(['percent' => 20, 'until' => $now + 9], 25, $now + 5, $now), 'a bigger one replaces it');
same(['percent' => 10, 'until' => $now + 5], Calendar::betterDiscount(['percent' => 50, 'until' => $now - 1], 10, $now + 5, $now), 'an expired one is replaced');
same([90.0, 0.0, 6.69, 99.99], [Calendar::discounted(100, 10), Calendar::discounted(10, 100), Calendar::discounted(9.99, 33), Calendar::discounted(99.99, 0)], 'a discounted price, in cents');

// Which invoice lines take a door's discount.
$line = ['in_transaction' => true, 'paywarr' => true, 'price' => 50.0, 'invoice_status' => 'pending', 'same_user' => true,
    'service_status' => 'active', 'due' => '2027-01-05', 'expires' => '2027-01-05'];
ok(Calendar::discountLine($line), 'the renewal: due the day the subscription runs out');
ok(Calendar::discountLine(['service_status' => 'pending', 'due' => '2026-12-12', 'expires' => ''] + $line), 'the first order');
foreach ([
    'outside a transaction (could not be marked used with it)' => ['in_transaction' => false],
    'another extension\'s product' => ['paywarr' => false],
    'a free line' => ['price' => 0.0],
    'a paid invoice' => ['invoice_status' => 'paid'],
    'another customer\'s invoice' => ['same_user' => false],
    'an upgrade or a line by hand (not due at the renewal)' => ['due' => '2026-12-20'],
    'a suspended subscription' => ['service_status' => 'suspended'],
    'an active subscription without a renewal date' => ['due' => '', 'expires' => ''],
] as $what => $change) {
    ok(!Calendar::discountLine($change + $line), 'no discount on ' . $what);
}

// The page with the doors.
$url = fn (int $d) => '/christmas-calendar/open/' . $d;
$opened = [3 => ['type' => 'friend', 'amount' => 25, 'text' => 'For <b>a friend</b>', 'code' => 'XMAS-AB12-CD34']];
$html = ChristmasCalendar::doors($ready, $opened, $day('2026-12-04'), true, 3, $url, 'tok"en');
same(3, substr_count($html, '<form method="post"'), 'December 4 with door 3 open: doors 1, 2 and 4 can be opened');
same(20, substr_count($html, ' xc-shut"'), 'the rest are closed');
ok(str_contains($html, 'value="tok&quot;en"'), 'the form has the CSRF token, escaped');
ok(str_contains($html, 'xc-open xc-just') && str_contains($html, 'A friend code, 25% off'), 'the door just opened pops, with what it gave');
$won = ChristmasCalendar::winnings($opened);
ok(str_contains($won, 'For &lt;b&gt;a friend&lt;/b&gt;') && !str_contains($won, '<b>a friend'), 'a door\'s text is escaped');
ok(str_contains($won, '<code>XMAS-AB12-CD34</code>'), 'the friend code shows under Your winnings');
ok(!str_contains($html, 'action="/christmas-calendar/open/3"'), 'an opened door is not a button');
$html = ChristmasCalendar::doors($ready, [], $day('2026-12-04'), false, null, $url, 't');
same(0, substr_count($html, '<form'), 'not a subscriber: no door opens');
ok(str_contains($html, 'active subscription'), 'and it says why');
same(0, substr_count(ChristmasCalendar::doors($ready, [], $day('2026-11-30'), true, null, $url, 't'), '<form'), 'November: all closed');
same(['Door 5 opens on December 5.', 'You opened this door already.', 'The door is stuck. Try again in a moment; if it stays stuck, contact us.'],
    [ChristmasCalendar::refusal('later', 5), ChristmasCalendar::refusal('opened', 5), ChristmasCalendar::refusal('<script>', 5)], 'why a door did not open: a fixed text, never what the address says');
// What a door can hold: surprises, pictures and links.
$surprise = ['type' => 'surprise', 'text' => 'Luck', 'choices' => [['type' => 'days', 'amount' => 1, 'weight' => 70], ['type' => 'code', 'amount' => 20, 'weight' => 30]]];
ok(Calendar::valid($surprise), 'a surprise with two gifts is valid');
same([false, false, false, false], [
    Calendar::valid(['type' => 'surprise', 'choices' => [['type' => 'days', 'amount' => 1, 'weight' => 5]]]),
    Calendar::valid(['type' => 'surprise', 'choices' => [['type' => 'surprise', 'weight' => 5], ['type' => 'note', 'weight' => 5]]]),
    Calendar::valid(['type' => 'surprise', 'choices' => [['type' => 'days', 'amount' => 1, 'weight' => 0], ['type' => 'note', 'weight' => 5]]]),
    Calendar::valid(['type' => 'surprise', 'choices' => ['x', 'y']]),
], 'a surprise needs 2-6 gifts with a weight, and no surprise inside');
same(['type' => 'surprise', 'amount' => 0, 'text' => 'Luck', 'choices' => [['type' => 'days', 'amount' => 1, 'weight' => 70], ['type' => 'code', 'amount' => 20, 'weight' => 30]]],
    Calendar::clean($surprise + ['amount' => 9]), 'a surprise is kept with its gifts');
same([true, true, false, false, false, false], array_map(fn ($link) => Calendar::valid(['type' => 'note', 'link' => $link]),
    ['https://example.com/film', 'http://example.com', 'javascript:alert(1)', 'data:text/html,x', 'https://', '//example.com']), 'a link is http or https only');
same([true, true, false, false, false], array_map(fn ($image) => Calendar::valid(['type' => 'note', 'image' => $image]),
    ['seasons-calendar/01JD9X.png', 'seasons-calendar/a.webp', 'seasons-calendar/../.env.png', 'seasons-calendar/x.svg', 'https://example.com/x.png']), 'a picture is an upload of a safe kind');
same(['type' => 'note', 'amount' => 0, 'text' => 'Hi', 'image' => 'seasons-calendar/a.png', 'link' => 'https://example.com', 'link_text' => 'Watch'],
    Calendar::clean(['type' => 'note', 'text' => 'Hi', 'image' => 'seasons-calendar/a.png', 'link' => 'https://example.com', 'link_text' => 'Watch']), 'a picture and a link are kept');
same(['type' => 'note', 'amount' => 0, 'text' => 'Hi'], Calendar::clean(['type' => 'note', 'text' => 'Hi', 'image' => '', 'link' => '', 'link_text' => 'Watch']), 'no link: no link text');

// Who opens doors.
$rules = Calendar::rules(null);
same(Calendar::DEFAULT_RULES, $rules, 'by default: paying customers, every product, every gift');
same([true, false, false, false], [Calendar::allows($rules, 'paid', 3), Calendar::allows($rules, 'trial', 3), Calendar::allows($rules, 'free', 3), Calendar::allows($rules, 'gift', 3)], 'by default only paid subscriptions');
$rules = Calendar::rules(['trial' => '1', 'free' => true, 'products' => ['4', 0, 'x', 4], 'off' => ['discount', 'note', 'surprise', 'bogus']]);
same(['trial' => true, 'free' => true, 'everyone' => false, 'products' => [4], 'off' => ['discount'], 'catch_up' => true, 'eve_rare' => false], $rules, 'the rules are cleaned');
same([false, true], [Calendar::rules(['catch_up' => false])['catch_up'], Calendar::rules(['eve_rare' => '1'])['eve_rare']], 'missed doors and door 24 can be set');
same([true, true, true, true, false], [Calendar::allows($rules, 'paid', 4), Calendar::allows($rules, 'trial', 4), Calendar::allows($rules, 'free', 4), Calendar::allows($rules, 'gift', 4), Calendar::allows($rules, 'paid', 5)], 'trials, free access and the chosen products');

// What a door gives this time.
$fixed = fn (int $roll) => fn (int $min, int $max) => $roll;
same(['type' => 'days', 'amount' => 1], Calendar::pick($surprise, [], true, $fixed(70)), 'a surprise: a low roll draws the first gift');
same(['type' => 'code', 'amount' => 20], Calendar::pick($surprise, [], true, $fixed(71)), 'a high roll the second');
same(['type' => 'code', 'amount' => 20], Calendar::pick($surprise, [], false, $fixed(1)), 'without a subscription, a surprise never draws days');
same(['type' => 'note', 'amount' => 0], Calendar::pick($surprise, ['days', 'code'], true, $fixed(1)), 'nothing left to draw: a greeting');
same(['type' => 'note', 'amount' => 0], Calendar::pick(['type' => 'discount', 'amount' => 10], ['discount'], true, $fixed(1)), 'a gift that is off: a greeting');
same(['type' => 'note', 'amount' => 0], Calendar::pick(['type' => 'days', 'amount' => 2], [], false, $fixed(1)), 'days without a subscription: a greeting');
same(['type' => 'discount', 'amount' => 10], Calendar::pick(['type' => 'discount', 'amount' => 10], [], false, $fixed(1)), 'a discount works without a subscription (the first order)');
$draws = array_count_values(array_map(fn ($i) => Calendar::pick($surprise, [], true, fn ($a, $b) => random_int($a, $b))['type'], range(1, 2000)));
ok(($draws['days'] ?? 0) > 1200 && ($draws['code'] ?? 0) > 400, 'the weights decide how often');

// An opened door shows what it gave, the picture and the link.
$opened = [2 => ['type' => 'discount', 'amount' => 10, 'text' => '10% off', 'got' => 'No code needed: 10% is taken off your next invoice by itself.',
    'image' => 'seasons-calendar/a.png', 'link' => 'https://example.com/?a=1&b="2"', 'link_text' => 'Watch <now>', 'surprise' => true],
    3 => ['type' => 'note', 'text' => 'Hi', 'image' => '../../.env', 'link' => 'javascript:alert(1)']];
$html = ChristmasCalendar::winnings($opened, fn ($p) => 'https://shop.test/storage/' . $p);
ok(str_contains($html, 'xc-got">No code needed: 10% is taken off your next invoice by itself.'), 'the discount says no code is needed');
ok(str_contains($html, 'src="https://shop.test/storage/seasons-calendar/a.png"'), 'the picture shows');
ok(str_contains($html, 'href="https://example.com/?a=1&amp;b=&quot;2&quot;" target="_blank" rel="noopener noreferrer">Watch &lt;now&gt; ↗'), 'the link, escaped, in a new tab');
ok(str_contains($html, '🎲'), 'a surprise is marked');
ok(!str_contains($html, 'javascript:') && !str_contains($html, '.env'), 'a bad link or picture never shows');

// Missed doors: open until December 31, or gone after their day.
same([true, false, true, false, false], [Calendar::canOpen(3, $day('2026-12-04'), true), Calendar::canOpen(3, $day('2026-12-04'), false),
    Calendar::canOpen(4, $day('2026-12-04'), false), Calendar::canOpen(5, $day('2026-12-04'), false), Calendar::canOpen(1, $day('2027-01-01'), false)], 'without catching up only today\'s door opens');
same([false, true, false, false], [Calendar::missed(3, $day('2026-12-04'), true), Calendar::missed(3, $day('2026-12-04'), false),
    Calendar::missed(4, $day('2026-12-04'), false), Calendar::missed(3, $day('2027-01-01'), false)], 'a door is missed after its day, only without catching up');
$html = ChristmasCalendar::doors($ready, [2 => ['type' => 'days', 'amount' => 1]], $day('2026-12-04'), true, null, $url, 't', null, ['catch_up' => false]);
same([1, 2, 1, 20], [substr_count($html, '<form method="post"'), substr_count($html, ' xc-missed"'), substr_count($html, ' xc-open'), substr_count($html, ' xc-shut"')],
    'December 4 without catching up: door 4 opens, 1 and 3 are missed, 2 is opened, the rest locked');
ok(str_contains($html, 'action="/christmas-calendar/open/4"') && str_contains($html, 'xc-today xc-ready'), 'today\'s door is the one to open');
same('Door 3 was for December 3. A missed door is gone for good.', ChristmasCalendar::refusal('missed', 3), 'a missed door says so');

// Rarity: chosen, or from the gift's size.
same(['common', 'uncommon', 'rare', 'epic', 'legendary', 'common', 'rare', 'epic', 'uncommon'], [
    Calendar::rarity(['type' => 'days', 'amount' => 1]), Calendar::rarity(['type' => 'days', 'amount' => 3]), Calendar::rarity(['type' => 'days', 'amount' => 5]),
    Calendar::rarity(['type' => 'days', 'amount' => 7]), Calendar::rarity(['type' => 'days', 'amount' => 30]), Calendar::rarity(['type' => 'note']),
    Calendar::rarity(['type' => 'requests', 'amount' => 5]), Calendar::rarity(['type' => 'discount', 'amount' => 40]), Calendar::rarity(['type' => 'days', 'amount' => 30, 'rarity' => 'uncommon']),
], 'bigger gifts are rarer; a chosen rarity wins');
same([true, false], [Calendar::valid(['type' => 'days', 'amount' => 1, 'rarity' => 'epic']), Calendar::valid(['type' => 'days', 'amount' => 1, 'rarity' => 'mythic'])], 'only known rarities');
same('epic', Calendar::clean(['type' => 'days', 'amount' => 1, 'rarity' => 'epic'])['rarity'] ?? null, 'a chosen rarity is kept');
ok(!isset(Calendar::clean(['type' => 'days', 'amount' => 1, 'rarity' => ''])['rarity']), 'automatic is not stored');
$eve = ['type' => 'surprise', 'choices' => [['type' => 'days', 'amount' => 1, 'weight' => 90], ['type' => 'days', 'amount' => 14, 'weight' => 10]]];
same(['type' => 'days', 'amount' => 1], Calendar::pick($eve, [], true, $fixed(1)), 'a surprise draws its common gift on a low roll');
same(['type' => 'days', 'amount' => 14], Calendar::pick($eve, [], true, $fixed(1), true), 'door 24 with "only Rare or better" draws only the rare one');
same(['type' => 'days', 'amount' => 1], Calendar::pick($surprise, [], true, $fixed(1), true), 'without rare gifts, all can be drawn');
$odds = Calendar::odds(array_fill(1, 23, ['type' => 'note', 'amount' => 0]) + [24 => $eve], Calendar::DEFAULT_RULES);
same([99.6, 0.0, 0.0, 0.0, 0.4], array_values($odds), 'the odds per door: 23 greetings and a surprise');
same(100.0, round(array_sum(Calendar::odds($ready, Calendar::DEFAULT_RULES)), 0), 'the odds add up to 100%');
same(4.2, Calendar::odds(array_fill(1, 23, ['type' => 'note', 'amount' => 0]) + [24 => $eve], ['eve_rare' => true] + Calendar::DEFAULT_RULES)['legendary'], 'door 24 rare only: its legendary gift counts fully');
$box = ChristmasCalendar::oddsBox($odds, ['eve_rare' => true] + Calendar::DEFAULT_RULES);
ok(str_contains($box, 'Legendary') && str_contains($box, 'Door 24 draws only Rare or better.'), 'the odds box');

// Today's door, earlier ones and copying a code.
$hero = ChristmasCalendar::hero([1 => ['type' => 'note']], $day('2026-12-04'), Calendar::DEFAULT_RULES);
ok(str_contains($hero, 'href="#xc-door-4"') && str_contains($hero, '2 from earlier days'), 'December 4, door 1 open: a link to door 4, and doors 2 and 3 from earlier days');
ok(!str_contains(ChristmasCalendar::hero([4 => ['type' => 'note']], $day('2026-12-04'), Calendar::DEFAULT_RULES), 'xc-door-4'), 'today\'s door opened: no link');
ok(!str_contains(ChristmasCalendar::hero([], $day('2026-12-04'), Calendar::DEFAULT_RULES, false), 'xc-door-'), 'someone who cannot open doors: no link');
ok(!str_contains(ChristmasCalendar::hero([], $day('2026-12-28'), Calendar::DEFAULT_RULES), 'xc-door-'), 'after the 24th: no link');
$html = ChristmasCalendar::doors($ready, [], $day('2026-12-04'), true, null, $url, 't');
ok(str_contains($html, 'id="xc-door-4" class="xc-door xc-today xc-ready"') && str_contains($html, 'id="xc-door-24"'), 'every door can be jumped to');
ok(str_contains($html, 'id="xc-door-9" class="xc-door xc-shut"') && str_contains($html, '🔒 9 Dec'), 'a locked door shows its date in text, not only on hover');
$won = ChristmasCalendar::winnings([5 => ['type' => 'friend', 'amount' => 25, 'code' => 'XMAS-AB"C', 'got' => 'A code']]);
ok(str_contains($won, 'data-xc-copy="XMAS-AB&quot;C"') && str_contains($won, '>Copy code</button>') && str_contains($won, 'role="status"'), 'a code has a copy button, escaped, and the result is announced');

// What one customer can expect by a December day, for the admin's preview.
$est = Calendar::estimate($ready, Calendar::DEFAULT_RULES, 4);
same(['doors' => 4, 'days' => 1.0, 'requests' => 2.0, 'discounts' => 1.0, 'best_discount' => 10, 'friend' => 0.0, 'code' => 0.0, 'greetings' => 1.0], $est, 'by December 4 with the ready plan');
$est = Calendar::estimate($ready, Calendar::DEFAULT_RULES, 31);
same([24, 14.3, 17.9, 4.0, 25, 3.0, 1.0], [$est['doors'], $est['days'], $est['requests'], $est['discounts'], $est['best_discount'], $est['friend'], $est['code']], 'all 24 doors, door 21 a surprise by its odds');
same(0, Calendar::estimate($ready, ['off' => ['discount']] + Calendar::DEFAULT_RULES, 31)['best_discount'], 'a gift that is off is not expected');
same(0.0, Calendar::estimate($ready, Calendar::DEFAULT_RULES, 31, false)['days'], 'without a subscription: no free days');
$preview = CalendarReport::preview($ready, Calendar::DEFAULT_RULES, 4);
ok(str_contains($preview, 'customers can open doors 1 to 4') && str_contains($preview, 'up to 10%') && substr_count($preview, '<li ') === 4, 'the preview of December 4');
ok(str_contains(CalendarReport::preview($ready, ['catch_up' => false] + Calendar::DEFAULT_RULES, 4), 'door 4 only'), 'the preview without missed doors');

// A customer's gifts, for the admin.
$gifts = CalendarReport::gifts((object) ['id' => 7, 'first_name' => 'Ann', 'last_name' => '<b>', 'email' => 'ann@example.com'], 2026,
    [5 => ['type' => 'friend', 'amount' => 25, 'code' => 'XMAS-<X>', 'got' => 'A code <i>', 'at' => 1796457600, 'service_id' => 12], 1 => ['type' => 'days', 'amount' => 1, 'text' => 'Old door']],
    ['percent' => 15, 'until' => 1801000000, 'state' => 'used', 'used_at' => 1796500000, 'invoice_id' => 44]);
ok(str_contains($gifts, 'Ann &lt;b&gt;') && str_contains($gifts, 'XMAS-&lt;X&gt;') && str_contains($gifts, 'A code &lt;i&gt;') && !str_contains($gifts, '<i>'), 'the customer\'s gifts are escaped');
ok(str_contains($gifts, '#12') && str_contains($gifts, '15% used on invoice #44') && str_contains($gifts, 'seasons_calendar_2026'), 'with the subscription, the used discount and where it is kept');
ok(str_contains($gifts, 'Old door') && str_contains($gifts, '<td style="text-align:left;padding:.3rem .9rem .3rem 0;vertical-align:top">–</td></tr>'), 'a door from before 1.6: no time or subscription');
ok(str_contains(CalendarReport::gifts((object) ['id' => 7, 'email' => ''], 2026, [], null), 'none'), 'no doors and no discount');
same('7 free day(s) · Epic (off: greeting only)', CalendarReport::giftText(['type' => 'days', 'amount' => 7], ['days']), 'a door whose gift is off says so');

same('Door 7 opens on December 7.', PaywarrSeasons::t('Door :day opens on December :day.', ['day' => 7]), 'texts take values');
same('12 of 1', PaywarrSeasons::t(':n2 of :n', ['n' => 1, 'n2' => 12]), 'the longer name is replaced first');

foreach ($results['fail'] as $fail) {
    echo "  FAIL  $fail\n";
}
echo "\n{$results['pass']} passed, " . count($results['fail']) . " failed\n";
exit($results['fail'] ? 1 : 0);
