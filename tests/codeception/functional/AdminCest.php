<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace systemHealth\functional;

use humhub\modules\systemHealth\services\StatusToken;
use systemHealth\FunctionalTester;
use Yii;

/**
 * The page of the module and the status endpoint.
 */
class AdminCest
{
    public function testAdminSeesTheChecksAndTheSettings(FunctionalTester $I): void
    {
        Yii::$app->settings->set('cronLastRun', time() - 60);
        $I->amAdmin();
        $I->amOnRoute('/admin/user');
        $I->see('System Health');

        $I->amOnRoute('/system-health/admin');
        $I->seeResponseCodeIs(200);
        $I->seeElement('#system-health-checks');
        $I->see('The cron of HumHub runs.');
        $I->amOnRoute('/system-health/admin', ['range' => '30d']);
        $I->seeResponseCodeIs(200);

        $I->amOnRoute('/system-health/admin/settings');
        $I->see('Send the alerts to the administrators');
        $I->submitForm('#system-health-settings', [
            'ConfigureForm[queueDepthWarning]' => '200',
            'ConfigureForm[queueDepthError]' => '2000',
            'ConfigureForm[errorsPerDayWarning]' => '10',
            'ConfigureForm[errorsPerDayError]' => '100',
            'ConfigureForm[sampleRetentionDays]' => '60',
        ]);
        $I->seeInField('ConfigureForm[queueDepthWarning]', '200');
    }

    public function testUsersWithoutPermissionAreRefused(FunctionalTester $I): void
    {
        $I->amUser2();
        $I->amOnRoute('/system-health/admin');
        $I->seeResponseCodeIs(403);
        $I->amOnRoute('/system-health/admin/settings');
        $I->seeResponseCodeIs(403);
    }

    public function testTheEndpointNeedsToBeEnabledAndTheToken(FunctionalTester $I): void
    {
        $module = Yii::$app->getModule('system-health');
        $module->settings->delete(StatusToken::SETTING_ENABLED);
        $I->amOnRoute('/system-health/status', ['token' => 'anything']);
        $I->seeResponseCodeIs(404);

        $token = StatusToken::generate();
        $module->settings->set(StatusToken::SETTING_ENABLED, 1);
        $I->amOnRoute('/system-health/status', ['token' => 'wrong']);
        $I->seeResponseCodeIs(403);

        Yii::$app->settings->set('cronLastRun', time() - 60);
        Yii::$app->settings->set('cronLastDailyRun', time() - 60);
        $I->amOnRoute('/system-health/status', ['token' => $token]);
        $I->seeResponseCodeIs(200);
        $I->see('"cron.alive":"ok"');
        $I->dontSee('The cron of HumHub');

        Yii::$app->settings->set('cronLastRun', time() - 7200);
        $I->amOnRoute('/system-health/status', ['token' => $token]);
        $I->seeResponseCodeIs(503);

        $module->settings->delete(StatusToken::SETTING_ENABLED);
        $module->settings->delete(StatusToken::SETTING_HASH);
    }
}
