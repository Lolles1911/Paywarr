# Paywarr complete (Docker, Unraid)

The files for the image live here; the private image itself is built by the
**paywarr-seasons** repository (it adds Seasons).

One container with everything: **Paymenter** (v1.5.9) with **Paywarr**,
**Paywarr Stats**, **Paywarr Seasons** and the **WaffleHub theme**. The web
server, the queue and the scheduler all run inside it. The image is
**private** (Seasons is): `ghcr.io/lolles1911/paywarr-complete`.

## 1. Let Unraid read the private image (once)

1. On GitHub: **Settings → Developer settings → Personal access tokens →
   Tokens (classic) → Generate new token**. Tick only **read:packages**, no
   expiry (or a long one). Copy the token.
2. On Unraid: **Terminal** (top right), then:

   ```bash
   docker login ghcr.io -u Lolles1911
   ```

   Paste the token as the password. Unraid remembers it.

## 2. Add the container

1. Put the template on the USB stick, in the terminal:

   ```bash
   mkdir -p /boot/config/plugins/dockerMan/templates-user
   curl -fsSL https://raw.githubusercontent.com/Lolles1911/Paywarr/main/docker/paywarr-complete.xml \
     -o /boot/config/plugins/dockerMan/templates-user/my-Paywarr.xml
   ```

   (Or copy `docker/paywarr-complete.xml` there by hand.)
2. **Docker → Add Container → Template: Paywarr.**
3. Fill in **Address (APP_URL)**: the https address customers open, e.g.
   `https://wafflehub.net` (through your reverse proxy to the web port).
4. **Database**: leave **MariaDB host** empty for a built-in SQLite database,
   or give your MariaDB container's name or IP, the database, user and
   password (Show more settings).
5. **Apply.** The first start takes a minute (it makes the database).

## 3. The first admin

The container's icon → **Console**, then:

```bash
paywarr-admin
```

It asks for your name, email, password and role (choose **Admin**).

Then in Paymenter's admin:

- **Settings → Theme**: choose **wafflehub**.
- **Extensions**: turn on **Paywarr Stats** and **Paywarr Seasons**.
- **Servers → New**: extension **Wizarr**, then everything from Paywarr's
  own setup guide (`docs/setup.md` in the Paywarr repository).

## Moving the Paymenter you have now

Your customers, products and Paywarr's settings are in Paymenter's database;
the key that unlocks saved secrets is `APP_KEY` in Paymenter's `.env`.

1. **Stop** the old Paymenter.
2. **Database**:
   - Keep **MariaDB**: point the template's MariaDB fields at the database the
     old Paymenter used (same container is fine).
   - Or copy it to the new MariaDB with `mysqldump` and import it there.
3. **The key**: before the first start, put the old key in
   `/mnt/user/appdata/paywarr/var/.env`:

   ```
   APP_KEY=base64:...the line from the old .env...
   ```

   Without the same key, Paywarr's saved keys and tokens can't be read.
4. **Uploads**: copy the old `storage/app/public` into
   `/mnt/user/appdata/paywarr/public`.
5. Start the new container. It updates the database by itself. Log in with
   your old admin; your theme and extensions are already in the image.

## Updating

A new version of Paywarr, Stats, Seasons or the theme reaches the image when
it is built again: on GitHub, **paywarr-seasons → Actions → Docker (Paywarr
complete) → Run workflow** (it takes the newest releases), or a new Seasons
release. Then on Unraid: **Docker → Check for Updates → apply update**.
**Paywarr → Updates** shows what is newer and says how.

### Paymenter itself

The image stays on the Paymenter in `docker/Dockerfile` (now v1.5.9), the one
Paywarr was tested with; a new Paymenter never arrives by itself.

- **Every Monday** GitHub checks for a newer Paymenter
  (`.github/workflows/paymenter-check.yml`): it builds this image on it,
  starts it and clicks through Paymenter's and Paywarr's pages
  (`docker/smoke-test.sh`). Passed: the version goes into
  `paymenter-compat.json`. Failed: an issue in this repository says so.
- **Paywarr → Updates** shows the installed and the newest Paymenter, and
  "safe to update" once the check passed.
- **To update**: back up, then **Run workflow** as above with **Paymenter
  version** set (e.g. `v1.6.0`), and apply the update on Unraid. The database
  is brought up to date when the container starts. To go back, run it again
  with the old version (and restore the backup if the database changed).

The versions in the image are in the container's log at every start
("Paywarr: paywarr=… stats=… seasons=… theme=… paymenter=…").

## Backups

Keep `/mnt/user/appdata/paywarr` (the key, and the SQLite database when you
use it), and your MariaDB, if you use one. Paywarr → Backup also downloads
Paywarr's own data.

## Notes

- No Redis needed: sessions are kept in the database, so nobody is signed out
  by an update.
- The database password stays in the container's settings; it is never
  written to a file.
- Without IPv6 on the host, the container listens on IPv4 only by itself.
