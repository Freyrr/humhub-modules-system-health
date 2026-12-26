#!/bin/bash
# Updates a real HumHub from the published versions of the module to the
# code of this directory, the way the Marketplace does, and checks that
# nothing is lost and that everything works afterwards: settings, history,
# state of the checks, notifications waiting in the queue, no error and no
# warning logged by the update, cron, daily run, the unit and functional
# suites of this directory on the updated database, structure of the
# tables, uninstallation.
#
# Usage, from the module root:
#   bash tests/bin/run-upgrade-test.sh                 # from every published version
#   bash tests/bin/run-upgrade-test.sh v1.0.3          # from the given tags
#   DB_ENGINE=mysql bash tests/bin/run-upgrade-test.sh
#
# A new version of HumHub:
#   HUMHUB_IMAGE=humhub/humhub:1.20.0 bash tests/bin/run-upgrade-test.sh
#       the module is updated on that version
#   HUMHUB_FROM_IMAGE=humhub/humhub:1.19.6 HUMHUB_IMAGE=humhub/humhub:1.20.0 \
#       bash tests/bin/run-upgrade-test.sh v1.0.3
#       HumHub is updated too, under the installed module
#
# Every case has its own containers (system-health-upgrade-*), removed at
# the end; JOBS of them run at the same time (2). The database is in memory:
# nothing stays on disk. It is called as in the test configuration of
# HumHub, humhub_test: the suites run on it after the update (SUITES=0
# leaves them out). tests/bin/run-humhub-matrix.sh runs this on both engines
# and with HumHub updated too.
set -euo pipefail

cd "$(dirname "$0")/../.."
# Git Bash on Windows: keep container paths as they are.
export MSYS_NO_PATHCONV=1

TO_IMAGE="${HUMHUB_IMAGE:-humhub/humhub:1.19.6}"
FROM_IMAGE="${HUMHUB_FROM_IMAGE:-$TO_IMAGE}"
ENGINE="${DB_ENGINE:-mariadb}"
JOBS="${JOBS:-2}"
LOGS="$(mktemp -d)"

FROM=("$@")
if [ "${#FROM[@]}" -eq 0 ]; then
    while read -r tag; do FROM+=("$tag"); done < <(git tag -l 'v[0-9]*' --sort=v:refname)
fi
[ "${#FROM[@]}" -gt 0 ] || { echo "No published version: fetch the tags (git fetch --tags)." >&2; exit 1; }

one_case() {
    # Not local: the trap runs after the function, in the same subshell.
    tag="$1"
    db="system-health-upgrade-$ENGINE-$tag-$$-db"; app="${db%-db}-app"; data="${db%-db}-data"
    trap 'docker rm -f -v "$app" "$db" > /dev/null 2>&1; docker volume rm "$data" > /dev/null 2>&1' EXIT
    git rev-parse -q --verify "$tag^{commit}" > /dev/null || { echo "FAILED: no tag $tag"; return 1; }

    if [ "$ENGINE" = "mysql" ]; then
        docker run -d --name "$db" --tmpfs /var/lib/mysql -e MYSQL_ROOT_PASSWORD=root -e MYSQL_DATABASE=humhub_test \
            mysql:8.4 --character-set-server=utf8mb4 > /dev/null
    else
        docker run -d --name "$db" --tmpfs /var/lib/mysql -e MARIADB_ROOT_PASSWORD=root -e MARIADB_DATABASE=humhub_test \
            mariadb:11 --character-set-server=utf8mb4 > /dev/null
    fi

    start_humhub "$FROM_IMAGE"
    until docker exec "$db" "$ENGINE" -h127.0.0.1 -uroot -proot humhub_test -e 'select 1' > /dev/null 2>&1; do sleep 1; done
    step "install HumHub" yii installer/install-db
    step "configure" yii installer/write-site-config "HumHub" admin@example.com
    step "administrator" yii installer/create-admin-account admin admin@example.com "$(head -c 12 /dev/urandom | od -An -tx1 | tr -d ' \n')Aa1!"
    step "base url" yii installer/set-base-url http://localhost
    step "mail to files" yii upgrade-test/configure

    git archive "$tag" | put_module
    step "enable $tag" yii module/enable system-health
    step "prepare" yii upgrade-test/prepare
    log_before="$(sql 'SELECT IFNULL(MAX(id), 0) FROM log')"

    if [ "$FROM_IMAGE" != "$TO_IMAGE" ]; then
        docker rm -f "$app" > /dev/null
        start_humhub "$TO_IMAGE"
        step "update HumHub" yii migrate/up --includeModuleMigrations=1 --interactive=0
        step "flush the cache" yii cache/flush-all
    fi

    # The tracked files and the new ones, as they are now.
    git ls-files -co --exclude-standard | while read -r f; do [ -f "$f" ] && echo "$f"; done | tar -cf - -T - | put_module
    step "update the module" yii upgrade-test/update
    step "verify the data" yii upgrade-test/verify-data
    # The update of HumHub and of the module, as written in the log of
    # HumHub (the DbTarget of the core keeps errors and warnings), before the
    # cron runs. The core writes the start and the end of a rebuild of the
    # search index as warnings ("search-indexing"): no failure, left out.
    logged="$(sql "SELECT CONCAT(category, ': ', LEFT(message, 300)) FROM log WHERE id > $log_before AND level <= 2
        AND category <> 'search-indexing'")"
    [ -z "$logged" ] || { echo "FAILED: logged by the update:"; echo "$logged" | sed 's/^/  /'; return 1; }
    # Twice: the first round takes the bookmark of the log. The interval of
    # the rounds has not passed at the second one.
    step "cron" yii cron/run
    step "round by hand" yii_status system-health/run
    step "daily run" yii cron/daily
    step "queue" yii queue/run
    step "verify the runs" yii upgrade-test/verify-runs

    yii upgrade-test/schema > "$LOGS/$tag.updated"
    [ "${SUITES:-1}" = 0 ] || suites
    step "disable" yii module/disable system-health --interactive=0
    step "verify the uninstallation" yii upgrade-test/verify-gone
    step "install again" yii module/enable system-health
    yii upgrade-test/schema > "$LOGS/$tag.new"
    diff "$LOGS/$tag.updated" "$LOGS/$tag.new" || { echo "FAILED: the updated tables (<) are not those of a new installation (>)"; return 1; }
}

start_humhub() {
    docker run -d --name "$app" --network "container:$db" -v "$data:/data" \
        -e HUMHUB_CONFIG__COMPONENTS__DB__DSN="mysql:host=127.0.0.1;dbname=humhub_test" \
        -e HUMHUB_CONFIG__COMPONENTS__DB__USERNAME=root -e HUMHUB_CONFIG__COMPONENTS__DB__PASSWORD=root \
        --entrypoint sleep "$1" infinity > /dev/null
    # HumHub is in /opt/humhub up to 1.19, in /app from 1.20, where the
    # local configuration is read from /data/config.
    root="$(docker exec "$app" sh -c 'for d in /opt/humhub /app; do [ -f "$d/protected/yii" ] && echo "$d" && break; done')"
    config="$root/protected/config"
    [ "$root" = /opt/humhub ] || config=/data/config
    # The image entrypoint, replaced here, would initialise /data.
    docker exec "$app" sh -c 'mkdir -p /data/config /data/logs /data/themes /data/assets /data/uploads /data/modules /data/modules-custom /app/runtime /app/public'
    docker exec -i "$app" sh -c 'cat > /data/UpgradeTestController.php' < tests/bin/UpgradeTestController.php
    docker exec "$app" sh -c 'cat > $1/console.php <<CONFIG
<?php
require_once "/data/UpgradeTestController.php";
return ["controllerMap" => ["upgrade-test" => ["class" => "systemHealth\\\\dev\\\\UpgradeTestController"]]];
CONFIG' sh "$config"
}

sql() { docker exec "$db" "$ENGINE" -h127.0.0.1 -uroot -proot humhub_test -N -e "$1"; }

# The unit and functional suites of this directory, on the updated database,
# with the test configuration of HumHub (127.0.0.1, humhub_test). Loaded
# from protected/modules: the test configuration does not read /data/modules.
# The fixtures of the core load on top of the data; the tables of the module
# are the updated ones.
suites() {
    git ls-files -co --exclude-standard | while read -r f; do [ -f "$f" ] && echo "$f"; done | tar -cf - -T - \
        | docker exec -i "$app" sh -c 'D="$0/protected/modules/system-health"; rm -rf "$D" && mkdir -p "$D" \
            && tar -xf - --no-same-owner -C "$D" && mkdir -p "$D/tests/codeception/_output"' "$root"
    docker exec "$app" sh -c 'cd "$0" && mkdir -p assets/tests uploads/tests && { [ ! -d public ] || mkdir -p public/assets/tests public/uploads/tests; } \
        && cd protected/humhub/tests && php ../../vendor/bin/codecept build > /dev/null 2>&1' "$root"
    local suite out
    for suite in unit functional; do
        if ! out="$(docker exec "$app" sh -c 'cd "$0/protected/modules/system-health/tests" \
            && php "$0/protected/vendor/bin/codecept" build > /dev/null 2>&1 \
            && php -d "error_reporting=E_ALL & ~E_DEPRECATED" "$0/protected/vendor/bin/codecept" run "$1" --no-colors' "$root" "$suite" 2>&1)"; then
            echo "FAILED: the $suite suite on the updated database"
            echo "$out" | grep -aE '^(Tests:|FAILURES|There w|[0-9]+\) )' | sed 's/^/  /'
            return 1
        fi
        echo "ok: the $suite suite on the updated database, $(echo "$out" | grep -aE '^OK \(' | tail -1)"
    done
    docker exec "$app" sh -c 'rm -rf "$0/protected/modules/system-health"' "$root"
}

put_module() {
    docker exec -i "$app" sh -c 'D=/data/modules/system-health; rm -rf $D && mkdir -p $D && tar -xf - --no-same-owner -C $D'
}

yii() { docker exec "$app" php -d error_reporting='E_ALL & ~E_DEPRECATED' "$root/protected/yii" "$@"; }

# "system-health/run" answers 1 when a check is in error: right for a
# monitor, no failure here.
yii_status() { yii "$@" || [ $? -eq 1 ]; }

step() {
    local what="$1" out; shift
    if ! out="$("$@" 2>&1)"; then
        echo "FAILED at: $what"; echo "$out" | tail -25
        return 1
    fi
}

echo "HumHub $FROM_IMAGE -> $TO_IMAGE, $ENGINE, module ${FROM[*]} -> $(sed -n 's/.*"version": "\([^"]*\)".*/\1/p' module.json) (this directory)"
failed=0
for ((i = 0; i < ${#FROM[@]}; i += JOBS)); do
    pids=()
    for tag in "${FROM[@]:i:JOBS}"; do
        ( set -e; one_case "$tag" ) > "$LOGS/$tag.log" 2>&1 &
        pids+=("$!:$tag")
    done
    for entry in "${pids[@]}"; do
        if wait "${entry%%:*}"; then
            echo "ok      from ${entry#*:}"; grep '^ok: ' "$LOGS/${entry#*:}.log" | sed 's/^/        /' || true
        else
            echo "FAILED  from ${entry#*:}"; sed 's/^/        /' "$LOGS/${entry#*:}.log"; failed=1
        fi
    done
done
rm -rf "$LOGS"
exit $failed
