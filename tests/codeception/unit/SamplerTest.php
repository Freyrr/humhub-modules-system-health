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
