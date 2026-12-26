<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace systemHealth\unit;

use humhub\components\mail\Mailer;
use humhub\modules\notification\jobs\SendBulkNotification;
use humhub\modules\notification\models\Notification;
use humhub\modules\systemHealth\commands\HealthController;
use humhub\modules\systemHealth\models\Check;
use humhub\modules\systemHealth\models\ConfigureForm;
use humhub\modules\systemHealth\notifications\HealthAlert;
use humhub\modules\systemHealth\services\Alerts;
use humhub\modules\systemHealth\services\Checks;
use humhub\modules\systemHealth\services\Message;
use humhub\modules\systemHealth\services\Rounds;
use humhub\modules\user\models\User;
use systemHealth\SystemHealthTestCase;
use Yii;
use yii\console\ExitCode;
use yii\db\Query;
use yii\mutex\Mutex;

/**
 * What reaches the bell, and the round started by hand.
 */
class AlertsTest extends SystemHealthTestCase
{
    /**
     * The notification of an alert as a worker sends it. Every queue
     * serializes the job when it is pushed (yii\queue\Queue::push()), also
     * the instant one of the tests: here it is done by hand, so that the
     * test shows the boundary where the facts were lost.
     */
    private function deliver(string $kind): Notification
    {
        Notification::deleteAll(['class' => HealthAlert::class]);
        $message = Message::t('{count} jobs are waiting in the queue.', ['count' => 7]);
        $job = new SendBulkNotification([
            'notification' => (new HealthAlert())->payload([
                'kind' => $kind,
                'check' => 'queue.depth',
                'status' => Checks::STATUS_ERROR,
                'message' => (string)$message,
                'messageSource' => $message->toArray(),
            ]),
            'query' => User::find()->where(['user.id' => 1]),
        ]);
        unserialize(serialize($job))->run();
        $record = Notification::findOne(['class' => HealthAlert::class]);
        $this->assertNotNull($record);

        return $record;
    }

    public function testTheBellSaysWhichCheckAndWhatHappened(): void
    {
        $failing = $this->deliver(Checks::ALERT_FAILING);
        $this->assertNotEmpty($failing->payload, 'The facts survive the queue.');
        $html = $failing->getBaseModel()->html();
        $this->assertStringContainsString(Checks::label('queue.depth'), $html);
        $this->assertStringContainsString('is failing: 7 jobs are waiting in the queue.', $html);
        $this->assertStringContainsString(Checks::label('queue.depth'), $failing->getBaseModel()->getMailSubject());

        $recovered = $this->deliver(Checks::ALERT_RECOVERED)->getBaseModel()->html();
        $this->assertStringContainsString('recovered: ', $recovered);
        $this->assertStringNotContainsString('is failing', $recovered);

        Yii::$app->language = 'it';
        try {
            $this->assertStringContainsString('7 job in attesa nella coda.', $this->deliver(Checks::ALERT_FAILING)->getBaseModel()->html());
        } finally {
            Yii::$app->language = 'en-US';
        }
    }

    public function testANotificationWithoutFactsClaimsNothing(): void
    {
        // Sent by 1.0.0 and 1.0.1: failing or recovered, nobody knows.
        $html = (new HealthAlert())->html();
        $this->assertStringNotContainsString('is failing', $html);
        $this->assertStringContainsString('System Health', $html);
        $this->assertStringNotContainsString('is failing', (new HealthAlert())->getMailSubject());
    }

    /**
     * The mail is sent by the cron, with the language and the time zone of
     * the cron: the date must be written as its reader knows it.
     */
    public function testTheMailHasTheDateOfItsReader(): void
    {
        $formatter = Yii::$app->formatter;
        $before = [Yii::$app->language, $formatter->locale, $formatter->timeZone];
        foreach (Alerts::recipients() as $admin) {
            $admin->updateAttributes(['language' => 'it', 'time_zone' => 'Asia/Tokyo']);
        }
        $now = strtotime('2026-08-15 12:00:00 UTC');
        Checks::updateState('queue.stuck', Checks::STATUS_ERROR, 'stuck', [], $now);

        $body = (string)$this->getYiiModule()->grabLastSentEmail()->getSymfonyEmail()->getHtmlBody();
        $this->assertStringContainsString('15 ago 2026, 21:00:00', $body);
        $this->assertSame($before, [Yii::$app->language, $formatter->locale, $formatter->timeZone]);
    }

    /**
     * Runs $test with a mail server that fails while $down is true, or for
     * the addresses in $refused; $sent collects the addresses reached.
     */
    private function withMailServer(callable $test): void
    {
        $mailer = Yii::$app->get('mailer');
        $server = new class extends Mailer {
            public bool $down = true;
            public array $refused = [];
            public int $tries = 0;
            public array $sent = [];
            public string $timeout = '';

            public function send($message)
            {
                $this->tries++;
                $this->timeout = (string)ini_get('default_socket_timeout');
                $to = (string)array_key_first((array)$message->getTo());
                if ($this->down || in_array($to, $this->refused, true)) {
                    return false;
                }
                $this->sent[] = $to;
                return true;
            }
        };
        // The templates of HumHub, without which no mail can be composed.
        $server->viewPath = $mailer->viewPath;
        $server->htmlLayout = $mailer->htmlLayout;
        $server->textLayout = $mailer->textLayout;
        Yii::$app->set('mailer', $server);
        try {
            $test($server);
        } finally {
            Yii::$app->set('mailer', $mailer);
        }
    }

    public function testAMailThatCouldNotBeSentIsTriedAgain(): void
    {
        $this->withMailServer(function ($server) {
            $now = 1_800_000_000;
            $timeout = ini_get('default_socket_timeout');
            $admins = count(Alerts::recipients());
            $this->assertSame(Checks::ALERT_FAILING, Checks::updateState('queue.stuck', Checks::STATUS_ERROR, 'stuck', [], $now));
            $this->assertSame((string)Alerts::MAIL_TIMEOUT_SECONDS, $server->timeout);
            $this->assertSame($timeout, ini_get('default_socket_timeout'), 'Only for the mails.');
            $this->assertCount($admins, Alerts::pending()['queue.stuck']['to']);

            // Not at once, then less and less often.
            $this->assertSame(0, Alerts::retry($now + 60));
            $this->assertSame($admins, $server->tries);
            $tries = 0;
            for ($round = 1; $round < 76; $round++) {
                $before = $server->tries;
                Alerts::startRound();
                Alerts::retry($now + $round * 900);
                $tries += $server->tries > $before ? 1 : 0;
            }
            $this->assertGreaterThan(3, $tries);
            $this->assertLessThan(10, $tries);

            // The server is back.
            $server->down = false;
            Alerts::startRound();
            $sent = 0;
            for (; $round < 96; $round++) {
                $sent += Alerts::retry($now + $round * 900);
            }
            $this->assertSame($admins, $sent, 'Sent within the day, and once.');
            $this->assertSame([], Alerts::pending());
        });
    }

    public function testOnlyWhoDidNotReceiveTheMailReceivesItLater(): void
    {
        $this->withMailServer(function ($server) {
            $now = 1_800_000_000;
            $this->module()->settings->set('alertExtraRecipients', "ops@example.org\nnoc@example.org");
            $server->down = false;
            $server->refused = ['noc@example.org'];
            Checks::updateState('queue.stuck', Checks::STATUS_ERROR, 'stuck', [], $now);
            $this->assertSame(['mail:noc@example.org'], Alerts::pending()['queue.stuck']['to']);
            $server->refused = [];
            $server->sent = [];
            Alerts::retry($now + 900);
            $this->assertSame(['noc@example.org'], $server->sent);
        });
    }

    /**
     * Two bad addresses at the top of the list look like a server that is
     * down: the others are reached at the next try, not never.
     */
    public function testBadAddressesDoNotStopTheOthers(): void
    {
        $this->withMailServer(function ($server) {
            $now = 1_800_000_000;
            $admins = array_map(static fn(User $user) => $user->email, Alerts::recipients());
            $extra = ['a@example.org', 'b@example.org', 'c@example.org', 'd@example.org'];
            $this->module()->settings->set('alertExtraRecipients', implode("\n", $extra));
            $server->down = false;
            $server->refused = array_merge($admins, ['a@example.org', 'b@example.org']);
            Checks::updateState('queue.stuck', Checks::STATUS_ERROR, 'stuck', [], $now);
            $this->assertSame(Alerts::MAIL_FAILED_IN_A_ROW, $server->tries);
            for ($round = 1; $round < 40; $round++) {
                Alerts::startRound();
                Alerts::retry($now + $round * 900);
            }
            $this->assertSame(['c@example.org', 'd@example.org'], $server->sent, 'Each one once.');
        });
    }

    /** The addresses can be removed: an empty setting is a setting. */
    public function testTheAdditionalAddressesCanBeRemoved(): void
    {
        $form = new ConfigureForm($this->module());
        foreach (['ops@example.org' => ['ops@example.org'], '' => []] as $text => $expected) {
            $form->alertExtraRecipients = $text;
            $this->assertTrue($form->save());
            $this->module()->settings->reload();
            $this->assertSame($expected, Alerts::extraAddresses());
        }
    }

    public function testAMailNoLongerTrueIsNotSent(): void
    {
        $this->withMailServer(function ($server) {
            $now = 1_800_000_000;
            Checks::updateState('queue.stuck', Checks::STATUS_ERROR, 'stuck', [], $now);
            $server->down = false;
            Alerts::startRound();
            // Fine again, not yet for long enough: neither "failing" nor
            // "recovered" is true for sure.
            Checks::updateState('queue.stuck', Checks::STATUS_OK, 'fine', [], $now + 900);
            $this->assertSame(0, Alerts::retry($now + 900));
            foreach ([1800, 2700, 3600] as $later) {
                Checks::updateState('queue.stuck', Checks::STATUS_OK, 'fine', [], $now + $later);
            }
            $this->assertCount(count(Alerts::recipients()), $server->sent, 'The recovery only.');
            $this->assertSame([], Alerts::pending(), 'It replaces the mail that waited.');

            // Too late: the next reminder tells it.
            $server->down = true;
            Checks::updateState('queue.stuck', Checks::STATUS_ERROR, 'stuck', [], $now + 5000);
            $this->assertNotSame([], Alerts::pending());
            $server->down = false;
            Alerts::startRound();
            $this->assertSame(0, Alerts::retry($now + 5000 + 86400));
            $this->assertSame([], Alerts::pending());

            // Silenced meanwhile.
            $server->down = true;
            Checks::updateState('queue.consuming', Checks::STATUS_ERROR, 'stuck', [], $now);
            $this->module()->settings->set('alertsEnabled', 0);
            $this->assertSame(0, Alerts::retry($now + 900));
            $this->assertSame([], Alerts::pending());
        });
    }

    /**
     * A mail server that does not answer must not hold the cron once per
     * recipient and per alert.
     */
    public function testASlowMailServerIsNotTriedForEveryRecipient(): void
    {
        $this->withMailServer(function ($server) {
            $this->module()->settings->set('alertExtraRecipients', "a@example.org\nb@example.org");
            $lost = new \ReflectionProperty(Alerts::class, 'failedSeconds');
            $lost->setValue(null, (float)Alerts::MAIL_FAILED_SECONDS);
            Checks::updateState('queue.stuck', Checks::STATUS_ERROR, 'stuck', [], 1_800_000_000);
            $this->assertSame(0, $server->tries);
            $this->assertCount(count(Alerts::mailRecipients()), Alerts::pending()['queue.stuck']['to'], 'Late, not lost.');
            Alerts::startRound();
            Alerts::retry(1_800_000_900);
            $this->assertGreaterThan(0, $server->tries);
        });
    }

    public function testADamagedListOfPendingMailsHarmsNothing(): void
    {
        foreach (['x', '3', '{"queue.stuck":7}', '{"queue.stuck":{"kind":"failing","to":[[1]]}}'] as $value) {
            $this->module()->settings->set('pendingMails', $value);
            $this->assertSame(0, Alerts::retry(time()), $value);
        }
    }

    public function testTheAdditionalAddressesReceiveTheMailOnce(): void
    {
        $this->withMailServer(function ($server) {
            $server->down = false;
            $admins = Alerts::recipients();
            $form = new ConfigureForm($this->module());
            $form->alertExtraRecipients = 'ops@example.org, OPS@example.org ' . strtoupper($admins[0]->email);
            $this->assertTrue($form->save(), json_encode($form->getErrors()));
            Checks::updateState('queue.stuck', Checks::STATUS_ERROR, 'stuck', [], 1_800_000_000);
            $this->assertCount(count($admins) + 1, $server->sent);
            $this->assertContains('ops@example.org', $server->sent);

            $form->alertExtraRecipients = "ops@example.org\nnot-an-address";
            $this->assertFalse($form->save());
            $form->alertExtraRecipients = implode(' ', array_map(static fn(int $i) => "a$i@example.org", range(0, Alerts::MAX_EXTRA_RECIPIENTS)));
            $this->assertFalse($form->save());
        });
    }

    /**
     * Without recipients nobody was told: no date, and the alert goes out as
     * soon as there is somebody.
     */
    public function testAnAlertWithoutRecipientsIsNotSent(): void
    {
        $this->withMailServer(function ($server) {
            $server->down = false;
            $now = 1_800_000_000;
            $ids = array_map(static fn(User $user) => $user->id, Alerts::recipients());
            User::updateAll(['status' => User::STATUS_DISABLED], ['id' => $ids]);
            try {
                $this->assertFalse(Alerts::hasRecipients());
                $this->assertNull(Checks::updateState('queue.stuck', Checks::STATUS_ERROR, 'stuck', [], $now));
                $this->assertNull(Check::findOne('queue.stuck')->notified_at);
                $this->module()->settings->set('alertExtraRecipients', 'ops@example.org');
                $this->assertSame(Checks::ALERT_REMINDER, Checks::updateState('queue.stuck', Checks::STATUS_ERROR, 'stuck', [], $now + 900));
                $this->assertSame(['ops@example.org'], $server->sent);
            } finally {
                User::updateAll(['status' => User::STATUS_ENABLED], ['id' => $ids]);
            }
        });
    }

    public function testARoundByHandRunsAtOnceAndWritesNothingInTheCore(): void
    {
        $now = time();
        $this->cronRanAt($now - 60);
        $this->module()->settings->set('lastSampleAt', $now - 10);
        $this->assertFalse(Rounds::fast($now), 'Not due.');

        // As Yii builds a controller of the console map: its module is the
        // application, not this module.
        $controller = new class ('system-health', Yii::$app) extends HealthController {
            public function stdout($string)
            {
                return strlen($string);
            }

            public function stderr($string)
            {
                return strlen($string);
            }
        };
        $this->assertNotSame(ExitCode::TEMPFAIL, $controller->actionRun());
        $this->assertGreaterThan(0, (int)Check::find()->count());
        $this->assertGreaterThanOrEqual($now, (int)$this->module()->settings->getUncached('lastSampleAt'));
        $this->assertSame(0, (int)(new Query())->from('setting')->where(['name' => 'lastSampleAt', 'module_id' => 'base'])->count());
    }

    public function testARoundIsDoneAlsoWhenTheMutexCannotBeReleased(): void
    {
        // The connection to the database lost during the work: the release
        // is the first query that notices.
        $mutex = Yii::$app->get('mutex');
        Yii::$app->set('mutex', new class extends Mutex {
            // Or Yii tries the release again when the test process ends.
            public $autoRelease = false;

            protected function acquireLock($name, $timeout = 0)
            {
                return true;
            }

            protected function releaseLock($name)
            {
                throw new \RuntimeException('server has gone away');
            }
        });
        try {
            $this->assertTrue(Rounds::fast(null, true));
        } finally {
            Yii::$app->set('mutex', $mutex);
        }
    }

    public function testABrokenMutexDoesNotThrow(): void
    {
        $mutex = Yii::$app->get('mutex');
        Yii::$app->set('mutex', new class extends Mutex {
            protected function acquireLock($name, $timeout = 0)
            {
                throw new \RuntimeException('no lock backend');
            }

            protected function releaseLock($name)
            {
                return true;
            }
        });
        try {
            $this->assertFalse(Rounds::daily());
        } finally {
            Yii::$app->set('mutex', $mutex);
        }
    }
}
