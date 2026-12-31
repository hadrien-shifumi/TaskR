# syntax=docker/dockerfile:1

# ---------------------------------------------------------------------------
# Stage 1: PHP dependencies (composer, no dev)
# ---------------------------------------------------------------------------
# Built on the builder's own platform, not the target's: the vendor tree is
# pure PHP whatever the architecture, and the release builds arm64 under
# QEMU — emulating a whole `composer install` buys nothing. Only the runtime
# stage below carries architecture-specific binaries (install-php-extensions).
FROM --platform=$BUILDPLATFORM composer:2 AS vendor

WORKDIR /app

COPY composer.json composer.lock ./
# setasign/fpdf 1.9 declares ext-gd as a hard requirement — the knowledge
# export merge builds on it (FPDI's Fpdi extends FpdfTpl, which extends
# \FPDF). The composer:2 image carries no GD and needs none: this stage
# only materialises pure-PHP files, and the runtime stage installs GD for
# real. Without the flag, composer install refuses the lock.
RUN composer install \
    --no-dev \
    --no-scripts \
    --no-interaction \
    --no-progress \
    --prefer-dist \
    --optimize-autoloader \
    --ignore-platform-req=ext-gd

# ---------------------------------------------------------------------------
# Stage 2: Frontend assets (Vite build)
# ---------------------------------------------------------------------------
# Same reason as the vendor stage: the build output is static files with no
# architecture. Building it on the target platform put `npm ci` under QEMU
# for arm64 — where it hung twice in a row (v0.5.0's release runs) until the
# job hit GitHub Actions' six-hour limit.
FROM --platform=$BUILDPLATFORM node:22-alpine AS assets

WORKDIR /app

COPY package.json package-lock.json ./
RUN npm ci

COPY vite.config.js tsconfig.json tailwind.config.js* postcss.config.js* components.json ./
COPY resources/ ./resources/
COPY public/ ./public/

RUN npm run build

# ---------------------------------------------------------------------------
# Stage 3: Runtime — FrankenPHP (worker mode via Octane)
# ---------------------------------------------------------------------------
# `1.13` floats on purpose: it follows FrankenPHP's patch releases (security
# fixes included) and every build re-resolves it. release.yml puts the
# version a build resolved to on its record, and smoke-tests it before
# publishing. A digest pin would freeze those fixes out until bumped by hand.
FROM dunglas/frankenphp:1.13-php8.5 AS app

# GD is not in the base image: WebpConverter and AppIconFactory (the
# images:webp command) call it directly, and setasign/fpdf declares it too.
RUN install-php-extensions \
    pcntl \
    intl \
    pdo_pgsql \
    pgsql \
    pdo_sqlite \
    zip \
    bcmath \
    gd \
    opcache

# The native sqlite-vector extension backs knowledge-base semantic search.
# Pinned release, never a floating tag, and the download's checksum is
# verified — a mismatch aborts the build. The base is Debian (glibc), so the
# plain glibc variants load (proven by loading the extension on both
# architectures, 1.2.0 returned by vector_version()); the musl ones do not
# apply. Each variant lands at the same fixed path, which ENV below hands to
# the application; SQLITE_VECTOR_BINARY stays overridable from the .env.
ARG SQLITE_VECTOR_VERSION=1.2.0
ARG SQLITE_VECTOR_AMD64_SHA256=c83c25788d86422f31939da9438d98ad4cdc14b44ed98cfa27de09e2cc1d34c5
ARG SQLITE_VECTOR_ARM64_SHA256=bebb5af55f7431ba8c83c12e851bebca82a25e3b5083cda75f8a7f1ae9287a02
ARG TARGETARCH

RUN case "${TARGETARCH}" in \
        amd64) VARIANT=linux-x86_64; SHA256="${SQLITE_VECTOR_AMD64_SHA256}" ;; \
        arm64) VARIANT=linux-arm64; SHA256="${SQLITE_VECTOR_ARM64_SHA256}" ;; \
        *) echo "Unsupported TARGETARCH: ${TARGETARCH}" >&2; exit 1 ;; \
    esac \
    && curl -fsSL -o /tmp/vector.tar.gz \
        "https://github.com/sqliteai/sqlite-vector/releases/download/${SQLITE_VECTOR_VERSION}/vector-${VARIANT}-${SQLITE_VECTOR_VERSION}.tar.gz" \
    && echo "${SHA256}  /tmp/vector.tar.gz" | sha256sum -c - \
    && tar -xzf /tmp/vector.tar.gz -C /tmp \
    && mv /tmp/vector.so /usr/local/lib/vector.so \
    && rm -f /tmp/vector.tar.gz

COPY --from=vendor /app/vendor/ /app/vendor/
COPY --from=assets /app/public/build/ /app/public/build/

# The build context feeds the stages above too, so the frontend tooling the
# assets stage compiles from is left out here instead: the runtime never
# reads it (the rest is kept out of the context by .dockerignore).
COPY --exclude=package-lock.json \
     --exclude=tsconfig.json \
     --exclude=vite.config.js \
     . /app

COPY --chmod=755 docker/entrypoint.sh docker/preflight.sh /usr/local/bin/
COPY docker/php.ini /usr/local/etc/php/conf.d/99-taskr.ini

RUN sed -i 's/^;clear_env = no/clear_env = no/' /usr/local/etc/php/fpm/php.ini 2>/dev/null || true

RUN mkdir -p /app/bootstrap/cache \
    && chown -R www-data:www-data /app/storage /app/bootstrap/cache

# Caddy's data directory: the embedded Mercure hub keeps its subscriptions
# database there (Bolt, $XDG_DATA_HOME/caddy/mercure.db). The base image
# points it at /data, which no deployment mounts — the storage volume is the
# one that survives container updates.
ENV XDG_DATA_HOME=/app/storage
# Activates the bundled vector extension by default (the application reads
# this exact variable); a deployment can override it from its .env.
ENV SQLITE_VECTOR_BINARY=/usr/local/lib/vector.so

EXPOSE 8080

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["php", "artisan", "octane:frankenphp", "--host=0.0.0.0", "--port=8080"]
