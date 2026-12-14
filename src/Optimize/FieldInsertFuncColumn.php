<?php

declare(strict_types=1);

namespace AA\Optimize;

use AA;
use AA\IO\DB\DB_AA;

/** Turns field.input_insert_func into a text column. Old databases have it varchar(255) and AA writes in
 *  a non-strict SQL mode: longer parameters of a Insert function are cut without an error. */
class FieldInsertFuncColumn extends AbstractOptimize
{
    private const TABLE  = 'field';
    private const COLUMN = 'input_insert_func';

    public static function name(): string
    {
        return _m('Column for the Insert function of fields');
    }

    public static function description(): string
    {
        return _m('Changes the column field.input_insert_func to a text column, so the parameters of a Insert function of a field are not cut at 255 characters. Nothing else changes.');
    }

    public static function types(): array
    {
        return ['sql_update'];
    }

    /** before UpdateDbStructure (50), which would otherwise change it among all the differences */
    public static function priority(): int
    {
        return 45;
    }

    public static function actions(): array
    {
        return ['test', 'repair'];
    }

    public function test(): bool
    {
        if (($type = self::narrow()) !== null) {
            $this->message(_m('The column %1 is %2, the template %3', [self::TABLE . '.' . self::COLUMN, $type, self::template()]));
            return false;
        }
        $this->message(_m('OK - the column %1 is long enough', [self::TABLE . '.' . self::COLUMN]));
        return true;
    }

    public function repair(): bool
    {
        if (self::narrow() === null) {
            return true;
        }
        // a widened column keeps every value
        $sql = AA::Metabase()->tables[self::TABLE]->getColumn(self::COLUMN)->getCreateSql();
        return $this->query('ALTER TABLE `' . self::TABLE . '` MODIFY ' . trim($sql));
    }

    private static function template(): string
    {
        return AA::Metabase()->tables[self::TABLE]->getColumn(self::COLUMN)->c[1];
    }

    /** the type of the live column when it cannot hold every value of the template's; null when it can, or
     *  without the table or the column - a new install creates them whole */
    public static function narrow(): ?string
    {
        $type = DB_AA::select1('COLUMN_TYPE', 'SELECT COLUMN_TYPE FROM information_schema.COLUMNS', [['table_schema', (string) constant('DB_NAME')], ['table_name', self::TABLE], ['column_name', self::COLUMN]]);
        if ($type === false) {
            return null;
        }
        return UpdateDbStructure::holds((string) $type, self::template()) ? null : (string) $type;
    }
}
