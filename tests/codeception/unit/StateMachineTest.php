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

    /**
     * "Last alert" on the page is the date of an alert that was sent.
     */
    public function testAnAlertNotSentHasNoDate(): void
    {
        $now = 1_800_000_000;
        $admins = count(Alerts::recipients());

        $this->assertNull(Checks::updateState('humhub.version', Checks::STATUS_WARNING, 'new version', [], $now));
        $this->assertNull(Check::findOne('humhub.version')->notified_at);

        $this->module()->settings->set('alertsEnabled', 0);
        foreach (['queue.stuck', 'queue.consuming'] as $check) {
            $this->assertNull(Checks::updateState($check, Checks::STATUS_ERROR, 'stuck', [], $now));
            $this->assertNull(Check::findOne($check)->notified_at);
        }

        // Enabled again: a recovery of what nobody was told is no news, an
        // old failure is told as one that goes on.
        $this->module()->settings->set('alertsEnabled', 1);
        $this->assertNull(Checks::updateState('queue.stuck', Checks::STATUS_OK, 'fine', [], $now + 900));
        $this->assertMailSent(0);
        $this->assertSame(Checks::ALERT_REMINDER, Checks::updateState('queue.consuming', Checks::STATUS_ERROR, 'stuck', [], $now + 900));
        $this->assertMailSent($admins);
        $this->assertSame($now + 900, strtotime(Check::findOne('queue.consuming')->notified_at));

        // Told, then silenced: the date of the alert that was sent stays.
        $this->module()->settings->set('alertsEnabled', 0);
        $this->assertNull(Checks::updateState('queue.consuming', Checks::STATUS_ERROR, 'stuck', [], $now + 5 * 86400));
        $this->assertSame($now + 900, strtotime(Check::findOne('queue.consuming')->notified_at));
    }

    /**
     * Told as a warning, an error during the silence: nobody knows of the
     * error, so it does not wait for the reminder.
     */
    public function testAFailureThatGotWorseInTheSilenceIsToldAfterIt(): void
    {
        $now = 1_800_000_000;
        $admins = count(Alerts::recipients());
        $this->assertSame(Checks::ALERT_FAILING, Checks::updateState('errors.rate', Checks::STATUS_WARNING, 'some', [], $now));

        $this->module()->settings->set('alertsEnabled', 0);
        foreach ([900, 1800] as $later) {
            $this->assertNull(Checks::updateState('errors.rate', Checks::STATUS_ERROR, 'many', [], $now + $later));
        }
        $check = Check::findOne('errors.rate');
        $this->assertSame(Checks::STATUS_WARNING, (int)$check->notified_status);
        $this->assertSame($now, strtotime($check->notified_at));
        $this->assertMailSent($admins);

        $this->module()->settings->set('alertsEnabled', 1);
        $this->assertSame(Checks::ALERT_WORSE, Checks::updateState('errors.rate', Checks::STATUS_ERROR, 'many', [], $now + 2700));
        $this->assertMailSent($admins * 2);
        // Once.
        $this->assertNull(Checks::updateState('errors.rate', Checks::STATUS_ERROR, 'many', [], $now + 3600));
        $this->assertMailSent($admins * 2);
    }

    /**
     * Worse and back during the silence: what was told is still true.
     */
    public function testAFailureBackToWhatWasToldIsNoNews(): void
    {
        $now = 1_800_000_000;
        Checks::updateState('errors.rate', Checks::STATUS_WARNING, 'some', [], $now);
        $this->module()->settings->set('alertsEnabled', 0);
        Checks::updateState('errors.rate', Checks::STATUS_ERROR, 'many', [], $now + 900);
        Checks::updateState('errors.rate', Checks::STATUS_WARNING, 'some', [], $now + 1800);
        $this->module()->settings->set('alertsEnabled', 1);
        $this->assertNull(Checks::updateState('errors.rate', Checks::STATUS_WARNING, 'some', [], $now + 2700));
        $this->assertSame(Checks::ALERT_REMINDER, Checks::updateState('errors.rate', Checks::STATUS_WARNING, 'some', [], $now + 86400));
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
