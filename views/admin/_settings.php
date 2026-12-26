<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\systemHealth\models\ConfigureForm;
use humhub\modules\systemHealth\Module;
use humhub\modules\systemHealth\services\StatusToken;
use humhub\widgets\form\ActiveForm;
use yii\helpers\Url;

/* @var $this View */
/* @var $model ConfigureForm */
/* @var $token string|null a token just generated, shown once */
/* @var $module Module */

$unit = static fn(string $unit) => ['inputTemplate' => '<div class="input-group" style="max-width: 16em;">{input}<span class="input-group-text">'
    . Html::encode($unit) . '</span></div>'];
$number = ['style' => 'max-width: 16em;'];
$formatter = Yii::$app->formatter;
$time = static fn($value) => (int)$value > 0 ? $formatter->asDatetime((int)$value, 'short') : Yii::t('SystemHealthModule.base', 'never');
$settings = $module->settings;
?>
<?php $form = ActiveForm::begin(['acknowledge' => true, 'id' => 'system-health-settings']) ?>
<?= $form->field($model, 'alertsEnabled')->checkbox() ?>
<?= $form->field($model, 'alertExtraRecipients')->textarea(['rows' => 2, 'style' => 'max-width: 32em;']) ?>
<?= $form->field($model, 'queueDepthWarning')->input('number', $number + ['min' => 1]) ?>
<?= $form->field($model, 'queueDepthError')->input('number', $number + ['min' => 1]) ?>
<?= $form->field($model, 'errorsPerDayWarning')->input('number', $number + ['min' => 1]) ?>
<?= $form->field($model, 'errorsPerDayError')->input('number', $number + ['min' => 1]) ?>
<?= $form->field($model, 'sampleRetentionDays', $unit(Yii::t('SystemHealthModule.base', 'days')))->input('number', [
    'min' => Module::MIN_SAMPLE_RETENTION_DAYS,
    'max' => Module::MAX_SAMPLE_RETENTION_DAYS,
]) ?>
<?= $form->field($model, 'statusEndpointEnabled')->checkbox() ?>
<?= Html::saveButton() ?>
<?php ActiveForm::end() ?>

<h4 class="mt-4"><?= Yii::t('SystemHealthModule.base', 'Status endpoint') ?></h4>
<?php if ($token !== null): ?>
    <div class="alert alert-success" id="system-health-token">
        <p><?= Yii::t('SystemHealthModule.base', 'The new address for your monitor. Copy it now: the token is not shown again, only replaced.') ?></p>
        <code><?= Html::encode(Url::to(['/system-health/status', 'token' => $token], true)) ?></code>
        <p class="mt-2 mb-1"><?= Yii::t('SystemHealthModule.base', 'Or, if your monitor can send a header, which keeps the token out of the logs of the web server:') ?></p>
        <code><?= Html::encode(Url::to(['/system-health/status'], true)) ?></code><br>
        <code><?= Html::encode(StatusToken::HEADER . ': ' . $token) ?></code>
    </div>
<?php elseif (StatusToken::exists()): ?>
    <p class="text-body-secondary"><?= Yii::t('SystemHealthModule.base', 'A token exists. It cannot be shown again: generate a new one if it was lost (the old one stops working).') ?></p>
<?php else: ?>
    <p class="text-body-secondary"><?= Yii::t('SystemHealthModule.base', 'No token yet: generate one to use the endpoint.') ?></p>
<?php endif; ?>
<?= Html::beginForm(['token'], 'post') ?>
<?= Html::submitButton(StatusToken::exists()
    ? Yii::t('SystemHealthModule.base', 'Generate a new token')
    : Yii::t('SystemHealthModule.base', 'Generate the token'), [
    'class' => 'btn btn-light btn-sm',
    'id' => 'system-health-generate-token',
    'data-confirm' => StatusToken::exists() ? Yii::t('SystemHealthModule.base', 'The current token stops working at once. Continue?') : null,
]) ?>
<?= Html::endForm() ?>

<h4 class="mt-4"><?= Yii::t('SystemHealthModule.base', 'Status') ?></h4>
<table class="table table-sm" id="system-health-status" style="max-width: 48em;">
    <tbody>
    <tr>
        <th scope="row"><?= Yii::t('SystemHealthModule.base', 'Last round of measurements') ?></th>
        <td><?= $time($settings->getUncached('lastSampleAt')) ?></td>
    </tr>
    <tr>
        <th scope="row"><?= Yii::t('SystemHealthModule.base', 'Last daily round') ?></th>
        <td><?= $time($settings->getUncached('lastPurgeAt')) ?></td>
    </tr>
    <tr>
        <th scope="row"><?= Yii::t('SystemHealthModule.base', 'Interval of the measurements') ?></th>
        <td><?= Yii::t('SystemHealthModule.base', '{minutes} minutes', ['minutes' => $module->sampleIntervalMinutes]) ?></td>
    </tr>
    </tbody>
</table>
<p class="text-body-secondary">
    <?= Yii::t('SystemHealthModule.base', 'Disabling the module deletes its measurements and the state of its checks, like every HumHub module.') ?>
</p>
