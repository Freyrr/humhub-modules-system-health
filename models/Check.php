<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\systemHealth\models;

use humhub\components\ActiveRecord;

/**
 * The current state of one check: one row per check, updated in place.
 *
 * The columns failing_since, consecutive_failures, notified_at and
 * notified_status are the memory of the alert machine
 * (services\Checks::updateState() is their only writer): they live in the
 * database, so a restart never resets them and a retry never duplicates
 * an alert.
 *
 * @property string $check_id the id of the check: cron.alive, queue.depth, ...
 * @property int $status services\Checks::STATUS_*
 * @property string $message one line for the administrators
 * @property string|null $details small facts as JSON
 * @property string|null $last_run_at
 * @property string|null $last_ok_at
 * @property string|null $failing_since
 * @property string|null $notified_at
 * @property int $notified_status
 * @property int $consecutive_failures
 */
class Check extends ActiveRecord
{
    /**
     * @inheritdoc
     */
    public static function tableName()
    {
        return 'system_health_check';
    }

    /**
     * The details decoded; an empty array when there are none or they are
     * not valid JSON (a broken row must not break the page).
     */
    public function getDetailsArray(): array
    {
        if ($this->details === null || $this->details === '') {
            return [];
        }
        $decoded = json_decode($this->details, true);
        return is_array($decoded) ? $decoded : [];
    }
}
