<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\systemHealth\models;

use humhub\modules\systemHealth\Module;
use humhub\modules\systemHealth\services\Alerts;
use humhub\modules\systemHealth\services\StatusToken;
use Yii;
use yii\base\Model;
use yii\validators\EmailValidator;

/**
 * The settings of the module page.
 *
 * The less common knobs (intervals, stuck time, repeat of the alerts) are
 * properties of the module, set in the configuration file of HumHub: they
 * are for whoever runs the server, not for the settings page.
 */
class ConfigureForm extends Model
{
    public $sampleRetentionDays;
    public $alertsEnabled;
    public $alertExtraRecipients;
    public $queueDepthWarning;
    public $queueDepthError;
    public $errorsPerDayWarning;
    public $errorsPerDayError;
    public $statusEndpointEnabled;

    private Module $module;

    public function __construct(Module $module, $config = [])
    {
        $this->module = $module;
        parent::__construct($config);
    }

    public function init()
    {
        parent::init();
        $settings = $this->module->settings;
        $this->sampleRetentionDays = (int)$settings->get('sampleRetentionDays', Module::DEFAULT_SAMPLE_RETENTION_DAYS);
        $this->alertsEnabled = (int)$settings->get('alertsEnabled', 1);
        $this->alertExtraRecipients = implode("\n", Alerts::extraAddresses());
        $this->queueDepthWarning = (int)$settings->get('queueDepthWarning', Module::DEFAULT_QUEUE_DEPTH_WARNING);
        $this->queueDepthError = (int)$settings->get('queueDepthError', Module::DEFAULT_QUEUE_DEPTH_ERROR);
        $this->errorsPerDayWarning = (int)$settings->get('errorsPerDayWarning', Module::DEFAULT_ERRORS_PER_DAY_WARNING);
        $this->errorsPerDayError = (int)$settings->get('errorsPerDayError', Module::DEFAULT_ERRORS_PER_DAY_ERROR);
        $this->statusEndpointEnabled = (int)$settings->get(StatusToken::SETTING_ENABLED, 0);
    }

    public function rules()
    {
        return [
            [['sampleRetentionDays', 'queueDepthWarning', 'queueDepthError', 'errorsPerDayWarning', 'errorsPerDayError'], 'required'],
            ['sampleRetentionDays', 'integer', 'min' => Module::MIN_SAMPLE_RETENTION_DAYS, 'max' => Module::MAX_SAMPLE_RETENTION_DAYS],
            [['queueDepthWarning', 'queueDepthError', 'errorsPerDayWarning', 'errorsPerDayError'], 'integer', 'min' => 1, 'max' => 10000000],
            ['queueDepthError', 'compare', 'compareAttribute' => 'queueDepthWarning', 'operator' => '>=', 'type' => 'number'],
            ['errorsPerDayError', 'compare', 'compareAttribute' => 'errorsPerDayWarning', 'operator' => '>=', 'type' => 'number'],
            [['alertsEnabled', 'statusEndpointEnabled'], 'boolean'],
            ['alertExtraRecipients', 'string', 'max' => 2000],
            ['alertExtraRecipients', 'validateAddresses'],
        ];
    }

    /** Every address must be one: a typo here is an alert nobody reads. */
    public function validateAddresses(string $attribute): void
    {
        $addresses = Alerts::splitAddresses((string)$this->$attribute);
        if (count($addresses) > Alerts::MAX_EXTRA_RECIPIENTS) {
            $this->addError($attribute, Yii::t('SystemHealthModule.base', 'At most {count} addresses.', ['count' => Alerts::MAX_EXTRA_RECIPIENTS]));
        }
        $validator = new EmailValidator();
        foreach ($addresses as $address) {
            if (!$validator->validate($address)) {
                $this->addError($attribute, Yii::t('SystemHealthModule.base', '"{address}" is not a mail address.', ['address' => $address]));
            }
        }
    }

    public function attributeLabels()
    {
        return [
            'sampleRetentionDays' => Yii::t('SystemHealthModule.base', 'Keep the measurements for'),
            'alertsEnabled' => Yii::t('SystemHealthModule.base', 'Send the alerts to the administrators'),
            'alertExtraRecipients' => Yii::t('SystemHealthModule.base', 'Additional mail addresses for the alerts'),
            'queueDepthWarning' => Yii::t('SystemHealthModule.base', 'Waiting jobs: warning from'),
            'queueDepthError' => Yii::t('SystemHealthModule.base', 'Waiting jobs: error from'),
            'errorsPerDayWarning' => Yii::t('SystemHealthModule.base', 'Errors per day: warning from'),
            'errorsPerDayError' => Yii::t('SystemHealthModule.base', 'Errors per day: error from'),
            'statusEndpointEnabled' => Yii::t('SystemHealthModule.base', 'Enable the status endpoint for an external monitor'),
        ];
    }

    public function attributeHints()
    {
        return [
            'sampleRetentionDays' => Yii::t('SystemHealthModule.base', 'Operational memory, not history: 90 days are enough to see the trends.'),
            'alertsEnabled' => Yii::t('SystemHealthModule.base', 'A mail sent immediately and a notification, once when a check fails, once when it recovers, and a reminder every {hours} hours while it keeps failing. Silenced, the page and the endpoint keep working.', [
                'hours' => $this->module->alertRepeatHours,
            ]),
            'alertExtraRecipients' => Yii::t('SystemHealthModule.base', 'One per line, besides the administrators: they receive the mail only, in the language of the instance.'),
            'queueDepthWarning' => Yii::t('SystemHealthModule.base', 'The right number depends on the size of the community: look at the chart of the queue for a few days first.'),
            'statusEndpointEnabled' => Yii::t('SystemHealthModule.base', 'Generate the token below, then give the address to your uptime monitor: it answers 200 when everything is fine and 503 when a check is in error or the module has stopped running.'),
        ];
    }

    public function save(): bool
    {
        if (!$this->validate()) {
            return false;
        }
        $settings = $this->module->settings;
        $settings->set('sampleRetentionDays', (int)$this->sampleRetentionDays);
        $settings->set('alertsEnabled', $this->alertsEnabled ? 1 : 0);
        $settings->set(Alerts::SETTING_EXTRA, implode("\n", Alerts::splitAddresses((string)$this->alertExtraRecipients)));
        $settings->set('queueDepthWarning', (int)$this->queueDepthWarning);
        $settings->set('queueDepthError', (int)$this->queueDepthError);
        $settings->set('errorsPerDayWarning', (int)$this->errorsPerDayWarning);
        $settings->set('errorsPerDayError', (int)$this->errorsPerDayError);
        $settings->set(StatusToken::SETTING_ENABLED, $this->statusEndpointEnabled ? 1 : 0);

        return true;
    }
}
