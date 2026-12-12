<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace systemHealth\unit;

use humhub\modules\systemHealth\services\Checks;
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

    public function testAFreshInstallIsNotDown(): void
    {
        $now = time();
        $this->cronRanAt($now - 60);
        $summary = Status::summary($now);
        $this->assertFalse($summary['down']);
        $this->assertSame(Checks::STATUS_UNKNOWN, $summary['checks']['queue.depth']);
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
