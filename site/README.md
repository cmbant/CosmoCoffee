# CosmoCoffee site

Standalone PHP 8.2 + SQLite replacement for the phpBB forum. Design and decisions: `../NEW_SITE_PLAN.md`.

## Layout

| Path | What |
|---|---|
| `public/` | Docroot: `index.php` (front controller), `.htaccess`, `robots.txt`, `assets/` |
| `src/App.php` | Container + request pipeline (`App::handle(Request): Response`, no globals) |
| `src/Routes.php` | All URLs, including the legacy phpBB redirects |
| `src/Controller/` | One controller per area (arXiv, bookmarks, clubs, forum, posting, account, admin, legacy...) |
| `src/Auth/` | Login tokens (`cc_login` cookie, sliding 400-day expiry), CSRF, password hashes incl. phpBB formats |
| `src/Text/` | BBCode renderer (only source of post HTML), s9e XML → BBCode converter |
| `src/Arxiv/` | arxiv.db queries, keyword matcher (port of `get_match_strings`/`print_relevant`), listing importer |
| `templates/` | Twig (autoescaped) |
| `migrations/` | `site.db` schema (numbered SQL, `PRAGMA user_version`) |
| `bin/` | `migrate.php`, `import_phpbb.php`, `arxiv_cron.php`, `daily_cron.php`, `expire_topics.php`, `clear_cache.php`, `make_arxiv_sample.sh`, `test-all.sh` |
| `var/` | (gitignored) `site.db`, `ratelimit.db`, `cache/`, `logs/`, `twig/`, `backups/` |

## Development (devcontainer)

```bash
cd site
composer install && npm install
php bin/import_phpbb.php --verify            # legacy MySQL -> var/site.db (dev uses config.dev.php)
chmod -R a+rwX var                           # Apache runs as www-data
# browse http://localhost:8081 (arXiv data: tests/fixtures/arxiv_sample.db, dates 2026-07-23..08-05;
#  legacy files: ../data/files, the old site's files/ folder)
```

`config.dev.php` is used when `config.php` is absent. Set `COSMO_ARXIV_DB` to use another arxiv.db.
Mail goes to Mailpit (http://localhost:8025).

## Tests

```bash
bin/test-all.sh          # everything: PHPUnit, crawler, Apache checks, Playwright, import --verify
bin/test-all.sh --fast   # PHPUnit only (= composer test)
```

- `tests/unit`: renderer (golden files + XSS corpus), keyword matcher vs legacy code, password hashes,
  login tokens (fake clock), CSRF, rate limiter, client IP, arXiv listing parser, router, PHP/SQLite versions.
- `tests/integration`: drives `App::handle()` on a temp copy of `tests/fixtures/site_sample.db`
  (routes, cache headers, no anonymous cookies, legacy redirects, auth flows, bookmarks, clubs, forum).
- `tests/crawl.php`: polite + rude anonymous crawl, DB unchanged by GETs, 429 under hammering.
- `tests/http/apache_test.sh`: `.htaccess` rules through Apache on :8081.
- `tests/e2e/`: Playwright (headless Chromium) on `php -S` + Mailpit; screenshots in `tests/e2e/artifacts/`.

Test users in `site_sample.db` (password `correct horse battery`): Test Admin, Test Moderator, Test User
(custom keywords, manages "Test Club", has a legacy phpBB cookie key `legacykey0123456789`), Test Argon,
Test Phpass, Test Combined, Test CP (legacy hash formats), Test Inactive, Test Banned, Test NoHash.
Regenerate with `php bin/import_phpbb.php --out=/tmp/x.db --sample`.

## Deploying to pair.com

Step-by-step setup, cutover and update instructions: `../NEW_SITE_PLAN.md` §12. In short: clone the
repo, `composer install --no-dev`, copy the old site's `files/` to `../data/files` and use its
`arxiv.db` as `../data/arxiv.db`, create `config.php` from `config.php.dist`, run
`bin/import_phpbb.php --verify`, point the domain at `site/public`, add the two cron jobs.
After each `git pull`: `php bin/migrate.php && php bin/clear_cache.php`.
