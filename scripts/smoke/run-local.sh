#!/usr/bin/env bash
# Serves this checkout with PHP's built-in web server and runs flows.php on it.
# The site must use a throwaway database: run `composer quickstart` first, or
# point it at a MySQL database whose name ends in "_smoke".
set -euo pipefail

cd "$(dirname "$0")/../../web"
port="${SMOKE_PORT:-8888}"
log="$(mktemp)"

php -S "127.0.0.1:$port" .ht.router.php >"$log" 2>&1 &
server=$!
trap 'kill "$server" 2>/dev/null || true; rm -f "$log"' EXIT
for _ in $(seq 20); do
  curl -s -o /dev/null "http://127.0.0.1:$port/robots.txt" && break
  sleep 0.5
done

if ! php ../scripts/smoke/flows.php "http://127.0.0.1:$port"; then
  grep -E 'Uncaught|Fatal' "$log" | tail -5 || true
  exit 1
fi
