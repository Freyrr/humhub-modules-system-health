# Manual

System Health watches the operations of your HumHub instance and tells
you when something breaks — once, not every minute — and once more when
it recovers. The information pages of HumHub tell you how things are when
you look at them; this module watches them when you don't.

## The page

In the administration you find **System Health** with three parts:

- **the checks** — the current state of the instance, one line per check:
  green when fine, yellow when worrying, red when broken, grey when the
  check cannot see (with the reason written next to it). Each line says
  since when — "failing since yesterday 14:32" is a fact you can act on;
- **the charts** — the measurements over time: the depth of the queue,
  the size of the database and of the uploaded files, the errors per day.
  The trends are the point: a disk that fills up in three months is
  visible today, while it is still a calendar entry and not an emergency;
- **the alerts** — for each check, when the module last wrote to you;
  and a button to send yourself a test mail.

The configuration (thresholds, retention, alerts, status endpoint) is the
second tab, for the administrators who can manage modules.

## What is watched

- **the cron** — HumHub's engine. If it stops, mail, notifications and
  cleanup stop with it; this is the most common silent failure of a
  HumHub instance, so it is the first check;
- **the queue** — how many jobs wait, whether any job is stuck, whether
  the workers are consuming at all;
- **the errors** — how many errors the application wrote in its log in the
  last 24 hours, checked every fifteen minutes;
- **the storage** — how fast the database and the uploaded files grow,
  and what the trend means for your disk. Below 1 GB in 30 days it never
  warns; the largest tables and folders are listed under the charts;
- **the sessions** — whether expired sessions are collected;
- **the version of HumHub** — whether a newer release exists.

## The alerts

When a check starts failing, the administrators receive an alert —
once. It arrives twice, on purpose: as a mail sent immediately, and as a
notification of HumHub in the bell. The notifications of HumHub travel on
the queue, so when the queue itself is stuck the mail is the one that
reaches you. If the failure continues, the alert is not repeated before the next
day: you already know. When the check recovers, you receive one more
notification, because knowing the emergency ended is information too — after
an hour without problems (six for the errors in the log), so that a value that
swings around its threshold does not write to you all day.
Some measurements oscillate naturally — the queue fills during a burst
and empties after — so a check alerts only after failing a few times in a
row. If the mail server is down when an alert starts, the mail is tried again
until it leaves, or until the next reminder. The result: when System Health writes to you, it is worth reading.

## Settings

- **Retention of the measurements** — days the samples are kept (default
  90; they are operational memory, not history);
- **alerts** — enabled by default; you can silence them without losing
  the page, which then says so at the top;
- **additional mail addresses** — up to ten, for example the address of who
  runs the server: they receive the mails, not the notifications;
- **queue depth thresholds** — how many waiting jobs worry you and how
  many alarm you; the right number depends on the size of your community;
- **errors per day thresholds** — same idea;
- **status endpoint** — off by default; see below.

## The status endpoint — for your uptime monitor

If the cron of HumHub stops, nothing inside the instance runs any more —
this module included — so nobody would write to you. The answer is an
external monitor (Uptime Kuma, UptimeRobot, Nagios, any will do) that
calls

```
https://your-community/system-health/status?token=…
```

and gets HTTP `200` when everything is fine and `503` when a check is in
error, the module has not run for too long or the cron has never recorded a
run. Enable it in the settings
and generate the token there: it is shown once, copy it into the
monitor. The answer contains only the names and the states of the
checks, no details. The same monitor also tells you when the site is down
altogether.

If your monitor can send a header, use `X-System-Health-Token: …` with the
address without `?token=`: the web server writes the addresses in its log, not
the headers.

## What the module does not watch — read this once

- **the mail**: there is no mail queue inside HumHub to inspect. Mail
  failures surface as errors in the log and are caught there. On the page
  you find a button to send yourself a test mail — the honest way to
  answer "does mail work?";
- **CPU, RAM, free disk of the server**: they belong to the system layer
  and a PHP module cannot read them reliably — use the tools of your
  hosting for those. What this module measures is what it can see
  truthfully: how fast your data grow, which is the number you actually
  need;
- **the site being down altogether**: nothing inside a system can notice
  the system itself is down. For that you need an external probe —
  point it at the status endpoint and it covers both cases.

## The cost on your instance

Practically zero: nothing runs in the pages of your users — no hooks, no
widgets; the status endpoint is called by your monitor, not by them. The measurements are a few fast queries every fifteen minutes in
the cron run; the expensive ones (sizing the database, scanning the
uploads) run once a day inside the daily cron. The module writes only in
its own two tables.

The scan of the uploads stops after 60 seconds, because the cron of HumHub
waits for it. If your storage needs more, the check *Storage growth* says so:
run `php yii system-health/daily` once a day in a cron job of its own, where
the scan has no limit. The limit can be changed in
`protected/config/common.php`:

```php
'modules' => [
    'system-health' => ['uploadsScanSeconds' => 120],
],
```

Keep it well below ten minutes: after that the cron counts as stopped.

With `'uploadsScanSeconds' => 0` the cron does not scan the uploads at all.
Use it together with the cron job of its own for
`php yii system-health/daily`: the check *Storage growth* then uses the
measurement of that job, and says so if it is more than 36 hours old.

## Console

For your shell scripts and your own monitoring:

```
php yii system-health/status
```

prints the state of the checks, one per line — suitable for a quick look
or a cron-based external watchdog. The exit code is 0 when nothing is in
error or stale and the cron has recorded a run, 1 otherwise.

```
php yii system-health/run
php yii system-health/daily
```

run a round now instead of waiting for the cron — useful right after the
installation, to see the checks filled in.

## Disabling

Disabling the module drops its tables and settings: the measurements
collected so far are lost. Nothing else in your instance is touched — the
module never wrote anywhere else, so nothing needs cleaning.
