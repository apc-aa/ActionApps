<?php

declare(strict_types=1);

/**
 * {jsonasoc:<key>:<value>:...} gives a JSON object. A "<" and ">" of a value come as \u003C and
 * \u003E, so the object may be written into <script>; every JSON reader ({input}, {include},
 * {datovka} ...) gets the same values.
 */

namespace Tests\Unit\Legacy;

use PHPUnit\Framework\Attributes\RunClassInSeparateProcess;
use PHPUnit\Framework\TestCase;

#[RunClassInSeparateProcess]
final class StringexpandJsonasocTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        // loading locsess.php warns about the missing web request
        set_error_handler(static fn(): bool => true);
        try {
            require_once __DIR__ . '/../fixtures/util_shims.php';
        } finally {
            restore_error_handler();
        }
    }

    public function test_expand_givesAnObject(): void
    {
        self::assertSame('{"name":"Surname","input_help":"just surname, please"}', self::expand('name', 'Surname', ' input_help', 'just surname, please'));
    }

    public function test_expand_keepsTheEscapingOfSlashesAndAccents(): void
    {
        self::assertSame('{"Content-Type":"application\/json","t":"\u017elu\u0165"}', self::expand('Content-Type', 'application/json', 't', 'žluť'));
    }

    public function test_expand_endOfScript_staysInsideTheString(): void
    {
        $value = '</script><script>alert(1)</script>';
        $json  = self::expand('a', $value);
        self::assertStringNotContainsString('<', $json);
        self::assertStringNotContainsString('>', $json);
        self::assertSame(['a' => $value], json_decode($json, true));
    }

    private static function expand(string ...$args): string
    {
        return (new \AA_Stringexpand_Jsonasoc([]))->expand(...$args);
    }
}
