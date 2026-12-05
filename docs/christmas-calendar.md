# Christmas calendar

Customers open a door a day from 1 to 24 December. Behind each door is a small
gift: free days, free requests, a discount on the next invoice, a code for a
friend or for the customer, a surprise, or a greeting. Any door can also show
a picture and a link.

## Turning it on

Admin → Extensions → Paywarr Seasons → **Christmas calendar** (off by default).
It needs Paywarr. The doors are in the admin under **Paywarr: Mail and offers
→ Christmas calendar**. There is a ready plan for all 24 doors, and **Edit**
changes one door: its gift, its text, a picture and a link. **Who and which
gifts** chooses who may open doors and turns gifts off. The page also shows how
many customers opened each door this year.

### A plan per year

Each year has its own plan. **Year** shows the plan of last year, this year or
the next two; next year's can be made ready while this year's runs. A year
without its own plan uses the newest one from before it (or the ready plan),
so nothing has to be done each year. **Copy a plan** copies another year's
plan into the year shown, and **Use the ready plan** puts the ready plan back
for that year only. Plans for years that are over can be looked at, not
changed.

### Preview and a customer's gifts

- **Preview**: pick a day in December and see which doors are open then, every
  door's gift, and what one customer can expect by that day (free days, free
  requests, the best discount, codes and greetings), with the surprises'
  weights and the gifts that are off counted in.
- **Customer's gifts**: an ID or email shows which doors that customer opened
  and when, what each gave (the code too) and the text they read, the
  subscription a gift went to, and their discount: waiting, used (with a link
  to the invoice) or expired. It also says where all this is stored.

## Who and when

- By default, only customers with an **active Paywarr subscription that has
  been paid at least once** can open doors. Under **Who and which gifts** you
  can also let in:
  - **customers in a trial**,
  - **customers with free access or a gift card**,
  - **everyone with an account**, also without a subscription. They get the
    greeting instead of free days and free requests (those go onto a
    subscription); discounts, codes, pictures and links work. A discount then
    comes off their first order.
- **Only these products**: when products are chosen, only subscriptions on
  them count. Request top-ups never count.
- Other customers see the calendar, but its doors stay closed.
- Door N opens on **December N**. A missed door can still be opened until
  **December 31**. Turn off **Missed doors can be opened until December 31**
  (under Who and which gifts) and a door opens only on its own day; after that
  it shows as **Missed**, gone for good. Dates follow the shop's time zone.
- Each door opens once per customer and year. Doors open one at a time per
  customer (a lock and a database transaction), so clicking twice doesn't give
  twice, and if something fails while a door opens, neither the gift nor the
  open door is kept: the customer can just try again.
- Customers find it at `/christmas-calendar`, in the dashboard menu and as a
  card on the dashboard (in December).

## The gifts

| Gift | What happens |
|---|---|
| **Extra days** | The subscription that renews first renews N days later (Paywarr's "Give days", without the mail). |
| **Free requests** | N extra requests on the customer's request package, for 30 days (Paywarr 2.13.0 or newer). Without a request limit (or with an older Paywarr), the customer gets one free day instead. |
| **Discount on the next invoice** | N% off the next invoice of a Paywarr subscription, taken off by itself once: **no code**. The door and the calendar page say so, and the invoice line shows "(Christmas calendar: -N%)". It goes only on the line
Paymenter makes for a renewal (or the first order) of that customer's own
Paywarr subscription, and is marked used together with that invoice: an
invoice that is not saved leaves it waiting. It lasts 60 days, or until a week after the next renewal if that is later. Discounts don't add up: the bigger one is kept. |
| **A code for a friend** | A one-time code `XMAS-XXXX-XXXX` with N% off a Paywarr subscription's first period, valid 60 days. It is listed in Paywarr → Discount codes. |
| **A code for the customer** | The same kind of code, for the customer to use themselves in the checkout (for example a bigger plan). It shows in the opened door. |
| **A surprise** | 2 to 6 of the gifts above, each with a weight; one is drawn each time a customer opens the door (weights 70, 25 and 5 give them 70%, 25% and 5% of the time). |
| **Random** | A gift from the **gift pool**, drawn for each customer when they open the door: customers get different gifts behind the same door. |
| **A greeting** | Only the text. |

## The gift pool and Shuffle

**Gift pool** (above the doors) is one list of 2 to 10 gifts, each with a
weight, like a surprise's. Until you change it, it is: 1 free day (30), 2 free
requests (25), 10% off the next invoice (20), a 20% code for the customer
(10), a 25% friend code (10) and 5 free days (5).

- A **Random** door draws one of the pool's gifts each time a customer opens
  it. Its rarity is the drawn gift's, and **Door 24 draws only Rare or
  better** works on it too.
- **Shuffle** fills the doors of the year's plan from the pool, in one go:
  - **Gifts drawn now**: each door gets a gift drawn now, the same for every
    customer, with a plain text ("2 free days."). You see them in the list
    before December and can change any with **Edit**.
  - **Random doors**: each door becomes a Random door.

  Doors a customer opened already stay as they are, and so do greeting-only
  doors unless you choose otherwise. Gifts that are off are never drawn.
  **Use the ready plan** brings the ready plan back.

## Rarity and the odds

Every gift has a rarity: **Common, Uncommon, Rare, Epic or Legendary**. By
default it follows the gift's size:

| Gift | Common | Uncommon | Rare | Epic | Legendary |
|---|---|---|---|---|---|
| Extra days | 1 | 2-3 | 4-6 | 7-13 | 14+ |
| Free requests | 1-2 | 3-4 | 5-9 | 10-19 | 20+ |
| Discount or code (%) | 1-14 | 15-24 | 25-39 | 40-59 | 60+ |
| A greeting | always | | | | |

**Edit** on a door (or on each gift of a surprise) can choose a rarity
instead. The customer's page shows **The odds**: the chance of each rarity per
door, from the plan, the surprises' weights and the gifts that are off. The
admin page shows the same numbers at the top.

**Door 24 draws only Rare or better** (under Who and which gifts): when door
24 is a surprise, it draws only its Rare, Epic and Legendary gifts (if it has
any).

## The page

The customer's page shows how many doors they opened, how many they missed (or
how many are ready, and how many of those are from earlier days), today's door
with a **Go to today's door** link, a countdown to the next door, **Your
winnings** (each opened door with what it gave, its rarity, a code with a **Copy code**
button, picture and link) and The odds. Closed doors say the date they open. Door 24 is the big Christmas Eve door.

**Gifts that are off** (under Who and which gifts) are never given: a door
with one gives its greeting and tells the customer the gift is not part of the
calendar right now, and a surprise or a Random door never draws it.

**Picture and link:** a picture (PNG, JPEG, GIF or WebP, at most 2 MB) is
uploaded to Paymenter's public storage (`seasons-calendar/`), and the link must
start with `http://` or `https://`. Both show under Your winnings once the door
is opened, the link in a new tab.

The door's text is what the customer sees when the door opens. What a customer
got is stored on the customer, in their properties: `seasons_calendar_<year>`
for the opened doors and `seasons_calendar_discount` for the discount (waiting,
or used with its invoice). The plans and the rules are stored in Paymenter's
properties table (`paywarr-seasons`, `calendar-plan-<year>`, `calendar-plan`
from before 1.6.0, and `calendar-rules`).

[← Paywarr Seasons](seasons.md)
