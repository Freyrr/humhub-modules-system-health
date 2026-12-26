#!/bin/bash
# Installs the development HumHub of tests/docker-compose.yml from scratch,
# enables the module and fills it with demo measurements, for trying the
# module by hand and for the marketplace screenshots
# (tests/bin/take-screenshots.py).
#
# Usage, from the module root:
#   bash tests/bin/dev-setup.sh          # install (or reuse) and add demo data
#   bash tests/bin/dev-setup.sh --reset  # drop the volumes and start over
#
# Open http://localhost:8083 and sign in with the account below. Local
# development data only.
set -euo pipefail

ADMIN_USER=admin
ADMIN_PASS='Health-Demo-2026!'
ADMIN_MAIL=admin@example.com
URL=http://localhost:8083

cd "$(dirname "$0")/../.."
COMPOSE=(docker compose -f tests/docker-compose.yml)
# Git Bash on Windows: keep container paths as they are.
export MSYS_NO_PATHCONV=1

if [ "${1:-}" = "--reset" ]; then
    "${COMPOSE[@]}" down -v
fi
"${COMPOSE[@]}" up -d
until "${COMPOSE[@]}" exec -T db mariadb -uhumhub -phumhub humhub -e 'select 1' > /dev/null 2>&1; do sleep 2; done

yii() { "${COMPOSE[@]}" exec -T -u www-data humhub php /opt/humhub/protected/yii "$@"; }

if ! "${COMPOSE[@]}" exec -T db mariadb -uhumhub -phumhub humhub -e 'select 1 from user limit 1' > /dev/null 2>&1; then
    yii installer/install-db
    yii installer/write-site-config "HumHub" "$ADMIN_MAIL"
    yii installer/create-admin-account "$ADMIN_USER" "$ADMIN_MAIL" "$ADMIN_PASS"
    yii installer/set-base-url "$URL"
fi
yii module/enable system-health

# The demo data command lives in this repository (tests/bin) and is
# registered only in this development container.
"${COMPOSE[@]}" exec -T humhub sh -c 'cat > /opt/humhub/protected/config/console.php <<EOF
<?php
require_once "/data/modules-custom/system-health/tests/bin/DemoDataController.php";
return ["controllerMap" => ["system-health-demo" => ["class" => "systemHealth\\\\dev\\\\DemoDataController"]]];
EOF'
# The core writes when its cron ran; an old instance would show it as dead.
# The daily one apart: "cron/run" waits for its hour of the day.
yii cron/daily > /dev/null
yii cron/run > /dev/null
yii system-health-demo --interactive=0

echo "Ready: $URL ($ADMIN_USER)"
