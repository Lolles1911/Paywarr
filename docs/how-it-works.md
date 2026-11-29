# How it works

Paymenter decides **when** (paid, overdue, cancelled); Paywarr turns that into
access on Jellyfin, Emby, Plex or Silo through a direct connection.

```
Customer buys a subscription in Paymenter ──pays via PayPal/Stripe──▶ invoice paid
        │
        ▼
Paymenter calls Paywarr to prepare the invitation for each media server
        │
        ▼
"Service activated" email with the link  +  a button in the customer's client area
```

## Who does what

Paywarr handles access when the subscription changes.

| Happens in Paymenter | The extension |
|---|---|
| First invoice paid | Creates a one-time invitation per media server (Plex, Jellyfin, Emby or Silo); the links go into the email and the client area |
| Renewal paid on time | Nothing. Paymenter just moves the due date and the user carries on |
| Invoice overdue (default: 2 days) | Disables the user. If the link was never used, it is revoked |
| Paid while suspended | Re-enables the same user, or sends a new invitation if that isn't possible |
| Cancelled, or unpaid for too long (default: 14 days) | Deletes the user and the invitation |
| The customer let the link expire | Button in the client area: "Get a new invitation link" |
| Right after payment | Box at the bottom of every page: "Your access is ready – Create your user" ([more](customers.md#your-access-is-ready)) |
| The customer forgot their password | Button in the client area: "Reset password" ([more](customers.md#forgotten-login)) |
| Suspension/cancellation failed (media server unreachable) | Retried every hour until it goes through ([more](running.md#safety-net-failed-suspensions)) |
| The product requires Discord | Only members of your Discord server can buy ([more](discord.md)) |
| The shop is Discord-only | Only members can see categories, products and the cart ([more](discord.md#shop-for-discord-members-only)) |
| Subscription active / ended | The customer gets / loses a Discord role, e.g. "Paid user" or "Trial" |
| The "Seerr" add-on bought / ended | The customer gets / loses access to Seerr (requests) |
| Trial ended | The user is disabled; if the customer buys, the same user is re-enabled ([more](subscriptions.md#trials)) |
| You delete the customer in Paymenter | Access is removed everywhere first; otherwise the customer isn't deleted |
| You refund an invoice in full | The access it paid for is suspended ([more](subscriptions.md#refunds)) |
| A customer leaves your Discord | A warning, then the access is paused until they come back ([more](discord.md#customers-who-leave-the-discord)) |
