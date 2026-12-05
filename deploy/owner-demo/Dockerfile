FROM php:8.4-apache
RUN apt-get update && apt-get install -y --no-install-recommends \
    libicu-dev libonig-dev libsodium-dev libxml2-dev libcurl4-openssl-dev \
    ca-certificates git unzip \
    && docker-php-ext-install pdo_mysql intl mbstring sodium simplexml dom curl \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
WORKDIR /app
COPY composer.json composer.lock /app/
RUN composer install --no-dev --no-interaction --prefer-dist --no-scripts --no-autoloader
# Copy application sources explicitly. Existing installation files never enter the image.
COPY app/ /app/app/
COPY database/ /app/database/
COPY public/ /app/public/
COPY views/ /app/views/
COPY bin/ /app/bin/
COPY bootstrap.php .env.example /app/
COPY config/password-blocklist.txt /app/config/
COPY config/*.example.env /app/config/
COPY config/payment-qr/ /app/config/payment-qr/
COPY deploy/lan/apache.conf deploy/lan/entrypoint.sh /app/deploy/lan/
COPY deploy/owner-demo/Profile.php deploy/owner-demo/profile-cli.php /app/deploy/owner-demo/
RUN composer dump-autoload --no-dev --classmap-authoritative \
    && printf '%s\n' 'expose_php=Off' 'display_errors=Off' 'log_errors=On' 'session.use_strict_mode=1' > /usr/local/etc/php/conf.d/ecipoms.ini \
    && rm -f /etc/apache2/sites-enabled/* \
    && : > /etc/apache2/ports.conf \
    && cp deploy/lan/apache.conf /etc/apache2/sites-enabled/ecipoms.conf \
    && chmod +x /app/deploy/lan/entrypoint.sh \
    && apache2ctl -t
ENV ECIPOMS_CONFIG=/run/ecipoms/app.env
EXPOSE 8080
ENTRYPOINT ["/app/deploy/lan/entrypoint.sh"]
CMD ["apache2-foreground"]
