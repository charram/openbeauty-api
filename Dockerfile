FROM php:8.4-fpm-bookworm

# Keep the existing PHP 8.4 line. composer.lock requires PHP >= 8.4.1.
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ca-certificates curl gosu nginx tini unzip libpq-dev libzip-dev \
    && docker-php-ext-install -j"$(nproc)" pdo_pgsql zip \
    && if ! php -r 'exit(extension_loaded("Zend OPcache") ? 0 : 1);'; then docker-php-ext-install opcache; fi \
    && php -r 'foreach (["ctype", "dom", "fileinfo", "filter", "hash", "iconv", "json", "libxml", "mbstring", "openssl", "pcre", "session", "simplexml", "sodium", "tokenizer", "pdo_pgsql", "zip", "Zend OPcache"] as $extension) { if (!extension_loaded($extension)) { fwrite(STDERR, "Missing PHP extension: ".$extension.PHP_EOL); exit(1); } }' \
    && rm -rf /var/lib/apt/lists/* /etc/nginx/sites-enabled/default \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
WORKDIR /app
# Allowlist application paths: Render also places secret files in the build
# context root, so a broad COPY could accidentally bake an arbitrary secret in.
COPY artisan composer.json composer.lock /app/
COPY app /app/app
COPY bootstrap /app/bootstrap
COPY config /app/config
COPY database /app/database
COPY public /app/public
COPY resources /app/resources
COPY routes /app/routes
COPY docker /app/docker

# No secrets, config cache, database or user uploads enter the build context.
# Composer keeps the lockfile unchanged; no database commands run at build time.
RUN mkdir -p storage/app/public storage/app/private storage/app/firebase \
        storage/framework/cache/data storage/framework/sessions \
        storage/framework/views storage/logs bootstrap/cache \
    && COMPOSER_ALLOW_SUPERUSER=1 composer install \
        --no-dev --prefer-dist --no-interaction --no-progress --optimize-autoloader \
    && composer check-platform-reqs --no-dev \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod -R u=rwX,g=rwX,o= storage bootstrap/cache

COPY docker/nginx.conf /etc/nginx/nginx.conf
COPY docker/php-fpm.conf /usr/local/etc/php-fpm.d/zz-openbeauty.conf
COPY docker/uploads.ini /usr/local/etc/php/conf.d/zz-openbeauty-uploads.ini
COPY docker/production.ini /usr/local/etc/php/conf.d/zzz-openbeauty-production.ini
COPY docker/entrypoint.sh /usr/local/bin/openbeauty-entrypoint
COPY docker/healthcheck.sh /usr/local/bin/openbeauty-healthcheck
ENV APP_ENV=production APP_DEBUG=false LOG_CHANNEL=stderr PORT=10000 PHP_FPM_MAX_CHILDREN=2
RUN chmod 0755 /usr/local/bin/openbeauty-entrypoint /usr/local/bin/openbeauty-healthcheck \
    && php-fpm --test

EXPOSE 10000
HEALTHCHECK --interval=30s --timeout=5s --start-period=60s --retries=3 \
    CMD ["/usr/local/bin/openbeauty-healthcheck"]
STOPSIGNAL SIGTERM
ENTRYPOINT ["/usr/bin/tini", "--", "/usr/local/bin/openbeauty-entrypoint"]
