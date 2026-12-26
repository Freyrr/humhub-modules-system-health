<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace systemHealth\unit;

use humhub\commands\CronController;
use humhub\modules\file\models\File;
use humhub\modules\queue\driver\MySQL as MySQLQueue;
use humhub\modules\systemHealth\models\Check;
use humhub\modules\systemHealth\services\Checks;
use humhub\modules\systemHealth\services\Rounds;
use humhub\modules\systemHealth\services\Sampler;
use humhub\modules\user\components\Session;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use systemHealth\SystemHealthTestCase;
use Yii;
use yii\base\BaseObject;
use yii\db\Query;
use yii\log\DbTarget;
use yii\log\Logger;
use yii\queue\JobInterface;

/**
 * What the module needs from HumHub, checked against the HumHub the tests
 * run on. Meant for the versions still to come (HUMHUB_IMAGE of
 * tests/bin/run-humhub-tests.sh, the Compatibility workflow).
 *
 * The module never breaks the cron: a query on a column that is gone is
 * caught, logged, and the check says "unknown". Right on a live instance,
 * but a test that only looks for exceptions would stay green. So here a
 * measurement that is missing, or an error in the log, is a failure.
 */
class CoreCompatibilityTest extends SystemHealthTestCase
{
    /** The columns of the core the queries of the module read or rely on. */
    private const COLUMNS = [
        'queue' => ['channel', 'pushed_at', 'delay', 'reserved_at', 'done_at'],
        'log' => ['id', 'level'],
        'user_http_session' => ['expire'],
        'file' => ['size'],
        'setting' => ['name', 'value', 'module_id'],
        'notification' => ['class', 'user_id', 'payload'],
        'user' => ['id'],
    ];

    /** Those compared as numbers: a Unix time that becomes a date would be read as 2026. */
    private const NUMERIC = [
        'queue' => ['pushed_at', 'delay', 'reserved_at', 'done_at'],
        'log' => ['id', 'level'],
        'user_http_session' => ['expire'],
    ];

    /** Everything the two rounds measure with the MySQL queue and a local disk. */
    private const METRICS = [
        'queue.waiting', 'queue.delayed', 'queue.reserved', 'queue.stuck', 'queue.oldest_wait',
        'errors.count', 'sessions.valid', 'sessions.expired', 'db.size', 'storage.files', 'storage.uploads',
    ];

    public function testEveryClassOfTheCoreInTheCodeExists(): void
    {
        $classes = [];
        foreach ($this->sources() as $path => $source) {
            preg_match_all('/^use ((?:humhub|yii)\\\\[\w\\\\]+)/m', $source, $found);
            foreach ($found[1] as $class) {
                // Those of the module are for the next test.
                if (!str_starts_with($class, 'humhub\\modules\\systemHealth\\')) {
                    $classes[$class][] = $path;
                }
            }
        }
        $this->assertGreaterThan(20, count($classes), 'The sources were read.');

        $missing = [];
        foreach ($classes as $class => $paths) {
            if (!class_exists($class) && !interface_exists($class) && !trait_exists($class)) {
                $missing[] = $class . ' (' . implode(', ', $paths) . ')';
            }
        }
        $this->assertSame([], $missing);
    }

    /**
     * A parent method of the core with another signature is a fatal error of
     * PHP, which no test survives: every class is loaded in a process of its
     * own, and the message is the failure.
     */
    public function testEveryClassOfTheModuleLoads(): void
    {
        $root = $this->module()->getBasePath();
        $script = <<<'PHP'
            [, $protected, $root, $class] = $argv;
            error_reporting(E_ALL & ~E_DEPRECATED);
            define('YII_ENABLE_ERROR_HANDLER', false);
            require $protected . '/vendor/autoload.php';
            require $protected . '/vendor/yiisoft/yii2/Yii.php';
            Yii::setAlias('@humhub', $protected . '/humhub');
            Yii::setAlias('@humhub/modules/systemHealth', $root);
            exit(class_exists($class) || interface_exists($class) || trait_exists($class) ? 0 : 3);
            PHP;

        $problems = [];
        $loaded = 0;
        foreach ($this->sources() as $source) {
            // The views, the migrations and config.php have no namespace.
            if (!preg_match('/^namespace ([\w\\\\]+);/m', $source, $namespace)
                || !preg_match('/^(?:(?:final|abstract|readonly) )*(?:class|interface|trait|enum) (\w+)/m', $source, $name)) {
                continue;
            }
            $class = $namespace[1] . '\\' . $name[1];
            $output = [];
            exec(implode(' ', array_map('escapeshellarg', [
                PHP_BINARY, '-d', 'display_errors=stdout', '-d', 'log_errors=0', '-r', $script, '--', Yii::getAlias('@app'), $root, $class,
            ])) . ' 2>&1', $output, $code);
            $loaded++;
            if ($code !== 0) {
                $problems[] = $class . ': ' . trim(implode(' ', $output));
            }
        }
        $this->assertGreaterThan(10, $loaded, 'The classes were found.');
        $this->assertSame([], $problems);
    }

    public function testTheTablesOfTheCoreHaveTheColumnsTheModuleReads(): void
    {
        $problems = [];
        foreach (self::COLUMNS as $name => $columns) {
            $table = Yii::$app->db->schema->getTableSchema('{{%' . $name . '}}', true);
            if ($table === null) {
                $problems[] = "$name: no table";
                continue;
            }
            foreach ($columns as $column) {
                $schema = $table->getColumn($column);
                if ($schema === null) {
                    $problems[] = "$name.$column: no column";
                } elseif (in_array($column, self::NUMERIC[$name] ?? [], true) && !in_array($schema->phpType, ['integer', 'double'], true)) {
                    $problems[] = "$name.$column: {$schema->dbType} is not a number";
                }
            }
        }
        $this->assertSame([], $problems);
    }

    /**
     * The rows are written by the core, not by inserts of the test: a column
     * that keeps its name and changes its meaning is seen too.
     */
    public function testTheModuleCountsWhatTheCoreWrites(): void
    {
        $this->withMySQLQueue(function (MySQLQueue $queue) {
            $now = time();
            Sampler::sampleFast($now);

            $queue->push(new CompatibilityJob());
            $queue->delay(3600)->push(new CompatibilityJob());

            $target = new DbTarget();
            $target->messages = [
                ['An error', Logger::LEVEL_ERROR, 'compatibility', microtime(true), [], 0],
                ['A warning', Logger::LEVEL_WARNING, 'compatibility', microtime(true), [], 0],
                ['An information', Logger::LEVEL_INFO, 'compatibility', microtime(true), [], 0],
            ];
            $target->export();

            Yii::$app->db->createCommand()->delete('{{%user_http_session}}')->execute();
            (new Session(['timeout' => 1200]))->writeSession('compatibility-test', 'x');

            $files = Sampler::sampleDaily($now)['storage.files'][''];
            $file = new File(['file_name' => 'compatibility.txt', 'mime_type' => 'text/plain', 'size' => 1234]);
            $this->assertTrue($file->save(), print_r($file->getErrors(), true));

            $measured = Sampler::sampleFast($now + 120);
            $this->assertSame(1, $measured['queue.waiting']['']);
            $this->assertSame(1, $measured['queue.delayed']['']);
            $this->assertSame(0, $measured['queue.reserved']['']);
            $this->assertEqualsWithDelta(120, $measured['queue.oldest_wait'][''], 5, 'The delayed job is not due.');
            $this->assertSame(['error' => 1, 'warning' => 1], $measured['errors.count']);
            $this->assertSame(1, $measured['sessions.valid']['']);
            $this->assertSame(0, $measured['sessions.expired']['']);
            $this->assertSame($files + 1234, Sampler::sampleDaily($now)['storage.files']['']);

            // Taken by a worker that never came back: the driver itself
            // reserves the job.
            $reserve = new \ReflectionMethod($queue, 'reserve');
            $this->assertNotNull($reserve->invoke($queue));
            $later = $now + $this->module()->stuckJobSeconds + 60;
            $measured = Sampler::sampleFast($later);
            $this->assertSame(1, $measured['queue.reserved']['']);
            $this->assertSame(1, $measured['queue.stuck']['']);
        });
    }

    /**
     * @depends testEveryClassOfTheModuleLoads
     */
    public function testNoMeasurementAndNoCheckIsLost(): void
    {
        $this->withMySQLQueue(function () {
            $now = time();
            $this->cronRanAt($now - 30);
            // The history the checks need: a day for the errors, a week for
            // the growth.
            $this->sample($now - 23 * 3600, 'errors.count', 'error', 0);
            foreach ([10, 1] as $days) {
                $this->sample($now - $days * 86400, 'db.size', 'total', 1000);
                $this->sample($now - $days * 86400, 'storage.uploads', 'total', 1000);
            }

            $errors = $this->errorsDuring(function () use ($now) {
                // The first round takes the bookmark of the log only.
                $this->assertTrue(Rounds::fast($now, true));
                $this->assertTrue(Rounds::fast($now, true));
                $this->assertTrue(Rounds::daily($now));
            });
            $this->assertSame([], $errors);

            $stored = (new Query())->select('metric')->distinct()->from('system_health_sample')
                ->where(['>=', 'sampled_at', date('Y-m-d H:i:s', $now)])->column();
            $this->assertSame([], array_diff(self::METRICS, $stored), 'Measurements not taken.');

            $unknown = Check::find()->select('check_id')->where(['status' => Checks::STATUS_UNKNOWN])->column();
            // The version of HumHub is asked online.
            $this->assertSame([], array_diff($unknown, ['humhub.version']), 'Checks that do not see.');
            $this->assertSame([], array_diff(['queue.depth', 'queue.stuck', 'queue.consuming', 'errors.rate',
                'storage.growth', 'sessions.gc', 'db.size'], Check::find()->select('check_id')->column()));
        });
    }

    /**
     * The two events of the cron in config.php, through a real controller of
     * the core. A constant renamed fails at the loading, but an event the core
     * stops triggering, or triggers with another shape, fails nowhere: the
     * module just stops measuring — and the staleness it reports is then
     * the only alarm. The entry of the admin menu is in functional/AdminCest.
     *
     * "cron/run" ends with afterAction() of the controller, the method of Yii
     * that triggers EVENT_AFTER_ACTION with the action: createAction() also
     * says that the action "run" still exists.
     */
    public function testTheRunOfTheCronRunsTheFastRound(): void
    {
        $this->withMySQLQueue(function () {
            $cron = new CronController('cron', Yii::$app);
            $action = $cron->createAction('run');
            $this->assertNotNull($action, 'CronController has no action "run" any more.');
            $this->assertSame(0, (int)$this->module()->settings->getUncached('lastSampleAt', 0));
            $cron->afterAction($action, null);
            $this->assertGreaterThan(0, (int)$this->module()->settings->getUncached('lastSampleAt', 0), 'The run of the cron ran no round.');
        });
    }

    /**
     * Triggered by a controller of the cron, as "cron/run" does: the other
     * handlers of the core write to its output.
     */
    public function testTheDailyRunOfTheCronRunsTheDailyRound(): void
    {
        $this->withMySQLQueue(function () {
            $this->assertSame(0, (int)$this->module()->settings->getUncached('lastPurgeAt', 0));
            (new CronController('cron', Yii::$app))->trigger(CronController::EVENT_ON_DAILY_RUN);
            $this->assertGreaterThan(0, (int)$this->module()->settings->getUncached('lastPurgeAt', 0), 'The daily run of the cron ran no round.');
        });
    }

    /**
     * The PHP files of the module that run on an installation.
     *
     * @return array<string, string> path => source
     */
    private function sources(): array
    {
        $root = $this->module()->getBasePath();
        $sources = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            if ($file->getExtension() === 'php' && !preg_match('#^(tests|vendor|messages)/#', $path)) {
                $sources[$path] = (string)file_get_contents($file->getPathname());
            }
        }

        return $sources;
    }

    /** Runs $test with the queue of a real installation, empty. */
    private function withMySQLQueue(callable $test): void
    {
        $queue = Yii::$app->get('queue');
        Yii::$app->set('queue', ['class' => MySQLQueue::class]);
        try {
            /** @var MySQLQueue $mysql */
            $mysql = Yii::$app->get('queue');
            $mysql->clear();
            $test($mysql);
            $mysql->clear();
        } finally {
            Yii::$app->set('queue', $queue);
        }
    }

    /**
     * The errors of the module and of the database logged while $body runs.
     *
     * @return string[]
     */
    private function errorsDuring(callable $body): array
    {
        $logger = Yii::getLogger();
        $own = new Logger(['flushInterval' => PHP_INT_MAX]);
        Yii::setLogger($own);
        try {
            $body();
        } finally {
            Yii::setLogger($logger);
        }

        $errors = [];
        foreach ($own->messages as [$message, $level, $category]) {
            if ($level === Logger::LEVEL_ERROR && ($category === 'system-health' || str_starts_with($category, 'yii\db'))) {
                $errors[] = "[$category] " . (is_string($message) ? $message : (string)print_r($message, true));
            }
        }

        return $errors;
    }
}

/** A job that does nothing. */
class CompatibilityJob extends BaseObject implements JobInterface
{
    public function execute($queue)
    {
    }
}
