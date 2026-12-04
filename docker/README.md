# Paywarr in Docker

One container with **Paymenter**, **Paywarr**, **Paywarr Stats**,
**[Paywarr Seasons](../docs/seasons.md)**, **[Paywarr Theme and Paywarr Admin
Theme](../docs/theme.md)**. The web
server, the queue and the scheduler all run inside it, and the database is
built in (SQLite) unless you give it your MariaDB.

The public image is `ghcr.io/lolles1911/paywarr:latest`. To stay on a specific
release, use its version tag, such as `ghcr.io/lolles1911/paywarr:v2.11.0`.

## Unraid

1. **Add the template** (once). Open the **Terminal** (top right) and paste:

   ```bash
   curl -fsSL https://raw.githubusercontent.com/Lolles1911/paywarr/main/docker/paywarr.xml \
     -o /boot/config/plugins/dockerMan/templates-user/my-Paywarr.xml
   ```

2. **Docker → Add Container → Template: Paywarr.** Fill in
   **Address (APP_URL)**, the https address your customers will open (your
   reverse proxy points it at the web port, **8095** by default). Leave
   **MariaDB host** empty to use the built-in database. **Apply.** The first
   start takes a minute.
3. **Make yourself admin.** The container's icon → **Console**, then:

   ```bash
   paywarr-admin
   ```

   It asks for your name, email and password (choose the **Admin** role).

Open the public HTTPS address and sign in. Set your time zone under
**Admin → Settings → General**, then use **Add a media server** on the admin
dashboard. Choose Plex, Jellyfin, Emby or Silo, save the connection and
create a product. See [Setting up Paywarr](../docs/setup.md#set-up-in-paymenter).

## docker compose

```yaml
services:
  paywarr:
    image: ghcr.io/lolles1911/paywarr:latest
    restart: unless-stopped
    ports:
      - "8095:80"
    environment:
      APP_URL: https://shop.example.com   # the address customers open
      SITE_NAME: My shop
    volumes:
      - ./var:/app/var                    # the key, and the database
      - ./public:/app/storage/app/public  # uploads
      - ./logs:/app/storage/logs
```

`docker compose up -d`, then `docker compose exec paywarr paywarr-admin`.

To use MariaDB instead of the built-in database, add `DB_HOST`, `DB_PORT`
(3306), `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD`.

## Updating

Every Paywarr release gets a new image by itself, and so does a new Paywarr
Stats, and a new Paymenter once Paywarr has been checked with it (below).
Once a week the image is also built again with the newest security fixes of
its system packages and of the PHP packages in `docker/php-security-updates.txt`;
an image with a known critical vulnerability that has a fix is not published.
**Paywarr → Updates** shows when there is one.

- Unraid: **Docker → Check for Updates → apply update**.
- docker compose: `docker compose pull && docker compose up -d`.

The database is brought up to date when the container starts. Back up first
(below).

Before an image is published, GitHub tests it on a fresh installation and
recreates a container running `latest` with the candidate image. The upgrade
test checks admin login, an encrypted value, an upload and a mounted custom
theme. It also restores the pre-upgrade backup with the previous image.

### Paymenter itself

The image only moves to a new Paymenter after Paywarr was checked with it:
every Monday GitHub builds the image on the newest Paymenter, starts it and
clicks through Paymenter's and Paywarr's pages. Passed, the next image has it
and **Paywarr → Updates** says "safe to update". Failed, the image stays on the
Paymenter it has until Paywarr is fixed.

## Moving a Paymenter you already have

Your customers, products and Paywarr's settings are in Paymenter's database;
the key that unlocks saved secrets is `APP_KEY` in Paymenter's `.env`.

1. **Stop** the old Paymenter.
2. **Database**: point the container's MariaDB settings at the database the
   old Paymenter used (or copy it with `mysqldump` to a new one).
3. **The key**: before the first start, put the old key in `var/.env`
   (`/mnt/user/appdata/paywarr/var/.env` on Unraid):

   ```
   APP_KEY=base64:...the line from the old .env...
   ```

   Without the same key, Paywarr's saved keys and tokens can't be read.
4. **Uploads**: copy the old `storage/app/public` into the uploads folder.
5. Start the container. It updates the database by itself; sign in with your
   old admin.

## Backups

For SQLite, stop the container and copy the folders mounted at `/app/var`
and `/app/storage/app/public` together. The first folder contains the database
and its encryption key. Also copy any separately mounted theme files and
built assets. For MariaDB, take a database backup in addition to those files.
**Paywarr → Backup** also downloads Paywarr's own data.

To roll back, stop the container. In Unraid's **Repository** field or the
Compose file, select the previous version tag. Restore the matching pre-update
files into fresh appdata folders and point the container's mounts at them.
For MariaDB, restore the pre-update dump into a separate database and point the
container at that database. Start the container and verify the old admin login,
uploads and customer pages before sending traffic to it.

## Your own image

To add more extensions or a theme, build `docker/Dockerfile` with them in
`build/extras/` (as `extensions/…`, `themes/…`, `public/…`) and Paywarr Stats
in `build/stats/`; `.github/workflows/docker.yml` shows how.

Paywarr Theme and Paywarr Admin Theme are built into the image: nothing to
mount or copy. For another theme maintained outside the image, keep the theme files mounted at
`/app/themes/<name>` and its built assets mounted at `/app/public/<name>`
across container updates. Keep the same name in Paymenter's theme setting.

## Notes

- No Redis needed: sessions are kept in the database, so nobody is signed out
  by an update.
- The database password stays in the container's settings; it is never
  written to a file.
- Without IPv6 on the host, the container listens on IPv4 only by itself.
