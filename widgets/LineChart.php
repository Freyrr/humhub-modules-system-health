<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\systemHealth\widgets;

use humhub\components\Widget;
use humhub\helpers\Html;
use Yii;

/**
 * A small line chart, drawn as inline SVG on the server: no JavaScript,
 * no library, nothing to load — the page of a monitoring module must open
 * even when the assets of the instance are broken.
 *
 * The points are [unix time => value]; the horizontal axis spans the
 * whole range, so that the gaps (no measurement) stay visible as gaps.
 * The colors follow the theme through currentColor and the Bootstrap
 * variables.
 */
class LineChart extends Widget
{
    /** @var array<int, int> unix time => value */
    public array $points = [];

    public int $from = 0;
    public int $to = 0;

    /** A gap between two points longer than this breaks the line. */
    public int $maxGap = 5400;

    public string $label = '';

    /** Format the values as sizes (bytes). */
    public bool $bytes = false;

    public int $width = 640;
    public int $height = 140;

    public function run()
    {
        if ($this->points === []) {
            return Html::tag('p', Yii::t('SystemHealthModule.base', 'No measurement in this period.'), ['class' => 'text-body-secondary small mb-0']);
        }

        $padLeft = 4;
        $padRight = 4;
        $padTop = 8;
        $padBottom = 8;
        $w = $this->width - $padLeft - $padRight;
        $h = $this->height - $padTop - $padBottom;
        $span = max(1, $this->to - $this->from);
        $max = max(1, max($this->points));

        $x = fn(int $t) => round($padLeft + ($t - $this->from) / $span * $w, 1);
        $y = fn(int $v) => round($padTop + $h - $v / $max * $h, 1);

        // One path, broken where two points are further apart than
        // maxGap: a gap in the measurements is shown, not bridged. A point
        // with no neighbour on either side gets a dot, or it would be
        // invisible.
        $path = '';
        $dots = [];
        $times = array_keys($this->points);
        foreach ($times as $i => $time) {
            $joinedBefore = $i > 0 && $time - $times[$i - 1] <= $this->maxGap;
            $joinedAfter = isset($times[$i + 1]) && $times[$i + 1] - $time <= $this->maxGap;
            $path .= ($joinedBefore ? 'L' : 'M') . $x($time) . ' ' . $y($this->points[$time]) . ' ';
            if (!$joinedBefore && !$joinedAfter) {
                $dots[] = [$x($time), $y($this->points[$time])];
            }
        }

        $last = end($this->points);
        $format = fn(int $v) => $this->bytes ? Yii::$app->formatter->asShortSize($v, 1) : Yii::$app->formatter->asInteger($v);
        $title = Yii::t('SystemHealthModule.base', '{label}: highest {max}, last {last}', [
            'label' => $this->label,
            'max' => $format(max($this->points)),
            'last' => $format($last),
        ]);

        $svg = Html::beginTag('svg', [
            'viewBox' => "0 0 {$this->width} {$this->height}",
            'width' => '100%',
            'height' => $this->height,
            'preserveAspectRatio' => 'none',
            'role' => 'img',
            'aria-label' => $title,
            'class' => 'system-health-chart text-primary',
        ]);
        $svg .= Html::tag('title', Html::encode($title));
        $svg .= Html::tag('line', '', [
            'x1' => $padLeft, 'x2' => $padLeft + $w, 'y1' => $padTop + $h, 'y2' => $padTop + $h,
            'stroke' => 'currentColor', 'stroke-opacity' => '0.25', 'vector-effect' => 'non-scaling-stroke',
        ]);
        $svg .= Html::tag('path', '', [
            'd' => trim($path),
            'fill' => 'none',
            'stroke' => 'currentColor',
            'stroke-width' => '2',
            'vector-effect' => 'non-scaling-stroke',
            'stroke-linejoin' => 'round',
        ]);
        foreach ($dots as [$cx, $cy]) {
            // A zero-length segment with a round cap and a non-scaling
            // stroke: a circle would be stretched into an ellipse by
            // preserveAspectRatio="none".
            $svg .= Html::tag('path', '', [
                'd' => "M{$cx} {$cy} l0.01 0",
                'stroke' => 'currentColor', 'stroke-width' => '6', 'stroke-linecap' => 'round',
                'vector-effect' => 'non-scaling-stroke',
            ]);
        }
        $svg .= Html::endTag('svg');

        return Html::tag('div', $svg, ['class' => 'system-health-chart-wrap'])
            . Html::tag('div', Html::encode($title), ['class' => 'small text-body-secondary']);
    }
}
