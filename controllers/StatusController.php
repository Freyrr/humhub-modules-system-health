<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\systemHealth\controllers;

use humhub\components\access\ControllerAccess;
use humhub\components\Controller;
use humhub\modules\systemHealth\services\Status;
use humhub\modules\systemHealth\services\StatusToken;
use Throwable;
use Yii;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * The status endpoint for an external monitor:
 * GET /system-health/status?token=…, or the token in the header
 * X-System-Health-Token, which the logs of the web server do not keep.
 *
 * Answers 200 when no check is in error and the module is running, 503
 * otherwise — the two codes every uptime monitor understands. The body
 * lists the id and the status of each check, never the messages or the
 * details: a leaked token tells that something is wrong, not what.
 *
 * Open without a session (the monitor does not sign in) and even when
 * the guest access of HumHub is off: ControllerAccess instead of the
 * StrictAccess of the core, as the sign-in pages do. The token is the
 * only gate; disabled, the endpoint does not exist (404).
 *
 * This is a page of the module called by the monitor, not a hook in the
 * requests of the users: the cost on the community stays zero.
 */
class StatusController extends Controller
{
    /**
     * @inheritdoc
     */
    public $access = ControllerAccess::class;

    /**
     * @inheritdoc
     */
    protected function getAccessRules()
    {
        return [];
    }

    public function actionIndex($token = null)
    {
        if (!StatusToken::isEnabled()) {
            throw new NotFoundHttpException();
        }
        $token ??= Yii::$app->request->headers->get(StatusToken::HEADER);
        if (!StatusToken::verify(is_string($token) ? $token : null)) {
            throw new ForbiddenHttpException('Invalid token.');
        }

        $response = Yii::$app->response;
        $response->format = Response::FORMAT_JSON;
        $response->headers->set('Cache-Control', 'no-store');

        try {
            $summary = Status::summary();
        } catch (Throwable $e) {
            Yii::error($e, 'system-health');
            $response->statusCode = 503;
            return ['status' => 'error', 'error' => 'The state cannot be read.'];
        }

        $response->statusCode = $summary['down'] ? 503 : 200;

        return [
            'status' => Status::word($summary['status']),
            'stale' => $summary['stale'],
            'checks' => array_map([Status::class, 'word'], $summary['checks']),
            'time' => date(DATE_ATOM),
        ];
    }
}
