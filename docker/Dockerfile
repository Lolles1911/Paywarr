# syntax=docker/dockerfile:1
# Paywarr, complete: Paymenter with Paywarr, Paywarr Stats, the WaffleHub
# theme and (when given) Paywarr Seasons, in one image, for Unraid.
#
# The build context is this repository with the other parts in build/:
#   build/stats   Paywarr Stats (its repository)
#   build/theme   the WaffleHub theme (its repository)
#   build/seasons Paywarr Seasons (optional; private, so only in the private image)
# The private image is built by paywarr-seasons (Actions → Docker); the weekly
# Paymenter check here builds it without Seasons (.github/workflows/paymenter-check.yml).
ARG PAYMENTER_VERSION=v1.5.9
FROM ghcr.io/paymenter/paymenter:${PAYMENTER_VERSION}

ARG PAYMENTER_VERSION
ARG PAYWARR_VERSION=dev
ARG STATS_VERSION=dev
ARG SEASONS_VERSION=none
ARG THEME_VERSION=dev
LABEL org.opencontainers.image.title="Paywarr (complete)" \
      org.opencontainers.image.description="Paymenter with Paywarr, Paywarr Stats, Paywarr Seasons and the WaffleHub theme" \
      org.opencontainers.image.source="https://github.com/Lolles1911/paywarr" \
      org.opencontainers.image.version="${PAYWARR_VERSION}"

COPY --chown=nginx:nginx extensions/Servers/Wizarr /app/extensions/Servers/Wizarr
COPY --chown=nginx:nginx build/stats/extensions/Others/PaywarrStats /app/extensions/Others/PaywarrStats
COPY --chown=nginx:nginx build/theme/themes/wafflehub /app/themes/wafflehub
COPY --chown=nginx:nginx build/theme/public/wafflehub /app/public/wafflehub
COPY --chown=nginx:nginx build/theme/public/wafflehub-art /app/public/wafflehub-art
# Seasons only when it is there (a bind mount, so a missing folder is no error).
RUN --mount=type=bind,source=build,target=/build \
    if [ -d /build/seasons/extensions/Others/PaywarrSeasons ]; then \
      cp -r /build/seasons/extensions/Others/PaywarrSeasons /app/extensions/Others/PaywarrSeasons \
      && chown -R nginx:nginx /app/extensions/Others/PaywarrSeasons; \
    fi

RUN apk add --no-cache su-exec \
 # Paymenter puts its "defaults" back on every start: ours are among them.
 && cp -rp /app/extensions/Servers/Wizarr /app/extensions_default/Servers/Wizarr \
 && cp -rp /app/extensions/Others/PaywarrStats /app/extensions_default/Others/ \
 && { [ ! -d /app/extensions/Others/PaywarrSeasons ] || cp -rp /app/extensions/Others/PaywarrSeasons /app/extensions_default/Others/; } \
 && cp -rp /app/themes/wafflehub /app/themes_default/wafflehub \
 # The scheduler under supervisord (with the container's settings), as the web server's user; no cron.
 && : > /var/spool/cron/crontabs/root \
 && printf '\n[program:scheduler]\ncommand=/usr/local/bin/php /app/artisan schedule:work\nuser=nginx\nautostart=true\nautorestart=true\n' >> /etc/supervisord.conf \
 && printf '%s\n' "paywarr=${PAYWARR_VERSION}" "stats=${STATS_VERSION}" "seasons=${SEASONS_VERSION}" "theme=${THEME_VERSION}" "paymenter=${PAYMENTER_VERSION}" > /app/paywarr-versions.txt

COPY docker/entrypoint.sh /usr/local/bin/paywarr-entrypoint
COPY docker/paywarr-admin.sh /usr/local/bin/paywarr-admin
COPY docker/paywarr-env.sh /usr/local/bin/paywarr-env
RUN chmod 755 /usr/local/bin/paywarr-entrypoint /usr/local/bin/paywarr-admin /usr/local/bin/paywarr-env

# Sessions in the database (kept over updates); no Redis needed (set REDIS_HOST, CACHE_STORE=redis and SESSION_DRIVER=redis to use one).
ENV APP_ENV=production PAYMENTER_SKIP_DEFAULT=true SESSION_DRIVER=database CACHE_STORE=file QUEUE_CONNECTION=database
VOLUME ["/app/var", "/app/storage/app/public", "/app/storage/logs"]
EXPOSE 80
HEALTHCHECK --interval=60s --timeout=10s --start-period=120s CMD wget -q -O /dev/null http://127.0.0.1/ || wget -q -O /dev/null http://127.0.0.1/status || exit 1
ENTRYPOINT ["/bin/ash", "/usr/local/bin/paywarr-entrypoint"]
CMD ["supervisord", "-n", "-c", "/etc/supervisord.conf"]
