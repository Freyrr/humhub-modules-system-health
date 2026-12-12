<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\commands\CronController;
use humhub\modules\admin\widgets\AdminMenu;
use humhub\modules\systemHealth\Events;
use humhub\modules\systemHealth\Module;
use yii\base\Controller;

return [
    'id' => 'system-health',
    'class' => Module::class,
    'namespace' => 'humhub\modules\systemHealth',
    'events' => [
        [
            'class' => AdminMenu::class,
            'event' => AdminMenu::EVENT_INIT,
            'callback' => [Events::class, 'onAdminMenuInit'],
        ],
        [
            // "cron/run" runs every minute: the measurements are taken and
            // the checks are evaluated when the interval has passed. Fires
            // also after "cron/hourly", "cron/daily" and when the run is
            // skipped by the mutex: the handler checks the action and the
            // interval itself. Nothing at all runs in the web requests of
            // the users.
            'class' => CronController::class,
            'event' => Controller::EVENT_AFTER_ACTION,
            'callback' => [Events::class, 'onCronAfterAction'],
        ],
        [
            // Daily run (triggered by "cron/run" once a day): the old measurements are purged and the
            // checks that need a day of data are evaluated (errors of the
            // day, growth of the storage).
            'class' => CronController::class,
            'event' => CronController::EVENT_ON_DAILY_RUN,
            'callback' => [Events::class, 'onCronDailyRun'],
        ],
    ],
    'consoleControllerMap' => [
        'system-health' => 'humhub\modules\systemHealth\commands\HealthController',
    ],
];
