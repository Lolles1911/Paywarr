# Paywarr Stats: changelog until 1.28.0

Paywarr Stats had its own repository until 1.28.0. From Paywarr 2.27.0 it is
part of Paywarr, and what changes in it is in [Paywarr's changelog](../CHANGELOG.md).
Below is what changed in each version before that.

## 1.28.0 (2026-12-05)

- **"Check my playback" for customers** (`/stats/playback`, linked at the top
  of My stats). The customer starts something on the device they want to
  check and presses **Check**. For each of their own streams playing right
  now, it says whether it plays directly, as a direct stream, or is converted,
  why (for example subtitles drawn into the picture, a quality set lower than
  the file, or a picture or sound format the device can't play), and what to
  do about it. It is built on the overview's stream details, from Tracearr,
  Tautulli and Silo. Only the customer's own users are shown: Silo by account
  ID, others by name and server, never a namesake on another server. It is
  read fresh on every check, limited to 20 a minute.
- **Fixed: rate limits counted together.** Laravel counted every
  rate-limited page per customer together, also Paywarr's. A customer who
  had looked at many posters could be refused on another page. Each page now
  has its own count, with the same limits.

## 1.27.0 (2026-12-05)

- **"See all" on My stats.** Next to "Recently watched", a page with every
  play the customer made (the latest 2,000 per media server user), newest
  first: search by title or show, the last 7, 30 or 90 days or 12 months, one
  server, movies or episodes, 25 to a page. It works without JavaScript and
  shows only the customer's own plays, as My stats does. A source that is down
  is named and the rest shown.

## 1.26.0 (2026-12-05)

- **"Check account" on a customer's card.** Paywarr Stats → Viewing per
  customer → a customer → "Check account" checks, step by step, what My stats
  needs for them: the settings, the media server users Paywarr noted on their
  subscriptions, whether Tracearr (or Tautulli) and Silo know them, and what
  the page shows, with the problem named where there is one. No API key is
  ever shown, also not inside an error. `tools/stats-check.php` runs the same
  check (now also with Tautulli) and exits with 1 when a step found a problem.

## 1.25.1 (2026-12-05)

- **A safer `install.sh`.** The new version is copied into a folder beside the
  installed one, checked (every file there, each PHP file parses), and only
  then put in its place. The version it replaces is kept as
  `extensions/Others/.PaywarrStats.previous` (Paymenter doesn't list folders
  starting with a dot); to go back, swap the two folders. If anything fails on
  the way, the installed version stays, or is put back.

## 1.25.0 (2026-12-05)

- **Shows and movies by ID, not by name.** My stats, the admin pages' top
  titles and the Stats overview group by Tracearr's own media ID (Tracearr ties
  a title on all servers together by its TMDB, TVDB or IMDb ID; with Tautulli,
  Plex's ID). A show under two names on two servers counts once; two shows of
  the same name ("The Office" from 2001 and 2005) stay two and are shown with
  their years. Silo's history has no such IDs, so a Silo title joins the one
  title of the same name from Tracearr, when there is exactly one.

## 1.24.0 (2026-12-05)

- **My stats says which days the patterns are from.** "When you watch" and
  the line at the bottom name the period the latest plays cover ("Patterns are
  based on your latest 200 plays, Mar 3 – Dec 5, 2026."), and from when the
  streaks count.
- **Longer streaks with Tautulli:** the streaks use Tautulli's daily totals of
  the last year, not only the latest plays. An older Tautulli without them, and
  Tracearr and Silo (which have no daily totals per user), use the latest plays
  as before.

## 1.23.0 (2026-12-05)

- **Silo's plays are no longer cut at 1,000 per account** on the admin pages:
  they are read page by page back to the 60 days shown.
- **More plays than can be read are said, not hidden.** A server with more
  than 20,000 plays in 60 days (Tracearr or Tautulli, or a Silo account) gets
  a line under the heading saying back to when the plays are complete. Then
  nobody is compared with the 30 days before ("Than before", "Watching less"
  and "Watching more" show "—" instead of a wrong comparison), and the weeks
  before it are marked incomplete. The Stats overview does the same past its
  3,000 plays of 30 days.

## 1.22.0 (2026-12-05)

- **A source that is down no longer empties the page.** Tracearr (or
  Tautulli) and Silo are read one by one: when one is down, My stats shows the
  others as usual and that one's numbers from the last time it answered, with a
  line saying from when (or that they are missing). Before, the whole page said
  "can't be loaded right now". Such a page is kept a minute, so it recovers
  soon.
- The admin pages do the same: a source that is down keeps its plays from the
  last time it answered, and the line under the heading says from when.
- CI: a test in a real Paymenter (who may open what), and `php -l` on every
  file.

## 1.21.0 (2026-12-05)

- **Viewing data has its own permission.** What customers watch (the admin
  pages, the Stats overview with "Streaming now", posters) is now for roles with
  **View viewing data (Paywarr Stats)**, under Admin → Roles, together with
  **View Services**. Before, "View Services" alone was enough.
  **To do after updating:** roles with all permissions need nothing; give staff
  roles that should keep seeing it the new permission. See
  [Who sees viewing data](stats-admin.md#who-sees-viewing-data).

## 1.20.0 (2026-12-05)

- **Customers are found by their media server ID.** With Paywarr 2.24, which
  keeps each user's own ID on the media server, a customer's account in
  Tracearr (or Tautulli) is matched by that ID first: a renamed user, or a
  server named differently in Tracearr and Paywarr, no longer matters. The
  admin pages tie each play to its customer the same way. Without the ID,
  matching is by name and server as in 1.19.1.
- **One Tracearr identity for two people.** When Tracearr has linked the
  customer's account with someone else's, My stats and Wrapped count only the
  plays of the customer's own accounts, and the page says the numbers come
  from the latest plays.

## 1.19.1 (2026-12-05)

- **The same username on two servers is no longer mixed up.** If two people
  are called "anna" on two Jellyfin servers, each customer now sees only their
  own anna, told apart by the server's name, on My stats, in Wrapped and on the
  admin pages. When it can't be told apart, that account is left out instead
  of guessed, and the log says so. Silo accounts are matched by Silo's account
  ID. See [How it works](stats-how-it-works.md).
- Fix: Silo's history on the admin pages was also asked for by username, not
  only by account ID.

## 1.19.0 (2026-12-05)

- **One item in the admin menu, with tabs.** With Paywarr 2.23, Viewing per
  customer, Viewing per server and Rankings and trends share the sidebar item
  **Viewing** and show each other as tabs at the top. With an older Paywarr they
  stay separate items, as before.
- **Stats overview** (everyone's plays, in the client area) is a button at the
  top of those pages instead of an item in the menu.

## 1.18.1 (2026-12-05)

- **"Your year, wrapped" opens your year.** The button on the dashboard card
  now goes straight to the year in review, which is the first thing on My stats
  (it was further down, under the numbers). With nothing watched this year yet,
  a line says it will appear there, so the button never lands on nothing.
- **A year with no plays is kept only 10 minutes** (was 6 hours), so the first
  plays show up soon.
- **The dashboard card shows minutes under an hour** ("25 minutes" instead of
  "0 hours").

## 1.18.0 (2026-12-05)

- **Once in the admin menu.** The admin pages (Stats overview, Viewing per
  customer, Viewing per server, Rankings and trends) were in both "Paywarr:
  Operations" and "Paywarr Stats". With Paywarr 2.22 they are only in
  **Paywarr: Viewing**; with an older Paywarr, only in **Paywarr Stats**.

## 1.17.1 (2026-12-05)

- **Fixed:** customers on Silo got no stats (My stats, "Your last 30 days" on
  the dashboard) unless Silo's address and key were filled in under Paywarr
  Stats as well. With those fields empty, Paywarr's Silo server is used now,
  as Tracearr already was.

## 1.17.0 (2026-12-05)

- **On the customer's dashboard.** With Paywarr 2.20, the dashboard shows a
  small "Your last 30 days" card: hours, plays, days in a row and the latest
  show, with buttons to My stats and, in season, Your year. Nothing is shown
  to a customer without plays. New texts are English only.

## 1.16.0 (2026-12-05)

- **Tautulli for Plex.** When Paywarr 2.19's **Watch data** is Tautulli (and
  Paywarr Stats has no Tracearr of its own), My stats, Your year, the overview,
  Trends and the inactivity reminder read Plex plays from Paywarr's Tautulli.
  Tautulli has no genres or episode counts per show, so those stay empty.
- Posters through Tautulli by the title's Plex ID only; the key is never in an
  error. See [How it works](stats-how-it-works.md#tautulli-instead-of-tracearr-plex).

## 1.15.1 (2026-12-04)

- Nothing folded away in admin: **Latest plays** on a customer and **Watching
  more** on Trends are always open, as in Paywarr.

## 1.15.0 (2026-12-02)

- Personalize the staff overview by moving and resizing the summary cards. Layouts are saved per account in the browser.
- Playback diagnostics for live streams show Direct Play, Direct Stream and transcoding, plus codecs, bitrate, hardware acceleration when reported by Tracearr or Silo. Tracearr also reports live buffering.
- Customer device profiles estimate transcoding likelihood from 60 days of playback history once there are at least five measured plays.

## 1.14.0 (2026-12-01)

- My stats shows daily viewing activity over 7 or 30 days, with exact
  viewing times in a date table and recently watched titles near the top.

## 1.13.0 (2026-11-27)

- **Wrapped as an image:** "Your year" in My stats has **Share your year** with
  two buttons: **Story** (1080×1920) and **Square** (1080×1080). The image
  shows the hours, the year's facts and the top titles, in the shop's colour
  with its name and address. It is drawn in the browser; on a phone it opens
  the share sheet, elsewhere it is downloaded.

## 1.12.0 (2026-11-27)

- **Silo through Tracearr:** when Tracearr (3.3 or newer) watches your Silo,
  Silo's plays come from Tracearr like the others' on every page (My stats,
  Wrapped, the admin pages, the "we miss you" reminder), and Silo isn't asked
  for them separately, so nothing is counted twice. Silo customers are found
  by their username as well as their Silo ID. Without Silo in Tracearr, Silo's
  own settings are used as before.
- **Who watches** (Tracearr 3.3 profiles on Silo): My stats shows which
  profiles watch, and Wrapped which profile watched the most, when an account
  has more than its main profile.

## 1.11.6 (2026-11-25)

- With Paywarr 1.37 or newer, Paywarr's Tracearr is read from Paywarr ->
  Settings (where it moved from the Wizarr server).

## 1.11.5 (2026-11-25)

- **"We miss you" with what is new:** with Paywarr 1.36 or newer, "Remind
  customers who watched nothing" sends Paywarr's "Watched nothing for a
  while" mail: a few new titles, and the text can be changed under Paywarr:
  Mail → Automatic mails. Paywarr → At risk lists the same customers.

## 1.11.4 (2026-11-24)

- **Unsubscribe:** with Paywarr 1.35 or newer, Wrapped is sent as "stats and
  surveys" and the "we miss you" mail as "reminders", so a customer can
  unsubscribe from each by the link at the bottom of the mail.

## 1.11.3 (2026-11-23)

- **"My stats" stays on one line** in the top bar.

## 1.11.2 (2026-11-22)

- **Admin menu:** the pages are in "Paywarr Stats" and, with Paywarr 1.31 or
  newer, in "Paywarr: Operations" (was "Paywarr"); the Paywarr Stats group
  comes after Paywarr's groups.

## 1.11.1 (2026-11-21)

- **"My stats" only for subscribers:** the menu item (side menu and top bar)
  shows only to customers with a Paywarr subscription (active or suspended).

## 1.11.0 (2026-11-21)

- **Export CSV** on Viewing per customer: every customer with plays, watch
  time, trend, last watched, app, devices, money, requests and tickets, for
  Excel.

## 1.10.0 (2026-11-21)

- **New: the year in review.** From December 1 to January 31, "Your year" on
  top of My stats: hours, plays, days, longest streak, busiest month,
  favourite day and genre, the top 5 and the first play of the year. In the
  first week of December every active customer who watched something gets
  their year by mail (and Discord), and Paywarr's announcements channel gets
  the server's year (no names of customers). Setting "Year in review".
- Tracearr's address and key are taken from Paywarr (1.26) when none are set
  here, so they only need filling in once.

## 1.9.1 (2026-11-20)

- **Fixed:** with 1.9.0, Paymenter's admin answered "Server Error" on Paymenter
  versions with an older Filament (such as Paymenter 1.5.9): the admin pages'
  second menu entry used a call those versions don't have.

## 1.9.0 (2026-11-20)

- **New: three admin pages**, in a "Paywarr Stats" group and in Paywarr's group
  too (with the Stats overview linked from the first):
  - **Viewing per customer:** one row per customer with subscription, status,
    plays and watch time over 30 days and against the 30 days before, last
    watched, the app they mostly use, paid in total, unpaid invoices, requests
    and tickets. Search, sort and filter (nothing in 14 days, watching half or
    less, more, unpaid). Click a customer for their card: when they watch
    (hours and weekdays), most watched, apps and devices with how often the
    server transcoded, latest plays, invoices, requests, Discord and tickets.
  - **Viewing per server:** a tab per media server with viewers, plays, watch
    time, the most streams at once, share transcoded, busiest hours and
    weekdays, who watches most, most watched titles and apps.
  - **Rankings and trends:** paying customers watching half or less than
    before (they may be about to stop), top viewers, who watches more, plays
    and viewers per week, and new and cancelled subscriptions per month.
- The numbers are the last 60 days of plays from Tracearr and Silo, kept for
  10 minutes ("Refresh" fetches them again).

## 1.8.0 (2026-11-20)

- **New: "We miss you".** Customers who watched nothing for a number of days
  (setting "Remind customers who watched nothing for (days)") get a friendly
  reminder by mail and Discord, at most once a month. Needs Paywarr 1.25.
- The README is short; the rest is in `docs/`.

## 1.7.1 (2026-11-20)

- Trial days given in Paywarr's admin (Paywarr 1.24) count as a trial in the
  business part of the Stats overview.

## 1.7.0 (2026-11-16)

- **New in the Stats overview: your business.** Monthly revenue (in total and
  per product), paying customers, trials running and how many became paying,
  unpaid invoices, subscriptions per server, new and cancelled subscriptions
  over 30 days, renewals in the next 7 days, paying customers who watch
  nothing, Discord, and requests used (requests need Paywarr 1.23).
- **New: media servers**, with users, customers, streams, plays and watch time
  each, online or not, and "History only" for a server whose history was
  imported into Tracearr.
- **Who watched what:** Most watched shows who watched each title and on
  which server; Plays per day is coloured per server; Most active lists
  everyone, not only customers.
- **Fixed:** Watch time showed 0 when the plays came from users without a
  subscription. It now counts everyone, as Plays does.
- Tracearr is asked once for the history of the last 30 days instead of top
  lists, activity and a call per customer. A play counts once 2 minutes are
  watched, as in Tracearr.

## 1.6.0 (2026-11-15)

- **My stats in the top bar** too, next to Home and Shop (in the menu on a
  phone). With Paywarr 1.21, Requests, Report a problem and Open Silo stand
  there as well.

## 1.5.3 (2026-11-15)

- **Fixed:** a poster could show the wrong title. Posters were addressed by
  their number in the list, and browsers keep them for a while; when the list
  changed, a kept address showed the previous title's poster. Every poster
  address now carries a fingerprint of its title, and an unknown one shows
  nothing rather than the wrong poster.

## 1.5.2 (2026-11-15)

- **Stats overview:** every card under "Streaming now" names its media server
  at the top, and the count up top says how many stream on each server.

## 1.5.1 (2026-11-15)

- **Stats overview:** Tracearr's most watched titles now have posters too.
- **Fixed:** on a phone, the section icons stood on a line of their own, and
  the dates under "Plays per day" ran into each other.

## 1.5.0 (2026-11-15)

- **New: Stats overview** (`/stats/admin`), for Paymenter staff only: who is
  streaming right now, plays per day, the most watched titles and the most
  active customers of the last 30 days, from Silo and Tracearr together.
  Every media server user is shown as the customer behind it, with
  subscription, status and paid-until date; users without a subscription are
  marked.

## 1.4.0 (2026-11-15)

- **My stats:** the top shows what was last watched, with its poster blurred
  behind it, and section headings have icons.
- A short first play reads "Under 1 min" instead of "0 min", with no daily
  average below a minute, and it counts in "When you watch".

## 1.3.1 (2026-11-14)

- A new customer's first play shows up within a minute: "Nothing watched yet"
  is kept for a minute instead of ten.
- Genres without plays are left out.
- New: `tools/stats-check.php`, which checks My stats for one customer step by
  step.

## 1.3.0 (2026-11-14)

- **New: Silo.** Customers on Silo (a Silo server in Paywarr 1.17) get their
  numbers from Silo itself, so no Tracearr is needed for them. A customer on
  both Silo and Jellyfin gets them added up.
- Tracearr and Silo settings are both optional.

## 1.2.0 (2026-11-14)

- **More on My stats:** when and where you watch (weekdays, time of day,
  devices, direct play), your shows with how far you are, movies and episodes
  watched, streaks, and "Recently watched" as a poster grid.

## 1.1.0 (2026-11-14)

- First release as its own project: each customer's own watch statistics from
  Tracearr, on a "My stats" page in the Paymenter client area, with posters.

[← Paywarr Stats](stats.md)
