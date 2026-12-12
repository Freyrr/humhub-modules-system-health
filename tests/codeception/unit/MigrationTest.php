<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace systemHealth\unit;

use systemHealth\SystemHealthTestCase;
use Yii;

/**
 * The tables of the module take the collation of the "user" table of the
 * core, not the default of the database: joins and comparisons with the
 * core never raise "Illegal mix of collations". tests/bin/run-humhub-tests.sh
 * gives the database another default collation before the module is
 * enabled, so that this test means something.
 */
class MigrationTest extends SystemHealthTestCase
{
    public function testTablesHaveTheCollationOfTheCore(): void
    {
        $collation = static fn(string $table): string => (string)Yii::$app->db->createCommand(
            'SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table',
            [':table' => Yii::$app->db->schema->getRawTableName($table)],
        )->queryScalar();

        $expected = $collation('{{%user}}');
        $this->assertNotSame('', $expected);
        $this->assertSame($expected, $collation('{{%system_health_sample}}'));
        $this->assertSame($expected, $collation('{{%system_health_check}}'));
    }
}
