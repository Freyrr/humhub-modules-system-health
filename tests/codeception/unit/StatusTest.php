<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace systemHealth\unit;

use humhub\modules\queue\driver\MySQL;
use humhub\modules\systemHealth\services\Checks;
use humhub\modules\systemHealth\services\Rounds;
use humhub\modules\systemHealth\services\Status;
use humhub\modules\systemHealth\services\StatusToken;
use systemHealth\SystemHealthTestCase;
use Yii;

/**
 * What the readers see: the live evaluation of the cron, the stale
 * marker, the token of the endpoint.
 */
class StatusTest extends SystemHealthTestCase
{
    public function testADeadCronIsSeenAlthoughTheStoredStateSaysOk(): void
    {
        $now = time();
        $this->cronRanAt($now - 60);
        Checks::updateState('cron.alive', Checks::STATUS_OK, 'runs', [], $now - 60);
        $this->cronRanAt($now - 7200);

        $checks = Status::checks($now);
        $this->assertSame(Checks::STATUS_ERROR, $checks['cron.alive']['status']);
        $this->assertTrue($checks['cron.alive']['live']);
        $this->assertTrue(Status::summary($now)['down']);
    }

    public function testAnOldStateIsStale(): void
    {
        $now = time();
        $this->cronRanAt($now - 60);
        Checks::updateState('queue.stuck', Checks::STATUS_OK, 'fine', [], $now - 7200);

        $this->assertTrue(Status::checks($now)['queue.stuck']['stale']);
        $this->assertTrue(Status::summary($now)['down']);
    }

    /**
     * errors.rate was evaluated once a day up to 1.0.5: the update must not
     * make an external monitor ring until the next round.
     */
    public function testTheUpdateFrom105IsNotAnOutage(): void
    {
        $now = time();
        $this->cronRanAt($now - 60);
        Checks::updateState('errors.rate', Checks::STATUS_OK, 'fine', [], $now - 20 * 3600);
        $this->module()->settings->set('lastSampleAt', $now - 600);
        $this->assertFalse(Status::summary($now)['down']);

        // The rounds stopped: it is stale like the other fast checks.
        $this->module()->settings->set('lastSampleAt', $now - 7200);
        $this->assertTrue(Status::checks($now)['errors.rate']['stale']);
    }

    public function testAFreshInstallIsNotDown(): void
    {
        $now = time();
        $this->cronRanAt($now - 60);
        $summary = Status::summary($now);
        $this->assertFalse($summary['down']);
        $this->assertSame(Checks::STATUS_UNKNOWN, $summary['checks']['queue.depth']);
    }

    public function testAnUnknownCronIsNotHiddenByAnOkCheck(): void
    {
        // Rounds launched by hand on an instance without cron: the checks
        // have a state, the cron never recorded a run.
        $now = time();
        $this->cronRanAt(0);
        Checks::updateState('queue.stuck', Checks::STATUS_OK, 'fine', [], $now - 60);

        $summary = Status::summary($now);
        $this->assertSame(Checks::STATUS_UNKNOWN, $summary['checks']['cron.alive']);
        $this->assertSame(Checks::STATUS_OK, $summary['checks']['queue.stuck']);
        $this->assertSame(Checks::STATUS_UNKNOWN, $summary['status']);
        $this->assertTrue($summary['down']);

        // An error stays an error.
        Checks::updateState('queue.stuck', Checks::STATUS_ERROR, 'stuck', [], $now - 60);
        $this->assertSame(Checks::STATUS_ERROR, Status::summary($now)['status']);
    }

    public function testStatesThatCannotBeReadAreNeverOk(): void
    {
        $now = time();
        $this->cronRanAt($now - 60);
        $db = Yii::$app->db;
        $db->createCommand('RENAME TABLE system_health_check TO system_health_check_away')->execute();
        try {
            $thrown = false;
            try {
                Status::summary($now);
            } catch (\Throwable) {
                $thrown = true;
            }
            $this->assertTrue($thrown, 'A cron that runs must not answer for checks nobody can read.');
            $this->assertSame(Checks::STATUS_OK, Status::live($now)['cron.alive']['status'], 'The page keeps the live checks.');
        } finally {
            $db->createCommand('RENAME TABLE system_health_check_away TO system_health_check')->execute();
        }
    }

    public function testAMessageInsideAMessageIsTranslatedToo(): void
    {
        // The queue of the tests is the instant one: the MySQL driver has
        // no measurement here, as when reading its table fails.
        $now = time();
        $this->cronRanAt($now - 60);
        $queue = Yii::$app->get('queue');
        Yii::$app->set('queue', ['class' => MySQL::class, 'mutex' => Yii::$app->mutex]);
        Yii::$app->language = 'en-US';
        try {
            Checks::runFast([], $now);
            $this->assertStringContainsString('the stuck jobs', Status::checks($now)['queue.stuck']['message']);
            Yii::$app->language = 'it';
            $message = Status::checks($now)['queue.stuck']['message'];
            $this->assertStringContainsString(Yii::t('SystemHealthModule.base', 'the stuck jobs'), $message);
            $this->assertStringNotContainsString('the stuck jobs', $message);
        } finally {
            Yii::$app->language = 'en-US';
            Yii::$app->set('queue', $queue);
        }
    }

    public function testTheRoundIsNotRepeatedByAProcessWithAnOldBookmark(): void
    {
        $now = time();
        $this->module()->settings->set('lastSampleAt', $now - 86400);
        $this->assertTrue(Rounds::isDue($now));
        // Another process runs the round: the database knows, the settings
        // cached in this process do not.
        Yii::$app->db->createCommand()->update('setting', ['value' => (string)$now], ['name' => 'lastSampleAt', 'module_id' => 'system-health'])->execute();
        $this->assertFalse(Rounds::isDue($now));
    }

    public function testAStoredMessageIsTranslatedForTheReader(): void
    {
        // Evaluated by the cron in English...
        $now = time();
        $this->cronRanAt($now - 60);
        Yii::$app->language = 'en-US';
        Checks::runFast(['queue.waiting' => ['' => 7], 'queue.stuck' => ['' => 0], 'queue.oldest_wait' => ['' => 0]], $now);
        $this->assertSame('7 jobs are waiting in the queue.', Status::checks($now)['queue.depth']['message']);

        // ...read by an Italian administrator in Italian.
        Yii::$app->language = 'it';
        try {
            $this->assertSame('7 job in attesa nella coda.', Status::checks($now)['queue.depth']['message']);
        } finally {
            Yii::$app->language = 'en-US';
        }
    }

    public function testTheTokenIsStoredAsAHash(): void
    {
        $this->assertFalse(StatusToken::isEnabled());
        $token = StatusToken::generate();
        $this->assertSame(hash('sha256', $token), $this->module()->settings->get(StatusToken::SETTING_HASH));
        $this->assertFalse(StatusToken::isEnabled(), 'A token alone does not open the endpoint.');
        $this->module()->settings->set(StatusToken::SETTING_ENABLED, 1);
        $this->assertTrue(StatusToken::isEnabled());
        $this->assertTrue(StatusToken::verify($token));
        $this->assertFalse(StatusToken::verify($token . 'x'));
        $this->assertFalse(StatusToken::verify(null));

        $new = StatusToken::generate();
        $this->assertFalse(StatusToken::verify($token));
        $this->assertTrue(StatusToken::verify($new));
    }
}
