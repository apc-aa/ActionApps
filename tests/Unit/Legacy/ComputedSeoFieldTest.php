<?php

declare(strict_types=1);

// include/item_content.php needs the constants include/config.php normally provides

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

    use AA;
    use AA_Field;
    use AA_Inserter_Seo;
    use AA_Value;
    use ItemContent;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;
    use Tests\Unit\Legacy\Fixtures\FakeFields;
    use Tests\Unit\Legacy\Fixtures\FakeSlice;
    use Tests\Unit\Legacy\Fixtures\RecordingDb;

    /**
     * The address of an item (insert function seo:) is computed from its name when the field is empty
     * and kept otherwise (ItemContent::updateComputedFields()).
     */
    final class ComputedSeoFieldTest extends TestCase
    {
        private const SLICE = 'a5e1a5e1a5e1a5e1a5e1a5e1a5e1a5e1';
        private const ITEM  = 'dddddddddddddddddddddddddddddddd';
        private const OTHER = 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';
        private const SEO   = 'seo.............';

        private static FakeSlice $slice;

        /** @var array<string, list<string>> seo value => ids of the other items holding it */
        private static array $taken = [];

        public static function setUpBeforeClass(): void
        {
            set_error_handler(static fn(): bool => true);
            try {
                require_once __DIR__ . '/fixtures/store_fixtures.php';
                require_once __DIR__ . '/../../../include/stringexpand.php';
            } finally {
                restore_error_handler();
            }
            // a slice with the aliases of its fields, which the fixture leaves out
            self::$slice = new class (self::SLICE) extends FakeSlice {
                public function aliases($additional_aliases = null, $type = ''): ?array
                {
                    return $this->getFields()->getAliases($additional_aliases, $type);
                }
            };
        }

        protected function setUp(): void
        {
            RecordingDb::reset();
            AA::Contentcache()->clear();
            self::$taken         = [];
            $GLOBALS['spareDBs'] = [new RecordingDb(), new RecordingDb(), new RecordingDb()];
            $GLOBALS['err']      = [];
            RecordingDb::$answer = static function (string $sql): array {
                if (str_contains($sql, ' FROM field WHERE')) {   // the slices with a seo field
                    return [['unpackid' => self::SLICE]];
                }
                if (str_contains($sql, 'FROM `field`')) {         // the seo field the search condition needs
                    return [self::fieldRow(self::SEO)];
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

        private static function fieldRow(string $id, array $data = []): array
        {
            return $data + [
                'id' => $id, 'slice_id' => self::SLICE, 'name' => $id, 'input_pri' => 0, 'input_help' => '', 'input_morehlp' => '',
                'input_default' => '', 'required' => 0, 'feed' => '', 'multiple' => 0, 'input_show_func' => 'fld', 'search_pri' => 0,
                'alias1' => '', 'alias1_func' => '', 'alias1_help' => '', 'alias2' => '', 'alias2_func' => '', 'alias2_help' => '',
                'alias3' => '', 'alias3_func' => '', 'alias3_help' => '', 'input_before' => '', 'content_edit' => 0, 'html_default' => 0,
                'html_show' => 0, 'in_item_tbl' => '', 'input_validate' => '', 'input_insert_func' => 'qte', 'input_show' => 1,
                'text_stored' => 1, 'aditional' => '',
            ];
        }

        /** @param array<string, string> $values  field id => value */
        private function content(array $values): ItemContent
        {
            $ic = new ItemContent();
            $ic->setItemID(self::ITEM);
            $ic->setSliceID(self::SLICE);
            foreach ($values as $field_id => $value) {
                $ic->setAaValue($field_id, new AA_Value($value, ($field_id === self::SEO) ? FLAG_TEXT_STORED : 0));
            }
            return $ic;
        }

        /** recomputes the stored item (headline, address $stored) of a slice whose address field has $insert
         * @param array<string, string>|null $before  the item before the store: field id => value, headline for a string
         * @param array<string, string>      $more    other values of the stored item
         * @param AA_Field[]                 $after   fields after the address field
         * @return string  the address stored afterwards
         */
        private function recompute(string $insert, string $headline, string $stored, string $mode = 'update', array|string|null $before = null, array $more = [], array $after = []): string
        {
            self::$slice->setFields(new FakeFields(self::SLICE, [
                new AA_Field(self::fieldRow('headline........', ['alias1' => '_#HEADLINE', 'alias1_func' => 'f_h'])),
                new AA_Field(self::fieldRow('switch..........', ['alias1' => '_#SEO_LOCK', 'alias1_func' => 'f_h'])),
                new AA_Field(self::fieldRow(self::SEO, ['input_insert_func' => $insert])),
                ...$after,
            ]));
            RecordingDb::$content = strlen($stored) ? [['item' => self::ITEM, 'field' => self::SEO, 'number' => 0, 'text' => $stored, 'flag' => FLAG_TEXT_STORED]] : [];

            if (is_string($before)) {
                $before = ['headline........' => $before];
            }
            $before_content = ($before === null) ? null : $this->content($before + [self::SEO => $stored]);
            set_error_handler(static fn(): bool => true, E_WARNING);   // the missing web request
            try {
                $this->content(['headline........' => $headline, self::SEO => $stored] + $more)->updateComputedFields(null, $mode, [], $before_content);
            } finally {
                restore_error_handler();
            }
            $rows = array_values(array_filter(RecordingDb::$content, static fn(array $r): bool => $r['field'] === self::SEO));
            return $rows ? (string) $rows[0]['text'] : '';
        }

        // ------------------------------------------------------------ seo: without a lock

        public function test_empty_address_is_computed_from_the_headline(): void
        {
            $this->assertSame('program-kultury-2027', $this->recompute('seo:', 'Program kultury 2027', ''));
        }

        public function test_filled_address_is_kept(): void
        {
            $this->assertSame('stara-adresa', $this->recompute('seo:', 'Program kultury 2027', 'stara-adresa'));
            $this->assertSame(0, RecordingDb::count('DELETE') + RecordingDb::count('INSERT'));
        }

        public function test_insert_with_an_address_of_another_item_computes_a_new_one(): void
        {
            self::$taken = ['program-kultury-2027' => [self::OTHER]];

            $this->assertSame('program-kultury-2027-2', $this->recompute('seo:', 'Program kultury 2027', 'program-kultury-2027', 'insert'));
        }

        public function test_empty_address_skips_the_taken_ones(): void
        {
            self::$taken = ['program-kultury-2027' => [self::OTHER]];

            $this->assertSame('program-kultury-2027-2', $this->recompute('seo:', 'Program kultury 2027', ''));
        }

        public function test_source_with_colons_inside_brackets_is_taken_whole(): void
        {
            $this->assertSame('itm', $this->recompute('seo:{ifset:{_#HEADLINE}:x:itm}', '', ''));
            $this->assertSame('program', $this->recompute('seo:{ifset:{_#HEADLINE}:{_#HEADLINE}:itm}', 'Program', ''));
        }

        public function test_text_after_a_colon_outside_brackets_does_not_change_the_source(): void
        {
            $this->assertSame('program', $this->recompute('seo:_#HEADLINE:1', 'Program', ''));
        }

        public function test_headline_with_a_colon_makes_one_address(): void
        {
            $this->assertSame('program-kultura-x-1-2', $this->recompute('seo:', 'Program: kultura {x} 1#:2', ''));
        }

        public function test_other_source_than_the_headline(): void
        {
            $this->assertSame('q-program', $this->recompute('seo:q-{_#HEADLINE}', 'Program', ''));
        }

        // ------------------------------------------------------------ seo: with a lock

        public function test_lock_renamed_item_gets_the_address_of_the_new_name(): void
        {
            $this->assertSame('kultura-2027', $this->recompute('seo:_#HEADLINE:0', 'Kultura 2027', 'vyplnte-jmeno-13', 'update', 'Vyplňte jméno'));
        }

        public function test_lock_follows_an_address_with_a_number(): void
        {
            $this->assertSame('kultura-2027', $this->recompute('seo:_#HEADLINE:0', 'Kultura 2027', 'kultura-2026-3', 'update', 'Kultura 2026'));
        }

        public function test_lock_new_address_skips_another_item(): void
        {
            self::$taken = ['kultura-2027' => [self::OTHER]];

            $this->assertSame('kultura-2027-2', $this->recompute('seo:_#HEADLINE:0', 'Kultura 2027', 'kultura-2026', 'update', 'Kultura 2026'));
        }

        public function test_lock_same_address_of_the_name_writes_nothing(): void
        {
            $this->assertSame('kultura-2026-2', $this->recompute('seo:_#HEADLINE:0', 'Kultura  2026!', 'kultura-2026-2', 'update', 'Kultura 2026'));
            $this->assertSame(0, RecordingDb::count('DELETE') + RecordingDb::count('INSERT'));
        }

        public function test_lock_address_typed_by_hand_stays(): void
        {
            $this->assertSame('kultura-LT26', $this->recompute('seo:_#HEADLINE:0', 'Kultura 2027', 'kultura-LT26', 'update', 'Kultura 2026'));
        }

        public function test_lock_cleared_name_keeps_the_address(): void
        {
            $this->assertSame('kultura-2026', $this->recompute('seo:_#HEADLINE:0', '', 'kultura-2026', 'update', 'Kultura 2026'));
        }

        public function test_lock_locked_item_keeps_the_address(): void
        {
            $this->assertSame('kultura-2026', $this->recompute('seo:_#HEADLINE:1', 'Kultura 2027', 'kultura-2026', 'update', 'Kultura 2026'));
        }

        public function test_lock_item_made_by_newitem_follows_only_the_first_real_name(): void
        {
            // the typical use from the help: {newitem} makes the item with a provisional headline
            $insert = 'seo:_#HEADLINE:{ifeq:{_#HEADLINE}:New article:0:1}';
            $this->assertSame('spring-planting-day', $this->recompute($insert, 'Spring Planting Day', 'new-article-3', 'update', 'New article'));
            $this->assertSame('spring-planting-day', $this->recompute($insert, 'Spring Planting Day 2027', 'spring-planting-day', 'update', 'Spring Planting Day'));
        }

        public function test_lock_is_asked_before_the_store(): void
        {
            // the store renames and locks at once - still renamed
            $this->assertSame('kultura-2027', $this->recompute('seo:_#HEADLINE:_#SEO_LOCK', 'Kultura 2027', 'kultura-2026', 'update', ['headline........' => 'Kultura 2026', 'switch..........' => '0'], ['switch..........' => '1']));
            // locked before, unlocked by the store - kept
            $this->assertSame('kultura-2026', $this->recompute('seo:_#HEADLINE:_#SEO_LOCK', 'Kultura 2027', 'kultura-2026', 'update', ['headline........' => 'Kultura 2026', 'switch..........' => '1'], ['switch..........' => '0']));
        }

        public function test_lock_empty_address_is_computed_even_when_locked(): void
        {
            $this->assertSame('kultura-2027', $this->recompute('seo:_#HEADLINE:1', 'Kultura 2027', '', 'update', 'Kultura 2026'));
        }

        public function test_lock_recompute_without_the_item_before_keeps_the_address(): void
        {
            $this->assertSame('kultura-2026', $this->recompute('seo:_#HEADLINE:0', 'Kultura 2027', 'kultura-2026'));
        }

        public function test_lock_insert_keeps_a_free_address(): void
        {
            $this->assertSame('kultura-2026', $this->recompute('seo:_#HEADLINE:0', 'Kultura 2027', 'kultura-2026', 'insert'));
        }

        public function test_lock_without_a_lock_the_address_never_follows(): void
        {
            $this->assertSame('kultura-2026', $this->recompute('seo:_#HEADLINE', 'Kultura 2027', 'kultura-2026', 'update', 'Kultura 2026'));
        }

        public function test_lock_address_changed_by_the_store_stays(): void
        {
            // the store renames and types an address which happens to be the one of the old name
            $this->assertSame('kultura-2026', $this->recompute('seo:_#HEADLINE:0', 'Kultura 2027', 'kultura-2026', 'update', ['headline........' => 'Kultura 2026', self::SEO => 'kultura-lt26']));
        }

        public function test_lock_own_address_is_no_conflict(): void
        {
            self::$taken = ['kultura-2026-2' => [self::ITEM]];

            $this->assertSame('kultura-2026-2', $this->recompute('seo:_#HEADLINE:0', 'Kultura 2026 2', 'kultura-2026', 'update', 'Kultura 2026'));
        }

        public static function updateModesProvider(): array
        {
            return ['update' => ['update'], 'overwrite' => ['overwrite'], 'add' => ['add']];
        }

        #[DataProvider('updateModesProvider')]
        public function test_lock_follows_in_every_update_mode(string $mode): void
        {
            $this->assertSame('kultura-2027', $this->recompute('seo:_#HEADLINE:0', 'Kultura 2027', 'kultura-2026', $mode, 'Kultura 2026'));
        }

        public function test_lock_is_not_asked_when_the_address_stays(): void
        {
            // a lock asking the database ({seoname} looks for the slices with an address field) - each time for
            // another slice, as the answer is kept for the request
            $lock = static fn(string $slice): string => 'seo:_#HEADLINE:{seoname:x:' . $slice . '}';
            $this->recompute($lock('f00df00df00df00df00df00df00df001'), 'Kultura 2027', 'kultura-lt26', 'update', 'Kultura 2026');
            $this->recompute($lock('f00df00df00df00df00df00df00df002'), 'Kultura  2026', 'kultura-2026', 'update', 'Kultura 2026');
            $this->assertSame([], preg_grep('/ FROM field WHERE/', RecordingDb::$log));

            $this->recompute($lock('f00df00df00df00df00df00df00df003'), 'Kultura 2027', 'kultura-2026', 'update', 'Kultura 2026');
            $this->assertNotSame([], preg_grep('/ FROM field WHERE/', RecordingDb::$log), 'the lock of a following address is asked');
        }

        public function test_lock_source_with_a_command_cached_per_item(): void
        {
            $this->assertSame('kultura-2027', $this->recompute('seo:{expand:_#HEADLINE}:0', 'Kultura 2027', 'kultura-2026', 'update', 'Kultura 2026'));
            $this->assertSame('kultura-2026', $this->recompute('seo:_#HEADLINE:{expand:_#SEO_LOCK}', 'Kultura 2027', 'kultura-2026', 'update', ['headline........' => 'Kultura 2026', 'switch..........' => '1'], ['switch..........' => '0']));
        }

        public function test_lock_before_the_store_does_not_reach_the_next_computed_field(): void
        {
            $computed = new AA_Field(self::fieldRow('text............', ['input_insert_func' => 'com:{expand:_#SEO_LOCK}']));
            $this->recompute('seo:_#HEADLINE:{expand:_#SEO_LOCK}', 'Kultura 2027', 'kultura-2026', 'update', ['headline........' => 'Kultura 2026', 'switch..........' => '1'], ['switch..........' => '0'], [$computed]);
            $rows = array_values(array_filter(RecordingDb::$content, static fn(array $r): bool => $r['field'] === 'text............'));
            $this->assertSame('0', (string) ($rows[0]['text'] ?? ''));
        }

        public function test_lock_source_in_brackets(): void
        {
            $this->assertSame('q-kultura-2027', $this->recompute('seo:q-{_#HEADLINE}:0', 'Kultura 2027', 'q-kultura-2026', 'update', 'Kultura 2026'));
            $this->assertSame('kultura-2027', $this->recompute('seo:{ifset:{_#HEADLINE}:{_#HEADLINE}:x}:{ifset:{_#SEO_LOCK}:1}', 'Kultura 2027', 'kultura-2026', 'update', 'Kultura 2026'));
            $this->assertSame('kultura-2026', $this->recompute('seo:{ifset:{_#HEADLINE}:{_#HEADLINE}:x}:{ifset:{_#SEO_LOCK}:1}', 'Kultura 2027', 'kultura-2026', 'update', ['headline........' => 'Kultura 2026', 'switch..........' => 'y']));
        }

        // ------------------------------------------------------------ AA_Inserter_Seo

        public static function definitionProvider(): array
        {
            return [
                'empty'                    => ['', ['_#HEADLINE', null]],
                'alias'                    => ['_#HEADLINE', ['_#HEADLINE', null]],
                'alias with a lock'        => ['_#HEADLINE:_#SEO_LOCK', ['_#HEADLINE', '_#SEO_LOCK']],
                'lock only'                => [':0', ['_#HEADLINE', '0']],
                'brackets are the source'  => ['{ifset:{_#HEADLINE}:{_#HEADLINE}:itm-{_#SITEM_ID}}', ['{ifset:{_#HEADLINE}:{_#HEADLINE}:itm-{_#SITEM_ID}}', null]],
                'lock in brackets'         => ['{ifset:{a}:b}:{ifset:{c}:1}', ['{ifset:{a}:b}', '{ifset:{c}:1}']],
                'escaped colon is source'  => ['a#:b', ['a#:b', null]],
                'lock keeps its colons'    => ['_#HEADLINE:a:b', ['_#HEADLINE', 'a:b']],
                'empty lock is no lock'    => ['_#HEADLINE: ', ['_#HEADLINE', null]],
            ];
        }

        #[DataProvider('definitionProvider')]
        public function test_definition_splits_the_source_and_the_lock(string $param, array $expected): void
        {
            $this->assertSame($expected, AA_Inserter_Seo::definition($param));
        }

        public static function followsProvider(): array
        {
            return [
                'made of the old name'        => ['kultura-2026', 'kultura-2026', 'kultura-2027', true],
                'with a number'               => ['kultura-2026-12', 'kultura-2026', 'kultura-2027', true],
                'same name'                   => ['kultura-2026', 'kultura-2026', 'kultura-2026', false],
                'typed by hand'               => ['kultura-lt26', 'kultura-2026', 'kultura-2027', false],
                'longer name, same start'     => ['kultura-2026-praha', 'kultura-2026', 'kultura-2027', false],
                'number not at the end'       => ['kultura-2026-2x', 'kultura-2026', 'kultura-2027', false],
                'name cleared'                => ['kultura-2026', 'kultura-2026', '', false],
                'no old name'                 => ['-2', '', 'kultura-2027', false],
                'a year typed by hand'        => ['kultura-2026', 'kultura', 'kultura-2027', false],
                'no -1 from {seoname}'        => ['kultura-1', 'kultura', 'kultura-2027', false],
                'three digits'                => ['kultura-123', 'kultura', 'kultura-2027', true],
            ];
        }

        #[DataProvider('followsProvider')]
        public function test_follows(string $stored, string $old_base, string $new_base, bool $follows): void
        {
            $this->assertSame($follows, AA_Inserter_Seo::follows($stored, $old_base, $new_base));
        }

        public static function lockedProvider(): array
        {
            return [
                'empty' => ['', false],
                'space' => [' ', false],
                'zero'  => ['0', false],
                'zero with spaces' => [" 0\n", false],
                'one'   => ['1', true],
                'text'  => ['zamceno', true],
                'zeros' => ['00', true],
            ];
        }

        #[DataProvider('lockedProvider')]
        public function test_locked(string $value, bool $locked): void
        {
            $this->assertSame($locked, AA_Inserter_Seo::locked($value));
        }
    }
}
