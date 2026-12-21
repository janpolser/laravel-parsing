FROM node:24-bookworm-slim AS agent

RUN npm install --global --no-audit --no-fund @opencode/cli@2.6.3 \
    && opencode --version | grep -Fx 'opencode v2.6.3' \
    && npm cache clean --force
COPY configure.mjs run.sh /opt/agent/
WORKDIR /workspace
USER 1001:1001
ENTRYPOINT ["/bin/sh", "/opt/agent/run.sh"]

FROM php:8.4-cli-bookworm AS validator

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpng-dev libzip-dev \
    && docker-php-ext-install -j2 gd zip bcmath pcntl \
    && php -r 'foreach (["pdo_sqlite","mbstring","curl","dom","SimpleXML","xmlreader","xmlwriter","gd","zip"] as $ext) if (!extension_loaded($ext)) throw new Exception($ext);' \
    && rm -rf /var/lib/apt/lists/*
WORKDIR /workspace
USER 1001:1001
ENTRYPOINT ["php"]
