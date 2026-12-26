<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace systemHealth\dev;

use humhub\models\ModuleEnabled;
use humhub\modules\notification\models\Notification;
use humhub\modules\systemHealth\models\Check;
use humhub\modules\systemHealth\notifications\HealthAlert;
use humhub\modules\systemHealth\services\Checks;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\db\Query;

/**
 * The steps of tests/bin/run-upgrade-test.sh inside HumHub: "prepare" runs
 * with the published version of the module, the others with the new code.
 * So "prepare" uses only what every published version has.
 */
class UpgradeTestController extends Controller
{
    private const FILE = '/data/upgrade-test.json';

    /** Not the defaults: an update that resets a setting is seen. */
    private const SETTINGS = [
        'sampleRetentionDays' => '60',
        'alertsEnabled' => '1',
        'queueDepthWarning' => '77',
        'queueDepthError' => '777',
        'errorsPerDayWarning' => '33',
        'errorsPerDayError' => '333',
        // Since 1.0.6; the older versions keep it without reading it.
        'alertExtraRecipients' => 'ops@example.org',
        'statusEndpointEnabled' => '1',
        'statusTokenHash' => '2bb80d537b1da3e38bd30361aa855686bde0eacd7162fef6a25fe97bf527a25b',
    ];

    /** What the rounds measure on a real installation. */
    private const METRICS = [
        'queue.waiting', 'queue.delayed', 'queue.reserved', 'queue.stuck', 'queue.oldest_wait',
        'errors.count', 'sessions.valid', 'sessions.expired', 'db.size', 'storage.files', 'storage.uploads',
    ];

    /** @var string[] */
    private array $problems = [];

    /**
     * No mail leaves the container. A step of its own: HumHub reads the
     * setting only when it starts.
     */
    public function actionConfigure(): int
    {
        Yii::$app->settings->set('mailerTransportType', 'file');

        return ExitCode::OK;
    }

    /** An installation that has been working for a while. */
    public function actionPrepare(): int
    {
        $module = Yii::$app->getModule('system-health');
        foreach (self::SETTINGS as $name => $value) {
            $module->settings->set($name, $value);
        }

        $now = time();
        $rows = [];
        for ($at = $now - 35 * 86400; $at < $now; $at += 2 * 3600) {
            foreach ([['queue.waiting', '', 5], ['errors.count', 'error', 1], ['sessions.valid', '', 40],
                ['db.size', 'total', 400000000], ['storage.uploads', 'total', 2000000000]] as [$metric, $dimension, $value]) {
                $rows[] = [date('Y-m-d H:i:s', $at), $metric, $dimension, $value];
            }
        }
        Yii::$app->db->createCommand()->batchInsert('system_health_sample', ['sampled_at', 'metric', 'dimension', 'value'], $rows)->execute();

        // The state of the checks, with alerts already sent. The first is
        // delivered by the old version, the second waits in the queue and is
        // delivered by the new one.
        Checks::updateState('queue.stuck', Checks::STATUS_ERROR, 'old failure', ['count' => 3], $now - 7200);
        Yii::$app->queue->run(false);
        Checks::updateState('sessions.gc', Checks::STATUS_WARNING, 'old warning', ['count' => 9], $now - 3600);
        Checks::updateState('db.size', Checks::STATUS_OK, 'fine', [], $now - 3600);

        // What "system-health/run" of 1.0.0 and 1.0.1 left in the core.
        if (version_compare($module->version, '1.0.2', '<')) {
            Yii::$app->settings->set('lastSampleAt', 0);
        }

        file_put_contents(self::FILE, json_encode([
            'version' => $module->version,
            'state' => $this->state(),
            'jobs' => (int)Yii::$app->queue->getWaitingJobCount(),
            'notifications' => (int)Notification::find()->where(['class' => HealthAlert::class])->count(),
        ]));
        $this->stdout("Prepared with $module->version.\n");

        return ExitCode::OK;
    }

    /** What the Marketplace does after it has replaced the files. */
    public function actionUpdate(): int
    {
        Yii::$app->moduleManager->flushCache();
        $module = Yii::$app->moduleManager->getModule('system-health');
        $module->update();
        $enabled = ModuleEnabled::findOne(['module_id' => 'system-health']);
        if ($enabled !== null && $enabled->hasAttribute('version')) {
            $enabled->version = $module->version;
            $enabled->save();
        }

        return ExitCode::OK;
    }

    /** Right after the update: nothing lost, nothing changed. */
    public function actionVerifyData(): int
    {
        $before = json_decode((string)file_get_contents(self::FILE), true);
        $after = json_decode((string)json_encode($this->state()), true);
        foreach ($before['state'] as $what => $value) {
            $this->check($value === $after[$what], "$what changed:\n  before " . json_encode($value) . "\n  after  " . json_encode($after[$what]));
        }
        $this->check($before['jobs'] > 0, 'The old version left no notification in the queue: the test proves nothing.');
        $this->check(
            !(new Query())->from('{{%setting}}')->where(['module_id' => 'base', 'name' => 'lastSampleAt'])->exists(),
            'The stray "lastSampleAt" is still in the settings of HumHub.',
        );

        return $this->result('data');
    }

    /** After the cron and the queue have run with the new code. */
    public function actionVerifyRuns(): int
    {
        $before = json_decode((string)file_get_contents(self::FILE), true);
        $since = date('Y-m-d H:i:s', (int)filemtime(self::FILE));

        $measured = (new Query())->select('metric')->distinct()->from('system_health_sample')->where(['>=', 'sampled_at', $since])->column();
        $this->check(array_diff(self::METRICS, $measured) === [], 'Not measured by the cron: ' . implode(', ', array_diff(self::METRICS, $measured)));
        $this->check((int)Yii::$app->settings->getUncached('cronLastRun') >= time() - 600, 'HumHub no longer writes "cronLastRun".');
        $this->check((int)Yii::$app->settings->getUncached('cronLastDailyRun') >= time() - 600, 'HumHub no longer writes "cronLastDailyRun".');

        // The version of HumHub is asked online.
        $unknown = array_diff(Check::find()->select('check_id')->where(['status' => Checks::STATUS_UNKNOWN])->column(), ['humhub.version']);
        $this->check($unknown === [], 'Checks that do not see: ' . implode(', ', $unknown));
        $this->check((int)Check::find()->where(['>=', 'last_run_at', $since])->count() >= 8, 'The checks were not evaluated by the cron.');

        // The notifications of the old version can be opened, and the one
        // that waited in the queue was delivered.
        $notifications = Notification::find()->where(['class' => HealthAlert::class])->all();
        $this->check(count($notifications) > $before['notifications'], 'The notification in the queue was not delivered.');
        foreach ($notifications as $notification) {
            $model = $notification->getBaseModel();
            $this->check(trim(strip_tags((string)$model->html())) !== '' && trim((string)$model->getMailSubject()) !== '', "Notification $notification->id is empty.");
        }

        $errors = (new Query())->select(['category', 'message'])->from('{{%log}}')->where(['level' => 1])
            ->andWhere(['or', ['category' => 'system-health'], ['like', 'message', 'system_health'], ['like', 'message', 'systemHealth']])->all();
        foreach ($errors as $error) {
            $this->problems[] = 'In the log: [' . $error['category'] . '] ' . mb_substr($error['message'], 0, 400);
        }

        return $this->result('runs');
    }

    /** The structure of the tables of the module, to compare with a new installation. */
    public function actionSchema(): int
    {
        foreach (['system_health_check', 'system_health_sample'] as $table) {
            $sql = (string)Yii::$app->db->createCommand('SHOW CREATE TABLE ' . $table)->queryOne()['Create Table'];
            $this->stdout(preg_replace('/ AUTO_INCREMENT=\d+/', '', $sql) . "\n");
        }

        return ExitCode::OK;
    }

    /** After the module is disabled: it leaves nothing. */
    public function actionVerifyGone(): int
    {
        $tables = Yii::$app->db->createCommand("SHOW TABLES LIKE 'system\\_health\\_%'")->queryColumn();
        $this->check($tables === [], 'Tables left: ' . implode(', ', $tables));
        $settings = (new Query())->select('name')->from('{{%setting}}')->where(['module_id' => 'system-health'])->column();
        $this->check($settings === [], 'Settings left: ' . implode(', ', $settings));

        return $this->result('uninstall');
    }

    private function state(): array
    {
        $settings = [];
        foreach (array_keys(self::SETTINGS) as $name) {
            $settings[$name] = (string)Yii::$app->getModule('system-health')->settings->getUncached($name);
        }

        return [
            'settings' => $settings,
            'samples' => (new Query())->select(['n' => 'COUNT(*)', 'sum' => "SUM(CRC32(CONCAT_WS('|', id, sampled_at, metric, dimension, value)))"])
                ->from('system_health_sample')->one(),
            'checks' => (new Query())->select(['check_id', 'status', 'message', 'details', 'last_run_at', 'last_ok_at', 'failing_since',
                'notified_at', 'consecutive_failures'])->from('system_health_check')->orderBy('check_id')->all(),
        ];
    }

    private function check(bool $ok, string $problem): void
    {
        if (!$ok) {
            $this->problems[] = $problem;
        }
    }

    private function result(string $step): int
    {
        foreach ($this->problems as $problem) {
            $this->stderr("FAILED ($step): $problem\n");
        }

        return $this->problems === [] ? ExitCode::OK : ExitCode::UNSPECIFIED_ERROR;
    }
}
