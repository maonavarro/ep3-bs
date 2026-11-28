<?php

namespace Base\Crypt;

/**
 * Password hashing based on PHP's native password API (bcrypt).
 *
 * Hashes created by the former Zend\Crypt\Password\Bcrypt (cost 6) remain valid,
 * since they use the same bcrypt format. They are transparently upgraded to the
 * current cost on the next successful login (see needsRehash()).
 */
class Password
{

    /**
     * Bcrypt cost factor. Each increment doubles the hashing time.
     * 12 takes roughly 200-300 ms on typical hosting hardware.
     */
    const COST = 12;

    public static function hash($password)
    {
        return password_hash((string) $password, PASSWORD_BCRYPT, ['cost' => self::COST]);
    }

    public static function verify($password, $hash)
    {
        if (! (is_string($hash) && strlen($hash) > 0)) {
            return false;
        }

        return password_verify((string) $password, $hash);
    }

    public static function needsRehash($hash)
    {
        return password_needs_rehash($hash, PASSWORD_BCRYPT, ['cost' => self::COST]);
    }

}
