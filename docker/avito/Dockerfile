FROM php:8.3-cli

RUN apt-get update \
    && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
        libpq-dev libzip-dev python3 python3-pip xvfb xauth \
    && docker-php-ext-install pdo_pgsql zip \
    && rm -rf /var/lib/apt/lists/*

ENV PLAYWRIGHT_BROWSERS_PATH=/ms-playwright

RUN python3 -m pip install --no-cache-dir --break-system-packages playwright==1.58.0 \
    && python3 -m playwright install --with-deps chromium \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www
