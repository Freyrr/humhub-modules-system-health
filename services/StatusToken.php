<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\systemHealth\services;

use humhub\modules\systemHealth\Module;
use Yii;

/**
 * The token of the status endpoint.
 *
 * Stored as a SHA-256 hash (setting statusTokenHash): reading the
 * settings table, or a backup of it, does not hand out the endpoint. The
 * token itself is shown once, when it is generated; a lost token is
 * replaced, never recovered.
 */
class StatusToken
{
    public const SETTING_HASH = 'statusTokenHash';
    public const SETTING_ENABLED = 'statusEndpointEnabled';

    /** The request header that may carry the token instead of the address. */
    public const HEADER = 'X-System-Health-Token';

    /**
     * Generates a new token, stores its hash and returns it — the only
     * moment it exists in clear.
     */
    public static function generate(): string
    {
        $token = bin2hex(random_bytes(24));
        self::module()->settings->set(self::SETTING_HASH, hash('sha256', $token));
        return $token;
    }

    public static function exists(): bool
    {
        return (string)self::module()->settings->get(self::SETTING_HASH, '') !== '';
    }

    public static function isEnabled(): bool
    {
        return (int)self::module()->settings->get(self::SETTING_ENABLED, 0) === 1 && self::exists();
    }

    /**
     * Compares in constant time: the endpoint is public, its answer must
     * not leak how much of a guessed token was right.
     */
    public static function verify(?string $token): bool
    {
        $hash = (string)self::module()->settings->get(self::SETTING_HASH, '');
        if ($hash === '' || $token === null || $token === '') {
            return false;
        }
        return hash_equals($hash, hash('sha256', $token));
    }

    private static function module(): Module
    {
        /** @var Module $module */
        $module = Yii::$app->getModule('system-health');
        return $module;
    }
}
