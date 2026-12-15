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
database.

| Test class | What it covers |
|---|---|
| `unit/AlertsTest` | The notification after the queue, the round started by hand |
| `unit/MigrationTest` | Collation, engine and keys of the tables |
| `unit/SamplerTest` | The measurements on the real database, the bookmark of the log, the time limit of the uploads scan, the scan turned off |
| `unit/StateMachineTest` | When an alert is sent, repeated and closed |
| `unit/StatusTest` | Live cron checks, stale states, unknown cron, token of the endpoint |
| `functional/AdminCest` | The page, the settings, the access rights (also of a user with only *See admin information*), the link "Configure", the status endpoint |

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
