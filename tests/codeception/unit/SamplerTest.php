<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace systemHealth\unit;

use humhub\modules\systemHealth\services\Checks;
use humhub\modules\systemHealth\services\Sampler;
use systemHealth\SystemHealthTestCase;
use Yii;
use yii\db\Query;
use yii\helpers\FileHelper;

/**
 * The measurements on the real database engine of the tests (MariaDB 11
 * or MySQL 8.4): the queries that use information_schema and CAST are
 * the ones a harness on another engine cannot prove.
 */
class SamplerTest extends SystemHealthTestCase
{
    public function testDailyMeasuresTheDatabaseAndTheFiles(): void
    {
        $measured = Sampler::sampleDaily(time());

        $this->assertArrayHasKey('db.size', $measured);
        $this->assertGreaterThan(0, $measured['db.size']['total']);
        $this->assertLessThanOrEqual(Sampler::DB_TOP_TABLES + 1, count($measured['db.size']));
        $this->assertArrayHasKey('storage.files', $measured);
        $this->assertGreaterThanOrEqual(0, $measured['storage.files']['']);
        $this->assertGreaterThan(0, (new Query())->from('system_health_sample')->where(['metric' => 'db.size'])->count());
    }

    public function testTheUploadsAreMeasuredPerDirectory(): void
    {
        $this->withUploads(function () {
            $measured = Sampler::sampleDaily(time());
            $this->assertSame(['file' => 300, 'profile_image' => 50, 'total' => 350], $this->sorted($measured['storage.uploads']));
        });
    }

    public function testTheUploadsAreReadWhereHumHubKeepsThem(): void
    {
        // The data mount can be moved (fs.mounts.data), outside the webroot.
        $dir = Yii::getAlias('@runtime/system-health-mount');
        FileHelper::createDirectory("$dir/file");
        file_put_contents("$dir/file/a", str_repeat('x', 70));
        $mount = Yii::$app->fs->getDataMountConfig();
        $path = $mount->path;
        $mount->path = $dir;
        try {
            $this->assertContains(['storage.uploads', 'total', 70], Sampler::scanUploads());
            $mount->path = $dir . '/missing';
            $this->assertSame([], Sampler::scanUploads(), 'Nothing to read is no measurement, not zero.');
        } finally {
            $mount->path = $path;
            FileHelper::removeDirectory($dir);
        }
    }

    public function testAnUnfinishedScanIsNeverAPartialSize(): void
    {
        $this->withUploads(function () {
            $now = time();
            // No time at all: the scan stops at the first directory.
            $this->assertNull(Sampler::scanUploads(0));
            $this->module()->uploadsScanSeconds = 0;
            $measured = Sampler::sampleDaily($now);
            $this->assertSame([], $measured['storage.uploads']);
            $this->assertArrayHasKey('db.size', $measured);
            $this->assertSame(0, (int)(new Query())->from('system_health_sample')->where(['metric' => 'storage.uploads'])->count());

            [$status, $message] = Checks::evaluateDaily($measured, $now)['storage.growth'];
            $this->assertSame(Checks::STATUS_UNKNOWN, $status);
            $this->assertStringContainsString('system-health/daily', (string)$message);

            // A scan made by the console, without a limit, is used...
            $uploads = Sampler::scanUploads();
            $this->assertSame(350, Sampler::sampleDaily($now, $uploads)['storage.uploads']['total']);

            // ...and stands in for the scans of the cron that do not finish.
            Yii::$app->db->createCommand()->delete('system_health_sample')->execute();
            foreach ([10, 1] as $days) {
                $this->sample($now - $days * 86400, 'db.size', 'total', 1000);
                $this->sample($now - $days * 86400, 'storage.uploads', 'total', 1000);
            }
            $this->assertSame(Checks::STATUS_OK, Checks::evaluateDaily($measured, $now)['storage.growth'][0]);

            // For a day and a half, not longer.
            $this->assertSame(Checks::STATUS_UNKNOWN, Checks::evaluateDaily($measured, $now + 86400)['storage.growth'][0]);
        });
    }

    public function testTheScanCanBeOffInTheCron(): void
    {
        $this->withUploads(function () {
            $now = time();
            $this->module()->uploadsScanSeconds = 0;
            // Not even opened: an unreadable directory would give [] too,
            // but as "could not be measured".
            $mount = Yii::$app->fs->getDataMountConfig();
            $mount->path .= '/missing';
            $measured = Sampler::sampleDaily($now);
            $this->assertSame([], $measured['storage.uploads']);

            [$status, $message] = Checks::evaluateDaily($measured, $now)['storage.growth'];
            $this->assertSame(Checks::STATUS_UNKNOWN, $status);
            $this->assertStringContainsString('is off in the cron', (string)$message);
            $this->assertStringContainsString('system-health/daily', (string)$message);
        });
    }

    /** Runs $test with a small uploads directory of its own. */
    private function withUploads(callable $test): void
    {
        // The tests of HumHub keep their data mount out of the webroot.
        $mount = Yii::$app->fs->getDataMountConfig();
        $path = $mount->path;
        $seconds = $this->module()->uploadsScanSeconds;
        $dir = sys_get_temp_dir() . '/system-health-' . uniqid();
        foreach (['file/a/1' => 100, 'file/b/2' => 200, 'profile_image/3' => 50] as $file => $size) {
            FileHelper::createDirectory(dirname("$dir/uploads/$file"));
            file_put_contents("$dir/uploads/$file", str_repeat('x', $size));
        }
        $mount->path = "$dir/uploads";
        try {
            $test();
        } finally {
            $mount->path = $path;
            $this->module()->uploadsScanSeconds = $seconds;
            FileHelper::removeDirectory($dir);
        }
    }

    private function sorted(array $values): array
    {
        ksort($values);
        return $values;
    }

    public function testErrorsAreCountedSinceTheBookmark(): void
    {
        // The first round only sets the bookmark: the errors already in the
        // log are not news.
        Sampler::sampleFast(time());
        $this->assertNotNull($this->module()->settings->get('lastErrorLogId'));

        foreach ([1, 1, 2] as $level) {
            Yii::$app->db->createCommand()->insert('log', [
                'level' => $level, 'category' => 'test', 'log_time' => microtime(true), 'prefix' => '', 'message' => 'test',
            ])->execute();
        }
        $measured = Sampler::sampleFast(time());
        $this->assertSame(2, $measured['errors.count']['error']);
        $this->assertSame(1, $measured['errors.count']['warning']);
    }

    public function testErrorsAreNotLostWhenTheStoreFails(): void
    {
        Sampler::sampleFast(time());
        $bookmark = $this->module()->settings->get('lastErrorLogId');
        Yii::$app->db->createCommand()->insert('log', [
            'level' => 1, 'category' => 'test', 'log_time' => microtime(true), 'prefix' => '', 'message' => 'test',
        ])->execute();

        // The insert of the round fails: the bookmark stays...
        Yii::$app->db->createCommand('RENAME TABLE system_health_sample TO system_health_sample_off')->execute();
        try {
            Sampler::sampleFast(time());
        } finally {
            Yii::$app->db->createCommand('RENAME TABLE system_health_sample_off TO system_health_sample')->execute();
        }
        $this->assertSame((string)$bookmark, (string)$this->module()->settings->get('lastErrorLogId'));

        // ...and the next round counts the error late, not never.
        $measured = Sampler::sampleFast(time());
        $this->assertSame(1, $measured['errors.count']['error']);
        $this->assertNotSame((string)$bookmark, (string)$this->module()->settings->get('lastErrorLogId'));
    }

    public function testSessionsAreCounted(): void
    {
        Yii::$app->db->createCommand()->delete('user_http_session')->execute();
        $now = time();
        foreach ([$now + 600, $now + 600, $now - 600] as $i => $expire) {
            Yii::$app->db->createCommand()->insert('user_http_session', [
                'id' => 'system-health-test-' . $i, 'expire' => $expire, 'user_id' => null, 'data' => '',
            ])->execute();
        }
        $measured = Sampler::sampleFast($now);
        $this->assertSame(2, $measured['sessions.valid']['']);
        $this->assertSame(1, $measured['sessions.expired']['']);
    }

    public function testOldSessionsAreNotTheStateOfToday(): void
    {
        $now = time();
        foreach (['sessions.valid', 'sessions.expired'] as $metric) {
            $this->sample($now - 3600, $metric, '', 5);
        }
        $this->assertSame(Checks::STATUS_OK, Checks::evaluateDaily([], $now)['sessions.gc'][0]);
        // The measurement stopped working: "ok" would be about the past.
        $this->assertSame(Checks::STATUS_UNKNOWN, Checks::evaluateDaily([], $now + 2 * 86400)['sessions.gc'][0]);
    }

    /**
     * With the shortest retention the only sample old enough is the one of
     * seven days ago, taken some seconds earlier or later than now.
     */
    public function testTheGrowthWorksWithTheShortestRetention(): void
    {
        $now = time();
        foreach (['db.size', 'storage.uploads'] as $metric) {
            $this->sample($now - 7 * 86400 + 60, $metric, 'total', 1000);
        }
        $measured = ['db.size' => ['total' => 1000], 'storage.uploads' => ['total' => 1000]];
        $this->assertSame(Checks::STATUS_OK, Checks::evaluateDaily($measured, $now)['storage.growth'][0]);
        $this->assertSame(Checks::STATUS_UNKNOWN, Checks::evaluateDaily($measured, $now - 86400)['storage.growth'][0]);
    }

    public function testTheInstantQueueOfTheTestsIsNotApplicable(): void
    {
        // The tests run the jobs at once (driver Instant): there is no
        // queue, and the checks must say so instead of "ok".
        $measured = Sampler::sampleFast(time());
        $this->assertArrayNotHasKey('queue.waiting', $measured);
        $result = Checks::evaluateFast($measured, time());
        $this->assertSame(Checks::STATUS_UNKNOWN, $result['queue.depth'][0]);
        $this->assertStringContainsString('Instant', (string)$result['queue.depth'][1]);
    }

    public function testPurgeKeepsTheRetention(): void
    {
        $now = time();
        $this->sample($now - 100 * 86400, 'queue.waiting', '', 1);
        $this->sample($now - 10 * 86400, 'queue.waiting', '', 2);
        $this->assertSame(1, Sampler::purge($now));
        $this->assertSame(1, (int)(new Query())->from('system_health_sample')->count());
    }
}
