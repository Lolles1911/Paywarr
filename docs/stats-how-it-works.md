# How it works

Where the numbers come from, and what to do when they don't show.

## Where the numbers come from

- **Silo** customers' numbers come from Silo itself: totals from its watch
  summary, everything else from their latest 200 plays, with posters, genres
  and the size of each show from Silo's catalog. Silo keeps totals for a year
  at most, so for a customer only on Silo the big number is **the last 12
  months** (and says so). Silo is not at 1.0 yet and this has been tested
  against its published API contract, not yet on a real Silo server.
- **Plex** is supported, but less tested than Jellyfin and Emby. Customers are
  found by username, and Wizarr records a Plex user's display name, which
  usually is the same as the Plex username but can differ; such a customer
  sees "Nothing watched yet". Feedback is very welcome.
- **Only the customer's own numbers.** Paywarr records each customer's media
  server users on their subscriptions, with the server's name. Paywarr Stats
  finds those users in Tracearr (same server type and username, accounts not
  removed) and asks Tracearr about them only; on Silo it asks about the
  customer's own account ID, and drops any play that belongs to someone else.
  Nobody sees anyone else's numbers, and neither is asked about another
  customer.
- **The media server's own user ID first.** Paywarr 2.24 and later keep each
  user's ID on the media server (Jellyfin's and Emby's user ID, the Plex
  account, the Silo account). When Tracearr has the same ID for an account, that
  account is the customer's, whatever its name or the server's name. Accounts
  without one (older subscriptions until Paywarr has filled them in, or an ID
  Tracearr writes another way) are matched by name as below.
- **One identity, two people.** If Tracearr has linked the customer's account
  with someone else's into one identity, the customer's numbers come only from
  the plays of their own accounts there (the latest 1,000), and the page says so;
  the identity's totals and genres, which are both people's, are not used.
- **The same username on two servers.** When Tracearr has the username on
  more servers than the customer has, the server's name decides: Paywarr's
  name for it must be the server's name in Tracearr. If it isn't, that account
  is left out rather than guessed (the log says how many), and the customer
  sees only the rest. Silo accounts are matched by Silo's account ID when
  Tracearr has it. Subscriptions from before Paywarr recorded the server are
  matched by the username, as long as it is on one server only.
- **Fast pages.** The numbers are kept for 10 minutes per customer, so page
  views don't load Tracearr or Silo. "Nothing watched yet" is kept for only a
  minute, so a new customer's first play shows up soon.
- **Posters** come from Tracearr's image proxy or Silo's catalog, fetched by
  Paymenter and passed on, so both can stay on your own network. Silo's key is
  only sent to Silo itself, never to an object storage address. The page only asks for poster
  number 1, 2, 3 … of the customer's own list, never for an address, so it
  can't be used to fetch anything else; only real images are passed on (no
  SVG). Throttled to 120 a minute per customer.
- **Patterns** (weekdays, time of day, devices, streaks) come from the
  customer's latest 200 plays per media server user, in Paymenter's time zone.
  The page says which days those plays cover ("Mar 3 – Dec 5, 2026"), under
  "When you watch" and at the bottom, and from when the streaks count. With
  Tautulli the streaks use its daily totals for the last year
  (`get_plays_by_date`), so a long streak further back is found too; Tracearr's
  and Silo's APIs have no daily totals per user, so there the streaks come from
  the same latest plays.
- **A show on two servers** (Jellyfin and Emby) is shown once, with the
  progress of the server where the customer got furthest. Shows and movies are
  told apart by ID, not by name: Tracearr's own media ID (Tracearr ties a title
  on all servers together by its TMDB, TVDB or IMDb ID), Plex's with Tautulli.
  So "Andor" and "Star Wars: Andor" count as one, and two shows of the same name
  stay two, shown with their years ("The Office (2005)"). Silo's history has
  no such IDs: a Silo title joins the title of the same name from Tracearr when
  there is exactly one (and the years don't differ). The same goes for the top
  titles on the admin pages and the Stats overview.
- **A source down (Tracearr, Tautulli or Silo) or a wrong key:** each source is
  read on its own. The others are shown as usual, and the one that is down with
  its numbers from the last time it answered (kept 30 days), with a line saying
  "Tracearr can't be reached right now. Its numbers are from Dec 4, 2026 14:05."
  (or that its numbers are missing, when it never answered). Such a page is
  kept for a minute only, so it is whole again soon after. With nothing to
  show at all, the customer sees "Your statistics can't be loaded right now".
  The reason is in Paymenter's log.
- **On the admin pages** the same: a source that is down keeps its plays from
  the last time it answered (kept 7 days, within the 60 days shown), and the
  line under the heading says which source and from when.
- **See all** (`/stats/history`, linked from "Recently watched"): every play
  of the customer's own media server users, newest first, up to the latest
  2,000 per user (the page says so when there are more). Search by title or
  show, the last 7, 30 or 90 days or 12 months, one server, movies or
  episodes; 25 to a page. The plays are read once and kept 10 minutes (a
  minute when a source is down); searching and paging use those. A source
  that is down is named and the rest shown. Only the customer's own plays,
  the same way as on My stats (also from an identity Tracearr shares with
  someone else). Throttled to 60 a minute per customer.
- **Check my playback** (`/stats/playback`, linked at the top of My stats):
  the customer starts something and presses **Check**. For each of their own
  streams playing right now: *Direct play* or *Direct stream* (full
  quality), *Almost direct* (only the sound is converted), *Converted* or
  *Unknown*. It also gives the reasons the media server reports, in plain
  words (subtitles drawn into the picture, the app's quality setting, a
  picture or sound format the device can't play, a file type it doesn't
  read), what to do about each, and the picture and sound formats with the
  bitrate. When the server converts slower than real time, it says so. It
  uses the same stream details as the Stats overview (Tracearr, Tautulli,
  Silo), read fresh on every check, throttled to 20 a minute per customer.
  Only the customer's own users: Silo by account ID, others by server type,
  username and the server's name (a namesake on another server is never
  shown). Nothing else of the stream (addresses, IDs) reaches the page. With
  Paywarr, **Report a problem** is linked below.
- **History:** Tracearr can import plays from before it was installed (e.g.
  from Jellyfin's Playback Reporting plugin or Tautulli); they show up here too.
- **On the dashboard** (Paywarr 2.20 and later): a "Your last 30 days" card
  with hours, plays, days in a row and the latest show, from the same numbers
  as My stats (so nothing extra is asked of Tracearr, Silo or Tautulli). It is
  loaded after the page, and hidden for a customer without plays.
- **Languages:** English, and Danish when Paymenter is set to Danish. Add a
  language by copying `extensions/Others/PaywarrStats/lang/da.json`.

Not shown (yet): favourites. Tracearr records plays, not favourites.

## Tautulli instead of Tracearr (Plex)

When Paywarr's **Watch data** (Paywarr settings → Connections) is Tautulli, and
Paywarr Stats has no Tracearr URL and key of its own, Paywarr Stats reads
Plex plays from Paywarr's Tautulli: My stats, Your year, the overview, Trends
and the inactivity reminder. Tautulli has no genres and no episode count per
show, so those parts stay empty; "episodes seen" counts the episodes watched
to the end. Posters come through Tautulli by the title's Plex ID only, and its
key is never in an error or the browser. Jellyfin, Emby and Silo through
Tracearr are not read then (Silo directly still is).

## Troubleshooting

**Check one customer**, step by step: the settings, the media server users
Paywarr noted on their subscriptions, what Tracearr and Silo know about them,
and what the page will show. It only reads, and makes the customer's next visit
ask afresh. In the admin pages: Paywarr Stats → Viewing per customer → the
customer → "Check account". Or on the server (the same check; it exits with 1
when a step found a problem):

```bash
su -s /bin/bash www-data -c "php /opt/paywarr/tools/stats-check.php /opt/paymenter customer@example.com"
```

Errors are in Paymenter's log:

```bash
grep -h "Paywarr Stats" /opt/paymenter/storage/logs/laravel-$(date +%F).log | tail -5
```

| Message | Fix |
|---|---|
| `Tracearr rejected the API key` | Make a new key in Tracearr (Settings → Data & API → API) and paste it again |
| `Tautulli rejected the API key` / `Could not reach Tautulli` | Check Tautulli's URL and key in Paywarr settings → Connections (Tautulli → Settings → Web Interface → API) |
| `Could not reach Tracearr at …` | Check the internal URL: IP and port, reachable from the Paymenter machine |
| `Silo rejected the API key` / `Could not reach Silo at …` | The same for Silo: a key from Admin → API Keys, and Silo's own port (not 8096) |
| `Silo refused … (403)` | The key must belong to an admin account, with full access or `admin:monitor:read` |
| No posters or genres for Silo customers | The key has only `admin:monitor:read`, or your admin account's main profile has a PIN; posters need full access and a profile without PIN |
| "Nothing watched yet" for someone who has watched | Their username in Tracearr differs from the one Paywarr recorded, or the account is removed in Tracearr |
| `media account(s) have the same name on more servers in Tracearr` in the log | Give the servers the same names in Tracearr as in Paywarr (the customer's subscription shows Paywarr's name under Media server) |

[← Paywarr Stats](stats.md)
