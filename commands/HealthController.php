<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\systemHealth\commands;

use humhub\modules\systemHealth\services\Checks;
use humhub\modules\systemHealth\services\Rounds;
use humhub\modules\systemHealth\services\Sampler;
use humhub\modules\systemHealth\services\Status;
use Throwable;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\helpers\Console;

/**
 * Console commands of the module: yii system-health/...
 */
class HealthController extends Controller
{
    private const NOT_DONE = "The round was not done: another one is running (try again in a minute), or it failed (see the log of HumHub, category system-health).\n";

    /**
     * Prints the state of the checks, one per line — suitable for a quick
     * look or a cron-based external watchdog.
     *
     * The cron checks are evaluated live, like on the page: a dead cron is
     * reported even though the module itself has stopped running. Exit
     * code 0 when nothing is in error or stale and the state of the cron is
     * known, 1 otherwise (and 2 when the state cannot be read at all).
     */
    public function actionStatus(): int
    {
        try {
            $checks = Status::checks();
        } catch (Throwable $e) {
            $this->stderr('The state cannot be read: ' . $e->getMessage() . "\n", Console::FG_RED);
            return 2;
        }

        foreach ($checks as $id => $check) {
            $word = Status::word($check['status']);
            $color = match ($check['status']) {
                Checks::STATUS_OK => Console::FG_GREEN,
                Checks::STATUS_WARNING => Console::FG_YELLOW,
                Checks::STATUS_ERROR => Console::FG_RED,
                default => Console::FG_GREY,
            };
            $this->stdout(str_pad($id, 18));
            $this->stdout(str_pad($word, 9), $color);
            if ($check['stale']) {
                $this->stdout('stale ', Console::FG_RED);
            }
            $this->stdout($check['message'] . "\n");
        }

        return Status::summary(null, $checks)['down'] ? ExitCode::UNSPECIFIED_ERROR : ExitCode::OK;
    }

    /**
     * Runs a fast round now, whatever the interval: measurements, checks,
     * alerts. For trying the module after the installation.
     *
     * Not through $this->module: the controllers of the console map belong
     * to the application, and its settings are those of the core.
     */
    public function actionRun(): int
    {
        if (!Rounds::fast(null, true)) {
            $this->stderr(self::NOT_DONE);
            return ExitCode::TEMPFAIL;
        }
        $this->stdout("Round done.\n");
        return $this->actionStatus();
    }

    /**
     * Runs the daily round now: heavy measurements, daily checks, purge.
     *
     * Here the scan of the uploads has no time limit, and it is made before
     * the round so that a long one does not keep the fast rounds waiting.
     * With a storage too large for the limit of the cron, run this command
     * once a day in a cron job of its own.
     */
    public function actionDaily(): int
    {
        try {
            $uploads = Sampler::scanUploads();
        } catch (Throwable $e) {
            // A directory that cannot be read costs its own measurement, not
            // the rest of the round.
            $this->stderr('The uploads cannot be measured: ' . $e->getMessage() . "\n", Console::FG_RED);
            Yii::error('Scan of the uploads failed: ' . $e->getMessage(), 'system-health');
            $uploads = [];
        }
        if (!Rounds::daily(null, $uploads)) {
            $this->stderr(self::NOT_DONE);
            return ExitCode::TEMPFAIL;
        }
        $this->stdout("Daily round done.\n");
        return $this->actionStatus();
    }
}
