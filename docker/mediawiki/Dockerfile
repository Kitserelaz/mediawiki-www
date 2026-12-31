# syntax=docker/dockerfile:1.4
# Immutable multi-platform base digests and a dated Debian snapshot fix dependency resolution.
ARG PHP_IMAGE=php:8.5.4-fpm-bookworm
ARG CADDY_IMAGE=caddy:2.11.9-alpine@sha256:003a97808e781aa9f7e75cc2f43d34d461099031faf5e20faefb9f61126836f0
FROM ${PHP_IMAGE} AS php-runtime
ARG DEBIAN_SNAPSHOT=20261119T000000Z
RUN printf 'deb [check-valid-until=no] https://snapshot.debian.org/archive/debian/%s/ bookworm main\ndeb [check-valid-until=no] https://snapshot.debian.org/archive/debian/%s/ bookworm-updates main\ndeb [check-valid-until=no] https://snapshot.debian.org/archive/debian-security/%s/ bookworm-security main\n' "$DEBIAN_SNAPSHOT" "$DEBIAN_SNAPSHOT" "$DEBIAN_SNAPSHOT" > /etc/apt/sources.list \
    && rm -f /etc/apt/sources.list.d/debian.sources
ARG DEBIAN_FRONTEND=noninteractive

# Runtime tools; the extension installer manages its own build dependencies.
RUN apt-get update \
    && apt-get upgrade -y --no-install-recommends -o Dpkg::Options::="--force-confold" \
    && apt-get install -y --no-install-recommends \
       imagemagick ffmpeg lua5.1 zip unzip diffutils fonts-freefont-ttf \
       librsvg2-bin ghostscript graphviz ploticus curl ca-certificates \
       mariadb-client tini kakasi \
       poppler-utils djvulibre-bin libtiff-tools python3 python3-pygments \
       python3-aiohttp python3-redis p7zip-full zstd \
    && rm -rf /var/lib/apt/lists/*

# Keep the server's pinned extension installer.
COPY --from=mlocati/php-extension-installer:2.10.9 /usr/bin/install-php-extensions /usr/local/bin/
# mbstring and OPcache are already enabled in the pinned PHP base.
RUN install-php-extensions intl mysqli pdo_mysql gd zip gmp bcmath ldap exif calendar pcntl sockets
# Match the native PHP 8.5 extensions. Cache bundled extensions independently of PECL.
RUN install-php-extensions redis-6.3.0 memcached-3.4.0 apcu-5.1.28 \
    && printf 'apc.shm_size=128M\n' > /usr/local/etc/php/conf.d/farm-apcu.ini
# Phonos' default local speech engine.
RUN apt-get update && apt-get install -y --no-install-recommends espeak lame \
    && rm -rf /var/lib/apt/lists/*
FROM php-runtime AS php
WORKDIR /var/www/mediawiki
# Keep large dependency trees separate from frequently edited farm settings.
# Linked source layers are reusable across architectures and PHP dependency updates.
COPY --link mediawiki/vendor/ ./vendor/
COPY --link mediawiki/extensions/ ./extensions/
COPY --link mediawiki/skins/ ./skins/
COPY --link mediawiki/resources/ ./resources/
COPY --link mediawiki/languages/ ./languages/
COPY --link mediawiki/includes/ ./includes/
COPY --link mediawiki/maintenance/ ./maintenance/
COPY --link mediawiki/sql/ ./sql/
COPY --link mediawiki/ErrorPages/ ./ErrorPages/
COPY --link mediawiki/docs/ ./docs/
COPY --link mediawiki/*.php ./
COPY --link mediawiki/composer.json mediawiki/composer.local.json mediawiki/composer.lock mediawiki/README.md mediawiki/INSTALL mediawiki/UPGRADE mediawiki/FAQ mediawiki/COPYING mediawiki/CREDITS mediawiki/HISTORY mediawiki/SECURITY mediawiki/RELEASE-NOTES-1.47 ./
COPY --link docker/mediawiki/ /opt/farm/
COPY --link docker/mediawiki/custom-domain-fpm.conf /usr/local/etc/php-fpm.d/
COPY --link docker/mediawiki/private.php ./PrivateSettings.php
RUN mkdir -p docker images cw_cache cache /var/www/dumps /var/log/mediawiki \
    && ln -s /opt/farm docker/mediawiki \
    && chown -R www-data:www-data images cw_cache cache /var/www/dumps /var/log/mediawiki \
    && chmod +x /opt/farm/entrypoint.sh \
    && printf 'upload_max_filesize=100M\npost_max_size=110M\nmemory_limit=512M\nexpose_php=Off\n' > /usr/local/etc/php/conf.d/farm.ini
ENV MW_DOCKER=1 MW_INSTALL_PATH=/var/www/mediawiki
ARG SOURCE_REVISION=unknown
LABEL org.opencontainers.image.source="https://github.com/Kitserelaz/mediawiki-www" \
      org.opencontainers.image.revision="${SOURCE_REVISION}"
ENTRYPOINT ["tini", "--", "/opt/farm/entrypoint.sh"]
CMD ["php-fpm"]
FROM php AS assets
RUN python3 /opt/farm/export-assets.py
FROM ${CADDY_IMAGE} AS web
COPY --link --from=assets /opt/public/ /var/www/mediawiki/
COPY --link --from=php /var/www/mediawiki/index.php /var/www/mediawiki/api.php /var/www/mediawiki/load.php /var/www/mediawiki/rest.php /var/www/mediawiki/img_auth.php /var/www/mediawiki/thumb.php /var/www/mediawiki/thumb_handler.php /var/www/mediawiki/opensearch_desc.php /var/www/mediawiki/
ARG SOURCE_REVISION=unknown
LABEL org.opencontainers.image.source="https://github.com/Kitserelaz/mediawiki-www" \
      org.opencontainers.image.revision="${SOURCE_REVISION}"
