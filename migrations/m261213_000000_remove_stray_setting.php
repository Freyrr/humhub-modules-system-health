<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\Migration;

/**
 * Removes the row "yii system-health/run" left in the settings of HumHub.
 *
 * Until 1.0.1 the command wrote the bookmark of the rounds through the
 * application instead of the module, so it landed under "base" with the
 * value 0. HumHub has no setting with this name. It is the only time the
 * module touches a row outside its own: the row is its own mistake, and
 * nobody else would remove it.
 */
class m261213_000000_remove_stray_setting extends Migration
{
    public function safeUp()
    {
        $this->delete('setting', ['name' => 'lastSampleAt', 'module_id' => 'base', 'value' => '0']);
    }

    public function safeDown()
    {
        // Nothing to restore.
        return true;
    }
}
