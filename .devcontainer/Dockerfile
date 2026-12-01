# PHP 8.2 to match production (pair.com: PHP 8.2.36, SQLite 3.37.2).
FROM php:8.2-apache

# Tools for analysis/migration work: sqlite3 CLI, MySQL client, Perl (legacy
# arxiv scripts), Python (data subsetting), ripgrep (Claude Code Grep),
# apache2-utils (ab, load tests), gcc/make/patchelf (SQLite build below).
RUN apt-get update && apt-get install -y --no-install-recommends \
        sudo git ripgrep less unzip curl ca-certificates \
        sqlite3 default-mysql-client \
        perl libdbi-perl libdbd-sqlite3-perl libwww-perl \
        python3 python3-venv \
        apache2-utils ssl-cert gcc make libc6-dev patchelf \
        libicu-dev libzip-dev libsqlite3-dev libpng-dev libjpeg62-turbo-dev libwebp-dev \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" mysqli pdo_mysql pdo_sqlite intl zip opcache gd \
    && rm -rf /var/lib/apt/lists/*

# Production SQLite: PHP (CLI and Apache module) is linked against SQLite 3.37.2,
# the version pair.com uses, so every test exercises production SQL behaviour.
# Installed in /opt and wired in via RUNPATH on PHP's own binaries only: replacing
# the system libsqlite3 would break Debian's sqlite3 CLI and Perl DBD::SQLite.
# /opt/sqlite-3.37.2/bin/sqlite3 is also linked as `sqlite3-prod`.
ARG SQLITE_PROD_VERSION=3370200
ARG SQLITE_PROD_SHA256=4089a8d9b467537b3f246f217b84cd76e00b1d1a971fe5aca1e30e230e46b2d8
RUN set -eux; \
    cd /tmp; \
    curl -fsSLO "https://www.sqlite.org/2022/sqlite-autoconf-${SQLITE_PROD_VERSION}.tar.gz"; \
    echo "${SQLITE_PROD_SHA256}  sqlite-autoconf-${SQLITE_PROD_VERSION}.tar.gz" | sha256sum -c -; \
    tar xzf "sqlite-autoconf-${SQLITE_PROD_VERSION}.tar.gz"; \
    cd "sqlite-autoconf-${SQLITE_PROD_VERSION}"; \
    CFLAGS="-O2 -DSQLITE_ENABLE_COLUMN_METADATA -DSQLITE_ENABLE_FTS3 -DSQLITE_ENABLE_FTS3_PARENTHESIS -DSQLITE_ENABLE_RTREE -DSQLITE_ENABLE_UNLOCK_NOTIFY -DSQLITE_ENABLE_DBSTAT_VTAB -DSQLITE_SECURE_DELETE" \
        ./configure --prefix=/opt/sqlite-3.37.2 --enable-fts5 --enable-json1 --disable-static; \
    make -j"$(nproc)"; make install; \
    cd /; rm -rf /tmp/sqlite-autoconf-*; \
    ln -s /opt/sqlite-3.37.2/bin/sqlite3 /usr/local/bin/sqlite3-prod; \
    for f in /usr/local/bin/php /usr/lib/apache2/modules/libphp.so /usr/local/lib/php/extensions/*/*.so; do \
        if ldd "$f" | grep -q libsqlite3; then patchelf --set-rpath /opt/sqlite-3.37.2/lib "$f"; fi; \
    done; \
    php -r '$v=(new PDO("sqlite::memory:"))->query("select sqlite_version()")->fetchColumn(); echo "PHP ",PHP_VERSION," SQLite $v\n"; exit($v==="3.37.2" && SQLite3::version()["versionString"]==="3.37.2" ? 0 : 1);'; \
    php -r '$p=new PDO("sqlite::memory:"); $p->exec("create virtual table f using fts5(x)"); $p->query("select json(\"{}\")");'; \
    sqlite3-prod --version

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY --from=ghcr.io/astral-sh/uv:latest /uv /uvx /bin/

# Apache: mod_rewrite/headers/expires for .htaccess.
#  - port 80 (host 8080): legacy phpBB site, docroot = repo root. Its .htaccess forces
#    HTTPS, so use port 443 (host 8443, self-signed "snakeoil" cert) to actually browse it.
#  - port 8081: new site, docroot = site/public. `Define COSMO_DEV` lets its .htaccess
#    skip the HTTPS redirect in dev (<IfDefine !COSMO_DEV>).
ENV APACHE_DOCUMENT_ROOT=/workspaces/CosmoCoffee
RUN a2enmod rewrite headers expires ssl \
    && a2ensite default-ssl \
    && sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && printf '<Directory ${APACHE_DOCUMENT_ROOT}>\n  AllowOverride All\n  Require all granted\n</Directory>\nServerName localhost\nDefine COSMO_DEV\n' \
        > /etc/apache2/conf-available/cosmocoffee.conf \
    && a2enconf cosmocoffee \
    && printf '%s\n' \
        'Listen 8081' \
        '<VirtualHost *:8081>' \
        '  DocumentRoot ${APACHE_DOCUMENT_ROOT}/site/public' \
        '  # Do not inherit the legacy repo-root .htaccess (HTTPS redirect, phpBB rules).' \
        '  <Directory ${APACHE_DOCUMENT_ROOT}>' \
        '    AllowOverride None' \
        '  </Directory>' \
        '  <Directory ${APACHE_DOCUMENT_ROOT}/site/public>' \
        '    AllowOverride All' \
        '    Require all granted' \
        '  </Directory>' \
        '  ErrorLog ${APACHE_LOG_DIR}/newsite-error.log' \
        '  CustomLog ${APACHE_LOG_DIR}/newsite-access.log combined' \
        '</VirtualHost>' \
        > /etc/apache2/sites-available/newsite.conf \
    && a2ensite newsite \
    && cp "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini" \
    && printf 'memory_limit=512M\nupload_max_filesize=32M\npost_max_size=32M\n' > "$PHP_INI_DIR/conf.d/zz-dev.ini"

# Non-root dev user (Claude Code refuses to run as root). Apache still starts as root.
ARG USERNAME=vscode
ARG USER_UID=1000
ARG USER_GID=$USER_UID
RUN groupadd --gid $USER_GID $USERNAME \
    && useradd --uid $USER_UID --gid $USER_GID -m -s /bin/bash $USERNAME \
    && usermod -aG www-data $USERNAME \
    && echo "$USERNAME ALL=(ALL) NOPASSWD:ALL" > /etc/sudoers.d/$USERNAME \
    && chmod 0440 /etc/sudoers.d/$USERNAME \
    && git config --system --add safe.directory '*' \
    && mkdir -p /home/$USERNAME/.codex \
    && chown -R $USERNAME:$USERNAME /home/$USERNAME/.codex
