# CosmoCoffee devcontainer

Matches production (pair.com): **PHP 8.2** with **SQLite 3.37.2** inside PHP.

| URL (host) | What |
|---|---|
| https://localhost:8443 | Legacy phpBB site (repo root; self-signed cert). http://localhost:8080 only redirects to HTTPS |
| http://localhost:8081 | New site (`site/public`); legacy `.htaccess` is not inherited; `Define COSMO_DEV` is set |
| http://localhost:8025 | Mailpit: all dev mail (SMTP `mailpit:1025` from the app; REST API `/api/v1/messages`) |
| localhost:3308 | MySQL (`COSMO_DB_HOST_PORT`) |

Host ports can be changed with `COSMO_LEGACY_HOST_PORT`, `COSMO_LEGACY_TLS_HOST_PORT`,
`COSMO_SITE_HOST_PORT`, `COSMO_MAIL_HOST_PORT`, `COSMO_DB_HOST_PORT`.

- DB: MySQL 8.0 (`db` service), seeded once from `cosmocoffee_new.sql.gz` (legacy phpBB dump,
  the source for the new-site importer). `mysql` in the terminal connects with no arguments
  (`~/.my.cnf`, `skip-ssl`). Re-seed: `docker volume rm cosmocoffee-devcontainer_dbdata`, then
  rebuild.
- SQLite: PHP (CLI and Apache) uses SQLite 3.37.2 from `/opt/sqlite-3.37.2`, linked into PHP only
  (RUNPATH), so tests see production SQL behaviour. `sqlite3-prod` is the matching CLI; plain
  `sqlite3` (and Perl DBD::SQLite) use Debian's newer system SQLite.
- Headless browser: Playwright Chromium, installed by `scripts/post-create.sh`
  (`PLAYWRIGHT_VERSION` there; keep it equal to `@playwright/test` in `site/package.json`).
- Tools: sqlite3, sqlite3-prod, mysql client, composer, node/npx, uv/python3, perl, ripgrep, ab.
- Claude Code and Codex reuse host logins (`~/.claude`, `~/.claude.json`, `~/.codex/auth.json`);
  other Codex state lives in the `cosmocoffee-codex` volume.

## arxiv test data

The full arxiv.db (~4 GB) is not needed for development. Build a small fixture
(read-only access to the source; nothing is copied or unpacked):

    tools/make_arxiv_sample.sh data/arxiv.db tests/fixtures/arxiv_sample.db 10

The fixture is committed, so this only needs re-running to refresh it.
