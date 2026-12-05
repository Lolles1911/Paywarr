# Paywarr Theme and Paywarr Admin Theme

Two looks are built into the Docker image: **Paywarr Theme** for the shop and
the client area, and **Paywarr Admin Theme** for Paymenter's admin. Nothing is
mounted or installed by hand, and both stay through restarts and image
updates. `install.sh` installs them too, for an install without Docker.

## Paywarr Theme (the shop)

A dark theme with a graphite and blue look (`themes/paywarr`, with its built
files in `public/paywarr`). Select it under **Admin → Settings → Theme →
`paywarr` → Save**.

It builds on Paymenter's default theme: a page that is not in
`themes/paywarr/views` comes from the default theme, with the Paywarr look
from the stylesheet. The theme's own pages:

- **Front page:** the headline with moving light, a card for signing in (or
  Open and the dashboard, for customers), "How to get started", the
  subscriptions as price cards (price, media servers, screens, requests,
  extra users, trial, Most popular; from Paywarr), "Watch anywhere" with the
  apps, and short answers. Cards tilt and light up under the pointer and the
  sections slide in; nothing moves when the device asks for less motion.
- **Shop:** the category page, the product page, the checkout and the cart.
- **Client area:** the dashboard (Paywarr's customer home on top, the
  account compact below; the logo opens it for signed-in customers), services, invoices, tickets and the account page, with the
  member card in the side menu.
- **Sign-in pages:** sign in and register. The register page has the
  `auth.register` hook for "Create an account with Discord", and the front
  page hides the subscriptions while the shop is closed to non-members.
- **Font:** Space Grotesk, served from your own server.
- **Logo:** a neutral play mark until you upload your own under
  **Settings → General**.

### Settings

Under **Admin → Settings → Theme**, with Paywarr selected:

- **Front page texts:** label, headline, text (Markdown) and button. Empty =
  the default text in the visitor's language. The shop's name in the headline
  gets the accent gradient.
- **"How to get started"** can be turned off.
- **Moving light in the background** can be turned off.
- **Colours:** the accent, text, borders and backgrounds. The default is
  graphite with a blue accent.

### Colours from an earlier version

Earlier versions had a violet-to-pink accent. When the container starts (or
`php artisan paywarr:theme-check` runs), a saved colour that is exactly one
of those old defaults is removed, so the new default shows. A colour you chose
yourself is kept.

### Moving from WaffleHub

A shop that chose the WaffleHub theme is switched to the Paywarr theme when
the container starts, with its texts and colours. Upload a logo under
Settings → General.

## Paywarr Admin Theme

The admin's dashboard becomes a **Control Center** with Dashboard Studio:
widgets you can move and resize (Gridstack), charts (ECharts), motion and
icons, the business figures and, for staff who may see services, the
Paywarr cards. The lists of invoices, orders, products, services, tickets
and users get tabs. Permissions are Paymenter's own: a widget or tab shows
only what the signed-in staff member may see. The admin is always dark with
the theme (the light/dark switch is hidden), so dialogs and pages match.

What is in the image:

| Path | What it is |
| --- | --- |
| `public/paywarr-admin/` | The admin stylesheet and scripts, and `vendor/` with the libraries (Gridstack 11.3.0, Motion 12.23.24, ECharts 5.6.0, Lucide 0.468.0), their licences and `SHA256SUMS` |
| `admin-theme/overrides/` | The Paymenter files the admin theme replaces: the dashboard page, its overview widget and view, and the list pages with tabs |
| `admin-theme/originals.sha256` | The SHA-256 of each of those files in Paymenter v1.5.9 |
| `tools/paywarr-admin-theme.sh` | Installs the above into Paymenter |
| `extensions/Servers/Paywarr/Admin/AdminTheme.php` | Puts the stylesheet and scripts in the admin's `<head>` |

`tools/paywarr-admin-theme.sh` checks the libraries against `SHA256SUMS`, and
replaces a Paymenter file only when it is Paymenter's own v1.5.9 file or
already the admin theme's. A file that was changed some other way is kept,
and the image build stops, so a newer Paymenter is never overwritten
blindly. It also adds one line to Paymenter's admin panel that loads the
files, also before the first Paywarr server exists.

The files are loaded with `?v=` and the first 12 characters of their SHA-256,
so a browser fetches them again only when their content changed.

## Changing the stylesheet

The theme's stylesheets (`css/app.css` and `css/v2.css`) are prebuilt against
Paymenter **v1.5.9**, with a content hash in their names. After a change,
rebuild them in a Paymenter checkout with the theme in `themes/paywarr`
(Node 22):

```bash
npm ci && npm run build paywarr
```

and copy `public/paywarr` back. The theme uses the default theme's JavaScript
(`public/default`), which a normal install has.

[← Paywarr](../README.md)
