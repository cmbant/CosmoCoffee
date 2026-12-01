#!/usr/bin/env bash
# HTTP checks through Apache (dev vhost on :8081, docroot site/public): .htaccess behaviour,
# denied files, bad-bot blocking, sid stripping, real 404s, security headers, MIME types.
set -u
BASE="${COSMO_HTTP_BASE:-http://localhost:8081}"
fail=0
check() { # check <expected status> <path> [curl args...]
  local want="$1" path="$2"; shift 2
  local got
  got=$(curl -s -o /dev/null -w '%{http_code}' "$@" "$BASE$path")
  if [[ "$got" != "$want" ]]; then echo "FAIL $path: expected $want, got $got"; fail=1; else echo "ok   $want $path"; fi
}
header() { # header <path> <regex>
  local path="$1" re="$2"
  if curl -s -D - -o /dev/null "$BASE$path" | grep -qiE "$re"; then echo "ok   header $re on $path"; else echo "FAIL header $re missing on $path"; fail=1; fi
}
noheader() {
  local path="$1" re="$2"
  if curl -s -D - -o /dev/null "$BASE$path" | grep -qiE "$re"; then echo "FAIL header $re present on $path"; fail=1; else echo "ok   no $re on $path"; fi
}

if ! curl -s -o /dev/null "$BASE/robots.txt"; then echo "SKIP: $BASE not reachable"; exit 0; fi

# Normal pages
check 200 /
check 200 /forums
check 200 /robots.txt
check 200 /assets/site.css
check 200 /favicon.ico
# Sensitive files are never served (docroot is public/, plus deny rules)
for p in /.git/config /.htaccess /.env /config.php /../config.php /composer.json /composer.lock /vendor/autoload.php \
         /var/site.db /site.db /backup.sql.gz /x.pem /index.php.bak /src/App.php /templates/base.html.twig /.user.ini; do
  code=$(curl -s -o /dev/null -w '%{http_code}' "$BASE$p")
  if [[ "$code" == "200" ]]; then echo "FAIL $p served (200)"; fail=1; else echo "ok   $code $p"; fi
done
check 404 /.well-known/nothing-here   # reachable (not blocked by the dotfile rule), just absent
# Bad bots blocked by .htaccess
check 403 / -A 'Mozilla/5.0 (compatible; SemrushBot/7)'
check 403 / -A 'AhrefsBot'
# sid stripped, legacy URLs redirect, garbage 404s
check 301 '/viewtopic.php?t=1&sid=0123456789abcdef'
check 301 '/forum/11?sid=abc'
check 404 /no/such/page
check 404 /topic/999999999
check 410 /cron.php
# Headers
header / '^x-content-type-options: nosniff'
header / '^content-security-policy:'
header / '^cache-control: public'
header / '^vary: Cookie'
noheader / '^set-cookie'
header /login '^set-cookie: cc_csrf=.*HttpOnly'
header /files/Antony_Lewis/nT.png '^content-type: image/png'
header /assets/site.css '^content-type: text/css'
exit $fail
