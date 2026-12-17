<?php

declare(strict_types=1);

// include/stringexpand.php needs the constants include/config.php normally provides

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
        'DEFAULT_LANG_INCLUDE' => 'en-utf8_news_lang.php',
    ] as $k => $v) {
        if (!defined($k)) {
            define($k, $v);
        }
    }
}

namespace Tests\Unit\Legacy {

    use AA_Stringexpand_Seoname;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;
    use Tests\Unit\Legacy\Fixtures\RecordingDb;

    /**
     * {seoname} makes an address of a text and, for the given slices, adds -2, -3... until no item holds it.
     */
    final class StringexpandSeonameTest extends TestCase
    {
        private const SLICE = 'a5e0a5e0a5e0a5e0a5e0a5e0a5e0a5e0';
        private const OWN   = 'dddddddddddddddddddddddddddddddd';
        private const OTHER = 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';

        /** @var array<string, list<string>> seo value => ids of the items holding it */
        private static array $taken = [];

        public static function setUpBeforeClass(): void
        {
            // loading locsess.php warns about the missing web request
            set_error_handler(static fn(): bool => true);
            try {
                require_once __DIR__ . '/fixtures/store_fixtures.php';
                require_once __DIR__ . '/../../../include/stringexpand.php';
            } finally {
                restore_error_handler();
            }
        }

        protected function setUp(): void
        {
            RecordingDb::reset();
            self::$taken         = [];
            $GLOBALS['spareDBs'] = [new RecordingDb(), new RecordingDb(), new RecordingDb()];
            RecordingDb::$answer = static function (string $sql): array {
                if (str_contains($sql, ' FROM field WHERE')) {   // the slices with a seo field
                    return [['unpackid' => self::SLICE]];
                }
                if (str_contains($sql, 'FROM `field`')) {         // the seo field the search condition needs
                    return [self::seoField()];
                }
                if (preg_match('/"c0"\."text" = \'([^\']*)\'/', $sql, $m)) {
                    return array_map(static fn(string $id): array => ['itemid' => hex2bin($id)], self::$taken[$m[1]] ?? []);
                }
                return [];
            };
        }

        protected function tearDown(): void
        {
            $GLOBALS['spareDBs'] = [];
        }

        private static function seoField(): array
        {
            return ['id' => 'seo.............', 'slice_id' => self::SLICE, 'name' => 'SEO', 'input_pri' => 0, 'input_help' => '', 'input_morehlp' => '',
                'input_default' => '', 'required' => 0, 'feed' => '', 'multiple' => 0, 'input_show_func' => 'fld', 'search_pri' => 0,
                'alias1' => '', 'alias1_func' => '', 'alias1_help' => '', 'alias2' => '', 'alias2_func' => '', 'alias2_help' => '',
                'alias3' => '', 'alias3_func' => '', 'alias3_help' => '', 'input_before' => '', 'content_edit' => 0, 'html_default' => 0,
                'html_show' => 0, 'in_item_tbl' => '', 'input_validate' => '', 'input_insert_func' => 'seo:', 'input_show' => 1,
                'text_stored' => 1, 'aditional' => ''];
        }

        private function seoname(string ...$params): string
        {
            // a warning for the missing web request must not stop the test
            set_error_handler(static fn(): bool => true, E_WARNING);
            try {
                return (new AA_Stringexpand_Seoname([]))->expand(...$params);
            } finally {
                restore_error_handler();
            }
        }

        public static function baseProvider(): array
        {
            return [
                'diacritics and spaces' => ['Program podpory kultury 2027', 'program-podpory-kultury-2027'],
                'czech letters'         => ['Žluťoučký kůň', 'zlutoucky-kun'],
                'punctuation'           => ['Ahoj, světe!', 'ahoj-svete'],
                'long text cut at word' => [str_repeat('slovo ', 30), rtrim(str_repeat('slovo-', 20), '-')],
            ];
        }

        #[DataProvider('baseProvider')]
        public function test_expand_makes_the_address_of_the_text(string $text, string $seo): void
        {
            $this->assertSame($seo, $this->seoname($text, self::SLICE));
        }

        public function test_expand_converts_from_the_given_encoding(): void
        {
            $this->assertSame('zlutoucky-kun', $this->seoname(iconv('UTF-8', 'windows-1250', 'Žluťoučký kůň'), self::SLICE, 'windows-1250'));
        }

        public function test_expand_adds_a_number_while_the_address_is_taken(): void
        {
            self::$taken = ['ahoj' => [self::OTHER], 'ahoj-2' => [self::OTHER]];

            $this->assertSame('ahoj-3', $this->seoname('Ahoj', self::SLICE));
        }

        public function test_expand_lets_the_ignored_item_keep_its_address(): void
        {
            self::$taken = ['ahoj' => [self::OWN]];

            $this->assertSame('ahoj', $this->seoname('Ahoj', self::SLICE, '', self::OWN));
        }

        public function test_expand_ignored_item_does_not_hide_another_holder(): void
        {
            self::$taken = ['ahoj' => [self::OWN, self::OTHER], 'ahoj-2' => [self::OTHER]];

            $this->assertSame('ahoj-3', $this->seoname('Ahoj', self::SLICE, '', self::OWN));
        }

        public function test_expand_from_a_template(): void
        {
            self::$taken = ['ahoj' => [self::OWN]];

            set_error_handler(static fn(): bool => true, E_WARNING);
            try {
                $this->assertSame('ahoj', \AA::Un('{seoname:Ahoj:' . self::SLICE . '::' . self::OWN . '}'));
                $this->assertSame('ahoj-2', \AA::Un('{seoname:Ahoj:' . self::SLICE . '}'));
            } finally {
                restore_error_handler();
            }
        }

        public function test_base_is_the_address_without_the_number(): void
        {
            self::$taken = ['ahoj' => [self::OTHER]];

            $this->assertSame('ahoj', AA_Stringexpand_Seoname::base('Ahoj'));
            $this->assertSame('zlutoucky', AA_Stringexpand_Seoname::base(iconv('UTF-8', 'windows-1250', 'Žluťoučký'), 'windows-1250'));
            $this->assertSame(0, RecordingDb::count('SELECT'), 'base() asks no database');
        }

        public function test_expand_counts_any_item_holding_the_address(): void
        {
            self::$taken = ['ahoj' => [self::OWN]];

            $this->assertSame('ahoj-2', $this->seoname('Ahoj', self::SLICE));
        }
    }
}
