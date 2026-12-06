<?php

declare(strict_types=1);

namespace Tests\Unit\Import\Source;

use AA\Import\Context;
use AA\Import\Probe;
use AA\Import\Registry;
use AA\Import\Source\CsvurlSource;
use AA\Import\Stream;
use AA\IO\Grabber\CSV;
use AA\IO\SourceFailure;
use AA\IO\SourceRefused;
use AA\IO\SourceUnavailable;
use AA\Later\BatchBudget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Addresses are public IP literals: the guard resolves host names, so a name would hit real DNS.
 * Each test in its own process: the CSV grabber loads include/locsess.php, whose getDB() collides
 * with the stub tests/Unit/IO/DB loads when that directory runs first.
 */
#[RunTestsInSeparateProcesses]
final class CsvurlSourceTest extends TestCase
{
    private const URL = 'https://1.1.1.1/data.csv';

    private const CSV = "Name,Code,Note\nPraha,CZ010,a\nBrno,CZ064,b\n";

    /** the columns a mapping copies */
    private const COPIED = ['Name', 'Code'];

    /** @var list<string> requested URLs */
    private array $requests = [];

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
    private static function source(array $settings = []): CsvurlSource
    {
        return CsvurlSource::fromSettings($settings + ['url' => self::URL]);
    }

    /** @param list<MockResponse> $responses */
    private function context(array $responses, int $maxBytes = Context::DEFAULT_MAX_BYTES): Context
    {
        $mock = new MockHttpClient(function (string $method, string $url) use (&$responses): MockResponse {
            $this->requests[] = "$method $url";
            return array_shift($responses) ?? new MockResponse('', ['http_code' => 500]);
        });
        return new Context([], new BatchBudget(microtime(true) + 30), $maxBytes, $mock, resolver: fn(string $host): array => throw new \LogicException("DNS asked for $host"));
    }

    private static function stream(CsvurlSource $source): Stream
    {
        $streams = [...$source->streams()];
        self::assertCount(1, $streams);
        return $streams[0];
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

    public function test_registry_findsCoreCsvurl(): void
    {
        self::assertSame(CsvurlSource::class, Registry::sources()['core:csvurl'] ?? null);
    }

    public function test_jobs_oneCsvJob(): void
    {
        $source = self::source(['delimiter' => ';']);
        $stream = self::stream($source);
        $ctx    = $this->context([new MockResponse("Name;Code\nPraha;CZ010\n")]);

        $jobs = [...$source->jobs($stream, $ctx, null)];

        self::assertCount(1, $jobs);
        self::assertInstanceOf(CSV::class, $jobs[0]->grabber);
        self::assertSame([], $jobs[0]->params($stream), 'the job belongs to its stream');
        $jobs[0]->grabber->prepare();
        $item = $jobs[0]->grabber->getItem();
        self::assertSame(['Praha', 'CZ010'], [$item?->getValue('Name'), $item?->getValue('Code')]);
        self::assertSame(['GET ' . self::URL], $this->requests, 'fetched through Context::http()');
    }

    public function test_jobs_tabDelimiter(): void
    {
        $source = self::source(['delimiter' => '\t']);
        $jobs   = [...$source->jobs(self::stream($source), $this->context([new MockResponse("Name\tCode\nPraha\tCZ010\n")]), null)];

        $jobs[0]->grabber->prepare();
        self::assertSame('CZ010', $jobs[0]->grabber->getItem()?->getValue('Code'));
    }

    // the run builds the Context of the source with it
    public function test_maxBytes_overItRefused(): void
    {
        $source = self::source();
        self::assertSame(CsvurlSource::MAX_BYTES, $source->maxBytes());

        self::assertRefused(fn() => $source->check($this->context([new MockResponse(str_repeat('x', CsvurlSource::MAX_BYTES + 1))], $source->maxBytes())), 'SOURCE');
    }

    public function test_check_privateUrlRefused(): void
    {
        $source = self::source(['url' => 'http://10.0.0.1/data.csv']);

        self::assertRefused(fn() => $source->check($this->context([new MockResponse(self::CSV)])), 'SOURCE');
        self::assertSame([], $this->requests);
    }

    public function test_checkColumns_okWhenCopiedColumnsPresent(): void
    {
        $check = self::source()->checkColumns($this->context([new MockResponse(self::CSV)]), self::COPIED);

        self::assertTrue($check->ok);
        self::assertSame(['GET ' . self::URL], $this->requests);
    }

    /** @param string $delimiter the setting, as the form posts it */
    #[DataProvider('delimited')]
    public function test_check_readsTheHeaderAsTheJobDoes(string $delimiter, string $csv): void
    {
        self::assertTrue(self::source(['delimiter' => $delimiter])->checkColumns($this->context([new MockResponse($csv)]), self::COPIED)->ok);
    }

    public static function delimited(): array
    {
        return [
            'semicolon'           => [';', "Name;Code\nPraha;CZ010\n"],
            'tab'                 => ['\t', "Name\tCode\nPraha\tCZ010\n"],
            'a typed one'         => ['#', "Name#Code\nPraha#CZ010\n"],
            'BOM and blank first' => [',', "\xEF\xBB\xBF\nName,Code\n"],
        ];
    }

    /** another delimiter can be typed: one character the CSV reader takes, or \t */
    #[DataProvider('delimiters')]
    public function test_fromSettings_delimiter(string $delimiter, bool $taken): void
    {
        if ($taken) {
            self::assertInstanceOf(CsvurlSource::class, self::source(['delimiter' => $delimiter]));
        } else {
            self::assertRefused(fn() => self::source(['delimiter' => $delimiter]), 'SETTINGS');
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function delimiters(): iterable
    {
        yield 'a preset'            => [';', true];
        yield 'the tab, as written' => ['\t', true];
        yield 'another character'   => ['#', true];
        yield 'blank = the comma'   => ['', true];
        yield 'two characters'      => [';;', false];
        yield 'the quote'           => ['"', false];
        yield 'the backslash'       => ['\\', false];
        yield 'not one byte'        => ['§', false];
        yield 'a space before it'   => [' ;', false];
    }

    public function test_checkColumns_missingColumnFails(): void
    {
        $check = self::source()->checkColumns($this->context([new MockResponse("Name,Kod\nPraha,CZ010\n")]), self::COPIED);

        self::assertFalse($check->ok);
        self::assertSame('COLUMNS', $check->code);
        self::assertStringContainsString('Code', $check->message);
    }

    /** a mapping that copies no column yet needs only the first row: a dry run reads the columns from it */
    public function test_check_noColumnAskedFor_firstRowIsEnough(): void
    {
        self::assertTrue(self::source()->check($this->context([new MockResponse("Name,Kod\nPraha,CZ010\n")]))->ok);
    }

    public function test_check_emptyFileFails(): void
    {
        self::assertSame('COLUMNS', self::source()->check($this->context([new MockResponse('')]))->code);
        self::assertSame('COLUMNS', self::source()->checkColumns($this->context([new MockResponse('')]), self::COPIED)->code);
    }

    /** a mistyped address many servers answer 200 with a page of the site - it would pass as a file of one column */
    #[DataProvider('webPages')]
    public function test_check_webPageInPlaceOfTheFile_isRefused(string $body): void
    {
        try {
            self::source()->check($this->context([new MockResponse($body)]));
            self::fail('SourceRefused expected');
        } catch (SourceRefused $e) {
            self::assertSame(['SOURCE', SourceFailure::WEB_PAGE], [$e->reason, $e->detail]);
        }
    }

    public static function webPages(): array
    {
        return [
            'doctype'           => ["<!DOCTYPE html>\n<html lang=\"en\">\n<head><title>Not found</title>"],
            'lower case'        => ["<!doctype html><html>"],
            'html only'         => ["<html>\n<body>Moved</body></html>"],
            'BOM and a newline' => ["\xEF\xBB\xBF\n  <html lang=\"cs\"><head>"],
            'XHTML'             => ["<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<!DOCTYPE html PUBLIC \"-//W3C//DTD XHTML 1.0 Strict//EN\">"],
            'after comments'    => ["<!-- cached -->\n<!-- 12:00 -->\n<!DOCTYPE html>"],
            'head only'         => ["<head>\n<title>404</title>"],
        ];
    }

    public function test_job_webPageInPlaceOfTheFile_isRefused(): void
    {
        $source = self::source();
        $jobs   = [...$source->jobs(self::stream($source), $this->context([new MockResponse("<!DOCTYPE html>\n<html>")]), null)];

        self::assertRefused(static fn() => $jobs[0]->grabber->prepare(), 'SOURCE');
    }

    /** the hash of a page must not become the version a later run finds unchanged */
    public function test_probe_webPageInPlaceOfTheFile_isRefused(): void
    {
        $source = self::source();

        self::assertRefused(fn() => $source->probe(self::stream($source), $this->context([new MockResponse("<!DOCTYPE html>\n<html>")]), null), 'SOURCE');
    }

    /** only what a browser would take for a page: a column may be named like a tag */
    public function test_check_columnNamedLikeATag_isAFile(): void
    {
        self::assertTrue(self::source()->check($this->context([new MockResponse("<b>Name</b>,Code\nPraha,CZ010\n")]))->ok);
        self::assertTrue(self::source()->check($this->context([new MockResponse("html,Code\nPraha,CZ010\n")]))->ok);
        self::assertTrue(self::source()->check($this->context([new MockResponse("<htmlish>,Code\nPraha,CZ010\n")]))->ok);
        self::assertTrue(self::source()->check($this->context([new MockResponse("<!-- export -->,Code\nPraha,CZ010\n")]))->ok);
    }

    public function test_check_httpErrorsByTheCommonRule(): void
    {
        $source = self::source();
        self::assertRefused(fn() => $source->check($this->context([new MockResponse('', ['http_code' => 404])])), 'SOURCE');

        $this->expectException(SourceUnavailable::class);
        $source->check($this->context([new MockResponse('', ['http_code' => 503])]));
    }

    public function test_check_withoutUrlRefused(): void
    {
        self::assertRefused(fn() => CsvurlSource::fromSettings([])->check($this->context([])));
    }

    /** which column fills which field is set on the page, not by the source */
    public function test_defaultMapping_isEmpty(): void
    {
        $mapping = self::source()->defaultMapping();

        self::assertSame([], $mapping->rows);
        self::assertSame([], $mapping->keyFields);
    }

    /** settings of an older version are not read, and do not refuse the source */
    public function test_fromSettings_columnsOfAnOlderVersionIgnored(): void
    {
        self::assertInstanceOf(CsvurlSource::class, self::source(['columns' => 'not a mapping', 'key_column' => 'Nowhere']));
    }

    // a new import without it is not set up: the page shows its settings first
    public function test_fromSettings_requiredMissingRefused(): void
    {
        self::assertRefused(fn() => CsvurlSource::fromSettings([]), 'SETTINGS');
        self::assertRefused(fn() => self::source(['url' => '']), 'SETTINGS');
    }

    #[DataProvider('badUrls')]
    public function test_settings_urlMustBeHttp(string $url): void
    {
        $value = $url;
        self::assertFalse(CsvurlSource::getClassProperties()['url']->getValidator()->validate($value), 'refused already by the form');

        self::assertRefused(fn() => self::source(['url' => $url]));
    }

    public static function badUrls(): array
    {
        return [
            'ftp'       => ['ftp://1.1.1.1/data.csv'],
            'file'      => ['file:///etc/passwd'],
            'php'       => ['php://filter/resource=/etc/passwd'],
            'user'      => ['https://user@1.1.1.1/data.csv'],
            'password'  => ['https://user:secret@1.1.1.1/data.csv'],
            'no host'   => ['https:///data.csv'],
            'newline'   => ["https://1.1.1.1/data.csv\n"],
        ];
    }

    // the browser reads the pattern as ^(?:pattern)$
    public function test_settings_urlPatternWorksInTheForm(): void
    {
        $pattern = CsvurlSource::getClassProperties()['url']->getValidator()->getHtmlInputAttr()['pattern'];

        self::assertSame(1, preg_match('~^(?:' . $pattern . ')$~', self::URL));
        self::assertSame(0, preg_match('~^(?:' . $pattern . ')$~', 'https://user@1.1.1.1/data.csv'));
    }

    public function test_settings_atInPathAccepted(): void
    {
        $source = self::source(['url' => 'https://1.1.1.1/a@b/data.csv?x=@']);

        self::assertSame('https://1.1.1.1/a@b/data.csv?x=@', [...$source->jobs(self::stream($source), $this->context([]), null)][0]->url);
    }

    public function test_settings_badDelimiterRefused(): void
    {
        self::assertRefused(fn() => self::source(['delimiter' => ',;']));
    }

    public function test_probe_sameFileUnchanged(): void
    {
        $source = self::source();
        $stream = self::stream($source);

        $first  = $source->probe($stream, $this->context([new MockResponse(self::CSV)]), null);
        $second = $source->probe($stream, $this->context([new MockResponse(self::CSV)]), $first->version);

        self::assertSame([Probe::CHANGED, sha1(self::CSV)], [$first->state, $first->version]);
        self::assertSame([Probe::UNCHANGED, $first->version], [$second->state, $second->version]);
    }

    public function test_probe_changedFileChanged(): void
    {
        $source = self::source();

        $probe = $source->probe(self::stream($source), $this->context([new MockResponse(self::CSV . "Ostrava,CZ080,c\n")]), sha1(self::CSV));

        self::assertSame(Probe::CHANGED, $probe->state);
        self::assertNotSame(sha1(self::CSV), $probe->version);
    }
}
