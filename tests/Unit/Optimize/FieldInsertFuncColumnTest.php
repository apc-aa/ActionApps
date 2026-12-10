<?php

declare(strict_types=1);

/**
 * FieldInsertFuncColumn turns field.input_insert_func from varchar(255) into a text column, so the parameters
 * of a Insert function are not cut; a NULL there reads as an empty setting.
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

namespace Tests\Unit\Optimize {

    use AA;
    use AA_Field;
    use AA_Inserter;
    use AA_Inserter_Nul;
    use AA\Optimize\AbstractOptimize;
    use AA\Optimize\FieldInsertFuncColumn;
    use PHPUnit\Framework\TestCase;
    use Tests\Unit\Legacy\Fixtures\RecordingDb;

    final class FieldInsertFuncColumnTest extends TestCase
    {
        /** the type of the live column; null = no field table */
        private ?string $live = 'varchar(255)';

        public static function setUpBeforeClass(): void
        {
            require_once __DIR__ . '/../Legacy/fixtures/store_fixtures.php';
        }

        protected function setUp(): void
        {
            RecordingDb::reset();
            $GLOBALS['spareDBs'] = [new RecordingDb()];
            $this->live          = 'varchar(255)';
            RecordingDb::$answer = function (string $sql): array {
                if (self::alters()) {   // the answers come only for SELECTs - the ALTER shows in the log
                    $this->live = 'mediumtext';
                }
                return match (true) {
                    str_contains($sql, 'information_schema.tables')  => ($this->live === null) ? [] : [['table_schema' => 'aa_test']],
                    str_contains($sql, 'information_schema.COLUMNS') => ($this->live === null) ? [] : [['COLUMN_TYPE' => $this->live]],
                    default                                         => [],
                };
            };
        }

        protected function tearDown(): void
        {
            $GLOBALS['spareDBs'] = [];
            AbstractOptimize::justPrint(false);
            RecordingDb::reset();
        }

        /** @return string[] */
        private static function alters(): array
        {
            return array_values(array_filter(RecordingDb::$log, static fn(string $s): bool => str_starts_with($s, 'ALTER')));
        }

        public function test_test_varcharColumn_isReported(): void
        {
            self::assertFalse((new FieldInsertFuncColumn())->test());
        }

        public function test_test_textColumn_isOk(): void
        {
            foreach (['mediumtext', 'longtext'] as $type) {
                $this->live = $type;
                self::assertTrue((new FieldInsertFuncColumn())->test(), $type);
            }
            // a new install creates the table whole
            $this->live = null;
            self::assertTrue((new FieldInsertFuncColumn())->test());
            self::assertTrue((new FieldInsertFuncColumn())->repair());
            self::assertSame([], self::alters());
        }

        public function test_repair_altersOnce(): void
        {
            // the optimizer keeps the handle of its ALTER, the lookups after it need another one
            $GLOBALS['spareDBs'][] = new RecordingDb();
            $optimizer = new FieldInsertFuncColumn();
            self::assertTrue($optimizer->repair());
            self::assertTrue($optimizer->repair());
            self::assertTrue($optimizer->test());

            self::assertSame(['ALTER TABLE `field` MODIFY `input_insert_func` mediumtext'], self::alters());
        }

        public function test_repair_justPrint_altersNothing(): void
        {
            AbstractOptimize::justPrint(true);

            self::assertTrue((new FieldInsertFuncColumn())->repair());
            self::assertSame([], self::alters());
        }

        public function test_schema_columnHasNoLengthLimit(): void
        {
            // the same as the alias functions next to it: nullable, so an INSERT without the column passes in strict mode
            $field = AA::Metabase()->tables['field'];
            self::assertSame(['mediumtext', true], array_slice($field->getColumn('input_insert_func')->c, 1, 2));
            self::assertSame(array_slice($field->getColumn('alias1_func')->c, 1), array_slice($field->getColumn('input_insert_func')->c, 1));
        }

        public function test_factoryByField_nullSetting_isTheEmptySaveFunction(): void
        {
            $field = new AA_Field(['id' => 'text...........1', 'input_insert_func' => null]);

            self::assertSame('', $field->getProperty('input_insert_func'));
            self::assertInstanceOf(AA_Inserter_Nul::class, AA_Inserter::factoryByField($field));
        }

        public function test_types_sqlUpdate(): void
        {
            self::assertSame(['sql_update'], FieldInsertFuncColumn::types());
        }
    }
}
