<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * AA_MbC built from a SHOW FULL COLUMNS row must hold the default as bytes, as the template does:
 * MariaDB 12 prints a binary default as x'…', and the structure check would see every such column
 * differ from the template forever.
 */
final class MetabaseColumnDefaultTest extends TestCase
{
    private static function live(string $type, ?string $default): \AA_MbC
    {
        return new \AA_MbC(['Field' => 'col', 'Type' => $type, 'Null' => 'NO', 'Key' => '', 'Default' => $default, 'Extra' => '', 'Comment' => '']);
    }

    /** @return array<string, array{string, ?string, ?string}> type, Default as listed, default kept */
    public static function defaults(): array
    {
        return [
            'binary hex'          => ['varbinary(32)', "x'30'", '0'],
            'binary spaces'       => ['varbinary(16)', "x'20202020202020202020202020202020'", str_repeat(' ', 16)],
            'binary upper hex'    => ['varbinary(8)', "X'4A4b'", 'JK'],
            'binary plain'        => ['varbinary(32)', '0', '0'],
            'binary empty'        => ['varbinary(32)', '', ''],
            'binary none'         => ['varbinary(32)', null, null],
            'blob hex'            => ['blob', "x'00ff'", "\x00\xff"],
            'text not decoded'    => ['varchar(10)', "x'30'", "x'30'"],
            'odd digits kept'     => ['varbinary(8)', "x'303'", "x'303'"],
            'not hex digits kept' => ['varbinary(8)', "x'zz'", "x'zz'"],
        ];
    }

    #[DataProvider('defaults')]
    public function test_construct_default_as_the_template_holds_it(string $type, ?string $listed, ?string $kept): void
    {
        $this->assertSame($kept, self::live($type, $listed)->c[4]);
    }

    /** @return array<string, array{string, string, string}> table, column, Default as a live DB lists it */
    public static function liveDefaults(): array
    {
        return [
            'content spaces'  => ['content', 'field_id', "x'" . str_repeat('20', 16) . "'"],
            'change spaces'   => ['change', 'resource_id', "x'" . str_repeat('20', 32) . "'"],
            'change empty'    => ['change', 'id', ''],
            'object spaces'   => ['object_text', 'property', "x'" . str_repeat('20', 16) . "'"],
            'perms zero'      => ['perms', 'userid', "x'30'"],
            'membership zero' => ['membership', 'memberid', "x'30'"],
        ];
    }

    /** the structure check compares comparable() of both sides: the old defaults of live databases match the template */
    #[DataProvider('liveDefaults')]
    public function test_construct_old_live_default_compares_equal_to_the_template(string $table, string $column, string $listed): void
    {
        $template = \AA_MbC::fromArray((require __DIR__ . '/../../../include/metabase_schema.php')[$table]['c'][$column]);
        [, $type, $null, $key, , $extra, $comment] = $template->toArray();
        $live = new \AA_MbC(['Field' => $column, 'Type' => $type, 'Null' => $null ? 'YES' : 'NO', 'Key' => $key, 'Default' => $listed, 'Extra' => $extra, 'Comment' => $comment]);
        $this->assertSame(\AA_Metabase::comparable($template->getCreateSql()), \AA_Metabase::comparable($live->getCreateSql()));
    }
}
