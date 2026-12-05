# Paywarr Stats

**Every customer's own watch statistics, on a page in the Paymenter client area.**

![The "My stats" page](../screenshots/stats.png)

Paywarr Stats is a Paymenter extension that comes with Paywarr (in this
repository, and in the Docker image). It adds **My stats** to the client
area. [Tracearr](https://github.com/connorgallopo/tracearr) (or Tautulli for
Plex) collects what is watched on your Plex, Jellyfin and Emby servers, and
[Silo](https://github.com/Silo-Server/silo-server) records it itself; Paywarr
Stats shows each customer their own part of it:

- Watch time and plays for the last 7 days, the last 30 days and all time,
  plus movies and episodes watched and their current and longest streak
- When they watch: per weekday and time of day, with their favourite of each
- Their favourite genres, and where they watch (devices, and how much plays
  directly without converting)
- Their shows, with posters and how far they are ("14 of 18 episodes")
- What they watched recently, with posters: each show or movie once, with
  episode, date and how much of it
- **See all**: every play they made, with search, period, server and
  movies or episodes, 25 to a page
- **Check my playback**: for what they play right now, whether it plays
  directly or is converted, why, and what to do about it
- In December and January, their year in review (also by mail in the first
  week of December)

For you, in Paymenter's admin: a **Stats overview** of everyone together, and
pages **per customer** (what they watch, when, on which apps and devices,
what they paid, requests, Discord and tickets), **per media server**, and
**rankings and trends** (who watches less than before and may be about to
stop). See [the admin pages](stats-admin.md).

Customers log in to Paymenter as usual and need no Tracearr or Silo admin
account. Paywarr knows which media server users belong to which customer;
Paywarr Stats reads that, so it only works next to Paywarr.

## Playback diagnostics and overview cards

On **Stats overview**, **Streaming now** shows the playback method and details
reported by Tracearr or Silo. Tracearr can also report live buffering. When it
reports transcode speed below real time during buffering, the card highlights
that measurement. In **Viewing per customer**, a device estimate uses 60 days
of plays and appears after at least five measured sessions on the same app
and device.

Use **Edit widgets** on the staff overview to drag its summary cards or move
them with the arrow buttons. Card width and order are saved for the current
staff account in the browser.

## What it needs

| | |
|---|---|
| **Paywarr** | Installed and set up ([Setting up Paywarr](setup.md)) |
| **[Tracearr](https://github.com/connorgallopo/tracearr)** | For Plex, Jellyfin and Emby: running and connected to your media servers, reachable from Paymenter (it can stay on your own network). For Plex, Tautulli works instead |
| **[Silo](https://github.com/Silo-Server/silo-server)** | For Silo: nothing extra, Silo records plays itself. Paymenter needs to reach Silo and an API key |

You need Tracearr, Silo or both, depending on what your customers use.

## Setting it up

Paywarr's `install.sh` copies Paywarr Stats into Paymenter together with
Paywarr, and the Docker image has it already.

1. **Make the keys:**
   - Tracearr: Settings → Data & API → API → **Generate key**. It starts with
     `trr_pub_` and can only read.
   - Silo: Admin → API Keys → **Create API Key** on your admin account. **Full
     access** gives everything; a key with only `admin:monitor:read` gives the
     numbers and history but no posters or genres. The key Paywarr uses for
     Silo works too.
2. **Install it in Paymenter:** Admin → Extensions → **Available Extensions** →
   Paywarr Stats → **Install**.
3. **Set it up:** open it, fill in **Tracearr URL (internal)** (e.g.
   `http://192.168.1.10:3000`) and **Tracearr API key**, and/or **Silo URL
   (internal)** (Silo's own port, e.g. `http://192.168.1.10:8090`) and **Silo
   API key**. Turn on **Enabled** and save. Tracearr (or Tautulli) set in
   Paywarr, or a Silo server in Paywarr? Then those fields can stay empty here:
   Paywarr's are used.

**My stats** then appears in the client area menu and in the top bar, next to
Home and Shop, for customers with a Paywarr subscription.

## Updating

Paywarr Stats updates with Paywarr: `git pull` and `bash install.sh` in the
Paywarr folder, or a new Docker image ([Docker and Unraid](../docker/README.md)).

**Coming from the separate Paywarr Stats repository** (`/opt/paywarr-stats`)?
Nothing to move: Paywarr's `install.sh` puts Paywarr Stats in the same place,
and its settings stay. The old folder `/opt/paywarr-stats` is no longer used
and can be deleted.

## More

| | |
|---|---|
| [Stats overview, admin pages and reminders](stats-admin.md) | The year in review, the staff overview, the admin pages per customer, per server and trends, and reminding customers who watch nothing |
| [How it works](stats-how-it-works.md) | Where the numbers come from, and troubleshooting |
| [Changelog until 1.28.0](stats-changelog.md) | What changed while Paywarr Stats had its own repository |

[← Paywarr](../README.md)
