# Changelog

What changed in each version of Paywarr. Each section is also the text of its
release on GitHub (`.github/release-notes.sh` puts it there).

## 2.28.0 (2026-12-05)

Paywarr Seasons 1.8.0: the computer can decide what is behind the Christmas
calendar's doors.

- **Gift pool** (Paywarr → Christmas calendar): one list of gifts with
  chances, e.g. 1 free day 30%, 2 free requests 25%, 10% off 20%.
- **Random doors**: a door that draws a gift from the pool for each customer
  when they open it, so customers get different gifts behind the same door.
  Gifts that are off are never drawn, and "Door 24 draws only Rare or better"
  works on it too.
- **Shuffle**: fills the year's doors from the pool in one go, either with
  gifts drawn now (the same for everyone, shown in the list so you can change
  them) or with Random doors. Doors customers opened already, and
  greeting-only doors if you like, stay as they are.

## 2.27.0 (2026-12-05)

Paywarr Stats 1.28.0 is now part of Paywarr.

- **Paywarr Stats moved into Paywarr.** It was a separate repository; now
  it is in this one, and `install.sh` and the Docker image install it with
  Paywarr. One release, one update: **Paywarr → Updates** shows Paywarr only,
  and Paywarr Stats comes with it. Its settings stay as they were. If you
  installed it from `/opt/paywarr-stats`, that folder is no longer used and
  can be deleted. Its documentation is in [docs/stats.md](docs/stats.md),
  its history until now in [docs/stats-changelog.md](docs/stats-changelog.md).
- **"Check my playback" for customers** (Paywarr Stats 1.28.0,
  `/stats/playback`, linked at the top of My stats). The customer starts
  something on the device they want to check and presses **Check**. For each
  of their own streams playing right now, it says whether it plays directly,
  as a direct stream, or is converted, why (for example subtitles drawn into
  the picture, a quality set lower than the file, or a picture or sound
  format the device can't play), and what to do about it. Only the
  customer's own users are shown: Silo by account ID, others by name and
  server, never a namesake on another server. It is read fresh on every
  check, limited to 20 a minute.
- **Fixed in Paywarr Stats: rate limits counted together** with each other
  and with Paywarr's, the same fix as in 2.26.0. Each page now has its own
  count.
- Paywarr Stats' tests run with Paywarr's on every push, also in a real
  Paymenter.

## 2.26.0 (2026-12-05)

Paywarr Seasons 1.7.0, What's new for customers, and a QR code to the guides.

- **Event cards** (Paywarr → Event cards): a card with a title, a few words,
  an emoji and a button, for a period you choose. It shows right under the
  top of the front page, on the customer's dashboard, or both, and goes away
  by itself. A button may only lead to a page in the shop or an `https://`
  address.
- **Planned effects** (Paywarr → Effects): an effect for a period on the
  pages you choose, e.g. confetti on your birthday; afterwards the normal
  effect is back by itself. **Preview** shows a sample page at a phone's,
  tablet's or computer's width with the effect a date has and the amount, and
  says why (admins only).
- **Votes** (Paywarr → Votes): a question with 2 to 6 answers on the
  dashboard. Signed-in customers (or only those with an active subscription)
  vote once, also with several clicks at the same moment; the result shows
  when the vote has closed.
- Event cards, effects and votes are planned with a start and an end, show
  whether they are planned, showing or over, and can be copied to next year.
- **What's new** (Paywarr → What's new): news for customers, newest first,
  on `/paywarr/whats-new` and under **My <site name>** in the menu. What came
  since the customer last looked is marked new, and the dashboard and the
  menu say how much. Unlike an event card, news stays to be found again.
- **On a new device**: the help page has a QR code per media server the
  customer has, to that server's guides on `/paywarr/guide/…`. The code is
  only a link to the guides, with nothing about the customer in it, and the
  guide page opens on a phone without signing in.
- **Fixed: "Too many requests" on a page the customer had hardly used.**
  Laravel counted every rate-limited page of Paywarr and Paywarr Seasons
  together per customer, so a customer who had clicked around (the dashboard,
  requests, the calendar's doors) could be refused elsewhere. Each page now
  has its own count, with the same limits as before.
- **Clearer "Discord settings are incomplete".** Saving a server without
  Discord could fail because a browser filled the saved password into a
  Discord field. The message now names the fields that have a value (never
  the value) and says to empty them when you don't use Discord.
- Tested in a real Paymenter on MariaDB and SQLite, also in a browser.

## 2.25.0 (2026-12-05)

Paywarr Seasons 1.6.0: the Christmas calendar made safer and easier to run.

- **A door gives its gift once, also when something fails.** Opening a door,
  giving its gift and recording it happen together in one database
  transaction under a lock per customer. If anything fails on the way, nothing
  is kept and the customer can try again; six clicks at the same moment still
  give one gift. Free requests reach Seerr only once the door is saved.
- **The calendar's discount goes on the right invoice line, once.** Only on
  the line Paymenter makes for a renewal (or the first order) of the
  customer's own Paywarr subscription, and it is marked used together with
  that invoice: an invoice that isn't saved leaves the discount waiting, and
  two invoices made at the same time can't both take it.
- **The customer's page:** a **Copy code** button on codes, a **Go to today's
  door** link, how many ready doors are from earlier days, and the date on
  each closed door.
- **A plan per year.** **Year** on the admin page shows last year's, this
  year's or a coming year's plan, so next December can be made ready now.
  A year without its own plan uses the one before it, so the plan you have
  carries on. **Copy a plan** and **Use the ready plan** work per year.
- **Preview** shows the doors open on a given day in December and what a
  customer can expect by then. **Customer's gifts** shows one customer's
  doors, gifts, codes, the subscription they went to and their discount
  (waiting, used with its invoice, or expired), and where it is stored.
- **The effect script is its own file** the browser keeps, and a new
  **Pages** setting shows the effect on every page, every page except paying
  (cart, checkout, invoices and so on) or the front page only.
- `install.sh` puts a new folder in place only once it is fully copied, and
  puts the old one back if copying fails.
- Tested in a real Paymenter on MariaDB and SQLite, also in a browser, on
  every change (GitHub Actions).
- Paywarr Seasons is only made here now; the separate Paywarr Seasons repo
  and its image are no longer needed. Settings and doors are kept.

## 2.24.0 (2026-12-05)

- **The media server's own user ID is kept.** Next to each customer's media
  server user, Paywarr now also records the server's own ID for it: Jellyfin's
  and Emby's user ID, the Plex account ID, the Silo account ID. Paywarr Stats
  1.20 uses it to find the customer in Tracearr even when two people have the
  same username on two servers. Subscriptions from before get it by
  themselves: the hourly run fills in a few at a time, only for users still
  found with the same ID and name. It is a property of its own ("Media server
  user IDs"), so nothing that reads the users changes.

## 2.23.0 (2026-12-05)

- **Tabs in the admin: 11 Paywarr items in the sidebar instead of about 40.**
  Pages that belong together share one item and show each other as tabs at
  the top, like Paywarr settings: **Customers** and **Access** (Paywarr:
  Customers), **Viewing**, **Mail**, **Offers** and **Events** (Paywarr: Mail and
  offers), **Setup**, **Status** and **Maintenance** next to Paymenter's
  Servers and Products. The numbers on the pages (customers to look at, servers
  down, updates waiting) are added up on the item. Every page keeps its address;
  the admin dashboard still links them all. See [docs/admin.md](docs/admin.md).
- The Christmas calendar (Paywarr Seasons) is a tab under Events. Paywarr
  Stats 1.19.0 puts its pages under Viewing; with an older Stats they stay
  separate items.

## 2.22.1 (2026-12-05)

- The release check of the Docker image looked for the old group name
  "Paywarr: Status and maintenance", so 2.22.0's image was not published. It
  now looks for **Paywarr: Setup and status**. No change in Paywarr itself.

## 2.22.0 (2026-12-05)

- **A tidier admin menu: four Paywarr groups instead of seven.**
  - **Paywarr: Customers**, as before.
  - **Paywarr: Viewing**: Paywarr Stats' pages, once (they were in both
    "Paywarr: Operations" and "Paywarr Stats"). Needs Paywarr Stats 1.18.0.
  - **Paywarr: Mail and offers**: mail and help, offers and events, and the
    Christmas calendar.
  - **Paywarr: Setup and status**: servers and products, status and
    maintenance.
  - The same groups are the links on the admin dashboard. See
    [docs/admin.md](docs/admin.md).

## 2.21.2 (2026-12-05)

- **Fixed:** the price cards on the front page didn't show the media servers
  (Plex, Jellyfin, Emby, Silo) of servers saved with **Connection type**.

## 2.21.1 (2026-12-05)

- **Fixed:** the front page answered with an error (500) when a subscription
  includes additional media servers. They are saved as a list, and the price
  cards read them as text. If the price cards' details can't be read again,
  the front page shows prices and descriptions, and the error goes to the log.

## 2.21.0 (2026-12-05)

- **A new front page** in the Paywarr theme:
  - **The subscriptions as price cards:** the price and how often it is paid,
    the media servers, screens at once, requests, extra users, the trial,
    **Most popular** (the one most customers have) and **Choose** straight to
    the checkout. Categories stand side by side when there is room.
  - **Next to the headline:** visitors get "Already a member? Sign in" (and
    "Try free" when there is a trial); customers their Open buttons and the
    way to their dashboard.
  - **Watch anywhere:** the apps for the media servers the shop sells.
  - **Good to know:** short answers (how fast, trial, screens, requests,
    what you need, cancelling), shown when they apply, all open.
  - **Movement:** cards that tilt and light up under the pointer, a headline
    that follows it, slowly moving light, a border of light around Most
    popular, and sections that slide in. Nothing moves for visitors whose
    device asks for less motion.
- What a product includes comes from its settings and the database (kept 10
  minutes), never from a media server, so the front page stays fast.
- New texts are English only.

## 2.20.1 (2026-12-05)

- **Open admin** at the top of the dashboard for staff (anyone with an admin
  role), now that the logo and signing in lead to the dashboard. Customers
  never see it.

## 2.20.0 (2026-12-05)

- **One home for customers: the dashboard.** My <site name> and the dashboard
  are one page now. The logo (and the home-screen app) opens the dashboard for
  a signed-in customer; visitors still get the front page. `/paywarr/me` and
  the mails' "My <site name>" link lead to the dashboard.
- **What needs doing, first:** an unpaid or overdue invoice with **Pay now**, a
  paused subscription, a trial that ends within three days (**Keep watching**)
  and their anniversary.
- **Watch now:** the Open buttons with the server's status, Create your user,
  and when each subscription renews. Next to it the shortcuts, the service
  status when something is wrong, movie night, challenge, friend pass, Invite
  a friend and Save with yearly.
- **Loaded after the page** (so the dashboard never waits for a media server):
  new episodes of their shows, their latest requests and how many are left,
  what's on the server, Continue watching, Because you watched, New, Popular
  and Coming soon. With [Paywarr Stats](https://github.com/Lolles1911/Paywarr-stats)
  1.17, a "Your last 30 days" card.
- Invoices, subscriptions and tickets stay, compact, under **Account** at the
  bottom. Themes other than Paywarr's get the same at the bottom of their
  dashboard.
- New texts are English only.

## 2.19.0 (2026-12-05)

- **Tautulli instead of Tracearr, for Plex.** Paywarr settings → Connections
  has a Tautulli card and **Watch data**: Tracearr (the default) or Tautulli.
  With Tautulli, stream limits, My devices, posters (Continue watching, New,
  Popular, "Because you watched"), New on the server, new episodes, new
  device mails, At risk, free access, challenges, the monthly report, the
  library in numbers and service status work for Plex users. Tracearr's
  sharing rules, and Jellyfin, Emby and Silo plays, need Tracearr.
- Tautulli's key stays on the server: posters are fetched by the title's
  Plex ID only, and errors never include the key.
- Paywarr Stats 1.16.0 follows the same choice. See
  [docs/media-servers.md](docs/media-servers.md#tautulli-instead-of-tracearr-plex).

Fixes:

- **Paywarr Admin Theme:** the admin is always dark. With the browser set to
  light, pages were half dark (headings hard to read) and dialogs white. The
  light/dark switch is hidden.
- **Invite to the shop:** when an invited user gets a subscription some other
  way, or is gone from the media server, the daily clean-up forgets the
  invitation and takes back the "keep" it set.
- **Checks** warns when Paymenter's "Must verify email" (Settings → Mail) is
  off: a user invited to the shop is only handed over to a confirmed address.
  Paywarr does not turn it on.
- The image's smoke test no longer fails now and then on the theme step (a
  scheduler run could put old settings back in the cache while the test ran;
  a real start runs the theme check before anything else).

## 2.18.0 (2026-12-04)

- **A new Christmas calendar page.** A header with the doors opened, the
  missed or ready ones and today's door, the 24 doors in order with door 24 as
  the big Christmas Eve door, a countdown to the next door, **Your winnings**
  (what each door gave, with codes, pictures and links) and **The odds**.
- **Rarity.** Every gift is Common, Uncommon, Rare, Epic or Legendary, from its
  size or chosen per gift under Edit. The odds per door show on the page and
  at the top of the admin page.
- **Missed doors, your choice.** Under Who and which gifts: missed doors can
  be opened until December 31 (as before), or are gone after their day and
  show as Missed.
- **Door 24 can draw only Rare or better** when it is a surprise.
- Paywarr Seasons 1.5.0. See [docs/christmas-calendar.md](docs/christmas-calendar.md).

## 2.17.1 (2026-12-04)

- **Fixed: a friend pass link gave "Page not found"** with Paywarr's own
  Jellyfin, Emby or Plex connection. The link only opened for the owner of the
  subscription, not for the friend. Now it opens for the friend signed in with
  the mail address the pass was sent to; without an account they are sent to
  sign in or create one first, and come back to the link. The friend's user is
  never put on the giver's subscription. Passes given before the update work
  too.
- A link that does not open (used, expired, or another account) says so
  instead of "Page not found".

## 2.17.0 (2026-12-04)

- **Plex friends you shared with yourself show up.** Under Paywarr → Media
  server users, Plex friends that have the server shared outside Paywarr are
  listed like Jellyfin and Silo users: link them to a subscription, keep,
  disable (removes the share) or delete them.
  **Note:** from now on they also count for the clean-up and for free access,
  from the day you update. If you have those turned on and want to keep some
  friends without a subscription, mark them **Keep** before the clean-up's
  days have passed.
- **Several users at once.** Tick users without a subscription on Media server
  users and choose **Invite to the shop**, **Keep**, **Disable** or
  **Delete**. Users with a subscription can never be ticked.
- **Invite to the shop.** A mail with the shop, without a deadline: they keep
  watching. When one buys with the same, confirmed mail address, the
  subscription takes over their user with history and settings. See
  [docs/admin.md](docs/admin.md).
- **Silo owners are never listed**, like admins, so Paywarr can never switch
  the owner off or delete them.

## 2.16.0 (2026-12-04)

- **Christmas calendar: no code needed for discounts, said clearly.** A door
  with a discount says "No code needed: N% is taken off your next invoice by
  itself", and the calendar page shows the waiting discount in a box with the
  same words. Opened doors now also show what the customer got.
- **Choose who opens doors.** Under Paywarr: Offers and events → Christmas
  calendar → **Who and which gifts**: also customers in a trial, with free
  access or a gift card, or everyone with an account; and only some products.
  Without a choice it is as before: paying customers.
- **More gifts.** A discount code for the customer, and a surprise that draws
  one of several gifts by chance (with weights). Any gift type can be turned
  off.
- **A picture and a link on any door**, shown when it is opened.
- Paywarr Seasons 1.4.0. See [docs/christmas-calendar.md](docs/christmas-calendar.md).

## 2.15.0 (2026-12-04)

- **Paywarr Theme V2.** The shop and the client area have a new design in
  graphite and blue: the front page, the shop, the checkout and the cart, the
  dashboard, services, invoices, tickets, the account page and the sign-in
  pages. Paywarr's own parts (requests, Discord, the access box and the other
  sections) stay where they were. The poster wall is gone, and with it its
  setting. See [docs/theme.md](docs/theme.md).
- **No more violet and pink.** A theme colour that was saved as one of the old
  violet or pink defaults is removed when the container starts, so the new
  blue default shows; a colour you chose yourself is kept. Paywarr's banners,
  progress bars, the "Information" notice and the default mail colour are blue
  too (a mail colour you set under Mail → Design is kept).
- **Paywarr Admin Theme.** The admin's dashboard becomes a Control Center
  with Dashboard Studio: widgets you can move and resize, charts, and
  Paywarr's cards for staff who may see services. The lists of invoices,
  orders, products, services, tickets and users get tabs. Paymenter's
  permissions decide what each staff member sees.
- **Both are built into the image.** Nothing to mount, copy or install, and
  they stay through restarts and updates. The files are versioned by their
  content, so browsers fetch a new version at once. A Paymenter file is only
  replaced where it is still Paymenter's own v1.5.9 file.
- `install.sh` installs the admin theme too.

## 2.14.0 (2026-12-04)

- **Paywarr Seasons is part of Paywarr.** The seasonal effects and the
  Christmas calendar are in this repo and in the Docker image: Admin →
  Extensions → Install Extension → Paywarr Seasons. Its settings and the
  calendar's doors are kept. See [docs/seasons.md](docs/seasons.md).
- **The Paywarr theme.** A dark, streaming-style theme (`paywarr`) is in the
  image: frosted glass, a violet-to-pink accent, and a poster wall from the
  posters Paywarr shows visitors, or from your own image addresses. Select it
  under Settings → Theme. See [docs/theme.md](docs/theme.md).
- **WaffleHub becomes the Paywarr theme by itself.** A shop that chose the
  WaffleHub theme is switched to `paywarr` when the container starts, with its
  texts, poster images and colours. The waffle logo and posters are not
  included: upload a logo under Settings → General.
- `install.sh` also copies Paywarr Seasons and the theme into Paymenter.

## 2.13.0 (2026-12-04)

- **An alert when the shop is answering errors.** When 5 or more pages answer
  500 within 10 minutes, Paywarr posts once to the alert Discord webhook (the
  last page and the kind of error, never anything secret), and once more when
  pages have answered normally for 30 minutes. **Paywarr → Checks** lists the
  errors of the last 24 hours, also without a webhook.
- **The Docker health check reads the front page.** Unraid and `docker ps` show
  the container as unhealthy while the front page answers an error (before,
  a working `/status` page made it look healthy). Maintenance mode counts as
  healthy.
- **Security fixes in the image every week.** The image is built again once a
  week with Alpine's newest packages, and Laravel and a few other PHP packages
  are updated within the versions Paymenter allows
  (`docker/php-security-updates.txt`): Laravel 12.65 → 12.75 fixes a critical
  sign-in bypass with API tokens on MariaDB. Every image is scanned (Trivy) and
  not published with a critical vulnerability that has a fix. Today's image:
  none high or critical (before: 7 critical, 56 high).
- **Static analysis** (PHPStan with Larastan) runs on every pull request.
- **Free extra requests as a gift** (`giftExtraRequests()`), for Paywarr Seasons'
  Christmas calendar: added to the customer's request package for a number of
  days, like a top-up. The products a gift code works on can be read by it too
  (`giftableProductIds()`).
- **Fix:** Paywarr → Checks lost its other rows when accounts shared an email
  address.
- **Wizarr left-overs:** log lines start with "Paywarr:", and service details
  in the admin say "Media server" instead of "Wizarr" (their stored keys stay,
  so nothing else changes). The tests' media server stand-in has a neutral
  name.

## 2.12.1 (2026-12-04)

- **A missing theme no longer takes the shop down.** When the theme chosen
  under Settings → Theme isn't in the image (for example WaffleHub on the
  public `paywarr` image, which doesn't have it), every page answered 500.
  At start the container now switches to Paymenter's default theme and
  remembers the chosen one; on an image that has it (Paywarr complete), it is
  chosen again by itself. **Paywarr → Checks** says so meanwhile.

## 2.12.0 (2026-12-04)

- **One admin menu.** The sidebar and the admin dashboard show the same five
  Paywarr groups, with the same pages in the same order: **Customers**,
  **Servers and products**, **Mail and help**, **Offers and events** and
  **Status and maintenance**. The links that were on the Paywarr overview are
  on the dashboard now, always open (the overview's address still works).
- **Clearer names.** **Paywarr settings** and **Paywarr updates** (next to
  Paymenter's own Settings and Updates), **Connection status** (was Server
  status: the media server connections) and **Status page** (was Service
  status: the customers' `/status` page and maintenance). Addresses are
  unchanged.
- A product's price plans are open in the product form (Paymenter showed them
  folded).

## 2.11.2 (2026-12-04)

- **Nothing folded away in admin.** Paywarr → Settings (every group and
  connection), Paywarr's settings on a product (including **Advanced
  settings**), the Paywarr overview, the uptime on Service status, the shared
  invitation links, and the Help and fixed-time lists are always open.

## 2.11.1 (2026-12-04)

Security fix. See [Sign-in and session security](docs/sign-in-security.md).

- **An admin could end up signed in as another account.** When a sign-in had
  been idle for 2 hours, Paymenter took the browser's "remember me" cookie
  instead, even when it belonged to another account (for example a customer
  account with the same email address in another case), and switched to that
  account: the Admin link disappeared and `/admin` answered 403. A session or
  cookie of another account now signs the browser out instead of switching.
  Signing in replaces an older "remember me" of the browser, and signing out
  deletes it.
- **One account per email address.** Addresses are trimmed and kept in lower
  case, and an address can't be registered or changed to one another account
  has in another case. Sign-in, "forgot password", registration and the
  account page ignore case on SQLite and MariaDB alike.
- **Existing accounts that share an address** apart from case are kept as
  they are (nothing is merged, deleted or changed) and listed under
  **Paywarr → Checks** and by `php artisan paywarr:emails`. A sign-in that
  can't tell them apart is refused.
- Impersonation now also ends on `/admin` itself.
- Docker: the container trims and lower-cases the other addresses at start.
  New sign-in and session tests run on SQLite and MariaDB, including a
  container restart, before an image is published.

## 2.11.0 (2026-12-02)

- Media operations shows Sonarr and Radarr queue issues, disk space and a capacity forecast based on daily measurements.
- Media operations edits selected quality profile and custom format settings, with a record of changes in the application log.

## 2.10.2 (2026-12-01)

- Invitations recognizes Paymenter's **View Services** role permission. Invitation codes and links require **Update Services**.

## 2.10.0 (2026-12-01)

- Shared Paywarr invitation links for a selected media server and free product, with expiration, limited or unlimited claims, and admin revocation.

## 2.9.1 (2026-12-01)

- Customer links use the Paywarr address. Existing links remain valid.
- Product pages and My page count the same media libraries for a matching
  subscription. Historical Tracearr servers and repeated libraries are
  excluded, and shared title suggestions stay within the customer's libraries.

## 2.9.0 (2026-12-01)

- The customer Requests page has a more prominent search, an updated quota
  summary, and filters for active, ready, closed and refunded requests.

## 2.8.1 (2026-11-30)

- Fix a 500 error when rendering the Watch menu for customers with access to
  multiple media servers.

## 2.8.0 (2026-11-30)

- Paywarr overview brings the admin pages together by task. Shop settings and
  product settings are grouped into collapsible sections, with Requests in
  its own product section.
- The customer overview puts pending access setup, Requests and help first.
  The default mobile menu shows one link each for the customer overview,
  Requests and Help, and groups multiple media servers under Watch.

## 2.7.2 (2026-11-30)

- The Connections tab groups settings by integration, with Sonarr and Radarr
  first and a summary of which settings are saved.

## 2.7.0 (2026-11-30)

- Products can receive requests directly through Sonarr and Radarr. Active
  subscribers use one credit per missing episode in a monitored series or
  per film. The optional refund deadline also applies to direct requests.

## 2.6.0 (2026-11-30)

- Optionally return unused movie and season credits for Paywarr requests sent
  to Seerr. Customers can see the deadline and returned credits in **My requests**.

## 2.5.0 (2026-11-30)

- Docker publishing waits for a fresh installation, an upgrade from `latest`,
  and a backup restore with the previous image.
- Admin onboarding continues after the first server. The setup guide links to
  connection checks and test invitations, and products can preview Requests
  destinations and package limits.

## 2.4.0 (2026-11-30)

- Choose which media servers accept Requests on a product, including bundles
  such as Plex and Silo on the same subscription.
- Customers can search across their eligible libraries, see the remaining
  quota for each destination, and filter **My requests** by server.

## 2.3.1 (2026-11-30)

- Customers with Requests get a dashboard shortcut and, on Silo, a short
  guide to sending a request. Upgrades refresh the customer's navigation.
- The default mobile menu lists each destination once, including the hub
  and **My stats**.
- The README and Unraid template describe the current first-server setup.

## 2.3.0 (2026-11-30)

- **Simpler product setup.** Pick the main connection once. Additional
  library fields appear when you add a server, and optional settings are
  grouped under **Advanced settings**.
- **Requests and tracking.** Customers can search in **Find titles** and
  track requests in **My requests**. TV requests require a season selection.
- **Request packages in Config Options.** Set up the option and enter a
  quota and period from the form. Paymenter still handles the package price
  and subscription upgrades.
- **Repository layout.** The Paywarr source is under
  `extensions/Servers/Paywarr`. Installation uses Paymenter's existing
  extension ID so saved servers and Paywarr Stats keep working.
  On v2.2.0 and earlier, use the Docker update or the installer directly if
  the in-app update checker still points to the previous source path.

## 2.2.0 (2026-11-30)

- **Plex sign-in in the server form.** Sign in with the Plex owner account
  under **Servers → New server → Plex**. Choose a connection that Paymenter
  can reach. Paywarr fills the address and protects the token with encryption.
  Manual setup remains available.
- **Plex share audit.** The **Find Plex** dialog opens before the first audit
  connection is saved. Plex discovery and connection checks also recognize
  servers that respond with XML.

## 2.1.1 (2026-11-30)

- **Simpler server setup.** Paywarr is the only extension offered and is
  preselected when creating a server in the Paywarr image or an installation
  where the installer can update Paymenter's application files. Choose Plex,
  Jellyfin, Emby or Silo under **Connection type**.
- **Setup verification.** The Docker smoke test now creates a Paywarr server
  through the admin form and verifies that the dashboard setup card disappears.

## 2.1.0 (2026-11-29)

- **First-server setup on the admin dashboard.** The setup card opens the
  server form and disappears after the first Paywarr server is added.
- **Safer library access.** If a selected library on the main server is
  unavailable, Paywarr stops the invitation and asks for an updated selection.
- **Safer automatic clean-up.** Paywarr resolves the configured media server
  and keeps expired invitations with conflicting ownership for review.
- **Clearer admin settings and invitation emails.** The settings tabs explain
  their purpose, the product library page identifies the main server, and
  emails avoid stating a shared expiry when Silo controls one of the links.

## 2.0.0 (2026-11-29)

- **Direct media server connections** for new installations. Add a Paywarr
  connection for each Plex, Jellyfin, Emby or Silo server. A product can
  include several connections, with its own invitation and library selection
  for each server.
- **Removed the Wizarr gateway.** Installations that still use the gateway
  need a direct connection. This release has no migration for Wizarr accounts
  or invitation records.
- **Updated the admin and setup guide** to show the direct connection options,
  credentials and invitation flows.

## 1.49.0 (2026-11-29)

- **Paywarr in the Servers menu**: the bundled image and installer show the
  Paywarr label while keeping Paymenter's saved extension ID. Choose Plex,
  Jellyfin, Emby, Silo or the legacy invitation gateway in one field. The
  address examples and credential instructions follow the selected type.
- **Test connection** under **Paywarr → Server status** shows the server
  response, how the API credentials were accepted and the available libraries.
- **Additional servers on a product**: include other direct connections with
  their own library selections and invitations. Paywarr pauses, restores and
  ends the subscription's access on each server.

## 1.48.0 (2026-11-29)

- **Simpler server setup**: choose the integration, then choose a media
  server for a direct connection. The URL examples and credential help
  follow that choice. Direct Plex setup is under **Servers**.
- **Plex share audit** appears in the Paywarr menu when an optional audit
  connection is saved.
- **Invitation ownership**: see the Paywarr customer, email, subscription
  and the media account that redeemed the code when the server reports it.
  Paywarr flags mismatched invitation IDs and codes for review and skips
  them during cleanup.

## 1.47.1 (2026-11-29)

- **Invitation checks**: recognize the saved labels in the searchable
  subscription picker, which can select more than one subscription.

## 1.47.0 (2026-11-29)

- **Create invitations in batches**: search active subscriptions by ID,
  customer email or product, then choose which subscriptions should get new
  links and whether to email them.
- **Resend invitation links**: email the current unused link to an active
  subscription's owner. Resend one invitation or a selection.
- **Invitation progress**: see when a Paywarr link was first opened, when a
  Silo account is still unclaimed and when Plex confirms acceptance. Filter by
  progress or integration and refresh the status from the invitations page.

## 1.46.0 (2026-11-29)

- **Plex without Wizarr**: set a Paymenter server to Paywarr's own and choose
  Plex. The customer opens a Paywarr link and enters their Plex email, then
  accepts the library share in Plex. Paywarr revokes the share on suspension
  or cancellation and invites the same account again after payment resumes.
  This flow was tested against a Plex stub. Existing Wizarr subscriptions
  still use their configured backend. See [Media servers](docs/media-servers.md).
- **Invitations in admin**: create, show or email a link for an active
  subscription from **Paywarr → Invitations**, including links for direct
  media servers and Silo.

## 1.45.0 (2026-11-29)

- **Jellyfin and Emby without Wizarr (Paywarr's own)**: choose "Paywarr's
  own" on a server in Paymenter, with Jellyfin's or Emby's address and API key.
  After paying, the customer makes their user **in the client area** (user
  name and password, only they can open it), with the product's libraries.
  Overdue disables it, paid enables it, ended deletes it, and "Reset password"
  lets them choose a new one there. Administrators are never touched. Wizarr
  stays a choice per server (and is still needed for Plex for now). See
  [Media servers](docs/media-servers.md).

## 1.44.1 (2026-11-29)

- **Sign in with Plex comes back by itself**: after approving on plex.tv, Plex
  sends you back to Paywarr → Plex, which takes the sign-in at once and shows
  it in the tab you started from. Before, plex.tv said "you may close the
  window" and nothing happened when the other tab had been paused.

## 1.44.0 (2026-11-29)

- **Easy to install: a public image.** `ghcr.io/lolles1911/paywarr` has
  Paymenter, Paywarr and Paywarr Stats, with no login. On Unraid: add the
  template, fill in the address, Apply, and `paywarr-admin`. docker compose
  works the same way. See [docker/README.md](docker/README.md).
- **The image keeps itself current**: a new release of Paywarr or Paywarr
  Stats gets a new image by itself, and so does a new Paymenter once the
  weekly check passed. **Paywarr → Updates** says to apply it.
- A shorter README with installing first; "How it works" moved to
  [docs/how-it-works.md](docs/how-it-works.md).

## 1.43.0 (2026-11-29)

- **Planned maintenance** (Paywarr → Service status):
  - **Reminders** before it starts (3 days, 24 hours, 3 hours, 1 hour) by mail,
    Discord message, the bell in the client area (and the phone app) and/or
    the announcements channel, each once. A countdown on top of the client
    area and a **Planned maintenance** list on `/status`.
  - **Fixed times**: maintenance at the same time every week (e.g. Sunday
    03:00 for 2 hours) makes its notice a week ahead by itself. Delete one to
    skip that week.
  - **Maintenance mode**: customers get a "We are back at 05:00" page (503)
    while it lasts. Admins can still sign in and use everything; signing in,
    `/status` and payment webhooks keep working.
  - **Outage alerts are quiet** while a maintenance is on; still down after
    it, they come as usual.
- Docker: the health check also accepts `/status`, so the container stays
  healthy in maintenance mode.

## 1.42.0 (2026-11-29)

- **Paywarr in Docker (Unraid)**: Paymenter with Paywarr and Paywarr Stats in
  one container: the web server, the queue and the scheduler inside, SQLite or
  MariaDB, an Unraid template, and `paywarr-admin` for the first admin. See
  [docker/README.md](docker/README.md), also for moving the Paymenter you have.
- **Paymenter updates, checked**: every Monday GitHub builds Paywarr on the
  newest Paymenter, starts it and clicks through Paymenter's and Paywarr's
  pages. **Paywarr → Updates** now also shows Paymenter: installed, newest,
  and "safe to update" once the check passed (or that it doesn't work yet).
  In Docker, Updates says how to update the image instead of `git pull`.
- Includes 1.41.1.

## 1.41.1 (2026-11-29)

- **Sign in with Plex finishes now**: after approving in the Plex window, the
  page kept "Waiting for Plex…". It now notices by itself, and has an
  **I have approved it** button (for a phone that paused the tab) and
  **Cancel**.

## 1.41.0 (2026-11-29)

- **Paywarr → Plex** (Operations): your Plex server directly, next to Wizarr.
  **Sign in with Plex** (like Tracearr) and **Find Plex**: your account's
  servers, tried from Paymenter, or a look on your network (e.g. 192.168.1);
  or type the address and token. **Test** shows the server, its version and
  owner.
- **Plex and your customers side by side**: every share on the server next to
  the Plex users in Wizarr and their subscriptions, problems first: a share
  whose subscription is not active, a share nobody pays for (made by hand),
  and a customer without a share. **Remove the share** right there; the
  person keeps their Plex account. Wizarr still makes the shares.
- **Safer settings page**: keys, secrets and tokens are no longer filled into
  Paywarr → Settings (they never reach the browser); leave a field empty to
  keep the stored one.

## 1.40.0 (2026-11-27)

- **New episodes of your shows**: when a new episode of a show a customer
  watched in the last 60 days arrives (Tracearr), they get a mail with the
  shows and episodes. Once a day by default (after 17:00); Paywarr → Settings
  → Reminders → **New episodes** chooses right away, weekly or off. A new
  unsubscribe kind, "News from your shows", in the mail settings and under
  Mail.
- **Posters open the title**: on the My page, a poster opens the title itself
  on Jellyfin and Silo (Plex and Emby open the server, as before).
- **Gift card on a day you choose**: "Send it to a friend" takes a date; the
  gift then goes out at 8:00 that day. The buyer sees the planned gift and can
  cancel it.
- Paywarr Stats 1.13.0: Wrapped can be saved and shared as an image (story
  and square).

## 1.39.0 (2026-11-27)

- **Silo through Tracearr:** Tracearr 3.3 watches Silo too. When your
  Tracearr has a Silo server, Paywarr takes Silo's users, plays and streams from
  Tracearr like the others', and stops asking Silo itself for them:
  - stream limits, "Streams and sharing", My devices (with Stop) and At risk
    now include Silo users;
  - Continue watching, "Because you watched", challenges and free access use
    Tracearr's Silo plays, with Silo's posters through Tracearr;
  - service status takes Silo's up/down from Tracearr.
  Without a Silo server in Tracearr, everything works as before (Silo is asked
  directly). Paywarr Stats 1.12.0 does the same for its pages.
- **The library in numbers** (Tracearr's libraries): movies, shows, episodes and
  titles in 4K as tiles on the front page (with "Show the selection to
  visitors"), on the My page, and as a line on each product's page (for its
  media server types).
- **"New device on your account"**: when a device a customer's users haven't
  used before plays something, they get "Was this you?" with a link to My
  devices (checked hourly; the first run only learns the devices of the last
  90 days). Can be switched off under Mail → Automatic mails.
- **"Popular now" shows how many watched it** this week.
- **Profiles** (Silo, Tracearr 3.3): My devices shows the profile that plays
  and the profiles per device.
- **Why a server is down**: Tracearr's reason is in the log and in the alert
  to you (Alerts: Discord webhook).

## 1.38.0 (2026-11-26)

For customers:

- **"Because you watched …"** on the My page: titles that others who watched
  the customer's latest title also watched, without what they have seen
  (Tracearr, 90 days).
- **Most wanted on Requests:** a title someone requested that isn't on the
  server yet gets "I want it too"; the most wanted are listed on top. A request
  counts as a vote, and "already requested" now counts as one instead of an
  error.
- **App on the home screen:** the client area can be added to the phone's home
  screen as an app (manifest, icon, colours). The icon is "App icon" under
  Settings → Shop, else Paymenter's favicon or logo, else the first letter.

In admin:

- **Price changes** (Customers): a new price for a plan, at once for new
  customers; those on it get "Price change" by mail and pay it from a date at
  least 30 days away. Can be cancelled before the date.
- **Most wanted** (Customers): requested titles by votes.
- **Updates** (Operations): the installed and newest versions of Paywarr and
  Paywarr Stats, what's new, and the commands; a badge in the menu when there
  is one.
- **Backup** (Operations): download Paywarr's own data as one file (without
  keys, secrets and tokens), and restore it.

## 1.37.2 (2026-11-25)

- **Fix: "403 Forbidden" on links in mails** (unsubscribe, the survey, why
  they cancelled). The links were signed with the full address, so a reverse
  proxy that passes https on as http (or another host name), or a mail program
  that adds tracking such as `?utm_source=`, made them fail. New links are
  signed over the path only; links in mails sent before are checked against
  the site's address (APP_URL) with http and https, so they work too. A link
  that really is broken shows a short page with a way to Account instead of an
  error.

## 1.37.1 (2026-11-25)

- **Message customers: one customer.** "To" now lists every customer with a
  Paywarr subscription under "One customer" (type a name or address to find
  them). Before, one customer could only be messaged from their own page.

## 1.37.0 (2026-11-25)

- **Paywarr → Settings:** everything for the whole shop now has its own page
  in admin (Paywarr: Operations), in tabs: Shop, Reminders, Loyalty, Discord,
  Connections and Alerts and clean-up. The Wizarr server in Paymenter keeps
  only the connection (Wizarr or Silo, addresses, API key); it went from 56
  fields to 4.
- Your settings are moved there by themselves at the update; nothing to type
  again. Keys, secrets and tokens are kept encrypted.
- Paywarr Stats 1.11.6 reads Paywarr's Tracearr from the new page.

## 1.36.0 (2026-11-25)

For customers:

- **My devices:** what plays now on their users (with Stop), the devices
  used in 30 days, and a new password for Jellyfin and Emby (Tracearr).
- **Coming soon:** new episodes and movies due in 30 days, from Sonarr and
  Radarr (new settings on the Wizarr server), with posters; optionally on the
  front page and for visitors too.
- **Save with yearly:** monthly customers can switch to the product's yearly
  plan from their next renewal, and see what they save; they can change their
  mind until that invoice is paid.
- **Waiting list** on sold-out products; when seats open, the next in line get
  a mail.

In admin:

- **Capacity** (Operations): seats per media server; with a maximum, the
  stock of its products follows the free seats, so a full server sells out.
- **Waiting list** and **At risk** (Customers): paying customers who don't
  watch, soonest renewal first, with "Send a reminder". Paywarr Stats 1.11.5
  sends the same mail automatically, now with new titles.
- **Discount codes** (Events): every code Paywarr made, how often it was used
  and what those subscriptions have paid since.
- **Customers, several at once:** give extra days, send a message, change
  media server.
- New automatic mails, editable under Mail: Watched nothing for a while,
  A seat is free, Extra days.

## 1.35.0 (2026-11-24)

- **New admin group Paywarr: Mail:**
  - **Automatic mails:** all of Paywarr's automatic mails in one list, with
    a preview, a test to yourself, your own subject and text (with
    {placeholders}), or switched off.
  - **Recipients:** who is on the mail list and who unsubscribed from what,
    and changing it for a customer.
  - **Sent:** Paywarr's mails per kind, and the last 300.
  - **Design:** colour, logo or name, and a line at the bottom of every mail
    (before: "Mail colour" on the Wizarr server).
  - **Message customers** moved here from Paywarr: Events.
- Paywarr's mails are marked as sent in Paymenter's Email logs (before:
  "pending").

- **Unsubscribe in every mail you can do without:** news and offers, movie
  nights and challenges, reminders, and stats and surveys each end with a link
  to unsubscribe from just that kind, in one click (no login, with a button to
  turn it back on). Mail programs' own Unsubscribe button works too
  (`List-Unsubscribe`). Mails about access and payment always go. See
  docs/admin.md → Unsubscribe.
- The weekly "New on the server" mail uses the same line (before: "Leave the
  mail list").

## 1.34.4 (2026-11-23)

- **Invite a friend with a link:** each customer has a link to share (with a
  Copy button on Invite a friend), and the mail's button is that link. The
  friend lands in the shop with a note about their discount, and in the cart
  the code is put under "Coupon" and applied by itself (before: the mail's
  button opened the front page, and the friend had to type the code).
- **Invite a friend: products the friend's discount is on** (Wizarr server):
  choose them, e.g. leave out yearly plans; empty means every subscription.
  A changed % off or product list applies to codes made before too.
- The link goes straight to the product the customer has (when the discount
  is on it), so the friend sees what their friend watches; else the shop.

## 1.34.3 (2026-11-23)

- **The top bar on one line:** each link stays on one line; several waiting
  users are one **✨ Create your user** menu (one entry per server or
  subscription) instead of a link each; **Report a problem** moved into the
  My <site name> menu.

## 1.34.2 (2026-11-22)

- **Customers from before the mail list are asked once:** a small box in the
  client area, "News and offers by mail?" with Yes please / No thanks, until
  they answer (or tick it under Account or in the cart). Not by mail: asking
  for consent by mail counts as marketing itself. Accounts made since get the
  question when they sign up, so they don't see the box.

## 1.34.1 (2026-11-22)

- **The mail list at checkout:** "Send me news and offers by mail" above the
  Checkout button in the cart, for signed-in customers not on the list yet
  (new customers tick it when they make their account). Ticking it saves it
  at once; it stays ticked when the cart changes. Paymenter's cart has no
  place for extensions, so Paywarr puts it there itself, with any theme.

## 1.34.0 (2026-11-22)

- **New: the mail list.** News and offers go by mail only to customers who
  ticked **Send me news and offers by mail**: when they make their account
  (also at checkout) or under Account → Personal details. Everyone starts off
  the list. It covers campaigns, movie nights, "New on the server", Message
  customers and "we'd love to have you back"; every such mail has a link to
  leave the list. Mails about their own subscription always go, and the bell
  and Discord are as before. Paywarr makes the field itself (a Paymenter
  custom property, where you can rename it).
- **Campaigns:**
  - start **now** by default (before: the next hour, so the banner waited);
  - **Edit** (also the code, until someone has used it) and **Start now**
    for a planned one;
  - choose **where it shows**: a banner for visitors, a banner for customers,
    mail and Discord when it starts, and the announcements channel;
  - the list shows when a planned one starts and where each shows.
- Message customers says how many were left out for not being on the list.

## 1.33.0 (2026-11-22)

- **A fuller top bar** for customers with a subscription:
  - **🟢 Open Jellyfin** (Plex, Emby, Silo), first, with a dot for how the
    servers are doing (🟠 maintenance, 🔴 down); before their user exists,
    **✨ Create your user** with their invitation instead.
  - **My <site name>** as a menu: Overview, and while they are on, Movie
    night, Challenge, Friend pass, Invite a friend, and Service status.
  - **Help** (Requests and Report a problem as before, for those who have them).
- Fixed in this version too (was going to be 1.32.1):

- **Fixed: empty posters** on /catalog, the front page and My <site name>.
  A title Tracearr has no image for (it answers with a placeholder) is left
  out from then on, and a broken image hides itself at once. The same title
  on two servers (e.g. Jellyfin and Emby) shows once, from the server that
  has its image.
- **Smaller posters on phones** on /catalog: three in a row instead of two.

## 1.32.0 (2026-11-22)

- **Posters on My <site name>:** "Continue watching" (the customer's own
  half-watched titles, with a progress bar), "New on the server" and "Popular
  now" (what most people watched this week), from Tracearr and Silo. A poster
  opens the customer's media server.
- **New: the selection for visitors** (with **Show the selection to
  visitors** on the Wizarr server): a row of posters on the front page and a
  page, /catalog, with movies and shows apart, without titles, and "See
  subscriptions". The images go through Paywarr, so Tracearr and the media
  servers are never shown to visitors.
- **An Overview tab on a Paywarr subscription:** three steps (your user, the
  app, watching) with ticks, a card per media server with the user and Open,
  and shortcuts to the apps, My <site name>, Requests and Report a problem.
- **Mails in one design:** the logo from Settings (the dark one if there is
  one) on a dark top, the button in **Mail colour** (Wizarr server, #rrggbb),
  and links to My <site name>, Help and Status at the bottom. Also the
  Discord access mails and the admin's password links, which were plain.

## 1.31.0 (2026-11-22)

- **New: My <site name>** ("My" and the site name from Settings, e.g. My Example): one page with everything
  for the customer, as cards: Open buttons, their subscriptions, the service
  status, the movie night, the challenge, the friend pass, Invite a friend,
  and shortcuts to Requests, My stats, Help, Report a problem and Discord.
  It sits under Dashboard in the menu.
- **A shorter customer menu:** Movie night, Challenge, Friend pass, Invite a
  friend and Service status moved into that page; Requests, My stats, Help
  and Report a problem stay. The dashboard is as before.
- **Admin in three groups:** Paywarr: Customers (customers, media server
  users, invitations, free access, moved to paid, streams), Paywarr: Events
  (campaigns, movie nights, challenges, messages, Invite a friend,
  satisfaction) and Paywarr: Operations (server status, service status,
  checks, libraries, help page, monthly reports, and Paywarr Stats' pages).
- **Phones:** every customer page checked on a phone; the banners keep a
  margin at the screen's edges.
- **New: Campaigns** (Paywarr → Campaigns), e.g. Black Friday: a percentage
  off for a while. New customers get a code (a Paymenter coupon, for the
  periods you choose); existing customers get it off their next renewal in
  the period, once. A banner with a countdown on every page (also for
  visitors), an announcement by mail, Discord and the announcements channel
  when it starts, and the results (new orders, renewals, what was given).
- **New: Movie nights** (Paywarr → Movie nights): plan a title at a time, for
  everyone or some products. Customers are invited by mail and Discord, a post
  with a thread is made in the announcements channel, they press "I'm coming"
  on Movie night (in the menu and on the dashboard, with a countdown and their
  Open links), and are reminded an hour before.
- **New: Challenges** (Paywarr → Challenges), e.g. "Watch 10 movies in
  December": movies, episodes or hours, counted hourly from Tracearr and Silo.
  Customers see their progress and the leaderboard (Challenge in the menu, and
  the dashboard); the start and the result are posted in Discord. Everyone who
  makes it gets the prize: a free month, credit and/or a Discord role.
- **New: Friend pass** (with **Friend pass** on the Wizarr server): paying
  customers give a friend a free week, once a month. The friend gets an
  invitation to the customer's media server; the week starts when they create
  their user, they are told the day before it ends, and then the user goes
  with a link to the shop (and a running campaign's code) unless they bought:
  then the user moves onto their new subscription.
- **Move to paid, one by one:** besides the filter, choose who yourself:
  **Move to paid** on each row, tick several in the list (also after
  searching or filtering it) and move them together, or pick names under
  **Only these users** in the dialog.
- **The dialog shows who will be moved**, by name, before you press Move.
- **Welcome discount:** a percentage off the first invoice (later ones are the
  full price); the default is under Rules.
- **Reminder before the deadline:** those who haven't paid get "Your access
  stops soon" by mail (and Discord) 2 days before (set under Rules; 0: none).
- **New page: Paywarr → Moved to paid** (once someone is moved): who was
  moved, their invoice and deadline, Paid / Waiting / Not paid, how many paid,
  Export CSV, and **Back to free** for a move made by mistake (cancels the
  invoice, gives back the old free product and renewal, opens a suspended one
  again).
- **Fixed:** "Give free access" offered trial products when no product had
  "Free access"; a subscription given there did not show as free.

## 1.30.0 (2026-11-22)

- **New: Move to paid** on Paywarr → Free access. Choose who with a filter
  (free subscriptions and/or users without a subscription, their status,
  what they are on now), the paid product (or "the same media server", found
  by itself) and the days to pay in. Each gets the paid subscription and an
  invoice, keeps their user and history, and is told by mail (and Discord).
  Unpaid by the deadline, Paymenter suspends it as any unpaid invoice. A user
  without a subscription is put on one when their mail address has an
  account; otherwise they get a mail with the shop, show as "Offered paid",
  and lose the access at the deadline unless they have a subscription by then.
- The default product and days for it are set under Rules.

## 1.29.1 (2026-11-21)

- **Customer menus only for subscribers:** Help, Service status and the
  status bar now show only to customers with a Paywarr subscription (active
  or suspended), like Requests, Invite a friend and Report a problem. The
  menus appear and disappear right after an order or a cancellation.
- **The top bar opens every media server** the customer has: "Open Plex",
  "Open Jellyfin", "Open Emby" and "Open Silo", each once, after what they
  ordered (before: only the first, and "Watch" for one server).
- **Fixed:** "Give free access" on Paywarr → Free access failed with "Error
  while loading page" once a customer was chosen.
- **Fixed:** Paywarr → Help page showed no form, only the buttons.

## 1.29.0 (2026-11-21)

- **New: Help** for customers: guides per device for their media servers,
  frequently asked questions, a search, and "Didn't help?". Edit the texts
  under Paywarr → Help page.
- **New: Getting started** on the dashboard for new customers, ticking itself
  off: create your user, watch, Discord, a request, the app.
- **New: Change media server** on the subscription: free to a choice of the
  same price, once a month (dearer: Paymenter's Upgrade); the old user stays
  until the new one is made.
- **New: unpaid order reminders** (hours, and optionally a second).
- **New: uptime** per media server, per day, on Service status and /status.
- **New: Paywarr → Satisfaction**: a one-click "would you recommend us?" mail
  after a month and every half year, and "why do you stop?" when cancelling;
  NPS, answers and reasons.
- **New: Paywarr → Invite a friend**: who brings the most.
- **New: Export CSV** on Customers, Monthly reports, Satisfaction and Invite a
  friend.

## 1.28.0 (2026-11-21)

- **New: Paywarr → Free access.** Free subscriptions (a price of 0, or a product
  with the new "Free access") and users without a subscription, with when they
  last watched. Who watched nothing for a number of days is warned, and some
  days later their access goes: Plex's share removed; Jellyfin, Emby and Silo
  switched off, then deleted; a free subscription cancelled. Watching resets
  it. The rules are set on the page; new users get a grace period; "Exempt"
  (the same list as the clean-up's "Keep"); a log; and "Give free access" to a
  customer from admin.

## 1.27.0 (2026-11-21)

- **New: extra users** (e.g. family): a configurable option `extra_users` and
  "Extra users: at most" on the product. Each gets their own invitation on
  every media server of the subscription and follows it; buying fewer removes
  the last ones. "Max streams at once" per user, or shared.
- **New: service status.** A media server that goes down gets a notice by
  itself (a bar on top of the client area for the customers on it, the public
  page /status, a post in the Discord channel), ended when it is back. Your
  own notices (e.g. planned maintenance) under Paywarr → Service status,
  optionally mailed.
- **New: Paywarr → Message customers.** To all active customers, a server, a
  product, a status, or one customer from their card; by mail, Discord, the
  bell and/or the announcements channel.
- **New: anniversaries.** Every so many months as a paying customer: a
  thank-you with free days, a discount code, or only the thank-you.
- **New: Paywarr → Monthly reports**, made on the 1st and kept two years:
  money, subscriptions, trials, keeping customers, watching, streams.
- **New: clean-up.** Users on the media servers without a subscription are
  switched off after a number of days and deleted later (both settings);
  "Keep" on Media server users, and a log of what was done. Expired
  invitations that belong to nobody are removed.

## 1.26.0 (2026-11-21)

- **New: customers pause themselves** ("Pause subscription", instead of
  cancelling): access off, the renewal date moved as many days, resume at any
  time. Times a year and the longest pause are settings on the Wizarr server.
- **New: a come-back code**, by mail and Discord, some days after a
  subscription was cancelled (days, discount and how long it's valid are
  settings). Once a year per customer.
- **New: invite a friend.** Every paying customer gets their own code ("Invite
  a friend" in the menu). The friend gets a discount on their first month;
  once they have paid, the customer gets free months added.
- **New: Tracearr in Paywarr** (URL and key on the Wizarr server; Paywarr Stats
  uses them too):
  - **Max streams at once** on a product, checked every minute: the newest over
    the limit is stopped (or only warned about), and the customer is told.
  - **Paywarr → Streams and sharing**: the stops, and Tracearr's own rule
    breaks (e.g. one account in two places), each with its customer, also on
    the customer card.
- **New: Discord commands** for customers: /status, /newlink, /stats and
  /password (in Danish /nytlink and /kodeord). Needs the application's public
  key and the Interactions Endpoint URL (see Discord in the docs).
- **New: "New on the server"** every week: the movies and shows added, posted
  in a Discord channel and, if you want, mailed to customers (with a link to
  stop them).

## 1.25.1 (2026-11-20)

- **Fixed:** Silo customers could be sent to your Jellyfin. Paywarr kept one
  list of media server addresses for Wizarr and Silo together, and their
  server IDs overlap (Silo's is always 1), so the welcome mail's "Watch in the
  browser" and the "Open the media library" button could show Jellyfin's
  address. Each Wizarr and Silo now has its own list.
- **Fixed:** a "media server" option left on a product with one media server
  (always so on Silo) stopped the order with "matches none of the servers".
  The choice is now left alone there.
- **New in Checks:** a product that asks for a media server it doesn't need,
  and a product whose media server choice names a server it doesn't have.
- Right after payment the subscription says "Your access is being prepared"
  instead of "Your invitation link has expired"; if the link never comes,
  "Your access is not ready yet" with "Get a new invitation link".

## 1.25.0 (2026-11-20)

- **New: Paywarr's own welcome mail** (Wizarr server: "Send Paywarr's welcome
  mail"). The link(s) to create the user, three steps to get going, where to
  get the apps for Jellyfin, Emby, Plex or Silo, your Discord and your own
  words. A new link for an existing subscription is mailed the same way, as
  "Your new link". Switch off Paymenter's "Service activated" mail when you
  use it, or customers get two.
- **New: gift cards.** Set "Gift card: months" on a product. The buyer gets a
  one-time code worth what they paid, and can send it to a friend with a
  greeting from their subscription. The code works once within a year, and is
  an ordinary Paymenter coupon.
- **New: reminders**, by mail and a private message from the Discord bot, each
  sent once and switched on per Wizarr server: the trial ends in two days, the
  user isn't made two days after the link was sent, and the subscription
  renews in three days with the invoice unpaid.
- **New: a watch on Paymenter's queue.** When it stands still for more than a
  quarter of an hour (so no mails go out), Checks and the dashboard say so.
- **Fixed in Checks:** a gift card product was flagged as having no media
  server, and Discord with only the invite link was called half set up.
- The code is split into one file per topic, and the README is short; the
  rest is in `docs/`, one page per topic.

## 1.24.1 (2026-11-20)

- **New: Re-invite missing users** (Paywarr → Customers: on top for everyone,
  per customer under Access, and for the ones ticked). After a new media
  server, or users deleted there, every active subscription whose user no
  longer exists gets a new invitation, mailed to the customer. Users that
  exist are left alone. A media server that is gone from Wizarr is dropped and
  the product's media server takes its place; if the product still points to
  the old one, nothing is changed and you're told to choose the new one first.
- **Fixed:** "Sync now" took a known user that Wizarr no longer has for a link
  used without a user (as after a failed Plex share), and marked the customer
  as a problem. It now says the user is gone, changes nothing, and clears that
  wrong mark.
- A user Wizarr re-imported with a new ID is found again by its name on the
  same server (when exactly one has that name).

## 1.24.0 (2026-11-20)

- **New: a Paywarr group in admin.** Six pages:
  - **Customers:** every subscription with its user or invitation, trial,
    Discord name and a note; search by Discord name too; a Problems filter;
    and per subscription: new invitation, allow a new link, sync, password
    reset link, change media server (e.g. Jellyfin to Plex), libraries for
    this customer, link an existing user, reset user (optionally deleting it
    on the media server), pause and resume, and everything about trials (set
    the dates, extend, start over, end now, may try again, give trial days).
    Bulk actions, and a customer card with what was done, by whom and when.
  - **Server status**, **Media server users** (link, disable, delete the ones
    without a subscription), **Invitations** (with a clean-up), **Libraries per
    product** and **Checks** (what might be wrong in the setup).
  - Badges in the menu and a line on the dashboard when something needs a look.
- **New: "Problems? Get a new link"** on the customer's subscription, by an
  unused link and by a link that was used without a user being made (e.g. a
  Plex share that failed), at most once an hour.
- **Fixed:** a link used without a user being made showed "Active" and the box
  kept offering the spent link. Both now say "Your user was not created" and
  lead to a new link.
- **Pause:** keeps the paid time, sends no invoice meanwhile, and resumes by
  itself on the chosen date.
- Trial days given in admin count as a trial everywhere (checkout, the hourly
  run, Paywarr Stats 1.7.1).

## 1.23.0 (2026-11-16)

- **For Paywarr Stats 1.7:** the Stats overview can show how many requests
  each customer has used, and who has used their limit up. Paywarr reads only
  the quota for it, without searches or discovery rows.

## 1.22.1 (2026-11-16)

- **Changed: one trial per server.** A customer can try each of your servers
  once, e.g. both Silo and Jellyfin (also with both in the cart at once), but
  not the same one twice. Having paid on one server no longer rules out a
  trial on another.
- Buying after a trial only takes over the trial's user on the same server.

## 1.22.0 (2026-11-16)

- **New: customers who leave the Discord are suspended**, after a warning.
  Turn on **Suspend customers who leave the Discord** on the Wizarr server.
  For products with **Require Discord membership**, a customer who leaves is
  warned and has **Hours to rejoin before the suspension** (default 24) to
  join again. Otherwise the subscription is suspended, and it opens by itself
  when they rejoin. Customers who never connected Discord are left alone.

## 1.21.0 (2026-11-15)

- **New: links in the top bar.** Signed-in customers get **Requests**,
  **Report a problem** and **Open Silo** (or Open Jellyfin …) next to Home
  and Shop, and in the menu on a phone. "Open" leads where the "Open" button on
  their subscription does, once they have created their user.
- **Report a problem is for every customer** with an active subscription, not
  only those with requests. On a Wizarr server it needs a Seerr to search the
  library. The Requests tab stays for customers with requests.

## 1.20.3 (2026-11-15)

- **Fixed:** the posters on "Report a problem" were cut to a thin strip with
  themes that don't include the Tailwind classes the page used. The page now
  brings its own styles, like the Requests tab.
- **Report a problem** has a new look: two steps at the top, full posters
  (three across on a phone), the chosen title with its poster, and the
  problems as large choices with a short explanation instead of a list.

## 1.20.2 (2026-11-15)

- **Fixed:** on Silo, requesting from the Requests tab failed ("your limit is
  used"), as Silo never lets an API key act as another account. On Silo the
  button is now **Request in Silo**: it opens the title in Silo, where the
  customer is signed in and requests it with their own account. Search,
  Discover, the limit and "My requests" stay in Paymenter. Seerr is unchanged.
- Silo's requests must be switched on in Silo (*Settings → Requests → Allow
  requests*); the README says so now.

## 1.20.1 (2026-11-15)

- **Fixed:** a customer who signed up with Discord using a single name (no
  last name) couldn't open their Account page in Paymenter. New sign-ups get
  an empty last name instead of none. Customers who already signed up are
  fixed with:
  `cd /opt/paymenter && sudo -u www-data XDG_CONFIG_HOME=/tmp php artisan tinker --execute='App\Models\User::whereNull("last_name")->update(["last_name" => ""]);'`

## 1.20.0 (2026-11-15)

- **New: the Requests tab.** Customers with requests can search, discover and
  request movies and shows inside Paymenter, choose a show's seasons, see what
  is left of their limit and follow their own requests. With Seerr everything
  happens as the customer; on Silo the request is placed as the customer's
  own account. A server setting chooses who may request: customers who bought
  requests, or every active customer.
- **New: extra requests.** A top-up product ("Extra requests" per unit, with
  quantity) adds requests to the customer's package for the package's period,
  e.g. 30 days. The Requests tab offers "Buy more requests" when the limit is
  used. Refunded top-ups come off again.

## 1.19.0 (2026-11-15)

- **New: Report a problem.** Customers with requests can report a movie or
  show with a fault (picture, sound, subtitles, wrong or missing episode,
  something else) from a new page in the client area. They search their own
  library (Silo's catalog, or with Seerr what is on the media server), choose
  the title, and it becomes a support ticket in Paymenter on their
  subscription, naming the exact title for staff. The department is a server
  setting.

## 1.18.1 (2026-11-15)

- The configurable option that sells requests is now called **`requests`**
  (environment variable), as it is not only Seerr: on a Silo server it is
  Silo's own requests. An option set up as `seerr` keeps working; if a
  subscription has both, `requests` counts. The product setting is now called
  **Requests included** (same setting, nothing to redo).

## 1.18.0 (2026-11-15)

- **New: requests on Silo.** On a Silo server, the `seerr` option and its
  request packages now control Silo's own requests instead of Seerr: switched
  on per account with the package's limit (e.g. 10 every 30 days, unlimited,
  or Silo's default), off without the option and while suspended. Changing
  package changes the limit at once, and the client area shows it.
- **Fixed:** with both a Wizarr and a Silo server in Paymenter, the hourly run
  handled every subscription with the first server's settings, so trials and
  requests of Silo customers could go to the wrong place. Each subscription
  now uses its own server's settings.

## 1.17.0 (2026-11-14)

- **New: Silo, directly, without Wizarr.** A server in Paymenter can connect
  to Silo instead of Wizarr ("Connects to"). Payment makes a one-time link
  invitation for an ordinary account with the product's libraries; overdue
  disables the account and payment enables it again; cancellation deletes it;
  "Reset password" uses Silo's own reset link. Administrators are never
  touched. Silo's API key needs full access. See "Silo, without Wizarr" in the
  README.

## 1.16.2 (2026-11-14)

- **Fixed:** an "Open" button never appeared when the media server's External
  URL was added in Wizarr after the customer's first visit. Addresses are now
  read from Wizarr again (at most every 10 minutes), and one without
  `https://` gets it.

## 1.16.1 (2026-11-14)

- Paywarr Stats moved to its own project:
  [Paywarr-stats](https://github.com/Lolles1911/Paywarr-stats).

## 1.14.0 (2026-11-14)

- **Up to three Seerr**, one per media server, Plex included.
- Requests can only be bought with a media server the Seerr is connected to.

## 1.12.1 (2026-11-14)

- Each media server gets its own "Open" button in the client area.

## 1.12.0 (2026-11-14)

- **Seerr request packages:** a request limit per customer, sold as an option.

## 1.11.0 (2026-11-14)

- **Jellyfin, Emby or both:** the customer can choose, and each server gets
  its own invitation.

## 1.10.0 (2026-11-14)

- A full refund of an invoice suspends the access it paid for.
- Alerts on Discord when something needs you, and an hourly heartbeat.
- A backup script for Paymenter, an email guide, tests on GitHub and releases.
