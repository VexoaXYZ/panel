#!/usr/bin/env bash
# proof-serve: boot a throwaway panel with sample data so `proof shot` and `proof record` can capture
# real, signed-in pages on any box (buildbox, the VPS, a Mac), no browser login or real machine needed.
#
#   scripts/proof-serve.sh [seed.php ...] [--port 8000]
#
# It installs what is missing (composer deps, node deps, built assets, .env, app key), rebuilds a
# fresh SQLite database, runs scripts/proof-seed.php (user 1 "proof@example.com", workspace "acme"),
# then each seed file you pass, in order, inside `php artisan tinker`. A seed file is plain PHP with
# the app booted: create the machines, apps, jobs or samples your screen needs, and look the base
# records up with User::find(1) and Workspace::where('slug', 'acme')->first().
#
# Then it serves on localhost:<port> and prints the URL to shoot. /__dev/login/{id}?to=<path> is the
# panel's local-only sign-in route, so the capture lands signed in on <path>:
#
#   proof shot "http://localhost:8000/__dev/login/1?to=/acme" --widths 390,1440
#
# Run it again to reset. The database lives in /tmp, never touches .env's DB, and the server is
# replaced on each run; stop it with `kill -- -$(cat /tmp/serveros-proof-<port>.pid)`.
set -euo pipefail

cd "$(dirname "$0")/.."
port=8000
seeds=()
while [ $# -gt 0 ]; do
  case "$1" in
    --port) port="$2"; shift 2 ;;
    *) [ -f "$1" ] || { echo "proof-serve: no such seed file: $1" >&2; exit 1; }
       seeds+=("$(cd "$(dirname "$1")" && pwd)/$(basename "$1")"); shift ;;
  esac
done

export PATH="$HOME/.bun/bin:$PATH"
# Pages are routed on APP_DOMAIN only, so everything goes through localhost, never 127.0.0.1.
export APP_ENV=local APP_DEBUG=true APP_DOMAIN=localhost APP_URL="http://localhost:$port"
export DB_CONNECTION=sqlite DB_DATABASE="/tmp/serveros-proof-$port.sqlite"
pidfile="/tmp/serveros-proof-$port.pid"
log="/tmp/serveros-proof-$port.log"

[ -f .env ] || cp .env.example .env
[ -d vendor ] || composer install --no-interaction --quiet
grep -q '^APP_KEY=base64:' .env || php artisan key:generate --quiet
if [ ! -f public/build/manifest.json ]; then
  [ -d node_modules ] || bun install --silent
  bun run build >/dev/null
fi

# setsid made the server its own process group, so this also ends its PHP_CLI_SERVER_WORKERS.
[ -f "$pidfile" ] && kill -- "-$(cat "$pidfile")" 2>/dev/null || true
rm -f "$pidfile"
# Something still answering here is not ours to kill, and a new server could not bind the port.
for _ in 1 2 3 4 5; do curl -s -o /dev/null "http://localhost:$port/" || break; sleep 1; done
if curl -s -o /dev/null "http://localhost:$port/"; then
  echo "proof-serve: port $port is taken by another process; pick another with --port" >&2; exit 1
fi
rm -f "$DB_DATABASE" && touch "$DB_DATABASE"
php artisan migrate --force --quiet </dev/null
# The empty-array guard keeps macOS's bash 3.2 happy under set -u.
for seed in scripts/proof-seed.php ${seeds[@]+"${seeds[@]}"}; do
  [ "$seed" = scripts/proof-seed.php ] && seed="$PWD/$seed"
  out=$(php artisan tinker --execute="require '$seed';" </dev/null 2>&1) || { echo "$out" >&2; exit 1; }
  if echo "$out" | grep -qiE '(Exception|Error)\b'; then echo "proof-serve: $seed failed:" >&2; echo "$out" >&2; exit 1; fi
done

# Not `artisan serve`: it hands its server only an allowlist of env vars, which drops DB_DATABASE,
# so the panel would read .env's database instead of the seeded one. PHP's own server inherits
# the environment, and Laravel's dotenv never overrides a variable that is already set.
export PHP_CLI_SERVER_WORKERS=4
# Laravel's router script finds the app from the working directory, so it runs from public/. setsid
# may fork, so $! is not the server: the new session's shell writes its own pid (the group id).
# macOS has no setsid command, so Perl's POSIX::setsid stands in there.
detach() { if command -v setsid >/dev/null; then setsid "$@"; else perl -MPOSIX -e 'POSIX::setsid(); exec @ARGV or die "exec: $!"' "$@"; fi; }
(cd public && detach nohup bash -c 'echo $$ >"$1"; exec php -S "127.0.0.1:$2" ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php' _ "$pidfile" "$port" >"$log" 2>&1 </dev/null &)
for _ in $(seq 1 30); do
  code=$(curl -s -o /dev/null -w '%{http_code}' "http://localhost:$port/login" || true)
  [ "$code" = 200 ] && break
  sleep 1
done
[ "$code" = 200 ] || { echo "proof-serve: panel did not answer on :$port (last $code), see $log" >&2; exit 1; }

echo "panel ready on http://localhost:$port (log $log)"
echo "signed in as user 1, workspace acme:"
echo "  proof shot \"http://localhost:$port/__dev/login/1?to=/acme\" --widths 390,1440"
