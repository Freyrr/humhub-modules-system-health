#!/bin/bash
# The non-regression matrix: the suites of the module on every version of
# HumHub it must work with, on both database engines, plus the upgrade
# tests (run-upgrade-test.sh). Run it before every release, and when a new
# version of HumHub comes out: add it to HUMHUB_VERSIONS.
#
# Usage, from the module root:
#   bash tests/bin/run-humhub-matrix.sh
#   HUMHUB_VERSIONS="1.19.6 1.20.0" bash tests/bin/run-humhub-matrix.sh
#   DB_ENGINES=mariadb SKIP_UPGRADE=1 bash tests/bin/run-humhub-matrix.sh
#
# HUMHUB_VERSIONS: tags of the image humhub/humhub. The default is the
#   oldest version module.json accepts (minVersion 1.19), the version the
#   module was released on and the latest one: what the module promises is
#   checked at both ends.
# FROM_MODULE: the tags the upgrade tests start from. By default the
#   version published on the Marketplace (asked to it: the installations in
#   production run it) and the latest tag, when it is another one (those
#   installed from GitHub).
# The upgrade tests run on the latest HumHub of the list: the module alone,
# and the module with HumHub updated from the oldest of the list.
#
# Everything runs one after the other. A failed run does not stop the
# others: the summary at the end lists them all, and the exit status is 1
# if any failed. The logs are in tests/docker/matrix/ (ignored by git).
set -uo pipefail

cd "$(dirname "$0")/../.."
ID=system-health
VERSIONS=(${HUMHUB_VERSIONS:-1.19.0 1.19.5 1.19.6})
ENGINES=(${DB_ENGINES:-mariadb mysql})
OLDEST="${VERSIONS[0]}"
LATEST="${VERSIONS[${#VERSIONS[@]}-1]}"
LOGS=tests/docker/matrix
mkdir -p "$LOGS"
results=()
failed=0

if [ -n "${FROM_MODULE:-}" ]; then
    FROM=(${FROM_MODULE})
else
    published="$(curl -fsS -A 'Mozilla/5.0' "https://marketplace.humhub.com/module/$ID/description" 2>/dev/null \
        | sed 's/<[^>]*>/\n/g' | grep -v '^[[:space:]]*$' | grep -A1 'Latest version release' | grep -oE '[0-9]+\.[0-9]+\.[0-9]+' | head -1)"
    last="$(git tag -l 'v[0-9]*' --sort=-v:refname | head -1)"
    if [ -z "$published" ]; then
        echo "The Marketplace did not answer: the upgrade starts from the latest tag only ($last)." >&2
        FROM=("$last")
    else
        FROM=("v$published")
        [ "$last" = "v$published" ] || FROM+=("$last")
    fi
fi
echo "HumHub ${VERSIONS[*]}, ${ENGINES[*]}, upgrades from ${FROM[*]}"

run() {
    local name="$1"; shift
    local log="$LOGS/${name// /_}.log"
    echo "=== $name"
    if "$@" > "$log" 2>&1; then
        results+=("ok   $name")
    else
        results+=("FAIL $name  (see $log)")
        failed=1
    fi
    # The suites write in colour: the codes are taken out before the match.
    sed 's/\x1b\[[0-9;]*m//g' "$log" | grep -aE '^(OK \(|Tests:|FAIL|ok |        ok: )' | sed 's/^/    /' || true
}

for version in "${VERSIONS[@]}"; do
    for engine in "${ENGINES[@]}"; do
        # The unit suite keeps the containers for the functional one.
        run "HumHub $version $engine unit" \
            env HUMHUB_IMAGE="humhub/humhub:$version" DB_ENGINE="$engine" CONTAINER_PREFIX="$ID-matrix" bash tests/bin/run-humhub-tests.sh unit --keep
        run "HumHub $version $engine functional" \
            env HUMHUB_IMAGE="humhub/humhub:$version" DB_ENGINE="$engine" CONTAINER_PREFIX="$ID-matrix" bash tests/bin/run-humhub-tests.sh functional
    done
done

if [ -z "${SKIP_UPGRADE:-}" ]; then
    for engine in "${ENGINES[@]}"; do
        run "upgrade module ${FROM[*]} to working tree on HumHub $LATEST $engine" \
            env HUMHUB_IMAGE="humhub/humhub:$LATEST" DB_ENGINE="$engine" bash tests/bin/run-upgrade-test.sh "${FROM[@]}"
        if [ "$OLDEST" != "$LATEST" ]; then
            run "upgrade HumHub $OLDEST to $LATEST and module ${FROM[0]} to working tree $engine" \
                env HUMHUB_FROM_IMAGE="humhub/humhub:$OLDEST" HUMHUB_IMAGE="humhub/humhub:$LATEST" DB_ENGINE="$engine" \
                bash tests/bin/run-upgrade-test.sh "${FROM[0]}"
        fi
    done
fi

echo
echo "Summary:"
printf '  %s\n' "${results[@]}"
exit "$failed"
