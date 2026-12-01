#!/usr/bin/env bash
# Full test run. Must pass before any deploy.
#   bin/test-all.sh            all layers
#   bin/test-all.sh --fast     PHPUnit only
set -euo pipefail
cd "$(dirname "$0")/.."
status=0
step() { echo; echo "=== $1"; }

step "PHP $(php -r 'echo PHP_VERSION;') / SQLite $(php -r 'echo (new PDO("sqlite::memory:"))->query("select sqlite_version()")->fetchColumn();')"
step "Syntax check"
find src bin public tests -name '*.php' -print0 | xargs -0 -n1 -P4 php -l >/dev/null

step "PHPUnit (unit + in-process integration)"
vendor/bin/phpunit || status=1
[[ "${1:-}" == "--fast" ]] && exit $status

step "Crawler / bot test"
php tests/crawl.php || status=1

step "Apache / .htaccess checks (http://localhost:8081)"
tests/http/apache_test.sh | grep -v '^ok' || true
tests/http/apache_test.sh >/dev/null || status=1

if [[ -d node_modules/@playwright/test ]]; then
  step "Browser end-to-end (Playwright)"
  npx playwright test || status=1
else
  echo "SKIP e2e: run 'npm install' in site/ first"
fi

if mysql -e 'select 1' cosmocoffee >/dev/null 2>&1; then
  step "Import verification against the legacy MySQL (into a temp file)"
  tmp=$(mktemp -d)
  php bin/import_phpbb.php --out="$tmp/site.db" --verify 2>/dev/null | tail -25 || status=1
  rm -rf "$tmp"
fi

echo
[[ $status == 0 ]] && echo "ALL TESTS PASSED" || echo "SOME TESTS FAILED"
exit $status
