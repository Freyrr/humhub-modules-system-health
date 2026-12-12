<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\systemHealth\services;

use humhub\modules\systemHealth\models\Check;
use humhub\modules\systemHealth\Module;
use Throwable;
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
     * @return array<string, array{status: int, message: string, details: array, since: string|null, last_run_at: string|null, notified_at: string|null, live: bool, stale: bool}>
     */
    public static function checks(?int $now = null): array
    {
        $now ??= time();
        $rows = [];
        try {
            $rows = Check::find()->indexBy('check_id')->all();
        } catch (Throwable $e) {
            Yii::error('Could not read the states: ' . $e->getMessage(), 'system-health');
        }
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
                'since' => $row->failing_since,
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
     * @return array{status: int, down: bool, stale: bool, checks: array<string, int>}
     */
    public static function summary(?int $now = null): array
    {
        $checks = self::checks($now);
        $worst = Checks::STATUS_UNKNOWN;
        $stale = false;
        $statuses = [];
        foreach ($checks as $id => $check) {
            $statuses[$id] = $check['status'];
            $worst = max($worst, $check['status']);
            $stale = $stale || $check['stale'];
        }
        return [
            'status' => $worst,
            'down' => $worst === Checks::STATUS_ERROR || $stale,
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
        if (in_array($check, Checks::DAILY_CHECKS, true)) {
            return $age > self::STALE_DAILY_HOURS * 3600;
        }
        /** @var Module $module */
        $module = Yii::$app->getModule('system-health');
        return $age > self::STALE_FAST_INTERVALS * max(1, $module->sampleIntervalMinutes) * 60;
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
