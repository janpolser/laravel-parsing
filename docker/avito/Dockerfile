FROM mcr.microsoft.com/playwright/python:v1.58.0-noble

RUN python -m pip install --no-cache-dir playwright==1.58.0

RUN apt-get update \
    && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
        php8.3-cli php8.3-pgsql php8.3-xml php8.3-mbstring php8.3-curl \
        php8.3-gd php8.3-zip php8.3-sqlite3 \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www
