<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\systemHealth;

use humhub\modules\admin\permissions\ManageModules;
use humhub\modules\admin\permissions\SeeAdminInformation;
use Yii;
use yii\helpers\Url;
use yii\web\Application as WebApplication;

/**
 * System Health module.
 *
 * Watches the operations of the instance — the cron jobs and the queue,
 * the errors, the growth of the database and of the files, the version of
 * HumHub — records the measurements over time, and notifies the
 * administrators when something breaks (once, and once more when it
 * recovers).
 *
 * The console of HumHub tells you how things are when you look at it;
 * this module watches them when you don't. See docs/DESIGN.md.
 *
 * Settings (stored with the module settings):
 * - sampleRetentionDays: days the measurements are kept
 * - alertsEnabled: notify the administrators on failures (1, default) or not (0)
 * - alertExtraRecipients: more mail addresses for the alerts, one per line
 * - queueDepthWarning / queueDepthError: waiting jobs that worry and that alarm
 * - errorsPerDayWarning / errorsPerDayError: errors in the log per day
 * - statusEndpointEnabled: the status endpoint for external monitors (0, default)
 * - statusTokenHash: SHA-256 of the token of the endpoint, never displayed
 *
 * State (module settings too, never shown in the form):
 * - lastSampleAt: unix time of the last round of measurements
 * - lastPurgeAt: unix time of the last purge
 * - lastErrorLogId: the last log.id counted (the core cleans that table)
 * - pendingMails: the alert mails that could not be sent, tried again later
 *
 * The latest version of HumHub is read from the cache of the core
 * (HumHubAPI::getLatestHumHubVersion()): no state of its own.
 *
 * Disabling the module drops its tables and its settings: the history of
 * the measurements is lost.
 */
class Module extends \humhub\components\Module
{
    public const DEFAULT_SAMPLE_RETENTION_DAYS = 90;
    public const MIN_SAMPLE_RETENTION_DAYS = 7;
    public const MAX_SAMPLE_RETENTION_DAYS = 730;

    /** Default thresholds, used until the administrator sets them. */
    public const DEFAULT_QUEUE_DEPTH_WARNING = 100;
    public const DEFAULT_QUEUE_DEPTH_ERROR = 1000;
    public const DEFAULT_ERRORS_PER_DAY_WARNING = 50;
    public const DEFAULT_ERRORS_PER_DAY_ERROR = 500;

    /** Minutes between two rounds of measurements; the cron runs every minute. */
    public int $sampleIntervalMinutes = 15;

    /** Minutes without a cron run before the check fails (the cron should run every minute). */
    public int $cronSilentMinutes = 10;

    /** Seconds a job may stay reserved before it counts as stuck. */
    public int $stuckJobSeconds = 3600;

    /**
     * Minutes the oldest due job may wait before queue.consuming fails:
     * when somebody consumes, nothing due waits for long.
     */
    public int $queueSilentMinutes = 15;

    /**
     * Seconds the scan of the uploads directory may take in the daily cron
     * run. The scan holds the cron of HumHub while it works: well below
     * $cronSilentMinutes, so a slow storage never looks like a dead cron.
     * A scan that does not finish gives no measurement, never a partial one.
     * 0 turns the scan off in the cron: "yii system-health/daily", run by
     * a cron job of its own, measures the uploads instead.
     */
    public int $uploadsScanSeconds = 60;

    /** Hours the same alert is not repeated while the check keeps failing. */
    public int $alertRepeatHours = 24;

    /** Failures in a row before a check that may flap alerts. */
    public int $flapThreshold = 2;

    /**
     * Fine rounds in a row before a failure the administrators were told of
     * counts as over (the checks of every round only). A value that swings
     * around its threshold is one failure, not one every half an hour.
     */
    public int $recoveryRounds = 4;

    /**
     * The settings, only for who can open them.
     *
     * The lists of modules show "Configure" to whoever manages the modules
     * (ModuleInstalledActionButtons of the marketplace checks nothing
     * more), but the settings need SeeAdminInformation and ManageModules
     * (AdminController): a link that answers 403 is hidden instead. The
     * page itself keeps its access: it shows the state of the server.
     */
    public function getConfigUrl()
    {
        // Not Request::$isConsoleRequest: it says only that PHP runs from the
        // command line, which the functional tests do too.
        if (Yii::$app instanceof WebApplication
            && !(Yii::$app->user->can(SeeAdminInformation::class) && Yii::$app->user->can(ManageModules::class))) {
            return '';
        }

        return Url::to(['/system-health/admin/settings']);
    }
}
