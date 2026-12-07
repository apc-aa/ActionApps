<?php

declare(strict_types=1);

namespace Tests\Unit\Import\Source;

use AA\Import\Context;
use AA\Import\Definition;
use AA\Import\Registry;
use AA\Import\Source\CsvfileSource;
use AA\Import\Source\CsvSettings;
use AA\Import\Stream;
use AA\Import\Uploadable;
use AA\IO\Grabber\CSV;
use AA\IO\SourceFailure;
use AA\IO\SourceRefused;
use AA\Later\BatchBudget;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Each test in its own process: the CSV grabber loads include/locsess.php, whose getDB() collides
 * with the stub tests/Unit/IO/DB loads when that directory runs first.
 */
#[RunTestsInSeparateProcesses]
final class CsvfileSourceTest extends TestCase
{
    private const CSV = "Name,Code,Note\nPraha,CZ010,a\nBrno,CZ064,b\n";

    /** the columns a mapping copies */
    private const COPIED = ['Name', 'Code'];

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

    /** @param array<string, string> $settings */
    private static function source(array $settings = []): CsvfileSource
    {
        return CsvfileSource::fromSettings($settings);
    }

    private static function context(?string $upload): Context
    {
        return Context::forSource(self::source(), [], new BatchBudget(microtime(true) + 30), upload: ($upload === null) ? null : static fn(): string => $upload);
    }

    private static function stream(CsvfileSource $source): Stream
    {
        $streams = [...$source->streams()];
        self::assertCount(1, $streams);
        return $streams[0];
    }

    /** @return list<array<string, ?string>> the rows the job of $source reads from $upload */
    private static function rows(CsvfileSource $source, string $upload, ?Context $ctx = null): array
    {
        $jobs = [...$source->jobs(self::stream($source), $ctx ?? self::context($upload), null)];
        self::assertCount(1, $jobs);
        self::assertInstanceOf(CSV::class, $jobs[0]->grabber);
        $jobs[0]->grabber->prepare();
        $rows = [];
        while ($item = $jobs[0]->grabber->getItem()) {
            $row = [];
            foreach ($item->getContent() as $column => $values) {
                $row[(string) $column] = $item->getValue((string) $column);
            }
            $rows[] = $row;
        }
        return $rows;
    }

    private static function assertRefused(callable $call, string $reason = 'SETTINGS'): void
    {
        try {
            $call();
            self::fail('SourceRefused expected');
        } catch (SourceRefused $e) {
            self::assertSame($reason, $e->reason);
        }
    }

    public function test_toUtf8_validUtf8_isKept(): void
    {
        self::assertSame(["Název,Kód\nPlzeň,CZ032\n", false], CsvSettings::toUtf8("Název,Kód\nPlzeň,CZ032\n", 'windows-1250'));
        self::assertSame(['', false], CsvSettings::toUtf8('', 'windows-1250'));
    }

    public function test_toUtf8_cp1250_isConverted(): void
    {
        self::assertSame(["Název,Kód\nPlzeň,Žďár\n", true], CsvSettings::toUtf8("N\xE1zev,K\xF3d\nPlze\xF2,\x8E\xEF\xE1r\n", 'windows-1250'));
        self::assertSame(['Šárka', true], CsvSettings::toUtf8("\xA9\xE1rka", 'iso-8859-2'));
        self::assertSame(['Café €', true], CsvSettings::toUtf8("Caf\xE9 \x80", 'windows-1252'));
    }

    /** a byte the encoding has no character for must not leave the text invalid */
    public function test_toUtf8_undefinedByte_staysValidUtf8(): void
    {
        [$text, $converted] = CsvSettings::toUtf8("a\x81b\x98", 'windows-1250');

        self::assertTrue($converted);
        self::assertTrue(mb_check_encoding($text, 'UTF-8'));
        self::assertSame('ab', str_replace("\u{FFFD}", '', $text));
    }

    /** Excel's "CSV UTF-8" starts with a BOM: the grabber cuts it off the first column name */
    public function test_toUtf8_bomStaysForTheGrabber(): void
    {
        self::assertSame(["\xEF\xBB\xBFName,Code\n", false], CsvSettings::toUtf8("\xEF\xBB\xBFName,Code\n", 'windows-1250'));
        self::assertSame([['Name' => 'Praha', 'Code' => 'CZ010']], self::rows(self::source(), "\xEF\xBB\xBFName,Code\nPraha,CZ010\n"));
    }

    public function test_jobs_readsTheUploadedText(): void
    {
        $source = self::source(['delimiter' => ';']);

        self::assertSame([['Name' => 'Praha', 'Code' => 'CZ010'], ['Name' => 'Brno', 'Code' => 'CZ064']], self::rows($source, "Name;Code\nPraha;CZ010\nBrno;CZ064\n"));
    }

    public function test_jobs_cp1250File_remarksTheEncoding(): void
    {
        $upload = "N\xE1zev,K\xF3d\nPlze\xF2,CZ032\n";
        $ctx    = self::context($upload);

        self::assertSame([['Název' => 'Plzeň', 'Kód' => 'CZ032']], self::rows(self::source(), $upload, $ctx));
        self::assertSame(['ENCODING'], array_column($ctx->remarks(), 'code'));
        self::assertSame('windows-1250', $ctx->remarks()[0]['text'], 'the encoding only - the page says the rest in the language of the user');
    }

    public function test_jobs_utf8File_noRemark(): void
    {
        $ctx = self::context(self::CSV);

        self::rows(self::source(), self::CSV, $ctx);

        self::assertSame([], $ctx->remarks());
    }

    public function test_jobs_otherEncodingAndEnclosure(): void
    {
        $source = self::source(['encoding' => 'iso-8859-2', 'enclosure' => "'"]);

        self::assertSame([['Name' => 'Šárka, Ostrava', 'Code' => 'x']], self::rows($source, "Name,Code\n'\xA9\xE1rka, Ostrava',x\n"));
    }

    public function test_jobs_runWithoutAFile_isRefused(): void
    {
        $source = self::source();

        self::assertRefused(fn() => [...$source->jobs(self::stream($source), self::context(null), null)], 'NO_UPLOAD');
    }

    /** an empty text would make the grabber fetch a URL */
    public function test_jobs_emptyFile_isRefused(): void
    {
        $source = self::source();

        self::assertRefused(fn() => [...$source->jobs(self::stream($source), self::context(''), null)], 'SOURCE');
    }

    public function test_checkColumns_okWhenCopiedColumnsPresent(): void
    {
        self::assertTrue(self::source()->checkColumns(self::context(self::CSV), self::COPIED)->ok);
        self::assertTrue(self::source()->check(self::context(self::CSV))->ok);
    }

    public function test_checkColumns_readsTheConvertedHeader(): void
    {
        self::assertTrue(self::source()->checkColumns(self::context("N\xE1zev,K\xF3d\nPlze\xF2,CZ032\n"), ['Název', 'Kód'])->ok);
    }

    public function test_checkColumns_missingColumn_isColumns(): void
    {
        $check = self::source()->checkColumns(self::context("Name,Kod\nPraha,CZ010\n"), self::COPIED);

        self::assertFalse($check->ok);
        self::assertSame('COLUMNS', $check->code);
        self::assertStringContainsString('Code', $check->message);
    }

    /** a file of another delimiter reads as one column: the whole first row */
    public function test_checkColumns_wrongDelimiter_isColumns(): void
    {
        $check = self::source(['delimiter' => ';'])->checkColumns(self::context(self::CSV), self::COPIED);

        self::assertSame('COLUMNS', $check->code);
        self::assertStringContainsString('Name, Code', $check->message);
    }

    public function test_checkColumns_emptyFile_isColumns(): void
    {
        self::assertSame('COLUMNS', self::source()->check(self::context(''))->code);
        self::assertSame('COLUMNS', self::source()->checkColumns(self::context("\n\n"), self::COPIED)->code);
    }

    /** a page saved as .csv is no file of rows, wherever it comes from */
    public function test_checkColumns_webPage_isRefused(): void
    {
        try {
            self::source()->check(self::context("<!DOCTYPE html>\n<html><body>Export</body></html>\n"));
            self::fail('SourceRefused expected');
        } catch (SourceRefused $e) {
            self::assertSame(['SOURCE', SourceFailure::WEB_PAGE], [$e->reason, $e->detail]);
        }
    }

    public function test_noCaption_namesColumnsField1ToN(): void
    {
        $source = self::source(['caption' => '0']);

        self::assertSame([['field1' => 'Praha', 'field2' => 'CZ010'], ['field1' => 'Brno', 'field2' => 'CZ064']], self::rows($source, "Praha,CZ010\nBrno,CZ064\n"));
        self::assertTrue($source->checkColumns(self::context("Praha,CZ010\n"), ['field1', 'field2'])->ok);
        self::assertSame('COLUMNS', $source->checkColumns(self::context("Praha,CZ010\n"), ['field3'])->code);
    }

    /** what the check of the columns says: the missing ones, or that there is no first row */
    public function test_checkColumns_messages(): void
    {
        $source = self::source([]);

        $missing = $source->checkColumns(self::context("a,b\n1,2\n"), ['a', 'c', 'd']);
        self::assertSame([false, 'COLUMNS', 'Columns missing in the first row: c, d'], [$missing->ok, $missing->code, $missing->message]);
        $none = self::source(['caption' => '0'])->checkColumns(self::context(''), ['field1']);
        self::assertSame([false, 'COLUMNS', 'The file has no first row with the names of the columns'], [$none->ok, $none->code, $none->message]);
    }

    /** blank settings read as their defaults: the comma, the double quote, a caption, windows-1250 */
    public function test_fromSettings_blank_isTheDefault(): void
    {
        $source = self::source(['delimiter' => '', 'enclosure' => '', 'caption' => '', 'encoding' => '']);

        self::assertSame([['Název' => 'a, b', 'Kód' => 'c']], self::rows($source, "N\xE1zev,K\xF3d\n\"a, b\",c\n"));
        $properties = CsvfileSource::getClassProperties();
        self::assertSame([',', '"', '1', 'windows-1250'], array_map(static fn(string $id): mixed => $properties[$id]->getDefault()?->getValue(), ['delimiter', 'enclosure', 'caption', 'encoding']));
    }

    public function test_fromSettings_badEnclosure_isSettings(): void
    {
        self::assertRefused(fn() => self::source(['enclosure' => '|']));
        self::assertRefused(fn() => self::source(['caption' => '2']));
        self::assertRefused(fn() => self::source(['encoding' => 'utf-16']));
        self::assertRefused(fn() => self::source(['delimiter' => '"']));
    }

    /** the delimiter cannot also enclose the values */
    public function test_fromSettings_delimiterSameAsEnclosure_isSettings(): void
    {
        self::assertRefused(fn() => self::source(['delimiter' => "'", 'enclosure' => "'"]));
        self::assertInstanceOf(CsvfileSource::class, self::source(['delimiter' => "'"]));
    }

    public function test_isUploadable_notRestricted_withoutKeys(): void
    {
        $source = self::source();

        self::assertInstanceOf(Uploadable::class, $source);
        self::assertFalse(CsvfileSource::restricted());
        self::assertSame([], CsvfileSource::credentials());
        self::assertSame('.csv,.txt,text/csv,text/plain', CsvfileSource::accept());
        self::assertSame(5 * 1024 * 1024, $source->maxBytes());
    }

    /** which column fills which field is set on the page, not by the source */
    public function test_defaultMapping_isEmpty(): void
    {
        $mapping = self::source()->defaultMapping();

        self::assertSame([], $mapping->rows);
        self::assertSame([], $mapping->keyFields);
    }

    /** an editor, not only a superadmin, may choose it */
    public function test_registry_offersItToEveryone(): void
    {
        self::assertSame(CsvfileSource::class, Registry::sources()['core:csvfile'] ?? null);
        self::assertSame(CsvfileSource::class, Definition::sourcesFor('not-a-superadmin')['core:csvfile'] ?? null);
    }
}
