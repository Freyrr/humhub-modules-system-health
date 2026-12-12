<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\systemHealth\notifications;

use humhub\helpers\Html;
use humhub\modules\notification\components\BaseNotification;
use humhub\modules\systemHealth\services\Alerts;
use humhub\modules\systemHealth\services\Checks;
use humhub\modules\systemHealth\services\Message;
use Yii;
use yii\helpers\Url;

/**
 * The alert of a check, in the bell of the administrators.
 *
 * Sent by services\Alerts together with the direct mail; it travels on the
 * queue of HumHub, so it may arrive late when the queue is the problem —
 * the mail already did the job then. The facts are in the payload, read
 * at display time: kind (failing, worse, reminder, recovered), check,
 * status, message.
 */
class HealthAlert extends BaseNotification
{
    /**
     * @inheritdoc
     */
    public $moduleId = 'system-health';

    /**
     * @inheritdoc
     */
    public $requireOriginator = false;

    /**
     * @inheritdoc
     */
    public $requireSource = false;

    /**
     * @inheritdoc
     */
    public function category()
    {
        return new HealthNotificationCategory();
    }

    /**
     * @inheritdoc
     */
    public function getUrl()
    {
        return Url::to(['/system-health/admin/index']);
    }

    /**
     * @inheritdoc
     */
    public function html()
    {
        $payload = is_array($this->payload) ? $this->payload : [];
        $check = Html::tag('strong', Html::encode(Checks::label((string)($payload['check'] ?? ''))));
        $source = $payload['messageSource'] ?? null;
        $message = Html::encode(Message::ofState((string)($payload['message'] ?? ''), is_array($source) ? [Message::DETAILS_KEY => $source] : []));

        return match ((string)($payload['kind'] ?? '')) {
            Checks::ALERT_RECOVERED => Yii::t('SystemHealthModule.base', '{check} recovered: {message}', ['check' => $check, 'message' => $message]),
            Checks::ALERT_WORSE => Yii::t('SystemHealthModule.base', '{check} got worse: {message}', ['check' => $check, 'message' => $message]),
            Checks::ALERT_REMINDER => Yii::t('SystemHealthModule.base', '{check} is still failing: {message}', ['check' => $check, 'message' => $message]),
            default => Yii::t('SystemHealthModule.base', '{check} is failing: {message}', ['check' => $check, 'message' => $message]),
        };
    }

    /**
     * @inheritdoc
     */
    public function getMailSubject()
    {
        return Alerts::subject((string)($this->payload['kind'] ?? ''), (string)($this->payload['check'] ?? ''));
    }
}
