<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\systemHealth\services;

use DateTimeZone;
use humhub\helpers\Html;
use humhub\modules\systemHealth\models\Check;
use humhub\modules\systemHealth\notifications\HealthAlert;
use humhub\modules\user\models\Group;
use humhub\modules\user\models\User;
use Throwable;
use Yii;
use yii\helpers\Url;

/**
 * Notifies the administrators of the transitions of the checks.
 *
 * The rules that make an alert worth reading: it fires once when the
 * failure starts (and only after the flap threshold), it is not repeated
 * while the failure continues, and the recovery is notified once —
 * because knowing the emergency ended is information too. The state of
 * this machine lives in the columns of system_health_check, so a restart
 * never resets it and a retry never duplicates it.
 *
 * The content of an alert is one line of facts — what check, since when,
 * the measured value against the threshold — and a link to the page. No
 * drama: a good alert is boring and precise.
 */
class Alerts
{
    /**
     * Sends one alert to the administrators. Called only by
     * Checks::updateState(), after the state is saved: the decision of
     * whether to alert (flap threshold, throttle, recovery) is taken
     * there, never here — this class only delivers.
     *
     * Two channels (docs/DESIGN.md, "Alerts"): a mail sent immediately
     * through Yii::$app->mailer, never through the queue — the alert "the
     * queue is stuck" would be stuck with it — and a notification of
     * HumHub for the bell. Each channel isolates its own failure: a mail
     * server down must not stop the notification, and the reverse.
     *
     * @param string $kind Checks::ALERT_* (failing, worse, reminder, recovered)
     * @return int the mails sent
     */
    public static function send(string $kind, Check $check): int
    {
        $recipients = self::recipients();
        if ($recipients === []) {
            Yii::warning('Alert ' . $kind . ' of ' . $check->check_id . ': no administrator to notify.', 'system-health');
            return 0;
        }

        $sent = 0;
        try {
            $sent = self::mail($kind, $check, $recipients);
        } catch (Throwable $e) {
            Yii::error('Alert mail failed: ' . $e->getMessage(), 'system-health');
        }

        try {
            (new HealthAlert())
                ->payload([
                    'kind' => $kind,
                    'check' => $check->check_id,
                    'status' => (int)$check->status,
                    'message' => (string)$check->message,
                    // Translated by the reader of the notification.
                    'messageSource' => $check->getDetailsArray()[Message::DETAILS_KEY] ?? null,
                ])
                ->sendBulk(User::find()->where(['user.id' => array_map(static fn(User $u) => $u->id, $recipients)]));
        } catch (Throwable $e) {
            Yii::error('Alert notification failed: ' . $e->getMessage(), 'system-health');
        }

        return $sent;
    }

    /**
     * The subject of an alert: the kind and the name of the check, so that
     * the inbox alone tells what happened.
     */
    public static function subject(string $kind, string $check): string
    {
        $label = Checks::label($check);
        return match ($kind) {
            Checks::ALERT_RECOVERED => Yii::t('SystemHealthModule.base', 'System Health: {check} recovered', ['check' => $label]),
            Checks::ALERT_WORSE => Yii::t('SystemHealthModule.base', 'System Health: {check} got worse', ['check' => $label]),
            Checks::ALERT_REMINDER => Yii::t('SystemHealthModule.base', 'System Health: {check} is still failing', ['check' => $label]),
            default => Yii::t('SystemHealthModule.base', 'System Health: {check} is failing', ['check' => $label]),
        };
    }

    /**
     * The body of an alert, as plain lines of facts.
     *
     * @return string[]
     */
    public static function lines(string $kind, Check $check): array
    {
        $formatter = Yii::$app->formatter;
        $lines = [
            Checks::label($check->check_id) . ': ' . Checks::statusLabel((int)$check->status),
            Message::ofState((string)$check->message, $check->getDetailsArray()),
        ];
        if ($kind !== Checks::ALERT_RECOVERED && $check->failing_since !== null) {
            $lines[] = Yii::t('SystemHealthModule.base', 'Failing since {date}.', ['date' => $formatter->asDatetime($check->failing_since, 'medium')]);
        }
        if ($kind === Checks::ALERT_REMINDER) {
            $lines[] = Yii::t('SystemHealthModule.base', 'This is a reminder: the check is still failing.');
        }
        if ($kind === Checks::ALERT_RECOVERED) {
            $lines[] = Yii::t('SystemHealthModule.base', 'The check is fine again.');
        }
        $lines[] = Yii::t('SystemHealthModule.base', 'Details: {url}', ['url' => Url::to(['/system-health/admin/index'], true)]);

        return $lines;
    }

    /**
     * The members of the administrators group with an enabled account and
     * a mail address.
     *
     * @return User[]
     */
    public static function recipients(): array
    {
        $group = Group::getAdminGroup();
        if ($group === null) {
            return [];
        }
        return $group->getUsers()
            ->andWhere(['user.status' => User::STATUS_ENABLED])
            ->andWhere(['<>', 'user.email', ''])
            ->all();
    }

    /**
     * One mail per administrator, so that no address sees the others.
     *
     * @param User[] $recipients
     */
    private static function mail(string $kind, Check $check, array $recipients): int
    {
        $sent = 0;
        $formatter = Yii::$app->formatter;
        $appLanguage = Yii::$app->language;
        $appLocale = $formatter->locale;
        $appTimeZone = $formatter->timeZone;
        foreach ($recipients as $user) {
            // Each administrator reads the alert in their own language, as
            // the mails of HumHub do, and the dates in their own time zone.
            // Not I18N::setUserLocale(): it may write in the "user" table.
            Yii::$app->language = $user->language ?: $appLanguage;
            $formatter->locale = $user->language ?: $appLocale;
            $formatter->timeZone = self::timeZone($user) ?? $appTimeZone;
            try {
                $subject = self::subject($kind, $check->check_id);
                $body = implode('<br>', array_map([Html::class, 'encode'], self::lines($kind, $check)));
                $mail = Yii::$app->mailer->compose(['html' => '@humhub/views/mail/TextOnly'], ['message' => $body]);
                $mail->setTo($user->email);
                $mail->setSubject($subject);
                if ($mail->send()) {
                    $sent++;
                } else {
                    Yii::error('Alert mail to user ' . $user->id . ' not sent.', 'system-health');
                }
            } catch (Throwable $e) {
                Yii::error('Alert mail to user ' . $user->id . ' failed: ' . $e->getMessage(), 'system-health');
            } finally {
                Yii::$app->language = $appLanguage;
                $formatter->locale = $appLocale;
                $formatter->timeZone = $appTimeZone;
            }
        }
        return $sent;
    }

    /**
     * The time zone of a user, or null when it is missing or this server
     * does not know it (an old name such as "Europe/Kiev").
     */
    private static function timeZone(User $user): ?string
    {
        try {
            return empty($user->time_zone) ? null : (new DateTimeZone($user->time_zone))->getName();
        } catch (Throwable) {
            return null;
        }
    }
}
