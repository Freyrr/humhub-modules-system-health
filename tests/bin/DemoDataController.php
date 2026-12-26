<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace systemHealth\dev;

use humhub\modules\systemHealth\services\Checks;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Demo measurements for the development environment (tests/bin/dev-setup.sh):
 * 30 days of plausible samples in the tables of the module — never in the
 * tables of the core — then a real round, so that the page shows true live
 * checks next to the history. Development only: registered by
 * dev-setup.sh in the console configuration of the dev container.
 */
class DemoDataController extends Controller
{
    public function actionIndex(): int
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('system_health_sample')->execute();
        // Nor the states and the mails of an earlier use of the instance.
        $db->createCommand()->delete('system_health_check')->execute();
        Yii::$app->getModule('system-health')->settings->delete('pendingMails');
        $now = time();
        $rows = [];
        mt_srand(42);
        for ($t = $now - 90 * 86400; $t <= $now; $t += 900) {
            $hour = (int)date('G', $t);
            $day = 1 - ($now - $t) / (90 * 86400);
            $busy = $hour >= 8 && $hour <= 22 ? 1 : 0.2;
            $at = date('Y-m-d H:i:s', $t);
            // A queue that fills during the day and empties at night, with
            // one burst five days ago.
            $burst = abs($now - 5 * 86400 - $t) < 3 * 3600 ? 140 : 0;
            $rows[] = [$at, 'queue.waiting', '', (int)round(4 + 18 * $busy + mt_rand(0, 6) + $burst)];
            $rows[] = [$at, 'errors.count', 'error', mt_rand(0, 100) < 6 * $busy ? mt_rand(1, 3) : 0];
            $rows[] = [$at, 'errors.count', 'warning', mt_rand(0, 3)];
            $rows[] = [$at, 'sessions.valid', '', (int)round(40 + 160 * $busy * (0.8 + 0.4 * mt_rand(0, 100) / 100))];
            $rows[] = [$at, 'sessions.expired', '', mt_rand(20, 90)];
            if ($hour === 3 && (int)date('i', $t) < 15) {
                $rows[] = [$at, 'db.size', 'total', (int)(410e6 * (1 + 0.38 * $day))];
                $rows[] = [$at, 'storage.uploads', 'total', (int)(2.1e9 * (1 + 0.42 * $day))];
                // The parts, each with its own growth.
                foreach (['comment' => [92e6, 0.3], 'notification' => [71e6, 0.9], 'content' => [58e6, 0.25], 'log' => [44e6, -0.4],
                    'file' => [31e6, 0.4], 'like' => [24e6, 0.35], 'user_http_session' => [12e6, 0]] as $table => [$size, $growth]) {
                    $rows[] = [$at, 'db.size', $table, (int)($size * (1 + $growth * $day))];
                }
                foreach (['file' => [1.9e9, 0.43], 'profile_image' => [1.6e8, 0.3], 'oembed' => [2.4e7, 0.1]] as $folder => [$size, $growth]) {
                    $rows[] = [$at, 'storage.uploads', $folder, (int)($size * (1 + $growth * $day))];
                }
            }
        }
        foreach (array_chunk($rows, 1000) as $chunk) {
            $db->createCommand()->batchInsert('system_health_sample', ['sampled_at', 'metric', 'dimension', 'value'], $chunk)->execute();
        }
        $this->stdout(count($rows) . " demo samples.\n");

        // The checks evaluated on the demo numbers of the last round: a real
        // round would measure this tiny development instance (a few MB, no
        // sessions) and mix it with the demo history. The cron checks are
        // evaluated live by the page anyway. The bookmark of the rounds is
        // set to now, so that the cron of the container does not overwrite
        // the demo states before the screenshots.
        $last = static function (string $metric, string $dimension) use ($rows): int {
            $value = 0;
            foreach ($rows as $row) {
                if ($row[1] === $metric && $row[2] === $dimension) {
                    $value = $row[3];
                }
            }
            return $value;
        };
        Yii::$app->getModule('system-health')->settings->set('lastSampleAt', $now);
        Checks::runFast([
            'queue.waiting' => ['' => $last('queue.waiting', '')],
            'queue.stuck' => ['' => 0],
            'queue.oldest_wait' => ['' => 20],
            'sessions.valid' => ['' => $last('sessions.valid', '')],
            'sessions.expired' => ['' => $last('sessions.expired', '')],
        ], $now);
        Checks::runDaily([
            'db.size' => ['total' => $last('db.size', 'total')],
            'storage.uploads' => ['total' => $last('storage.uploads', 'total')],
        ], $now);
        $this->stdout('Checks: ' . implode(', ', Checks::all()) . "\n");

        return ExitCode::OK;
    }
}
