<?php

declare(strict_types=1);

namespace Tests\Unit\Import\Source;

use AA\Import\Context;
use AA\Import\Job;
use AA\Import\Registry;
use AA\Import\Source\CtkSource;
use AA\Import\Uploadable;
use AA\IO\Grabber\CtkNewsML;
use AA\IO\SourceRefused;
use AA\Later\BatchBudget;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The mapping is fixed in code, so the test pins it row by row: it is what the old script stored.
 * Each test in its own process: util.php loads include/locsess.php, whose getDB() collides with
 * the stub tests/Unit/IO/DB loads when that directory runs first.
 */
#[RunTestsInSeparateProcesses]
final class CtkSourceTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../fixtures/ctk-newsml.xml';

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

    public function test_defaultMapping_rowsKeyAndMode(): void
    {
        $mapping = CtkSource::fromSettings([])->defaultMapping();

        self::assertSame([
            ['to' => 'headline........', 't' => 'copyfield', 'p' => ['field2copy' => 'headline']],
            ['to' => 'place..........3', 't' => 'copyfield', 'p' => ['field2copy' => 'city']],
            ['to' => 'publish_date....', 't' => 'copyfield', 'p' => ['field2copy' => 'created']],
            ['to' => 'full_text......1', 't' => 'copyfield', 'p' => ['field2copy' => 'body']],
            ['to' => 'expiry_date.....', 't' => 'exactvalues', 'p' => ['new_content' => '2145913199']],
            ['to' => 'source.........1', 't' => 'exactvalues', 'p' => ['new_content' => 'ČTK']],
            ['to' => 'source_href.....', 't' => 'exactvalues', 'p' => ['new_content' => 'https://www.ctk.cz/']],
            ['to' => 'status_code.....', 't' => 'exactvalues', 'p' => ['new_content' => '2']],
        ], $mapping->rows);
        self::assertSame(['headline........', 'publish_date....'], $mapping->keyFields);
        self::assertSame('insert', $mapping->storeMode);
    }

    /** data of the file never meet the expression engine */
    public function test_defaultMapping_hasNoExpressions(): void
    {
        $mapping = CtkSource::fromSettings([])->defaultMapping();

        foreach ($mapping->rows as $row) {
            self::assertContains($row['t'], ['copyfield', 'exactvalues']);
            foreach ($row['p'] as $value) {
                self::assertStringNotContainsString('{', $value);
            }
        }
        self::assertSame([], $mapping->validate);
        self::assertSame('', $mapping->afterStream);
        self::assertSame('', $mapping->filter);
    }

    public function test_restricted_keyBins_accept(): void
    {
        $source = CtkSource::fromSettings([]);

        self::assertTrue(CtkSource::restricted());
        self::assertInstanceOf(Uploadable::class, $source);
        // a news item the editors trashed is read again
        self::assertSame(AA_BIN_ACTIVE | AA_BIN_PENDING | AA_BIN_EXPIRED | AA_BIN_HOLDING, $source->keyBins());
        self::assertSame('.xml,text/xml,application/xml', CtkSource::accept());
        self::assertSame(5 * 1024 * 1024, $source->maxBytes());
        self::assertSame([], CtkSource::getClassProperties());
    }

    public function test_jobs_readTheUploadedFile(): void
    {
        $source  = CtkSource::fromSettings([]);
        $streams = [...$source->streams()];
        self::assertCount(1, $streams);
        $ctx = Context::forSource($source, [], new BatchBudget(microtime(true) + 30), upload: static fn(): string => (string) file_get_contents(self::FIXTURE));

        $jobs = [...$source->jobs($streams[0], $ctx, null)];

        self::assertCount(1, $jobs);
        self::assertInstanceOf(Job::class, $jobs[0]);
        self::assertSame('ctk', $jobs[0]->key);
        self::assertInstanceOf(CtkNewsML::class, $jobs[0]->grabber);
        $jobs[0]->grabber->prepare();
        self::assertSame('Brněnská knihovna prodlouží otevírací dobu', $jobs[0]->grabber->getItem()?->getValue('headline'));
    }

    public function test_jobs_runWithoutAFile_isRefused(): void
    {
        $source  = CtkSource::fromSettings([]);
        $streams = [...$source->streams()];
        $ctx     = Context::forSource($source, [], new BatchBudget(microtime(true) + 30));

        try {
            [...$source->jobs($streams[0], $ctx, null)];
            self::fail('SourceRefused expected');
        } catch (SourceRefused $e) {
            self::assertSame('NO_UPLOAD', $e->reason);
        }
    }

    public function test_registry_listsTheSource(): void
    {
        self::assertSame(CtkSource::class, Registry::sources()['core:ctk'] ?? null);
    }
}
