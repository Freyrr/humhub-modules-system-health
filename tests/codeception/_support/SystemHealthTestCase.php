<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace systemHealth;

use humhub\modules\systemHealth\models\Check;
use humhub\modules\systemHealth\services\Alerts;
use humhub\modules\systemHealth\Module;
use tests\codeception\_support\HumHubDbTestCase;
use Yii;

/**
 * Base of the unit tests: empty tables of the module and its settings
 * reset before and after each test.
 */
abstract class SystemHealthTestCase extends HumHubDbTestCase
{
    /** Every setting of the module, reset around each test. */
    private const SETTINGS = ['sampleRetentionDays', 'alertsEnabled', 'queueDepthWarning', 'queueDepthError',
        'errorsPerDayWarning', 'errorsPerDayError', 'statusEndpointEnabled', 'statusTokenHash', 'lastSampleAt',
        'lastPurgeAt', 'lastErrorLogId', 'alertExtraRecipients', 'pendingMails'];

    protected function _before()
    {
        parent::_before();
        $this->resetSettings();
        Alerts::startRound();
        // The tables of the module are not part of the HumHub fixtures.
        Check::deleteAll();
        Yii::$app->db->createCommand()->delete('system_health_sample')->execute();
    }

    protected function _after()
    {
        $this->resetSettings();
        parent::_after();
    }

    protected function module(): Module
    {
        /** @var Module $module */
        $module = Yii::$app->getModule('system-health');

        return $module;
    }

    /**
     * Sets the cron bookmarks of the core as a running cron writes them.
     */
    protected function cronRanAt(int $lastRun, ?int $lastDaily = null): void
    {
        Yii::$app->settings->set('cronLastRun', $lastRun);
        Yii::$app->settings->set('cronLastDailyRun', $lastDaily ?? $lastRun);
    }

    protected function sample(int $at, string $metric, string $dimension, int $value): void
    {
        Yii::$app->db->createCommand()->insert('system_health_sample', [
            'sampled_at' => date('Y-m-d H:i:s', $at),
            'metric' => $metric,
            'dimension' => $dimension,
            'value' => $value,
        ])->execute();
    }

    private function resetSettings(): void
    {
        foreach (self::SETTINGS as $name) {
            $this->module()->settings->delete($name);
        }
    }
}
