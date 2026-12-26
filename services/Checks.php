<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\systemHealth\services;

use humhub\modules\admin\libs\HumHubAPI;
use humhub\modules\queue\driver\MySQL as MySQLQueue;
use humhub\modules\queue\interfaces\QueueInfoInterface;
use humhub\modules\systemHealth\models\Check;
use humhub\modules\systemHealth\Module;
use InvalidArgumentException;
use ReflectionClass;
use Throwable;
use Yii;
use yii\db\Query;

/**
 * Evaluates the health checks and keeps their state.
 *
 * Every check is a small piece of code with an id, a schedule and a
 * threshold. Its state — one row of system_health_check, updated in
 * place — is what makes the alerts honest: since when the check fails,
 * how many times in a row, when the administrators were last told. A
 * check that cannot evaluate says "unknown" and why, never "ok": a
 * monitoring that silently cannot see is dangerous (docs/DESIGN.md).
 *
 * The evaluations (evaluateFast(), evaluateDaily()) only read; the cron
 * rounds store them through updateState(), the only writer of the state.
 */
class Checks
{
    /** The states. */
    public const STATUS_UNKNOWN = 0;
    public const STATUS_OK = 1;
    public const STATUS_WARNING = 2;
    public const STATUS_ERROR = 3;

    /** The alerts the state machine can send (see transition()). */
    public const ALERT_FAILING = 'failing';
    public const ALERT_WORSE = 'worse';
    public const ALERT_REMINDER = 'reminder';
    public const ALERT_RECOVERED = 'recovered';

    /**
     * The checks whose measurement oscillates naturally — a burst fills
     * the queue and it empties after — and so alert only after
     * Module::$flapThreshold failures in a row. The others alert at the
     * first failure: one failure is already a fact.
     *
     * Only fast checks belong here. A daily check is already an average
     * over a whole day: errors.rate over the threshold for 24 hours does
     * not oscillate like the depth of the queue, and a flap threshold of
     * 2 on it would mean two days of silence before the first alert.
     */
    public const FLAPPING_CHECKS = ['queue.depth'];

    /**
     * The checks evaluated at every round of the cron, fast ones only:
     * arithmetic on numbers already at hand, never heavy scans.
     */
    public const FAST_CHECKS = [
        'cron.alive',     // no cronLastRun for longer than a few minutes
        'cron.daily',     // no cronLastDailyRun for longer than a day plus margin
        'queue.depth',    // waiting jobs over the threshold
        'queue.stuck',    // a job reserved for longer than an hour
        'queue.consuming',// the oldest due job waits too long (queue.oldest_wait)
        'errors.rate',    // errors in the Yii log in the last 24 hours over the threshold
    ];

    /**
     * The checks evaluated once a day, the ones that need heavy scans or
     * a day of data.
     */
    public const DAILY_CHECKS = [
        'storage.growth', // the trend of the uploads and of the database
        'sessions.gc',    // expired sessions accumulating
        'db.size',        // the size of the database and its growth
        'humhub.version', // a newer HumHub exists
    ];

    /**
     * The checks that never alert: they are shown on the page and in the
     * endpoint, but nobody is mailed for them. db.size is informative;
     * humhub.version is already notified by the core (CheckForNewVersion),
     * a second alert would be noise. Their state still moves.
     */
    public const SILENT_CHECKS = ['db.size', 'humhub.version'];

    /** A day check (cron.daily) fails after this many hours without a daily run. */
    public const DAILY_RUN_MAX_HOURS = 26;

    /** storage.growth warns above this growth over 30 days (0.5 = 50 %). */
    public const GROWTH_WARNING_RATIO = 0.5;

    /**
     * Below this growth over 30 days (1 GB) storage.growth never warns,
     * whatever the ratio: a young community that goes from 20 to 23 MB in a
     * week grows by 64 % a month, and no disk notices.
     */
    public const GROWTH_MIN_BYTES = 1073741824;

    /** Days of history storage.growth needs at least; 30 are preferred. */
    public const GROWTH_MIN_DAYS = 7;

    /** Hours a complete measurement of the storage stands in for a scan that did not finish. */
    public const GROWTH_CURRENT_HOURS = 36;

    /** sessions.gc warns when the expired sessions are more than this many… */
    public const SESSIONS_EXPIRED_MIN = 10000;

    /** …and more than this many times the valid ones. */
    public const SESSIONS_EXPIRED_RATIO = 10;

    /**
     * Tolerance on GROWTH_MIN_DAYS. The daily round never runs at the same
     * second, and the clock changes twice a year: with a retention of seven
     * days, the sample of seven days ago is the only one that can serve.
     */
    public const GROWTH_TOLERANCE_SECONDS = 7200;

    /** sessions.gc says "unknown" when the last measurement is older than this. */
    public const SESSIONS_MAX_HOURS = 24;

    /** errors.rate below the thresholds says "unknown" with less history than this. */
    public const ERRORS_MIN_HOURS = 20;

    /**
     * Fine rounds in a row before errors.rate counts as recovered (six hours
     * at 15 minutes). It is a sum over 24 hours, which moves slowly: near the
     * threshold it can go below it and back for hours.
     */
    public const ERRORS_RECOVERY_ROUNDS = 24;

    /**
     * Tolerance on the repeat interval of the reminders of the daily checks:
     * the daily round never runs at the same second, and once a year the day
     * has 23 hours. Without it a round three seconds early leaves the
     * reminder to the next day.
     */
    public const REMINDER_TOLERANCE_SECONDS = 7200;

    /**
     * Evaluates the fast checks and updates their state.
     */
    public static function runFast(array $measured, int $now): void
    {
        foreach (self::evaluateFast($measured, $now) as $check => [$status, $message, $details]) {
            self::updateState($check, $status, $message, $details, $now);
        }
    }

    /**
     * Evaluates the daily checks and updates their state.
     */
    public static function runDaily(array $measured, int $now): void
    {
        foreach (self::evaluateDaily($measured, $now) as $check => [$status, $message, $details]) {
            self::updateState($check, $status, $message, $details, $now);
        }
    }

    /**
     * The fast checks, evaluated without writing anything: the cron round
     * stores them through runFast(); the page and the endpoint can read
     * them live without moving the alert machine.
     *
     * $measured is what Sampler::sampleFast() returned, [metric =>
     * [dimension => value]]. A metric absent from it was not measured:
     * the check says "unknown" and why, never "ok".
     *
     * @return array<string, array{0: int, 1: Message, 2: array}> check => [status, message, details]
     */
    public static function evaluateFast(array $measured, int $now): array
    {
        return [
            'cron.alive' => self::guarded(fn() => self::cronAlive($now)),
            'cron.daily' => self::guarded(fn() => self::cronDaily($now)),
            'queue.depth' => self::guarded(fn() => self::queueDepth($measured)),
            'queue.stuck' => self::guarded(fn() => self::queueStuck($measured)),
            'queue.consuming' => self::guarded(fn() => self::queueConsuming($measured)),
            // On the stored samples, this round included: one cheap query, and
            // a burst of errors is told within a round instead of a day.
            'errors.rate' => self::guarded(fn() => self::errorsRate($now)),
        ];
    }

    /**
     * The daily checks, evaluated without writing anything.
     *
     * $measured is what Sampler::sampleDaily() returned; the checks that
     * need a history (growth, sessions) read the
     * stored samples.
     *
     * @return array<string, array{0: int, 1: Message, 2: array}>
     */
    public static function evaluateDaily(array $measured, int $now): array
    {
        return [
            'storage.growth' => self::guarded(fn() => self::storageGrowth($measured, $now)),
            'sessions.gc' => self::guarded(fn() => self::sessionsGc($now)),
            'db.size' => self::guarded(fn() => self::dbSize($measured)),
            'humhub.version' => self::guarded(fn() => self::humhubVersion()),
        ];
    }

    /**
     * The checks a reader evaluates live, now: those of the cron, which
     * need no measurement — only the settings the core writes at every
     * run. The cron cannot report its own death; the readers can.
     *
     * @return array<string, array{0: int, 1: Message, 2: array}>
     */
    public static function evaluateLive(int $now): array
    {
        return [
            'cron.alive' => self::guarded(fn() => self::cronAlive($now)),
            'cron.daily' => self::guarded(fn() => self::cronDaily($now)),
        ];
    }

    // --- The fast checks. ---

    private static function cronAlive(int $now): array
    {
        $minutes = self::cronSilentMinutes($now);
        if ($minutes === null) {
            return [self::STATUS_UNKNOWN, Message::t('The cron of HumHub has never recorded a run.'), []];
        }
        $limit = max(1, self::module()->cronSilentMinutes);
        $details = ['minutes' => $minutes, 'limit' => $limit];
        if ($minutes > $limit) {
            return [self::STATUS_ERROR, Message::t('The cron of HumHub has not run for {minutes} minutes.', ['minutes' => $minutes]), $details];
        }
        return [self::STATUS_OK, Message::t('The cron of HumHub runs.'), $details];
    }

    private static function cronDaily(int $now): array
    {
        $last = (int)Yii::$app->settings->getUncached('cronLastDailyRun');
        if ($last <= 0) {
            return [self::STATUS_UNKNOWN, Message::t('The daily cron of HumHub has never recorded a run.'), []];
        }
        $hours = (int)floor(max(0, $now - $last) / 3600);
        $details = ['hours' => $hours, 'limit' => self::DAILY_RUN_MAX_HOURS];
        if ($hours > self::DAILY_RUN_MAX_HOURS) {
            return [self::STATUS_ERROR, Message::t('The daily cron of HumHub has not run for {hours} hours.', ['hours' => $hours]), $details];
        }
        return [self::STATUS_OK, Message::t('The daily cron of HumHub runs.'), $details];
    }

    private static function queueDepth(array $measured): array
    {
        if (!isset($measured['queue.waiting'][''])) {
            return self::queueUnknown(Message::t('the depth of the queue'));
        }
        $waiting = (int)$measured['queue.waiting'][''];
        $warning = self::intSetting('queueDepthWarning', Module::DEFAULT_QUEUE_DEPTH_WARNING);
        $error = max($warning, self::intSetting('queueDepthError', Module::DEFAULT_QUEUE_DEPTH_ERROR));
        $details = ['waiting' => $waiting, 'warning' => $warning, 'error' => $error];

        return [self::level($waiting, $warning, $error), Message::t('{count} jobs are waiting in the queue.', ['count' => $waiting]), $details];
    }

    private static function queueStuck(array $measured): array
    {
        if (!isset($measured['queue.stuck'][''])) {
            return self::queueUnknown(Message::t('the stuck jobs'));
        }
        $stuck = (int)$measured['queue.stuck'][''];
        $seconds = max(60, self::module()->stuckJobSeconds);
        $minutes = (int)round($seconds / 60);
        $details = ['stuck' => $stuck, 'seconds' => $seconds];
        if ($stuck > 0) {
            return [self::STATUS_ERROR, Message::t('{count} jobs have been reserved for more than {minutes} minutes without finishing.', ['count' => $stuck, 'minutes' => $minutes]), $details];
        }
        return [self::STATUS_OK, Message::t('No job is stuck.'), $details];
    }

    private static function queueConsuming(array $measured): array
    {
        if (!isset($measured['queue.oldest_wait'][''])) {
            return self::queueUnknown(Message::t('whether the queue is consumed'));
        }
        $wait = (int)$measured['queue.oldest_wait'][''];
        $limit = max(1, self::module()->queueSilentMinutes) * 60;
        $minutes = (int)floor($wait / 60);
        $details = ['oldest_wait' => $wait, 'limit' => $limit];
        if ($wait > $limit) {
            return [self::STATUS_ERROR, Message::t('The oldest due job has been waiting for {minutes} minutes: nobody is consuming the queue.', ['minutes' => $minutes]), $details];
        }
        return [self::STATUS_OK, Message::t('The queue is consumed.'), $details];
    }

    /**
     * Why a queue measurement is missing: a driver without a queue to
     * watch, a driver that cannot tell, or a measurement that failed.
     */
    private static function queueUnknown(Message $what): array
    {
        $queue = Yii::$app->queue;
        $driver = (new ReflectionClass($queue))->getShortName();
        if (!$queue instanceof QueueInfoInterface) {
            return [self::STATUS_UNKNOWN, Message::t('Not applicable: the queue driver {driver} runs the jobs at once, there is no queue to watch.', ['driver' => $driver]), ['driver' => $driver]];
        }
        if (!$queue instanceof MySQLQueue) {
            return [self::STATUS_UNKNOWN, Message::t('The queue driver {driver} cannot tell {what} (MySQL driver only).', ['driver' => $driver, 'what' => $what]), ['driver' => $driver]];
        }
        return [self::STATUS_UNKNOWN, Message::t('Could not measure {what}: see the log of HumHub (category system-health).', ['what' => $what]), ['driver' => $driver]];
    }

    // --- The daily checks. ---

    /**
     * The errors of the last 24 hours, summed from the stored samples
     * (the log of HumHub is cleaned by the core, the samples are not).
     * A count over the thresholds is a fact even with a short history; a
     * count below them is "ok" only with most of a day measured.
     */
    private static function errorsRate(int $now): array
    {
        $since = date('Y-m-d H:i:s', $now - 86400);
        $row = (new Query())
            ->select([
                'errors' => "SUM(CASE WHEN [[dimension]] = 'error' THEN [[value]] ELSE 0 END)",
                'warnings' => "SUM(CASE WHEN [[dimension]] = 'warning' THEN [[value]] ELSE 0 END)",
                'first' => 'MIN([[sampled_at]])',
            ])
            ->from('system_health_sample')
            ->where(['metric' => 'errors.count'])
            ->andWhere(['>', 'sampled_at', $since])
            ->one();

        if ($row === false || $row['first'] === null) {
            return [self::STATUS_UNKNOWN, Message::t('No measurement of the errors in the last 24 hours.'), []];
        }

        $errors = (int)$row['errors'];
        $warning = self::intSetting('errorsPerDayWarning', Module::DEFAULT_ERRORS_PER_DAY_WARNING);
        $error = max($warning, self::intSetting('errorsPerDayError', Module::DEFAULT_ERRORS_PER_DAY_ERROR));
        $hours = (int)floor(max(0, $now - (int)strtotime($row['first'])) / 3600);
        $details = ['errors' => $errors, 'warnings' => (int)$row['warnings'], 'hours' => $hours, 'warning' => $warning, 'error' => $error];
        $status = self::level($errors, $warning, $error);

        if ($status === self::STATUS_OK && $hours < self::ERRORS_MIN_HOURS) {
            return [self::STATUS_UNKNOWN, Message::t('Only {hours} hours of measurements: {count} errors so far.', ['hours' => $hours, 'count' => $errors]), $details];
        }
        return [$status, Message::t('{count} errors in the log in the last 24 hours.', ['count' => $errors]), $details];
    }

    /**
     * The growth of the database and of the uploads together, over 30
     * days — or over the history there is, at least GROWTH_MIN_DAYS,
     * brought to 30 days in proportion.
     */
    private static function storageGrowth(array $measured, int $now): array
    {
        if (isset($measured['db.size']['total'], $measured['storage.uploads']['total'])) {
            $current = (int)$measured['db.size']['total'] + (int)$measured['storage.uploads']['total'];
        } elseif (($measured['storage.uploads'] ?? null) === []) {
            // The scan ran out of time in the cron. Where the storage is
            // that large, "yii system-health/daily" scans without a limit:
            // its measurement is worth a day.
            $last = self::storageBaseline($now, SORT_DESC);
            if ($last === null || $last[0] < $now - self::GROWTH_CURRENT_HOURS * 3600) {
                $seconds = self::module()->uploadsScanSeconds;
                if ($seconds <= 0) {
                    return [self::STATUS_UNKNOWN, Message::t('The scan of the uploads is off in the cron, and "yii system-health/daily" has not measured them in the last {hours} hours. Run it once a day in a cron job of its own.', ['hours' => self::GROWTH_CURRENT_HOURS]), ['seconds' => $seconds]];
                }
                return [self::STATUS_UNKNOWN, Message::t('The scan of the uploads did not finish within the {seconds} seconds it may take in the cron. Run "yii system-health/daily" once a day in a cron job of its own: it has no limit.', ['seconds' => $seconds]), ['seconds' => $seconds]];
            }
            $current = $last[1];
        } else {
            return [self::STATUS_UNKNOWN, Message::t('The size of the database or of the uploads could not be measured today.'), []];
        }

        $base = self::storageBaseline($now - 30 * 86400, SORT_DESC)
            ?? self::storageBaseline($now - self::GROWTH_MIN_DAYS * 86400 + self::GROWTH_TOLERANCE_SECONDS, SORT_ASC);
        if ($base === null) {
            return [self::STATUS_UNKNOWN, Message::t('Not enough history yet: the growth needs {days} days of measurements.', ['days' => self::GROWTH_MIN_DAYS]), ['current' => $current]];
        }

        [$baseAt, $baseSize] = $base;
        if ($baseSize <= 0) {
            return [self::STATUS_UNKNOWN, Message::t('The size measured at the start of the period is zero.'), ['current' => $current]];
        }
        $days = max(1, (int)round(($now - $baseAt) / 86400));
        $ratio = ($current - $baseSize) / $baseSize * ($days < 30 ? 30 / $days : 1);
        $percent = (int)round($ratio * 100);
        $details = ['current' => $current, 'base' => $baseSize, 'days' => $days, 'percent_30_days' => $percent];

        if ($ratio > self::GROWTH_WARNING_RATIO && $ratio * $baseSize < self::GROWTH_MIN_BYTES) {
            return [self::STATUS_OK, Message::t('The database and the uploads grow by {percent} % in 30 days, but they are still small ({from} → {to} in {days} days).', ['percent' => $percent, 'from' => self::bytes($baseSize), 'to' => self::bytes($current), 'days' => $days]), $details];
        }
        if ($ratio > self::GROWTH_WARNING_RATIO) {
            return [self::STATUS_WARNING, Message::t('The database and the uploads grow by {percent} % in 30 days ({from} → {to} in {days} days).', ['percent' => $percent, 'from' => self::bytes($baseSize), 'to' => self::bytes($current), 'days' => $days]), $details];
        }
        if ($percent <= 0) {
            // A size that stays or drops is not growth: "grow by -40 %"
            // would be a sentence nobody can act on.
            return [self::STATUS_OK, Message::t('The database and the uploads do not grow ({from} → {to} in {days} days).', ['from' => self::bytes($baseSize), 'to' => self::bytes($current), 'days' => $days]), $details];
        }
        return [self::STATUS_OK, Message::t('The database and the uploads grow by {percent} % in 30 days.', ['percent' => $percent]), $details];
    }

    /**
     * A stored daily round with both totals, at or before $before: the
     * latest of them (SORT_DESC) or the oldest (SORT_ASC).
     *
     * @return array{0: int, 1: int}|null [time, size]
     */
    private static function storageBaseline(int $before, int $order): ?array
    {
        $row = (new Query())
            ->select(['at' => 'sampled_at', 'size' => 'SUM([[value]])', 'n' => 'COUNT(*)'])
            ->from('system_health_sample')
            ->where(['OR', ['metric' => 'db.size', 'dimension' => 'total'], ['metric' => 'storage.uploads', 'dimension' => 'total']])
            ->andWhere(['<=', 'sampled_at', date('Y-m-d H:i:s', $before)])
            ->groupBy('sampled_at')
            ->having(['n' => 2])
            ->orderBy(['sampled_at' => $order])
            ->limit(1)
            ->one();

        return $row === false ? null : [(int)strtotime($row['at']), (int)$row['size']];
    }

    /**
     * Expired sessions piling up: the garbage collector of the sessions
     * does not run (PHP session.gc_probability set to 0, as some
     * distributions do, with no system job in its place).
     */
    private static function sessionsGc(int $now): array
    {
        $last = (new Query())->from('system_health_sample')->where(['metric' => 'sessions.expired'])->max('sampled_at');
        if ($last === null) {
            return [self::STATUS_UNKNOWN, Message::t('The sessions have not been measured yet.'), []];
        }
        if ((int)strtotime($last) < $now - self::SESSIONS_MAX_HOURS * 3600) {
            // The measurement stopped working: an old number would say "ok"
            // for as long as the samples are kept.
            return [self::STATUS_UNKNOWN, Message::t('No measurement of the sessions in the last 24 hours.'), []];
        }
        $values = (new Query())
            ->select(['value', 'metric'])
            ->from('system_health_sample')
            ->where(['metric' => ['sessions.valid', 'sessions.expired'], 'sampled_at' => $last])
            ->indexBy('metric')
            ->column();
        if (!isset($values['sessions.valid'], $values['sessions.expired'])) {
            return [self::STATUS_UNKNOWN, Message::t('The last measurement of the sessions is incomplete.'), []];
        }

        $valid = (int)$values['sessions.valid'];
        $expired = (int)$values['sessions.expired'];
        $details = ['valid' => $valid, 'expired' => $expired];
        if ($expired > self::SESSIONS_EXPIRED_MIN && $expired > self::SESSIONS_EXPIRED_RATIO * $valid) {
            return [self::STATUS_WARNING, Message::t('{expired} expired sessions are kept for {valid} valid ones: the garbage collector of the sessions does not seem to run.', ['expired' => $expired, 'valid' => $valid]), $details];
        }
        return [self::STATUS_OK, Message::t('{valid} valid sessions, {expired} expired.', ['valid' => $valid, 'expired' => $expired]), $details];
    }

    private static function dbSize(array $measured): array
    {
        if (!isset($measured['db.size']['total'])) {
            return [self::STATUS_UNKNOWN, Message::t('The size of the database could not be measured today.'), []];
        }
        $size = (int)$measured['db.size']['total'];
        return [self::STATUS_OK, Message::t('The database takes {size}.', ['size' => self::bytes($size)]), ['size' => $size]];
    }

    /**
     * The latest version, from the cache of the core (the request to the
     * HumHub API is made at most once per cache lifetime). Silent: the
     * core notifies the administrators of a new version itself.
     */
    private static function humhubVersion(): array
    {
        if (empty(Yii::$app->params['humhub']['apiEnabled'])) {
            return [self::STATUS_UNKNOWN, Message::t('The HumHub API is disabled in the configuration: the latest version is not known.'), []];
        }
        $latest = HumHubAPI::getLatestHumHubVersion();
        $installed = Yii::$app->version;
        if (empty($latest)) {
            return [self::STATUS_UNKNOWN, Message::t('The latest version of HumHub could not be read.'), ['installed' => $installed]];
        }
        $details = ['installed' => $installed, 'latest' => (string)$latest];
        if (version_compare((string)$latest, $installed, '>')) {
            return [self::STATUS_WARNING, Message::t('HumHub {latest} is available (installed: {installed}).', ['latest' => $latest, 'installed' => $installed]), $details];
        }
        return [self::STATUS_OK, Message::t('HumHub {installed} is the latest version.', ['installed' => $installed]), $details];
    }

    // --- Labels. ---

    /**
     * The name of a check for the administrators; the id itself when the
     * check is unknown (a row left by an older version).
     */
    public static function label(string $check): string
    {
        return match ($check) {
            'cron.alive' => Yii::t('SystemHealthModule.base', 'Cron'),
            'cron.daily' => Yii::t('SystemHealthModule.base', 'Daily cron'),
            'queue.depth' => Yii::t('SystemHealthModule.base', 'Queue depth'),
            'queue.stuck' => Yii::t('SystemHealthModule.base', 'Stuck jobs'),
            'queue.consuming' => Yii::t('SystemHealthModule.base', 'Queue workers'),
            'errors.rate' => Yii::t('SystemHealthModule.base', 'Errors in the log'),
            'storage.growth' => Yii::t('SystemHealthModule.base', 'Storage growth'),
            'sessions.gc' => Yii::t('SystemHealthModule.base', 'Expired sessions'),
            'db.size' => Yii::t('SystemHealthModule.base', 'Database size'),
            'humhub.version' => Yii::t('SystemHealthModule.base', 'HumHub version'),
            default => $check,
        };
    }

    public static function statusLabel(int $status): string
    {
        return match ($status) {
            self::STATUS_OK => Yii::t('SystemHealthModule.base', 'OK'),
            self::STATUS_WARNING => Yii::t('SystemHealthModule.base', 'Warning'),
            self::STATUS_ERROR => Yii::t('SystemHealthModule.base', 'Error'),
            default => Yii::t('SystemHealthModule.base', 'Unknown'),
        };
    }

    /**
     * Every check of the catalogue, in the order of the page.
     *
     * @return string[]
     */
    public static function all(): array
    {
        return array_merge(self::FAST_CHECKS, self::DAILY_CHECKS);
    }

    // --- Helpers. ---

    /**
     * Runs one evaluation; an exception becomes "unknown" with the reason,
     * never an exception out of the round.
     */
    private static function guarded(callable $evaluate): array
    {
        try {
            return $evaluate();
        } catch (Throwable $e) {
            Yii::error('Evaluation failed: ' . $e->getMessage(), 'system-health');
            return [self::STATUS_UNKNOWN, Message::t('The check failed: {error}', ['error' => mb_substr($e->getMessage(), 0, 200)]), []];
        }
    }

    private static function level(int $value, int $warning, int $error): int
    {
        if ($value >= $error) {
            return self::STATUS_ERROR;
        }
        return $value >= $warning ? self::STATUS_WARNING : self::STATUS_OK;
    }

    /**
     * A positive integer setting of the module, or its default when it is
     * missing or not a positive number.
     */
    private static function intSetting(string $name, int $default): int
    {
        $value = (int)self::module()->settings->get($name, $default);
        return $value > 0 ? $value : $default;
    }

    private static function bytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        $value = (float)$bytes;
        while ($value >= 1024 && $i < count($units) - 1) {
            $value /= 1024;
            $i++;
        }
        return ($i === 0 ? (string)$bytes : number_format($value, 1, '.', '')) . ' ' . $units[$i];
    }

    private static function module(): Module
    {
        /** @var Module $module */
        $module = Yii::$app->getModule('system-health');
        return $module;
    }

    /**
     * Writes the state of a check and drives the alert machine: the flap
     * threshold before the first alert, the throttle while the failure
     * continues, the notification of the recovery. The rules are in
     * transition(); this method loads the row, applies them, saves, and
     * only then hands the alert to Alerts.
     *
     * The order matters: the state is saved before the alert is sent. If
     * the mail fails, the alert is lost until the reminder — but an alert
     * is never sent twice because a save failed after it
     * (docs/DESIGN.md: "a retry never duplicates it").
     *
     * Called by the cron rounds only. The live evaluations of the page, of
     * the endpoint and of the console command read the checks without
     * writing: they must not move the machine, or opening the page would
     * send alerts.
     *
     * Never throws: a broken state table must not take the cron down. The
     * error goes to the Yii log, the check keeps its previous state.
     *
     * @return string|null the alert sent (ALERT_*), or null
     */
    public static function updateState(string $check, int $status, string|Message $message, array $details = [], ?int $now = null): ?string
    {
        try {
            /** @var Module $module */
            $module = Yii::$app->getModule('system-health');

            $row = Check::findOne(['check_id' => $check]);
            if ($row === null) {
                $row = new Check();
                $row->loadDefaultValues();
                $row->check_id = $check;
            }

            $now ??= time();
            $notifiedAt = $row->notified_at;
            $notifiedStatus = (int)$row->notified_status;
            $silent = in_array($check, self::SILENT_CHECKS, true);
            [$state, $alert] = self::transition(
                self::stateOf($row),
                $status,
                $now,
                in_array($check, self::FLAPPING_CHECKS, true) ? max(1, $module->flapThreshold) : 1,
                self::repeatSeconds($check, max(1, $module->alertRepeatHours) * 3600),
                self::recoveryRounds($check),
            );

            $row->status = $state['status'];
            $row->consecutive_failures = $state['consecutive_failures'];
            $row->failing_since = self::toDate($state['failing_since']);
            $row->notified_at = self::toDate($state['notified_at']);
            $row->notified_status = $state['notified_status'];
            if ($alert !== null && ($silent || (int)$module->settings->get('alertsEnabled', 1) !== 1 || !Alerts::hasRecipients())) {
                // Not sent: the page must not show the date of an alert that
                // nobody received. The one sent before the silence stays, with
                // the status it told: a failure that got worse meanwhile is
                // told at the first round after the silence, not at the next
                // reminder.
                $alert = null;
                $row->notified_at = $silent || $status === self::STATUS_OK ? null : $notifiedAt;
                if ($row->notified_at !== null) {
                    $row->notified_status = $notifiedStatus;
                }
            }
            $row->last_ok_at = self::toDate($state['last_ok_at']);
            $row->last_run_at = self::toDate($now);
            // The text in the source language as a fallback (CSV, console,
            // old readers); the source and the parameters in the details,
            // translated by every reader in their own language (Message).
            if ($message instanceof Message) {
                $details[Message::DETAILS_KEY] = $message->toArray();
                $message = $message->render('en-US');
            }
            $row->message = mb_substr($message, 0, 255);
            $row->details = $details === [] ? null : json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            if (!$row->save(false)) {
                Yii::error('Could not save the state of the check ' . $check, 'system-health');
                return null;
            }

            // Silenced alerts still move the machine: when the alerts are
            // enabled again, an old failure is not announced as new — the
            // reminder will tell it, if it is still there.
            if ($alert !== null) {
                Alerts::send($alert, $row, $now);
            }

            return $alert;
        } catch (Throwable $e) {
            Yii::error('Check ' . $check . ': ' . $e->getMessage(), 'system-health');
            return null;
        }
    }

    /**
     * The rules of the alerts, without the database: a pure function, so
     * that every transition can be tested on its own.
     *
     * $state holds unix times (or null) and integers:
     * status, consecutive_failures, failing_since, notified_at,
     * notified_status, last_ok_at.
     *
     * - ok: the failure, if any, is over. If the administrators were told
     *   of it, it must stay ok for $recoverAfter evaluations in a row, then
     *   they are told it recovered — once; every counter resets. Until then
     *   the failure is still open: a check that fails again goes on with
     *   the same one, without a new alert. consecutive_failures counts
     *   those fine evaluations below zero (-1, -2, ...), so the column
     *   needs no sibling.
     *   A failure that never reached the threshold ends in silence.
     * - unknown: the check cannot see. No alert, and the failure columns
     *   are kept: not seeing is not healing. When the check sees again,
     *   it goes on from where it was — a failure already told is not told
     *   again as new, and a recovery is still announced.
     * - warning, error: one more failure in a row. Below the threshold,
     *   silence (the flapping checks need a few in a row). Then: the first
     *   alert ("failing"); an alert when it gets worse than what was told
     *   (warning → error, "worse"); otherwise a reminder once the repeat
     *   interval has passed since the last alert. A failure that improves
     *   (error → warning) is not announced: it is still a failure, and the
     *   reminder will carry the current status.
     *
     * @return array{0: array, 1: string|null} the new state and the alert
     *         to send (ALERT_*), or null
     */
    public static function transition(array $state, int $status, int $now, int $threshold, int $repeatSeconds, int $recoverAfter = 1): array
    {
        if (!in_array($status, [self::STATUS_UNKNOWN, self::STATUS_OK, self::STATUS_WARNING, self::STATUS_ERROR], true)) {
            throw new InvalidArgumentException('Unknown status ' . $status);
        }

        $state['status'] = $status;

        if ($status === self::STATUS_UNKNOWN) {
            return [$state, null];
        }

        if ($status === self::STATUS_OK) {
            // A failure seen while the alerts were silenced has no date:
            // nobody was told of it, and its end is no news.
            $alert = $state['notified_status'] > 0 && $state['notified_at'] !== null ? self::ALERT_RECOVERED : null;
            $state['last_ok_at'] = $now;
            $fine = min(0, $state['consecutive_failures']) - 1;
            if ($alert !== null && -$fine < $recoverAfter) {
                $state['consecutive_failures'] = $fine;
                return [$state, null];
            }
            $state['consecutive_failures'] = 0;
            $state['failing_since'] = null;
            $state['notified_at'] = null;
            $state['notified_status'] = 0;
            return [$state, $alert];
        }

        $state['consecutive_failures'] = max(0, $state['consecutive_failures']) + 1;
        $state['failing_since'] ??= $now;

        // The threshold is for a failure nobody knows of yet.
        if ($state['notified_status'] === 0 && $state['consecutive_failures'] < $threshold) {
            return [$state, null];
        }

        $alert = null;
        if ($state['notified_status'] === 0) {
            $alert = self::ALERT_FAILING;
        } elseif ($status > $state['notified_status']) {
            $alert = self::ALERT_WORSE;
        } elseif ($state['notified_at'] === null || $now - $state['notified_at'] >= $repeatSeconds) {
            $alert = self::ALERT_REMINDER;
        }

        if ($alert !== null) {
            $state['notified_at'] = $now;
            $state['notified_status'] = $status;
        }

        return [$state, $alert];
    }

    /** The repeat interval of the reminders of a check, with its tolerance. */
    private static function repeatSeconds(string $check, int $seconds): int
    {
        $tolerance = in_array($check, self::DAILY_CHECKS, true)
            ? min(self::REMINDER_TOLERANCE_SECONDS, intdiv($seconds, 10))
            : Rounds::TOLERANCE_SECONDS;

        return $seconds - $tolerance;
    }

    /**
     * Fine evaluations in a row that end a failure already told. One for the
     * daily checks: it is already a day.
     */
    private static function recoveryRounds(string $check): int
    {
        return match (true) {
            $check === 'errors.rate' => self::ERRORS_RECOVERY_ROUNDS,
            in_array($check, self::FAST_CHECKS, true) => max(1, self::module()->recoveryRounds),
            default => 1,
        };
    }

    /**
     * The state of a row in the form transition() works on.
     */
    private static function stateOf(Check $row): array
    {
        return [
            'status' => (int)$row->status,
            'consecutive_failures' => (int)$row->consecutive_failures,
            'failing_since' => self::toTime($row->failing_since),
            'notified_at' => self::toTime($row->notified_at),
            'notified_status' => (int)$row->notified_status,
            'last_ok_at' => self::toTime($row->last_ok_at),
        ];
    }

    private static function toTime(?string $date): ?int
    {
        if ($date === null || $date === '') {
            return null;
        }
        $time = strtotime($date);
        return $time === false ? null : $time;
    }

    /**
     * Dates are written in the time zone of the application, as the
     * tables of HumHub and community-insights do (date('Y-m-d H:i:s')).
     */
    private static function toDate(?int $time): ?string
    {
        return $time === null ? null : date('Y-m-d H:i:s', $time);
    }

    /**
     * Is the cron running? Read on the settings the core writes itself at
     * every run: cronLastRun, cronLastHourlyRun, cronLastDailyRun.
     */
    public static function cronSilentMinutes(?int $now = null): ?int
    {
        $lastRun = (int)Yii::$app->settings->getUncached('cronLastRun');
        if ($lastRun <= 0) {
            return null; // never recorded: unknown, not ok
        }
        // max(0, ...): a clock correction backwards must not report the
        // cron as running in the future.
        return max(0, (int)((($now ?? time()) - $lastRun) / 60));
    }
}
