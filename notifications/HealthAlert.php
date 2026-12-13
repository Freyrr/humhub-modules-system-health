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
 *
 * The queue stores the notification serialized, and the core keeps only
 * the source and the originator (SocialActivity::__serialize()): the
 * payload is kept here, or the bell would show an alert without facts.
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
    public function __serialize(): array
    {
        return array_merge(parent::__serialize(), ['payload' => $this->payload]);
    }

    /**
     * @inheritdoc
     */
    public function __unserialize($unserializedArr)
    {
        parent::__unserialize($unserializedArr);
        $this->payload = $unserializedArr['payload'] ?? null;
    }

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
     * The facts of the alert: from the payload, or from the stored record.
     * The core decodes the record only where it renders the list
     * (BaseNotification::getViewParams()), not for every reader.
     */
    private function facts(): array
    {
        if (is_array($this->payload)) {
            return $this->payload;
        }
        $stored = $this->record->payload ?? null;
        $facts = is_string($stored) ? json_decode($stored, true) : $stored;

        return is_array($facts) ? $facts : [];
    }

    /**
     * @inheritdoc
     */
    public function html()
    {
        $payload = $this->facts();
        if (empty($payload['check'])) {
            // Sent by 1.0.0 or 1.0.1, which lost the facts in the queue: it
            // may have been a failure or a recovery, so it claims neither.
            return Yii::t('SystemHealthModule.base', 'System Health: the state of a check changed. Open the page to see it.');
        }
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
        $payload = $this->facts();
        if (empty($payload['check'])) {
            return Yii::t('SystemHealthModule.base', 'System Health');
        }

        return Alerts::subject((string)($payload['kind'] ?? ''), (string)$payload['check']);
    }
}
