# Paywarr Seasons

A second extension in this repo (`extensions/Others/PaywarrSeasons`) that adds
seasonal effects to every page of the shop, and a Christmas calendar for
subscribers. It works with any theme.

## Turning it on

It is in the Docker image, and `install.sh` copies it into Paymenter. Then:

1. Admin → Extensions → **Install Extension** → Paywarr Seasons → **Install**.
2. Open it, choose the **Effect** (*Automatic, by date* is the default) and
   the **Amount**, turn on **Enabled** and save.

## The effects

| Effect | Automatic |
|---|---|
| ❄️ **Winter**: snow | 2 January to the end of February |
| 💖 **Valentine's Day**: hearts | 7 to 14 February |
| 🐣 **Easter**: eggs and chicks | Palm Sunday to Easter Monday |
| 🌸 **Spring**: blossom petals | March to May |
| 🦋 **Summer**: butterflies | June to August |
| 🍂 **Autumn**: falling leaves | September to November |
| 🎃 **Halloween**: bats, ghosts and pumpkins | 24 to 31 October |
| 🎄 **Christmas**: snow and stars | 1 to 30 December |
| 🎆 **New Year**: confetti and fireworks | 31 December and 1 January |

Dates follow the shop's time zone (Paymenter's own setting).

- **Light:** one transparent canvas over the page, with the device's own
  emoji. Nothing to download, and it pauses when the tab isn't visible.
- **Depth:** near flakes and leaves are bigger and faster, and move more when
  the page scrolls.
- **It settles:** snow drifts at the bottom of the screen, and leaves, petals,
  eggs, pumpkins and confetti land and stay.
- **A waffle sweeps up:** when enough has settled, a little waffle walks by
  with a broom, dressed for the season (and sets off a rocket at New Year).
- **Out of the way:** clicks go straight through, there are fewer particles on
  a phone, and visitors who ask their device for less motion never see it.
  A small button in the bottom left corner turns it off for that browser.
  The script is a file of its own that the browser keeps (its address
  changes with each new version), and it stops when Paymenter moves to a page
  where the effect doesn't show.

## Settings

| Setting | |
|---|---|
| **Effect** | *Automatic, by date*, *Off*, or one effect all year round |
| **Amount** | Calm, Normal or Lots |
| **Pages** | *Every page* (default), *Every page except paying* (cart, checkout, invoices, credit, payment methods, upgrades), or *The front page only* |
| **Let it settle at the bottom** | Snow drifts and things that land and stay (on by default) |
| **A waffle sweeps it up** | The waffle with the broom (on by default) |
| **Christmas calendar** | A door a day in December for subscribers (off by default) → [Christmas calendar](christmas-calendar.md) |
| **Let visitors turn it off** | The button in the bottom left corner (on by default) |

## Event cards

Paywarr → **Event cards** (in the *Events* tab): a card with a title, a few
words, an emoji and an optional button (a page in the shop such as
`/paywarr/help`, or an `https://` address, which opens in a new tab). Choose
**where** it shows: the shop (right under the top of the front page in
Paywarr's theme; where other themes show the front page's extras), the
customer's dashboard (where the Christmas calendar's card is), or both. It
shows from **Starts** to **Ends** in the shop's time zone and goes away by
itself. When several overlap, the one that started last shows. An event card
is for now; for news customers can find again, use Paywarr → What's new.

The list says whether each is *Planned*, *Showing now* or *Over*. **Copy**
makes the same card for another time (next year by default).

## Planned effects

Paywarr → **Effects**: an effect for a period, e.g. confetti on your birthday
or snow for a weekend, on the pages you choose (or the pages from the
settings). While it runs it wins over the **Effect** setting; afterwards the
setting is back by itself. The list shows what is planned and running, with
**Copy** for next year.

**Preview** shows a sample page at a phone's, a tablet's or a computer's
width with the effect a chosen date has (or one you pick) and the amount, and
says why that effect: planned, by date, or the setting. It also plays when
your own device asks for less motion or you turned the effect off. Only
admins can open it.

## Votes

Paywarr → **Votes**: a question with 2 to 6 answers, e.g. "Which costume
should the waffle wear?". While it runs it is on the dashboard of signed-in
customers; with **Only customers with an active subscription** only those
subscription can answer. Each customer votes once (also with several clicks
at the same moment) and sees what they voted. The result shows when the vote
has closed, for as many days as you choose (14 by default). The list shows the
votes so far; once someone has voted, only the times can be changed.

## Moving from the separate Paywarr Seasons repo

Nothing to do: the extension has the same folder and name, so its settings and
the calendar's doors are kept. Its version goes on from 1.3.0. Paywarr Seasons
is only made here now: 1.6.0 (in Paywarr 2.25.0) and later have everything from the
separate repo and more, so that repo and its image are no longer needed. A
calendar plan from before stays and is used for every year until a year gets
its own.

[← Paywarr](../README.md)
