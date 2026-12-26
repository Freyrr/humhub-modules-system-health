<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\systemHealth\services;

use humhub\modules\systemHealth\Module;
use Throwable;
use Yii;

/**
 * Runs the two rounds of the module: when, and in which order.
 *
 * The event handlers only decide whether the cron event concerns the
 * module and call here; the rules of timing live in one place, testable
 * without the cron:
 *
 * - the fast round runs at most every Module::$sampleIntervalMinutes,
 *   with 30 seconds of tolerance (the cron starts every minute, never
 *   exactly on the second);
 * - the daily round runs when the core triggers its daily event;
 * - both take the mutex "system-health" without waiting: a round still
 *   running (a slow uploads scan, a console command) makes the next one
 *   skip, never pile up;
 * - the time of the round is bookmarked before the work: a round that
 *   fails does not retry every minute — it waits for the next interval,
 *   and the failure is in the Yii log.
 *
 * Order inside a round: measure, evaluate on the same numbers, then try
 * again the mails that could not be sent (fast round) or purge (daily). The alerts are sent by Checks::updateState() as the checks are
 * evaluated.
 */
class Rounds
{
    public const MUTEX = 'system-health';

    /** Seconds of tolerance on the interval of the fast round. */
    public const TOLERANCE_SECONDS = 30;

    /**
     * The fast round, if its interval has passed — or now, with $force (the
     * console command). The mutex holds in both cases.
     *
     * @return bool whether the round ran
     */
    public static function fast(?int $now = null, bool $force = false): bool
    {
        $now ??= time();
        $module = self::module();
        if (!$force && !self::isDue($now)) {
            return false;
        }

        return self::locked(function () use ($now, $module, $force) {
            // Checked again under the mutex: another process may have run
            // the round between the first check and the lock.
            if (!$force && !self::isDue($now)) {
                return false;
            }
            $module->settings->set('lastSampleAt', $now);
            $measured = Sampler::sampleFast($now);
            Checks::runFast($measured, $now);
            // After the checks: the mail says how the check is now.
            Alerts::retry($now);
            return true;
        });
    }

    /**
     * The daily round: heavy measurements, daily checks, purge.
     *
     * $uploads is a scan of the uploads made before the round, outside the
     * mutex: see Sampler::sampleDaily().
     *
     * @return bool whether the round ran (false when the mutex is taken)
     */
    public static function daily(?int $now = null, ?array $uploads = null): bool
    {
        $now ??= time();
        $module = self::module();

        return self::locked(function () use ($now, $module, $uploads) {
            $measured = Sampler::sampleDaily($now, $uploads);
            Checks::runDaily($measured, $now);
            Sampler::purge($now);
            $module->settings->set('lastPurgeAt', $now);
            return true;
        });
    }

    /**
     * Whether the fast round is due at $now.
     */
    public static function isDue(int $now): bool
    {
        $module = self::module();
        // Read from the database: the settings are cached for the life of the
        // process, and the second look, under the mutex, must see the round
        // another process has just run.
        $last = (int)$module->settings->getUncached('lastSampleAt', 0);
        $interval = max(1, $module->sampleIntervalMinutes) * 60;
        // A bookmark in the future (a clock moved back) must not stop the
        // sampling until the clock catches up.
        return $last <= 0 || $last > $now || $now - $last >= $interval - self::TOLERANCE_SECONDS;
    }

    /**
     * Runs $work under the mutex of the module, without waiting for it.
     * Returns false when the mutex is taken or the round failed; never
     * throws, not even when the mutex itself fails (a lock backend that is
     * down).
     */
    private static function locked(callable $work): bool
    {
        try {
            $mutex = Yii::$app->mutex;
            if (!$mutex->acquire(self::MUTEX)) {
                return false;
            }
        } catch (Throwable $e) {
            Yii::error('The mutex of the round failed: ' . $e->getMessage(), 'system-health');
            return false;
        }
        Alerts::startRound();
        try {
            return (bool)$work();
        } catch (Throwable $e) {
            Yii::error('Round failed: ' . $e->getMessage(), 'system-health');
            return false;
        } finally {
            // The round is over, and its result stands: the database frees
            // the lock on its own when the connection ends.
            try {
                $mutex->release(self::MUTEX);
            } catch (Throwable $e) {
                Yii::error('The mutex of the round could not be released: ' . $e->getMessage(), 'system-health');
            }
        }
    }

    private static function module(): Module
    {
        /** @var Module $module */
        $module = Yii::$app->getModule('system-health');
        return $module;
    }
}
