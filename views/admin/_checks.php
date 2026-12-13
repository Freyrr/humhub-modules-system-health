<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\systemHealth\services\Checks;
use humhub\modules\systemHealth\services\Series;
use humhub\modules\systemHealth\widgets\LineChart;

/* @var $this View */
/* @var $checks array<string, array> */
/* @var $charts array<string, array<int, int>> */
/* @var $range string */
/* @var $now int */
/* @var $error string|null */

$formatter = Yii::$app->formatter;
$badge = static fn(int $status) => match ($status) {
    Checks::STATUS_OK => 'text-bg-success',
    Checks::STATUS_WARNING => 'text-bg-warning',
    Checks::STATUS_ERROR => 'text-bg-danger',
    default => 'text-bg-secondary',
};
$date = static fn(?string $value) => $value === null ? '' : $formatter->asDatetime($value, 'short');
[$span] = Series::span($range);
?>
<?php if ($error !== null): ?>
    <div class="alert alert-warning"><?= Html::encode($error) ?></div>
<?php endif; ?>

<div class="table-responsive">
    <table class="table table-sm align-middle" id="system-health-checks">
        <thead>
        <tr>
            <th scope="col"><?= Yii::t('SystemHealthModule.base', 'Check') ?></th>
            <th scope="col"><?= Yii::t('SystemHealthModule.base', 'State') ?></th>
            <th scope="col"><?= Yii::t('SystemHealthModule.base', 'What it sees') ?></th>
            <th scope="col"><?= Yii::t('SystemHealthModule.base', 'Failing since') ?></th>
            <th scope="col"><?= Yii::t('SystemHealthModule.base', 'Last evaluated') ?></th>
            <th scope="col"><?= Yii::t('SystemHealthModule.base', 'Last alert') ?></th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($checks as $id => $check): ?>
            <tr id="system-health-check-<?= Html::encode(str_replace('.', '-', $id)) ?>">
                <th scope="row"><?= Html::encode(Checks::label($id)) ?></th>
                <td>
                    <span class="badge <?= $badge($check['status']) ?>"><?= Html::encode(Checks::statusLabel($check['status'])) ?></span>
                    <?php if ($check['stale']): ?>
                        <span class="badge text-bg-dark"><?= Yii::t('SystemHealthModule.base', 'stale') ?></span>
                    <?php endif; ?>
                </td>
                <td>
                    <?= Html::encode($check['message']) ?>
                    <?php if ($check['stale']): ?>
                        <div class="small text-body-secondary"><?= Yii::t('SystemHealthModule.base', 'The module has not evaluated this check for too long: the cron or the module itself is not running.') ?></div>
                    <?php endif; ?>
                </td>
                <td><?= Html::encode($date($check['since'])) ?></td>
                <td>
                    <?= Html::encode($date($check['last_run_at'])) ?>
                    <?php if ($check['live']): ?>
                        <span class="text-body-secondary small">(<?= Yii::t('SystemHealthModule.base', 'live') ?>)</span>
                    <?php endif; ?>
                </td>
                <td><?= Html::encode($date($check['notified_at'])) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<div class="d-flex flex-wrap align-items-center gap-2 mt-4 mb-3">
    <h4 class="m-0 me-auto"><?= Yii::t('SystemHealthModule.base', 'Measurements') ?></h4>
    <div class="btn-group btn-group-sm" role="group" aria-label="<?= Html::encode(Yii::t('SystemHealthModule.base', 'Period')) ?>">
        <?php foreach (Series::rangeLabels() as $one => $label): ?>
            <?= Html::a(Html::encode($label), ['index', 'range' => $one], [
                'class' => 'btn ' . ($one === $range ? 'btn-primary' : 'btn-light'),
                'aria-current' => $one === $range ? 'true' : null,
            ]) ?>
        <?php endforeach; ?>
    </div>
</div>

<div class="row g-4">
    <?php foreach ($charts as $chart => $points): ?>
        <div class="col-md-6" id="system-health-chart-<?= Html::encode($chart) ?>">
            <h5><?= Html::encode(Series::chartLabel($chart)) ?></h5>
            <?= LineChart::widget([
                'points' => $points,
                'from' => $now - $span,
                'to' => $now,
                'maxGap' => Series::maxGap($chart, $range),
                'label' => Series::chartLabel($chart),
                'bytes' => Series::isBytes($chart),
            ]) ?>
        </div>
    <?php endforeach; ?>
</div>

<h4 class="mt-4"><?= Yii::t('SystemHealthModule.base', 'Mail') ?></h4>
<p class="text-body-secondary">
    <?= Yii::t('SystemHealthModule.base', 'HumHub has no mail queue to inspect: mail failures appear as errors in the log. The honest way to know whether the alerts reach you is to send yourself a test mail.') ?>
</p>
<?= Html::beginForm(['test-mail'], 'post') ?>
<?= Html::submitButton(Yii::t('SystemHealthModule.base', 'Send me a test mail'), ['class' => 'btn btn-light btn-sm', 'id' => 'system-health-test-mail']) ?>
<?= Html::endForm() ?>
