<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\admin\permissions\ManageModules;
use humhub\modules\systemHealth\controllers\AdminController;
use humhub\modules\systemHealth\Module;

/* @var $this View */
/* @var $tab string */
/* @var $module Module */

$this->pageTitle = Yii::t('SystemHealthModule.base', 'System Health');

$tabs = ['index' => Yii::t('SystemHealthModule.base', 'Checks')];
if (Yii::$app->user->can(ManageModules::class)) {
    $tabs[AdminController::TAB_SETTINGS] = Yii::t('SystemHealthModule.base', 'Settings');
}
?>
<div class="panel panel-default system-health">
    <div class="panel-heading">
        <?= Yii::t('SystemHealthModule.base', '<strong>System</strong> Health') ?>
    </div>
    <div class="panel-body">
        <p class="text-body-secondary">
            <?= Yii::t('SystemHealthModule.base', 'The operations of this instance: cron, queue, errors, storage, version. The cron of HumHub measures them every {minutes} minutes; the state of the cron itself is read live at every opening of this page.', [
                'minutes' => $module->sampleIntervalMinutes,
            ]) ?>
        </p>

        <ul class="nav nav-tabs mb-3">
            <?php foreach ($tabs as $one => $label): ?>
                <li class="nav-item">
                    <?= Html::a(Html::encode($label), [$one], [
                        'class' => 'nav-link' . ($one === $tab ? ' active' : ''),
                        'aria-current' => $one === $tab ? 'page' : null,
                        'id' => 'system-health-tab-' . $one,
                    ]) ?>
                </li>
            <?php endforeach; ?>
        </ul>

        <?php if ($tab === AdminController::TAB_SETTINGS): ?>
            <?= $this->render('_settings', ['model' => $model, 'token' => $token ?? null, 'module' => $module]) ?>
        <?php else: ?>
            <?= $this->render('_checks', [
                'checks' => $checks,
                'charts' => $charts,
                'breakdowns' => $breakdowns,
                'pending' => $pending,
                'noRecipients' => $noRecipients,
                'alertsEnabled' => (int)$module->settings->get('alertsEnabled', 1) === 1,
                'range' => $range,
                'now' => $now,
                'error' => $error,
            ]) ?>
        <?php endif; ?>
    </div>
</div>
