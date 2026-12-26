<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace systemHealth\functional;

use humhub\libs\BasePermission;
use humhub\modules\admin\permissions\ManageModules;
use humhub\modules\admin\permissions\SeeAdminInformation;
use humhub\modules\marketplace\widgets\ModuleInstalledActionButtons;
use humhub\modules\systemHealth\services\StatusToken;
use humhub\modules\user\components\PermissionManager;
use PHPUnit\Framework\Assert;
use systemHealth\FunctionalTester;
use Yii;
use yii\helpers\Url;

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
        $I->dontSeeElement('#system-health-silenced');
        $I->amOnRoute('/system-health/admin', ['range' => '90d']);
        $I->seeResponseCodeIs(200);

        $I->amOnRoute('/system-health/admin/settings');
        $I->see('Send the alerts to the administrators');
        $I->submitForm('#system-health-settings', [
            'ConfigureForm[queueDepthWarning]' => '200',
            'ConfigureForm[queueDepthError]' => '2000',
            'ConfigureForm[errorsPerDayWarning]' => '10',
            'ConfigureForm[errorsPerDayError]' => '100',
            'ConfigureForm[sampleRetentionDays]' => '60',
            'ConfigureForm[alertExtraRecipients]' => 'ops@example.org, noc@example.org',
            'ConfigureForm[alertsEnabled]' => '0',
        ]);
        $I->seeInField('ConfigureForm[queueDepthWarning]', '200');
        Assert::assertSame("ops@example.org\nnoc@example.org", Yii::$app->getModule('system-health')->settings->getUncached('alertExtraRecipients'));

        // Silenced alerts are written on the page, not only in the settings.
        $I->amOnRoute('/system-health/admin');
        $I->seeElement('#system-health-silenced');
    }

    public function testThePageShowsWhatTakesTheSpaceAndTheMailsNotSent(FunctionalTester $I): void
    {
        $module = Yii::$app->getModule('system-health');
        $db = Yii::$app->db;
        foreach ([[0, 5000000], [31, 1000000]] as [$days, $size]) {
            foreach (['total', '<b>log</b>'] as $table) {
                $db->createCommand()->insert('system_health_sample', ['sampled_at' => date('Y-m-d H:i:s', time() - $days * 86400), 'metric' => 'db.size', 'dimension' => $table, 'value' => $size])->execute();
            }
        }
        $module->settings->set('pendingMails', '{"queue.stuck":{"kind":"failing","to":["user:1"],"tries":0,"next":0,"until":0},"cron.alive":{"kind":"failing","to":["user:1"]}}');
        Yii::$app->settings->set('cronLastRun', time() - 60);
        try {
            $I->amAdmin();
            $I->amOnRoute('/system-health/admin');
            $I->seeResponseCodeIs(200);
            $I->see('<b>log</b>', '#system-health-breakdown-db-size');
            $I->see('+4.0 MB', '#system-health-breakdown-db-size');
            $I->dontSeeElement('#system-health-breakdown-storage-uploads');
            $I->see('is trying again', '#system-health-check-queue-stuck');
            $I->dontSee('is trying again', '#system-health-check-cron-alive');
        } finally {
            $db->createCommand()->delete('system_health_sample')->execute();
        }
    }

    public function testUsersWithoutPermissionAreRefused(FunctionalTester $I): void
    {
        $I->amUser2();
        $I->amOnRoute('/system-health/admin');
        $I->seeResponseCodeIs(403);
        $I->amOnRoute('/system-health/admin/settings');
        $I->seeResponseCodeIs(403);
    }

    /**
     * "See admin information" without "Manage modules": the user reads the
     * checks and cannot change the module.
     */
    public function testADelegatedUserCannotChangeTheModule(FunctionalTester $I): void
    {
        $settings = Yii::$app->getModule('system-health')->settings;
        $settings->set('sampleRetentionDays', 90);
        $settings->set('alertsEnabled', 1);
        StatusToken::generate();
        $hash = $settings->get(StatusToken::SETTING_HASH);
        $this->allow(SeeAdminInformation::class);
        $I->amUser2();

        $I->amOnRoute('/system-health/admin');
        $I->seeResponseCodeIs(200);
        $I->seeElement('#system-health-checks');
        $I->dontSeeElement('#system-health-tab-settings');

        $I->amOnRoute('/system-health/admin/settings');
        $I->seeResponseCodeIs(403);
        $I->sendAjaxPostRequest(Url::to(['/system-health/admin/settings']), ['ConfigureForm' => [
            'alertsEnabled' => '0', 'sampleRetentionDays' => '7', 'queueDepthWarning' => '200', 'queueDepthError' => '2000',
            'errorsPerDayWarning' => '10', 'errorsPerDayError' => '100', 'statusEndpointEnabled' => '1',
        ]]);
        $I->seeResponseCodeIs(403);
        $I->sendAjaxPostRequest(Url::to(['/system-health/admin/token']));
        $I->seeResponseCodeIs(403);

        $settings = Yii::$app->getModule('system-health')->settings;
        $settings->reload();
        Assert::assertSame(90, (int)$settings->get('sampleRetentionDays'));
        Assert::assertSame(1, (int)$settings->get('alertsEnabled'));
        Assert::assertEmpty($settings->get(StatusToken::SETTING_ENABLED));
        Assert::assertSame($hash, $settings->get(StatusToken::SETTING_HASH));
    }

    public function testManageModulesAloneIsNotEnough(FunctionalTester $I): void
    {
        $this->allow(ManageModules::class);
        $I->amUser2();
        $I->amOnRoute('/system-health/admin/settings');
        $I->seeResponseCodeIs(403);
    }

    public function testBothPermissionsOpenTheSettings(FunctionalTester $I): void
    {
        $this->allow(SeeAdminInformation::class);
        $this->allow(ManageModules::class);
        $I->amUser2();
        $I->amOnRoute('/system-health/admin/settings');
        $I->seeResponseCodeIs(200);
        $I->see('Send the alerts to the administrators');
    }

    public function testTheModulesListLinksTheSettingsOnlyForWhoCanOpenThem(FunctionalTester $I): void
    {
        $this->allow(ManageModules::class);
        $I->amUser2();
        $I->amOnRoute('/admin/module/list');
        $I->seeResponseCodeIs(200);
        $I->see('System Health');
        $I->dontSeeElement('a[href*="system-health"][href*="settings"]');
        // The tab "Installed" of the marketplace lists the modules known
        // online, which the tests cannot reach: its card, drawn directly.
        Assert::assertStringNotContainsString('settings', $this->installedCard());

        $this->allow(SeeAdminInformation::class);
        // One process for every request of the test: the permissions it has
        // read are cached, where a real request starts afresh.
        Yii::$app->user->getPermissionManager()->clear();
        Yii::$app->runtimeCache->flush();
        $I->amOnRoute('/admin/module/list');
        Assert::assertStringContainsString('system-health', $this->installedCard());
        Assert::assertStringContainsString('settings', $this->installedCard());
    }

    /** The buttons of the card of the module in the tab "Installed". */
    private function installedCard(): string
    {
        return ModuleInstalledActionButtons::widget(['module' => Yii::$app->getModule('system-health')]);
    }

    /** Gives a permission to the group of User2 (Moderators). */
    private function allow(string $permission): void
    {
        (new PermissionManager())->setGroupState(3, $permission, BasePermission::STATE_ALLOW);
    }

    public function _after(FunctionalTester $I): void
    {
        foreach ([SeeAdminInformation::class, ManageModules::class] as $permission) {
            (new PermissionManager())->setGroupState(3, $permission, null);
        }
        $settings = Yii::$app->getModule('system-health')->settings;
        foreach (['sampleRetentionDays', 'alertsEnabled', 'alertExtraRecipients', 'pendingMails', StatusToken::SETTING_HASH, StatusToken::SETTING_ENABLED] as $name) {
            $settings->delete($name);
        }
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

        // The token in the header, for the monitors that can send one.
        $I->haveHttpHeader(StatusToken::HEADER, $token);
        $I->amOnRoute('/system-health/status');
        $I->seeResponseCodeIs(200);
        $I->haveHttpHeader(StatusToken::HEADER, 'wrong');
        $I->amOnRoute('/system-health/status');
        $I->seeResponseCodeIs(403);
        $I->deleteHeader(StatusToken::HEADER);
        $I->amOnRoute('/system-health/status');
        $I->seeResponseCodeIs(403);

        Yii::$app->settings->set('cronLastRun', 0);
        $I->amOnRoute('/system-health/status', ['token' => $token]);
        $I->seeResponseCodeIs(503);
        $I->see('"status":"unknown"');

        Yii::$app->settings->set('cronLastRun', time() - 7200);
        $I->amOnRoute('/system-health/status', ['token' => $token]);
        $I->seeResponseCodeIs(503);

        $module->settings->delete(StatusToken::SETTING_ENABLED);
        $module->settings->delete(StatusToken::SETTING_HASH);
    }
}
