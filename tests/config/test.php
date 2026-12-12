<?php

/**
 * @license AGPL-3.0-or-later
 *
 */

return [
    // The module is enabled once by tests/bin/run-humhub-tests.sh. Listing
    // it here would enable it again before every test, attaching its event
    // handlers twice: every audited action would be recorded twice.
    'modules' => [],
    'fixtures' => [
        'default',
    ],
];
