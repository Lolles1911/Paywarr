# Requests, reports and statistics

Seerr, Silo or direct Sonarr/Radarr for requests, request packages and top-ups, the Requests tab, "Report a problem", and Paywarr Stats.

## Direct requests with Sonarr and Radarr

Paywarr can accept requests from active subscribers and send them directly to
Sonarr or Radarr. In **Admin → Paywarr: Servers and products → Paywarr settings → Connections**,
open **Sonarr** or **Radarr** and enter the URL and API key. You can open and
configure both. For Radarr, also enter the root
folder path as Radarr sees it and the ID of the quality profile for new movies.
You can find the profile ID at the end of the URL when editing the profile
in Radarr.

In the product's **Server → Requests**, enable **Direct Requests with
Sonarr/Radarr** and either tick **Requests included** or attach a `requests`
package as a paid option. The product uses Paywarr's direct requests. Products
that use Seerr or Silo can keep using them separately. All direct products
use the same Sonarr/Radarr connections. Enable them only on products whose
media libraries read those folders.

Customers open **Requests** from their dashboard and pick **Movies** or
**TV episodes**:

- **Radarr** searches for films, adds new ones with the configured profile,
  and starts a search. One missing film uses one movie credit.
- **Sonarr** lists monitored series already in Sonarr. Each missing episode
  selected uses one episode credit. Titles with a file already imported
  use no credits.

A `10/30` package gives 10 movie credits and 10 episode credits per rolling 30
days. **Requests included** or `yes` gives 5 of each per rolling 7 days, and
`unlimited` has no limit. Each subscription has its own balance and history.

Under **Settings → Shop**, set **Requests: return unused credits after (days)**.
Use fewer days than the quota period. Paywarr checks once an hour and returns
the credit if Sonarr or Radarr still reports no imported file after the
deadline. For a known future release, the wait starts on the release date.
An outage postpones the check. **My requests** shows the result. Imported means
the file has reached Sonarr or Radarr, and the media library may still need to
scan it. A returned credit leaves the request in Sonarr or Radarr so that it
can still be found later.

## Seerr as a paid add-on

Seerr (Overseerr/Jellyseerr combined) can be sold as an add-on. Only customers
who have bought it can log in to Seerr.

| Happens | Seerr |
|---|---|
| The add-on is bought and the customer's media account is ready | The customer is imported into Seerr with the selected request limit and Seerr's default permissions |
| The subscription is suspended | The account is kept but loses all permissions (Seerr keeps people logged in for 30 days) |
| Paid again | The permissions come back |
| Cancelled, or the add-on deselected | The Seerr account is deleted, and with it the customer's requests in Seerr |

The import starts after the customer creates their Jellyfin or Emby user,
or accepts their Plex share. Paywarr checks when the customer opens the client
area and during its hourly sync.

**Customers who already had a Seerr account are not touched**, not even
deleted when the add-on ends. Clean them up once in Seerr before you start.

**Setup in Seerr:**

1. Settings → Users: turn **Enable New Jellyfin Sign-In** off. Then only
   imported users can log in.
2. Same place: set **Default Permissions** to what buyers should be able to do
   (e.g. Request).
3. Settings → Network: **CSRF Protection** must be off (that is the default).
   Otherwise Seerr rejects the extension's calls.
4. Settings → General: copy the **API Key**.

**Setup in Paymenter:**

5. Admin → Paywarr → Settings → Connections: fill in **Seerr URL (internal)**,
   **Seerr URL (public)** and **Seerr API key**. Run **Test Connection** on the
   media server under **Servers**.
6. In **Admin → Config Options → New**, choose **Set up request packages** to
   fill in the Paywarr key, the option type and the upgrade setting. Select
   the subscription products, then open **Options**. Open each choice and
   use **Set quota** to select the access level or enter a count and a period
   in days. Set the price for that choice under **Pricing**.

   If your installation uses Paymenter's standard form without the Paywarr
   controls, enter the configuration manually:
   - Type: **Select** (a checkbox can't be added later in Paymenter)
   - **Upgradable**: on, so the customer can add or remove it later
   - Environment Variable: **`requests`** (`seerr`, as it was called before
     1.18.1, keeps working)
   - Products: your subscription
   - Options: **No** (env `no`, price 0) and **Yes** (env `yes`, your price per
     period). The Danish `nej`/`ja` work too. To sell request packages instead
     of a plain Yes, see *Request packages* below.
7. If a product should always include requests (e.g. a premium plan), tick
   **Requests included** on the product instead.

Customers with the add-on get the button **"Request movies and shows"** in the
client area.

### More than one Seerr

A Seerr is connected to one media server (Jellyfin, Emby or Plex). To offer
Requests to customers on several, run a Seerr for each (they can all send
requests to the same Radarr and Sonarr) and fill in **Seerr 2** and **Seerr 3**
under Paywarr → Settings: URL (internal), URL (public) and API key, like the first.
Paywarr asks each Seerr which media server it uses.

- With automatic selection, a customer gets **one** Seerr account: on the Seerr of their first server
  that has one, in the order Jellyfin, Emby, Plex. With "Both" (Jellyfin and
  Emby) that is the Jellyfin Seerr.
- The **Request movies and shows** button goes to that Seerr.
- If the customer changes media server so that another Seerr serves them,
  the account moves: deleted on the old Seerr (with its requests there),
  created on the new one.
- Plex users are imported once they have accepted the share in Plex; until
  then Paywarr tries again every hour. A Plex user who already has a Seerr
  account is left alone, like everyone else.

### Requests need Seerr's media server

Each Seerr can only give accounts to its own media server's users. So a
customer who picks Requests must also have a server that one of your Seerr
is connected to: with Seerr on Jellyfin, "Emby" plus Requests is
refused at checkout ("Requests need Jellyfin. Choose a media server with
Jellyfin, or remove Requests."), while "Jellyfin" or "Both" is fine. The same
check runs when a customer changes their choice later. Nothing is created or
charged when it refuses.

With several Seerr, the message names them all ("Requests need Jellyfin or
Emby"). Paywarr asks each Seerr which server it is connected to (and remembers
it for an hour). If Seerr can't be reached, the purchase goes ahead and the log says
why, so an outage never blocks sales.

### Request packages

Instead of a plain Yes, the `requests` option can sell packages with a limit on
how much the customer may request, e.g. a cheap one and an unlimited one:

| Option | Environment variable | The customer may request |
|---|---|---|
| No | `no` | (no Seerr) |
| 5 a week | `5` | 5 movies and 5 TV seasons every 7 days |
| 10 a month | `10/30` | 10 movies and 10 TV seasons every 30 days |
| Unlimited | `unlimited` | as much as they like |
| Yes | `yes` | what Seerr's own default limits allow |

The number before `/` is the limit, the one after it the days (7 when left
out); write a single request a week as `1/7`, since `1` means Yes. Movies and
TV get the same limit, and Seerr counts each TV season as one request.

**No request package** still allows requests when the product already has
**Requests included** enabled or the shop grants requests to all active
subscriptions. Give the option's price the same billing period as the
subscription when you want it to be billed with each renewal.

- The limit is set on the customer's own Seerr account and shown in the
  client area ("Requests: 5 movies and 5 TV seasons every 7 days").
- Changing package (upgrade/downgrade) changes the limit at once; nothing else
  about the account changes.
- The customer's own Seerr settings (language, region, watchlist sync) are
  kept.
- Seerr's default limits, for **Yes**, are under Seerr → Settings → Users.

If it doesn't work, run `tools/seerr-check.php` (see *Troubleshooting*).
Typically `http://` or the whole internal address is missing, or the "Yes"
option doesn't have the environment variable `yes`/`ja`.

## The Requests tab

Customers with requests get **Requests** in the client area menu and the top
bar (`/paywarr/requests`), a request page inside Paymenter:

- **What is left** of their limit, e.g. "3 of 10 requests left · 30 days" (with
  Seerr movies and TV seasons apart, as Seerr counts them).
- **Search** for movies and shows, each marked *Available*, *Partly
  available*, *Requested* or *Processing*; the others have a **Request**
  button. For a show the customer chooses the seasons (on Silo, in Silo).
- **Discover:** rows of trending, popular and upcoming movies and shows.
- **My requests:** a separate view for tracking the customer's own requests.
  Paywarr opens it after sending a request so the customer can see its status.
- With Requests on multiple servers, **All libraries** searches them together.
  Each result shows its status and available actions on each server. **My requests**
  shows the destination on each entry, and the library tabs filter the list.

### Requests on a product with multiple servers

1. In **Admin → Servers**, set **Seerr for requests** on each additional Plex,
   Jellyfin or Emby connection. Select the Seerr instance that serves that exact
   media server. Silo uses its own requests and needs no Seerr setting.
2. Edit the product. Under **Server**, choose the additional media servers.
   Open **Requests** and select the eligible destinations under
   **Media servers for Requests**. Select **Main media server** to include the
   primary connection. Existing products use the main server by default.
3. Enable **Requests included** on the product or attach a paid request package.
   The package sets the quota on each selected account. Extra requests bought
   as a top-up apply once, on the primary Requests account, or on the first
   eligible additional connection if the primary server has no Requests.

**With Seerr** everything happens as the customer (Seerr's `X-API-User`), so
their own limit, name and Seerr's approval rules apply.

**On Silo** the page is read with the server's key, and the button is
**Request in Silo**: it opens the title in Silo (`<public URL>/title/movie/603`),
where the customer is signed in and requests it with their own account, and
chooses a show's seasons. Silo doesn't let an API key request for someone else,
so the request itself is made in Silo; their own limit, name and Silo's
approval rules apply. The link uses the connection’s **Customer URL**. Enable
**Allow requests** in Silo under **Admin → Settings → Requests** to populate
search and Discover.

Set **Who can request titles?** under **Paywarr → Settings → Shop**.

| Setting | Who gets the tab, and requests in Seerr or Silo |
|---|---|
| Customers with requests included or purchased (default) | Subscriptions with the `requests` option, or **Requests included** on the product |
| All active subscriptions | Every active subscription with a connected Seerr or Silo account. The default limit applies unless the subscription has a request package |

### Return credits for undelivered requests

In **Paywarr → Settings → Shop**, set **Requests: return unused credits after
(days)** to enable this for new requests submitted through Paywarr to a managed
Seerr account. Use a deadline shorter than your finite package period. For
example, choose 14 days for a package with a 30-day window. An empty setting
leaves the feature off for new requests.

Paywarr checks requests hourly. It returns one movie credit or one credit per
undelivered season, using Seerr's status for the selected library. Announced
future releases postpone the check. Once the original request ages out of
Seerr's rolling window or stops counting there, the temporary quota offset
ends. The film or season request stays in Seerr. **My requests** shows the
check date and the credits returned.

This applies to finite packages with an explicit period. Seerr keeps its own
season-based accounting. Silo, direct requests in Seerr and episodes priced
individually use their existing rules.

### Extra requests (top-ups)

Customers who have used up their requests can buy more:

1. Create a product, e.g. "Extra request", on the same server, with a
   **one-time** price per request and **Allow quantity: combined**, so the
   customer chooses how many.
2. On the product, set **Extra requests (top-up product)** to how many one of
   it gives, e.g. `1`.
3. In **Paywarr → Settings → Shop**, put the product's page in **Requests: link to buy more**.
   The Requests tab then shows **Buy more requests** when the limit is used.

When paid, the requests are added to the customer's package (number × quantity)
for the package's period from the purchase, e.g. 30 days, and then expire; no
invitation is sent. They can only be bought on top of a package with a limit:
"unlimited", or Seerr's or Silo's default limit, can't grow, and checkout
refuses a top-up without a package. A refunded top-up comes off again. With
Seerr the extra requests count for movies and for TV seasons alike.

## Report a problem with a movie or show

Every customer with an active subscription gets **Report a problem** in the
client area menu and the top bar, at `/paywarr/report`, with or without
requests. Silo provides its own catalog. With Jellyfin, Emby or Plex, the
link appears once Seerr is configured.

1. They search their library and choose the title: on Silo its catalog, with
   Seerr only what is on the media server (available or partly available).
2. They choose what is wrong (picture, sound, subtitles, wrong or missing
   episode, something else), for a show the season and episode, and can add a
   description.
3. It becomes a **support ticket** in Paymenter, on their subscription, so you
   answer it like any other ticket and they get your answer there and by mail.

The ticket names the title as the library knows it (looked up again, never
taken from the form), with Silo's catalog ID or Seerr's TMDB ID, the
subscription and the customer's media server user, so you know exactly which
file. It goes to the department set under **Problem reports: ticket
department** on the server, or the first department. One report every half
minute and ten a day per customer.

## Customer statistics: Paywarr Stats

Want each customer to see their own watch statistics in the client area?
[**Paywarr Stats**](https://github.com/Lolles1911/Paywarr-stats) is a separate
extension that does that with Tracearr, using the media server users Paywarr
records.

[← Paywarr](../README.md)
