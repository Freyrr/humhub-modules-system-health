<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace systemHealth\unit;

use humhub\modules\systemHealth\models\Check;
use humhub\modules\systemHealth\services\Alerts;
use humhub\modules\systemHealth\services\Checks;
use systemHealth\SystemHealthTestCase;

/**
 * The alert state machine on the real tables, with the real mailer of the
 * tests: one mail per administrator when a check fails, none while it
 * keeps failing, one when it recovers.
 */
class StateMachineTest extends SystemHealthTestCase
{
    public function testFailingThenRecoveredMailsOnceEach(): void
    {
        $admins = count(Alerts::recipients());
        $this->assertGreaterThan(0, $admins, 'The fixtures have an administrator with a mail address.');
        $now = 1_800_000_000;

        $this->assertSame(Checks::ALERT_FAILING, Checks::updateState('queue.stuck', Checks::STATUS_ERROR, 'stuck', [], $now));
        $this->assertMailSent($admins);

        $this->assertNull(Checks::updateState('queue.stuck', Checks::STATUS_ERROR, 'stuck', [], $now + 900));
        $this->assertMailSent($admins);

        $this->assertSame(Checks::ALERT_RECOVERED, Checks::updateState('queue.stuck', Checks::STATUS_OK, 'fine', [], $now + 1800));
        $this->assertMailSent($admins * 2);

        $check = Check::findOne('queue.stuck');
        $this->assertSame(Checks::STATUS_OK, (int)$check->status);
        $this->assertNull($check->failing_since);
    }

    public function testFlappingCheckWaitsForTheThreshold(): void
    {
        $now = 1_800_000_000;
        $this->assertNull(Checks::updateState('queue.depth', Checks::STATUS_WARNING, 'deep', [], $now));
        $this->assertMailSent(0);
        $this->assertSame(Checks::ALERT_FAILING, Checks::updateState('queue.depth', Checks::STATUS_WARNING, 'deep', [], $now + 900));
    }

    public function testSilencedAlertsStillRecordTheState(): void
    {
        $this->module()->settings->set('alertsEnabled', 0);
        Checks::updateState('queue.stuck', Checks::STATUS_ERROR, 'stuck', [], 1_800_000_000);
        $this->assertMailSent(0);
        $this->assertSame(Checks::STATUS_ERROR, (int)Check::findOne('queue.stuck')->status);
    }

    public function testSilentChecksNeverMail(): void
    {
        Checks::updateState('humhub.version', Checks::STATUS_WARNING, 'new version', [], 1_800_000_000);
        $this->assertMailSent(0);
    }

    public function testUnknownNeitherHealsNorAlerts(): void
    {
        $now = 1_800_000_000;
        Checks::updateState('queue.stuck', Checks::STATUS_ERROR, 'stuck', [], $now);
        $mails = count(Alerts::recipients());
        $this->assertNull(Checks::updateState('queue.stuck', Checks::STATUS_UNKNOWN, 'blind', [], $now + 900));
        $this->assertMailSent($mails);
        $this->assertNotNull(Check::findOne('queue.stuck')->failing_since);
    }
}
