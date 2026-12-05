<?php

declare(strict_types=1);

// AA_Content lives in include/item_content.php, which loads include/locsess.php;
// that needs the constants include/config.php normally provides.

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

namespace Tests\Unit\Import {

    use AA\Import\ParamsGrabber;
    use AA_Content;
    use AA_Transformation_CopyField;
    use AA_Transformation_Exactvalues;
    use AA_Transformation_ParseMulti;
    use AA_Transformation_Value;
    use AA_Value;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
    use PHPUnit\Framework\TestCase;
    use Tests\Unit\IO\Fixtures\ArrayGrabber;

    /**
     * The mapping is written by the slice's manager, its values come from a foreign source (or an
     * uploaded file): a value must reach the item as text, never be expanded as a template.
     *
     * Each test in its own process: AA_Content loads include/locsess.php, whose getDB() collides
     * with the stub tests/Unit/IO/DB loads when that directory runs first.
     */
    #[RunTestsInSeparateProcesses]
    final class MappingSourceDataTest extends TestCase
    {
        private const TARGET = 'headline........';

        protected function setUp(): void
        {
            // locsess.php warns about the web request and config a real install has
            set_error_handler(static fn() => true, E_WARNING | E_DEPRECATED);
            try {
                class_exists(AA_Content::class);
            } finally {
                restore_error_handler();
            }
            require_once __DIR__ . '/../IO/fixtures/ArrayGrabber.php';
        }

        /** a slice that the raw row names, with an alias that would show field `Tajne` */
        private const SLICE = 'aaaabbbbccccddddeeeeffff00001111';

        /**
         * The raw row as a source gives it: it names a slice, whose aliases would run over its values.
         *
         * @param array<string, AA_Value> $fields
         */
        private static function rawItem(array $fields): AA_Content
        {
            new class (self::SLICE) extends \AA_Slice {
                public function __construct(string $id)
                {
                    // no parent constructor - it reads the database; what AA_Slice::getModule() returns
                    $this->module_id = $id;
                    \AA_Module::$_modules[$id] = $this;
                }

                public function aliases($additional_aliases = null, $type = ''): ?array
                {
                    return ['_#HEADLINE' => ['fce' => 'f_h', 'param' => 'Tajne', 'hlp' => '']];
                }
            };
            $raw = new AA_Content();
            $raw->setAaValue('u_slice_id......', new AA_Value(self::SLICE));
            $raw->setAaValue('slice_id........', new AA_Value(pack_id(self::SLICE)));
            $raw->setAaValue('Tajne', new AA_Value('LEAKED'));
            $raw->setAaValue('Popis', new AA_Value('popis'));
            $raw->setAaValue('Datum: od', new AA_Value('2026-12-02'));
            $raw->setAaValue('Štítky', new AA_Value('a, b'));
            foreach ($fields as $field => $value) {
                $raw->setAaValue($field, $value);
            }
            return $raw;
        }

        /**
         * The source item as a run hands it to the mapping - through ParamsGrabber, which keeps
         * the source from naming a slice whose aliases would run over its values.
         *
         * @param array<string, AA_Value> $fields
         */
        private static function sourceItem(array $fields): AA_Content
        {
            $source = new class ([self::rawItem($fields)]) extends ArrayGrabber {
                public function isDirectfill(): bool
                {
                    return false;
                }
            };
            $g = new ParamsGrabber($source, []);
            $g->prepare();
            $item = $g->getItem();
            self::assertInstanceOf(AA_Content::class, $item);
            return $item;
        }

        private static function value(string $expression, AA_Content $item): AA_Value
        {
            $result = (new AA_Transformation_Value(['new_content' => $expression, 'new_flag' => 't']))->transform(self::TARGET, $item);
            self::assertInstanceOf(AA_Value::class, $result);
            return $result;
        }

        /** @return iterable<string, array{string}> */
        public static function templateLikeValues(): iterable
        {
            yield 'a command'                  => ['{date:Y}'];
            yield 'an alias'                   => ['_#HEADLINE'];
            yield 'a view'                     => ['{view.php?vid=1}'];
            yield 'the expression itself'      => ['{index:Popis}'];
            yield 'an unclosed brace'          => ['a{'];
            yield 'a stray closing brace'      => ['}b'];
            yield 'parameter syntax'           => ['x:y(z)#'];
        }

        #[DataProvider('templateLikeValues')]
        public function test_value_indexOfAField_storesItsTextLiterally(string $text): void
        {
            $item = self::sourceItem(['Popis' => new AA_Value($text)]);

            self::assertSame('<p>' . $text . '</p>', self::value('<p>{index:Popis}</p>', $item)->getValue());
        }

        // what the literal results above are measured against: the same text in the expression is expanded
        public function test_value_controls_expressionAndAliasOfANamedSliceAreExpanded(): void
        {
            self::assertSame(date('Y'), self::value('{date:Y}', self::sourceItem([]))->getValue());
            self::assertSame(
                '<p>LEAKED</p>',
                self::value('<p>{index:Popis}</p>', self::rawItem(['Popis' => new AA_Value('_#HEADLINE')]))->getValue(),
                'a row that kept its slice would show the alias',
            );
        }

        // the mapping editor warns about an unknown column because a run would store nothing, not fail
        public function test_copyfield_missingSourceField_givesAnEmptyValue(): void
        {
            $copy = new AA_Transformation_CopyField(['field2copy' => 'Nikde']);

            $result = $copy->transform(self::TARGET, self::sourceItem([]));

            self::assertInstanceOf(AA_Value::class, $result);
            self::assertTrue($result->isEmpty());
            self::assertSame([], $result->getValues());
        }

        public function test_parsemulti_valuesAreNotExpanded(): void
        {
            $item = self::sourceItem(['Štítky' => new AA_Value('a, {date:Y}, c')]);
            $parse = new AA_Transformation_ParseMulti(['new_flag' => 't', 'source' => '{index:Štítky}', 'delimiter' => ',']);

            $result = $parse->transform(self::TARGET, $item);

            self::assertInstanceOf(AA_Value::class, $result);
            self::assertSame(['a', '{date:Y}', 'c'], array_values($result->getValues()));
        }

        public function test_copyfield_keepsValueAndFlag(): void
        {
            $item = self::sourceItem(['Popis' => new AA_Value(['<b>{date:Y}</b>', 'druhá'], FLAG_HTML)]);
            $copy = new AA_Transformation_CopyField(['field2copy' => 'Popis']);

            $result = $copy->transform(self::TARGET, $item);

            self::assertInstanceOf(AA_Value::class, $result);
            self::assertSame(['<b>{date:Y}</b>', 'druhá'], $result->getValues());
            self::assertSame(FLAG_HTML, $result->getFlag());
        }

        public function test_exactvalues_givesTheTextAsItIs(): void
        {
            $fixed = new AA_Transformation_Exactvalues(['new_content' => 'a, {date:Y}']);

            $result = $fixed->transform(self::TARGET, self::sourceItem([]));

            self::assertInstanceOf(AA_Value::class, $result);
            self::assertSame(['a, {date:Y}'], $result->getValues());
            self::assertSame(0, $result->getFlag());
        }

        /** a column or a fixed text of more values: cut by the delimiter, never expanded; HTML by the flag */
        public function test_copyfieldAndExactvalues_delimiterAndFlag(): void
        {
            $item = self::sourceItem(['Štítky' => new AA_Value('a, {date:Y},, c ')]);

            $copy = (new AA_Transformation_CopyField(['field2copy' => 'Štítky', 'delimiter' => ',']))->transform(self::TARGET, $item);
            self::assertInstanceOf(AA_Value::class, $copy);
            self::assertSame(['a', '{date:Y}', 'c'], array_values($copy->getValues()));
            self::assertSame(0, $copy->getFlag());

            $html = (new AA_Transformation_CopyField(['field2copy' => 'Štítky', 'new_flag' => 'h']))->transform(self::TARGET, $item);
            self::assertInstanceOf(AA_Value::class, $html);
            self::assertSame(['a, {date:Y},, c '], $html->getValues(), 'not cut without a delimiter');
            self::assertSame(FLAG_HTML, $html->getFlag());

            $fixed = (new AA_Transformation_Exactvalues(['new_content' => 'x|<b>y</b>', 'delimiter' => '|', 'new_flag' => 'h']))->transform(self::TARGET, $item);
            self::assertInstanceOf(AA_Value::class, $fixed);
            self::assertSame(['x', '<b>y</b>'], array_values($fixed->getValues()));
            self::assertSame(FLAG_HTML, $fixed->getFlag());

            $missing = (new AA_Transformation_CopyField(['field2copy' => 'Nikde', 'delimiter' => ',']))->transform(self::TARGET, $item);
            self::assertInstanceOf(AA_Value::class, $missing);
            self::assertTrue($missing->isEmpty());
        }

        // the mapping editor inserts a column name with a colon this way
        public function test_index_fieldNameWithAColon_isWrittenWithHashColon(): void
        {
            $item = self::sourceItem([]);

            self::assertSame('2026-12-02', self::value('{index:Datum#: od}', $item)->getValue());
        }

        /** what the mapping editor suggests for a date field: the time of day has colons, which must not split the parameter */
        public function test_timestampOfAColumn_readsADateWithTime(): void
        {
            $item = self::rawItem(['Datum' => new AA_Value('2026-12-02 10:30:15')]);

            self::assertSame((string) strtotime('2026-12-02 10:30:15'), self::value('{timestamp:{index:Datum}}', $item)->getValue());
        }

        // why the mapping editor offers no {index:…} of such a name: AA splits it into more parameters
        public function test_index_fieldNameWithTheParameterSeparatorOfAA_isSplit(): void
        {
            $name = 'Popis##Sx1';
            $item = self::sourceItem(['Popis' => new AA_Value(['first', 'second']), $name => new AA_Value('own value')]);

            self::assertSame('second', self::value('{index:' . $name . '}', $item)->getValue(), 'the second value of Popis, not the column');
            self::assertNull(\AA\Import\MappingEditor::indexOf($name));
            self::assertNull(\AA\Import\MappingEditor::indexOf('a~@|_b'));
        }
    }
}
