<?php

/**
 * @license AGPL-3.0-or-later
 *
 */

return [
    // The module is enabled once by tests/bin/run-humhub-tests.sh. Listing
    // it here would enable it again before every test, attaching its event
    // handlers twice: every audited action would be recorded twice.
    //
    // HumHub 1.20 (the first with PHPUnit 11) changed this: it disables
    // every module that is not listed, and enables a listed one only once.
    'modules' => version_compare(\PHPUnit\Runner\Version::id(), '11', '>=') ? ['system-health'] : [],
    'fixtures' => [
        'default',
    ],
];
