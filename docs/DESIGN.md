# Design

How the module watches the instance, and why. This document is the source
of truth for what the module does: change it first, then the code.

## Goals

- Watch the operations of HumHub when nobody looks: cron, queue, errors,
  storage growth, sessions, version.
- Keep the measurements over time, so that a trend (the database growing,
  the errors increasing) is visible before it becomes an outage.
- Tell the administrators once when something breaks, and once when it
  recovers — never every minute.
- Cost nothing on the traffic of the community: nothing runs in the web
  requests of the users, no change to HumHub, no third-party library.
- Be honest: a check that cannot evaluate says "unknown" and why, never
  "ok". A monitoring that silently cannot see is dangerous.

## The laws

1. **Nothing runs in the web requests of the users**: no hooks, no
   widgets. The module works in the cron, in its own administration page
   and in its status endpoint — pages that only administrators and an
   external monitor call.
2. **A monitor must never become the load it watches**: cheap queries in
   the frequent round, heavy work (sizing the database, scanning the
   uploads) once a day.
3. **The module never fixes anything on its own**: it does not clear the
   queue, restart workers or delete files. It watches and it tells.
4. **Alerts must be worth reading**: flap threshold, throttle, one
   recovery message. Every alert goes through `Checks::updateState()`.
5. **The module writes only in its own tables and settings**: never in
   the tables of the core or of other modules — not even a job in the
   queue. This is also what makes uninstalling clean.

## Sources in HumHub (1.19)

All verified in the core. The database is the one HumHub requires:
MySQL 8.0+ or MariaDB 10.11+, InnoDB, utf8mb4 — the queries may use
MySQL-specific SQL, and need no privilege beyond those HumHub asks for
(no PROCESS: `information_schema.TABLES` of the own schema is readable
with SELECT).

| What | Source |
|---|---|
| Cron alive | settings `cronLastRun`, `cronLastHourlyRun`, `cronLastDailyRun` of the base module, written by `CronController` itself — the core instruments itself, the module does not re-instrument it |
| Queue counts | `Yii::$app->queue` implements `QueueInfoInterface` with the MySQL and Redis drivers: `getWaitingJobCount()`, `getDelayedJobCount()`, `getReservedJobCount()` |
| Stuck jobs | table `queue` of the MySQL driver: `reserved_at` set, `done_at` null, older than the threshold |
| Jobs consumed | the oldest job due and not reserved in the `queue` table (`MIN(pushed_at + delay)`, MySQL driver). Not `getDoneJobCount()`: it reads `AUTO_INCREMENT` from `information_schema`, which MySQL 8 caches for up to a day (`information_schema_stats_expiry`) — a delta on it would report a healthy queue as stopped |
| Errors | table `log` of the Yii `DbTarget` (`id`, `level` 1 = error, 2 = warning, `category`, `log_time`) |
| Database size | `information_schema.TABLES` (`data_length + index_length`) of the current schema |
| Uploaded files | `SUM(file.size)` and the size on disk of the data directory of HumHub (`@webroot/uploads` unless the mount `data` was moved) |
| Sessions | `user_http_session` (`expire`): valid and expired rows |
| Version | `HumHubAPI::getLatestHumHubVersion()` (cached by the core), only when `params['humhub']['apiEnabled']` |

The queue analysis assumes the MySQL driver. With Redis the counts are
available but not the stuck jobs; with `Sync` and `Instant` the jobs run
inside the request that pushes them and there is no queue to watch. In
those cases the checks say "unknown — driver X" — correct behaviour, not
a bug.

The `log` table is cleaned by the core (`CleanupLog`, the retention of the
logging settings, the "delete all" button). The module never recounts the
past: it counts the entries with an `id` above the last one it counted
(`lastErrorLogId`) and stores the count, so the history survives the
cleanup. The bookmark moves only after the counts are stored: if the
insert of the round fails, the next round counts the same entries again —
late, never lost.

## Recording

### Two rounds

The cron of HumHub (`php yii cron/run`, every minute) offers hourly and
daily events only. As community-insights does, the module listens to the
end of the action (`Controller::EVENT_AFTER_ACTION` of `CronController`)
and runs the **fast round** when:

- the action is `run` (the event fires also after `cron/hourly`,
  `cron/daily`, and when `cron/run` is skipped by the mutex of the core);
- the interval has passed (`Module::$sampleIntervalMinutes`, 15; setting
  `lastSampleAt`, 30 seconds of tolerance);
- the mutex `system-health` is free.

The **daily round** runs on `CronController::EVENT_ON_DAILY_RUN`: heavy
measurements, daily checks, purge.

The timing lives in `services\Rounds`, not in the event handlers, so it
is tested without the cron:

- both rounds take the mutex without waiting: a round still running (a
  slow uploads scan) makes the next one skip, never pile up;
- the interval is checked again under the mutex, against a parallel
  process that ran the round in the meantime;
- `lastSampleAt` is written **before** the work: a round that fails waits
  for the next interval instead of retrying every minute (the failure is
  in the Yii log);
- a `lastSampleAt` in the future (a clock moved back) does not stop the
  sampling until the clock catches up;
- inside a round: measure, evaluate on the same numbers, then purge.

The event handlers run inside `Events::guard()`: `Component::trigger()`
calls them without a `try/catch`, and an exception would end the cron
run of the core.

The daily round runs **inside** the cron run of the core, under its
`cron-mutex`: while it works, every other `cron/run` is skipped and
`cronLastRun` stays old. On a large or slow storage the scan of the uploads
could take longer than `cronSilentMinutes`, and the module would raise a
false "the cron has not run". So the scan has a time limit in the cron
(`Module::$uploadsScanSeconds`, 60):

- a scan that does not finish stores **nothing**: a partial size would look
  like a storage that shrank;
- `storage.growth` then uses the last complete measurement, if it is less
  than 36 hours old; without one it is "unknown" and says what to do;
- `yii system-health/daily` scans without a limit, before taking the mutex
  of the module, so the fast rounds go on meanwhile. A large instance runs
  it once a day from a cron job of its own;
- a limit of 0 turns the scan off in the cron, for an instance that
  always runs that job: the check then says when the job is missing.

A queue job would hide the cost from the cron too, but pushing it writes in
the `queue` table of the core, and the measurement would depend on the queue
the module watches.

Every measurement and every check runs in its own `try/catch`: an
exception becomes a Yii log entry (category `system-health`) and the
status "unknown" of that check — never an exception out of the cron.

### Measurements

One row per metric and dimension in `system_health_sample`, same shape as
the daily values of community-insights: a new measurement needs no
migration.

Fast round (indexed counts and settings only):

| Metric | Dimension | Value |
|---|---|---|
| `queue.waiting`, `queue.delayed`, `queue.reserved` | — | jobs |
| `queue.oldest_wait` | — | seconds the oldest due job has been waiting (0 when none) |
| `queue.stuck` | — | jobs reserved longer than `stuckJobSeconds` |
| `errors.count` | `error`, `warning` | log entries since the previous sample |
| `sessions.valid`, `sessions.expired` | — | rows of `user_http_session` |

Daily round (the heavy work):

| Metric | Dimension | Value |
|---|---|---|
| `db.size` | `total`, and the largest tables | bytes |
| `storage.files` | — | bytes, `SUM(file.size)` |
| `storage.uploads` | first-level directory of `uploads` | bytes on disk |

At 15 minutes the fast round makes about 800 rows a day, some 70 000 over
the default retention of 90 days: small, and purged every day.

## Checks

One row per check in `system_health_check`, updated in place. Status:
`0` unknown, `1` ok, `2` warning, `3` error.

Fast checks — arithmetic on numbers already at hand, or one query on the samples:

| Check | Warning | Error |
|---|---|---|
| `cron.alive` | — | `cronLastRun` older than `cronSilentMinutes` (10) |
| `cron.daily` | — | `cronLastDailyRun` older than 26 h |
| `queue.depth` | waiting ≥ `queueDepthWarning` (100) | ≥ `queueDepthError` (1 000) |
| `queue.stuck` | — | at least one job reserved longer than `stuckJobSeconds` (1 h) |
| `queue.consuming` | — | the oldest due job waits longer than `queueSilentMinutes` (15) |
| `errors.rate` | errors of the last 24 h ≥ `errorsPerDayWarning` (50) | ≥ `errorsPerDayError` (500) |

Daily checks — they need heavy work, or change slowly:

| Check | Warning | Error |
|---|---|---|
| `storage.growth` | database + uploads grew more than 50 % **and** 1 GB in 30 days | — |
| `db.size` | informative (size and trend), status ok or unknown | — |
| `sessions.gc` | expired sessions > 10 × valid sessions and > 10 000 | — |
| `humhub.version` | a newer version is available | — |

`queue.consuming` replaces a heartbeat job: pushing a job of our own
would write in the `queue` table of the core (law 5); the age of the
oldest due job tells the same thing read-only: if somebody consumes,
nothing due waits for long.

### Messages in the language of the reader

The checks are evaluated by the cron, in the language of the application;
they are read by administrators, each in their own language. A message
translated when it is evaluated and stored as text would show everyone the
language of the cron. So a check returns a `Message` — the source text and
its parameters — and the state keeps both: the text in English in the
`message` column (the fallback, and what the console and old rows show)
and the source with its parameters in the details. The page, the
notification and the alert mail translate it for whoever reads it; the
mail is composed per recipient, in their language.

### Flapping and the state machine

The state of the alerts lives in the columns of `system_health_check`
(`failing_since`, `consecutive_failures`, `notified_at`,
`notified_status`), not in memory or cache: a restart never resets it, a
retry never duplicates it. `notified_status` is the status the
administrators were last told about — not the current one, which may be
"unknown" for a while: only this column says whether a failure got worse
than what was told.

`Checks::updateState()` is the only writer, and only the cron rounds call
it: the live evaluations of the page, the endpoint and the console read
without writing, or opening the page would send alerts. The rules are a
pure function, `Checks::transition()`, tested on its own. The state is
saved before the alert is sent: a failed mail loses an alert until the
reminder, but a failed save never sends one twice.

- a failing evaluation increments `consecutive_failures` and sets
  `failing_since` at the first one;
- `queue.depth`, which oscillates naturally, alerts after
  `flapThreshold` (2) failures in a row; the others at the first one,
  because one failure is already a fact (the cron did not run for ten
  minutes, the errors are already the sum of a day). The daily checks are
  never flapping: a threshold of 2 on a daily evaluation would mean two
  days of silence before the first alert;
- the first alert at the threshold: "failing"; worse than what was told
  (warning → error): "worse"; while failing, a "reminder" after
  `alertRepeatHours` (24) since the last alert, with the current status.
  The daily checks have a tolerance of two hours on it: the daily round
  never runs at the same second, and a round three seconds early would leave
  the reminder to the next day.
  A failure that improves (error → warning) is not announced: it is still
  a failure;
- → ok: "recovered", once, only if the administrators were told of the
  failure; a failure that never reached the threshold ends in silence.
  Every counter resets. A check of the fast round must be ok for
  `recoveryRounds` (4) rounds in a row, `errors.rate` for 24: a value that
  swings around its threshold is one failure, not an alert and a recovery at
  every swing. Until then the page shows "ok", and a check that fails again
  goes on with the same failure. The fine rounds are counted below zero in
  `consecutive_failures`, so no column was added;
- → unknown: no alert, and the failure columns are kept: not seeing is
  not healing. When the check sees again it goes on from where it was;
- with `alertsEnabled = 0` the machine still moves: re-enabling the
  alerts does not announce an old failure as new.

### Who watches the watcher

If the cron stops, nothing in the module runs any more: `cron.alive`
evaluated by the cron itself could never fail. So the cron checks
(`cron.alive`, `cron.daily`) are also evaluated **live**, at reading time,
from the settings of the core, and every stored state carries its
`last_run_at`: a state older than three intervals is shown as stale (up to two
days for `errors.rate` as long as the rounds go on: it was a daily check up to
1.0.5, and an update must not look like an outage) —
the first alarm is the blindness of the module itself.

Three readers evaluate live:

- **the administration page**, at every opening;
- **the status endpoint** `GET /system-health/status?token=…`, for an
  external monitor (Uptime Kuma, UptimeRobot, Nagios…). It answers `200`
  when no check is in error, the state is not stale and the state of the
  cron is known, `503` otherwise. An unknown cron (it never recorded a run)
  is not fine: nothing else is evaluated without it, and one "ok" check must
  not hide that. The other checks may be "unknown" on a healthy instance (a
  queue driver that cannot be read) and do not change the answer.
  The token may come in the header `X-System-Health-Token` instead of the
  address, which the web servers log.
  Disabled by default; the administrator generates the token in the
  configuration, shown once and stored as a SHA-256 hash. The answer
  lists the id and the status of every check, without messages or
  details: a leaked token tells that something is wrong, not what. The
  external monitor also covers what nothing inside a system can notice:
  the site being down altogether;
- **the console command** `php yii system-health/status`, one line per
  check, exit code not zero on error — for a watchdog of the system.

The endpoint is a page of the module called by the monitor, not a hook in
the requests of the users: law 1 holds.

## Alerts

Two channels, on purpose:

- **a mail sent immediately** through `Yii::$app->mailer`, not through the
  queue: the notifications of HumHub travel on the queue, and the alert
  "the queue is stuck" would be stuck with it. Recipients: the members of
  the administrators group;
- **a notification of HumHub** (`notifications\HealthAlert`) to the
  administrators, for the bell and the history. It may arrive late when the queue
  is the problem — the mail already did the job. Its category
  (`HealthNotificationCategory`, visible to the administrators only) has
  the mail target off and fixed: the mail of the notification would
  duplicate the direct one, and arrive late exactly when the queue is
  stuck.

Recipients: the enabled members of the administrators group with a mail
address, and for the mail only the additional addresses of the settings
(`alertExtraRecipients`, at most 10); one mail per address, so that no
recipient sees the others. Each channel isolates its own failure. Without
any recipient the alert is not sent, and recorded as such: `notified_at`
stays as it was.

A mail that could not be sent is kept in the setting `pendingMails` (which
check, which recipients: ids of users, or the additional address) and tried
again after the fast rounds: after 15 minutes, then at doubling intervals up
to four hours, until the next reminder would be due. The mail says how the
check is at that moment; one that is no longer true waits for the next alert
of the check, which replaces it. The notification is not repeated: it was
stored by HumHub.

The mails are sent inside the cron, the daily ones under its mutex. PHP waits
60 seconds for a server that does not answer: ten administrators would make
ten minutes, and a false "the cron has not run". So a mail waits 15 seconds,
and after 30 seconds lost in a round, or two failures in a row, the others are
left to the retry, which starts from them. It also keeps the errors of a dead
mail server, which the mailer writes in the log, from raising `errors.rate`.

The content is one line of facts — which check, since when, the measured
value against the threshold — and a link to the page. No drama: a good
alert is boring and precise.

`alertsEnabled = 0` silences both channels; the page and the endpoint
keep working. The state machine goes on, but `notified_at` is written only
for an alert that was sent: enabled again, a failure nobody was told of is
told at the next round as one that goes on, and its end is not announced.
For a failure told before the silence, `notified_at` and `notified_status`
keep what was told: if it got worse meanwhile, the next round says so.

`humhub.version` never alerts: the core already notifies
the administrators of a new version (`CheckForNewVersion`), a second
alert would be noise.

## Tables

- `system_health_sample` (`id`, `sampled_at`, `metric`, `dimension`,
  `value`): the measurements, purged after `sampleRetentionDays`.
- `system_health_check` (`check_id` primary key, `status`, `message`,
  `details` JSON, `last_run_at`, `last_ok_at`, `failing_since`,
  `notified_at`, `notified_status`, `consecutive_failures`): the current
  state. The column
  is not called `check`: it is a reserved word in MySQL 8.

## Reading

One page in the administration, behind the permission
`SeeAdminInformation` of the core (the settings and the token need
`ManageModules` too, checked in `beforeAction()`: the permission rules of the
core let a request through when any of them matches) — whoever sees Administration →
Information (where cron and queue already are) sees this page too:

- the checks: status, message, since when, last run, stale marker;
- a notice when the alerts are silenced or have no recipient;
- the largest tables and folders of the uploads, with the change since about
  30 days before (at least 7);
- the charts of the series over 24 hours, 7, 30 and 90 days, drawn by the
  module in SVG as in community-insights;
- the last alert of each check (`notified_at`): the alerts are the
  transitions of the state machine, so the state is their record — no
  table of its own;
- a button to send a test mail to oneself — the honest answer to "does
  the mail work?";
- the configuration: retention, thresholds, alerts, status endpoint.

## Settings

Shown in the form: `sampleRetentionDays`, `alertsEnabled`,
`alertExtraRecipients`,
`queueDepthWarning`, `queueDepthError`, `errorsPerDayWarning`,
`errorsPerDayError`, `statusEndpointEnabled`; the token is regenerated by
a button and never displayed again (`statusTokenHash`).

State, never shown: `lastSampleAt`, `lastPurgeAt`, `lastErrorLogId`, `pendingMails`,
and nothing else: the queue needs no bookmark.

The less common knobs are public properties of the module, set in the
configuration file of HumHub: `sampleIntervalMinutes`,
`cronSilentMinutes`, `queueSilentMinutes`, `stuckJobSeconds`, `alertRepeatHours`,
`flapThreshold`, `recoveryRounds`, `uploadsScanSeconds`.

## What the module does not watch

- **the mail**: there is no mail queue inside HumHub to inspect. Mail
  failures surface as errors in the log; the test-mail button answers the
  rest;
- **CPU, RAM, free disk of the server**: they belong to the system layer
  and PHP cannot read them reliably (containers, network volumes, quotas
  report what they like). The module measures what it can see truthfully:
  how fast the data grow;
- **the site being down**: only an external probe can see it — which is
  what the status endpoint is for;
- **the TLS certificate**: its expiry is a property of the edge that
  terminates the TLS — reverse proxy, load balancer, the host — not of
  the application. From inside PHP the module would have to connect to
  its own public name and trust that what it sees is what the users see,
  which behind proxies is often false. The same external monitor that
  watches the status endpoint watches the certificate for free: every
  uptime service does it by default. Documented here because it is a
  natural thing to expect from a health module — and the honest answer
  is that it belongs outside, like the uptime probe itself.

## Alternatives considered

- **A heartbeat job in the queue**: the most direct proof that a worker
  consumes, but it writes in the `queue` table of the core. The age of the
  oldest due job is read-only and enough.
- **Detecting the dead cron from the web requests** (a check at every
  page view): works without an external monitor, but costs on every
  request of every user. The page and the endpoint cover the case.
- **Only the notifications of HumHub**: integrated, but blind to the
  failure of the queue they travel on.
- **A Prometheus exporter**: richer for who has Prometheus, a dependency
  most communities do not have. The JSON endpoint serves every uptime
  monitor; an exporter can come later on the same measurements.
- **Recounting the errors from the `log` table**: simpler, but the core
  cleans that table and the history would shrink with it.
- **Auto-remediation** (clearing the queue, restarting workers): a
  monitor that acts can make the incident worse and hides it from the
  administrator. Law 3.

## Disabling

Disabling the module drops its tables and its settings: the measurements
are lost, consistent with the lifecycle of the HumHub modules. Nothing
else needs cleaning: the module never wrote anywhere else.

## Privacy

The module records counts and sizes, never people: no user ids, no
messages of the log, no content. The alerts go to the administrators
and to the addresses added in the settings, nobody else. Those addresses are
stored in the settings of the module and deleted with it. The status endpoint exposes statuses, not details.
