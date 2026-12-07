<?php

declare(strict_types=1);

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

    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;

    /** is_packable_id() (include/util.php): the ids new_id() and string2id() give - none a packed id would lose a byte of */
    final class IsPackableIdTest extends TestCase
    {
        public static function setUpBeforeClass(): void
        {
            // loading locsess.php warns about the missing web request
            set_error_handler(static fn(): bool => true);
            try {
                require_once __DIR__ . '/fixtures/store_fixtures.php';
                require_once __DIR__ . '/../../../include/util.php';
            } finally {
                restore_error_handler();
            }
        }

        public static function ids(): array
        {
            return [
                'plain'                => ['0123456789abcdef1123456789abcdef', true],
                '00 ends a string'     => ['0123456789abcdef1100456789abcdef', false],
                '00 at an odd place'   => ['1003456789abcdef1123456789abcdef', false],
                '27 is a quote'        => ['0123456789abcdef1127456789abcdef', false],
                'trailing 20 a space'  => ['0123456789abcdef1123456789abcd20', false],
                '20 elsewhere is fine' => ['0120456789abcdef1123456789abcdef', true],
            ];
        }

        #[DataProvider('ids')]
        public function test_is_packable_id(string $id, bool $packable): void
        {
            $this->assertSame($packable, is_packable_id($id));
        }

        public function test_new_id_and_string2id_givePackableIds(): void
        {
            $this->assertTrue(is_packable_id(new_id()));
            $this->assertTrue(is_packable_id(string2id('x')));
            // its mark is a '27' on purpose
            $this->assertFalse(is_packable_id(new_id(1)));
        }
    }
}
