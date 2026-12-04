# Christmas calendar

Customers open a door a day from 1 to 24 December. Behind each door is a small
gift: free days, free requests, a discount on the next invoice, a code for a
friend, or a greeting.

## Turning it on

Admin → Extensions → Paywarr Seasons → **Christmas calendar** (off by default).
It needs Paywarr. The doors are in the admin under **Paywarr: Offers and events
→ Christmas calendar**. There is a ready plan for all 24 doors, and **Edit**
changes one door. **Use the ready plan** puts the ready plan back. The page also
shows how many customers opened each door this year.

## Who and when

- Only customers with an **active Paywarr subscription that has been paid at
  least once** can open doors. Trials, free access, gift cards and request
  top-ups don't count. Other customers see the calendar, but its doors stay
  closed.
- Door N opens on **December N**. A missed door can still be opened until
  **December 31**. Dates follow the shop's time zone.
- Each door opens once per customer and year. Doors open one at a time per
  customer (a lock), so clicking twice doesn't give twice.
- Customers find it at `/christmas-calendar`, in the dashboard menu and as a
  card on the dashboard (in December).

## The gifts

| Gift | What happens |
|---|---|
| **Extra days** | The subscription that renews first renews N days later (Paywarr's "Give days", without the mail). |
| **Free requests** | N extra requests on the customer's request package, for 30 days (Paywarr 2.13.0 or newer). Without a request limit (or with an older Paywarr), the customer gets one free day instead. |
| **Discount on the next invoice** | N% off the next renewal of a Paywarr subscription, taken off by itself once. It lasts 60 days, or until a week after the next renewal if that is later. Discounts don't add up: the bigger one is kept. |
| **A code for a friend** | A one-time code `XMAS-XXXX-XXXX` with N% off a new Paywarr subscription's first period, valid 60 days. It is listed in Paywarr → Discount codes. |
| **A greeting** | Only the text. |

The door's text is what the customer sees when the door opens. What a customer
got is stored on the customer, in their properties: `seasons_calendar_<year>`
for the opened doors and `seasons_calendar_discount` for a discount waiting.
The plan is stored in Paymenter's properties table (`paywarr-seasons`,
`calendar-plan`).

[← Paywarr Seasons](seasons.md)
