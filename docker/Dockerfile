# syntax=docker/dockerfile:1
# Paywarr in Docker: Paymenter with Paywarr and Paywarr Stats in one image,
# with the web server, the queue and the scheduler inside.
#
# The build context is this repository (Paywarr Stats and Paywarr Seasons are
# in it). Anything in build/extras (extensions/, themes/, public/) is
# added too, for an image of your own with more extensions or a theme.
# .github/workflows/docker.yml builds and publishes the image on a release.
ARG PAYMENTER_VERSION=v1.5.9
FROM ghcr.io/paymenter/paymenter:${PAYMENTER_VERSION}

# Security fixes first: Alpine's packages, and the PHP packages in
# docker/php-security-updates.txt within the versions Paymenter allows.
# docker.yml passes the week as SECURITY_REFRESH, so this is done again weekly.
ARG SECURITY_REFRESH=none
COPY docker/php-security-updates.txt /tmp/php-security-updates.txt
RUN echo "Security fixes of ${SECURITY_REFRESH}" \
 && apk upgrade --no-cache \
 && packages="$(grep -v '^#' /tmp/php-security-updates.txt | xargs)" \
 && if [ -n "$packages" ]; then \
      cd /app && export COMPOSER_ALLOW_SUPERUSER=1 \
      && composer update $packages --with-all-dependencies --no-dev --no-interaction --no-progress --no-scripts \
      && composer dump-autoload --no-dev --optimize --no-scripts \
      && composer clear-cache; \
    fi \
 && rm /tmp/php-security-updates.txt

ARG PAYMENTER_VERSION
ARG PAYWARR_VERSION=dev
ARG EXTRAS=none
LABEL org.opencontainers.image.title="Paywarr" \
      org.opencontainers.image.description="Paymenter with Paywarr, Paywarr Stats, Paywarr Seasons, Paywarr Theme and Paywarr Admin Theme: subscriptions for Jellyfin, Emby, Plex and Silo" \
      org.opencontainers.image.source="https://github.com/Lolles1911/paywarr" \
      org.opencontainers.image.licenses="MIT" \
      org.opencontainers.image.version="${PAYWARR_VERSION}"

COPY --chown=nginx:nginx extensions/Servers/Paywarr /app/extensions/Servers/Wizarr
COPY tools/paymenter-server-label.sh tools/paymenter-dashboard-hook.sh tools/paymenter-product-form.sh tools/paymenter-config-options.sh tools/paymenter-customer-theme.sh tools/paymenter-auth-security.sh tools/paymenter-open-plans.sh /tmp/
RUN mv /app/extensions/Servers/Wizarr/Paywarr.php /app/extensions/Servers/Wizarr/Wizarr.php \
 && sh /tmp/paymenter-server-label.sh /app \
 && sh /tmp/paymenter-dashboard-hook.sh /app \
 && sh /tmp/paymenter-product-form.sh /app \
 && sh /tmp/paymenter-config-options.sh /app \
 && sh /tmp/paymenter-customer-theme.sh /app \
 && sh /tmp/paymenter-auth-security.sh /app \
 && sh /tmp/paymenter-open-plans.sh /app \
 && rm /tmp/paymenter-server-label.sh /tmp/paymenter-dashboard-hook.sh /tmp/paymenter-product-form.sh /tmp/paymenter-config-options.sh /tmp/paymenter-customer-theme.sh /tmp/paymenter-auth-security.sh /tmp/paymenter-open-plans.sh
# Paywarr Stats, Paywarr Seasons (install it under Extensions) and the Paywarr theme (choose it under Settings → Theme).
COPY --chown=nginx:nginx extensions/Others/PaywarrStats /app/extensions/Others/PaywarrStats
COPY --chown=nginx:nginx extensions/Others/PaywarrSeasons /app/extensions/Others/PaywarrSeasons
COPY --chown=nginx:nginx themes/paywarr /app/themes/paywarr
COPY --chown=nginx:nginx public/paywarr /app/public/paywarr
# Paywarr Admin Theme: its files, and the dashboard and list tabs where Paymenter's own files are unchanged.
COPY --chown=nginx:nginx public/paywarr-admin /app/public/paywarr-admin
COPY admin-theme /tmp/paywarr-admin-theme/admin-theme
COPY tools/paywarr-admin-theme.sh /tmp/paywarr-admin-theme/tools/
RUN ln -s /app/public /tmp/paywarr-admin-theme/public \
 && sh /tmp/paywarr-admin-theme/tools/paywarr-admin-theme.sh /app > /tmp/paywarr-admin-theme.log \
 && cat /tmp/paywarr-admin-theme.log \
 && grep -qx "Paywarr Admin Theme: installed." /tmp/paywarr-admin-theme.log \
 && ! grep -q "not Paymenter's own\|not in this Paymenter" /tmp/paywarr-admin-theme.log \
 && rm -rf /tmp/paywarr-admin-theme /tmp/paywarr-admin-theme.log
# Extras only when they are there (a bind mount, so a missing folder is no error).
RUN --mount=type=bind,source=build,target=/build \
    for part in extensions themes public; do \
      if [ -d "/build/extras/$part" ]; then cp -r "/build/extras/$part/." "/app/$part/"; fi; \
    done \
 && chown -R nginx:nginx /app/extensions /app/themes /app/public

RUN apk add --no-cache su-exec \
 # Paymenter puts its "defaults" back on every start: ours are among them.
 && for dir in /app/extensions/*/*; do \
      kind="$(basename "$(dirname "$dir")")"; name="$(basename "$dir")"; \
      [ -e "/app/extensions_default/$kind/$name" ] || { mkdir -p "/app/extensions_default/$kind" && cp -rp "$dir" "/app/extensions_default/$kind/"; }; \
    done \
 && rm -rf /app/extensions_default/Servers/Wizarr && cp -rp /app/extensions/Servers/Wizarr /app/extensions_default/Servers/Wizarr \
 && for dir in /app/themes/*; do [ -e "/app/themes_default/$(basename "$dir")" ] || cp -rp "$dir" /app/themes_default/; done \
 # The scheduler under supervisord (with the container's settings), as the web server's user; no cron.
 && : > /var/spool/cron/crontabs/root \
 && printf '\n[program:scheduler]\ncommand=/usr/local/bin/php /app/artisan schedule:work\nuser=nginx\nautostart=true\nautorestart=true\n' >> /etc/supervisord.conf \
 # Paywarr Stats ships with Paywarr: its version is the one in its own file.
 && stats="$(sed -n "s/^ *version: '\([0-9.]*\)',$/\1/p" /app/extensions/Others/PaywarrStats/PaywarrStats.php | head -1)" \
 && [ -n "$stats" ] \
 && printf '%s\n' "paywarr=${PAYWARR_VERSION}" "stats=v${stats}" "extras=${EXTRAS}" "paymenter=${PAYMENTER_VERSION}" > /app/paywarr-versions.txt

COPY docker/entrypoint.sh /usr/local/bin/paywarr-entrypoint
COPY docker/paywarr-admin.sh /usr/local/bin/paywarr-admin
COPY docker/paywarr-env.sh /usr/local/bin/paywarr-env
COPY docker/healthcheck.sh /usr/local/bin/paywarr-healthcheck
RUN chmod 755 /usr/local/bin/paywarr-entrypoint /usr/local/bin/paywarr-admin /usr/local/bin/paywarr-env /usr/local/bin/paywarr-healthcheck

# Sessions in the database (kept over updates); no Redis needed (set REDIS_HOST, CACHE_STORE=redis and SESSION_DRIVER=redis to use one).
ENV APP_ENV=production PAYMENTER_SKIP_DEFAULT=true SESSION_DRIVER=database CACHE_STORE=file QUEUE_CONNECTION=database
VOLUME ["/app/var", "/app/storage/app/public", "/app/storage/logs"]
EXPOSE 80
HEALTHCHECK --interval=60s --timeout=10s --start-period=120s CMD ["paywarr-healthcheck"]
ENTRYPOINT ["/bin/ash", "/usr/local/bin/paywarr-entrypoint"]
CMD ["supervisord", "-n", "-c", "/etc/supervisord.conf"]
