<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\systemHealth\services;

use DateTimeZone;
use humhub\helpers\Html;
use humhub\modules\systemHealth\models\Check;
use humhub\modules\systemHealth\Module;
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
 * A mail that cannot be sent is not lost until the next reminder: who did
 * not receive it is kept in the setting "pendingMails", and the fast rounds
 * try again, less and less often, for as long as a reminder takes.
 *
 * The content of an alert is one line of facts — what check, since when,
 * the measured value against the threshold — and a link to the page. No
 * drama: a good alert is boring and precise.
 */
class Alerts
{
    public const SETTING_EXTRA = 'alertExtraRecipients';
    public const SETTING_PENDING = 'pendingMails';

    /** More addresses than this are a mailing list, which has its own address. */
    public const MAX_EXTRA_RECIPIENTS = 10;

    /**
     * Seconds the mail server may take to answer. PHP waits 60 by default,
     * for every mail: with a dead server and ten administrators the daily
     * round would hold the cron of HumHub for ten minutes, and the monitor
     * would look like the failure it watches.
     */
    public const MAIL_TIMEOUT_SECONDS = 15;

    /** After this many seconds lost in failed mails, a round tries no more. */
    public const MAIL_FAILED_SECONDS = 30;

    /**
     * After this many failed mails in a row, a round tries no more: the
     * server is down, and every try writes errors in the log — which
     * errors.rate counts.
     */
    public const MAIL_FAILED_IN_A_ROW = 2;

    /** Seconds before the first new try of a mail; doubled at every try… */
    public const RETRY_SECONDS = 840;

    /** …up to this: a server back in the night has sent the mail by morning. */
    public const RETRY_MAX_SECONDS = 14400;

    /** Seconds this round has lost in mails that failed. */
    private static float $failedSeconds = 0.0;

    /** Mails failed in this round since the last one that left. */
    private static int $failedInARow = 0;

    /** Called by Rounds before each round. */
    public static function startRound(): void
    {
        self::$failedSeconds = 0.0;
        self::$failedInARow = 0;
    }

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
    public static function send(string $kind, Check $check, ?int $now = null): int
    {
        $now ??= time();
        $sent = 0;
        try {
            $addresses = self::mailRecipients();
            $failed = self::mail($kind, $check, $addresses);
            $sent = count($addresses) - count($failed);
            // Also when nothing failed: this alert replaces an older one of
            // the same check that was still waiting.
            self::keepPending($check->check_id, $kind, $failed, 0, $now + self::RETRY_SECONDS, $now + self::pendingSeconds());
        } catch (Throwable $e) {
            Yii::error('Alert mail failed: ' . $e->getMessage(), 'system-health');
        }

        try {
            $recipients = self::recipients();
            if ($recipients === []) {
                return $sent;
            }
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
     * Tries again the mails that could not be sent. The mail says how the
     * check is now. One that no longer fits (a failure while the check is
     * fine, or cannot see) waits: the next alert of the check replaces it,
     * or it expires.
     *
     * Never throws: the round goes on without it.
     *
     * @return int the mails sent
     */
    public static function retry(int $now): int
    {
        $sent = 0;
        try {
            $pending = self::pending();
            if ($pending === []) {
                return 0;
            }
            if ((int)self::module()->settings->get('alertsEnabled', 1) !== 1) {
                self::savePending([]);
                return 0;
            }
            foreach ($pending as $id => $mail) {
                $check = Check::findOne(['check_id' => $id]);
                if ($check === null || $now >= $mail['until']) {
                    self::keepPending($id, $mail['kind'], [], 0, 0, 0);
                    continue;
                }
                $fits = $mail['kind'] === Checks::ALERT_RECOVERED
                    ? (int)$check->status === Checks::STATUS_OK
                    : (int)$check->status >= Checks::STATUS_WARNING;
                if (!$fits || $now < $mail['next']) {
                    continue;
                }
                // Who is no longer a recipient is dropped.
                // The order is that of the list: those not tried yet first.
                $known = self::mailRecipients();
                $addresses = [];
                foreach ($mail['to'] as $key) {
                    if (isset($known[$key])) {
                        $addresses[$key] = $known[$key];
                    }
                }
                $failed = self::mail($mail['kind'], $check, $addresses);
                $sent += count($addresses) - count($failed);
                $tries = $mail['tries'] + 1;
                self::keepPending($id, $mail['kind'], $failed, $tries, $now + min(self::RETRY_MAX_SECONDS, self::RETRY_SECONDS * 2 ** min($tries, 10)), $mail['until']);
            }
        } catch (Throwable $e) {
            Yii::error('The mails not sent could not be tried again: ' . $e->getMessage(), 'system-health');
        }

        return $sent;
    }

    /**
     * The alert mails still to be sent, by check. Anything unreadable in the
     * setting is no mail to send, never an error of the page.
     *
     * @return array<string, array{kind: string, to: string[], tries: int, next: int, until: int}>
     */
    public static function pending(): array
    {
        $stored = json_decode((string)self::module()->settings->getUncached(self::SETTING_PENDING, ''), true);
        $pending = [];
        foreach (is_array($stored) ? $stored : [] as $id => $mail) {
            if (is_array($mail) && is_string($mail['kind'] ?? null) && is_array($mail['to'] ?? null)) {
                $pending[(string)$id] = [
                    'kind' => $mail['kind'],
                    'to' => array_values(array_filter($mail['to'], 'is_string')),
                    'tries' => (int)($mail['tries'] ?? 0),
                    'next' => (int)($mail['next'] ?? 0),
                    'until' => (int)($mail['until'] ?? 0),
                ];
            }
        }

        return $pending;
    }

    /** @param string[] $to the keys of mailRecipients() not reached; none removes the entry */
    private static function keepPending(string $check, string $kind, array $to, int $tries, int $next, int $until): void
    {
        $pending = self::pending();
        if ($to === [] && !isset($pending[$check])) {
            return;
        }
        unset($pending[$check]);
        if ($to !== []) {
            $pending[$check] = ['kind' => $kind, 'to' => array_values($to), 'tries' => $tries, 'next' => $next, 'until' => $until];
        }
        self::savePending($pending);
    }

    private static function savePending(array $pending): void
    {
        if ($pending === []) {
            self::module()->settings->delete(self::SETTING_PENDING);
            return;
        }
        self::module()->settings->set(self::SETTING_PENDING, json_encode($pending));
    }

    /** How long a mail is tried again: then the next reminder takes its place. */
    private static function pendingSeconds(): int
    {
        return max(1, self::module()->alertRepeatHours) * 3600;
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
     * The additional addresses of the settings.
     *
     * @return string[]
     */
    public static function extraAddresses(): array
    {
        return self::splitAddresses((string)self::module()->settings->get(self::SETTING_EXTRA, ''));
    }

    /**
     * The addresses in a text, separated by spaces, commas or lines, each
     * one once.
     *
     * @return string[]
     */
    public static function splitAddresses(string $text): array
    {
        $addresses = [];
        foreach (preg_split('/[\s,;]+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $address) {
            $addresses[mb_strtolower($address)] ??= $address;
        }

        return array_values($addresses);
    }

    /**
     * Who receives the mails: the administrators and the additional
     * addresses, each address once. The key identifies a recipient in the
     * pending mails: the id of the user, whose address may change, or the
     * address itself.
     *
     * @return array<string, array{email: string, language: string|null, timeZone: string|null}>
     */
    public static function mailRecipients(): array
    {
        $recipients = [];
        $known = [];
        foreach (self::recipients() as $user) {
            $recipients['user:' . $user->id] = [
                'email' => (string)$user->email,
                'language' => $user->language ?: null,
                'timeZone' => self::timeZone($user),
            ];
            $known[mb_strtolower((string)$user->email)] = true;
        }
        foreach (self::extraAddresses() as $address) {
            if (!isset($known[mb_strtolower($address)])) {
                $recipients['mail:' . mb_strtolower($address)] = ['email' => $address, 'language' => null, 'timeZone' => null];
            }
        }

        return $recipients;
    }

    /**
     * Whether an alert would reach anybody. Without recipients it is not
     * sent, and its check must not look as if somebody had been told
     * (Checks::updateState()). When it cannot be known, the alert is tried.
     */
    public static function hasRecipients(): bool
    {
        try {
            return self::mailRecipients() !== [];
        } catch (Throwable $e) {
            Yii::error('The recipients of the alerts cannot be read: ' . $e->getMessage(), 'system-health');
            return true;
        }
    }

    /**
     * One mail per recipient, so that no address sees the others.
     *
     * @param array<string, array{email: string, language: string|null, timeZone: string|null}> $recipients
     * @return string[] the keys of the recipients not reached: first those
     *         not tried, so that a few bad addresses never keep the others
     *         from their turn
     */
    private static function mail(string $kind, Check $check, array $recipients): array
    {
        $failed = [];
        $untried = [];
        $formatter = Yii::$app->formatter;
        $appLanguage = Yii::$app->language;
        $appLocale = $formatter->locale;
        $appTimeZone = $formatter->timeZone;
        // Read by the transport when it connects, whatever its settings.
        $timeout = ini_set('default_socket_timeout', (string)self::MAIL_TIMEOUT_SECONDS);
        foreach ($recipients as $key => $recipient) {
            if (self::$failedSeconds >= self::MAIL_FAILED_SECONDS || self::$failedInARow >= self::MAIL_FAILED_IN_A_ROW) {
                // The server does not answer: the others wait for the retry.
                $untried[] = $key;
                continue;
            }
            $started = microtime(true);
            $sent = false;
            // Each administrator reads the alert in their own language, as
            // the mails of HumHub do, and the dates in their own time zone.
            // Not I18N::setUserLocale(): it may write in the "user" table.
            Yii::$app->language = $recipient['language'] ?? $appLanguage;
            $formatter->locale = $recipient['language'] ?? $appLocale;
            $formatter->timeZone = $recipient['timeZone'] ?? $appTimeZone;
            try {
                $subject = self::subject($kind, $check->check_id);
                $body = implode('<br>', array_map([Html::class, 'encode'], self::lines($kind, $check)));
                $mail = Yii::$app->mailer->compose(['html' => '@humhub/views/mail/TextOnly'], ['message' => $body]);
                $mail->setTo($recipient['email']);
                $mail->setSubject($subject);
                $sent = (bool)$mail->send();
                if (!$sent) {
                    // A warning: the mailer has logged the error, with the cause.
                    Yii::warning('Alert mail to ' . self::nameOf($key) . ' not sent.', 'system-health');
                }
            } catch (Throwable $e) {
                Yii::error('Alert mail to ' . self::nameOf($key) . ' failed: ' . $e->getMessage(), 'system-health');
            } finally {
                Yii::$app->language = $appLanguage;
                $formatter->locale = $appLocale;
                $formatter->timeZone = $appTimeZone;
            }
            if ($sent) {
                self::$failedInARow = 0;
            } else {
                $failed[] = $key;
                self::$failedInARow++;
                self::$failedSeconds += microtime(true) - $started;
            }
        }
        if ($timeout !== false) {
            ini_set('default_socket_timeout', $timeout);
        }
        return array_merge($untried, $failed);
    }

    /** A recipient for the log, which must not hold mail addresses. */
    private static function nameOf(string $key): string
    {
        return str_starts_with($key, 'user:') ? 'user ' . substr($key, 5) : 'an additional address';
    }

    private static function module(): Module
    {
        /** @var Module $module */
        $module = Yii::$app->getModule('system-health');
        return $module;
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
