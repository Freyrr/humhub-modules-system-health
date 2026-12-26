#!/bin/bash
# Runs the HumHub-bound tests (unit and functional) in Docker, with the
# official HumHub 1.19 image (which ships Codeception and the core test
# suite) and a database container for the humhub_test database: MariaDB 11
# by default, MySQL 8.4 with DB_ENGINE=mysql — HumHub supports both, and
# they differ (information_schema statistics, reserved words).
#
# Usage, from the module root:
#   bash tests/bin/run-humhub-tests.sh [unit|functional|compatibility] [--keep]
#   DB_ENGINE=mysql bash tests/bin/run-humhub-tests.sh unit
#   HUMHUB_IMAGE=humhub/humhub:experimental-nightly \
#       bash tests/bin/run-humhub-tests.sh compatibility
#
# "compatibility" is the part of the unit suite to run first on another
# version of HumHub: what the module needs from the core
# (CoreCompatibilityTest).
#
# Run one suite at a time: parallel runs share the same database. Runs with
# different CONTAINER_PREFIX have containers of their own.
#
# --keep leaves the two containers running for faster later runs; they are
# reused when they exist.
set -euo pipefail

SUITE="${1:-}"
KEEP="${2:-}"
[ "$SUITE" = "--keep" ] && { KEEP="--keep"; SUITE=""; }
RUN="$SUITE"
[ "$SUITE" != "compatibility" ] || RUN="unit CoreCompatibilityTest"
MODULE_DIR="$(cd "$(dirname "$0")/../.." && pwd)"
# Another prefix keeps a run apart from the others: two versions of HumHub
# or two modules can be tested at the same time.
# The default carries the id of the module: the sibling modules of the
# author run the same kind of containers, and must never take these.
PREFIX="${CONTAINER_PREFIX:-system-health-test}"
DB="$PREFIX-db-${DB_ENGINE:-mariadb}"
APP="$PREFIX-humhub-${DB_ENGINE:-mariadb}"
IMAGE="${HUMHUB_IMAGE:-humhub/humhub:1.19.5}"
if [ "${DB_ENGINE:-mariadb}" = "mysql" ]; then
    DB_IMAGE=mysql:8.4
    DB_ENV="-e MYSQL_ROOT_PASSWORD=root -e MYSQL_DATABASE=humhub_test"
    DB_CLI=mysql
else
    DB_IMAGE=mariadb:11
    DB_ENV="-e MARIADB_ROOT_PASSWORD=root -e MARIADB_DATABASE=humhub_test"
    DB_CLI=mariadb
fi

# Containers left by another run are reused only when they run the HumHub
# asked for, serve this module and their install is complete: a run stopped
# during the setup leaves a half installed database whose tests all fail on
# missing tables. One query, compared exactly: the module enabled, the last
# table of the core there.
installed() {
    [ "$(docker inspect -f '{{.Config.Image}}' "$APP" 2>/dev/null)" = "$IMAGE" ] || return 1
    docker exec "$APP" sh -c "test -d '$ROOT/protected/modules/system-health/tests'" > /dev/null 2>&1 \
        && [ "$(docker exec "$DB" "$DB_CLI" -h127.0.0.1 -uroot -proot humhub_test -N -e "SELECT
            (SELECT COUNT(*) FROM module_enabled WHERE module_id='system-health') + 0 * (SELECT COUNT(*) FROM live)" 2>/dev/null)" = 1 ]
}
# HumHub is in /opt/humhub up to 1.19, in /app from 1.20.
ROOT="$(MSYS_NO_PATHCONV=1 docker run --rm --entrypoint sh "$IMAGE" -c 'for d in /opt/humhub /app; do [ -f "$d/protected/yii" ] && echo "$d" && break; done')"
[ -n "$ROOT" ] || { echo "No HumHub found in $IMAGE." >&2; exit 1; }
# The module is copied, not mounted: on Windows and macOS every file read
# through a mount is slow, and a suite reads thousands. Copied at every run,
# so a reused container always tests the current code.
copy_module() {
    tar -C "$MODULE_DIR" --exclude=./.git --exclude='./*.zip' --exclude=./tests/codeception/_output -cf - . \
        | MSYS_NO_PATHCONV=1 docker exec -i "$APP" sh -c 'D="$0/protected/modules/system-health"
            rm -rf "$D" && mkdir -p "$D/tests/codeception/_output" && tar -xf - --no-same-owner -C "$D"' "$ROOT"
}
if docker inspect "$DB" > /dev/null 2>&1 && ! installed; then
    echo "Containers $DB/$APP are incomplete or serve another module or another HumHub: recreating them." >&2
    docker rm -f "$APP" "$DB" > /dev/null 2>&1 || true
fi

if ! docker inspect "$DB" > /dev/null 2>&1; then
    # A setup that fails leaves nothing behind to be reused.
    trap 'docker rm -f "$APP" "$DB" > /dev/null 2>&1 || true' ERR
    # shellcheck disable=SC2086
    # The data stays in memory: faster, and nothing is left on the disk.
    MSYS_NO_PATHCONV=1 docker run -d --name "$DB" --tmpfs /var/lib/mysql $DB_ENV "$DB_IMAGE" \
        --character-set-server=utf8mb4 --collation-server=utf8mb4_unicode_ci > /dev/null
    # The test configuration of HumHub connects to 127.0.0.1: the app
    # container shares the network of the database container.
    MSYS_NO_PATHCONV=1 docker run -d --name "$APP" --network "container:$DB" \
        -e HUMHUB_PATH="$ROOT" \
        --entrypoint sleep "$IMAGE" infinity > /dev/null
    copy_module
    # Over TCP, as HumHub connects: during its initialisation the image runs
    # a temporary server reachable only through the socket, then restarts
    # it — a check on the socket would pass too early.
    until docker exec "$DB" "$DB_CLI" -h127.0.0.1 -uroot -proot humhub_test -e 'select 1' > /dev/null 2>&1; do sleep 2; done
    # The image entrypoint, replaced here, would initialise /data.
    MSYS_NO_PATHCONV=1 docker exec "$APP" sh -c '
        set -e
        cd "$0"
        mkdir -p /data/themes /data/assets /data/uploads /data/config assets/tests uploads/tests
        [ ! -d public ] || mkdir -p public/assets/tests public/uploads/tests
        php protected/humhub/tests/codeception/bin/yii migrate/up --includeModuleMigrations=1 --interactive=0 > /dev/null
        php protected/humhub/tests/codeception/bin/yii installer/auto > /dev/null
        cd protected/humhub/tests && php ../../vendor/bin/codecept build > /dev/null' "$ROOT"
    # The tables of HumHub have the collation of the server
    # (utf8mb4_unicode_ci). The database gets another default collation
    # before the module is enabled: its tables must still take the one of
    # the "user" table (MigrationTest checks it).
    docker exec "$DB" "$DB_CLI" -uroot -proot -e 'ALTER DATABASE humhub_test COLLATE utf8mb4_general_ci'
    # Runs the module migrations and marks it enabled for every suite.
    MSYS_NO_PATHCONV=1 docker exec "$APP" sh -c 'cd "$0" && php protected/humhub/tests/codeception/bin/yii module/enable system-health > /dev/null' "$ROOT"
    installed || { echo "The setup of the test containers is incomplete." >&2; false; }
    trap - ERR
fi

copy_module
docker exec "$APP" sh -c "cd $ROOT/protected/modules/system-health/tests \
    && php $ROOT/protected/vendor/bin/codecept build > /dev/null \
    && php -d 'error_reporting=E_ALL & ~E_DEPRECATED' $ROOT/protected/vendor/bin/codecept run $RUN" || status=$?

if [ "$KEEP" != "--keep" ]; then
    docker rm -f "$APP" "$DB" > /dev/null
fi
exit "${status:-0}"
