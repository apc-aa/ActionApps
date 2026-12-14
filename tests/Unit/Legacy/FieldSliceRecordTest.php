<?php

declare(strict_types=1);

/**
 * The fields a field slice defines (the "fieldslice" setting): AA_Fields keeps them as a small record
 * in the page cache and builds a field when it is asked for.
 *
 * Pins: a field read through the slice equals the one the AA_Field_Slicedef constructor builds of its
 * definition item (data with their types and order, widget, aliases); the order of the fields, a definition
 * replacing an own field or an earlier definition of the same number, a definition without a number; the
 * aliases, protected ids, names and safe fields of the slice; the record is plain data and comes back from
 * the cache as stored; only the field asked for is built.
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
        'CACHE_TTL'       => 600,
        'DEFAULT_LANG_INCLUDE' => 'en-utf8_news_lang.php',   // a field asked why it is not trimmed answers in a language
    ] as $k => $v) {
        if (!defined($k)) {
            define($k, $v);
        }
    }
}

namespace Tests\Unit\Legacy {

    use AA;
    use AA_Field;
    use AA_Field_Slicedef;
    use AA_Fields;
    use AA_Item;
    use AA_Items;
    use AA_Module;
    use AA_Slice;
    use Closure;
    use PHPUnit\Framework\TestCase;
    use Tests\Unit\Legacy\Fixtures\RecordingDb;
    use zids;

    final class FieldSliceRecordTest extends TestCase
    {
        // ids no other test uses - AA_Fields::factoryFor() keeps what it read for the process
        /** the slice whose fields FIELDSLICE defines */
        private const VALUES     = '5fa15fa15fa15fa15fa15fa15fa15fa1';
        private const FIELDSLICE = '5fa25fa25fa25fa25fa25fa25fa25fa2';

        // the definition items, in the order the field slice lists them
        private const PLAIN     = '5fb15fb15fb15fb15fb15fb15fb15fb1';   // number 7
        private const SELECT    = '5fb25fb25fb25fb25fb25fb25fb25fb2';   // number 8 - VALUES has its own text...........8 too
        private const PASSWORD  = '5fb35fb35fb35fb35fb35fb35fb35fb3';   // number 9
        private const TEXTAREA  = '5fb45fb45fb45fb45fb45fb45fb45fb4';   // number 10
        private const NO_NUMBER = '5fb55fb55fb55fb55fb55fb55fb55fb5';
        private const AGAIN     = '5fb65fb65fb65fb65fb65fb65fb65fb6';   // number 7 once more
        private const DEFINITIONS = [self::PLAIN, self::SELECT, self::PASSWORD, self::TEXTAREA, self::NO_NUMBER, self::AGAIN];

        /** the field id of each definition that has a number; AGAIN replaces PLAIN in its place */
        private const BUILT_OF = [
            'text...........7' => self::AGAIN,
            'text...........8' => self::SELECT,
            'text...........9' => self::PASSWORD,
            'text..........10' => self::TEXTAREA,
            ''                 => self::NO_NUMBER,
        ];

        /** @var string[] */
        private array $modules = [];

        public static function setUpBeforeClass(): void
        {
            require_once __DIR__ . '/fixtures/store_fixtures.php';
        }

        protected function setUp(): void
        {
            RecordingDb::reset();
            $GLOBALS['spareDBs'] = [new RecordingDb()];
            $GLOBALS['slice_info'] = $GLOBALS['vid'] = $GLOBALS['view_info'] = null;   // read by the SQL comment
            AA::Contentcache()->clear();
            AA_Items::singleton()->doInvalidate();
            foreach ([self::VALUES, self::FIELDSLICE] as $id) {
                $slice = new AA_Slice($id);
                Closure::bind(static function () use ($id, $slice): void {
                    AA_Module::$_modules[$id] = $slice;
                }, null, AA_Module::class)();
                $this->modules[] = $id;
            }
            // the settings as already read: VALUES names its field slice, FIELDSLICE has none
            $settings = new class (self::FIELDSLICE) {
                public function __construct(private string $fieldslice) {}

                public function getProperty(string $prop): ?string
                {
                    return $prop === 'fieldslice' ? $this->fieldslice : null;
                }
            };
            Closure::bind(static function () use ($settings): void {
                AA_Module::$_modules[FieldSliceRecordTest::VALUES]->moduleobject_setting     = $settings;
                AA_Module::$_modules[FieldSliceRecordTest::FIELDSLICE]->moduleobject_setting = null;
            }, null, AA_Module::class)();
            RecordingDb::$answer = self::answer(...);
            // the fields of an id are one object for the process - each test reads them anew
            Closure::bind(function (): void {
                $this->fields     = [];
                $this->aliases    = null;
                $this->loaded_all = false;
            }, AA_Slice::getOwnModule(self::VALUES)->getFields(), AA_Fields::class)();

            self::define(self::PLAIN, 1, ['source..........' => '7', 'headline........' => 'Inhabitants', 'text...........1' => 'I_7_____', 'text...........2' => '{text...........7}', 'text...........3' => 'IS7_____', 'text...........4' => '1-1 ( {_#I_7_____} )']);
            self::define(self::SELECT, 2, ['source..........' => '8', 'headline........' => 'Has a plan', 'text...........1' => 'I_8_____', 'text...........2' => '{text...........8}', 'text...........5' => 'sel', 'text...........6' => '{"const_arr":"{\"1\":\"Yes\",\"0\":\"No\"}"}', 'text...........7' => '1', 'text...........8' => 'number', 'text...........9' => 'Choose one', 'text..........10' => '0']);
            self::define(self::PASSWORD, 3, ['source..........' => '9', 'headline........' => 'Code', 'text...........5' => 'pwd', 'text..........11' => 'pwd:text..........77']);
            self::define(self::TEXTAREA, 4, ['source..........' => '10', 'headline........' => 'Note', 'text...........1' => 'I_10____', 'text...........5' => 'txt'], ['_#FLD_A__1' => GetAliasDef('f_t:<b>{_#FLD_TYPE}</b> _#FLD_NAME', 'headline........')]);
            self::define(self::NO_NUMBER, 5, ['headline........' => 'Not a field yet']);
            self::define(self::AGAIN, 6, ['source..........' => '7', 'headline........' => 'Inhabitants, the newer definition', 'text...........1' => 'I_7_____', 'text...........2' => '{text...........7}']);
        }

        protected function tearDown(): void
        {
            AA::Contentcache()->clear();
            AA_Items::singleton()->doInvalidate();
            $GLOBALS['spareDBs'] = [];
            unset($GLOBALS['slice_info'], $GLOBALS['vid'], $GLOBALS['view_info']);
            RecordingDb::reset();
            $ids = $this->modules;
            Closure::bind(static function () use ($ids): void {
                foreach ($ids as $id) {
                    unset(AA_Module::$_modules[$id]);
                }
            }, null, AA_Module::class)();
        }

        /** A definition item as the field slice would give it: read from the cache of items, with the
         *  aliases a field is built of (_#FLD_*), each showing one of its fields. */
        private static function define(string $id, int $short_id, array $values, array $aliases = []): void
        {
            $content = array_map(static fn(mixed $value): array => [['value' => $value, 'flag' => FLAG_HTML]], $values + [
                'unpacked_id.....' => $id,
                'short_id........' => $short_id,
                'u_slice_id......' => self::FIELDSLICE,
                'status_code.....' => 1,
                'publish_date....' => time() - 86400,
                'expiry_date.....' => time() + 86400,
            ]);
            $shown = [
                '_#FLD_NAME' => 'headline........',
                '_#FLD_AN_1' => 'text...........1',
                '_#FLD_AV_1' => 'text...........2',
                '_#FLD_AN_2' => 'text...........3',
                '_#FLD_AV_2' => 'text...........4',
                '_#FLD_TYPE' => 'text...........5',
                '_#FLD_PARM' => 'text...........6',
                '_#FLD_REQ_' => 'text...........7',
                '_#FLD_VALI' => 'text...........8',
                '_#FLD_HELP' => 'text...........9',
                '_#FLD_SHOW' => 'text..........10',
                '_#FLD_INS_' => 'text..........11',
                '_#FLD_ID__' => 'source..........',
            ];
            AA_Items::singleton()->_store(new AA_Item($content, array_map(static fn(string $field): array => GetAliasDef('f_1', $field), array_intersect_key($shown, array_flip(array_keys(array_filter($shown, static fn(string $field): bool => isset($values[$field])))))) + $aliases));
        }

        /** the rows the queries of the test read */
        private static function answer(string $q): array
        {
            if (str_contains($q, 'as itemid')) {   // all the definitions of the field slice
                return array_map(static fn(string $id): array => ['itemid' => pack_id($id)], self::DEFINITIONS);
            }
            if (str_contains($q, 'FROM `field`') && str_contains($q, '0x' . self::VALUES)) {   // the own fields of VALUES
                return [self::row('headline........'), self::row('password........', 'pwd:text...........2'), self::row('text...........8'), self::row('text...........2')];
            }
            return [];
        }

        /** a full `field` row */
        private static function row(string $id, string $insert = 'qte'): array
        {
            return ['id' => $id, 'name' => "own $id", 'input_insert_func' => $insert, 'text_stored' => 1, 'content_edit' => 0] + array_fill_keys(AA_Field::USED_FIELDS, '');
        }

        /** all the fields read - one asked for before that is looked up alone, another way */
        private static function fields(): AA_Fields
        {
            $fields = AA_Slice::getOwnModule(self::VALUES)->getFields();
            $fields->load();
            return $fields;
        }

        /** the field the constructor builds of the definition item */
        private static function constructed(string $definition): AA_Field_Slicedef
        {
            return new AA_Field_Slicedef(new zids($definition, 'l'), self::VALUES);
        }

        /** what a field is to the rest of AA: its data with their types and order, the widget, the aliases */
        private static function seen(AA_Field $field): array
        {
            return [
                'class'   => get_class($field),
                'data'    => iterator_to_array($field),
                'widget'  => Closure::bind(fn(): array => $this->widget_params, $field, AA_Field::class)(),
                'aliases' => $field->getAliases()->getArray(),
            ];
        }

        /** how many of the fields the field slice defines are built by now */
        private static function builtCount(AA_Fields $fields): int
        {
            return count(array_filter(Closure::bind(fn(): array => $this->fields, $fields, AA_Fields::class)(), static fn(mixed $field): bool => $field instanceof AA_Field_Slicedef));
        }

        public function test_constructor_readsTheDefinitionsOfTheTest(): void
        {
            $plain = self::constructed(self::PLAIN);
            self::assertSame('text...........7', $plain->getId());
            self::assertSame('Inhabitants', $plain->getName());
            self::assertSame(['_#I_7_____', '_#IS7_____'], array_keys($plain->getAliases()->getArray()));
            self::assertSame('f_t:{text...........7}', $plain->getAliases()->getArray()['_#I_7_____']['fce']);

            $select = self::constructed(self::SELECT);
            self::assertSame(['1' => 'Yes', '0' => 'No'], Closure::bind(fn(): array => $this->widget_params, $select, AA_Field::class)()['const_arr']);
            self::assertSame(1, $select->getProperty('required'));
            self::assertSame(0, $select->getProperty('input_show'));

            self::assertSame('pwd:text..........77', self::constructed(self::PASSWORD)->getProperty('input_insert_func'));
            self::assertSame('qte', self::constructed(self::TEXTAREA)->getProperty('input_insert_func'));   // a text area is not trimmed
            self::assertSame('f_t:<b>txt</b> Note', self::constructed(self::TEXTAREA)->getAliases()->getArray()['_#I_10____']['fce']);
            self::assertSame('', self::constructed(self::NO_NUMBER)->getId());
        }

        public function test_getPriorityArray_ownFieldsThenDefinitions_aDefinitionReplacesInPlace(): void
        {
            self::assertSame(['headline........', 'password........', 'text...........8', 'text...........2', 'text...........7', 'text...........9', 'text..........10', ''], self::fields()->getPriorityArray());
            self::assertCount(8, self::fields());
        }

        public function test_getField_definedByTheFieldSlice_isTheFieldTheConstructorBuilds(): void
        {
            foreach (self::BUILT_OF as $field_id => $definition) {
                if ($field_id === '') {
                    continue;   // no id to ask by - see the iteration
                }
                $field = self::fields()->getField($field_id);
                self::assertInstanceOf(AA_Field_Slicedef::class, $field, $field_id);
                self::assertEquals(self::constructed($definition), $field, $field_id);
                self::assertSame(self::seen(self::constructed($definition)), self::seen($field), $field_id);
            }
            self::assertSame('own headline........', self::fields()->getField('headline........')->getName());
            self::assertNull(self::fields()->getField('text.........123'));
            self::assertSame(self::fields()->getField('text...........7'), self::fields()->getField('text...........7'));   // one object
        }

        public function test_isField_getProperty(): void
        {
            self::assertTrue(self::fields()->isField('text...........9'));
            self::assertTrue(self::fields()->isField('headline........'));
            self::assertFalse(self::fields()->isField('text.........123'));
            self::assertSame('Has a plan', self::fields()->getProperty('text...........8', 'name'));
            self::assertSame('number', self::fields()->getProperty('text...........8', 'input_validate'));
            self::assertNull(self::fields()->getProperty('text.........123', 'name'));
        }

        public function test_iteration_givesEveryFieldAsTheConstructorBuildsIt(): void
        {
            $seen = [];
            foreach (self::fields() as $field_id => $field) {
                $seen[$field_id] = self::seen($field);
            }
            self::assertSame(self::fields()->getPriorityArray(), array_keys($seen));
            foreach (self::BUILT_OF as $field_id => $definition) {
                self::assertSame(self::seen(self::constructed($definition)), $seen[$field_id], "field '$field_id'");
            }
            self::assertSame('AA_Field', $seen['headline........']['class']);
        }

        public function test_aliases_ofTheSlice_listTheAliasesOfTheDefinitions(): void
        {
            $aliases = AA_Slice::getOwnModule(self::VALUES)->aliases();

            // in the order of the fields: text...........8 stands among the own ones
            $expected = [];
            foreach ([self::SELECT, self::AGAIN, self::PASSWORD, self::TEXTAREA, self::NO_NUMBER] as $definition) {
                $expected += self::constructed($definition)->getAliases()->getArray();
            }
            self::assertSame(['_#I_8_____', '_#I_7_____', '_#I_10____'], array_keys($expected));
            self::assertSame($expected, array_intersect_key($aliases, $expected));
            self::assertSame(array_keys($expected), array_values(array_filter(array_keys($aliases), static fn(string $alias): bool => str_starts_with($alias, '_#I_'))));
            self::assertArrayHasKey('_#ITEM_ID_', $aliases);
            self::assertArrayNotHasKey('_#IS7_____', $aliases);   // of the definition AGAIN replaced
        }

        public function test_protectedFieldIds_ownAndDefined_withTheCopiesOfPasswords(): void
        {
            $expected = ['password........' => true, 'text...........2' => true, 'text...........9' => true, 'text..........77' => true];

            self::assertEquals($expected, AA_Slice::getOwnModule(self::VALUES)->protectedFieldIds());
            self::assertEquals($expected, AA_Slice::protectedFieldIdsOf([self::VALUES])[self::VALUES]);
            self::assertEquals($expected, AA_Field::protectedIds(self::fields()));
        }

        public function test_names_and_safeFields(): void
        {
            self::assertSame([
                'headline........' => 'own headline........',
                'password........' => 'own password........',
                'text...........8' => 'Has a plan',
                'text...........2' => 'own text...........2',
                'text...........7' => 'Inhabitants, the newer definition',
                'text...........9' => 'Code',
                'text..........10' => 'Note',
                ''                 => '',
            ], self::fields()->getNameArray());
            self::assertSame([], self::fields()->getSafeFieldsArray());
        }

        public function test_record_isPlainData_andComesBackFromTheCacheAsStored(): void
        {
            $record = AA_Fields::fieldSliceRecord(self::FIELDSLICE, self::VALUES);

            self::assertSame(array_keys(self::BUILT_OF), array_keys($record['fields']));
            self::assertSame(['text...........9' => true, 'text..........77' => true], $record['protected']);
            array_walk_recursive($record, static function (mixed $value): void {
                self::assertIsScalar($value);
            });
            self::assertSame($record, unserialize(serialize($record)));
            // of the 40 columns of `field` only those the definition set
            self::assertSame(['id', 'slice_id', 'name', 'input_pri', 'search_pri', 'html_default', 'input_insert_func', 'input_show', 'text_stored'], array_keys($record['fields']['text...........7']['data']));
            self::assertSame([], $record['fields']['']['data']);
            self::assertLessThan(strlen(serialize(self::constructed(self::AGAIN))) / 2, strlen(serialize($record['fields']['text...........7'])));
        }

        public function test_fromStored_isTheFieldStoredWasTakenOf(): void
        {
            foreach (self::DEFINITIONS as $definition) {
                $field = self::constructed($definition);
                $back  = AA_Field_Slicedef::fromStored(unserialize(serialize($field->stored())));

                self::assertEquals($field, $back, $definition);
                self::assertSame(self::seen($field), self::seen($back), $definition);
                self::assertSame($field->getAliases()->getArray(), AA_Field_Slicedef::aliasArrayOf($field->stored()), $definition);
            }
        }

        /** a value the same as the empty one but for its type is a set one */
        public function test_fromStored_keepsTheTypesOfTheValues(): void
        {
            $field = self::constructed(self::PLAIN);
            Closure::bind(function (): void {
                $this->data['required']   = '0';
                $this->data['input_help'] = 0;
            }, $field, AA_Field::class)();

            self::assertSame(iterator_to_array($field), iterator_to_array(AA_Field_Slicedef::fromStored($field->stored())));
        }

        public function test_onlyTheFieldAskedFor_isBuilt(): void
        {
            $fields = self::fields();

            AA_Slice::getOwnModule(self::VALUES)->aliases();
            AA_Slice::getOwnModule(self::VALUES)->protectedFieldIds();
            $fields->getPriorityArray();
            $fields->isField('text.........123');
            self::assertSame(0, self::builtCount($fields));

            $fields->getField('text...........9');
            $fields->getProperty('text...........9', 'name');
            self::assertSame(1, self::builtCount($fields));

            $fields->getNameArray();
            self::assertSame(5, self::builtCount($fields));
        }
    }
}
