<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\systemHealth\services;

use Yii;
use yii\db\Query;

/**
 * The stored measurements as series for the charts of the page.
 *
 * The samples are grouped in buckets in PHP — an hour for 24 hours, six
 * hours for a week, a day for 30 and 90 days — so that a chart has a few dozen
 * points whatever the interval of the rounds. Within a bucket a gauge
 * (queue depth, sizes, sessions) keeps its highest value: the peak is
 * what an administrator looks for; a counter (errors since the previous
 * round) is summed.
 */
class Series
{
    public const RANGE_24H = '24h';
    public const RANGE_7D = '7d';
    public const RANGE_30D = '30d';
    public const RANGE_90D = '90d';
    public const RANGES = [self::RANGE_24H, self::RANGE_7D, self::RANGE_30D, self::RANGE_90D];

    public const AGG_MAX = 'max';
    public const AGG_SUM = 'sum';

    /** The series measured once a day, by the daily round. */
    public const DAILY_CHARTS = ['database', 'uploads'];

    /**
     * The series shown on the page: id => [metric, dimension, aggregation].
     */
    public const CHARTS = [
        'queue' => ['queue.waiting', '', self::AGG_MAX],
        'errors' => ['errors.count', 'error', self::AGG_SUM],
        'sessions' => ['sessions.valid', '', self::AGG_MAX],
        'database' => ['db.size', 'total', self::AGG_MAX],
        'uploads' => ['storage.uploads', 'total', self::AGG_MAX],
    ];

    public static function rangeLabels(): array
    {
        return [
            self::RANGE_24H => Yii::t('SystemHealthModule.base', '24 hours'),
            self::RANGE_7D => Yii::t('SystemHealthModule.base', '7 days'),
            self::RANGE_30D => Yii::t('SystemHealthModule.base', '30 days'),
            self::RANGE_90D => Yii::t('SystemHealthModule.base', '90 days'),
        ];
    }

    public static function chartLabel(string $chart): string
    {
        return match ($chart) {
            'queue' => Yii::t('SystemHealthModule.base', 'Waiting jobs'),
            'errors' => Yii::t('SystemHealthModule.base', 'Errors in the log'),
            'sessions' => Yii::t('SystemHealthModule.base', 'Valid sessions'),
            'database' => Yii::t('SystemHealthModule.base', 'Database size'),
            'uploads' => Yii::t('SystemHealthModule.base', 'Uploads size'),
            default => $chart,
        };
    }

    /**
     * [span in seconds, bucket in seconds] of a range.
     *
     * @return array{0: int, 1: int}
     */
    public static function span(string $range): array
    {
        return match ($range) {
            self::RANGE_7D => [7 * 86400, 6 * 3600],
            self::RANGE_30D => [30 * 86400, 86400],
            self::RANGE_90D => [90 * 86400, 86400],
            default => [86400, 3600],
        };
    }

    /**
     * The points of one series: [bucket start (unix time) => value],
     * only the buckets with samples. A missing bucket is a gap in the
     * chart, never a zero: no measurement is not "nothing happened".
     *
     * @return array<int, int>
     */
    public static function points(string $metric, string $dimension, string $aggregation, string $range, ?int $now = null): array
    {
        $now ??= time();
        [$span, $bucket] = self::span($range);
        $from = $now - $span;

        $rows = (new Query())
            ->select(['sampled_at', 'value'])
            ->from('system_health_sample')
            ->where(['metric' => $metric, 'dimension' => $dimension])
            ->andWhere(['>', 'sampled_at', date('Y-m-d H:i:s', $from)])
            ->orderBy(['sampled_at' => SORT_ASC])
            // Row by row: 90 days of a short interval are many rows.
            ->createCommand()->query();

        $points = [];
        foreach ($rows as $row) {
            $time = (int)strtotime($row['sampled_at']);
            $key = $from + intdiv($time - $from, $bucket) * $bucket;
            $value = (int)$row['value'];
            if (!isset($points[$key])) {
                $points[$key] = $value;
            } elseif ($aggregation === self::AGG_SUM) {
                $points[$key] += $value;
            } else {
                $points[$key] = max($points[$key], $value);
            }
        }
        return $points;
    }

    /**
     * The parts of a size measured by the daily round (the largest tables of
     * "db.size", the directories of "storage.uploads"), the largest first,
     * each with its size about 30 days before — or in the oldest measurement
     * there is, at least GROWTH_MIN_DAYS before.
     *
     * A part missing from the older measurement has no older size (null): it
     * may be new, or a table that was not among the largest ones.
     *
     * @return array{at: int, before: int|null, parts: array<string, array{0: int, 1: int|null}>}|null
     *         null when there is no measurement
     */
    public static function breakdown(string $metric): ?array
    {
        $rounds = static fn() => (new Query())
            ->from('system_health_sample')
            ->where(['metric' => $metric, 'dimension' => 'total']);
        $last = $rounds()->max('sampled_at');
        if ($last === null) {
            return null;
        }
        $at = (int)strtotime($last);
        $limit = date('Y-m-d H:i:s', $at - Checks::GROWTH_MIN_DAYS * 86400 + Checks::GROWTH_TOLERANCE_SECONDS);
        $before = $rounds()->andWhere(['<=', 'sampled_at', date('Y-m-d H:i:s', $at - 30 * 86400)])->max('sampled_at')
            ?? $rounds()->andWhere(['<=', 'sampled_at', $limit])->min('sampled_at');

        $sizes = static fn(string $when): array => (new Query())
            ->select(['value', 'dimension'])
            ->from('system_health_sample')
            ->where(['metric' => $metric, 'sampled_at' => $when])
            ->andWhere(['<>', 'dimension', 'total'])
            ->orderBy(['value' => SORT_DESC])
            ->indexBy('dimension')
            ->column();
        $old = $before === null ? [] : $sizes($before);
        $parts = [];
        foreach (array_slice($sizes($last), 0, Sampler::DB_TOP_TABLES, true) as $name => $size) {
            $parts[(string)$name] = [(int)$size, isset($old[$name]) ? (int)$old[$name] : null];
        }

        return ['at' => $at, 'before' => $before === null ? null : (int)strtotime($before), 'parts' => $parts];
    }

    /**
     * Every chart of the page for a range.
     *
     * @return array<string, array<int, int>>
     */
    public static function charts(string $range, ?int $now = null): array
    {
        $charts = [];
        foreach (self::CHARTS as $id => [$metric, $dimension, $aggregation]) {
            $charts[$id] = self::points($metric, $dimension, $aggregation, $range, $now);
        }
        return $charts;
    }

    /**
     * The longest distance between two points that the line of a chart
     * still joins: a bucket and a half, or a day and a half for the series
     * measured once a day — otherwise at 24 hours and 7 days every point
     * of a daily series would be an island and the chart would look empty.
     */
    public static function maxGap(string $chart, string $range): int
    {
        [, $bucket] = self::span($range);

        return in_array($chart, self::DAILY_CHARTS, true) ? max((int)($bucket * 1.5), 36 * 3600) : (int)($bucket * 1.5);
    }

    /**
     * Whether a chart shows bytes (formatted as sizes on the axis).
     */
    public static function isBytes(string $chart): bool
    {
        return in_array($chart, ['database', 'uploads'], true);
    }
}
