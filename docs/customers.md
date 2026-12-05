# What customers see

The box on every page, the welcome mail, reminders, the password reset, the top bar, and the languages.

## "Your access is ready"

![The box in the bottom right corner](../screenshots/banner.png)

As long as a customer has a paid subscription with an invitation that hasn't
been used yet, every page in the client area shows a small box at the bottom:

- **Right after payment:** "Your access is being prepared". Paymenter creates the invitation in the background a few seconds
  after payment. The box checks every 3 seconds and moves to the next step on
  its own, without reloading the page.
- **Ready:** "Your access is ready" with the button **Create your user**,
  which opens the invitation link directly.
- **Expired:** "Your invitation link has expired" with a button to the
  subscription, where the customer can get a new link.
- **User not created:** the link was used, but no user was made (e.g. a Plex
  share that failed): "Your user was not created" with a button to the
  subscription, where the customer gets a new link.
- **User created:** the box disappears by itself.

The customer can close it with ✕; it comes back if the message changes (e.g.
from "ready" to "expired").

Pages don't get slower: the box is drawn from what is stored on the
subscription and checks the media account in the background (at most 40 times a minute per
customer). It uses the theme's colours, so it fits the default theme and
custom themes alike. If the queue gives up on creating the invitation, the box stops
waiting after 15 minutes.

**"Problems? Get a new link":** by an unused link, and by a link that was used
without a user being made, the subscription has this button. The customer gets
a new link and the old one stops working; at most once an hour. A customer
who has a user only gets a new link when you allow it in admin ("Allow a new
link", see [Admin](admin.md#customers)), so one subscription never turns into two users.

## Welcome mail

Tick **Send Paywarr's welcome mail** on the server, and customers get Paywarr's
own welcome instead of a bare link: the button(s) to create their user, three
steps to get going (create the user, where to watch, where Requests and "Report
a problem" are), **where to watch** with the apps for their media server
(Jellyfin, Emby, Plex, Silo in the browser), a button to your **Discord**, and
**your own words** from "Your own words in the welcome mail". A new invitation
later (a new link, a reset, a new media server) sends "Your new link" the same
way.

Paymenter still sends its own "Service activated" mail. Turn that template's
mail off (Admin → Notification Templates → Service activated), or empty the
products' Email template, so customers don't get two.

## Reminders

Each is switched on for the server, and sent once, by mail and as a private
Discord message to customers who connected Discord:

| Setting | When |
|---|---|
| Remind: the trial ends in 2 days | Two days before a trial ends, with a link to the subscriptions |
| Remind: user not created 2 days after the link | With the link again, while it still works |
| Remind: renews in 3 days and the invoice is unpaid | Not when paid automatically (a card or PayPal subscription) |

Paywarr Stats can add a fourth: customers who watched nothing for a number of
days ("Remind customers who watched nothing for (days)" on Paywarr Stats).

The bot can only write to members who share your server with it, and who
haven't closed their direct messages; the mail goes either way.

## Forgotten login

The customer has two logins:

- **The Paymenter account** (where they pay): Paymenter's own "Forgot password"
  on the login page. It just needs Paymenter to be able to send email.
- **The Jellyfin/Emby user** (where they watch): on an active subscription the
  client area shows the **username** and a button **"Reset password"**. The
  button opens a Paywarr page where the customer chooses a new password. The link
  works for 24 hours, and a new click invalidates the previous one.

The button only exists while the subscription is active, and only for the
subscription's own user. Plex customers reset their password through Plex.
If the media server is unreachable, the customer gets a message to try
again, and the actual error is written to Paymenter's log.

## Pausing

With **Customers may pause: times a year** set under Paywarr → Settings, active
subscriptions (not trials) get **Pause subscription**. The customer chooses
how long (up to **Longest pause (days)**, 30 by default): access is switched
off, the renewal date moves as many days, and their user and history stay.
They get a mail (and a Discord message) with a link to resume early; the pause
ends by itself on the day. Each pause shows on the customer card in admin.

## Coming back

With **Come-back code: days after cancelling** and **% off the first month**
set, a customer whose subscription was cancelled that many days ago (and who
has none running) gets one code by mail and Discord, valid for **Come-back
code: valid for (days)** (30 by default). At most once a year per customer;
trials get their own reminder instead.

## Invite a friend

With **Invite a friend: % off the friend's first month** set, customers with a
paid subscription get **Invite a friend** (in the My <site name> menu and on
its page): their own code (e.g. `PETER-DTH9`, a Paymenter coupon), a link to
share (`/paywarr/join/<code>`), and a form to email it. A friend who opens the
link lands on the product the customer has (or the shop) with a note about the
discount, and in the cart the
code is applied by itself; they can also type it under "Coupon". A friend who pays
with it gets that discount on their first period; once their first invoice is
paid, the customer gets **free months** (1 by default) added to their
subscription, and a mail saying so. Each friend can use a code once, and
nobody can use their own.
**Invite a friend: products the friend's discount is on** limits the code to
the products you choose (e.g. not yearly plans); empty means every
subscription. Changes apply to codes made before too.

## Shared invitation links

In **Admin → Paywarr: Customers → Invitations**, choose **Create shared link**.
Select the media server and a product with a free plan for that server. The
product determines the libraries and any trial duration. Set when the link
expires and how many accounts can claim it, or enable unlimited uses. Leave
the code blank to generate one.

Copy the URL from **Shared invitation links**. Anyone with the URL can sign in
or create a Paymenter account and claim it once. Each claim creates a
subscription and uses that server’s usual media setup flow. Expiring or revoking
the link stops new claims. Existing subscriptions continue under their own terms.

## Extra users

A subscription can have extra users, e.g. for family. Make a configurable
option with environment variable `extra_users` and values `0`, `1`, `2`, …
(with a price each, as with Requests), attach it to the product, and set
**Extra users: at most** on the product. Each extra user gets their own
invitation on every media server of the subscription ("Jellyfin · user 2"),
in the welcome mail and on the subscription, and follows the subscription:
paused, suspended, cancelled. Buying fewer later removes the last ones.
**Max streams at once** applies to each user, or to all together with
**Extra users share "Max streams at once"**.

## Anniversaries

With **Anniversary: every (months)** set (e.g. 12), a paying customer gets a
thank-you on that day, by mail and Discord, with **Anniversary: gift**: free
days added to their subscription, a discount code, or only the thank-you.
Customers already past an anniversary when it is switched on are not
rewarded backwards.

## Service status

Customers with a subscription see a bar on top of the client area while a
notice concerns them, and **Service status** in their menu (`/status`, also
open to visitors who have the address) lists every media server,
up or down, the notices, and those of the last 14 days. A media server that
goes down (two checks in a row, every minute: Tracearr's servers, and every
Silo) gets a notice by itself, posted in the announcements channel, and ended
when it is back. Your own notices are made in admin (see Admin).

Planned maintenance shows as a countdown in the bar from the first reminder,
and under **Planned maintenance** on `/status`. Reminders come by the ways you
chose (mail, Discord, the bell, the channel). With maintenance mode, customers
see "We are back at …" instead of the client area and the shop while it lasts;
they can still sign in and out, and see `/status`.

## Help and getting started

**Help** in the menu of customers with a subscription (`/paywarr/help`): guides per device (TV, Apple TV, Android,
computer, Plex, Silo), only for the media servers the customer has, frequently
asked questions, a search, and "Didn't help?" with Report a problem and a
ticket. Paywarr's own texts, in the customer's language, until you edit them
under Paywarr → Help page.

**On a new device** at the top of the help page has a QR code per media
server the customer has. Pointed at with a phone's camera it opens that
server's guides (`/paywarr/guide/jellyfin`, `emby`, `plex`, `silo` or `all`)
on the phone. The code is only a link to the guides: nothing about the
customer, no user and no password, and the guide page opens without signing in
(search engines are asked not to list it).

New customers (their first 30 days) see **Getting started** on the dashboard:
create your user, watch something, connect Discord, ask for a movie or show,
get the app. Steps tick themselves; the customer can hide it.

## What's new

**What's new** under **My <site name>** in the menu (`/paywarr/whats-new`):
the news you write under Paywarr → What's new, newest first. What came since
the customer last looked is marked **New**, the menu says how many (e.g.
"What's new (2)"), and the dashboard has a line with **See what's new**. Once
the customer has looked it is no longer new. New customers start from their
sign-up, so older news isn't new to them. Unlike an event card, news stays to
be found again.

## Changing media server

**Change media server** on the subscription, when there is a choice: another
value of the `media_server` option at the same price, or another of the
product's servers. Free, once a month; a dearer choice links to Paymenter's
Upgrade. The new invitation is mailed, and the old user stays until the new one
is made (at most 7 days).

## Unpaid orders

With **Unpaid order: remind after (hours)** under Paywarr → Settings, an order
whose first invoice is unpaid gets one mail with the link to pay (and a second
with **remind again after (hours)**). Orders older than a week are left alone.

## The dashboard (My <site name>)

The dashboard is the customer's home: the logo and the home-screen app open it
when they are signed in (visitors get the front page), and **My <site name>**
in the menu and `/paywarr/me` lead there. Staff see **Open admin** above it all.
From the top:

1. **What needs doing:** an unpaid or overdue invoice (**Pay now**), a paused
   subscription, a trial that ends within three days, their anniversary.
2. **Getting started** while their user isn't made yet.
3. **Watch now:** the Open buttons with the server's status (or Create your
   user) and when each subscription renews; the shortcuts (Requests, My stats,
   Help, My devices, Report a problem, Discord, each only when they have it);
   the service status when something is wrong; movie night, challenge, friend
   pass, Invite a friend and Save with yearly.
4. **Loaded after the page**, so the dashboard never waits for a media server:
   new episodes of their shows, their latest requests and how many are left,
   what's on the server, a "Your last 30 days" card from Paywarr Stats 1.17,
   **Continue watching**, **Because you watched**, **New on the server**,
   **Popular now** and **Coming soon**. A poster opens their media server.
5. **Account:** subscriptions, unpaid invoices and tickets, compact.

Only the customer's own things are shown, the part loaded after the page needs
them to be signed in and is never cached by the browser. With a theme other
than Paywarr's, the same comes at the bottom of that theme's dashboard.

## A subscription's Overview

A Paywarr subscription's page has an **Overview** under the buttons: three
steps (create your user, get the app, watch something), a card per media
server with their user and **Open** (or **Create your user**), and shortcuts.

## The selection for visitors

With **Show the selection to visitors** under Paywarr → Settings, the front page
gets a row of posters ("Something for everyone") and **See the whole
selection** opens `/catalog`: movies and shows apart, posters only (no titles
or search), and **See subscriptions**. The posters are what's new and popular
in Tracearr; Paywarr serves the images itself.

## Mails

Paywarr's mails share one design: the logo from Paymenter's settings on a
dark top (the site's name without one), the button in **Mail colour** from the
media server, and links to My <site name>, Help and Status at the bottom.
Paymenter's own mails (invoices, receipts) are Paymenter's.

## Campaigns, movie nights, challenges, friend pass

- While a **campaign** runs, a banner with a countdown shows the code (or, for
  customers, that their next renewal is cheaper).
- **Movie night** (a card on My <site name> while one is planned for them):
  when, who is coming, "I'm coming", their Open links and the Discord thread,
  and a reminder an hour before.
- **Challenge** (a card on My <site name> while one runs): their progress, the
  leaderboard (first names) and the prize.
- **Friend pass** (paying customers, when switched on; a card on My
  <site name>): a free week for a friend, once a month, and the passes they gave.

## In the top bar

Signed-in customers with a subscription get links next to Home and Shop (in
the menu on a phone):

| Link | Who sees it |
|---|---|
| **🟢 Open Plex**, **Open Jellyfin**, **Open Emby**, **Open Silo** | Customers who have created their user: one per media server, with a dot for the servers they use (🟢 running, 🟠 maintenance, 🔴 down) |
| **✨ Create your user** | Customers whose user isn't made yet: their invitation (a menu, one per server, when several wait); it becomes Open within a minute of creating the user |
| **My <site name>** (a menu) | Dashboard, and while they are on: Movie night, Challenge, Friend pass, Invite a friend, Report a problem; and Service status |
| **Requests** | Customers with requests (see *The Requests tab*) |
| **Help** | Every customer with a subscription |

[Paywarr Stats](https://github.com/Lolles1911/Paywarr-stats) adds **My stats**
there too. Paymenter shows them as plain links; how they look is up to the
theme.

## My devices

**My → My devices** (`/paywarr/devices`): what plays on the customer's users
right now, with **Stop**; the devices used in the last 30 days (device, app,
last play, plays), from Tracearr; and **Choose a new password**, which opens
a Paywarr page to set a new password for Jellyfin and Emby users (Plex
passwords are the customer's own Plex account). At most 6 a hour.

## Coming soon

With Sonarr and/or Radarr under Paywarr → Settings (URL and API key, read only),
**Coming soon** (`/coming-soon`, and under My) shows new episodes and movies
due in the next 30 days, per day with posters: Sonarr's air dates (one entry
per show and day, "New show" / "New season" on a first episode), and Radarr's
digital (else disc) release, so cinema-only dates are left out. Nothing that is
already on the server. With **Coming soon for visitors**, the front page gets a
row for the next two weeks and visitors can open the page too.

## Save with yearly

A customer paying monthly (or every few months), not paid automatically, whose
product has a **yearly plan** in Paymenter (1 year, or 12 months) that is
cheaper, sees **Save with yearly** under My and on the My page: the yearly
price, what they pay now in a year, and the saving. **Switch to yearly** changes
nothing now: the next renewal invoice (or the one already waiting) is for a
year. Until that invoice is paid they can press **Keep paying monthly**.

## Waiting list

When a product is sold out (Paywarr → Capacity), its page shows **Sold out right
now** with **Join the waiting list** (an email for visitors). When seats open,
as many as there are free seats get "A seat is free"; the shop is open to
everyone then, so it is first come. 48 hours later, if a seat is still free,
the next on the list.

## Because you watched

On the My page, after "Continue watching": titles that other customers who
watched the customer's latest title also watched (most shared first), from
Tracearr's last 90 days of plays, without what the customer has already seen.
Only titles on the server. Without Tracearr, or before the customer has watched
anything, the row isn't there.

## Most wanted

On Requests (Seerr), a title someone has requested that isn't on the server
yet shows **I want it too**; the start page lists the most wanted. A request
counts as a vote, and requesting something already requested adds a vote
instead of an error. You see them under Paywarr → Most wanted.

## The app on the home screen

The client area can be added to a phone's home screen ("Add to Home Screen" in
Safari, "Install app" in Chrome) and opens as an app, full screen. Icon:
**App icon** under Settings → Shop (a square PNG, at least 512 x 512), else
Paymenter's favicon or logo, else the first letter of the site's name. No push
messages.

## The library in numbers, new devices

- With Tracearr, the front page (with "Show the selection to visitors") shows
  the number of movies, shows, episodes and titles in 4K; the My page and each
  product's page show them too (a product: its media server types).
- **New device on your account**: the first time a device plays on a
  customer's user, they get a mail asking if it was them, with a link to My
  devices. The first check only learns the devices already in use.

## New episodes of your shows

When a new episode of a show a customer watched in the last 60 days arrives,
they get **"New episodes of your shows"** with the shows and episodes, from
Tracearr. Under Paywarr → Settings → Reminders, **New episodes** chooses once a
day (the default, after 17:00), right away, once a week (Sunday) or off. The
first run only notes the time. Customers can stop it under "News from your
shows" in their mail settings.

## Posters open the title

On the My page, a poster opens the title itself on Jellyfin and Silo; on Plex
and Emby it opens the server, as before.

## Languages

Customer texts follow the language Paymenter shows the visitor: the language
switch in the menu if you allow several languages (**Admin → Settings →
General → Allowed Languages**), otherwise the site's default language.

| Language | File |
|---|---|
| English | Built in (the texts in the code) |
| Danish | `extensions/Servers/Paywarr/lang/da.json` |

Any other language shows English. To add one, copy `da.json` to the language's
code, e.g. `de.json`, and translate the values on the right; leave the keys on
the left as they are. Words starting with `:` (`:count`, `:name`) are filled in
by the extension, so keep them. The test suite checks that `da.json` has every
text the code uses, which is a quick way to see what a new language is missing.

Messages for you (the log, Test Connection, the product fields in admin) are in
English.

[← Paywarr](../README.md)
