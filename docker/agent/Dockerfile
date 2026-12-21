FROM node:24-bookworm-slim AS opencode

RUN npm install --global --no-audit --no-fund @opencode/cli@2.6.3 \
    && opencode --version | grep -Fx 'opencode v2.6.3' \
    && npm cache clean --force

# npm also installs binaries for other libc and CPU variants. Keep only the selected executable.
FROM node:24-bookworm-slim AS agent
COPY --from=opencode /usr/local/lib/node_modules/@opencode/cli/bin/opencode.exe /usr/local/bin/opencode
COPY --chmod=0555 configure.mjs run.sh /opt/agent/
WORKDIR /workspace
USER 1001:1001
RUN test -r /opt/agent/run.sh && test -r /opt/agent/configure.mjs \
    && HOME=/tmp opencode --version | grep -Fx 'opencode v2.6.3'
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
