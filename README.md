<p align="center"><img src="assets/banner.png" alt="Paywarr" width="760"></p>

# Paywarr

[![Tests](https://github.com/Lolles1911/paywarr/actions/workflows/tests.yml/badge.svg)](https://github.com/Lolles1911/paywarr/actions/workflows/tests.yml)

**Subscriptions for your media server.** Paywarr is an extension for
[Paymenter](https://paymenter.org): a customer pays, and gets an invitation to
your Jellyfin or Emby (directly: they make their user in your shop), Plex
(through [Wizarr](https://github.com/wizarrrr/wizarr)) or Silo. Unpaid, the
access is paused; ended, it is removed. All by itself.

> Made for sharing the costs of a server with family and friends, a club, or
> content you have the rights to share. Paywarr only automates who has access;
> what you offer, and to whom, is your responsibility. Check your media
> server's terms too: Plex, for example, does not allow charging for access.

## Install

You need Jellyfin or Emby (Paywarr talks to them itself), or
[Wizarr](https://github.com/wizarrrr/wizarr) for Plex, or Silo; and a reverse
proxy with https for the shop's address.

### Unraid

1. Open the **Terminal** and add the template:

   ```bash
   curl -fsSL https://raw.githubusercontent.com/Lolles1911/paywarr/main/docker/paywarr.xml \
     -o /boot/config/plugins/dockerMan/templates-user/my-Paywarr.xml
   ```

2. **Docker → Add Container → Template: Paywarr.** Fill in **Address
   (APP_URL)** (e.g. `https://shop.example.com`) and **Apply**.
3. The container's icon → **Console** → `paywarr-admin`, to make yourself admin.

Then sign in and follow **[Setting up Paywarr](docs/setup.md#set-up-in-paymenter)**:
**Admin → Servers → New server** with the extension **Wizarr** (the Paywarr
menu appears once there is one), connect your media server, make a product,
and take a payment.

### Other ways

- **docker compose**: the image is `ghcr.io/lolles1911/paywarr` (Paymenter,
  Paywarr and Paywarr Stats, SQLite built in) → [docker/README.md](docker/README.md)
- **A Paymenter you already run**: `git clone https://github.com/Lolles1911/paywarr.git /opt/paywarr`
  and `bash /opt/paywarr/install.sh /opt/paymenter` → [Setting up Paywarr](docs/setup.md)

## What you get

- **Access that follows the subscription**: an invitation per media server,
  paused when unpaid, removed when it ends, retried when the server is away.
- **For customers**: "Your access is ready", a welcome mail, reminders, a new
  link or password themselves, pausing instead of cancelling, extra users,
  Help per device, Requests and "Report a problem".
- **Trials, gift cards, refunds**, and codes to invite a friend.
- **Discord**: members only, roles that follow the subscription, sign in with
  Discord, commands.
- **Requests** through Seerr or Silo, with request packages.
- **Status**: a notice when a server is down, planned maintenance with
  reminders and a "We are back at …" page.
- **Admin pages**: customers, users, invitations, messages, monthly reports,
  checks and updates. With Tracearr,
  a limit on streams at once.
- **[Paywarr Stats](https://github.com/Lolles1911/Paywarr-stats)**: My stats
  for customers, and an overview for you (in the Docker image already).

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
| [Requests, reports and statistics](docs/requests.md) | Seerr or Silo, request packages, "Report a problem", Paywarr Stats |
| [Media servers](docs/media-servers.md) | Jellyfin, Emby or both, Plex, Silo without Wizarr |
| [For theme authors and developers](docs/development.md) | Themes, security, tests, files |
| [CHANGELOG](CHANGELOG.md) | What changed in each version |

## Updating

**Paywarr → Updates** in the admin says when there is something new.
Docker: apply the update (Unraid: **Check for Updates**; compose:
`docker compose pull && docker compose up -d`). Without Docker:

```bash
cd /opt/paywarr && git pull && bash install.sh /opt/paymenter
```

## License

[MIT](LICENSE). Paymenter and Wizarr are separate projects with their own licenses.
