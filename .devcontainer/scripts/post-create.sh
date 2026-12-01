#!/usr/bin/env bash
set -euo pipefail

# Copy only Git identity from the host config.
if [ -f /tmp/host-gitconfig ]; then
    name=$(git config --file /tmp/host-gitconfig --get user.name || true)
    email=$(git config --file /tmp/host-gitconfig --get user.email || true)
    [ -n "$name" ] && git config --global user.name "$name"
    [ -n "$email" ] && git config --global user.email "$email"
fi
if [ -z "$(git config --global user.name || true)" ]; then
    echo "NOTE: git user.name/user.email not set; configure them manually."
fi

# Convenience client config for the dev MySQL (local throwaway credentials).
# The client is MariaDB's; the MySQL 8 server has a self-signed cert, so skip SSL.
cat > ~/.my.cnf <<'EOF'
[client]
host=db
user=cosmo
password=cosmo
database=cosmocoffee
skip-ssl
EOF
chmod 600 ~/.my.cnf

# Docroot of the new site (port 8081); Apache warns if it is missing.
mkdir -p site/public

# Headless Chromium for Playwright end-to-end tests. Once site/package.json pins
# @playwright/test, its version is used; keep PLAYWRIGHT_VERSION in sync with it.
PLAYWRIGHT_VERSION=1.65.1
if [ -f site/package.json ]; then
    (cd site && npm ci) || echo "WARNING: npm ci in site/ failed"
    pw=(npx --prefix site playwright)
else
    pw=(npx -y "playwright@${PLAYWRIGHT_VERSION}")
fi
sudo env "PATH=$PATH" "${pw[@]}" install-deps chromium \
    && "${pw[@]}" install chromium \
    || echo "WARNING: Playwright/Chromium install failed; rerun .devcontainer/scripts/post-create.sh"

php -r 'echo "PHP ", PHP_VERSION, ", PDO SQLite ", (new PDO("sqlite::memory:"))->query("select sqlite_version()")->fetchColumn(), "\n";'
echo "sqlite3 CLI $(sqlite3 --version | cut -d' ' -f1), sqlite3-prod $(sqlite3-prod --version | cut -d' ' -f1)"
