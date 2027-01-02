#!/usr/bin/env bash
# Development helpers with their own MariaDB (port 3307). The system's database is not touched.
# It lives in the folder for temporary files, the only place where MariaDB may write on Ubuntu without further setup.
#   bin/dev.sh db                       start the database (creates it the first time)
#   bin/dev.sh stop                     stop the database
#   bin/dev.sh migration                generate another migration after changing entities, rebuild the test database
#   bin/dev.sh check                    tests, static analysis and interface, all at once
#   bin/dev.sh demo team planning       reset the demo data: solo|team|ten and planning|running|closing
#   bin/dev.sh serve [port]             preview, on port 8099 by default
#   bin/dev.sh run <command …>          any command with this database, e.g. run php bin/phpunit --filter TaskTest
set -euo pipefail
cd "$(dirname "$0")/.."
# A second copy of the directory (git worktree) uses its own port and database: DEV_DB_PORT=3308
port="${DEV_DB_PORT:-3307}"
dir="${TMPDIR:-/tmp}/my-workspace-dev-$(id -u)"
[ "$port" = 3307 ] || dir="$dir-$port"
export DATABASE_URL="mysql://workspace:workspace@127.0.0.1:$port/workspace?serverVersion=11.8.6-MariaDB&charset=utf8mb4"
sql() { mariadb --no-defaults -uroot -S "$dir/s.sock" "$@"; }

start() {
  mkdir -p -m 700 "$dir"
  if mariadb-admin --no-defaults -uroot -S "$dir/s.sock" ping > /dev/null 2>&1; then return; fi
  local new=0
  if [ ! -d "$dir/data/mysql" ]; then
    new=1
    mariadb-install-db --no-defaults --datadir="$dir/data" --auth-root-authentication-method=normal --skip-test-db > "$dir/log" 2>&1 || { tail -5 "$dir/log" >&2; exit 1; }
  fi
  PATH="$PATH:/usr/sbin" nohup mariadbd --no-defaults --datadir="$dir/data" --socket="$dir/s.sock" --port="$port" --bind-address=127.0.0.1 --pid-file="$dir/pid" >> "$dir/log" 2>&1 &
  for _ in $(seq 50); do mariadb-admin --no-defaults -uroot -S "$dir/s.sock" ping > /dev/null 2>&1 && break; sleep 0.2; done
  if [ $new = 1 ]; then
    sql -e "CREATE USER 'workspace'@'127.0.0.1' IDENTIFIED BY 'workspace'; CREATE USER 'workspace'@'localhost' IDENTIFIED BY 'workspace'; GRANT ALL ON *.* TO 'workspace'@'127.0.0.1'; GRANT ALL ON *.* TO 'workspace'@'localhost'"
    tests_fresh
  fi
}
fresh() {
  sql -e "DROP DATABASE IF EXISTS $1; CREATE DATABASE $1 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
  APP_ENV="$2" php bin/console doctrine:migrations:migrate -n -q
}
# One database per part of the tests, so that all can run at the same time
parts="rest calendar operations setup mail sending"
tests_fresh() {
  fresh workspace_test test
  for p in $parts; do TEST_TOKEN="_$p" fresh "workspace_test_$p" test; done
}

case "${1:-}" in
  db) start; echo "Running on port $port." ;;
  stop) mariadb-admin --no-defaults -uroot -S "$dir/s.sock" shutdown ;;
  migration)
    start
    rm -rf var/cache/test
    # Published migrations stay unchanged: anything new becomes another migration
    fresh workspace_test test
    APP_ENV=test php bin/console doctrine:migrations:diff -n --formatted
    tests_fresh
    APP_ENV=test php bin/console doctrine:schema:validate
    ;;
  check)
    start
    pids=()
    for p in $parts; do TEST_TOKEN="_$p" php bin/phpunit --do-not-cache-result --testsuite "$p" > "$dir/tests-$p" 2>&1 & pids+=($!); done
    vendor/bin/phpstan analyse --no-progress --error-format=raw > "$dir/phpstan" 2>&1 & pids+=($!)
    npm run build > "$dir/build" 2>&1 & pids+=($!)
    ok=0
    for i in "${pids[@]}"; do wait "$i" || ok=1; done
    for p in $parts; do echo "== $p"; grep -v '^/\|^$\|fwrite(): Send' "$dir/tests-$p" | tail -40; done; tail -10 "$dir/phpstan"; grep -i 'error\|built' "$dir/build" || true
    exit $ok
    ;;
  demo) start; fresh workspace dev; APP_ENV=dev php bin/console workspace:demo "${2:-team}" "${3:-planning}" ;;
  serve) start; APP_ENV=dev PHP_CLI_SERVER_WORKERS=4 exec php -d variables_order=EGPCS -S "127.0.0.1:${2:-8099}" -t public bin/dev-router.php ;;
  run) shift; start; exec "$@" ;;
  *) sed -n '2,10p' "$0"; exit 1 ;;
esac
