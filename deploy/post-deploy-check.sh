#!/usr/bin/env bash
# Quick checks after a deploy.   APP_URL=https://api.example.com ./deploy/post-deploy-check.sh
set -uo pipefail
URL="${APP_URL:?Set APP_URL, for example APP_URL=https://api.example.com}"
fail=0
ok()  { echo "  ok    $1"; }
bad() { echo "  FAIL  $1"; fail=1; }

code() { curl -s -o /dev/null -w "%{http_code}" "$@"; }

[ "$(code "$URL/up")" = "200" ] && ok "health check /up" || bad "health check /up"
[ "$(code "$URL/api/v1/plans" -H 'Accept: application/json')" = "200" ] && ok "public endpoint /api/v1/plans" || bad "public endpoint /api/v1/plans"
[ "$(code "$URL/api/v1/auth/me" -H 'Accept: application/json')" = "401" ] && ok "private endpoint refuses a guest (401)" || bad "private endpoint should answer 401"

body="$(curl -s "$URL/api/v1/nothing-here")"
echo "$body" | grep -q '"code":"not_found"' && ok "errors are JSON with a code" || bad "404 is not the JSON format"
echo "$body" | grep -q '"debug"' && bad "debug details are visible: set APP_DEBUG=false" || ok "no debug details in errors"

curl -sI "$URL/api/v1/plans" | grep -qi '^x-request-id:' && ok "X-Request-Id header present" || bad "X-Request-Id header missing"

for f in .env .git/config composer.json storage/logs/laravel.log; do
  c="$(code "$URL/$f")"
  { [ "$c" = "404" ] || [ "$c" = "403" ]; } && ok "/$f is not downloadable ($c)" || bad "/$f is reachable ($c)"
done

curl -sI "$URL/api/v1/plans" -H 'Origin: https://evil.example' | grep -qi '^access-control-allow-origin:' && bad "CORS allows a foreign website" || ok "CORS refuses a foreign website"

[ "$fail" = "0" ] && echo "All checks passed." || { echo "Some checks failed."; exit 1; }
