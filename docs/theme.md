# The Paywarr theme

A dark, streaming-style theme for Paymenter in this repo (`themes/paywarr`,
with its built stylesheet in `public/paywarr`): frosted-glass panels, a
violet-to-pink accent, and a wall of posters behind the front page and the
sign-in pages. It is in the Docker image, and `install.sh` copies it into
Paymenter.

Select it under **Admin → Settings → Theme → `paywarr` → Save**.

## What it changes

It builds on Paymenter's default theme: every page that is not in
`themes/paywarr/views` comes from the default theme, so the cart, checkout,
client area and invoices work as before, with the theme's look from the
stylesheet.

- **Colours:** dark only, one accent pair (violet to pink).
- **Font:** Space Grotesk, served from your own server.
- **Front page:** the headline over the poster wall, "How to get started" in
  three steps, and the subscriptions as cards.
- **Sign-in pages:** a glass card over the poster wall.
- **Product page:** the product on the left, the price and "Add to cart" on
  the right.
- **Discord:** the register page has the `auth.register` hook for "Create an
  account with Discord", and the front page hides the subscriptions while
  the shop is closed to non-members.
- **Logo:** a neutral play mark until you upload your own under
  **Settings → General**.

## Settings

Under **Admin → Settings → Theme**, with Paywarr selected:

- **Front page texts:** label, headline, text (Markdown) and button. Empty =
  the default text in the visitor's language (English and Danish included).
  The shop's name in the headline gets the accent gradient.
- **Poster wall images:** one image address per line. Empty = the posters
  Paywarr shows visitors when **Show the selection to visitors** is on (from
  your media server); without either, there is no wall.
- **"How to get started"** can be turned off.
- **Moving light in the background** can be turned off.
- **Colours:** the accent, text, borders and backgrounds.

## Moving from WaffleHub

The theme was called WaffleHub. When the container starts (or
`php artisan paywarr:theme-check` runs), a shop that chose WaffleHub is
switched to the Paywarr theme by itself, and its theme settings (texts,
poster images, colours) are copied over. The waffle logo and the waffle
posters are not included: upload a logo under Settings → General, and set
poster images or turn on "Show the selection to visitors".

## Changing the stylesheet

The stylesheet is prebuilt against Paymenter **v1.5.9**. After adding Tailwind
classes, rebuild it in a Paymenter checkout with the theme in `themes/paywarr`
(Node 22):

```bash
npm ci && npm run build paywarr
```

and copy `public/paywarr` back. The theme uses the default theme's JavaScript
(`public/default`), which a normal install has.

[← Paywarr](../README.md)
