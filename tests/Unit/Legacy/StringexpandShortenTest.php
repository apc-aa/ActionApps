<?php

declare(strict_types=1);

/**
 * {shorten:<text>:<length>[:<mode>[:<add>]]} - at most <length> characters of the text, <add> after a
 * text it cut. It cuts in characters of the page charset (aa_substr()), so it must also count in them:
 * a text with accents that fits had <add> appended although nothing was cut, or lost its last word.
 */

namespace Tests\Unit\Legacy;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunClassInSeparateProcess;
use PHPUnit\Framework\TestCase;

#[RunClassInSeparateProcess]
final class StringexpandShortenTest extends TestCase
{
    private const CZECH = 'Žluťoučký kůň úpěl ďábelské ódy';   // 31 characters, 42 bytes

    private string $encoding;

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

    protected function setUp(): void
    {
        $this->encoding = mb_internal_encoding();
        mb_internal_encoding('UTF-8');   // AA::setEncoding() of a UTF-8 page
    }

    protected function tearDown(): void
    {
        mb_internal_encoding($this->encoding);
    }

    /** @return array<string, array{string, string, string, string, string}> */
    public static function fitting(): array
    {
        return [
            'accents, at the length'           => [self::CZECH, '31', '', '...', self::CZECH],
            'accents, under the length'        => [self::CZECH, '40', '', '...', self::CZECH],
            'accents, by paragraph'            => [self::CZECH . '. Konec textu je tady, hotovo.', '62', '1', '...', self::CZECH . '. Konec textu je tady, hotovo.'],
            'accents and tags, fits stripped'  => ['<b>Žluťoučký kůň</b> úpěl', '21', '', '...', 'Žluťoučký kůň úpěl'],
        ];
    }

    #[DataProvider('fitting')]
    public function test_expand_textThatFits_isNotCut(string $text, string $length, string $mode, string $add, string $expected): void
    {
        self::assertSame($expected, self::expand($text, $length, $mode, $add));
    }

    /** @return array<string, array{string, string, string, string, string}> */
    public static function unchanged(): array
    {
        return [
            'cut at the length'          => ['Seeds and seedlings swap', '9', '0', '...', 'Seeds and...'],
            'cut with accents'           => [self::CZECH, '30', '0', '...', 'Žluťoučký kůň úpěl ďábelské ód...'],
            'cut at the last space'      => [self::CZECH, '30', '1', '...', 'Žluťoučký kůň úpěl ďábelské...'],
            'tags kept, short in bytes'  => ['<b>Bold</b> text', '20', '', '...', '<b>Bold</b> text'],
            'tags stripped, long text'   => ['<b>Bold</b> text and more', '20', '', '...', 'Bold text and more'],
            'tags stripped, accents'     => ['<p>Krátký text</p>', '18', '', '...', 'Krátký text'],
            'middle, no add'             => ['abcdefghijklmnopqrstuvwxyz0123456789', '20', '3', ' more', 'abcdefghi…0123456789'],
        ];
    }

    #[DataProvider('unchanged')]
    public function test_expand_keepsItsOutput(string $text, string $length, string $mode, string $add, string $expected): void
    {
        self::assertSame($expected, self::expand($text, $length, $mode, $add));
    }

    // a page in a one-byte charset (mb_internal_encoding '8bit'): a byte is a character, nothing changes
    public function test_expand_oneByteCharset_countsBytes(): void
    {
        mb_internal_encoding('8bit');
        $cp1250 = "\x8Elu\x9Dou\xE8k\xFD k\xF9\xF2";   // "Žluťoučký kůň" in windows-1250, 13 bytes
        self::assertSame($cp1250, self::expand($cp1250, '13', '', '...'));
        self::assertSame("\x8Elu\x9Dou\xE8k\xFD k\xF9...", self::expand($cp1250, '12', '0', '...'));
    }

    private static function expand(string $text, string $length, string $mode, string $add): string
    {
        return (new \AA_Stringexpand_Shorten([]))->expand($text, $length, $mode, $add);
    }
}
