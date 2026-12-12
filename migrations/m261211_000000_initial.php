<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\Migration;

/**
 * Creates the tables of the module.
 *
 * The tables are created without explicit options: HumHub 1.19 creates them
 * with the collation (and so the character set) of the "user" table
 * (Migration::createTable()), so that string columns can be compared and
 * joined with the tables of HumHub without "Illegal mix of collations"
 * errors.
 *
 * - system_health_sample: one row per measurement — the depth of the queue,
 *   the size of the database, the errors of the day. Same shape as the
 *   daily values of community-insights (metric and dimension, so a new
 *   measurement needs no new column), but sampled during the day instead of
 *   once: the queue can fill up in an hour, and health is exactly about
 *   seeing it. Kept for a configurable number of days.
 * - system_health_check: the current state of every check — one row per
 *   check, updated in place. This is what makes the alerts honest: the row
 *   remembers since when the check is failing, how many times in a row, and
 *   when the administrators were last told — so a flaky check alerts once,
 *   not every minute.
 */
class m261211_000000_initial extends Migration
{
    public function safeUp()
    {
        $this->safeCreateTable('system_health_sample', [
            'id' => $this->bigPrimaryKey(),
            'sampled_at' => $this->dateTime()->notNull(),
            'metric' => $this->string(64)->notNull(),
            'dimension' => $this->string(190)->notNull()->defaultValue(''),
            'value' => $this->bigInteger()->notNull()->defaultValue(0),
        ]);
        $this->safeCreateIndex('idx_system_health_sample_series', 'system_health_sample', ['metric', 'dimension', 'sampled_at']);
        $this->safeCreateIndex('idx_system_health_sample_at', 'system_health_sample', 'sampled_at');

        $this->safeCreateTable('system_health_check', [
            // The id of the check: cron.alive, queue.depth, errors.rate, ...
            // Not named "check": CHECK is a reserved word in MySQL 8.
            'check_id' => $this->string(64)->notNull(),
            // unknown, ok, warning, error.
            'status' => $this->tinyInteger()->notNull()->defaultValue(0),
            // One line for the administrators: what the check sees now.
            'message' => $this->string(255)->notNull()->defaultValue(''),
            // Small facts as JSON: the measured value, the threshold.
            'details' => $this->text()->null(),
            'last_run_at' => $this->dateTime()->null(),
            'last_ok_at' => $this->dateTime()->null(),
            // When the current failure started; null while the check is ok.
            'failing_since' => $this->dateTime()->null(),
            // When the administrators were last notified of this check;
            // the throttle of the alerts is built on it.
            'notified_at' => $this->dateTime()->null(),
            // The status the administrators were last told about (warning
            // or error); 0 when nothing was told. Not the current status:
            // a check may pass through "unknown" and come back, and only
            // this column says whether it got worse than what was told.
            'notified_status' => $this->tinyInteger()->notNull()->defaultValue(0),
            // How many evaluations in a row are failing: the checks that
            // may flap alert only after a few of them.
            'consecutive_failures' => $this->integer()->notNull()->defaultValue(0),
        ]);
        $this->safeAddPrimaryKey('pk_system_health_check', 'system_health_check', 'check_id');
    }

    public function safeDown()
    {
        $this->safeDropTable('system_health_check');
        $this->safeDropTable('system_health_sample');
    }
}
