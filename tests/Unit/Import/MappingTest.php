<?php

declare(strict_types=1);

// The target slice (FakeSlice) and the transformations load include/locsess.php, which needs
// the constants include/config.php normally provides. Safe test values, defined first.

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

    /** a class named like a transformation that is none */
    final class AA_Transformation_NotOne {}
}

namespace Tests\Unit\Import {

    use AA\Import\Mapping;
    use AA\IO\Saver;
    use AA\IO\SourceRefused;
    use AA_Field;
    use AA_Transformation_Exactvalues;
    use AA_Transformation_Value;
    use AA_Value;
    use ItemContent;
    use Tests\Unit\IO\Fixtures\ArrayGrabber;
    use Tests\Unit\IO\Fixtures\RecordingSaver;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
    use PHPUnit\Framework\TestCase;
    use Tests\Unit\Legacy\Fixtures\FakeFields;
    use Tests\Unit\Legacy\Fixtures\FakeSlice;
    use Tests\Unit\Legacy\Fixtures\RecordingDb;

    /**
     * Each test in its own process: FakeSlice loads include/locsess.php, whose getDB() collides
     * with the stub tests/Unit/IO/DB loads when that directory runs first.
     */
    #[RunTestsInSeparateProcesses]
    final class MappingTest extends TestCase
    {
        private const SLICE = '5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a';

        /** fields of the target slice; the system ones are there so a refusal is not "no such field" */
        private const FIELDS = [
            'headline........', 'relation........', 'text...........1', 'text...........2',
            'publish_date....', 'status_code.....', 'posted_by.......', 'expiry_date.....', 'slice_id........',
            'password.......1',
        ];

        /** protected by its insert function, not by its name */
        private const TWO_FA = 'text...........3';

        /** the password of a reader: its insert function hashes what it gets */
        private const PASSWORD = 'password........';

        private FakeSlice $slice;

        protected function setUp(): void
        {
            // the warnings are locsess.php missing the web request and config of a real install
            set_error_handler(static fn() => true, E_WARNING | E_DEPRECATED);
            try {
                require_once __DIR__ . '/../Legacy/fixtures/store_fixtures.php';
            } finally {
                restore_error_handler();
            }
            // an unknown slice is looked up in the module table - an empty one here
            RecordingDb::reset();
            $GLOBALS['spareDBs'] = [new RecordingDb()];
            $this->slice = $slice = new FakeSlice(self::SLICE);
            $field = static fn(string $id, string $insert = 'qte') => new AA_Field([
                'id'                => $id,
                'slice_id'          => self::SLICE,
                'text_stored'       => 1,
                'in_item_tbl'       => '',
                'input_show_func'   => 'fld',
                'input_insert_func' => $insert,
                'input_validate'    => '',
                'content_edit'      => 0,
                'html_default'      => 0,
                'multiple'          => 0,
            ]);
            $fields   = array_map($field, self::FIELDS);
            $fields[] = $field(self::TWO_FA, '2fa');
            $fields[] = $field(self::PASSWORD, 'pwd');
            $slice->setFields(new FakeFields(self::SLICE, $fields));
        }

        protected function tearDown(): void
        {
            $GLOBALS['spareDBs'] = [];
            unset($GLOBALS['permission_uid'], $GLOBALS['permission_to']);
            RecordingDb::reset();
        }

        // ------------------------------------------------------------ helpers

        /** @return array{to:string, t:string, p:array<string, string>} a row copying column "key" */
        private static function column(string $to): array
        {
            return ['to' => $to, 't' => 'copyfield', 'p' => ['field2copy' => 'key']];
        }

        /** @return array{to:string, t:string, p:array<string, string>} */
        private static function row(string $to, string $content = 'x', string $t = 'value'): array
        {
            return ['to' => $to, 't' => $t, 'p' => ['new_content' => $content, 'new_flag' => 'h']];
        }

        private function assertRefused(string $reason, callable $call): void
        {
            try {
                $call();
                self::fail("SourceRefused($reason) expected");
            } catch (SourceRefused $e) {
                self::assertSame($reason, $e->reason);
            }
        }

        // ------------------------------------------------------------ forJob()

        public function test_forJob_paramTargetResolved(): void
        {
            $mapping = new Mapping([self::row('relation........', 'r'), self::row('param:fld', '{math:{index:hodnota}}')]);

            $t13s = $mapping->forJob(['fld' => 'text...........1', 'other' => 'headline........'], self::SLICE);

            self::assertSame(['relation........', 'text...........1'], array_keys($t13s));
            self::assertInstanceOf(AA_Transformation_Value::class, $t13s['text...........1']);
            self::assertSame('{math:{index:hodnota}}', $t13s['text...........1']->getParam('new_content'));
            self::assertSame('h', $t13s['text...........1']->getParam('new_flag'));
        }

        /** @return iterable<string, array{array<string, string>}> */
        public static function badParamTargets(): iterable
        {
            yield 'not a field of the slice' => [['fld' => 'text...........9']];
            yield 'not a field id at all'    => [['fld' => 'headline']];
            yield 'empty'                    => [['fld' => '']];
            yield 'parameter missing'        => [['other' => 'text...........1']];
        }

        /** @param array<string, string> $params */
        #[DataProvider('badParamTargets')]
        public function test_forJob_paramTargetNotAFieldRefused(array $params): void
        {
            $mapping = new Mapping([self::row('param:fld')]);

            $this->assertRefused('DEFINITION', static fn() => $mapping->forJob($params, self::SLICE));
        }

        /** @return iterable<string, array{string}> */
        public static function systemFields(): iterable
        {
            foreach (['status_code.....', 'posted_by.......', 'publish_date....', 'expiry_date.....', 'slice_id........'] as $id) {
                yield $id => [$id];
            }
        }

        /** the data of a stream must not pick fields the engine keeps in the item table */
        #[DataProvider('systemFields')]
        public function test_forJob_paramTargetSystemFieldRefused(string $field_id): void
        {
            $mapping = new Mapping([self::row('param:fld')]);

            $this->assertRefused('DEFINITION', static fn() => $mapping->forJob(['fld' => $field_id], self::SLICE));
        }

        /** a fixed target is chosen by the definition, not by the data - a system field is fine there */
        public function test_forJob_fixedSystemFieldAllowed(): void
        {
            $mapping = new Mapping([self::row('publish_date....', '{index:rok}')]);

            self::assertSame(['publish_date....'], array_keys($mapping->forJob([], self::SLICE)));
        }

        /** @return iterable<string, array{list<array{to:string, t:string, p:array<string, string>}>, array<string, string>}> */
        public static function duplicateTargets(): iterable
        {
            yield 'two fixed rows'          => [[self::row('headline........'), self::row('headline........')], []];
            yield 'parameter + fixed'       => [[self::row('text...........1'), self::row('param:fld')], ['fld' => 'text...........1']];
            yield 'two parameters, one field' => [[self::row('param:a'), self::row('param:b')], ['a' => 'text...........2', 'b' => 'text...........2']];
        }

        /**
         * @param list<array{to:string, t:string, p:array<string, string>}> $rows
         * @param array<string, string> $params
         */
        #[DataProvider('duplicateTargets')]
        public function test_forJob_duplicateTarget(array $rows, array $params): void
        {
            $mapping = new Mapping($rows);

            $this->assertRefused('DUPLICATE_TARGET', static fn() => $mapping->forJob($params, self::SLICE));
        }

        public function test_forJob_keepsRowOrder(): void
        {
            $mapping = new Mapping([
                self::row('text...........2'),
                self::row('param:fld'),
                self::row('headline........', 'x', 'exactvalues'),
                self::row('relation........'),
            ]);

            $t13s = $mapping->forJob(['fld' => 'text...........1'], self::SLICE);

            self::assertSame(['text...........2', 'text...........1', 'headline........', 'relation........'], array_keys($t13s));
            self::assertInstanceOf(AA_Transformation_Exactvalues::class, $t13s['headline........']);
        }

        /** a field deleted from the slice after the definition was saved stops the job, not each item */
        public function test_forJob_missingFixedFieldRefused(): void
        {
            $mapping = new Mapping([self::row('text...........9')]);

            $this->assertRefused('DEFINITION', static fn() => $mapping->forJob([], self::SLICE));
        }

        public function test_forJob_unknownTransformationRefused(): void
        {
            $mapping = new Mapping([self::row('headline........', 'x', 'nosuch')]);

            $this->assertRefused('DEFINITION', static fn() => $mapping->forJob([], self::SLICE));
        }

        public function test_forJob_unknownSliceRefused(): void
        {
            $mapping = new Mapping([self::row('headline........')]);

            $this->assertRefused('DEFINITION', static fn() => $mapping->forJob([], '6b6b6b6b6b6b6b6b6b6b6b6b6b6b6b6b'));
        }

        public function test_forJob_transformationNameIgnoresCase(): void
        {
            $mapping = new Mapping([self::row('headline........', 'x', 'Value')]);

            self::assertInstanceOf(AA_Transformation_Value::class, $mapping->forJob([], self::SLICE)['headline........']);
        }

        // ------------------------------------------------------------ problems()

        /** a run that stores nothing needs no key - anything else stops it too */
        public function test_runProblems_dryRunNeedsNoKey(): void
        {
            $unkeyed = new Mapping([self::row('relation........')]);
            $unknown = new Mapping([self::row('text...........9')]);

            self::assertSame(['NO_KEY'], $unkeyed->runProblems(self::SLICE, true));
            self::assertSame([], $unkeyed->runProblems(self::SLICE, false));
            self::assertSame([], (new Mapping([]))->runProblems(self::SLICE, false), 'a mapping that is not written yet');
            self::assertSame(['UNKNOWN_FIELD'], $unknown->runProblems(self::SLICE, false));
            self::assertTrue(Mapping::onlyKeyMissing($unkeyed->problems(self::SLICE)));
            self::assertFalse(Mapping::onlyKeyMissing($unknown->problems(self::SLICE)), 'another problem fails');
            self::assertFalse(Mapping::onlyKeyMissing(null), 'a mapping that cannot be read');
        }

        /** the columns copied as they are - each once, a name of digits as text; an expression names none */
        public function test_copiedColumns(): void
        {
            $copy    = static fn(string $to, string $column): array => ['to' => $to, 't' => 'copyfield', 'p' => ['field2copy' => $column]];
            $mapping = new Mapping([$copy('relation........', 'Code'), self::row('headline........', '{index:Name}'), $copy('publish_date....', '2024'), $copy('param:fld', 'Code'), ['t' => 'CopyField'] + $copy('text...........1', 'Note')], ['relation........']);

            self::assertSame(['Code', '2024', 'Note'], $mapping->copiedColumns(), 'the name of the transformation in any case');
            self::assertSame([], (new Mapping([]))->copiedColumns());
        }

        public function test_problems_none(): void
        {
            $mapping = new Mapping([self::row('relation........'), self::row('publish_date....'), self::row('param:fld')], ['relation........', 'publish_date....']);

            self::assertSame([], $mapping->problems(self::SLICE));
        }

        public function test_problems_unknownTransformation(): void
        {
            $mapping = new Mapping([self::row('headline........', 'x', 'nosuch'), self::row('relation........')], ['relation........']);

            self::assertSame(['UNKNOWN_TRANSFORMATION'], $mapping->problems(self::SLICE));
        }

        /** only a class the AA offers as a transformation may be built from the data */
        public function test_problems_classOutsideTransformationsIsUnknown(): void
        {
            // declared above with the right prefix, but not a transformation
            $mapping = new Mapping([self::row('headline........', 'x', 'notone'), self::row('relation........')], ['relation........']);

            self::assertSame(['UNKNOWN_TRANSFORMATION'], $mapping->problems(self::SLICE));
        }

        /** @return iterable<string, array{list<string>}> */
        public static function keyFieldsNotTargets(): iterable
        {
            yield 'not mapped at all'       => [['headline........']];
            yield 'reached only by a param' => [['text...........1']];
            yield 'one of two missing'      => [['relation........', 'headline........']];
        }

        /** @param list<string> $key_fields */
        #[DataProvider('keyFieldsNotTargets')]
        public function test_problems_keyFieldsNotTargets(array $key_fields): void
        {
            $mapping = new Mapping([self::row('relation........'), self::row('param:fld')], $key_fields);

            self::assertSame(['KEY_NOT_TARGET'], $mapping->problems(self::SLICE));
        }

        public function test_problems_missingFixedField(): void
        {
            $mapping = new Mapping([self::row('text...........9'), self::row('relation........')], ['relation........']);

            self::assertSame(['UNKNOWN_FIELD'], $mapping->problems(self::SLICE));
        }

        /** the refusal names the fields the slice lacks - a parameter target is resolved per job, not here */
        public function test_unknownFields_namedInTheText(): void
        {
            $mapping = new Mapping([self::row('text...........9'), self::row('nosuch..........'), self::row('text...........9'), self::row('relation........')], ['relation........']);

            self::assertSame(['UNKNOWN_FIELD' => ['text...........9', 'nosuch..........']], $mapping->problemFields(self::SLICE));
            self::assertSame([], $mapping->problemFields('ffffffffffffffffffffffffffffffff'), 'no slice: NO_SLICE says it');
            $many = new Mapping(array_map(static fn(int $i): array => self::row("nosuch.........$i"), range(1, 6)), ['nosuch.........1']);
            self::assertCount(5, $many->problemFields(self::SLICE)['UNKNOWN_FIELD'], 'a message names a few, the mapping shows all');

            $joined = Mapping::joinProblems(['UNKNOWN_FIELD', 'NO_KEY'], $mapping->problemFields(self::SLICE));
            self::assertSame(['UNKNOWN_FIELD', 'NO_KEY'], Mapping::splitProblems($joined));
            self::assertStringContainsString('The mapping fills a field the slice does not have: text...........9, nosuch........... (UNKNOWN_FIELD)', Mapping::problemsText($joined));
            self::assertSame(Mapping::problemText('UNKNOWN_FIELD') . ' (UNKNOWN_FIELD)', Mapping::problemsText('UNKNOWN_FIELD'), 'a refusal without the names');
            self::assertSame(['NO_KEY'], Mapping::splitProblems(Mapping::joinProblems(['NO_KEY'], ['UNKNOWN_FIELD' => ['a, NO_SLICE | "x"']])), 'a name never reads as a code');
        }

        /** the refusal names the key field no row fills */
        public function test_keyNotTarget_namedInTheText(): void
        {
            $mapping = new Mapping([self::row('relation........')], ['relation........', 'headline........']);

            self::assertSame(['KEY_NOT_TARGET'], $mapping->problems(self::SLICE));
            self::assertSame(['KEY_NOT_TARGET' => ['headline........']], $mapping->problemFields(self::SLICE));
            self::assertSame('The mapping does not fill the key field headline......... (KEY_NOT_TARGET)', Mapping::problemsText(Mapping::joinProblems($mapping->problems(self::SLICE), $mapping->problemFields(self::SLICE))));
            self::assertSame('The mapping does not fill the key fields a, b.', Mapping::problemText('KEY_NOT_TARGET', ['a', 'b']));
        }

        /** a key field filled by an empty fixed text: the Saver skips an item with an empty part of its key,
         *  so no run would store anything - said when the mapping is saved, not after the first run */
        public function test_keyEmpty_fixedTextOfAKeyField(): void
        {
            $text    = static fn(string $to, string $content): array => ['to' => $to, 't' => 'exactvalues', 'p' => ['new_content' => $content]];
            $mapping = new Mapping([self::row('relation........'), $text('headline........', " \n")], ['relation........', 'headline........']);

            self::assertSame(['KEY_EMPTY'], $mapping->problems(self::SLICE));
            self::assertSame(['KEY_EMPTY' => ['headline........']], $mapping->problemFields(self::SLICE));
            self::assertStringContainsString('(headline........), so the key of every item would be empty', Mapping::problemsText(Mapping::joinProblems($mapping->problems(self::SLICE), $mapping->problemFields(self::SLICE))));
            self::assertSame([], $mapping->runProblems(self::SLICE, false), 'not in the way of a check of the source or a dry run - it says so at every item');
            self::assertSame(['KEY_EMPTY'], $mapping->runProblems(self::SLICE, true));
            // nothing but its delimiter, an empty expression, an empty expression of more values
            foreach ([['exactvalues', ['new_content' => ' ,, ', 'delimiter' => ',']], ['value', ['new_flag' => 't', 'new_content' => ' ']], ['parsemulti', ['new_flag' => 't', 'source' => '', 'delimiter' => ',']]] as [$t, $p]) {
                $empty = new Mapping([self::row('relation........'), ['to' => 'headline........', 't' => $t, 'p' => $p]], ['relation........', 'headline........']);
                self::assertSame(['KEY_EMPTY'], $empty->problems(self::SLICE), $t);
            }
            self::assertSame([], (new Mapping([self::row('relation........'), ['to' => 'headline........', 't' => 'exactvalues', 'p' => ['new_content' => 'a,b', 'delimiter' => ',']]], ['relation........', 'headline........']))->problems(self::SLICE));

            self::assertSame([], (new Mapping([self::row('relation........'), $text('headline........', '')], ['relation........']))->problems(self::SLICE), 'an empty text outside the key is a value');
            self::assertSame([], (new Mapping([self::row('relation........'), $text('headline........', 'x')], ['relation........', 'headline........']))->problems(self::SLICE));
        }

        public function test_problems_duplicateFixedTarget(): void
        {
            $mapping = new Mapping([self::row('relation........'), self::row('relation........')], ['relation........']);

            self::assertSame(['DUPLICATE_TARGET'], $mapping->problems(self::SLICE));
        }

        public function test_problems_unknownSlice(): void
        {
            $mapping = new Mapping([self::row('relation........')]);

            self::assertSame(['NO_SLICE'], $mapping->problems('6b6b6b6b6b6b6b6b6b6b6b6b6b6b6b6b'));
        }

        /** @return iterable<string, array{string, array<string, string>}> */
        public static function allowedTransformations(): iterable
        {
            yield 'value'       => ['value', ['new_flag' => 'h', 'new_content' => 'x']];
            yield 'exactvalues' => ['exactvalues', ['new_content' => 'x']];
            yield 'addvalue'    => ['addvalue', ['new_content' => 'x']];
            yield 'parsemulti'  => ['parsemulti', ['new_flag' => 'h', 'source' => 'x', 'delimiter' => ',']];
            yield 'setflag'     => ['setflag', ['new_flag' => 'h']];
            yield 'replace'     => ['replace', ['searchpattern' => 'a', 'replacestring' => 'b']];
            yield 'copyfield'   => ['copyfield', ['field2copy' => 'headline........']];
            yield 'copyfield, more values as HTML'   => ['copyfield', ['field2copy' => 'headline........', 'delimiter' => ',', 'new_flag' => 'h']];
            yield 'exactvalues, more values as HTML' => ['exactvalues', ['new_content' => 'x,y', 'delimiter' => ',', 'new_flag' => 'h']];
        }

        /** @param array<string, string> $p */
        #[DataProvider('allowedTransformations')]
        public function test_forJob_allowedTransformationBuilt(string $t, array $p): void
        {
            $mapping = new Mapping([['to' => 'relation........', 't' => $t, 'p' => $p]], ['relation........']);

            self::assertSame([], $mapping->problems(self::SLICE));
            $built = $mapping->forJob([], self::SLICE)['relation........'];
            self::assertStringEndsWith('_' . $t, strtolower($built::class));
            // the optional parameters reach the transformation
            self::assertSame($p['delimiter'] ?? '', $built->delimiter ?? '');
        }

        /** @return iterable<string, array{string}> */
        public static function notAllowedTransformations(): iterable
        {
            // existing AA transformations: the first two evaluate source data as AA expressions,
            // recompute returns true where the Saver expects a value
            foreach (['translate', 'regexpreplace', 'recompute'] as $t) {
                yield $t => [$t];
            }
        }

        #[DataProvider('notAllowedTransformations')]
        public function test_problems_notAllowedTransformation(string $t): void
        {
            $mapping = new Mapping([['to' => 'relation........', 't' => $t, 'p' => ['new_flag' => 'h', 'translation' => 'a:b', 'searchpattern' => 'a', 'replacestring' => 'b', 'unalias' => '1']]], ['relation........']);

            self::assertSame(['UNKNOWN_TRANSFORMATION'], $mapping->problems(self::SLICE));
            $this->assertRefused('DEFINITION', static fn() => $mapping->forJob([], self::SLICE));
        }

        /** @return iterable<string, array{string, array<string, string>}> */
        public static function missingParameters(): iterable
        {
            yield 'value without flag'          => ['value', ['new_content' => 'x']];
            yield 'parsemulti without delimiter' => ['parsemulti', ['new_flag' => 'h', 'source' => 'x']];
            yield 'copyfield without any'       => ['copyfield', []];
            yield 'replace, other name'         => ['replace', ['searchpattern' => 'a', 'replace' => 'b']];
            yield 'parsemulti, empty delimiter' => ['parsemulti', ['new_flag' => 'h', 'source' => 'x', 'delimiter' => '']];
        }

        /**
         * the constructors read these without a default - a missing one would be a PHP warning per job
         * @param array<string, string> $p
         */
        #[DataProvider('missingParameters')]
        public function test_problems_missingParameter(string $t, array $p): void
        {
            $mapping = new Mapping([['to' => 'relation........', 't' => $t, 'p' => $p]], ['relation........']);

            self::assertSame(['BAD_PARAMS'], $mapping->problems(self::SLICE));
            $this->assertRefused('DEFINITION', static fn() => $mapping->forJob([], self::SLICE));
        }

        /** @return iterable<string, array{string}> */
        public static function protectedFields(): iterable
        {
            yield 'password field' => ['password.......1'];
            yield '2FA secret'     => [self::TWO_FA];
        }

        #[DataProvider('protectedFields')]
        public function test_forJob_paramTargetProtectedRefused(string $field_id): void
        {
            $mapping = new Mapping([self::row('param:fld')]);

            $this->assertRefused('DEFINITION', static fn() => $mapping->forJob(['fld' => $field_id], self::SLICE));
        }

        #[DataProvider('protectedFields')]
        public function test_problems_protectedFixedTarget(string $field_id): void
        {
            $mapping = new Mapping([self::row($field_id), self::row('relation........')], ['relation........']);

            self::assertSame(['PROTECTED_FIELD'], $mapping->problems(self::SLICE));
            $this->assertRefused('DEFINITION', static fn() => $mapping->forJob([], self::SLICE));
        }

        // ------------------------------------------------------------ passwords of readers

        /** @param array<string, string> $p  @return array{to:string, t:string, p:array<string, string>} the column "pw" into the password */
        private static function password(array $p = []): array
        {
            return ['to' => self::PASSWORD, 't' => 'copyfield', 'p' => ['field2copy' => 'pw'] + $p];
        }

        public function test_password_userWithoutTheRight_isProtectedField(): void
        {
            $mapping = new Mapping([self::column('relation........'), self::password()], ['relation........']);

            self::assertSame(['PROTECTED_FIELD'], $mapping->problems(self::SLICE));
            self::assertSame(['PROTECTED_FIELD'], $mapping->runProblems(self::SLICE, true));
            $this->assertRefused('DEFINITION', static fn() => $mapping->forJob([], self::SLICE));
        }

        public function test_password_allowedUser_offeredAndNotHidden(): void
        {
            $mapping = new Mapping([self::column('relation........'), self::password(['new_flag' => 'h'])], ['relation........']);

            self::assertSame([], $mapping->problems(self::SLICE, true));
            self::assertSame([], $mapping->runProblems(self::SLICE, true, true));
            self::assertSame([], $mapping->problemFields(self::SLICE, true));
            $t13s = $mapping->forJob([], self::SLICE, true);
            self::assertInstanceOf(\AA_Transformation_CopyField::class, $t13s[self::PASSWORD]);
            self::assertSame('pw', $t13s[self::PASSWORD]->field2copy);
        }

        /** @return iterable<string, array{array{to:string, t:string, p:array<string, string>}, list<string>}> a row and the key besides relation */
        public static function passwordRowsRefused(): iterable
        {
            yield 'fixed text'    => [['to' => self::PASSWORD, 't' => 'exactvalues', 'p' => ['new_content' => 'heslo']], []];
            yield 'expression'    => [self::row(self::PASSWORD, '{index:pw}'), []];
            yield 'split column'  => [self::password(['delimiter' => ',']), []];
            yield 'the key'       => [self::password(), [self::PASSWORD]];
        }

        /** only a column, as it is: a fixed text would give every reader one password, a split value more hashes, a key never matches a hash
         *  @param array{to:string, t:string, p:array<string, string>} $row  @param list<string> $keys */
        #[DataProvider('passwordRowsRefused')]
        public function test_password_fixedText_isRefused(array $row, array $keys): void
        {
            $mapping = new Mapping([self::column('relation........'), $row], ['relation........', ...$keys]);

            self::assertSame(['PASSWORD_ROW'], $mapping->problems(self::SLICE, true));
            $this->assertRefused('DEFINITION', static fn() => $mapping->forJob([], self::SLICE, true));
            self::assertSame(['PROTECTED_FIELD'], $mapping->problems(self::SLICE), 'without the right the field is not to be filled at all');
        }

        /** any row into the password makes the mapping the feeding right's - also one the form refuses */
        public function test_fillsPassword_anyRowIntoThePassword(): void
        {
            self::assertFalse((new Mapping([self::column('relation........')], ['relation........']))->fillsPassword(self::SLICE));
            self::assertTrue((new Mapping([self::column('relation........'), self::password()], ['relation........']))->fillsPassword(self::SLICE));
            self::assertTrue((new Mapping([self::column('relation........'), self::row(self::PASSWORD, '{index:pw}')], ['relation........']))->fillsPassword(self::SLICE));
            self::assertFalse((new Mapping([self::column('relation........'), self::column('param:fld')], ['relation........']))->fillsPassword(self::SLICE), 'a field the data name is never a password');
        }

        /** the right is to fill a hashed password from a column - nothing else protected, and no field named by the data */
        #[DataProvider('protectedFields')]
        public function test_password_allowedUser_otherProtectedFieldsStayRefused(string $field_id): void
        {
            $fixed = new Mapping([self::column('relation........'), self::column($field_id)], ['relation........']);
            $param = new Mapping([self::column('relation........'), self::column('param:fld')], ['relation........']);

            self::assertSame(['PROTECTED_FIELD'], $fixed->problems(self::SLICE, true));
            $this->assertRefused('DEFINITION', static fn() => $fixed->forJob([], self::SLICE, true));
            $this->assertRefused('DEFINITION', static fn() => $param->forJob(['fld' => self::PASSWORD], self::SLICE, true));
        }

        /** @return iterable<string, array{string, list<string>}> "insert" without a key is keyless() */
        public static function storeModesWithoutKey(): iterable
        {
            yield 'update/insert' => ['update/insert', ['NO_KEY']];
            yield 'update'        => ['update', ['NO_KEY']];
        }

        /** @param list<string> $expected */
        #[DataProvider('storeModesWithoutKey')]
        public function test_problems_noKey(string $store_mode, array $expected): void
        {
            $mapping = new Mapping([self::row('relation........')], [], $store_mode);

            self::assertSame($expected, $mapping->problems(self::SLICE));
        }

        public function test_idMode_keyFieldsAsSaverReadsThem(): void
        {
            $mapping = new Mapping([self::row('relation........')], ['relation........', 'publish_date....'], 'update');

            self::assertSame('["relation........","publish_date...."]', $mapping->idMode());
        }

        /** no key and "insert" is a choice of its own: every item of the source a new item */
        public function test_problems_keylessInsert_isFine(): void
        {
            $keyless = new Mapping([self::row('relation........')], [], 'insert');

            self::assertSame([], $keyless->problems(self::SLICE));
            self::assertSame([], $keyless->runProblems(self::SLICE, true));
            self::assertTrue($keyless->keyless());
            self::assertFalse((new Mapping([self::row('relation........')], [], 'update/insert'))->keyless(), 'a mapping not written yet');
            self::assertFalse((new Mapping([self::row('relation........')], ['relation........'], 'insert'))->keyless());
        }

        public function test_idMode_keyless_isRow(): void
        {
            self::assertSame(Saver::ID_ROW, (new Mapping([self::row('relation........')], [], 'insert'))->idMode());
        }

        /** the item id from a column replaces the key fields - both would be two keys that may disagree */
        public function test_problems_idColumnAndKeyFields_isRefused(): void
        {
            $this->assertRefused('DEFINITION', static fn() => new Mapping([self::row('relation........')], ['relation........'], 'update/insert', idColumn: 'Item ID'));
            $this->assertRefused('DEFINITION', static fn() => new Mapping([self::row('relation........')], [], 'update/insert', idColumn: "Item\xFF"));
        }

        /** the item id from a column is the key: no key fields, any store mode - "insert" too, which
         *  without it would add every row */
        public function test_idMode_idColumn_isItem(): void
        {
            foreach (Mapping::STORE_MODES as $mode) {
                $mapping = new Mapping([self::row('relation........')], [], $mode, idColumn: 'Item ID (unpacked_id.....)');

                self::assertSame(Saver::ID_ITEM, $mapping->idMode(), $mode);
                self::assertSame([], $mapping->problems(self::SLICE), $mode);
                self::assertFalse($mapping->keyless(), $mode);
                self::assertSame(['Item ID (unpacked_id.....)'], $mapping->copiedColumns(), 'the check of the source looks for the column');
            }
            self::assertSame('', (new Mapping([self::row('relation........')], ['relation........']))->idColumn);
        }

        public function test_constructor_unknownUpdateMode_isRefused(): void
        {
            $this->assertRefused('DEFINITION', static fn() => new Mapping([self::row('relation........')], ['relation........'], updateMode: 'insert'));
            $this->assertRefused('DEFINITION', static fn() => new Mapping([self::row('relation........')], ['relation........'], updateMode: 'Overwrite'));
        }

        /** "update" is what a mapping without the mode does - stored as none, so a form saved unchanged keeps its mapping */
        public function test_constructor_updateMode_updateIsNone(): void
        {
            self::assertSame('', (new Mapping([self::row('relation........')], ['relation........']))->updateMode);
            self::assertSame('', (new Mapping([self::row('relation........')], ['relation........'], updateMode: 'update'))->updateMode);
            foreach (['update_filled', 'add', 'overwrite'] as $mode) {
                self::assertSame($mode, (new Mapping([self::row('relation........')], ['relation........'], updateMode: $mode))->updateMode);
            }
            self::assertSame(['update', 'update_filled', 'add', 'overwrite'], Mapping::UPDATE_MODES);
        }

        /** silent is off unless asked for - as every mapping before the switch */
        public function test_constructor_silent_offByDefault(): void
        {
            self::assertFalse((new Mapping([self::row('relation........')], ['relation........']))->silent);
            self::assertTrue((new Mapping([self::row('relation........')], ['relation........'], silent: true))->silent);
        }

        // ------------------------------------------------------------ hasExpression()

        /** what the form makes of a column - also with HTML or a delimiter - and of a fixed text is no expression */
        public function test_hasExpression_generatedIndex_isNot(): void
        {
            $rows = [
                ['to' => 'headline........', 't' => 'copyfield', 'p' => ['field2copy' => 'Title']],
                ['to' => 'text...........1', 't' => 'copyfield', 'p' => ['field2copy' => 'Body', 'new_flag' => 'h']],
                ['to' => 'text...........2', 't' => 'CopyField', 'p' => ['field2copy' => 'Tags', 'delimiter' => ',']],
                ['to' => 'relation........', 't' => 'exactvalues', 'p' => ['new_content' => '{date:Y}', 'delimiter' => ';']],
            ];

            self::assertFalse((new Mapping($rows, ['headline........']))->hasExpression());
            self::assertFalse((new Mapping($rows, [], 'insert'))->hasExpression(), 'keyless');
            self::assertFalse((new Mapping($rows, [], 'update', idColumn: 'id', updateMode: 'overwrite', silent: true))->hasExpression(), 'the plain choices');
            self::assertFalse((new Mapping([]))->hasExpression());
        }

        public function test_hasExpression_otherExpression_is(): void
        {
            foreach ([
                'value'      => ['new_flag' => 'h', 'new_content' => '{index:Title}'],
                'parsemulti' => ['new_flag' => 'h', 'source' => '{index:Tags}', 'delimiter' => ','],
                'addvalue'   => ['new_content' => 'x'],
                'setflag'    => ['new_flag' => 'h'],
                'replace'    => ['searchpattern' => 'a', 'replacestring' => 'b'],
            ] as $t => $p) {
                $rows = [self::column('relation........'), ['to' => 'headline........', 't' => $t, 'p' => $p]];
                self::assertTrue((new Mapping($rows, ['relation........']))->hasExpression(), $t);
            }
        }

        public function test_hasExpression_filterOrValidate_is(): void
        {
            $rows = [self::column('relation........')];

            self::assertTrue((new Mapping($rows, ['relation........'], validate: ['{ids:x}']))->hasExpression(), 'validation');
            self::assertTrue((new Mapping($rows, ['relation........'], filter: '{index:x}'))->hasExpression(), 'filter');
            self::assertTrue((new Mapping($rows, ['relation........'], afterStream: '{recompute:y}'))->hasExpression(), 'after a stream');
        }

        /** "[]" would let the Saver match any item of the slice */
        public function test_idMode_withoutKeyRefused(): void
        {
            $this->assertRefused('DEFINITION', static fn() => (new Mapping([self::row('relation........')]))->idMode());
        }

        /** the key reaches the Saver's lookup: an existing item is updated, not duplicated */
        public function test_idMode_drivesSaverLookup(): void
        {
            require_once __DIR__ . '/../IO/fixtures/ArrayGrabber.php';
            require_once __DIR__ . '/../IO/fixtures/RecordingSaver.php';
            $GLOBALS['permission_uid'] = '';
            $GLOBALS['permission_to']  = ['aa' => [AA_ID => ''], 'slice' => [self::SLICE => PS_EDIT_ALL_ITEMS]];
            $source = new ItemContent();
            $source->setItemID('1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a');
            $source->setAaValue('relation........', new AA_Value('from the source'));
            $mapping = new Mapping([['to' => 'relation........', 't' => 'exactvalues', 'p' => ['new_content' => 'known']]], ['relation........']);

            $saver = new RecordingSaver(new ArrayGrabber([$source]), $mapping->forJob([], self::SLICE), self::SLICE, $mapping->storeMode, $mapping->idMode());
            $saver->existing = ['known' => '3a3a3a3a3a3a3a3a3a3a3a3a3a3a3a3a'];
            $saver->run();

            self::assertSame([['known']], $saver->lookups);
            self::assertSame(['3a3a3a3a3a3a3a3a3a3a3a3a3a3a3a3a'], $saver->storedIds());
        }

        public function test_problems_sliceInTrash(): void
        {
            $this->slice->deleted = true;
            $mapping = new Mapping([self::row('relation........')]);

            self::assertSame(['NO_SLICE'], $mapping->problems(self::SLICE));
            $this->assertRefused('DEFINITION', static fn() => $mapping->forJob([], self::SLICE));
        }

        public function test_problems_eachCodeOnce(): void
        {
            $mapping = new Mapping([self::row('text...........8', 'x', 'nosuch'), self::row('text...........9', 'x', 'nosuch2')], ['headline........']);

            self::assertSame(['UNKNOWN_TRANSFORMATION', 'UNKNOWN_FIELD', 'KEY_NOT_TARGET'], $mapping->problems(self::SLICE));
        }

        public function test_problemText_ownWordsForEachCode(): void
        {
            $codes = ['NO_SLICE', 'UNKNOWN_TRANSFORMATION', 'BAD_PARAMS', 'UNKNOWN_FIELD', 'PROTECTED_FIELD', 'PASSWORD_ROW', 'DUPLICATE_TARGET', 'NO_KEY', 'KEY_NOT_TARGET', 'KEY_EMPTY'];

            $texts = array_map(Mapping::problemText(...), $codes);

            self::assertNotContains(Mapping::problemText('NOT_A_CODE'), $texts);
            self::assertCount(count($codes), array_unique($texts));
        }

        // ------------------------------------------------------------ fromJson(), toJson(), constructor

        /** @return iterable<string, array{string}> */
        public static function invalidJson(): iterable
        {
            $row = '{"to":"headline........","t":"value","p":{"new_content":"x"}}';
            yield 'not JSON'             => ['{"rows":['];
            yield 'empty'                => [''];
            yield 'a list'               => ['[' . $row . ']'];
            yield 'a string'             => ['"rows"'];
            yield 'no rows'              => ['{}'];
            yield 'other top key'        => ['{"rows":[],"key_fields":[]}'];
            yield 'rows an object'       => ['{"rows":{"a":' . $row . '}}'];
            yield 'row a string'         => ['{"rows":["headline........"]}'];
            yield 'row without to'       => ['{"rows":[{"t":"value","p":{}}]}'];
            yield 'row without t'        => ['{"rows":[{"to":"headline........","p":{}}]}'];
            yield 'row with other key'   => ['{"rows":[{"to":"headline........","t":"value","p":{},"x":"1"}]}'];
            yield 'to not a field id'    => ['{"rows":[{"to":"headline","t":"value","p":{}}]}'];
            yield 'to a number'          => ['{"rows":[{"to":5,"t":"value","p":{}}]}'];
            yield 'param name bad'       => ['{"rows":[{"to":"param:Fld","t":"value","p":{}}]}'];
            yield 'param name empty'     => ['{"rows":[{"to":"param:","t":"value","p":{}}]}'];
            yield 't with namespace'     => ['{"rows":[{"to":"headline........","t":"AA\\\\IO\\\\Saver","p":{}}]}'];
            yield 't empty'              => ['{"rows":[{"to":"headline........","t":"","p":{}}]}'];
            yield 't an array'           => ['{"rows":[{"to":"headline........","t":["value"],"p":{}}]}'];
            yield 'p a list'             => ['{"rows":[{"to":"headline........","t":"value","p":["x"]}]}'];
            yield 'p a string'           => ['{"rows":[{"to":"headline........","t":"value","p":"x"}]}'];
            yield 'p value a number'     => ['{"rows":[{"to":"headline........","t":"value","p":{"new_content":1}}]}'];
            yield 'p value null'         => ['{"rows":[{"to":"headline........","t":"value","p":{"new_content":null}}]}'];
            yield 'p value an array'     => ['{"rows":[{"to":"headline........","t":"value","p":{"new_content":["x"]}}]}'];
            yield 'p key bad'            => ['{"rows":[{"to":"headline........","t":"value","p":{"New content":"x"}}]}'];
            yield 'p value an object'    => ['{"rows":[{"to":"headline........","t":"value","p":{"a":{"b":"c"}}}]}'];
            yield 'too big'              => ['{"rows":[{"to":"headline........","t":"value","p":{"new_content":"' . str_repeat('x', 70000) . '"}}]}'];
            yield 'too many rows'        => ['{"rows":[' . implode(',', array_fill(0, 201, $row)) . ']}'];
        }

        #[DataProvider('invalidJson')]
        public function test_fromJson_invalid(string $json): void
        {
            $this->assertRefused('DEFINITION', static fn() => Mapping::fromJson($json));
        }

        public function test_toJson_roundTrip(): void
        {
            $mapping = new Mapping([
                self::row('relation........', '{ids:…}'),
                ['to' => 'param:fld', 't' => 'setflag', 'p' => []],
                self::row('headline........', "\"quoted\"\nnext line / slash"),
            ], ['relation........'], 'insert', ['{index:x}'], '{recompute:{index:itemID}}');

            $json  = $mapping->toJson();
            $again = Mapping::fromJson($json);

            self::assertSame($mapping->rows, $again->rows);
            self::assertSame($json, $again->toJson());
            // the other properties of the definition are stored apart
            self::assertSame(['rows'], array_keys(json_decode($json, true)));
            self::assertStringContainsString('"p":{}', $json, 'empty parameters stay an object');
        }

        public function test_toJson_nonAsciiStoredAsAscii(): void
        {
            $mapping = new Mapping([self::row('headline........', '{index:název} 😀')]);

            $json = $mapping->toJson();

            self::assertMatchesRegularExpression('/^[\x20-\x7e]*\z/', $json, 'only printable ASCII');
            self::assertSame($mapping->rows, Mapping::fromJson($json)->rows);
        }

        public function test_fromJson_missingParametersAreEmpty(): void
        {
            $mapping = Mapping::fromJson('{"rows":[{"to":"param:fld","t":"setflag"}]}');

            self::assertSame([['to' => 'param:fld', 't' => 'setflag', 'p' => []]], $mapping->rows);
        }

        public function test_construct_defaults(): void
        {
            $mapping = new Mapping([]);

            self::assertSame([], $mapping->keyFields);
            self::assertSame('update/insert', $mapping->storeMode);
            self::assertSame([], $mapping->validate);
            self::assertSame('', $mapping->afterStream);
        }

        /** @return iterable<string, array{0: array<mixed>, 1: list<string>, 2: string, 3?: array<mixed>}> */
        public static function invalidConstruction(): iterable
        {
            yield 'store mode overwrite'   => [[], [], 'overwrite'];
            yield 'store mode unknown'     => [[], [], 'by_grabber'];
            yield 'store mode keyless'     => [[], ['relation........'], 'insert_if_new'];
            yield 'key field not an id'    => [[], ['relation'], 'update/insert'];
            yield 'key field twice'        => [[], ['relation........', 'relation........'], 'update/insert'];
            yield 'row target bad'         => [[['to' => 'param:a-b', 't' => 'value', 'p' => []]], [], 'update/insert'];
            yield 'row parameter not text' => [[['to' => 'param:a', 't' => 'value', 'p' => ['x' => 1]]], [], 'update/insert'];
            yield 'row without parameters' => [[['to' => 'param:a', 't' => 'value']], [], 'update/insert'];
            yield 'rows not a list'        => [['a' => ['to' => 'param:a', 't' => 'value', 'p' => []]], [], 'update/insert'];
            yield 'row with other key'     => [[['to' => 'param:a', 't' => 'value', 'p' => [], 'x' => '1']], [], 'update/insert'];
            yield 'parameter not UTF-8'    => [[['to' => 'param:a', 't' => 'value', 'p' => ['new_content' => "caf\xE9"]]], [], 'update/insert'];
            yield 'validation not text'    => [[], [], 'update/insert', ['{x}', 1]];
        }

        /**
         * the class is built by sources in code as well, so the code gets the same checks as the JSON
         * @param array<mixed> $rows
         * @param list<string> $key_fields
         * @param array<mixed> $validate
         */
        #[DataProvider('invalidConstruction')]
        public function test_construct_invalidRefused(array $rows, array $key_fields, string $store_mode, array $validate = []): void
        {
            $this->assertRefused('DEFINITION', static fn() => new Mapping($rows, $key_fields, $store_mode, $validate));
        }

        /** @return iterable<string, array{string}> */
        public static function storeModes(): iterable
        {
            foreach (['update/insert', 'update', 'insert'] as $mode) {
                yield $mode => [$mode];
            }
        }

        #[DataProvider('storeModes')]
        public function test_construct_storeModes(string $mode): void
        {
            self::assertSame($mode, (new Mapping([], [], $mode))->storeMode);
        }
    }
}
