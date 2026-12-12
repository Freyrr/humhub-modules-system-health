<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\systemHealth;

use humhub\helpers\ControllerHelper;
use humhub\modules\admin\permissions\SeeAdminInformation;
use humhub\modules\admin\widgets\AdminMenu;
use humhub\modules\systemHealth\services\Rounds;
use humhub\modules\ui\menu\MenuLink;
use Yii;
use yii\base\ActionEvent;
use yii\base\Event;

/**
 * Wires the module to the cron and to the menus. Note what is not here:
 * no event of the web requests — the module watches the platform from the
 * cron and never touches a page of the users, so its cost on the traffic
 * of the community is exactly zero.
 *
 * Every handler body runs inside guard(): yii\base\Component::trigger()
 * calls the handlers with no try/catch (verified in the vendor code), so
 * an error escaping a handler would propagate into the cron run itself —
 * and a monitoring module that takes down the cron it monitors would be
 * a bad joke. The handlers hand the work to the services and return; the
 * services isolate their own failures too, so a single broken check can
 * never take the other checks down with it.
 */
class Events
{
    /**
     * Runs one handler body with the guarantee that nothing propagates.
     */
    private static function guard(callable $body): void
    {
        try {
            $body();
        } catch (\Throwable $e) {
            Yii::error('Health handler failed: ' . $e->getMessage(), 'system-health');
        }
    }

    public static function onAdminMenuInit(Event $event): void
    {
        self::guard(function () use ($event) {
            // Behind SeeAdminInformation of the core: whoever sees
            // Information, where cron and queue already are, sees this too.
            $menu = $event->sender;
            if (!$menu instanceof AdminMenu) {
                return;
            }
            $menu->addEntry(new MenuLink([
                'id' => 'system-health',
                'label' => Yii::t('SystemHealthModule.base', 'System Health'),
                'url' => ['/system-health/admin/index'],
                'icon' => 'heartbeat',
                // Right before "Information" (1000).
                'sortOrder' => 960,
                'isActive' => ControllerHelper::isActivePath('system-health', 'admin'),
                'isVisible' => Yii::$app->user->can(SeeAdminInformation::class),
            ]));
        });
    }

    public static function onCronAfterAction(Event $event): void
    {
        self::guard(function () use ($event) {
            // The event fires after every action of CronController: "run"
            // (every minute), but also "hourly" and "daily" launched by
            // hand, and "run" skipped by the mutex of the core. Only
            // "run" is the heartbeat the module samples on; the interval
            // and the mutex of the module are checked by Rounds.
            if (!$event instanceof ActionEvent || $event->action === null || $event->action->id !== 'run') {
                return;
            }
            Rounds::fast();
        });
    }

    public static function onCronDailyRun(Event $event): void
    {
        self::guard(function () use ($event) {
            // Triggered by the core once a day inside "cron/run" (and by
            // "cron/daily" launched by hand): heavy measurements, daily
            // checks, purge — see Rounds::daily().
            Rounds::daily();
        });
    }
}
