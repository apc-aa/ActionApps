<?php

declare(strict_types=1);

// RecordingDb (store_fixtures) loads the real locsess.php, which needs the constants include/config.php normally provides.

namespace {
    foreach ([
        'AA_INSTAL_URL'   => 'http://localhost/aa/',
        'AA_INSTAL_PATH'  => '/aa/',
        'IMG_UPLOAD_PATH' => sys_get_temp_dir() . '/',
        'AA_BASE_PATH'    => dirname(__DIR__, 3) . '/',
        'PERM_LIB'        => 'sql',
        'DB_HOST'         => 'localhost',
        'DB_NAME'         => 'aa_test',
        'DB_USER'         => 'aa',
        'DB_PASSWORD'     => '',
    ] as $k => $v) {
        if (!defined($k)) {
            define($k, $v);
        }
    }
}

namespace Tests\Unit\Legacy {

    use Files;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;

    /** Files::isOldTmpFile(): the temporary files Files::deleteTmpFiles() deletes - older than midnight a week ago, by the date in the name */
    final class FilesOldTmpFileTest extends TestCase
    {
        public static function setUpBeforeClass(): void
        {
            require_once __DIR__ . '/fixtures/store_fixtures.php';
        }

        #[DataProvider('ages')]
        public function test_isOldTmpFile_byTheDateInTheName(string $name, bool $old): void
        {
            $now = mktime(12, 0, 0, 4, 20, 2026);

            self::assertSame($old, Files::isOldTmpFile('importdata', $name, $now));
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

        /** the temporary file of an upload: its own prefix and length */
        public function test_isOldTmpFile_otherIdent(): void
        {
            $now = mktime(12, 0, 0, 4, 20, 2026);

            self::assertTrue(Files::isOldTmpFile('tmp', 'tmp_' . str_repeat('a', 32) . '_04122026', $now));
            self::assertFalse(Files::isOldTmpFile('tmp', 'importdata_' . str_repeat('a', 32) . '_04122026', $now));
        }
    }
}
