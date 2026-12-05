# For theme authors and developers

## For theme authors

The extension works with Paymenter's default theme. A custom theme can use
two extra things:

- **Sign-up with Discord on the register page.** Paymenter only has a hook on
  the login page. Add this to your theme's `views/auth/register.blade.php`
  (a copy of the default theme's), where the button should go:

  ```blade
  {!! hook('auth.register') !!}
  ```

- **Hide the subscriptions while the shop is closed.** When "Only Discord
  members can see the shop" is on, `wizarr.shopLocked` says whether the
  current visitor is kept out:

  ```blade
  @php($shopLocked = app()->bound('wizarr.shopLocked') && app('wizarr.shopLocked'))
  @if ($shopLocked)
      <a href="{{ route('extensions.wizarr.discord') }}">Log in / connect Discord to see the subscriptions</a>
  @else
      {{-- the product list --}}
  @endif
  ```

- **Price cards.** `wizarr.storefront` gives, per product ID, what a
  subscription includes: `types` (plex, jellyfin, emby, silo), `streams`,
  `trial_days`, `requests`, `extra_users` and `popular`. It comes from the
  products' settings and the database only, kept 10 minutes.
  `wizarr.watchLinks` gives a signed-in customer's Open buttons (`label`,
  `url`). The Paywarr theme's `home.blade.php` uses both.

  The binding only exists while the gate is on, hence the `bound()` check.

- **Where "See subscriptions" lands.** The trial buttons link to the home page
  at `#subscriptions`. Give your product list `id="subscriptions"` and the
  page scrolls straight to it; without it, the visitor just lands on the home
  page.

## Security choices in the code

- **One-time invitations.** Paywarr reuses an existing link when provisioning
  runs twice. Renewal applies to unused links.
- **Account ownership.** Paywarr tracks redemption and the account identifiers
  it recorded for each service.
- **Suspension and cancellation.** Failed media-server operations are retried
  by the scheduled cleanup.

- **Links in mails** (unsubscribe, survey, why they cancelled) are signed over
  their path only and checked by `SignedLink.php`, which also accepts links
  signed with the full site address (APP_URL, http or https) and ignores
  tracking parameters, because a reverse proxy or a mail program can change
  those parts of the address.

## Limitations

- **If a suspension fails,** the safety net fixes it within an hour once the media server
  answers again. Until then the user still has access.
- **Refunds made directly at PayPal or Stripe, and chargebacks,** are not seen;
  suspend those yourself (see *Refunds*).
- **The customer needs an account in Paymenter** to buy, created either with
  email and password, or with one click through "Log in with Discord".
- **Up to four media servers** per subscription get their own buttons in the
  client area.

## Tests

```bash
tests/run.sh           # requires php 8.3+, python3, curl
tests/run.sh discord   # only the topic files whose name contains "discord"
```

Static analysis (PHPStan with Larastan, `phpstan.neon`) runs inside the
Paymenter image, so Paymenter's classes are known:

```bash
docker run --rm -v "$PWD:/src" --entrypoint sh ghcr.io/paymenter/paymenter:v1.5.9 /src/tools/phpstan.sh
```

Findings from before it was added are in `phpstan-baseline.neon`; a new one
fails the pull request. Fix it rather than adding it to the baseline.

The tests are one file per topic in `tests/cases/` (subscriptions, media
servers, requests, Discord, customer pages, admin). `tests/bootstrap.php` loads
the stand-ins and the extension and defines the test kit; `tests/support.php`
holds helpers several topics use. Each test starts from a clean state, so a
new test goes in the file of its topic.

The PHP scenario suite covers provisioning, invitation redemption,
password resets, subscription changes, and failed-job recovery. It uses a
test-only invitation stub and exercises the direct adapters with mocked media
server responses, including Plex, Jellyfin, Emby and Silo.

`php tests/seasons/run.php` checks Paywarr Seasons: the automatic effect
through the year (Easter included), its settings, and the Christmas calendar's
plan, doors and discounts.

Paywarr Stats has its own tests in `tests/stats/`:

```bash
tests/stats/run.sh                # the scenarios against a Tracearr and Silo stub (tracearr_stub.py, stub_tautulli.py)
tests/stats/integration/run.sh    # in a real Paymenter: routes, signing in, who may open what (Docker, Node, Playwright)
```

The scenarios run the extension against `tests/stats/tracearr_stub.py`,
written from Tracearr's source (public API v2 and the image proxy) and Silo's
API contract, with small stand-ins for Paymenter and Laravel in
`tests/stats/shims.php`. The integration test starts Paywarr's public image
with this checkout's Paywarr Stats mounted over the one it ships, and checks
anonymous visitors, a customer, staff with one of the two permissions, staff
with both and the admin, by direct URL and after the role lost the permission.

`tests/banner/run.sh` runs the box's script in a real browser (Chromium):
"being prepared" → "ready" without reloading, disappears when the user is
created, can be closed, and keeps going after failed lookups. Requires Node and
Playwright.

The tests are in the repository, not in the downloads on the Releases page;
clone the repository to run them. GitHub runs both on every push and pull request
([Actions](https://github.com/Lolles1911/paywarr/actions)). A release gets a
tag such as `v1.10.0`, pushed or made with **Draft a new release** on GitHub:
the tag must match the version in `extensions/Servers/Paywarr/Paywarr.php`,
and the tests must pass.

Booting (routes, menu item, checkout check and the hourly run) is tested
against small stand-ins whose methods are copied from Laravel 13.40, the
version Paymenter v1.5.9 uses. If the code calls a method that doesn't exist
there, the test fails. Not covered: what the Discord page looks like, and the
Discord login itself.

After installation you can check that everything is registered:

```bash
su -s /bin/bash www-data -c "php artisan route:list --path=wizarr"   # five routes
su -s /bin/bash www-data -c "php artisan schedule:list"              # a line with wizarr-retry-pending
```

The scenario suite uses Paymenter stand-ins in `tests/shims.php`. For a live
check, follow [Try it](setup.md) on a test Paymenter and media server.

## Files

| File | Contents |
|---|---|
| `extensions/Servers/Paywarr/Paywarr.php` | The extension: settings, boot, Paymenter's hooks, small helpers |
| `extensions/Servers/Paywarr/Concerns/` | The rest, one file per topic: client area, trials, gift cards, Seerr, requests, reports, Discord, grants, admin, mails, reminders, pausing and codes (Loyalty), stream limits (Streams), Discord commands, "New on the server", messages (Broadcast), service status, anniversaries, monthly reports, clean-up, free access, moving free users to paid (MoveToPaid), campaigns, movie nights (WatchParty), challenges, friend passes (FriendPass), the customer's dashboard (Dashboard), what the theme's front page shows per product (Storefront), the menu and the Overview tab (Hub), posters and the selection for visitors (Posters), the mail list (MailList), automatic mails and the design (MailCenter), seats and the waiting list (Capacity), My devices (Devices), Coming soon from Sonarr and Radarr (ComingSoon, with ArrClient.php), Save with yearly (Yearly), customers at risk (AtRisk), shop-wide settings (Settings), votes on requests (Wishes), the home-screen app (HomeScreen), price changes (PriceChanges), update checks (Updates), backups (Backup), help and getting started, changing media server, unpaid orders, satisfaction, and a small lasting store (Store) |
| `extensions/Servers/Paywarr/Jobs/QueueHeartbeat.php` | The hourly test job that shows the queue moves |
| `extensions/Servers/Paywarr/MediaAccessClient.php` | Access operations shared by the direct media adapters |
| `extensions/Servers/Paywarr/WizarrException.php` | Error type |
| `extensions/Servers/Paywarr/DiscordClient.php` | Membership and role calls to Discord's API |
| `extensions/Servers/Paywarr/DiscordException.php` | Error type |
| `extensions/Servers/Paywarr/ShopGate.php` | The gatekeeper in front of the shop |
| `extensions/Servers/Paywarr/MaintenanceGate.php` | Maintenance mode: the "We are back at …" page (only on the web group while a notice with it is planned or on) |
| `extensions/Servers/Paywarr/Security/` | Sign-in and session fixes for Paymenter (2.11.1): safer `ResolveUserSession`, `Logout` and `ImpersonateMiddleware`, one account per email address, `php artisan paywarr:emails`; see [Sign-in and session security](sign-in-security.md) |
| `tools/paymenter-auth-security.sh` | Adds the fixes' service provider to Paymenter's `bootstrap/providers.php` (Docker image and `install.sh`) |
| `docker/auth-test.sh`, `docker/auth-test.cjs` | Sign-in and session tests against an image, on SQLite or MariaDB |
| `extensions/Servers/Paywarr/SiloClient.php` | The calls to Silo |
| `extensions/Servers/Paywarr/SeerrClient.php` | The calls to Seerr (import, permissions, deletion) |
| `extensions/Servers/Paywarr/PlaySource.php` | What Paywarr asks of the watch data (Tracearr or Tautulli), in Tracearr's field names |
| `extensions/Servers/Paywarr/TracearrClient.php` | The calls to Tracearr (streams, stopping one, rule breaks, recently added) |
| `extensions/Servers/Paywarr/TautulliClient.php` | The same from Tautulli (Plex), translated to Tracearr's fields; `tests/stub_tautulli.py` stands in for it |
| `extensions/Servers/Paywarr/SeerrException.php` | Error type |
| `extensions/Servers/Paywarr/Admin/Pages/` | The Paywarr pages in Paymenter's admin |
| `extensions/Servers/Paywarr/Admin/PaywarrInventory.php` | Media server data for the admin pages, cached for a minute |
| `tools/discord-check.php` | Checks the Discord setup step by step |
| `tools/seerr-check.php` | Checks the Seerr add-on for one customer |
| `tools/backup-paymenter.sh` | Backs up Paymenter's database, `.env` and uploads |
| `extensions/Servers/Paywarr/routes.php` | The pages under `/paywarr/discord` and the status lookup `/paywarr/status` |
| `extensions/Servers/Paywarr/resources/views/discord.blade.php` | The customer's Discord page |
| `extensions/Servers/Paywarr/resources/views/report.blade.php` | The customer's "Report a problem" page |
| `extensions/Servers/Paywarr/lang/da.json` | Danish translation of everything customers see |
| `extensions/Others/PaywarrStats/PaywarrStats.php` | The extension: settings, menu item, page, posters |
| `extensions/Others/PaywarrStats/PlaySource.php` | What Paywarr Stats asks of the watch data, in Tracearr's field names |
| `extensions/Others/PaywarrStats/TracearrClient.php` | The calls to Tracearr |
| `extensions/Others/PaywarrStats/TautulliClient.php` | The same from Tautulli (Plex, Paywarr's choice); `tests/stats/stub_tautulli.py` stands in for it |
| `extensions/Others/PaywarrStats/SiloClient.php` | The calls to Silo |
| `extensions/Others/PaywarrStats/AdminOverview.php` | The staff overview: gathers Silo and Tracearr, linked to customers |
| `extensions/Others/PaywarrStats/BusinessOverview.php` | The staff overview's business part, from Paymenter's subscriptions and invoices |
| `extensions/Others/PaywarrStats/TitleKey.php` | Which show or movie a play is: by ID, else name and year |
| `extensions/Others/PaywarrStats/PeopleStats.php` | The admin pages' numbers: per customer, per server, trends |
| `extensions/Others/PaywarrStats/Concerns/People.php` | Gathers 60 days of plays from Tracearr and Silo and Paymenter's side of each customer |
| `extensions/Others/PaywarrStats/Concerns/Wrapped.php` | The year in review: the section in My stats, the mails, the server's year |
| `extensions/Others/PaywarrStats/Concerns/History.php` | "See all": the customer's plays with search, filters and pages (`/stats/history`) |
| `extensions/Others/PaywarrStats/Concerns/Playback.php` | "Check my playback": the customer's own streams now, with advice (`/stats/playback`) |
| `extensions/Others/PaywarrStats/PlaybackCheck.php` | Which streams are the customer's, and the advice for each (pure logic) |
| `extensions/Others/PaywarrStats/Concerns/AccountCheck.php` | Checks My stats for one customer, step by step ("Check account" and `tools/stats-check.php`) |
| `extensions/Others/PaywarrStats/Admin/Pages/` | The admin pages: Viewing per customer, Viewing per server, Rankings and trends |
| `extensions/Others/PaywarrStats/Admin/StatsPage.php` | What the admin pages share: both menu groups, Refresh, bars and lists |
| `extensions/Others/PaywarrStats/routes.php` | `/stats`, `/stats/history`, `/stats/admin` and their posters |
| `extensions/Others/PaywarrStats/lang/da.json` | Danish |
| `tools/stats-check.php` | Paywarr Stats' account check on the server's command line |
| `extensions/Others/PaywarrSeasons/` | Paywarr Seasons: settings and footer hook (`PaywarrSeasons.php`), the effects (`seasons.js`), the Christmas calendar's rules (`Calendar.php`), its pages and gifts (`ChristmasCalendar.php`) and admin page (`Admin/Pages/`) |
| `themes/paywarr/`, `public/paywarr/` | Paywarr Theme (`css/app.css`, and `css/v2.css` for the V2 pages) and its prebuilt files; see [Paywarr Theme](theme.md) |
| `public/paywarr-admin/`, `admin-theme/`, `tools/paywarr-admin-theme.sh` | Paywarr Admin Theme: its files and vendored libraries, the Paymenter files it replaces (with the v1.5.9 checksums they must match), and the script that installs them; see [Paywarr Admin Theme](theme.md#paywarr-admin-theme) |
| `extensions/Servers/Paywarr/Admin/AdminTheme.php` | The admin theme's tags in the admin's `<head>`, versioned by content |
| `install.sh` | Copies the extensions and the themes into Paymenter and reloads them |
| `docker/` | The image (Dockerfile, start script, `paywarr-admin`), the Unraid template `paywarr.xml`, and a smoke test that starts it and clicks through the pages |
| `paymenter-compat.json` | The Paymenter versions Paywarr was checked with (Paywarr → Updates and the image read it) |
| `tests/seasons/` | Paywarr Seasons' tests, with their own stand-ins |
| `tests/stats/` | Paywarr Stats' tests: the Tracearr, Tautulli and Silo stubs, stand-ins, scenarios, and the test in a real Paymenter (`integration/`) |
| `tests/` | The test media server (`stub_server.py`, with Jellyfin and Silo), stand-ins and the cases per topic |
| `.github/workflows/` | Tests on every push, releases from tags, the image (`docker.yml`) and the weekly Paymenter check |
| `assets/` | Logo, banner and the picture GitHub shows when the project is shared |

[← Paywarr](../README.md)
