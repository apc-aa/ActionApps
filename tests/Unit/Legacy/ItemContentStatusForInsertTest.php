<?php

declare(strict_types=1);

/**
 * ItemContent::statusForInsert() - the bin a new item goes to: the stricter of the one asked for and
 * the one the user may insert to; a user who may not insert stays refused whatever is asked for.
 */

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

    use ItemContent;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;

    final class ItemContentStatusForInsertTest extends TestCase
    {
        public static function setUpBeforeClass(): void
        {
            require_once __DIR__ . '/fixtures/store_fixtures.php';
        }

        /** @return array<string, array{int, int, int}> asked, allowed, expected */
        public static function cases(): array
        {
            return [
                'nothing asked, may publish'       => [0, SC_ACTIVE, SC_ACTIVE],
                'nothing asked, holding bin only'  => [0, SC_HOLDING_BIN, SC_HOLDING_BIN],
                'active asked, holding bin only'   => [SC_ACTIVE, SC_HOLDING_BIN, SC_HOLDING_BIN],
                'holding asked, may publish'       => [SC_HOLDING_BIN, SC_ACTIVE, SC_HOLDING_BIN],
                'trash asked, may publish'         => [3, SC_ACTIVE, 3],
                'no bin asked'                     => [SC_NO_BIN, SC_ACTIVE, SC_NO_BIN],
                'a number of no bin, may publish'  => [7, SC_ACTIVE, 7],
                'may not insert'                   => [0, SC_NO_BIN, SC_NO_BIN],
                'may not insert, active asked'     => [SC_ACTIVE, SC_NO_BIN, SC_NO_BIN],
                'may not insert, 5 asked'          => [5, SC_NO_BIN, SC_NO_BIN],
                'may not insert, big number asked' => [99, SC_NO_BIN, SC_NO_BIN],
                'negative asked'                   => [-3, SC_ACTIVE, SC_ACTIVE],
            ];
        }

        #[DataProvider('cases')]
        public function test_statusForInsert(int $asked, int $allowed, int $expected): void
        {
            self::assertSame($expected, ItemContent::statusForInsert($asked, $allowed));
        }
    }
}
