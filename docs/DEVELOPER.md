# Developer documentation

How the module works and why is in `DESIGN.md`. This page is
about testing it and running it for development.

The scripts named here are in the
[repository](https://github.com/Freyrr/humhub-modules-system-health), not in
the package of the Marketplace: clone the repository to use them.

## Running the tests

The tests need Docker. From the root of the repository:

```
bash tests/bin/run-humhub-tests.sh unit
bash tests/bin/run-humhub-tests.sh functional
DB_ENGINE=mysql bash tests/bin/run-humhub-tests.sh unit
```

The script starts the database (MariaDB 11, or MySQL 8.4 with
`DB_ENGINE=mysql`) and the official HumHub image, installs the test
database, enables the module and runs the suite. `--keep` keeps the
containers for faster reruns. Run one suite at a time: they share the
database. Runs with a different `CONTAINER_PREFIX` do not.

| Test class | What it covers |
|---|---|
| `unit/AlertsTest` | The notification after the queue, the round started by hand |
| `unit/CoreCompatibilityTest` | What the module needs from HumHub: classes, tables and columns, every measurement on rows written by the core, no check that does not see |
| `unit/MigrationTest` | Collation, engine and keys of the tables |
| `unit/SamplerTest` | The measurements on the real database, the bookmark of the log, the time limit of the uploads scan, the scan turned off |
| `unit/StateMachineTest` | When an alert is sent, repeated and closed |
| `unit/StatusTest` | Live cron checks, stale states, unknown cron, token of the endpoint |
| `functional/AdminCest` | The page, the settings, the access rights (also of a user with only *See admin information*), the link "Configure", the status endpoint |

## A new version of HumHub

`HUMHUB_IMAGE` picks the version, by default 1.19.5. `experimental-nightly`
is the next one, as it is today:

```
export HUMHUB_IMAGE=humhub/humhub:experimental-nightly
bash tests/bin/run-humhub-tests.sh compatibility --keep
bash tests/bin/run-humhub-tests.sh unit --keep
bash tests/bin/run-humhub-tests.sh functional
```

Start with `compatibility`: it says what changed in the core, where the other
suites may stop at the first fatal error. A measurement that fails is caught
and logged by the module, so these tests fail on a missing measurement and on
an error in the log, not only on an exception. When the module starts to use
another table of the core, add its columns to
`CoreCompatibilityTest::COLUMNS`.

## Updating from a published version

```
bash tests/bin/run-upgrade-test.sh           # from every tag
bash tests/bin/run-upgrade-test.sh v1.0.3    # from one
DB_ENGINE=mysql bash tests/bin/run-upgrade-test.sh
```

The script installs HumHub and the published version, fills it (settings,
history, state of the checks, a notification waiting in the queue), replaces
the files and updates the module as the Marketplace does. Then it verifies
that the data is the same, that cron, daily run and queue work without errors
in the log, that the tables are those of a new installation, and that
disabling the module leaves nothing. With `HUMHUB_FROM_IMAGE` and
`HUMHUB_IMAGE` HumHub is updated too, before the module.

The Compatibility workflow runs all this on the released HumHub at every
change, and once a week also on the next 1.19.x. HumHub 1.20 is tested only
when the workflow is started by hand: the module does not support it yet, as
1.20 replaces the classes of the notifications.

## Development environment

`tests/docker-compose.yml` runs a HumHub at http://localhost:8083 with the
module mounted. From the root of the repository:

```
bash tests/bin/dev-setup.sh           # install HumHub, enable the module, add demo data
bash tests/bin/dev-setup.sh --reset   # start over from empty volumes
python tests/bin/take-screenshots.py  # screenshots, English and Italian; needs Chrome and selenium
```

## Translations

The texts are English in the code; `messages/` holds the translations only.
Every language has the same keys (checked by the Lint workflow).
