<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use AA_Slice;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * AA_Slice::uploadPathOf(): the upload directory of a slice from its id and fileman_dir, as getUploadBase()
 * gives it - the items directory of its file manager directory when that one exists, else its own
 * directory under IMG_UPLOAD_PATH. Own process: the constants of the file manager are the test's.
 */
#[RunTestsInSeparateProcesses]
final class SliceUploadPathTest extends TestCase
{
    private const SLICE = '5d5d5d5d5d5d5d5d5d5d5d5d5d5d5d5d';

    private string $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/aa-fileman-' . bin2hex(random_bytes(4)) . '/';
        mkdir($this->base . 'site', 0777, true);
        foreach ([
            'AA_INSTAL_URL'       => 'http://localhost/aa/',
            'AA_INSTAL_PATH'      => '/aa/',
            'IMG_UPLOAD_PATH'     => sys_get_temp_dir() . '/img/',
            'IMG_UPLOAD_URL'      => 'http://localhost/img/',
            'IMG_UPLOAD_DIR_MODE' => 0775,
            'FILEMAN_BASE_DIR'    => $this->base,
            'FILEMAN_BASE_URL'    => 'http://localhost/files/',
            'FILEMAN_MODE_DIR'    => 0770,
            'AA_BASE_PATH'        => dirname(__DIR__, 3) . '/',
            'PERM_LIB'            => 'sql',
            'DB_HOST'             => 'localhost',
            'DB_NAME'             => 'aa_test',
            'DB_USER'             => 'aa',
            'DB_PASSWORD'         => '',
        ] as $k => $v) {
            if (!defined($k)) {
                define($k, $v);
            }
        }
        require_once __DIR__ . '/fixtures/store_fixtures.php';
    }

    protected function tearDown(): void
    {
        rmdir($this->base . 'site');
        rmdir($this->base);
    }

    public function test_uploadPathOf_filemanDirectory(): void
    {
        $this->assertSame($this->base . 'site/items', AA_Slice::uploadPathOf(self::SLICE, 'site'));
    }

    public function test_uploadPathOf_withoutFilemanDirectory_ownDirectory(): void
    {
        $this->assertSame(IMG_UPLOAD_PATH . self::SLICE, AA_Slice::uploadPathOf(self::SLICE, ''));
        $this->assertSame(IMG_UPLOAD_PATH . self::SLICE, AA_Slice::uploadPathOf(self::SLICE, 'missing'), 'a directory that is not there');
    }

    /** getUploadBase() of a slice with its file manager directory, and without one */
    public function test_getUploadBase_pathUrlAndPermissions(): void
    {
        $this->assertSame([$this->base . 'site/items', 'http://localhost/files/site/items', 0770], array_values(self::slice('site')->getUploadBase()));
        $this->assertSame([IMG_UPLOAD_PATH . self::SLICE, 'http://localhost/img/' . self::SLICE, 0775], array_values(self::slice('')->getUploadBase()));
    }

    private static function slice(string $fileman_dir): AA_Slice
    {
        return new class (self::SLICE, $fileman_dir) extends AA_Slice {
            public function __construct(string $id, private string $fileman_dir)
            {
                // no parent::__construct() - it would read the database
                $this->module_id = $id;
            }

            public function getProperty($prop)
            {
                return ($prop === 'fileman_dir') ? $this->fileman_dir : null;
            }
        };
    }
}
