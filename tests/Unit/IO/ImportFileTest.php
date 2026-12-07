<?php

declare(strict_types=1);

namespace Tests\Unit\IO;

use AA\IO\ImportFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The CSV import passes only the name of its data file between the steps; ImportFile::path()
 * turns a name from the request back into a path, and only into a generated file of the slice's
 * upload directory - step 2 reads that file and deletes it.
 */
final class ImportFileTest extends TestCase
{
    private const NAME = 'importdata_0123456789abcdef0123456789abcdef_10042026';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/aa-importfile-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        file_put_contents($this->dir . '/' . self::NAME, "a;b\n1;2\n");
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function test_path_generatedFileInDir_returnsItsPath(): void
    {
        self::assertSame(realpath($this->dir . '/' . self::NAME), ImportFile::path($this->dir, self::NAME));
    }

    #[DataProvider('foreignNames')]
    public function test_path_otherName_returnsNull(string $name): void
    {
        self::assertNull(ImportFile::path($this->dir, $name));
    }

    public static function foreignNames(): array
    {
        return [
            'empty'           => [''],
            'absolute path'   => ['/etc/passwd'],
            'traversal'       => ['../' . self::NAME],
            'path in name'    => [self::NAME . '/x'],
            'stream'          => ['php://filter/resource=' . self::NAME],
            'url'             => ['https://example.org/data.csv'],
            'other prefix'    => ['csvdata_0123456789abcdef0123456789abcdef_10042026'],
            'trailing chars'  => [self::NAME . '.php'],
            'trailing newline' => [self::NAME . "\n"],
            'missing file'    => ['importdata_ffffffffffffffffffffffffffffffff_10042026'],
        ];
    }

    public function test_path_noDir_returnsNull(): void
    {
        self::assertNull(ImportFile::path('', self::NAME));
    }

    public function test_path_linkLeadingOut_returnsNull(): void
    {
        $name = 'importdata_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa_10042026';
        symlink(__FILE__, $this->dir . '/' . $name);
        self::assertNull(ImportFile::path($this->dir, $name));
    }

    public function test_newName_matchesThePatternPathAccepts(): void
    {
        $name = ImportFile::newName();
        file_put_contents($this->dir . '/' . $name, 'x');

        self::assertSame(realpath($this->dir . '/' . $name), ImportFile::path($this->dir, $name));
        self::assertNotSame($name, ImportFile::newName());
    }

    public function test_accepts_wholeUploadWithinTheLimit(): void
    {
        self::assertTrue(ImportFile::accepts(self::upload(['size' => 100]), 100));
        self::assertTrue(ImportFile::accepts(self::upload(['size' => 1]), 100));
    }

    public function test_accepts_refusesAnUploadError(): void
    {
        self::assertFalse(ImportFile::accepts(self::upload(['error' => UPLOAD_ERR_PARTIAL]), 100));
        self::assertFalse(ImportFile::accepts(self::upload(['error' => UPLOAD_ERR_NO_FILE]), 100));
        self::assertFalse(ImportFile::accepts(['name' => 'a.xml'], 100), 'not an entry of $_FILES');
        self::assertFalse(ImportFile::accepts(self::upload(['tmp_name' => ['x']]), 100), 'several files under one name');
    }

    public function test_accepts_refusesAFileOverTheLimit(): void
    {
        self::assertFalse(ImportFile::accepts(self::upload(['size' => 101]), 100));
        self::assertFalse(ImportFile::accepts(self::upload(['size' => 0]), 100), 'empty');
        self::assertFalse(ImportFile::accepts(self::upload(['size' => '8']), 100), 'not as PHP gives it');
    }

    public function test_store_refusedUpload_storesNothing(): void
    {
        self::assertNull(ImportFile::store(self::upload(['size' => 101]), $this->dir, 100));
        self::assertNull(ImportFile::store(self::upload(), '', 100), 'no upload directory');
        self::assertSame([$this->dir . '/' . self::NAME], glob($this->dir . '/*'));
    }

    /** only a file PHP received in the request is moved: a forged tmp_name copies no file of the server */
    public function test_store_fileNotUploadedInTheRequest_storesNothing(): void
    {
        $GLOBALS['mgettext_lang'] ??= 'en-utf8';   // Files names the file in the charset of the language

        self::assertNull(ImportFile::store(self::upload(['tmp_name' => __FILE__, 'size' => 100]), $this->dir, 100));
        self::assertSame([$this->dir . '/' . self::NAME], glob($this->dir . '/*'));
    }

    public function test_storeText_storesUnderAGeneratedName(): void
    {
        $GLOBALS['mgettext_lang'] ??= 'en-utf8';   // Files names the file in the charset of the language

        $name = ImportFile::storeText("x;y\n3;4\n", $this->dir, 8);

        self::assertNotNull($name);
        self::assertNotNull(ImportFile::path($this->dir, $name));
        self::assertSame("x;y\n3;4\n", ImportFile::read($this->dir, $name));
    }

    public function test_storeText_tooLong_isNull(): void
    {
        $GLOBALS['mgettext_lang'] ??= 'en-utf8';

        self::assertNull(ImportFile::storeText("x;y\n3;4\n", $this->dir, 7));
        self::assertNull(ImportFile::storeText('x', '', 7), 'no upload directory');
        self::assertSame([$this->dir . '/' . self::NAME], glob($this->dir . '/*'));
    }

    public function test_storeText_empty_isNull(): void
    {
        $GLOBALS['mgettext_lang'] ??= 'en-utf8';

        self::assertNull(ImportFile::storeText('', $this->dir, 100));
        self::assertNull(ImportFile::storeText(" \r\n", $this->dir, 100), 'only white space');
        self::assertSame([$this->dir . '/' . self::NAME], glob($this->dir . '/*'));
    }

    public function test_copy_storesTheContentUnderANewName(): void
    {
        $GLOBALS['mgettext_lang'] ??= 'en-utf8';

        $copy = ImportFile::copy($this->dir, self::NAME);

        self::assertNotNull($copy);
        self::assertNotSame(self::NAME, $copy);
        self::assertNotNull(ImportFile::path($this->dir, $copy));
        self::assertSame("a;b\n1;2\n", ImportFile::read($this->dir, $copy));
        self::assertSame("a;b\n1;2\n", ImportFile::read($this->dir, self::NAME), 'the original stays');
    }

    public function test_copy_noSuchFile_isNull(): void
    {
        self::assertNull(ImportFile::copy($this->dir, 'importdata_ffffffffffffffffffffffffffffffff_10042026'), 'not there');
        self::assertNull(ImportFile::copy($this->dir, '../' . basename($this->dir) . '/' . self::NAME), 'not a generated name');
        self::assertNull(ImportFile::copy('', self::NAME), 'no upload directory');
        self::assertSame([$this->dir . '/' . self::NAME], glob($this->dir . '/*'));
    }

    /** the files Files::deleteTmpFiles() deletes: older than midnight a week ago, by the date in the name */
    #[DataProvider('ages')]
    public function test_isWeekOld_byTheDateInTheName(string $name, bool $old): void
    {
        $now = mktime(12, 0, 0, 4, 20, 2026);

        self::assertSame($old, ImportFile::isWeekOld($name, $now));
    }

    public static function ages(): array
    {
        $hex = '0123456789abcdef0123456789abcdef';
        return [
            '8 days'         => ["importdata_{$hex}_04122026", true],
            '7 days'         => ["importdata_{$hex}_04132026", false],
            'today'          => ["importdata_{$hex}_04202026", false],
            'last year'      => ["importdata_{$hex}_12312025", true],
            'other prefix'   => ["csvdata__{$hex}_04122026", false],
            'other length'   => ["importdata_{$hex}0_04122026", false],
            'no date'        => ["importdata_{$hex}_0412abcd", false],
            'md5 of old CSV' => ['importdata_d41d8cd98f00b204e9800998ecf8427e_01012020', true],
        ];
    }

    public function test_read_refusesANameThatIsNotGenerated(): void
    {
        self::assertSame("a;b\n1;2\n", ImportFile::read($this->dir, self::NAME));
        self::assertNull(ImportFile::read($this->dir, '../' . basename($this->dir) . '/' . self::NAME));
        self::assertNull(ImportFile::read($this->dir, '/etc/passwd'));
        self::assertNull(ImportFile::read($this->dir, 'importdata_ffffffffffffffffffffffffffffffff_10042026'), 'not there');
    }

    public function test_delete_missingFileIsFine(): void
    {
        ImportFile::delete($this->dir, 'importdata_ffffffffffffffffffffffffffffffff_10042026');
        ImportFile::delete($this->dir, '../' . basename($this->dir) . '/' . self::NAME);
        self::assertFileExists($this->dir . '/' . self::NAME, 'only a generated name is deleted');

        ImportFile::delete($this->dir, self::NAME);
        self::assertFileDoesNotExist($this->dir . '/' . self::NAME);
    }

    /** @param array<string, mixed> $set  @return array<string, mixed> an entry of $_FILES */
    private static function upload(array $set = []): array
    {
        return $set + ['name' => '../../evil.php', 'type' => 'text/xml', 'tmp_name' => '/tmp/php-upload', 'error' => UPLOAD_ERR_OK, 'size' => 8];
    }

    // a public address literal: the guard resolves host names, and the documentation ranges count as reserved
    public function test_fetch_webAddress_returnsBody(): void
    {
        self::assertSame("a;b\n", ImportFile::fetch('https://1.1.1.1/data.csv', new MockHttpClient(new MockResponse("a;b\n"))));
    }

    public function test_fetch_errorStatus_returnsNull(): void
    {
        self::assertNull(ImportFile::fetch('https://1.1.1.1/data.csv', new MockHttpClient(new MockResponse('', ['http_code' => 404]))));
    }

    public function test_fetch_tooLarge_returnsNull(): void
    {
        self::assertNull(ImportFile::fetch('https://1.1.1.1/data.csv', new MockHttpClient(new MockResponse(str_repeat('x', 11))), 10));
    }

    // the transport would answer, so null means the address was refused
    #[DataProvider('refusedAddresses')]
    public function test_fetch_refusedAddress_returnsNull(string $url): void
    {
        self::assertNull(ImportFile::fetch($url, new MockHttpClient(new MockResponse('secret'))));
    }

    public static function refusedAddresses(): array
    {
        return [
            'local path'      => ['/etc/passwd'],
            'file scheme'     => ['file:///etc/passwd'],
            'php stream'      => ['php://filter/resource=/etc/passwd'],
            'ftp'             => ['ftp://192.0.2.10/data.csv'],
            'loopback'        => ['http://127.0.0.1/server-status'],
            'private network' => ['http://192.168.1.1/data.csv'],
            'link-local'      => ['http://169.254.169.254/latest/meta-data/'],
            'ipv6 loopback'   => ['http://[::1]/data.csv'],
            'no host'         => ['http://'],
        ];
    }
}
