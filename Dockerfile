# Development convenience only. Pin reviewed image digests before a real release.
FROM php:8.4-cli
RUN apt-get update && apt-get install -y --no-install-recommends \
    libicu-dev libonig-dev libsodium-dev libffi-dev libxml2-dev libcurl4-openssl-dev libsqlite3-0 ca-certificates git unzip \
    && docker-php-ext-install pdo_mysql intl mbstring sodium ffi simplexml dom curl \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
WORKDIR /app
ENV ECIPOMS_DOCKER=1
EXPOSE 8080
CMD ["php", "-S", "0.0.0.0:8080", "-t", "public", "public/router.php"]
