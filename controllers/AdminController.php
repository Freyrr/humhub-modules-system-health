<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\systemHealth\controllers;

use humhub\modules\admin\components\Controller;
use humhub\modules\admin\permissions\ManageModules;
use humhub\modules\admin\permissions\SeeAdminInformation;
use humhub\modules\systemHealth\models\ConfigureForm;
use humhub\modules\systemHealth\Module;
use humhub\modules\systemHealth\services\Alerts;
use humhub\modules\systemHealth\services\Series;
use humhub\modules\systemHealth\services\Status;
use humhub\modules\systemHealth\services\StatusToken;
use Throwable;
use Yii;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;

/**
 * The page of the module in the administration.
 *
 * Read by whoever may see Administration → Information (where cron and
 * queue already are): permission SeeAdminInformation of the core. The
 * settings and the token of the endpoint need ManageModules too.
 *
 * Nothing here moves the alert machine: the page reads the stored states
 * and evaluates the cron checks live (services\Status), it never writes a
 * state — opening the page must never send an alert.
 *
 * @property Module $module
 */
class AdminController extends Controller
{
    public const TAB_SETTINGS = 'settings';

    /** Flash key of a token just generated: shown once, never stored. */
    public const FLASH_TOKEN = 'systemHealthToken';

    /**
     * The actions that change the module: they need ManageModules too.
     *
     * Checked in beforeAction() and not with an access rule: HumHub lets a
     * request through when any permission rule matches, so a second rule
     * would not restrict anything.
     */
    private const MANAGE_ACTIONS = ['settings', 'token'];

    /**
     * @inheritdoc
     */
    protected function getAccessRules()
    {
        return [
            ['permission' => SeeAdminInformation::class],
        ];
    }

    /**
     * @inheritdoc
     */
    public function beforeAction($action)
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        if (in_array($action->id, self::MANAGE_ACTIONS, true) && !Yii::$app->user->can(ManageModules::class)) {
            throw new ForbiddenHttpException(Yii::t('SystemHealthModule.base', 'You are not allowed to change the settings of this module.'));
        }

        return true;
    }

    public function actionIndex($range = Series::RANGE_24H)
    {
        $range = in_array($range, Series::RANGES, true) ? $range : Series::RANGE_24H;
        $now = time();
        $checks = [];
        $charts = [];
        $breakdowns = [];
        $pending = [];
        $noRecipients = false;
        $error = null;

        // The tables may be missing or damaged (a migration failed, a
        // partial restore): the page still opens, with the reason, and the
        // live checks of the cron still work.
        try {
            $checks = Status::checks($now);
        } catch (Throwable $e) {
            Yii::error($e, 'system-health');
            $checks = Status::live($now);
            $error = Yii::t('SystemHealthModule.base', 'The states of the checks cannot be read: the tables of the module are missing or damaged. The error was logged.');
        }
        try {
            $charts = Series::charts($range, $now);
            $breakdowns = ['db.size' => Series::breakdown('db.size'), 'storage.uploads' => Series::breakdown('storage.uploads')];
        } catch (Throwable $e) {
            Yii::error($e, 'system-health');
            $error ??= Yii::t('SystemHealthModule.base', 'The measurements cannot be read: the tables of the module are missing or damaged. The error was logged.');
        }
        try {
            $pending = Alerts::pending();
            $noRecipients = !Alerts::hasRecipients();
        } catch (Throwable $e) {
            Yii::error($e, 'system-health');
        }

        return $this->render('index', [
            'tab' => 'index',
            'range' => $range,
            'now' => $now,
            'checks' => $checks,
            'charts' => $charts,
            'breakdowns' => $breakdowns,
            'pending' => $pending,
            'noRecipients' => $noRecipients,
            'error' => $error,
            'module' => $this->module,
        ]);
    }

    public function actionSettings()
    {
        $form = new ConfigureForm($this->module);
        if ($form->load(Yii::$app->request->post()) && $form->save()) {
            $this->view->saved();

            return $this->redirect(['settings']);
        }

        return $this->render('index', [
            'tab' => self::TAB_SETTINGS,
            'model' => $form,
            'token' => Yii::$app->session->getFlash(self::FLASH_TOKEN),
            'module' => $this->module,
        ]);
    }

    /**
     * Generates a new token for the status endpoint. The old one stops
     * working at once. The new one is shown once, on the next page.
     */
    public function actionToken()
    {
        if (!Yii::$app->request->isPost) {
            throw new BadRequestHttpException('POST required.');
        }
        Yii::$app->session->setFlash(self::FLASH_TOKEN, StatusToken::generate());

        return $this->redirect(['settings']);
    }

    /**
     * Sends a test mail to the signed-in administrator, through the same
     * path as the alerts: the honest answer to "does the mail work?".
     *
     * The page is open to users who receive no alert: the mail must not
     * promise them one.
     */
    public function actionTestMail()
    {
        if (!Yii::$app->request->isPost) {
            throw new BadRequestHttpException('POST required.');
        }
        $user = Yii::$app->user->getIdentity();
        try {
            $receives = in_array(mb_strtolower((string)$user->email), array_map(
                static fn(array $recipient): string => mb_strtolower($recipient['email']),
                Alerts::mailRecipients(),
            ), true);
            $mail = Yii::$app->mailer->compose(['html' => '@humhub/views/mail/TextOnly'], [
                'message' => $receives
                    ? Yii::t('SystemHealthModule.base', 'This is a test mail of System Health: the alerts of the module reach you at this address.')
                    : Yii::t('SystemHealthModule.base', 'This is a test mail of System Health: the mail works. You are not among the recipients of the alerts, which are the administrators and the additional addresses in the settings.'),
            ]);
            $mail->setTo($user->email);
            $mail->setSubject(Yii::t('SystemHealthModule.base', 'System Health: test mail'));
            if ($mail->send()) {
                $this->view->success(Yii::t('SystemHealthModule.base', 'Test mail sent to {address}.', ['address' => $user->email]));
            } else {
                $this->view->error(Yii::t('SystemHealthModule.base', 'The test mail could not be sent: check the mail settings of HumHub.'));
            }
        } catch (Throwable $e) {
            Yii::error($e, 'system-health');
            $this->view->error(Yii::t('SystemHealthModule.base', 'The test mail could not be sent: {error}', ['error' => $e->getMessage()]));
        }

        return $this->redirect(['index']);
    }
}
