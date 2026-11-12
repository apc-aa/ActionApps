<?php

declare(strict_types=1);

namespace AA\Util;

use AA\Credential\Secret as SecretValue;

/**
 * Encrypts a value AA keeps in its database - a key to an outside service, a password. The sealed
 * text is bound to a purpose and to what it belongs to (an object, its owner): copied to another
 * record or used for another purpose, it does not open.
 *
 * Only with AA_SECRET: the key Secret derives from the database password without it is good for
 * tokens that live a day, not for values kept for years in that very database.
 */
final class Seal
{
    /** the format; another cipher would come as another version */
    public const PREFIX = 'v1:';

    public static function isSealed(string $text): bool
    {
        return str_starts_with($text, self::PREFIX);
    }

    /**
     * @param string $binding what the value belongs to - not stored, open() needs the same
     * @throws \RuntimeException AA_SECRET is not set, or the value could not be sealed
     */
    public static function seal(#[\SensitiveParameter] SecretValue $value, string $purpose, string $binding): string
    {
        if (!Secret::isSet()) {
            throw new \RuntimeException('Nothing is sealed without AA_SECRET in config.php');
        }
        try {
            return self::PREFIX . Crypt::encryptAesGcm($value->reveal(), Secret::key($purpose), $binding);
        } catch (\Throwable) {
            // dropped, not chained: the trace of that exception may hold the value and the key
            throw new \RuntimeException('The value could not be sealed');
        }
    }

    /**
     * @throws \UnexpectedValueException not a sealed text, or it does not open with this purpose and binding
     */
    public static function open(string $sealed, string $purpose, string $binding): SecretValue
    {
        if (!self::isSealed($sealed)) {
            throw new \UnexpectedValueException('The value is not sealed');
        }
        if (!Secret::isSet()) {
            throw new \UnexpectedValueException('A sealed value does not open without AA_SECRET in config.php');
        }
        try {
            $value = Crypt::decryptAesGcm(substr($sealed, strlen(self::PREFIX)), Secret::key($purpose), $binding);
        } catch (\Throwable) {
            $value = false;     // dropped like in seal()
        }
        if (!is_string($value)) {
            throw new \UnexpectedValueException('The sealed value does not open - another AA_SECRET, or it was sealed for another place');
        }
        return new SecretValue($value);
    }
}
