<?php

/**
 * @license AGPL-3.0-or-later
 */

/*
 * Bootstrap of the HumHub test suites (unit, functional). It loads the
 * default test bootstrap of the HumHub core.
 *
 * The HumHub installation is found through the HUMHUB_PATH environment
 * variable, then the "humhub_root" entry of tests/config/test.php, and
 * otherwise the module is expected in protected/modules/system-health.
 * tests/bin/run-humhub-tests.sh prepares such an installation in Docker.
 */

$testRoot = dirname(__DIR__);

// The classes of the module must load before Yii starts: the module
// autoloader of HumHub is registered with the application, at runtime,
// but the data providers of the tests already run while Codeception
// loads the suite.
spl_autoload_register(static function (string $class) use (&$testRoot): void {
    $prefix = 'humhub\\modules\\systemHealth\\';
    if (str_starts_with($class, $prefix)) {
        $path = dirname($testRoot) . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($path)) {
            require_once $path;
        }
    }
});

\Codeception\Configuration::append(['test_root' => $testRoot]);
codecept_debug('Module root: ' . $testRoot);

$humhubPath = getenv('HUMHUB_PATH');
if ($humhubPath === false) {
    $moduleConfig = require $testRoot . '/config/test.php';
    $humhubPath = $moduleConfig['humhub_root'] ?? dirname(__DIR__, 5);
}

\Codeception\Configuration::append(['humhub_root' => $humhubPath]);
codecept_debug('HumHub Root: ' . $humhubPath);

// Load the test configuration (/config/test.php or /config/env/<environment>/test.php)
$globalConfig = require $humhubPath . '/protected/humhub/tests/codeception/_loadConfig.php';

// Load the default test bootstrap (initializes Yii)
require $globalConfig['humhub_root'] . '/protected/humhub/tests/codeception/_bootstrap.php';
