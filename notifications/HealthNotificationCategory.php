<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\systemHealth\notifications;

use humhub\modules\notification\components\NotificationCategory;
use humhub\modules\notification\targets\BaseTarget;
use humhub\modules\notification\targets\MailTarget;
use humhub\modules\user\models\User;
use Yii;

/**
 * The category of the alerts of System Health in the notification
 * settings of the users.
 *
 * The mail target is fixed to "off": the module already sends its alert
 * by mail directly through the mailer (not through the queue, which may
 * be the very thing that is broken — docs/DESIGN.md, "Alerts"). Leaving
 * the mail target of the notification on would mail every administrator
 * twice, and the second mail would arrive late exactly when the queue is
 * stuck.
 */
class HealthNotificationCategory extends NotificationCategory
{
    /**
     * @inheritdoc
     */
    public $id = 'system_health';

    /**
     * @inheritdoc
     */
    public $sortOrder = 110;

    public function getTitle()
    {
        return Yii::t('SystemHealthModule.base', 'System Health');
    }

    public function getDescription()
    {
        return Yii::t('SystemHealthModule.base', 'Alerts when a check of the instance fails or recovers. The alert is also sent by mail directly, so the mail of this category is always off.');
    }

    /**
     * @inheritdoc
     */
    public function getDefaultSetting(BaseTarget $target)
    {
        return $target->id === MailTarget::getId() ? false : parent::getDefaultSetting($target);
    }

    /**
     * @inheritdoc
     */
    public function getFixedSettings()
    {
        return [MailTarget::getId()];
    }

    /**
     * Shown only to the administrators, who are the only recipients.
     *
     * @inheritdoc
     */
    public function isVisible(?User $user = null)
    {
        return $user === null || $user->isSystemAdmin();
    }
}
