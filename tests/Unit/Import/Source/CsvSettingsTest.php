<?php

declare(strict_types=1);

namespace Tests\Unit\Import\Source;

use AA\Import\Source\CsvSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Each test in its own process: util.php loads include/locsess.php, whose getDB() collides with
 * the stub tests/Unit/IO/DB loads when that directory runs first.
 */
#[RunTestsInSeparateProcesses]
final class CsvSettingsTest extends TestCase
{
    protected function setUp(): void
    {
        // what include/config.php gives; not in setUpBeforeClass(), which runs in the parent process too
        foreach ([
            'AA_INSTAL_URL'   => 'http://localhost/aa/',
            'AA_INSTAL_PATH'  => '/aa/',
            'IMG_UPLOAD_PATH' => sys_get_temp_dir() . '/',
            'AA_BASE_PATH'    => dirname(__DIR__, 4) . '/',
            'PERM_LIB'        => 'sql',
            'DB_HOST'         => 'localhost',
            'DB_NAME'         => 'aa_test',
            'DB_USER'         => 'aa',
            'DB_PASSWORD'     => '',
        ] as $name => $value) {
            if (!defined($name)) {
                define($name, $value);
            }
        }
        // the warnings are locsess.php missing the web request and config of a real install
        set_error_handler(static fn() => true, E_WARNING | E_DEPRECATED);
        try {
            require_once dirname(__DIR__, 4) . '/include/util.php';
        } finally {
            restore_error_handler();
        }
    }

    private static function valid(string $delimiter): bool
    {
        return CsvSettings::delimiter()->getValidator()->validate($delimiter);
    }

    public function test_delimiter_acceptsOnePrintableCharacterOrTab(): void
    {
        foreach ([',', ';', '|', '~', '#', '!', '\t'] as $delimiter) {
            self::assertTrue(self::valid($delimiter), $delimiter);
        }
    }

    /** the quote encloses the values and the backslash escapes in them; fgetcsv() takes one byte only */
    #[DataProvider('refused')]
    public function test_delimiter_refusesQuoteAndBackslash(string $delimiter): void
    {
        self::assertFalse(self::valid($delimiter));
    }

    /** @return iterable<string, array{string}> */
    public static function refused(): iterable
    {
        yield 'the quote'         => ['"'];
        yield 'the backslash'     => ['\\'];
        yield 'two characters'    => [';;'];
        yield 'not one byte'      => ['§'];
        yield 'a space before it' => [' ;'];
        yield 'a newline after'   => [";\n"];
    }

    /** a blank setting reads as the comma, and the form shows it so */
    public function test_delimiter_defaultIsComma(): void
    {
        self::assertSame(',', CsvSettings::delimiter()->getDefault()?->getValue());
    }
}
