# GrowPay (Profess0rPay v2.0.3) on Render free web service.
#
# This repo is intentionally slim and text-only: the upstream app is
# cloned at image build time at a pinned tag/commit, then the GrowPay
# overlay in docker/ is applied on top. Nothing secret is in the image;
# database and admin credentials come from Render environment variables.
FROM php:8.3-apache

# Pinned upstream release. Bump both values together when upgrading.
ARG UPSTREAM_REPO=https://github.com/profess0r-null/profess0rpay.git
ARG UPSTREAM_TAG=v2.0.3
ARG UPSTREAM_COMMIT=9170853a4062b3794051ee1fab93ae1d02fd7ede

# PHP extensions the app checks/uses: pdo_mysql, mysqli, curl, gd (QR/images,
# Imagick fallback), mbstring, bcmath, zip. fileinfo, tokenizer, json,
# openssl, dom/xml are bundled with the base image.
# git + patch are build-time only (clone upstream, apply TLS patch).
RUN apt-get update && apt-get install -y --no-install-recommends \
        ca-certificates \
        git \
        patch \
        libcurl4-openssl-dev \
        libfreetype6-dev \
        libjpeg62-turbo-dev \
        libonig-dev \
        libpng-dev \
        libzip-dev \
        unzip \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" \
        bcmath curl gd mbstring mysqli pdo_mysql zip \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

# .htaccess in the app root does all routing (front controller) and blocks
# direct access to config/log/sql files, so AllowOverride must be on.
RUN a2enmod rewrite headers \
    && sed -i 's#<VirtualHost \*:80>#<VirtualHost *:${PORT}>#' /etc/apache2/sites-available/000-default.conf \
    && printf '<Directory /var/www/html>\n    AllowOverride All\n    Require all granted\n</Directory>\n' > /etc/apache2/conf-available/growpay.conf \
    && a2enconf growpay

# Sensible PHP settings for a payment page behind Render's HTTPS proxy
RUN { \
      echo 'display_errors = Off'; \
      echo 'log_errors = On'; \
      echo 'error_log = /dev/stderr'; \
      echo 'expose_php = Off'; \
      echo 'upload_max_filesize = 10M'; \
      echo 'post_max_size = 12M'; \
      echo 'memory_limit = 256M'; \
      echo 'session.cookie_httponly = On'; \
      echo 'session.cookie_samesite = Lax'; \
      echo 'session.use_strict_mode = On'; \
      echo 'date.timezone = UTC'; \
    } > /usr/local/etc/php/conf.d/growpay.ini

# GrowPay overlay (entrypoint, first-boot init, TLS patch, logo as base64
# text so this repo stays text-only and pushable from a phone-friendly flow)
COPY docker/ /tmp/growpay-overlay/

# Clone pinned upstream into the web root, verify the commit, apply the
# TLS patch (managed MySQL such as TiDB Cloud requires TLS), drop the
# GrowPay logo where the init script points the brand at, then clean up.
RUN cd / \
    && rm -rf /var/www/html \
    && git clone --depth 1 --branch "${UPSTREAM_TAG}" "${UPSTREAM_REPO}" /var/www/html \
    && cd /var/www/html \
    && test "$(git rev-parse HEAD)" = "${UPSTREAM_COMMIT}" \
    && patch -p1 < /tmp/growpay-overlay/pp-functions-tls.patch \
    && base64 -d /tmp/growpay-overlay/growpay-logo.png.b64 > assets/images/growpay-logo.png \
    && rm -rf .git pp-config.php \
    && cp /tmp/growpay-overlay/entrypoint.sh /usr/local/bin/growpay-entrypoint.sh \
    && cp /tmp/growpay-overlay/growpay-init.php /usr/local/bin/growpay-init.php \
    && rm -rf /tmp/growpay-overlay \
    && apt-get purge -y git patch && apt-get autoremove -y \
    && rm -rf /var/lib/apt/lists/*

# Writable at runtime: pp-config.php (written from env), uploads, tmp, logs.
# NOTE: Render free filesystem is ephemeral, uploads vanish on restart.
RUN chmod +x /usr/local/bin/growpay-entrypoint.sh \
    && mkdir -p /var/www/html/pp-media/storage /var/www/html/pp-content/tmp \
    && chown -R www-data:www-data /var/www/html

ENV PORT=10000
EXPOSE 10000
ENTRYPOINT ["/usr/local/bin/growpay-entrypoint.sh"]
