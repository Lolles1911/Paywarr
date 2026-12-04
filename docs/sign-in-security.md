# Sign-in and session security (2.11.1)

What went wrong, what Paywarr 2.11.1 changes in Paymenter's sign-in, and how
to upgrade and go back.

## The problem

After some time, the **Admin** link disappeared from the user menu and
`/admin` answered **403 Forbidden**, although the admin role was still in the
database. The browser was signed in as **another account** (an ordinary
customer with the same email address in another case), and
`user_sessions` showed that account.

## Root cause

Two things in Paymenter 1.5.9 together:

1. **A "remember me" cookie of another account took over the sign-in.**
   Paymenter's `ResolveUserSession` middleware reads the sign-in token from
   the session. A sign-in without "remember me" expires after 2 hours without
   activity (`SESSION_LIFETIME`). Then the middleware takes the token in the
   `paymenter_remember` cookie instead, and calls `Auth::login()` with **that
   token's user**, even when another account is signed in. Signing in without
   "remember me" never removed an older cookie, and social sign-in (Discord,
   Google, GitHub) always remembers for 30 days. So a browser that once signed
   in to the customer account with "remember me" was switched to it as soon
   as the admin's own sign-in had been idle for 2 hours.

   Reproduced with the 2.11.0 image (`docker/auth-test.cjs`, "THE BUG"): the
   admin's session became the customer's. With 2.11.1 the browser is signed
   out instead, and signs in again as the admin.

2. **Email addresses were compared exactly.** On SQLite, `lolle@lolle.net`
   and `Lolle@lolle.net` are different, so registration, the account page and
   the `app:user:create` command let a second account have the same address in
   another case, and the sign-in form took whichever matched the case typed.
   On MariaDB/MySQL the column is case-insensitive, so the second account
   couldn't be made there, but a sign-in can't tell such a pair apart either.

Not a cause, but fixed with it: impersonation ended on `/admin/*`, not on
`/admin` itself, so the dashboard could open as the impersonated customer and
answer 403.

## What 2.11.1 changes

Paywarr replaces three Paymenter classes through Laravel's container (no
Paymenter file is edited apart from one line in `bootstrap/providers.php`),
in `extensions/Servers/Paywarr/Security`:

| | |
|---|---|
| `ResolveUserSession` | A token, from the session or the cookie, only continues the account that is signed in. A token of another account signs the browser out (logged as a warning with both user IDs), and never switches. A sign-in by "remember me" gets a new session ID. A token of a deleted user is removed. |
| `Logout` | Also deletes the "remember me" token this browser holds, and ends impersonation. |
| `ImpersonateMiddleware` | Ends impersonation on `/admin` and on `/admin/*`. |

And:

- **After every sign-in** (password, two-factor, social, Discord):
  impersonation ends; an older "remember me" token of the browser is deleted,
  and its cookie too unless this sign-in remembers.
- **Email addresses** are trimmed and kept in lower case when an account is
  made or its address changes (registration, account page, admin, API,
  `app:user:create`, social and Discord sign-in), and an address can't be given
  to a second account in any case. The sign-in, "forgot password",
  registration and account forms read addresses without regard to case, on
  SQLite and MariaDB alike. The database's unique index on `users.email`
  stops two registrations at the same moment.
- **Accounts that already share an address** apart from case are never
  merged, deleted or changed, and their roles, subscriptions, orders, invoices
  and payments stay as they are. The exact stored address signs in to its own
  account; any other case is refused (as a failed sign-in, logged). They are
  listed under **Paywarr → Checks** and by `php artisan paywarr:emails`.

The fixes are turned on by `SecurityServiceProvider`, which the Docker image
and `install.sh` add to Paymenter's `bootstrap/providers.php`
(`tools/paymenter-auth-security.sh`; the build stops if that isn't possible
in a Paymenter version). The extension's `boot()` turns them on too.

## Upgrading

Docker (Unraid): back up `/mnt/user/appdata/paywarr` (or your `var` folder),
then apply the update. At start the container runs
`php artisan paywarr:emails --fix`: it puts every address that is **not** in a
conflict in lower case and lists the conflicts. Your `APP_KEY`, the SQLite
database in `/app/var`, uploads, themes, Paywarr Stats and every setting stay
as they are. Nothing else in the database changes, and there are no schema
migrations.

Without Docker: `git pull` and `bash install.sh /opt/paymenter` as usual, then
`php artisan paywarr:emails --fix` as the web server's user.

Everyone who is signed in stays signed in. A browser holding another
account's "remember me" cookie is signed out once and signs in again.

### Accounts that share an address

**Paywarr → Checks** (or `php artisan paywarr:emails`) lists them. Give one
of each pair another address in **Admin → Users** (for example the customer
account `Lolle@lolle.net` → `lolle+old@lolle.net`), then run
`php artisan paywarr:emails` again. Until then, each signs in with its exact
stored address only. If the admin can't sign in, change the other account
from the container's console:

```bash
php artisan tinker --execute='\App\Models\User::where("email", "Lolle@lolle.net")->update(["email" => "lolle+old@lolle.net"]);'
```

## Going back

Pull the previous image, `ghcr.io/lolles1911/paywarr:v2.11.0`, with the same
volumes (on Unraid: edit the container's Repository to that tag). 2.11.1 made
no schema change, so 2.11.0 runs on the same database; addresses stay in lower
case, which 2.11.0 handles. The sign-in fixes are then gone again. To go back
to the exact state before the update, restore the backup of `var` (and your
MariaDB) taken before it.

## Tests

`docker/auth-test.sh IMAGE [sqlite|mariadb]` starts the image and checks, by
HTTP status and by the account that is actually signed in: admin and
customer sign-in, addresses in other cases, duplicate registration, changing
to another account's address, existing pairs, the old "remember me" cookie
(the bug), remember me, signing in and out repeatedly, switching accounts,
impersonation on `/admin` and `/admin/*`, and a container restart.
`docker/upgrade-test.sh` checks an upgrade from the previous image with an
existing pair of accounts, and the restore. Both run before an image is
published, and on pull requests that touch the image or these fixes.
