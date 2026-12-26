<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\systemHealth\services;

use humhub\modules\systemHealth\models\Check;
use humhub\modules\systemHealth\Module;
use Yii;

/**
 * The state of the instance as the readers see it: the page, the status
 * endpoint and the console command.
 *
 * It merges two sources (docs/DESIGN.md, "Who watches the watcher"):
 *
 * - the stored states, written by the cron rounds;
 * - the cron checks evaluated live, now, from the settings of the core —
 *   if the cron is dead, the stored states are old and would say "ok"
 *   forever; the live evaluation says the truth.
 *
 * A stored state older than its schedule allows is marked stale: the
 * module itself has stopped seeing, and that blindness is the first
 * alarm.
 *
 * Read only: nothing here writes the state or sends an alert. Opening
 * the page must never move the alert machine.
 */
class Status
{
    /** A fast state is stale after this many intervals without a round. */
    public const STALE_FAST_INTERVALS = 3;

    /** A daily state is stale after this many hours. */
    public const STALE_DAILY_HOURS = 50;

    /**
     * The state of every check of the catalogue.
     *
     * Throws when the stored states cannot be read: "no state yet" is the
     * answer of a new installation, and a missing or damaged table that
     * looked like one would let a running cron answer "ok" for everything.
     * Each reader says so in its own way; the page falls back on live().
     *
     * @return array<string, array{status: int, message: string, details: array, since: string|null, last_run_at: string|null, notified_at: string|null, live: bool, stale: bool}>
     */
    public static function checks(?int $now = null): array
    {
        $now ??= time();

        return self::merge(Check::find()->indexBy('check_id')->all(), $now);
    }

    /**
     * Only the checks evaluated live, for when the tables of the module
     * cannot be read: same shape as checks(), without the history.
     */
    public static function live(?int $now = null): array
    {
        return array_filter(self::merge([], $now ?? time()), static fn(array $check): bool => $check['live']);
    }

    /**
     * @param array<string, Check> $rows the stored states by check id
     */
    private static function merge(array $rows, int $now): array
    {
        $live = Checks::evaluateLive($now);

        $result = [];
        foreach (Checks::all() as $id) {
            /** @var Check|null $row */
            $row = $rows[$id] ?? null;
            $stale = $row !== null && self::isStale($id, $row->last_run_at, $now);
            if (isset($live[$id])) {
                [$status, $message, $details] = $live[$id];
                $result[$id] = [
                    'status' => $status,
                    'message' => (string)$message,
                    'details' => $details,
                    'since' => $status >= Checks::STATUS_WARNING ? $row?->failing_since : null,
                    'last_run_at' => date('Y-m-d H:i:s', $now),
                    'notified_at' => $row?->notified_at,
                    'live' => true,
                    'stale' => false,
                ];
                continue;
            }
            if ($row === null) {
                $result[$id] = [
                    'status' => Checks::STATUS_UNKNOWN,
                    'message' => Yii::t('SystemHealthModule.base', 'Not evaluated yet: the cron of HumHub runs this check at its next round.'),
                    'details' => [],
                    'since' => null,
                    'last_run_at' => null,
                    'notified_at' => null,
                    'live' => false,
                    'stale' => false,
                ];
                continue;
            }
            $result[$id] = [
                'status' => (int)$row->status,
                'message' => Message::ofState((string)$row->message, $row->getDetailsArray()),
                'details' => $row->getDetailsArray(),
                // A failure that is ending keeps its start in the row until
                // enough rounds are fine: the reader sees a check that is ok.
                'since' => (int)$row->status === Checks::STATUS_OK ? null : $row->failing_since,
                'last_run_at' => $row->last_run_at,
                'notified_at' => $row->notified_at,
                'live' => false,
                'stale' => $stale,
            ];
        }
        return $result;
    }

    /**
     * The summary for the endpoint and the console: the worst status, and
     * whether something is in error or stale ("down" for a monitor).
     *
     * A cron whose state is unknown is "down" too, and the summary says
     * "unknown": without the cron nothing else is evaluated, and one "ok"
     * check must not hide that. The other checks may be unknown on a
     * healthy instance (a queue driver that cannot be read, a history too
     * short): they do not count as down.
     *
     * @return array{status: int, down: bool, stale: bool, checks: array<string, int>}
     */
    public static function summary(?int $now = null, ?array $checks = null): array
    {
        $checks ??= self::checks($now);
        $worst = Checks::STATUS_UNKNOWN;
        $stale = false;
        $blind = false;
        $statuses = [];
        foreach ($checks as $id => $check) {
            $statuses[$id] = $check['status'];
            $worst = max($worst, $check['status']);
            $stale = $stale || $check['stale'];
            $blind = $blind || ($check['live'] && $check['status'] === Checks::STATUS_UNKNOWN);
        }
        if ($blind && $worst !== Checks::STATUS_ERROR) {
            $worst = Checks::STATUS_UNKNOWN;
        }
        return [
            'status' => $worst,
            'down' => $worst === Checks::STATUS_ERROR || $stale || $blind,
            'stale' => $stale,
            'checks' => $statuses,
        ];
    }

    /**
     * Whether a stored state is older than its schedule allows.
     */
    public static function isStale(string $check, ?string $lastRunAt, int $now): bool
    {
        if ($lastRunAt === null || $lastRunAt === '') {
            return false;
        }
        $age = $now - (int)strtotime($lastRunAt);
        /** @var Module $module */
        $module = Yii::$app->getModule('system-health');
        $fastLimit = self::STALE_FAST_INTERVALS * max(1, $module->sampleIntervalMinutes) * 60;
        if ($check === 'errors.rate' && $age <= self::STALE_DAILY_HOURS * 3600) {
            // Daily up to 1.0.5: right after the update its state is up to a
            // day old, and the endpoint must not answer "down" until the next
            // round. A state older than the last round, while the rounds go
            // on, is that case; without rounds it is stale like the others.
            $lastRound = (int)$module->settings->getUncached('lastSampleAt', 0);
            if ($lastRound > (int)strtotime($lastRunAt) && $now - $lastRound <= $fastLimit) {
                return false;
            }
        }
        if (in_array($check, Checks::DAILY_CHECKS, true)) {
            return $age > self::STALE_DAILY_HOURS * 3600;
        }
        return $age > $fastLimit;
    }

    /**
     * A status as the word the endpoint and the console print.
     */
    public static function word(int $status): string
    {
        return match ($status) {
            Checks::STATUS_OK => 'ok',
            Checks::STATUS_WARNING => 'warning',
            Checks::STATUS_ERROR => 'error',
            default => 'unknown',
        };
    }
}
