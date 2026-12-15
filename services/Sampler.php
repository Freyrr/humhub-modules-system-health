<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\systemHealth\services;

use FilesystemIterator;
use humhub\modules\queue\driver\MySQL as MySQLQueue;
use humhub\modules\queue\interfaces\QueueInfoInterface;
use humhub\components\fs\LocalMountConfig;
use humhub\modules\systemHealth\Module;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;
use Yii;
use yii\db\Query;

/**
 * Records the measurements — the memory of the module.
 *
 * Same shape as the daily values of community-insights (metric,
 * dimension, value: a new measurement needs no migration), but sampled
 * during the day instead of once — the queue can fill up in an hour, and
 * health is exactly about seeing it.
 *
 * Two rounds exist because the costs differ by orders of magnitude: the
 * fast measurements (indexed counts) every few minutes, the expensive
 * ones (scanning the uploads, sizing the database) once a day.
 *
 * Every group of measurements runs in its own try/catch: a broken source
 * loses its own rows and writes the reason to the Yii log, never the
 * other measurements, never the cron. A measurement that cannot be taken
 * is absent — never written as 0: zero is a fact, absence is "unknown",
 * and the checks must be able to tell the two apart.
 *
 * The rounds return what they measured, as [metric => [dimension =>
 * value]], so the checks evaluate on the same numbers that were stored.
 */
class Sampler
{
    /** The largest tables recorded one by one in db.size, besides the total. */
    public const DB_TOP_TABLES = 10;

    /**
     * The measurements of every round: cheap queries only.
     *
     * - queue.waiting / delayed / reserved: QueueInfoInterface (MySQL, Redis)
     * - queue.stuck, queue.oldest_wait: the queue table (MySQL driver only)
     * - errors.count (error, warning): log entries since the previous round
     * - sessions.valid / sessions.expired: user_http_session
     */
    public static function sampleFast(?int $now = null): array
    {
        $now ??= time();
        $measured = [];
        self::collect($measured, 'queue', fn() => self::measureQueue($now));
        self::collect($measured, 'errors', fn() => self::measureErrors());
        self::collect($measured, 'sessions', fn() => self::measureSessions($now));
        $stored = self::store($measured, $now);
        // The bookmark of the log moves only once the counts are stored: a
        // failed insert leaves it where it was, and the next round counts
        // the same entries again — late, never lost.
        if ($stored && self::$pendingErrorLogId !== null) {
            self::module()->settings->set('lastErrorLogId', self::$pendingErrorLogId);
        }
        self::$pendingErrorLogId = null;
        return $measured;
    }

    /**
     * The measurements of the daily round: the heavy work.
     *
     * - db.size (total and the largest tables): information_schema
     * - storage.files: SUM(file.size), what HumHub believes it stores
     * - storage.uploads (total and per first-level directory): the disk
     *
     * In the cron the scan of the uploads has a time limit
     * (Module::$uploadsScanSeconds). When it does not finish,
     * "storage.uploads" is present but empty in the result: the checks can
     * say why the size is missing, and no row is stored. A limit of 0 (or
     * less) turns the scan off in the cron: the same empty result, without
     * reading the disk.
     *
     * $uploads is a scan already made by the caller, as scanUploads()
     * returns it: the console makes it without a limit, before the round.
     */
    public static function sampleDaily(?int $now = null, ?array $uploads = null): array
    {
        $now ??= time();
        $measured = [];
        self::collect($measured, 'db', fn() => self::measureDatabase());
        self::collect($measured, 'files', fn() => self::measureFiles());
        self::collect($measured, 'uploads', function () use (&$measured, $uploads) {
            $seconds = self::module()->uploadsScanSeconds;
            $rows = $uploads ?? ($seconds > 0 ? self::scanUploads($seconds) : null);
            if ($rows === null) {
                $measured['storage.uploads'] = [];
            }
            return $rows ?? [];
        });
        self::store($measured, $now);
        return $measured;
    }

    /**
     * Deletes the measurements older than the retention.
     *
     * @return int the rows deleted
     */
    public static function purge(?int $now = null): int
    {
        $now ??= time();
        $days = self::retentionDays();
        try {
            return Yii::$app->db->createCommand()
                ->delete('system_health_sample', ['<', 'sampled_at', date('Y-m-d H:i:s', $now - $days * 86400)])
                ->execute();
        } catch (Throwable $e) {
            Yii::error('Purge of the samples failed: ' . $e->getMessage(), 'system-health');
            return 0;
        }
    }

    /**
     * The retention in days, from the settings, kept within the bounds of
     * the module whatever the stored value says.
     */
    public static function retentionDays(): int
    {
        $days = (int)self::module()->settings->get('sampleRetentionDays', Module::DEFAULT_SAMPLE_RETENTION_DAYS);
        return max(Module::MIN_SAMPLE_RETENTION_DAYS, min(Module::MAX_SAMPLE_RETENTION_DAYS, $days));
    }

    // --- The fast round. ---

    private static function measureQueue(int $now): array
    {
        $queue = Yii::$app->queue;

        // Sync and Instant run the jobs inside the request that pushes
        // them: there is no queue to measure, and no row says so.
        if (!$queue instanceof QueueInfoInterface) {
            return [];
        }

        $rows = [
            ['queue.waiting', '', (int)$queue->getWaitingJobCount()],
            ['queue.delayed', '', (int)$queue->getDelayedJobCount()],
            ['queue.reserved', '', (int)$queue->getReservedJobCount()],
        ];

        // The done jobs are deliberately not measured: the MySQL driver
        // derives them from the AUTO_INCREMENT in information_schema,
        // which MySQL 8 caches for a day (information_schema_stats_expiry):
        // a delta on it would say "nothing consumed" on a healthy queue.
        // The age of the oldest waiting job answers "is anybody
        // consuming?" on the table itself.
        if ($queue instanceof MySQLQueue) {
            $stuckSince = $now - max(60, self::module()->stuckJobSeconds);
            $rows[] = ['queue.stuck', '', (int)(new Query())
                ->from($queue->tableName)
                ->andWhere(['channel' => $queue->channel])
                ->andWhere(['done_at' => null])
                ->andWhere(['<', 'reserved_at', $stuckSince])
                ->count('*', $queue->db)];

            // A job is due at pushed_at + delay: the delayed jobs not yet
            // due are not waiting for a worker, they are waiting for time.
            $oldestDue = (new Query())
                ->from($queue->tableName)
                ->andWhere(['channel' => $queue->channel])
                ->andWhere(['reserved_at' => null])
                ->andWhere('[[pushed_at]] + [[delay]] <= :now', [':now' => $now])
                ->min('[[pushed_at]] + [[delay]]', $queue->db);
            $rows[] = ['queue.oldest_wait', '', $oldestDue === null ? 0 : max(0, $now - (int)$oldestDue)];
        }

        return $rows;
    }

    /**
     * Counts the log entries written since the previous round, by level.
     *
     * The core cleans the log table (CleanupLog, the "delete all" button),
     * so the past is never recounted: the module remembers the last id it
     * counted (setting lastErrorLogId, saved only after the counts are
     * stored) and stores the count — the history
     * survives the cleanup. The first round only takes the bookmark: the
     * whole existing log is not "since the previous round".
     */
    /** The log id counted up to by this round, saved by sampleFast() after the store. */
    private static ?int $pendingErrorLogId = null;

    private static function measureErrors(): array
    {
        self::$pendingErrorLogId = null;
        $settings = self::module()->settings;
        $maxId = (new Query())->from('{{%log}}')->max('id');
        $maxId = $maxId === null ? 0 : (int)$maxId;
        // Not from the cache of the process: another one may have counted.
        $last = $settings->getUncached('lastErrorLogId');

        if ($last === null || $last === '') {
            $settings->set('lastErrorLogId', $maxId);
            return [];
        }

        $last = (int)$last;
        if ($maxId < $last) {
            // The table was truncated and the ids started again: every
            // entry there is new.
            $last = 0;
        }

        $counts = (new Query())
            // column() returns the first selected column: the count first,
            // indexed by the level.
            ->select(['n' => 'COUNT(*)', 'level'])
            ->from('{{%log}}')
            ->andWhere(['>', 'id', $last])
            ->andWhere(['<=', 'id', $maxId])
            ->andWhere(['level' => [1, 2]])
            ->groupBy('level')
            ->indexBy('level')
            ->column();

        self::$pendingErrorLogId = $maxId;

        return [
            ['errors.count', 'error', (int)($counts[1] ?? 0)],
            ['errors.count', 'warning', (int)($counts[2] ?? 0)],
        ];
    }

    /**
     * Valid and expired rows of user_http_session, in one aggregate query.
     * The table has no index on expire: this is one scan of a table that
     * community-insights already reads every minute; if the scan becomes
     * expensive, the table is too large — which is what sessions.gc is
     * about.
     */
    private static function measureSessions(int $now): array
    {
        $row = (new Query())
            ->select([
                'total' => 'COUNT(*)',
                'valid' => 'SUM(CASE WHEN [[expire]] > :now THEN 1 ELSE 0 END)',
            ])
            ->from('{{%user_http_session}}')
            ->addParams([':now' => $now])
            ->one();

        $total = (int)($row['total'] ?? 0);
        $valid = (int)($row['valid'] ?? 0);

        return [
            ['sessions.valid', '', $valid],
            ['sessions.expired', '', $total - $valid],
        ];
    }

    // --- The daily round. ---

    /**
     * The size of the database, total and of the largest tables. MySQL and
     * MariaDB only. MySQL 8 caches these statistics for up to a day: fine
     * for a daily trend, which is all this measurement is for.
     */
    private static function measureDatabase(): array
    {
        if (Yii::$app->db->getDriverName() !== 'mysql') {
            return [];
        }

        $tables = (new Query())
            ->select(['name' => 'TABLE_NAME', 'size' => '(DATA_LENGTH + INDEX_LENGTH)'])
            ->from('information_schema.TABLES')
            ->where('TABLE_SCHEMA = DATABASE()')
            ->orderBy(['size' => SORT_DESC])
            ->all();

        $total = 0;
        $rows = [];
        foreach ($tables as $i => $table) {
            $size = (int)$table['size'];
            $total += $size;
            if ($i < self::DB_TOP_TABLES) {
                $rows[] = ['db.size', mb_substr((string)$table['name'], 0, 190), $size];
            }
        }
        $rows[] = ['db.size', 'total', $total];

        return $rows;
    }

    /**
     * What HumHub believes it stores: the sum of file.size. The column is
     * a varchar since the first schema, hence the cast.
     */
    private static function measureFiles(): array
    {
        $sum = (new Query())
            ->from('{{%file}}')
            ->sum('CAST([[size]] AS UNSIGNED)');

        return [['storage.files', '', (int)$sum]];
    }

    /**
     * What the disk actually holds in the data directory of HumHub
     * (@webroot/uploads unless fs.mounts.data was moved), per first-level
     * directory (file, profile_image, ...) and in total. A data mount that is
     * not a local disk cannot be measured: no rows. The symbolic
     * links are not followed: a link to a shared volume would be counted
     * as ours, or twice. Unreadable directories are skipped, not fatal.
     *
     * $seconds limits the time of the scan (null: no limit). When it is
     * over the answer is null: a partial size would look like a size that
     * dropped, and the growth computed on it would be false.
     *
     * @return array<int, array{0: string, 1: string, 2: int}>|null
     */
    public static function scanUploads(?int $seconds = null): ?array
    {
        $deadline = $seconds === null ? null : microtime(true) + $seconds;
        $mount = Yii::$app->fs->getDataMountConfig();
        $root = $mount instanceof LocalMountConfig ? Yii::getAlias($mount->path, false) : false;
        if ($root === false || !is_dir($root)) {
            return [];
        }

        $sizes = [];
        $total = 0;
        foreach (new FilesystemIterator($root, FilesystemIterator::SKIP_DOTS) as $entry) {
            if ($entry->isLink()) {
                continue;
            }
            $name = $entry->getFilename();
            $size = $entry->isDir() ? self::directorySize($entry->getPathname(), $deadline) : (int)$entry->getSize();
            if ($size === null) {
                return null;
            }
            if ($entry->isDir()) {
                $sizes[$name] = $size;
            } else {
                $sizes['.'] = ($sizes['.'] ?? 0) + $size;
            }
            $total += $size;
        }

        $rows = [];
        foreach ($sizes as $name => $size) {
            $rows[] = ['storage.uploads', mb_substr((string)$name, 0, 190), $size];
        }
        $rows[] = ['storage.uploads', 'total', $total];

        return $rows;
    }

    /** The bytes under $path, or null when $deadline passed before the end. */
    private static function directorySize(string $path, ?float $deadline): ?int
    {
        $size = 0;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
            RecursiveIteratorIterator::CATCH_GET_CHILD,
        );
        foreach ($iterator as $file) {
            if ($deadline !== null && microtime(true) >= $deadline) {
                return null;
            }
            if (!$file->isLink() && $file->isFile()) {
                $size += (int)$file->getSize();
            }
        }
        return $size;
    }

    // --- Plumbing. ---

    /**
     * Runs one group of measurements and adds its rows; a failure loses
     * that group only.
     */
    private static function collect(array &$measured, string $group, callable $measure): void
    {
        try {
            foreach ($measure() as [$metric, $dimension, $value]) {
                $measured[$metric][$dimension] = $value;
            }
        } catch (Throwable $e) {
            Yii::error('Measurement "' . $group . '" failed: ' . $e->getMessage(), 'system-health');
        }
    }

    /**
     * Writes the rows of one round, all with the same time. Returns
     * whether they are stored (true also when there was nothing to store).
     */
    private static function store(array $measured, int $now): bool
    {
        $rows = [];
        $at = date('Y-m-d H:i:s', $now);
        foreach ($measured as $metric => $values) {
            foreach ($values as $dimension => $value) {
                $rows[] = [$at, $metric, (string)$dimension, (int)$value];
            }
        }
        if ($rows === []) {
            return true;
        }

        try {
            Yii::$app->db->createCommand()
                ->batchInsert('system_health_sample', ['sampled_at', 'metric', 'dimension', 'value'], $rows)
                ->execute();
            return true;
        } catch (Throwable $e) {
            Yii::error('Could not store the samples: ' . $e->getMessage(), 'system-health');
            return false;
        }
    }

    private static function module(): Module
    {
        /** @var Module $module */
        $module = Yii::$app->getModule('system-health');
        return $module;
    }
}
