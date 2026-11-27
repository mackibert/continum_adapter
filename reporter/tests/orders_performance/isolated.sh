#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."
test_dir=$(mktemp -d /tmp/dhs-orders-performance.XXXXXX)
mariadb-install-db --no-defaults --datadir="$test_dir" --auth-root-authentication-method=normal --skip-test-db >"$test_dir/install.log" 2>&1
mariadbd --no-defaults --datadir="$test_dir" --socket="$test_dir/mysql.sock" --pid-file="$test_dir/mysql.pid" --skip-networking --log-error="$test_dir/server.log" &
test_pid=$!
trap 'kill -TERM "$test_pid" 2>/dev/null || true; wait "$test_pid" 2>/dev/null || true' EXIT
for attempt in {1..100}; do
    if mariadb --no-defaults --socket="$test_dir/mysql.sock" -u root -e 'SELECT 1' >/dev/null 2>&1; then break; fi
    sleep 0.1
done
mariadb --no-defaults --socket="$test_dir/mysql.sock" -u root -e 'CREATE DATABASE dhs_orders_performance_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
DHS_ORDERS_TEST_DSN="mysql:unix_socket=$test_dir/mysql.sock;dbname=dhs_orders_performance_test;charset=utf8mb4" php tests/orders_performance/run.php
