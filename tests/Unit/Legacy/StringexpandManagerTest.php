<?php

declare(strict_types=1);

/**
 * {manager:<slice>:<field>:<item>:<code>[:<conds>[:<sort>[:<mode>[:<edit_code>]]]]} - the related items with
 * their action buttons. The delete question, the relation field and the item id are written into onclick
 * handlers and into the upload script: they must reach them as written, whatever quotes or backslashes they hold.
 */

namespace Tests\Unit\Legacy;

use AA;
use AA_Field;
use AA_Stringexpand_Manager;
use AA_Stringexpander;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunClassInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Legacy\Fixtures\FakeFields;
use Tests\Unit\Legacy\Fixtures\FakeSlice;
use Tests\Unit\Legacy\Fixtures\InlineJs;
use Tests\Unit\Legacy\Fixtures\RecordingDb;

require_once __DIR__ . '/fixtures/InlineJs.php';

#[RunClassInSeparateProcess]
final class StringexpandManagerTest extends TestCase
{
    use InlineJs;

    private const SLICE  = 'cafe0000000000000000000000000001';
    private const PARENT = 'b0000000000000000000000000000009';
    private const PHOTO  = 'a0000000000000000000000000000001';

    public static function setUpBeforeClass(): void
    {
        // loading locsess.php warns about the missing web request
        set_error_handler(static fn(): bool => true);
        try {
            require_once __DIR__ . '/../fixtures/util_shims.php';
            require_once __DIR__ . '/fixtures/store_fixtures.php';
        } finally {
            restore_error_handler();
        }
    }

    protected function setUp(): void
    {
        // a slice of photos related by relation........ - the parent has one, with no content
        $slice = new FakeSlice(self::SLICE);
        $slice->setFields(new FakeFields(self::SLICE, [new AA_Field(['id' => 'relation........', 'text_stored' => 1, 'in_item_tbl' => '', 'input_show_func' => 'fld', 'input_insert_func' => 'qte', 'content_edit' => 0, 'html_default' => 0, 'multiple' => 0])]));
        RecordingDb::reset();
        RecordingDb::$answer = static function (string $sql): array {
            return match (true) {
                str_contains($sql, 'item.id as itemid')     => [['itemid' => pack_id(self::PHOTO)]],
                str_starts_with($sql, 'SELECT * FROM item') => [['id' => pack_id(self::PHOTO), 'short_id' => '1', 'slice_id' => pack_id(self::SLICE), 'status_code' => '1'] + array_fill_keys(AA::Metabase()->getColumnNames('item'), '')],
                default                                     => [],
            };
        };
        $GLOBALS['spareDBs'] = [new RecordingDb()];
        (new \ReflectionProperty(AA::class, 'stringexpander'))->setValue(null, new AA_Stringexpander());
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(AA::class, 'stringexpander'))->setValue(null, null);
        $GLOBALS['spareDBs'] = [];
        RecordingDb::reset();
    }

    /** @ - the manager reads the buttons not asked for and the globals of a view, each a warning */
    private static function expand(string $field, string $item_id, string $mode = ''): string
    {
        $args = [self::SLICE, $field, $item_id, '<b>photo</b>', ...(($mode === '') ? [] : ['', '', $mode])];
        return @(new AA_Stringexpand_Manager([]))->expand(...$args);
    }

    /** the manager of one photo, as it looked before the values were escaped */
    private static function markup(string $hash, string $confirm, string $delete, string $new, string $after_rows = '', string $script = ''): string
    {
        $part = "document.querySelector('article[data-aa-part=&quot;$hash&quot;]').classList.add('aa-updating');";
        return "<article class=\"aa-rim aa-related-item\" data-aa-part=\"$hash\">\n"
            . "                    <section class=\"itemgroup\">\n"
            . "<article class=\"item aa-rim-items\">\n"
            . "  <section class=iteminfo>\n"
            . "    <b>photo</b> \n"
            . "  </section>\n"
            . "  <section class=icogroup>\n"
            . "    <article><i class=\"ico delete\"  onclick=\"if (confirm('$confirm')) { $part  AA_SiteUpdate('" . self::PHOTO . "','status_code.....',3);}\">$delete</i></article> \n"
            . "  </section>\n"
            . "</article>$after_rows\n"
            . "                    </section>\n"
            . "                       <footer><article><i class=\"ico new\" onclick=\"$part AA_SiteNewitem('" . self::SLICE . "','','relation........','" . self::PARENT . "');\">$new</i></article></footer>\n"
            . "                 </article><script>$script</script>";
    }

    public static function plainCalls(): array
    {
        return [
            'default buttons' => [
                '',
                self::markup('QAVtaQAg', 'Are you sure you want to permanently DELETE this record?', '&#10005;', '+ new'),
            ],
            'named buttons' => [
                '{"N":"Add photo","D":"Remove","Dconfirm":"Really remove the photo?"}',
                self::markup('HfioVA', 'Really remove the photo?', 'Remove', 'Add photo'),
            ],
            'file upload' => [
                'NDF',
                self::markup(
                    'Se932QA',
                    'Are you sure you want to permanently DELETE this record?',
                    '&#10005;',
                    '+ new',
                    '<article class="item" id="fileupSe932QA">drop files here or click to upload</article>',
                    "document.addEventListener('DOMContentLoaded', function() { Dropzone.options.fileupSe932QA = { paramName: 'aa[f_" . self::SLICE . "][file][fil][var]' }; AA_UploadInit('fileupSe932QA','relation........','" . self::PARENT . "'); });",
                ),
            ],
        ];
    }

    #[DataProvider('plainCalls')]
    public function test_expand_plainValues_markup(string $mode, string $expected): void
    {
        self::assertSame($expected, self::expand('relation........', self::PARENT, $mode));
    }

    public static function texts(): array
    {
        return [
            'apostrophe'    => ["Bob's"],
            'double quote'  => ['say "hi"'],
            'backslash'     => ['C:\\temp\\'],
            'end of script' => ['</script><script>alert(1)</script>'],
            'less than'     => ['a < b'],
            'entities'      => ['Bob&apos;s &amp; &quot;co&quot;'],
        ];
    }

    #[DataProvider('texts')]
    public function test_expand_deleteQuestion_reachesConfirmAsWritten(string $text): void
    {
        $html = self::expand('relation........', self::PARENT, (string) json_encode(['D' => 'x', 'Dconfirm' => $text]));
        self::assertSame(1, preg_match('/class="ico delete"\s+onclick="([^"]*)"/', $html, $m), $html);
        self::assertSame(self::meant($text), self::jsStrings(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'))[0]);
    }

    /** a value which is no field of the slice and no item id - the manager lists nothing, the new button gets them */
    #[DataProvider('texts')]
    public function test_expand_fieldAndItem_reachTheNewButtonAsWritten(string $text): void
    {
        $html = self::expand("f $text", "i $text", 'N');
        self::assertSame(1, preg_match('/class="ico new" onclick="([^"]*)"/', $html, $m), $html);
        self::assertSame([self::SLICE, '', "f $text", "i $text"], array_slice(self::jsStrings(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')), 2));
    }

    #[DataProvider('texts')]
    public function test_expand_fieldAndItem_reachTheUploadScriptAsWritten(string $text): void
    {
        $html = self::expand("f $text", "i $text", 'F');
        self::assertSame(1, preg_match('~<script>(.*)</script>$~s', $html, $m), $html);
        self::assertStringNotContainsStringIgnoringCase('</script', $m[1]);
        self::assertSame(["f $text", "i $text"], array_slice(self::jsStrings($m[1]), -2));
    }
}
