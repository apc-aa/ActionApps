<?php

declare(strict_types=1);

namespace AA\Util;

/** Server-side keys for signing and encrypting. AA_ID is no secret (config.php.default
 *  ships one, Centrals store it), so it is never a key by itself. Each use has its own
 *  purpose label: renaming one label invalidates what was made with it and nothing else.
 */
final class Secret
{
    /** a shorter AA_SECRET (the empty example in config.php.default) is ignored */
    public const MIN_LENGTH = 32;

    /** @return string 32 raw bytes */
    public static function key(string $purpose): string
    {
        return hash_hkdf('sha256', self::master(), 32, 'aa:' . $purpose);
    }

    /** AA_SECRET is set and long enough - keys are not derived from the database password */
    public static function isSet(): bool
    {
        return strlen(defined('AA_SECRET') ? (string) constant('AA_SECRET') : '') >= self::MIN_LENGTH;
    }

    /** The key of the AA_SECRET of before its change, which config.php keeps as AA_SECRET_OLD till the
     *  values sealed with it are sealed anew (Seal). Nothing is signed or sealed with it, so a token or a
     *  link of the former secret stays invalid.
     *  @return ?string 32 raw bytes; null - no former secret, or a shorter one than AA_SECRET may be */
    public static function formerKey(string $purpose): ?string
    {
        $former = defined('AA_SECRET_OLD') ? (string) constant('AA_SECRET_OLD') : '';
        return (strlen($former) >= self::MIN_LENGTH) ? hash_hkdf('sha256', $former, 32, 'aa:' . $purpose) : null;
    }

    /** AA_SECRET from config.php; without it a value only the server knows, so an install
     *  keeps working after the update with no config change (State Check warns) */
    private static function master(): string
    {
        if (self::isSet()) {
            return (string) constant('AA_SECRET');
        }
        return hash_hkdf('sha256', constant('DB_PASSWORD') . "\0" . constant('AA_ID') . "\0" . constant('DB_NAME'), 32, 'aa:master');
    }
}
