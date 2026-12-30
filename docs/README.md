# System Health

Watches the operations of your HumHub instance when nobody is looking, and
tells the administrators when something breaks: once, and once more when it
recovers.

## Why this module

The information pages of HumHub show how things are at the moment you open
them. A cron job that stops at night, a queue nobody works off or a database
that doubles in a month are noticed only when the members complain. This
module measures them regularly, keeps the measurements and writes to you.

## Features

- **Cron and queue**: whether the cron jobs run, how many jobs wait, whether
  a job is stuck, whether a worker is consuming them.
- **Errors**: how many errors and warnings the application writes in its log.
- **Storage**: how fast the database and the uploaded files grow.
- **Sessions and version**: expired sessions that are never collected, a newer
  release of HumHub.
- **Charts** of the measurements over 24 hours, 7 days and 30 days.
- **Alerts** by mail and as a HumHub notification, without repetitions while
  a problem lasts, with thresholds you choose.
- **Status endpoint** for an external monitor (Uptime Kuma, UptimeRobot,
  Nagios), which also notices when the cron stops or the site is down.
- **Honest results**: a check that cannot see says "unknown" and why, never
  "OK".
- **No load on your users**: nothing runs in the pages of the community.
- **Access**: the page needs the permission *See admin information*, its
  settings need *Manage modules* too.
- English, Italian, German, Spanish, French, Portuguese, Brazilian
  Portuguese and Simplified Chinese.

## Documentation

- Manual: the page, the alerts, the settings, the console
- Design (`docs/DESIGN.md`): how the module works and why
- Developer documentation: tests and development environment
- Changelog
- Licence: AGPL-3.0-or-later
