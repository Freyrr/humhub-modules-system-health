# System Health — monitoring & alerts

Is your community healthy, right now — and was it healthy last night
while nobody watched?

System Health watches the operations of your HumHub instance: the cron
jobs and the queue (depth, stuck jobs, workers consuming), the errors in
the application log, the growth of the database and of the uploaded
files, the sessions, the version of HumHub against the latest one.
Measurements are recorded over time, so the trends are visible before
they become emergencies. When something breaks, the administrators get a
notification once — and another when it recovers.

The information pages of HumHub tell you how things are when you look at
them; this module watches them when you don't. And it never touches the
pages of your users: its cost on the traffic of the community is exactly
zero.

For the outside world there is a **status endpoint** —
`GET /system-health/status?token=…` answering `200` or `503` — so an
external monitor (Uptime Kuma, UptimeRobot, Nagios) can watch the watcher:
it learns when a check fails, when the cron stops, and when the site is
down altogether.

## Documentation

- [Manual](docs/MANUAL.md) — what it does, how to use it
- [Design](docs/DESIGN.md) — how and why it works this way
- [Changelog](docs/CHANGELOG.md)

## Status

Version 1.0.0: measurements, checks, alerts, administration
page, status endpoint and console. The Codeception suites are in
`tests/` (`bash tests/bin/run-humhub-tests.sh unit`), green on MariaDB 11
and MySQL 8.4.

## License

[AGPL-3.0-or-later](LICENSE)
