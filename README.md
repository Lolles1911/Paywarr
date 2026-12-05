<p align="center"><img src="assets/banner.png" alt="Paywarr" width="760"></p>

# Paywarr

[![Tests](https://github.com/Lolles1911/paywarr/actions/workflows/tests.yml/badge.svg)](https://github.com/Lolles1911/paywarr/actions/workflows/tests.yml)

**Subscriptions for your media server.** Paywarr is an extension for
[Paymenter](https://paymenter.org): a customer pays, and gets an invitation to
your Jellyfin, Emby, Plex or Silo server. Paywarr connects to each server
directly. It pauses access when payment is overdue and removes it when the
subscription ends.

<p align="center"><img src="screenshots/front-page.jpg" alt="The shop's front page with the Paywarr Theme" width="880"></p>

**How it works, in short:**

1. The customer picks a subscription on your shop and pays.
2. Paywarr makes an invitation to your media server and sends it by mail.
3. The customer creates their user and presses **Open Jellyfin** (or Plex,
   Emby, Silo) on their dashboard.
4. If a payment is late, access pauses; when the subscription ends, access is
   removed. You don't have to do anything.

> Made for sharing the costs of a server with family and friends, a club, or
> content you have the rights to share. Paywarr only automates who has access;
> what you offer, and to whom, is your responsibility. Check your media
> server's terms too: Plex, for example, does not allow charging for access.

## Install

You need a Jellyfin, Emby, Plex or Silo server and a reverse proxy with HTTPS
for the shop’s address.

### Unraid

1. Open the **Terminal** and add the template:

   ```bash
   curl -fsSL https://raw.githubusercontent.com/Lolles1911/paywarr/main/docker/paywarr.xml \
     -o /boot/config/plugins/dockerMan/templates-user/my-Paywarr.xml
   ```

2. **Docker → Add Container → Template: Paywarr.** Set **Address (APP_URL)**
   to your public HTTPS address, such as `https://shop.example.com`. Point
   the reverse proxy at the mapped **Web port** (default **8095**). Leave
   **MariaDB host** empty to use SQLite, then select **Apply**.
3. After the container starts, open its **Console**, run `paywarr-admin`
   and choose the **Admin** role.

Sign in and use **Add a media server** on the admin dashboard. Paywarr is
already selected. Choose Plex, Jellyfin, Emby or Silo under **Connection
type**. For Plex, **Sign in with Plex** can find your server and fill in the
connection details. Then create a product. See the
[setup guide](docs/setup.md#set-up-in-paymenter).

### Other ways

- **docker compose**: the image is `ghcr.io/lolles1911/paywarr` (Paymenter,
  Paywarr, Paywarr Stats, Paywarr Seasons, Paywarr Theme and Paywarr Admin Theme, SQLite built in) → [docker/README.md](docker/README.md)
- **A Paymenter you already run**: `git clone https://github.com/Lolles1911/paywarr.git /opt/paywarr`
  and `bash /opt/paywarr/install.sh /opt/paymenter` → [Setting up Paywarr](docs/setup.md)

## What it looks like

| The subscriptions as price cards | The customer's dashboard |
|---|---|
| [![Price cards](screenshots/price-cards.jpg)](screenshots/price-cards.jpg) | [![The customer's dashboard](screenshots/dashboard.jpg)](screenshots/dashboard.jpg) |
| **The admin's Control Center** | **Paywarr's customers in the admin** |
| [![Control Center](screenshots/admin.jpg)](screenshots/admin.jpg) | [![Paywarr customers](screenshots/admin-customers.jpg)](screenshots/admin-customers.jpg) |

The pictures are a demo shop with made-up customers.

## What you get

- **Access that follows the subscription**: an invitation per media server,
  paused when unpaid, removed when it ends, retried when the server is away.
- **A front page that sells**: price cards with what each subscription
  includes (media servers, screens, requests, trial, Most popular), apps per
  device and short answers.
- **For customers**: one dashboard with **Open** buttons for their media
  servers, "Your access is ready", a welcome mail, reminders, a new link or
  password themselves, pausing instead of cancelling, extra users, Help per
  device, Requests and "Report a problem".
- **Trials, gift cards, refunds**, and codes to invite a friend.
- **Discord**: members only, roles that follow the subscription, sign in with
  Discord, commands.
- **Requests** through Seerr, Silo or directly through Sonarr/Radarr, with separate views for finding titles
  and tracking requests. Set up paid packages and quotas in **Config Options**.
- **Status**: a notice when a server is down, planned maintenance with
  reminders and a "We are back at …" page.
- **Admin pages**: customers, users, invitations, messages, monthly reports,
  checks and updates. With Tracearr (or Tautulli for Plex),
  a limit on streams at once.
- **[Paywarr Stats](docs/stats.md)**: My stats
  for customers, and an overview for you (in the Docker image already).
- **[Paywarr Seasons](docs/seasons.md)**: snow, leaves, hearts and fireworks
  through the year, and a [Christmas calendar](docs/christmas-calendar.md)
  for subscribers.
- **[Paywarr Theme and Paywarr Admin Theme](docs/theme.md)**: a dark
  graphite-and-blue shop and client area, and a Control Center for the admin
  with widgets and charts you can arrange.

## Documentation

| | |
|---|---|
| [Setting up Paywarr](docs/setup.md) | From installing to the first customer, and troubleshooting |
| [How it works](docs/how-it-works.md) | What happens when a customer pays, is late, cancels |
| [Docker and Unraid](docker/README.md) | The image, docker compose, updating, moving an existing Paymenter |
| [Running it for real](docs/running.md) | Backups, alerts, mail that arrives, the safety net |
| [What customers see](docs/customers.md) | The access box, mails, reminders, status, languages |
| [Admin](docs/admin.md) | The Paywarr pages in Paymenter's admin |
| [Discord](docs/discord.md) | Members only, roles, sign in with Discord, commands |
| [Trials, gift cards and refunds](docs/subscriptions.md) | Trials, gift cards, refunds, deleting a customer |
| [Requests, reports and statistics](docs/requests.md) | Seerr, Silo or Sonarr/Radarr, request packages, "Report a problem", Paywarr Stats |
| [Paywarr Stats](docs/stats.md) | My stats for customers, the Stats overview and the admin pages on viewing |
| [Paywarr Seasons](docs/seasons.md) | Seasonal effects and the [Christmas calendar](docs/christmas-calendar.md) |
| [Paywarr Theme and Paywarr Admin Theme](docs/theme.md) | Selecting the theme, its settings, the admin's Control Center |
| [Media servers](docs/media-servers.md) | Direct connections for Plex, Jellyfin, Emby and Silo |
| [Sign-in and session security](docs/sign-in-security.md) | The 2.11.1 fix: cause, upgrade, going back |
| [For theme authors and developers](docs/development.md) | Themes, security, tests, files |
| [CHANGELOG](CHANGELOG.md) | What changed in each version |

## Updating

Check **Paywarr → Updates** in admin or the [GitHub releases](https://github.com/Lolles1911/Paywarr/releases).
On Unraid, use **Docker → Check for Updates → Apply Update**. With Compose,
run `docker compose pull && docker compose up -d`. If v2.2.0 or earlier
cannot show the latest version in admin, the Docker update still works.
Without Docker:

```bash
cd /opt/paywarr && git pull && bash install.sh /opt/paymenter
```

## License

[MIT](LICENSE). Paymenter is a separate project with its own license.
