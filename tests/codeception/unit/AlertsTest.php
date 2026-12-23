<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace systemHealth\unit;

use humhub\modules\notification\jobs\SendBulkNotification;
use humhub\modules\notification\models\Notification;
use humhub\modules\systemHealth\commands\HealthController;
use humhub\modules\systemHealth\models\Check;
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
