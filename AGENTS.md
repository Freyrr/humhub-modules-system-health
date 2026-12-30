# AGENTS.md — instructions for AI agents and developers

Read this before touching the code. Then read `docs/DESIGN.md`: it is the
source of truth for **what the module does and why** — do not duplicate it
here, do not contradict it without updating it.

## What this is

A HumHub module (id `system-health`, namespace `humhub\modules\systemHealth`):
operational monitoring of the instance — cron, queue, errors, storage
growth, version — with measurements over time and hysteresis-controlled
alerts to the administrators. AGPL-3.0-or-later, HumHub >= 1.19.

**Status: 1.0.0 submitted to the Marketplace, 1.0.1 answers its review, 1.0.2 fixes the notifications, 1.0.3 the suggestions of its review, 1.0.4 fixes what an own review found, 1.0.5 an observation of its review, 1.0.6 makes the alerts steadier and the page richer, 1.0.7 adds five languages.** Schema, events, measurements
(`Sampler`), rounds (`Rounds`), checks and the alert state machine
(`Checks`), delivery (`Alerts`, `notifications/`), live reading
(`Status`, `StatusToken`, `Series`), administration page, status
endpoint, console, translations (it, de, es, fr, pt, pt-BR, zh-CN). Codeception suites green on
MariaDB 11 and MySQL 8.4 (`tests/`, runner `tests/bin/run-humhub-tests.sh`,
`DB_ENGINE=mysql` for MySQL 8.4).

## Environment facts (Windows machine, use these paths)

- HumHub core source for reference: `C:\scr\humhub\protected\humhub` —
  always verify events, classes and table structures there before using
  them; never assume an event exists without checking
- Yii framework: `C:\scr\humhub-vendor\yiisoft\yii2`
- The reference implementation for everything: `C:\scr\humhub-modules-community-insights` —
  sibling module by the same author, same architecture (cron, sampled
  values, retention, charts). Copy its patterns instead of inventing new
  ones
- PHP is on PATH: verify every PHP file with `php -l` after editing
- **Database target** (official HumHub requirements): **MySQL 8.0+ or
  MariaDB 10.11+**, InnoDB, utf8mb4 — nothing else. PostgreSQL, SQLite and
  MyISAM are not supported by HumHub: do not add code paths for them.
  MySQL-specific SQL (`information_schema`, `DATABASE()`, `CAST(... AS
  UNSIGNED)`) is fine; still prefer the Yii query builder, and remember the
  two engines differ (MySQL 8 caches `information_schema` statistics for up
  to a day — `information_schema_stats_expiry`; MariaDB does not). The
  database user has only SELECT, INSERT, DELETE, UPDATE, CREATE, ALTER,
  INDEX, DROP, REFERENCES: no query may need PROCESS, SUPER or similar

## Conventions — follow them exactly

- Every PHP file starts with the license docblock `@license AGPL-3.0-or-later`
- Language: English everywhere — code, comments, docs, commit messages.
  The user interface is translated in `messages/`
- Comments and docblocks are prose that explains **why**, often with the
  facts verified in the core. No trivial comments, never remove existing
  ones
- Table prefix `system_health_`, created with `humhub\components\Migration`
  `safe*` methods, no explicit charset/collation options (see the comment
  in the initial migration — it matters)
- Semantic honesty is the identity of this project: a check that cannot
  evaluate says "unknown" and why, never "ok". A monitoring that silently
  cannot see is dangerous — every feature must maintain this standard

## The laws of the module — never break them

1. **Nothing runs in the web requests of the users**: no hooks, no
   widgets. The module watches from the cron; the only web entry points
   are its administration page and its status endpoint, called by
   administrators and by an external monitor. Its cost on the community
   traffic must stay exactly zero
2. **A monitor must never become the load it watches**: cheap queries in
   the frequent round, heavy scans (uploads directory, database size)
   only in the daily run
3. **The module never fixes anything on its own**: it does not clear the
   queue, does not restart workers, does not delete files. It watches and
   it tells; acting stays with the administrator
4. **Alerts must be worth reading**: flap threshold before the first one,
   throttle while the failure continues, one notification when it
   recovers. If you add a check, wire it through `Checks::updateState()`
   — never notify directly
5. **The module writes only in its own tables and settings**: never in
   the tables of HumHub core, never in those of other modules — which is
   also what makes uninstalling clean

## Non-obvious design decisions — read before "fixing"

- The alert state machine lives in the **columns of
  `system_health_check`** (`failing_since`, `consecutive_failures`,
  `notified_at`), not in memory or cache: a restart never resets it, a
  retry never duplicates it. `consecutive_failures` below zero counts the fine
  rounds of a failure that is ending
- **A failed mail waits in the setting `pendingMails`**, not in the queue. The
  mails of a round stop after some failures (`Alerts::MAIL_FAILED_*`): they are
  sent inside the cron, and every failure is an error in the log it watches
- The cron liveness is read from the core settings `cronLastRun` /
  `cronLastHourlyRun` / `cronLastDailyRun` — the core instruments itself,
  do not re-instrument it. But note the module must also detect **its own
  blindness**: if the cron stops, the state goes stale, and that
  staleness is itself the first alarm
- There is deliberately **no mail queue inspection** (no such table
  exists in HumHub) and **no server metrics** (CPU/RAM/disk-free cannot
  be read reliably from PHP) — documented in DESIGN.md; do not add them
  without a design update
- Alerts go out on **two channels**: a mail sent immediately through
  `Yii::$app->mailer` (never via the queue — the alert "queue stuck" would
  be stuck with it) and a HumHub notification. Do not "simplify" to the
  notification only
- The cron checks are also evaluated **live** by the admin page, the
  status endpoint (`/system-health/status?token=…`, off by default, token
  stored as a hash) and `yii system-health/status`: a dead cron cannot
  report itself
- **No heartbeat job**: pushing a job would write in the `queue` table of
  the core. `queue.consuming` uses the age of the oldest due job
  (`queue.oldest_wait`). Not `getDoneJobCount()`: MySQL 8 caches the
  `AUTO_INCREMENT` it reads for up to a day
- The page is behind `SeeAdminInformation` of the core, not a permission
  of the module. The settings and the token need `ManageModules` too,
  checked in `AdminController::beforeAction()`: never as a second access
  rule, the core lets a request through when any permission rule matches
- The scan of the uploads has a time limit in the cron
  (`uploadsScanSeconds`): the daily round runs under the `cron-mutex` of
  the core, and a long scan looks like a dead cron. An unfinished scan is
  no measurement, never a partial size
- `HealthAlert` serializes its own payload: every queue driver serializes
  the job at the push, and the core keeps only source and originator
- In the console controllers `$this->module` is the application, not the
  module: never write settings through it
- `Module::getConfigUrl()` is empty for users who cannot open the
  settings: the marketplace shows "Configure" to anyone with
  `ManageModules`
- The Marketplace renders `docs/` without relative links: the docs name
  the other files as text, never as links
- English has no message file: it is the source language
- `AGENTS.md`, `tests/bin/` and `resources/screenshots/it/` are not in the
  Marketplace package
- The queue analysis assumes the MySQL driver (`queue` table with
  `reserved_at`/`done_at`). Other drivers make those checks "unknown",
  and that is correct behavior, not a bug

## Verification

- `php -l` on every PHP file touched
- Tests: `bash tests/bin/run-humhub-tests.sh unit|functional [--keep]`,
  `DB_ENGINE=mysql` for MySQL 8.4 — **run only one suite at a time**,
  parallel runs share the same database and produce false errors
- **Before a release**: `bash tests/bin/run-upgrade-test.sh`, on both
  databases — the published versions are in production, and a release that
  cannot update them is broken. A new migration or setting gets its check in
  `tests/bin/UpgradeTestController.php`
- **For a new HumHub**: `HUMHUB_IMAGE=… run-humhub-tests.sh compatibility`
  first (see `docs/DEVELOPER.md`). A new table or column of the core used by
  the module goes in `CoreCompatibilityTest::COLUMNS`
- **Every test failing with the same setup error** (a missing table such as
  `live`, a fixture that cannot load) is the setup, not the code: run again
  before debugging. The runner waits for the database over TCP, checks the
  install before running and recreates containers that are incomplete or
  mount the sibling module (the container names are shared)
- Update `docs/CHANGELOG.md` with every user-visible change

## What not to do

- Do not write in tables of HumHub core or other modules — ever; the
  module writes only in `system_health_*` and its own settings, which is
  also what makes uninstalling clean
- Do not add auto-remediation features — the no-fixing rule is a choice
  of trust, documented in DESIGN.md
- Do not commit without being asked; never commit secrets
