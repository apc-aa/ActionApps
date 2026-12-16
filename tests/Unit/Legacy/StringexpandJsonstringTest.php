<?php

declare(strict_types=1);

/**
 * {jsonstring:<text>} gives the text as a JSON string, to be written into <script> or a JS attribute.
 * A "<" and ">" come as \u003C and \u003E, so a "</script>" in the text cannot end the script block;
 * a JSON reader gets the same text.
 */

namespace Tests\Unit\Legacy;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunClassInSeparateProcess;
use PHPUnit\Framework\TestCase;

#[RunClassInSeparateProcess]
final class StringexpandJsonstringTest extends TestCase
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

    /** @return array<string, array{string, string}> */
    public static function texts(): array
    {
        return [
            'plain'             => ['Hello', '"Hello"'],
            'accents and slash' => ['Příliš/žluťoučký', '"Příliš/žluťoučký"'],
            'quotes'            => ["a\"b'c", '"a\"b\'c"'],
            'line break'        => ["a\nb", '"a\nb"'],
        ];
    }

    #[DataProvider('texts')]
    public function test_expand_givesAJsonString(string $text, string $json): void
    {
        self::assertSame($json, self::expand($text));
    }

    public function test_expand_endOfScript_staysInsideTheString(): void
    {
        $text = '</script><script>alert(1)</script>';
        $json = self::expand($text);
        self::assertStringNotContainsString('<', $json);
        self::assertStringNotContainsString('>', $json);
        self::assertSame($text, json_decode($json));
    }

    private static function expand(string $text): string
    {
        return (new \AA_Stringexpand_Jsonstring([]))->expand($text);
    }
}
