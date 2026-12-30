# Changelog

## 1.0.7 (December 30, 2026)

- New translations: Brazilian Portuguese (`pt-BR`), Spanish (`es`), French
  (`fr`), Portuguese (`pt`) and Simplified Chinese (`zh-CN`).

## 1.0.6 (December 26, 2026)

Alerts:

- A value that swings around its threshold is one failure. The checks of
  every round must stay fine for an hour (`errors.rate`: six) before the
  recovery is told; it was one alert and one recovery at every swing, up to
  96 a day.
- The daily reminder is no longer skipped when the daily round starts a few
  seconds earlier than the day before.
- A mail that could not be sent is tried again, only for who did not receive
  it, until the next reminder is due; the page says so. It was lost until the
  reminder.
- An alert without any recipient is not recorded as sent: it goes out as soon
  as there is one.
- A mail server that does not answer no longer holds the cron: 15 seconds per
  mail instead of 60, and no more tries in a round after 30 seconds lost or two
  failures in a row.
- The errors in the log are checked at every round, not once a day.
- *Storage growth* does not warn below 1 GB of growth in 30 days: a small
  community that goes from 20 to 23 MB is no news.
- New setting: additional mail addresses for the alerts.

Page and endpoint:

- The page says when the alerts are silenced or nobody receives them.
- The largest tables and folders of the uploads, with their change.
- Charts over 90 days.
- The status endpoint accepts the token in the header
  `X-System-Health-Token`, which the web server does not log.
- The test mail no longer promises the alerts to who does not receive them.

## 1.0.5 (December 24, 2026)

Observation of the Marketplace review of 1.0.4.

- A failure that got worse (from warning to error) while the alerts were
  silenced is told at the first round after they are enabled again. It
  waited for the next reminder, up to a day later.

## 1.0.4 (December 23, 2026)

- "Last alert" on the page shows only alerts that were sent. A new version of
  HumHub, or a failure seen while the alerts were silenced, had a date
  although nobody was told;
- when the alerts are enabled again, a failure still going on is told at the
  next round, and the end of a failure nobody was told of is not announced;
- *Expired sessions* says "unknown" when the sessions have not been measured
  for 24 hours: it kept saying "ok" on the last numbers it had;
- *Storage growth* works with the shortest retention (7 days): it could stay
  "unknown" for ever;
- the date in the mail of an alert is in the language and the time zone of
  its reader, not in those of the server.

## 1.0.3 (December 15, 2026)

Suggestions of the Marketplace review of 1.0.2.

- The link "Configure" in the lists of modules is shown only to users who
  can open the settings (*See admin information* and *Manage modules*). A
  user with only *Manage modules* got an error page;
- `uploadsScanSeconds = 0` turns the scan of the uploads off in the cron,
  for instances that run `yii system-health/daily` in a cron job of their
  own. The check *Storage growth* says so when that job has not measured
  the uploads for 36 hours. Documented in the manual;
- the screenshot of the charts shows the whole page, like the other two;
- the documentation has no links that do not work on the Marketplace.

## 1.0.2 (December 13, 2026)

- The notifications in the bell say again which check it is and what
  happened. The queue of HumHub dropped their content: every one read "is
  failing", also when a check recovered. The mails were not affected. The
  notifications already sent cannot be repaired: they now say only that the
  state of a check changed;
- `yii system-health/run` runs the round at once, as documented. It did
  nothing when the last round was recent, and it left a row `lastSampleAt`
  in the settings of HumHub: the update removes it;
- a failure of the mutex, when a round takes it or releases it, is logged
  and no longer stops the round.

## 1.0.1 (December 12, 2026)

Changes requested by the Marketplace review of 1.0.0.

- Security: the settings and the token of the status endpoint need the
  permission "Manage modules". A user with only "See admin information"
  could open and change them;
- the scan of the uploads in the daily cron stops after 60 seconds
  (`uploadsScanSeconds`): on a large storage it held the cron of HumHub and
  raised a false "the cron has not run". A scan that does not finish is
  reported as such, never as a partial size; `yii system-health/daily` scans
  without a limit;
- the status endpoint and `yii system-health/status` no longer report "ok"
  when the cron has never recorded a run: the endpoint answers 503;
- when the tables of the module cannot be read, the status endpoint answers
  503 and the console exits with 2: both could say "ok" as long as the cron
  was running. The page keeps showing the live checks of the cron;
- two overlapping cron processes can no longer run the same round twice and
  count the same errors twice;
- the uploads are measured where HumHub keeps them when the data mount was
  moved, and a directory that cannot be read no longer cancels the whole
  `yii system-health/daily`;
- the message of a queue that cannot be measured is fully translated for who
  reads it;
- accessibility: the tabs and the periods are marked as links with the
  current one, and the meaning of "stale" is written on the page instead of
  in a tooltip;
- the heading of the page can be translated; the empty English message file
  is gone;
- documentation: `docs/README.md`, and `docs/DEVELOPER.md` for the tests and
  the development environment; shorter description and new screenshots.

## 1.0.0 (December 12, 2026)

First version.

- Database schema: `system_health_sample` for the measurements over time,
  `system_health_check` for the state of every check — the columns of the
  state machine of the alerts (failing since, consecutive failures, last
  notification) are already in;
- the state machine of the alerts (`Checks::updateState()` and the pure
  `Checks::transition()`): flap threshold, "failing", "worse", reminder
  after 24 hours, "recovered" once; "unknown" neither heals nor alerts;
  column `notified_status` to remember what the administrators were told;
- the measurements (`Sampler`): fast round — queue waiting, delayed,
  reserved, stuck, age of the oldest due job, errors and warnings of the
  log since the previous round (bookmark on `log.id`, survives the cleanup
  of the core), valid and expired sessions; daily round — size of the
  database and of its largest tables, `SUM(file.size)`, size of the
  uploads per directory; purge after the retention. A measurement that
  cannot be taken is absent, never 0;
- the bookmark of the log (`lastErrorLogId`) moves only after the counts
  of the round are stored: a failed insert delays the errors to the next
  round instead of losing them;
- the rounds wired to the cron (`Rounds`): the fast round on `cron/run`
  only, every 15 minutes, the daily round on the daily event of the core;
  non-blocking mutex, bookmark before the work, handlers that never let an
  exception reach the cron;
- events wired to the cron only: nothing runs in the web requests of the
  users, by design;
- the checks (`Checks::runFast()` / `runDaily()`): cron, daily cron,
  queue depth, stuck jobs, queue consumed, errors per day, storage growth,
  expired sessions, database size, HumHub version — each says "unknown"
  and why when it cannot see;
- the alerts: a mail sent immediately to the administrators, not through
  the queue, and a notification of HumHub in its own category, with the
  mail of the category off so nobody is mailed twice;
- the administration page (behind "See admin information" of the core):
  checks with live evaluation of the cron and stale marker, last alert of
  each check, charts over 24 hours, 7 and 30 days drawn in SVG on the
  server, test mail button; settings tab for who can manage modules;
- the status endpoint `/system-health/status?token=…` for an external
  monitor: 200 or 503, off by default, token stored as a SHA-256 hash and
  shown once;
- console: `system-health/status` (exit code 1 on error or stale),
  `system-health/run`, `system-health/daily`;
- the messages of the checks are translated for each reader: the state
  keeps the source text and its parameters, so the page, the notification
  and the mails speak the language of the administrator reading them, not
  the one of the cron that evaluated them;
- the charts join the points of the series measured once a day (database,
  uploads) at 24 hours and 7 days, and mark an isolated point with a dot;
- a size that does not grow is said so, not "grows by -40 %";
- screenshots in English and Italian (`resources/screenshots`, `/it`);
- translations: Italian, German;
- tests: Codeception unit and functional suites, runnable in Docker on
  MariaDB 11 or MySQL 8.4 (`DB_ENGINE=mysql`); the runner checks the
  install before running and never reuses incomplete containers;
- design and documentation: `DESIGN.md`, `MANUAL.md`.
