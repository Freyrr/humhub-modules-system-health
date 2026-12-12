<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\Migration;

/**
 * Drops the tables of the module.
 */
class uninstall extends Migration
{
    public function up()
    {
        $this->safeDropTable('system_health_check');
        $this->safeDropTable('system_health_sample');
    }

    public function down()
    {
        echo "uninstall does not support migration down.\n";
        return false;
    }
}
