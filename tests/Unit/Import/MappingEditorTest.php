<?php

declare(strict_types=1);

namespace Tests\Unit\Import;

use AA\Import\Definition;
use AA\Import\DetailConfig;
use AA\Import\DetailPage;
use AA\Import\Mapping;
use AA\Import\MappingEditor;
use AA\Import\Registry;
use AA\Import\Run;
use AA\Import\RunCursor;
use AA\Import\Service;
use AA\Import\Source\CtkSource;
use AA\IO\DB\DB_AA;
use AA\IO\SourceRefused;
use AA\Util\FormToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Central\Package\Fixtures\TableDb;
use Tests\Unit\Import\Fixtures\RunSteps;
use Tests\Unit\Legacy\Fixtures\FakeFields;

require_once __DIR__ . '/fixtures/RunSteps.php';

/**
 * The mapping form of the import detail: which fields get a row, what a post of it saves - only the
 * choice "from where" and texts come from the request, whatever the form cannot express stays as
 * stored and in its place, a cut or forged post saves nothing - and that the form posted back
 * unchanged gives the stored mapping. In separate processes as DetailConfigTest: FakeSlice loads
 * include/locsess.php.
 */
#[RunTestsInSeparateProcesses]
final class MappingEditorTest extends TestCase
{
    use RunSteps {
        setUp as private stepsSetUp;
        tearDown as private stepsTearDown;
    }

    private const SOURCE = 'custom:service';
    private const POST   = ['REQUEST_METHOD' => 'POST'];
    /** the row of NO_PARAM_MAPPING, filling the key */
    private const KEY_ROW = ['to' => 'relation........', 't' => 'copyfield', 'p' => ['field2copy' => 'key']];
    /** the fields of the slice of most tests: four the form offers and four it does not */
    private const SLICE_FIELDS = [
        'headline........' => 'Headline',
        'relation........' => 'Relation',
        'text...........1' => 'Text 1',
        'text...........2' => 'Text 2',
        'password.......1' => 'Password',
        'id..............' => 'Id',
        'display_count...' => 'Display count',
        'short_id........' => 'Short id',
    ];

    protected function setUp(): void
    {
        $this->stepsSetUp();
        session_id('test-session');
        self::sources('service');
        \ServiceSource::$credentials = [];
        \ServiceSource::$mapping     = null;
        TableDb::$tables['module'] = [['id' => self::SLICE, 'type' => 'S'], ['id' => self::OTHER, 'type' => 'S']];
        \AA::$module_id = self::SLICE;
        self::fields(self::SLICE_FIELDS);
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        \AA::$module_id = null;
        unset($GLOBALS['r_superuser']);
        session_id('');
        Registry::setCustomRootForTests(null);
        $this->stepsTearDown();
    }

    // ------------------------------------------------------------ reading a post

    public function test_fromPost_column_isCopyfield(): void
    {
        $post = self::changed(['headline........' => ['kind' => 'column', 'col' => 'Název akce']]);

        $this->assertContains(['to' => 'headline........', 't' => 'copyfield', 'p' => ['field2copy' => 'Název akce']], self::read($post)->rows);
    }

    public function test_fromPost_fixedText_isExactvalues(): void
    {
        $post = self::changed(['text...........1' => ['kind' => 'text', 'text' => "a {b}\r\nc"]]);

        $this->assertContains(['to' => 'text...........1', 't' => 'exactvalues', 'p' => ['new_content' => "a {b}\nc"]], self::read($post)->rows, 'line breaks as \n');
    }

    public function test_fromPost_expression_isValueWithItsFlag(): void
    {
        $post = self::changed(['text...........1' => ['kind' => 'expr', 'expr' => '<p>{index:Popis}</p>', 'flag' => 'h']]);

        $this->assertContains(['to' => 'text...........1', 't' => 'value', 'p' => ['new_flag' => 'h', 'new_content' => '<p>{index:Popis}</p>']], self::read($post)->rows);
    }

    /** an expression with a delimiter gives more values: stored by the transformation that cuts it */
    public function test_fromPost_expressionWithADelimiter_isParsemulti(): void
    {
        $post = self::changed(['text...........2' => ['kind' => 'expr', 'expr' => '{index:Štítky}', 'delim' => ', ', 'flag' => 't']]);

        $this->assertContains(['to' => 'text...........2', 't' => 'parsemulti', 'p' => ['new_flag' => 't', 'source' => '{index:Štítky}', 'delimiter' => ', ']], self::read($post)->rows, 'the delimiter is not trimmed');
        $this->assertSame(['DEFINITION', ''], self::refusal(self::changed(['text...........2' => ['kind' => 'multi', 'expr' => 'x', 'delim' => ',']])), 'the kind of older forms is gone');
        $this->assertSame(['NO_COLUMN', ''], self::refusal(self::changed(['text...........2' => ['kind' => 'column', 'col' => ' ']])));
    }

    /** more values and HTML are not of expressions only: a column and a fixed text take a delimiter and
     *  the HTML flag too - stored only when asked for, so a plain row is stored as it always was */
    public function test_fromPost_columnAndText_takeADelimiterAndHtml(): void
    {
        $rows = self::read(self::changed([
            'text...........1' => ['kind' => 'column', 'col' => 'Štítky', 'delim' => ';', 'flag' => 'h'],
            'text...........2' => ['kind' => 'text', 'text' => 'a|b', 'delim' => '|', 'flag' => 't'],
            // a box not ticked sends nothing
            'headline........' => ['kind' => 'column', 'col' => 'Název', 'delim' => ''],
        ]))->rows;

        $this->assertContains(['to' => 'text...........1', 't' => 'copyfield', 'p' => ['field2copy' => 'Štítky', 'delimiter' => ';', 'new_flag' => 'h']], $rows);
        $this->assertContains(['to' => 'text...........2', 't' => 'exactvalues', 'p' => ['new_content' => 'a|b', 'delimiter' => '|']], $rows);
        $this->assertContains(['to' => 'headline........', 't' => 'copyfield', 'p' => ['field2copy' => 'Název']], $rows, 'a plain row has no parameter more');
    }

    /** the stored rows show in the form with their delimiter and flag, and come back as stored */
    public function test_formHtml_delimiterAndHtmlOfAnyKind_areShownAndKept(): void
    {
        self::definition(['mapping' => self::json([
            ['to' => 'text...........1', 't' => 'copyfield', 'p' => ['field2copy' => 'Štítky', 'delimiter' => ';', 'new_flag' => 'h']],
            ['to' => 'text...........2', 't' => 'parsemulti', 'p' => ['new_flag' => 't', 'source' => '{index:a}', 'delimiter' => ',']],
            ['to' => 'headline........', 't' => 'exactvalues', 'p' => ['new_content' => 'a|b', 'delimiter' => '|']],
            self::KEY_ROW,
        ])]);
        $html = self::form();

        $this->assertSame(['column', 'Štítky', ';'], array_map(static fn(string $i): string => self::valueOf($html, "m[text...........1][$i]"), ['kind', 'col', 'delim']));
        $this->assertSame(['expr', '{index:a}', ','], array_map(static fn(string $i): string => self::valueOf($html, "m[text...........2][$i]"), ['kind', 'expr', 'delim']));
        $this->assertSame(['text', 'a|b', '|'], array_map(static fn(string $i): string => self::valueOf($html, "m[headline........][$i]"), ['kind', 'text', 'delim']));
        // HTML is a box to tick, of every kind
        $this->assertMatchesRegularExpression('~<input type="checkbox" name="m\[text\.{11}1\]\[flag\]" value="h" checked aria-label="HTML: [^"]+" title="Tick to store~', $html);
        $this->assertMatchesRegularExpression('~<input type="checkbox" name="m\[text\.{11}2\]\[flag\]" value="h" aria-label~', $html);
        $this->assertMatchesRegularExpression('~<input type="checkbox" name="m\[headline\.{8}\]\[flag\]" value="h" aria-label~', $html);
        $this->assertStringNotContainsString('keep as it is', $html);
        $this->assertSame(self::mapping()->toJson(), self::read(self::browserPost($html))->toJson(), 'posted back unchanged, it is the stored mapping');
        $this->assertSame(2, preg_match_all('~<label class="aa-import-in aa-import-opt" data-aa-kind="column text expr"[^>]*>(<span>Split by</span> <input type="text" name="m\[headline\.{8}\]\[delim\]"|<input type="checkbox" name="m\[headline\.{8}\]\[flag\]")~', $html));
    }

    // ------------------------------------------------------------ rows without a key

    /** a definition of the CSV source $source - its mapping is made on this page - with its stored mapping */
    private static function csv(string $source = 'core:csvfile', array $props = []): void
    {
        self::definition($props + ['source' => $source]);
    }

    public function test_fromPost_keyless_isInsertWithoutKeys(): void
    {
        self::csv();
        $post = self::changed(['relation........' => ['kind' => 'column', 'col' => 'key']]);
        $post['keyless']    = '1';
        $post['store_mode'] = 'update/insert';

        $mapping = self::read($post);

        $this->assertSame([[], 'insert'], [$mapping->keyFields, $mapping->storeMode], 'the choice stores "insert" whatever mode is ticked');
        $this->assertTrue($mapping->keyless());
    }

    public function test_fromPost_keylessWithAKeyTicked_isRefused(): void
    {
        self::csv();
        $post = self::changed([]);
        $post['keyless'] = '1';

        $this->assertSame(['DEFINITION', ''], self::refusal($post), 'the key of the stored mapping is still ticked');
        $this->assertSame(['DEFINITION', ''], self::refusal(['keyless' => 'yes'] + self::changed(['relation........' => ['kind' => 'column', 'col' => 'key']])));
    }

    /** no key ticked and the choice not made: the form never makes an import that adds every row - also
     *  when "Only insert new items" is ticked */
    public function test_fromPost_noKeyWithoutTheChoice_isNoKey(): void
    {
        self::csv();
        $post = self::changed(['relation........' => ['kind' => 'column', 'col' => 'key']]);

        $this->assertSame(['NO_KEY'], self::read($post)->problems(self::SLICE), 'as before');
        $post['store_mode'] = 'insert';
        $this->assertSame(['NO_KEY', ''], self::refusal($post));
        $this->assertStringContainsString('The mapping has no key', DetailConfig::mappingRefusalText('NO_KEY:'));
    }

    /** the form of a mapping keyed by its fields, posted back, keeps the key and finds items by it */
    public function test_fromPost_keyedPost_isKeyedAsBefore(): void
    {
        self::csv();

        $mapping = self::read(self::changed([]));

        $this->assertSame([['relation........'], 'update/insert', '["relation........"]'], [$mapping->keyFields, $mapping->storeMode, $mapping->idMode()]);
        $this->assertFalse($mapping->keyless());
    }

    /** the item id from a column is the key: no key field beside it, any store mode */
    public function test_fromPost_idColumn_isStoredWithoutKeyFields(): void
    {
        self::csv();
        $post = self::changed(['relation........' => ['kind' => 'column', 'col' => 'key']]);
        $post['keyless']    = 'item';
        $post['id_column']  = 'Item ID (unpacked_id.....)';
        $post['store_mode'] = 'update';

        $mapping = self::read($post);

        $this->assertSame([[], 'update', 'Item ID (unpacked_id.....)'], [$mapping->keyFields, $mapping->storeMode, $mapping->idColumn]);
        $post['store_mode'] = 'insert';
        $this->assertSame('Item ID (unpacked_id.....)', self::read($post)->idColumn, 'only new items, by their id');
        $this->assertSame('', self::read(['id_column' => 'Item ID'] + self::changed([]))->idColumn, 'the column counts only with its choice');
        $this->assertSame(['DEFINITION', ''], self::refusal(['keyless' => 'item', 'id_column' => 'Item ID'] + self::changed([])), 'a key field is still ticked');
        $this->assertSame(['DEFINITION', ''], self::refusal(['id_column' => ' '] + $post), 'the choice names no column');
        $this->assertSame(['DEFINITION', ''], self::refusal(['id_column' => "Item\nID"] + $post));
    }

    /** a source that gives its mapping gives its key too */
    public function test_fromPost_idColumnOfASourceWithItsMapping_isRefused(): void
    {
        $post = ['keyless' => 'item', 'id_column' => 'Item ID'] + self::changed(['relation........' => ['kind' => 'column', 'col' => 'key']]);

        $this->assertSame(['DEFINITION', ''], self::refusal($post));
        $this->assertStringNotContainsString('name="id_column"', self::form());
    }

    /** the stored choice shows checked with its column, and the form posted back keeps it */
    public function test_formHtml_idColumn_isShownAndKept(): void
    {
        self::csv('core:csvfile', ['key_fields' => '[]', 'id_column' => 'Item ID (unpacked_id.....)']);
        $html = self::form();

        $this->assertSame('item', self::checkedValue($html, 'keyless'));
        $this->assertSame('Item ID (unpacked_id.....)', self::valueOf($html, 'id_column'));
        $this->assertEquals(self::mapping(), self::read(self::browserPost($html)), 'posted back unchanged');
    }

    /** how a found item is updated is saved with the mapping; "update" is stored as none, as every mapping before it */
    public function test_fromPost_updateMode_isStored(): void
    {
        self::definition();

        $this->assertSame('', self::read(self::changed([]))->updateMode, 'the form of a mapping without it, posted back');
        $this->assertSame('add', self::read(['update_mode' => 'add'] + self::changed([]))->updateMode);
        $this->assertSame('', self::read(['update_mode' => 'update'] + self::changed([]))->updateMode);
        $this->assertSame(['DEFINITION', ''], self::refusal(['update_mode' => 'insert'] + self::changed([])));
        $this->assertSame(['DEFINITION', ''], self::refusal(['update_mode' => ['add']] + self::changed([])));
    }

    /** no item is updated when only new ones are inserted - nor without a key: the mode is not kept */
    public function test_fromPost_updateModeOnInsertOnly_isIgnored(): void
    {
        self::csv();

        $this->assertSame('', self::read(['update_mode' => 'overwrite', 'store_mode' => 'insert'] + self::changed([]))->updateMode);
        $keyless = ['update_mode' => 'overwrite', 'keyless' => '1', 'store_mode' => 'update/insert'] + self::changed([]);
        unset($keyless['m']['relation........']['key']);
        $this->assertSame(['', true], [self::read($keyless)->updateMode, self::read($keyless)->keyless()]);
    }

    /** the silent switch is a checkbox saved with the mapping; a form without it - or unticked - is not silent */
    public function test_fromPost_silent_isStored(): void
    {
        self::definition();

        $this->assertFalse(self::read(self::changed([]))->silent, 'the form of a mapping without it, posted back');
        $this->assertTrue(self::read(['silent' => '1'] + self::changed([]))->silent);
        $this->assertSame(['DEFINITION', ''], self::refusal(['silent' => 'yes'] + self::changed([])));
        $this->assertSame(['DEFINITION', ''], self::refusal(['silent' => ['1']] + self::changed([])));
    }

    /** the form shows the switch as saved and posts it back unchanged, ticked or not */
    public function test_formHtml_silent_shownAsSaved(): void
    {
        self::definition(['silent' => '1']);
        $html = self::form();

        $this->assertSame('1', self::checkedValue($html, 'silent'));
        $this->assertStringContainsString('the date of the last edit stays', self::text($html));
        $this->assertEquals(self::mapping(), self::read(self::browserPost($html)), 'posted back unchanged');

        self::definition();
        $html = self::form();
        $this->assertNull(self::checkedValue($html, 'silent'));
        $this->assertEquals(self::mapping(), self::read(self::browserPost($html)), 'posted back unchanged');
    }

    /** overwriting the whole item drops what the import does not fill - the form says so beside the choice */
    public function test_formHtml_overwrite_warnsItDropsUnmappedFields(): void
    {
        self::definition(['update_mode' => 'overwrite']);
        $html = self::form();

        $this->assertSame('overwrite', self::checkedValue($html, 'update_mode'));
        $this->assertStringContainsString('also clears the fields the import does not fill', self::text($html));
        $this->assertEquals(self::mapping(), self::read(self::browserPost($html)), 'posted back unchanged');

        self::definition();
        $this->assertSame('update', self::checkedValue(self::form(), 'update_mode'), 'none is "update"');
    }

    /** a source that gives its mapping (feeds, NSZM) is not offered the choice */
    public function test_fromPost_keylessOfASourceWithItsMapping_isRefused(): void
    {
        $post = self::changed(['relation........' => ['kind' => 'column', 'col' => 'key']]);
        $post['keyless'] = '1';

        $this->assertSame(['DEFINITION', ''], self::refusal($post));
        $this->assertStringNotContainsString('name="keyless"', self::form());
    }

    public function test_formHtml_keyless_saysEveryRunAddsAllRows(): void
    {
        self::csv();
        $html = self::form();
        $this->assertSame('', self::checkedValue($html, 'keyless'), 'a mapping with a key');

        self::csv('core:csvfile', ['key_fields' => '[]', 'store_mode' => 'insert']);
        $html = self::form();

        $this->assertSame('1', self::checkedValue($html, 'keyless'), 'the stored choice');
        $this->assertStringContainsString('Without a key, every run, a planned one too, adds all the rows again.', self::text($html));
        $this->assertStringNotContainsString('may be added twice', self::text($html), 'an uploaded file does not change during a run');
        $this->assertTrue(self::read(self::browserPost($html))->keyless(), 'posted back unchanged');
        $this->assertSame('', self::checkedValue(self::editor()->formHtml(self::mapping(), 'h', 1, ['keyless' => '', 'store_mode' => 'insert', 'm' => []]), 'keyless'), 'a post shown again keeps what was chosen');
    }

    /** a file at an address may change while the run goes on - the rows read before and after the change may differ */
    public function test_formHtml_keylessOfANetworkSource_warnsOfChanges(): void
    {
        self::csv('core:csvurl');

        $this->assertStringContainsString('If the file changes while the import runs, some rows may be added twice or left out.', self::text(self::form()));
    }

    /** @return ?string the value of the checked radio $name, null = none is checked */
    private static function checkedValue(string $html, string $name): ?string
    {
        foreach (self::controls($html) as $el) {
            if (($el->getAttribute('name') === $name) && $el->hasAttribute('checked')) {
                return $el->getAttribute('value');
            }
        }
        return null;
    }

    /** a row with a parameter the form would not write - an empty delimiter, a flag "as the source" on a
     *  column - is kept as it is, not rewritten by a look at the form */
    public function test_formHtml_oddOptionalParameter_isKept(): void
    {
        self::definition(['mapping' => self::json([['to' => 'text...........1', 't' => 'copyfield', 'p' => ['field2copy' => 'a', 'delimiter' => '']], ['to' => 'text...........2', 't' => 'copyfield', 'p' => ['field2copy' => 'a', 'new_flag' => 'u']], self::KEY_ROW])]);
        $html = self::form();

        $this->assertSame('keep', self::valueOf($html, 'm[text...........1][kind]'));
        $this->assertSame('keep', self::valueOf($html, 'm[text...........2][kind]'));
        $this->assertSame(self::mapping()->toJson(), self::read(self::browserPost($html))->toJson());
    }

    public function test_fromPost_none_dropsTheRow(): void
    {
        self::definition(['mapping' => '{"rows":[{"to":"headline........","t":"copyfield","p":{"field2copy":"a"}},{"to":"relation........","t":"copyfield","p":{"field2copy":"key"}}]}']);

        $mapping = self::read(self::changed(['headline........' => ['kind' => 'none']]));

        $this->assertSame([['to' => 'relation........', 't' => 'copyfield', 'p' => ['field2copy' => 'key']]], $mapping->rows);
    }

    public function test_fromPost_keep_takesTheStoredRowUnchanged(): void
    {
        $row = ['to' => 'text...........1', 't' => 'replace', 'p' => ['searchpattern' => '/a/', 'replacestring' => 'b']];
        self::definition(['mapping' => self::json([$row, self::KEY_ROW])]);
        $html = self::form();
        $this->assertSame('keep', self::selected($html, 'm[text...........1][kind]'));
        $this->assertStringContainsString('searchpattern', $html, 'the row is shown as text');

        $this->assertSame([$row, self::KEY_ROW], self::read(self::browserPost($html))->rows);
    }

    public function test_fromPost_paramRows_areKeptFromTheStoredMapping(): void
    {
        $param = ['to' => 'param:fld', 't' => 'copyfield', 'p' => ['field2copy' => 'val']];
        self::definition(['mapping' => self::json([$param, self::KEY_ROW])]);
        $html = self::form();
        $this->assertStringContainsString('param:fld', $html, 'listed under the table');

        $post = self::browserPost($html);
        $this->assertSame([$param, self::KEY_ROW], self::read($post)->rows);
        $post['m']['param:fld'] = ['kind' => 'column', 'col' => 'x'];
        $this->assertSame(['DEFINITION', ''], self::refusal($post), 'a param: target from the request');
    }

    public function test_fromPost_keepsTheStoredOrder_newRowsAfter(): void
    {
        $text2 = ['to' => 'text...........2', 't' => 'copyfield', 'p' => ['field2copy' => 'b']];
        self::definition(['mapping' => self::json([$text2, self::KEY_ROW])]);

        $rows = self::read(self::changed([
            'text...........1' => ['kind' => 'column', 'col' => 't1'],
            'headline........' => ['kind' => 'column', 'col' => 'h'],
        ]))->rows;

        $this->assertSame(['text...........2', 'relation........', 'headline........', 'text...........1'], array_column($rows, 'to'));
    }

    public function test_fromPost_keysStoreModeFilterValidateAfterStream(): void
    {
        $post = self::changed(['headline........' => ['kind' => 'column', 'col' => 'h', 'key' => '1']]);
        $post['store_mode']   = 'insert';
        $post['filter']       = "{index:a}\r\n";
        $post['validate']     = ['{x}', '{y}'];
        $post['after_stream'] = '{z}';

        $m = self::read($post);

        $this->assertSame(['relation........', 'headline........'], $m->keyFields, 'the stored key first');
        $this->assertSame('insert', $m->storeMode);
        $this->assertSame("{index:a}\n", $m->filter);
        $this->assertSame(['{x}', '{y}'], $m->validate);
        $this->assertSame('{z}', $m->afterStream);

        unset($post['m']['relation........']['key']);
        $this->assertSame(['headline........'], self::read($post)->keyFields, 'unchecked');
        $post['store_mode'] = 'overwrite';
        $this->assertSame(['DEFINITION', ''], self::refusal($post), 'a store mode the form does not offer');
    }

    public function test_fromPost_blankValidations_areDropped(): void
    {
        $post = self::changed([]);
        $post['validate'] = ['', ' {x} ', "\r\n", '  '];

        $this->assertSame([' {x} '], self::read($post)->validate);
        $post['validate'] = [['a']];
        $this->assertSame(['DEFINITION', ''], self::refusal($post));
    }

    public function test_fromPost_unknownKind_isRefused(): void
    {
        foreach (['addvalue', 'copyfield', '', 'Column'] as $kind) {
            $this->assertSame(['DEFINITION', ''], self::refusal(self::changed(['headline........' => ['kind' => $kind, 'col' => 'x']])), $kind);
        }
        $this->assertSame(['DEFINITION', ''], self::refusal(self::changed(['headline........' => ['kind' => 'column', 'col' => ['x']]])), 'a value not a text');
        $this->assertSame(['DEFINITION', ''], self::refusal(self::changed(['headline........' => ['kind' => 'column', 'col' => 'x', 't' => 'value']])), 'an input the form has not');
        $this->assertSame(['DEFINITION', ''], self::refusal(self::changed(['headline........' => ['kind' => 'expr', 'expr' => 'x', 'flag' => 'u']])), 'flag u');
    }

    public function test_fromPost_fieldNotOfTheSlice_isRefused(): void
    {
        $this->assertSame(['DEFINITION', ''], self::refusal(self::changed(['nosuchfield.....' => ['kind' => 'column', 'col' => 'x']])));
        $this->assertSame(['DEFINITION', ''], self::refusal(self::changed(['password.......1' => ['kind' => 'text', 'text' => 'x']])), 'a protected field');
    }

    public function test_fromPost_keepForAFieldWithoutAStoredRow_isRefused(): void
    {
        $this->assertSame(['DEFINITION', ''], self::refusal(self::changed(['headline........' => ['kind' => 'keep']])));
    }

    public function test_fromPost_keyBinsChoices(): void
    {
        $post = self::changed([]);
        $this->assertNull(self::readBins($post), 'as the form came: as the source says');
        foreach (['source' => null, 'active' => AA_BIN_ACTIVE, 'not_trash' => AA_BIN_ALL & ~AA_BIN_TRASH] as $choice => $bins) {
            $this->assertSame($bins, self::readBins(['key_bins' => $choice] + $post), $choice);
        }
        foreach (['stored', '1', (string) AA_BIN_ALL, ''] as $choice) {
            $this->assertSame(['DEFINITION', ''], self::refusal(['key_bins' => $choice] + $post), $choice);
        }

        self::storedSet(self::DEF, 'key_bins', (string) AA_BIN_HOLDING);
        $html = self::form();
        $this->assertStringContainsString('As stored: Holding', self::text($html));
        $this->assertSame(AA_BIN_HOLDING, self::readBins(self::browserPost($html)), 'another mask stored by code stays');
        $this->assertSame(AA_BIN_ACTIVE, self::readBins(['key_bins' => 'active'] + self::browserPost($html)));
    }

    public function test_fromPost_withoutTheEndMark_isRefusedAsTruncated(): void
    {
        $post = self::changed(['headline........' => ['kind' => 'column', 'col' => 'h']]);
        unset($post['end']);

        $this->assertSame(['TRUNCATED', ''], self::refusal($post));
        $this->assertSame(['TRUNCATED', ''], self::refusal(['end' => '0'] + $post));
        $msg = self::act($post);
        $this->assertStringContainsString('did not arrive whole', $msg);
        $this->assertStringContainsString('at most ' . ini_get('max_input_vars') . ' inputs of a form (max_input_vars', $msg, 'a mapping of many rows is cut every time');
        $this->assertSame(self::NO_PARAM_MAPPING, self::stored(self::DEF)['mapping']);
    }

    /** the JSON of the mapping holds only UTF-8 - a broken text would make the save fail as a whole */
    public function test_fromPost_textNotUtf8_isRefusedSayingWhere(): void
    {
        $where = static function (array $post): array {
            try {
                self::editor()->fromPost($post, self::mapping());
            } catch (SourceRefused $e) {
                return [$e->reason, $e->getMessage()];
            }
            self::fail('Not refused');
        };
        $bad = "a\xC3(";

        $this->assertSame(['NOT_UTF8', 'headline........'], $where(self::changed(['headline........' => ['kind' => 'expr', 'expr' => $bad]])));
        $this->assertSame(['NOT_UTF8', 'relation........'], $where(self::changed(['relation........' => ['kind' => 'column', 'col' => $bad]])));
        foreach (['filter', 'after_stream'] as $name) {
            $this->assertSame(['NOT_UTF8', $name], $where([$name => $bad] + self::changed([])));
        }
        $this->assertSame(['NOT_UTF8', 'validate'], $where(['validate' => ['ok', $bad]] + self::changed([])));

        $post = self::changed(['headline........' => ['kind' => 'column', 'col' => 'typed']]);
        $post['after_stream'] = $bad;
        $this->assertStringContainsString('The expression after a stream is not valid UTF-8 text, so nothing was saved.', self::act($post));
        $this->assertSame(self::NO_PARAM_MAPPING, self::stored(self::DEF)['mapping']);
        $this->assertSame('typed', self::valueOf(self::pageHtml(), 'm[headline........][col]'), 'what was typed stays');
        $this->assertStringContainsString('A value of field headline........ is not valid', self::act(self::changed(['headline........' => ['kind' => 'expr', 'expr' => $bad]])));
    }

    /** the filter and the expression after a stream are stored as they are, in a table of 3-byte characters on many installs */
    public function test_fromPost_characterPastTheBmp_isRefusedInTheTextsStoredAsTheyAre(): void
    {
        $emoji = "\u{1F600}";
        foreach (['filter' => 'The filter', 'after_stream' => 'The expression after a stream'] as $name => $label) {
            $post = [$name => "{x}$emoji"] + self::changed([]);
            $this->assertSame(['NOT_BMP', ''], self::refusal($post), $name);
            $this->assertStringContainsString("$label holds a character the database may not store, such as an emoji", self::act($post));
        }

        // the rows and the checks are stored as JSON escaped to ASCII
        $post = ['validate' => [$emoji]] + self::changed(['text...........1' => ['kind' => 'text', 'text' => $emoji]]);
        $this->assertStringContainsString('The mapping is saved', self::act($post));
        $this->assertSame([$emoji], self::def()->mapping()->validate);
        $this->assertStringNotContainsString($emoji, self::stored(self::DEF)['mapping']);
    }

    /** rows the definition could not read back would stop the import - and leave only Reset */
    public function test_fromPost_tooLongMapping_isRefused(): void
    {
        $post = self::changed(['text...........1' => ['kind' => 'text', 'text' => str_repeat('č', 12000)]]);

        $this->assertSame(['TOO_LONG', ''], self::refusal($post));
        $this->assertStringContainsString('too long to be stored', self::act($post));
        $this->assertSame(self::NO_PARAM_MAPPING, self::stored(self::DEF)['mapping']);
        $this->assertSame(str_repeat('č', 12000), self::valueOf(self::pageHtml(), 'm[text...........1][text]'), 'what was typed stays');
    }

    public function test_fromPost_idOrCounterField_isRefused(): void
    {
        foreach (['id..............', 'display_count...', 'short_id........'] as $id) {
            $this->assertSame(['DEFINITION', ''], self::refusal(self::changed([$id => ['kind' => 'text', 'text' => '1']])), $id);
        }
    }

    public function test_fromPost_storedRowOfAFieldNotOffered_isKept(): void
    {
        $count = ['to' => 'display_count...', 't' => 'exactvalues', 'p' => ['new_content' => '0']];
        $gone  = ['to' => 'gone............', 't' => 'copyfield', 'p' => ['field2copy' => 'g']];
        self::definition(['mapping' => self::json([$count, self::KEY_ROW, $gone])]);

        $rows = self::read(self::changed(['headline........' => ['kind' => 'column', 'col' => 'h']]))->rows;

        $this->assertSame([$count, self::KEY_ROW, $gone, ['to' => 'headline........', 't' => 'copyfield', 'p' => ['field2copy' => 'h']]], $rows);
    }

    public function test_fromPost_mappedFieldMissingFromThePost_isRefused(): void
    {
        $post = self::changed([]);
        unset($post['m']['relation........']);

        $this->assertSame(['DEFINITION', ''], self::refusal($post));
        unset($post['m']);
        $this->assertSame(['DEFINITION', ''], self::refusal($post), 'no rows at all');
    }

    /** a stored "u" is shown as text: sent back unchanged it stays, so the unchanged form changes nothing; changed, it is text */
    public function test_fromPost_storedFlagU_isSavedAsTextWhenChanged(): void
    {
        self::definition(['mapping' => self::json([['to' => 'text...........1', 't' => 'value', 'p' => ['new_flag' => 'u', 'new_content' => '{index:x}']], self::KEY_ROW]), 'validate' => '[]']);
        $html = self::form();
        $this->assertMatchesRegularExpression('~<input type="checkbox" name="m\[text\.{11}1\]\[flag\]" value="h" aria-label~', $html, 'HTML is not ticked');

        $this->assertSame(['new_flag' => 'u', 'new_content' => '{index:x}'], self::read(self::browserPost($html))->rows[0]['p']);
        $this->assertStringContainsString('nothing changed', self::act(self::browserPost($html)));
        $post = self::browserPost($html);
        $post['m']['text...........1']['expr'] = '{index:y}';
        $this->assertSame(['new_flag' => 't', 'new_content' => '{index:y}'], self::read($post)->rows[0]['p']);
    }

    public function test_fromPost_addField_returnsTheFormWithOneMoreRow(): void
    {
        self::bigSlice(70);
        self::definition();
        $html = self::form();
        $this->assertCount(1, self::rowsOf($html), 'only the mapped field');
        $post = self::browserPost($html);
        $post['m']['relation........']['col'] = 'typed';
        $post['add']       = '1';
        $post['add_field'] = 'text...........9';
        TableDb::$log = [];

        $page    = self::page();
        $outcome = $page->handle($post + ['token' => self::token()], [], self::POST);

        $this->assertSame(['mapping_field_added', ''], $outcome);
        $this->assertStringEndsWith('#aa-import-mapping', $page->afterPost($outcome));
        $this->assertSame('', $page->outcomeOnceHtml());
        $this->assertSame([], TableDb::writes(), 'nothing saved');
        $html = self::pageHtml();
        $this->assertSame(['relation........', 'text...........9'], self::rowsOf($html));
        $this->assertStringNotContainsString('aa-import-unfilled', $html, 'the field asked for is in sight, not folded away');
        $this->assertSame('typed', self::valueOf($html, 'm[relation........][col]'), 'what was typed stays');
        $this->assertSame(['relation........'], self::rowsOf(self::pageHtml()), 'shown once');
    }

    public function test_fromPost_kindOutsideTheAllowedOnes_isRefused(): void
    {
        $editor = self::editor(kinds: ['column', 'text']);
        $post   = self::browserPost($editor->formHtml(self::mapping(), 'h', 1));
        $ok     = $post;
        $ok['m']['headline........'] = ['kind' => 'text', 'text' => 'x'];
        $this->assertContains(['to' => 'headline........', 't' => 'exactvalues', 'p' => ['new_content' => 'x']], $editor->fromPost($ok, self::mapping())[0]->rows);

        $post['m']['headline........'] = ['kind' => 'expr', 'expr' => '{x}'];
        $this->assertSame(['EXPRESSION', ''], self::refusal($post, $editor), 'a forged expression is refused as one');
        $post['m']['headline........'] = ['kind' => 'multi', 'expr' => '{x}'];
        $this->assertSame(['DEFINITION', ''], self::refusal($post, $editor));
    }

    public function test_fromPost_storedRowOfAKindNotAllowed_isKept(): void
    {
        $value = ['to' => 'text...........1', 't' => 'value', 'p' => ['new_flag' => 'h', 'new_content' => '{index:a}']];
        self::definition(['mapping' => self::json([$value, self::KEY_ROW])]);
        $editor = self::editor(kinds: ['column', 'text']);
        $html   = $editor->formHtml(self::mapping(), 'h', 1);

        $this->assertSame('keep', self::selected($html, 'm[text...........1][kind]'));
        $this->assertSame([$value, self::KEY_ROW], $editor->fromPost(self::browserPost($html), self::mapping())[0]->rows);
    }

    // ------------------------------------------------------------ round trip

    /** @return iterable<string, array{list<string>, string, string}> fields, mapping (storedMapping()), key bins */
    public static function storedMappings(): iterable
    {
        yield 'CSV from a URL' => [['headline........', 'text...........1'], 'csv', ''];
        yield 'addvalue, replace and param: rows' => [['headline........', 'relation........', 'text...........1', 'text...........2', 'category........'], 'mixed', (string) AA_BIN_ACTIVE];
        yield 'ČTK' => [['headline........', 'place..........3', 'publish_date....', 'full_text......1', 'expiry_date.....', 'source.........1', 'source_href.....', 'status_code.....'], 'ctk', (string) (AA_BIN_ALL & ~AA_BIN_TRASH)];
    }

    private static function storedMapping(string $name): Mapping
    {
        return match ($name) {
            'csv' => new Mapping([['to' => 'headline........', 't' => 'copyfield', 'p' => ['field2copy' => 'Název']], ['to' => 'text...........1', 't' => 'copyfield', 'p' => ['field2copy' => 'Datum: od']]], ['headline........']),
            'ctk' => (new CtkSource())->defaultMapping(),
            default => new Mapping([
                ['to' => 'text...........2', 't' => 'parsemulti', 'p' => ['source' => "{index:a}\n{index:b}", 'delimiter' => ';', 'new_flag' => 't']],
                ['to' => 'param:fld', 't' => 'copyfield', 'p' => ['field2copy' => 'val']],
                ['to' => 'category........', 't' => 'addvalue', 'p' => ['new_content' => 'x']],
                ['to' => 'headline........', 't' => 'value', 'p' => ['new_flag' => 'h', 'new_content' => "\n<p>{index:Popis}</p>"]],
                ['to' => 'text...........1', 't' => 'replace', 'p' => ['searchpattern' => '/a/', 'replacestring' => 'b']],
                ['to' => 'relation........', 't' => 'copyfield', 'p' => ['field2copy' => 'key']],
            ], ['relation........', 'headline........'], 'update', ['{a}', '{b}'], "{after}\n", '{index:keep}'),
        };
    }

    /** the form posted back as a browser posts it gives the stored mapping, and saving it changes nothing
     *  @param list<string> $fields */
    #[DataProvider('storedMappings')]
    public function test_formThenPost_storedMapping_comesBackEqual(array $fields, string $name, string $bins): void
    {
        self::fields(array_fill_keys($fields, 'F'));
        $stored = self::storedMapping($name);
        $def    = self::definition(['mapping' => $stored->toJson(), 'key_fields' => json_encode($stored->keyFields), 'store_mode' => $stored->storeMode,
            'validate' => json_encode($stored->validate), 'after_stream' => $stored->afterStream, 'filter' => $stored->filter, 'key_bins' => $bins]);

        $post = self::browserPost(self::pageHtml());
        [$back, $keyBins] = self::editor()->fromPost($post, $stored);

        $this->assertSame($stored->rows, $back->rows);
        $this->assertSame([$stored->keyFields, $stored->storeMode, $stored->validate, $stored->afterStream, $stored->filter], [$back->keyFields, $back->storeMode, $back->validate, $back->afterStream, $back->filter]);
        $this->assertSame($bins, ($keyBins === null) ? '' : (string) $keyBins);
        $this->assertSame('SAME', Service::changeMapping($def, $back, $keyBins, AuthGetUid(), Service::mappingHash($def))->code);
        $this->assertStringContainsString('nothing changed', self::act($post));
    }

    // ------------------------------------------------------------ the form

    public function test_formHtml_escapesFieldNamesSourceNamesAndValues(): void
    {
        self::fields(['headline........' => '<b>Head</b>', 'relation........' => 'Relation']);
        self::definition(['mapping' => self::json([['to' => 'headline........', 't' => 'value', 'p' => ['new_flag' => 't', 'new_content' => '</textarea><script>x</script>']], self::KEY_ROW])]);
        $pairs = [['source' => ['<i>col</i>' => '<script>v</script>', 'a"b' => '"q"'], 'result' => ['headline........' => ['<u>r</u>']], 'why' => '<s>']];

        $html = self::editor($pairs)->columnsHtml(self::mapping(), 1) . self::editor($pairs)->formHtml(self::mapping(), 'h', 1, ['m' => ['relation........' => ['kind' => 'column', 'col' => '"><img>']]], '<em>err</em>');

        foreach (['<b>Head', '<i>col', '<script>', '<u>r', '<em>err', '<img>', '<s>'] as $raw) {
            $this->assertStringNotContainsString($raw, $html, $raw);
        }
        $this->assertStringContainsString('&lt;/textarea&gt;&lt;script&gt;x&lt;/script&gt;', $html);
        $this->assertStringContainsString('data-aa-insert="{index:a&quot;b}"', $html);
        $this->assertStringContainsString('&lt;script&gt;v&lt;/script&gt;', $html);
    }

    public function test_formHtml_protectedField_hasNoRow(): void
    {
        $this->assertNotContains('password.......1', self::rowsOf(self::form()));
        $this->assertArrayNotHasKey('password.......1', MappingEditor::offered(self::slice()));
    }

    /** a field the store stamps with its time - the date of the last edit - is not offered: an import cannot fill
     *  it; the date of posting is, whoever manages the feeding stores it */
    public function test_offered_fieldOfNowOtherThanPostDate_isNot(): void
    {
        self::fields(['relation........' => 'Relation', 'post_date.......' => 'Post Date', 'last_edit.......' => 'Last Edit', 'date...........1' => 'Changed'], ['post_date.......', 'last_edit.......', 'date...........1'], ['post_date.......', 'last_edit.......', 'date...........1']);

        $this->assertSame(['relation........', 'post_date.......'], array_keys(MappingEditor::offered(self::slice())));
    }

    /** whoever manages the feeding of the slice maps a reader's password - from a column only, never the key */
    public function test_password_allowedUser_offeredAndNotHidden(): void
    {
        $this->assertArrayHasKey('password.......1', MappingEditor::offered(self::slice(), true));
        $editor = new MappingEditor(self::def(), self::slice(), [['source' => ['Heslo' => '***'], 'result' => null, 'why' => '']], true, MappingEditor::KINDS, passwords: true);

        $html = $editor->formHtml(self::mapping(), Service::mappingHash(self::def()), 1);

        $this->assertContains('password.......1', self::rowsOf($html));
        $kinds = [];
        foreach (self::controls($html) as $el) {
            if ($el->getAttribute('name') === 'm[password.......1][kind]') {
                foreach ($el->getElementsByTagName('option') as $option) {
                    $kinds[] = $option->getAttribute('value');
                }
            }
        }
        $this->assertSame(['none', 'column'], $kinds);
        foreach (['text', 'expr', 'delim', 'key'] as $input) {
            $this->assertStringNotContainsString('name="m[password.......1][' . $input . ']"', $html, $input);
        }
        $this->assertSame('none', self::selected($html, 'm[password.......1][kind]'), 'not filled in by the name of a column');

        $post = self::browserPost($html);
        $post['m']['password.......1'] = ['kind' => 'column', 'col' => 'Heslo'];
        $this->assertContains(['to' => 'password.......1', 't' => 'copyfield', 'p' => ['field2copy' => 'Heslo']], $editor->fromPost($post, self::mapping())[0]->rows);
        $post['m']['password.......1'] = ['kind' => 'text', 'text' => 'heslo'];
        $this->assertSame('DEFINITION', self::refusal($post, $editor)[0], 'one password for every reader');
        $post['m']['password.......1'] = ['kind' => 'column', 'col' => 'Heslo', 'delim' => ','];
        $this->assertSame('DEFINITION', self::refusal($post, $editor)[0], 'more hashes of one cell');
    }

    /** an empty mapping is not filled in with a password by the name of a column */
    public function test_password_allowedUser_notSuggested(): void
    {
        self::definition(['mapping' => self::json([]), 'key_fields' => '[]']);
        $editor = new MappingEditor(self::def(), self::slice(), [['source' => ['Password' => '***', 'Headline' => 'First'], 'result' => null, 'why' => 'NO_KEY']], true, MappingEditor::KINDS, passwords: true);

        $html = $editor->formHtml(self::mapping(), Service::mappingHash(self::def()), 1);

        $this->assertSame('column', self::selected($html, 'm[headline........][kind]'));
        $this->assertSame('none', self::selected($html, 'm[password.......1][kind]'));
    }

    /** the fields the import fills lead; the others wait in the same form, one click away */
    public function test_formHtml_unfilledFields_areFolded(): void
    {
        $html = self::form();

        [$filled, $rest] = explode('<details id="aa-import-unfilled"', $html);
        $this->assertSame(['relation........'], self::rowsOf($filled . '</form>'));
        $this->assertStringContainsString('The import fills 1 of the 4 fields of the slice', $html);
        $this->assertStringContainsString('<summary>Fields the import does not fill (3)</summary>', $rest);
        $this->assertStringContainsString('name="m[headline........][kind]"', $rest, 'still fields of the form');

        // a refused post keeps what was typed for an unfilled field in sight
        $typed = self::editor()->formHtml(self::mapping(), 'h', 1, ['m' => ['headline........' => ['kind' => 'text', 'text' => 'x']]], 'refused');
        $this->assertContains('headline........', self::rowsOf(explode('<details id="aa-import-unfilled"', $typed)[0] . '</form>'));
    }

    /** each column of the source says which fields the mapping stores it in */
    public function test_columnsHtml_saysWhereAColumnGoes(): void
    {
        self::definition(['mapping' => self::json([self::KEY_ROW, ['to' => 'headline........', 't' => 'value', 'p' => ['new_flag' => 't', 'new_content' => 'x {index:title} y']]])]);
        $pairs = [['source' => ['key' => 'k1', 'title' => 'T', 'spare' => 's'], 'result' => [], 'why' => '']];

        $html = self::editor($pairs)->columnsHtml(self::mapping(), 1);

        $cells = [];
        foreach ((new \DOMXPath(self::dom($html)))->query('//table[@class="aa-import-cols"]/tbody/tr') ?: [] as $tr) {
            $cells[] = array_map(static fn(\DOMNode $td): string => trim($td->textContent), iterator_to_array($tr->childNodes));
        }
        $this->assertSame([['{index:key}', 'k1', 'Relation'], ['{index:title}', 'T', 'Headline'], ['{index:spare}', 's', 'nowhere']], $cells);
    }

    public function test_formHtml_idAndCounterFields_haveNoRow(): void
    {
        $this->assertEqualsCanonicalizing(['headline........', 'relation........', 'text...........1', 'text...........2'], self::rowsOf(self::form()));
    }

    public function test_formHtml_smallSlice_listsEveryOfferedField(): void
    {
        self::bigSlice(MappingEditor::ALL_ROWS_UP_TO);
        $html = self::form();

        $this->assertCount(MappingEditor::ALL_ROWS_UP_TO, self::rowsOf($html));
        $this->assertSame('none', self::selected($html, 'm[text...........9][kind]'));
        $this->assertStringNotContainsString('name="add_field"', $html);
    }

    public function test_formHtml_bigSlice_listsOnlyMappedFieldsAndOffersToAddOne(): void
    {
        self::bigSlice(200);
        self::definition(['mapping' => self::json([['to' => 'text..........50', 't' => 'copyfield', 'p' => ['field2copy' => 'x']], self::KEY_ROW])]);
        $html = self::form();

        $this->assertSame(['relation........', 'text..........50'], self::rowsOf($html), 'in the order of the slice');
        $this->assertLessThan(1000, count(self::controls($html)));
        $options = [];
        foreach ((new \DOMXPath(self::dom($html)))->query('//select[@name="add_field"]/option') ?: [] as $option) {
            $options[] = $option instanceof \DOMElement ? $option->getAttribute('value') : '';
        }
        $this->assertCount(199, $options, 'the unmapped ones and the empty choice');
        $this->assertNotContains('text..........50', $options);
        $this->assertNotContains('id..............', $options);
    }

    // ------------------------------------------------------------ an empty mapping starts with the columns named as the fields

    /** the form of an empty mapping over the sample $pairs of a current dry run */
    private static function emptyForm(array $pairs, bool $current = true, array $posted = []): string
    {
        self::definition(['mapping' => self::json([]), 'key_fields' => '[]']);
        return self::editor($pairs, $current)->formHtml(self::mapping(), Service::mappingHash(self::def()), 1, $posted);
    }

    /** shown as if typed - the row is among the filled ones, the reminder to save is on - and nothing is ticked as the key */
    public function test_formHtml_emptyMapping_startsWithTheColumnsNamedAsTheFields(): void
    {
        $pairs = [['source' => ['code' => 'A-1', 'Headline' => 'First', 'text...........2' => 'x'], 'result' => null, 'why' => 'NO_KEY']];

        $html = self::emptyForm($pairs);

        $this->assertSame('column', self::selected($html, 'm[headline........][kind]'));
        $this->assertSame('Headline', self::valueOf($html, 'm[headline........][col]'));
        $this->assertSame('text...........2', self::valueOf($html, 'm[text...........2][col]'), 'a column called as the field id');
        $this->assertSame('none', self::selected($html, 'm[text...........1][kind]'));
        $this->assertStringContainsString('Filled in by the names of the columns of the source: 2. Nothing of it is saved yet', self::text($html));
        $this->assertDoesNotMatchRegularExpression('~\[key\]" value="1" checked~', $html, 'the key is left to the user');
        $this->assertDoesNotMatchRegularExpression('~class="aa-import-unsaved" hidden~', $html, 'what the form shows is not what is saved');
        $this->assertMatchesRegularExpression('~<tbody>.*data-aa-field="headline\.{8}".*</tbody></table></div><details id="aa-import-unfilled"~s', $html, 'among the fields the import fills');
        $this->assertSame('[]', json_encode(self::mapping()->rows), 'nothing is saved by showing the form');
        $this->assertStringContainsString('The import fills 0 of the ', self::text($html), 'suggested rows fill nothing yet');
    }

    /** a file exported from the slice carries the id of the item: the key starts as that column - still to be saved */
    public function test_formHtml_emptyMapping_aaExport_startsWithTheItemIdKey(): void
    {
        $pairs = [['source' => ['Headline (headline........)' => 'First', 'Item ID (unpacked_id.....)' => 'e078a8e4e3dc7451cbca560148de11a9'], 'result' => null, 'why' => 'NO_KEY']];

        $form  = static function (array $pairs): string {
            self::csv('core:csvfile', ['mapping' => self::json([]), 'key_fields' => '[]']);
            return self::editor($pairs)->formHtml(self::mapping(), Service::mappingHash(self::def()), 1);
        };

        $html = $form($pairs);

        $this->assertMatchesRegularExpression('~name="keyless" value="item" checked~', $html);
        $this->assertSame('Item ID (unpacked_id.....)', self::valueOf($html, 'id_column'));
        $this->assertSame('', self::mapping()->idColumn, 'nothing is saved by showing the form');
        $this->assertSame(['item', 'Item ID (unpacked_id.....)'], [self::browserPost($html)['keyless'] ?? null, self::browserPost($html)['id_column'] ?? null], 'a save takes it');

        $html = $form([['source' => ['Headline' => 'First', 'id' => 'x'], 'result' => null, 'why' => 'NO_KEY']]);
        $this->assertDoesNotMatchRegularExpression('~name="keyless" value="item" checked~', $html, 'no column of an AA export');
    }

    /** an empty mapping the user saved is a choice: saving an option later must not write guessed rows with it */
    public function test_formHtml_emptyMappingSavedByHand_noSuggestion(): void
    {
        self::definition(['mapping' => self::json([]), 'key_fields' => '[]', 'mapping_edited' => '1']);

        $html = self::editor([['source' => ['Headline' => 'First'], 'result' => null, 'why' => '']])->formHtml(self::mapping(), Service::mappingHash(self::def()), 1, []);

        $this->assertSame('none', self::selected($html, 'm[headline........][kind]'));
        $this->assertStringNotContainsString('Filled in by the names', self::text($html));
    }

    /** a column the sample cut off is known by its name: a field called so gets it, a date field does not - no value to tell by */
    public function test_formHtml_emptyMapping_columnPastTheSample(): void
    {
        $html = self::emptyForm([['source' => ['code' => 'A-1'], 'names' => ['Headline', 'publish_date....', 2024], 'result' => null, 'why' => 'NO_KEY']]);

        $this->assertSame('Headline', self::valueOf($html, 'm[headline........][col]'));
        $this->assertStringContainsString('Filled in by the names of the columns of the source: 1.', self::text($html));
    }

    /** a post of the form as it came saves the suggested rows - with the key the user ticked */
    public function test_formThenPost_emptyMapping_savesTheSuggestedRows(): void
    {
        $pairs = [['source' => ['Headline' => 'First'], 'result' => null, 'why' => 'NO_KEY']];
        $post  = self::browserPost(self::emptyForm($pairs));
        $post['m']['headline........']['key'] = '1';

        $mapping = self::editor($pairs)->fromPost($post, self::mapping())[0];

        $this->assertSame([['to' => 'headline........', 't' => 'copyfield', 'p' => ['field2copy' => 'Headline']]], $mapping->rows);
        $this->assertSame(['headline........'], $mapping->keyFields);
    }

    /** @return array<string, array{string, bool, array<string, mixed>}> */
    public static function noSuggestion(): array
    {
        return [
            'the mapping has a row'            => [self::NO_PARAM_MAPPING, true, []],
            'a dry run of other settings'      => ['', false, []],
            'a refused post is shown as typed' => ['', true, ['m' => ['relation........' => ['kind' => 'text', 'text' => 'x']], 'store_mode' => 'insert']],
        ];
    }

    /** @param array<string, mixed> $posted */
    #[DataProvider('noSuggestion')]
    public function test_formHtml_noSuggestion(string $mapping, bool $current, array $posted): void
    {
        $pairs = [['source' => ['Headline' => 'First'], 'result' => null, 'why' => '']];
        self::definition(($mapping === '') ? ['mapping' => self::json([]), 'key_fields' => '[]'] : []);

        $html = self::editor($pairs, $current)->formHtml(self::mapping(), Service::mappingHash(self::def()), 1, $posted);

        $this->assertSame('none', self::selected($html, 'm[headline........][kind]'));
        $this->assertStringNotContainsString('Filled in by the names', self::text($html));
    }

    /** a form for who may not write expressions offers none: no kind, no input, neither the filter, the
     *  checks and the expression after the import, nor a reset from the source, whose mapping may hold
     *  them. An empty mapping starts without one too: a date column that would need {timestamp} gets no
     *  row - copied, its text would store a date of 1970 - one of timestamps is copied */
    public function test_formHtml_withoutExpressions_offersAndSuggestsNone(): void
    {
        self::fields(['headline........' => 'Headline', 'publish_date....' => 'Published', 'expiry_date.....' => 'Expiry'], ['publish_date....', 'expiry_date.....']);
        self::definition(['mapping' => self::json([]), 'key_fields' => '[]']);
        $pairs = [['source' => ['Headline' => 'First', 'Published' => '2026-12-01', 'Expiry' => '1764547200'], 'result' => null, 'why' => 'NO_KEY']];

        $editor = self::editor($pairs, true, ['column', 'text']);
        $html   = $editor->formHtml(self::mapping(), Service::mappingHash(self::def()), 1) . $editor->columnsHtml(self::mapping(), 1);

        $this->assertSame(['column', 'Headline'], [self::selected($html, 'm[headline........][kind]'), self::valueOf($html, 'm[headline........][col]')]);
        $this->assertSame(['column', 'Expiry'], [self::selected($html, 'm[expiry_date.....][kind]'), self::valueOf($html, 'm[expiry_date.....][col]')]);
        $this->assertSame('none', self::selected($html, 'm[publish_date....][kind]'));
        foreach (['{timestamp', 'value="expr"', '[expr]', 'name="filter"', 'name="validate[]"', 'name="after_stream"', 'data-aa-insert', 'mapreset'] as $absent) {
            $this->assertStringNotContainsString($absent, $html, $absent);
        }

        $all = self::editor($pairs)->formHtml(self::mapping(), Service::mappingHash(self::def()), 1) . self::editor($pairs)->columnsHtml(self::mapping(), 1);
        $this->assertSame(['expr', '{timestamp:{index:Published}}'], [self::selected($all, 'm[publish_date....][kind]'), self::valueOf($all, 'm[publish_date....][expr]')]);
        foreach (['name="filter"', 'data-aa-insert', 'mapreset'] as $present) {
            $this->assertStringContainsString($present, $all, $present);
        }
    }

    /** a big slice lists only the fields asked for: the suggested ones are among them */
    public function test_formHtml_emptyMapping_bigSlice_listsTheSuggestedFields(): void
    {
        self::bigSlice(200);
        $pairs = [['source' => ['Text 150' => 'x', 'other' => 'y'], 'result' => null, 'why' => '']];

        $html = self::emptyForm($pairs);

        $this->assertSame(['text.........150'], self::rowsOf($html));
        $this->assertSame('Text 150', self::valueOf($html, 'm[text.........150][col]'));
    }

    /** the name of a column comes from the file */
    public function test_formHtml_emptyMapping_columnNameEscaped(): void
    {
        self::fields(['headline........' => '<b>"T"</b>']);
        $pairs = [['source' => ['<b>"T"</b>' => 'x'], 'result' => null, 'why' => '']];

        $html = self::emptyForm($pairs);

        $this->assertStringContainsString('value="&lt;b&gt;&quot;T&quot;&lt;/b&gt;"', $html);
        $this->assertStringNotContainsString('<b>"T"</b>', $html);
    }

    /** the save is the button of the other forms, in a bar above and under the long form, with Cancel back
     *  to the tab; the buttons of the other forms are not marked as sent once - the mark would stay in this
     *  form and refuse its save */
    public function test_formHtml_saveBars(): void
    {
        self::bigSlice(4);
        $html = self::form();

        $this->assertSame(2, substr_count($html, ' name="update"'));
        $this->assertSame(1, substr_count($html, 'class="aa-tab-buttons-wrap"'));
        $this->assertSame(2, preg_match_all('~<input type="button" name="cancel"[^>]* data-url="[^"]*tab=mapping"~', $html));
        $this->assertMatchesRegularExpression('~<input type="submit" name="mapreset"[^>]* form="aa-import-mapreset"[^>]* class="btn-l btn-secondary aa-once"~', $html);
    }

    public function test_formHtml_endMark_isTheLastInput(): void
    {
        foreach ([4, 70] as $fields) {
            self::bigSlice($fields);
            // the buttons of the bar under it carry no value of the mapping
            $controls = array_filter(self::controls(self::form()), static fn(\DOMElement $el): bool => !in_array($el->getAttribute('type'), ['submit', 'button'], true));
            $this->assertSame('end', end($controls)?->getAttribute('name'), "$fields fields");
        }
    }

    /** an admin page in a single-byte charset would post its own, and every text would be refused as not UTF-8 */
    public function test_formHtml_postsUtf8WhateverThePageCharset(): void
    {
        $form = (new \DOMXPath(self::dom(self::form())))->query('//form[@id="aa-import-mapform"]')?->item(0);
        $this->assertInstanceOf(\DOMElement::class, $form);
        $this->assertSame('UTF-8', $form->getAttribute('accept-charset'));
    }

    /** Enter in a text input clicks the first submit button of the form: it must save, not add a field */
    public function test_formHtml_defaultButton_saves(): void
    {
        foreach ([4, 70] as $fields) {
            self::bigSlice($fields);
            $first = (new \DOMXPath(self::dom(self::form())))->query('//form[@id="aa-import-mapform"]//button[not(@type) or @type="submit"][not(@form) or @form="aa-import-mapform"]')?->item(0);
            $this->assertInstanceOf(\DOMElement::class, $first, "$fields fields");
            $this->assertFalse($first->hasAttribute('name'), "$fields fields: it posts no add");
            $this->assertSame('-1', $first->getAttribute('tabindex'));
            $this->assertSame('true', $first->getAttribute('aria-hidden'));
        }
    }

    public function test_formHtml_columnRowWithoutAColumn_isKept(): void
    {
        $row = ['to' => 'text...........1', 't' => 'copyfield', 'p' => ['field2copy' => ' ']];
        self::definition(['mapping' => self::json([$row, self::KEY_ROW])]);
        $html = self::form();

        $this->assertSame('keep', self::selected($html, 'm[text...........1][kind]'), 'as a column row it would be refused on every save');
        $this->assertSame([$row, self::KEY_ROW], self::read(self::browserPost($html))->rows);
    }

    public function test_formHtml_columnNotInTheCurrentSample_isMarked(): void
    {
        self::definition(['mapping' => self::json([['to' => 'headline........', 't' => 'copyfield', 'p' => ['field2copy' => 'Titel']], self::KEY_ROW])]);
        $pairs = [['source' => ['key' => '1', 'Title' => 'A'], 'result' => [], 'why' => '']];

        $html = self::editor($pairs)->formHtml(self::mapping(), 'h', 1);

        $values = self::valueCells($html);
        $this->assertStringContainsString('Not among the columns the source showed last time', $values['headline........']);
        $this->assertStringNotContainsString('Not among', $values['relation........']);
        $this->assertStringNotContainsString('Not among', self::editor()->formHtml(self::mapping(), 'h', 1), 'no dry run, no warning');
    }

    /** the columns shown leave out some the source has - a name like a secret's, those past the first ones */
    public function test_formHtml_columnTheSourceHasButTheListLeavesOut_isNotMarked(): void
    {
        self::definition(['mapping' => self::json([['to' => 'headline........', 't' => 'copyfield', 'p' => ['field2copy' => 'author_token']], self::KEY_ROW])]);
        $pairs = [['source' => ['key' => '1'], 'names' => ['key', 'author_token'], 'result' => [], 'why' => '']];

        $html = self::editor($pairs)->formHtml(self::mapping(), 'h', 1);

        $this->assertStringNotContainsString('Not among', self::valueCells($html)['headline........']);
        $this->assertStringNotContainsString('{index:author_token}', $html, 'the list of columns stays as it was');
    }

    public function test_formHtml_noPairs_asksForADryRun(): void
    {
        self::definition();
        $html = self::page()->config()->mappingHtml();

        $this->assertStringContainsString('a dry run reads them', self::text($html));
        $this->assertFalse(self::submit($html, 'Dry run')->hasAttribute('disabled'));
        $this->assertSame('aa-import-mapdry', self::submit($html, 'Dry run')->getAttribute('form'));
        $this->assertStringContainsString('data-aa-insert="{index:key}"', $html, 'the columns the stored rows copy');
    }

    /** the column of a row is chosen from the columns the page knows; one the row names that the source no longer has stays an option */
    public function test_formHtml_column_isChosenFromTheKnownOnes(): void
    {
        self::definition(['mapping' => self::json([['to' => 'headline........', 't' => 'copyfield', 'p' => ['field2copy' => 'gone']], self::KEY_ROW])]);
        $pairs = [['source' => ['key' => '1', '2024' => 'x'], 'names' => ['key', '2024', 'past the sample'], 'result' => [], 'why' => '']];

        $html = self::editor($pairs)->formHtml(self::mapping(), 'h', 1);

        $options = static function (string $name) use ($html): array {
            foreach (self::controls($html) as $el) {
                if ($el->getAttribute('name') === $name) {
                    self::assertSame('select', $el->nodeName);
                    return array_map(static fn(\DOMElement $o): string => $o->getAttribute('value'), iterator_to_array($el->getElementsByTagName('option')));
                }
            }
            throw new \LogicException("No control $name");
        };
        $this->assertSame(['', 'key', '2024', 'past the sample', 'gone'], $options('m[headline........][col]'));
        $this->assertSame('gone', self::valueOf($html, 'm[headline........][col]'), 'a look at the form does not change the row');
        $this->assertSame('key', self::valueOf($html, 'm[relation........][col]'));
        $this->assertSame('', self::valueOf($html, 'm[text...........1][col]'), 'a row not filled yet names none');
        $this->assertSame(self::mapping()->toJson(), self::read(self::browserPost($html))->toJson(), 'posted back unchanged, it is the stored mapping');
    }

    /** no column is known - nothing was read yet, nothing copies one: the name is typed */
    public function test_formHtml_column_isTypedWhileNoneIsKnown(): void
    {
        self::definition(['mapping' => self::json([]), 'key_fields' => '[]']);
        $html = self::editor()->formHtml(self::mapping(), 'h', 1);

        $this->assertMatchesRegularExpression('~<input type="text" name="m\[headline\.{8}\]\[col\]" list="aa-import-columns" autocomplete="off">~', $html);
    }

    /** without a sample of the source - an import fed by a file, a source never read - the page knows only
     *  the columns the stored rows copy: another one can be typed, those offered as hints */
    public function test_formHtml_column_isTypedWithoutASample_theStoredOnesOffered(): void
    {
        self::definition();
        $html = self::editor()->formHtml(self::mapping(), 'h', 1);

        $this->assertMatchesRegularExpression('~<input type="text" name="m\[relation\.{8}\]\[col\]" value="key" list="aa-import-columns" autocomplete="off">~', $html);
        $this->assertSame(1, substr_count($html, '<datalist id="aa-import-columns"><option value="key"></datalist>'));
        $this->assertStringNotContainsString('<datalist', self::editor([['source' => ['key' => '1'], 'result' => [], 'why' => '']])->formHtml(self::mapping(), 'h', 1), 'a select needs no list');
    }

    /** Run stores items with the saved mapping: a form that shows another one - sent and refused - has it off */
    public function test_formHtml_run_isOffWhileTheFormDiffersFromTheSavedMapping(): void
    {
        self::definition();
        $post = self::changed(['headline........' => ['kind' => 'text', 'text' => 'Mine']]);

        $html = self::editor()->formHtml(self::mapping(), 'h', 1, $post, 'refused');

        $this->assertSame('Save the mapping first.', self::submit($html, 'Run')->getAttribute('title'));
        $this->assertTrue(self::submit($html, 'Run')->hasAttribute('disabled'));
        $this->assertFalse(self::submit($html, 'Dry run')->hasAttribute('disabled'));
        $this->assertStringContainsString('aa-once', self::submit($html, 'Run')->getAttribute('class'));
    }

    /** the last step of setting an import up is its start: Run stands with the mapping, and its run is watched where the runs are */
    public function test_formHtml_run_startsFromTheMappingAndGoesToTheRuns(): void
    {
        self::definition();
        $html = self::page()->config()->mappingHtml();

        $this->assertFalse(self::submit($html, 'Run')->hasAttribute('disabled'));
        $this->assertSame('aa-import-maprun', self::submit($html, 'Run')->getAttribute('form'));
        $this->assertMatchesRegularExpression('~<form method="post" action="[^"]*" id="aa-import-maprun" class="aa-import-actions">.*name="action" value="run"~', $html);

        $page = self::page();
        $this->assertStringEndsWith('tab=status#aa-import-open', $page->afterPost((array) $page->handle(['action' => 'run', 'token' => self::token()], [], self::POST, ['tab' => 'mapping'])));
        $this->assertSame('', self::submit($html, 'Dry run')->getAttribute('disabled'));
    }

    public function test_formHtml_stalePairs_sayTheMappingChanged(): void
    {
        $pairs = [['source' => ['key' => 'k1'], 'result' => ['relation........' => ['k1']], 'why' => '']];
        self::dryRun($pairs);
        $html = self::pageHtml();
        $this->assertStringNotContainsString('changed since this dry run', $html);
        $this->assertStringContainsString('data-aa-insert="{index:key}"', $html);
        $this->assertSame('k1', self::rowCells($html)['relation........'] ?? null, 'the result for the sample');

        self::storedSet(self::DEF, 'filter', '{index:x}');

        $this->assertStringContainsString('The mapping or the settings of the source changed since this dry run', self::pageHtml());
    }

    /** a post refused as stale is shown again: what it changes against the mapping saved meanwhile shows
     *  also the saved value - another save would undo it */
    public function test_formHtml_stalePost_showsWhatIsSavedWhereItDiffers(): void
    {
        $post = self::changed(['headline........' => ['kind' => 'text', 'text' => "Mine\r\nsecond"]]);
        $post['filter']     = '{index:x}';
        $post['store_mode'] = 'insert';
        unset($post['m']['relation........']['key']);

        $html  = self::editor()->formHtml(self::mapping(), 'h', 1, $post, 'stale', [], true);
        $cells = self::valueCells($html);

        $this->assertStringContainsString('Saved now: do not import', $cells['headline........']);
        $this->assertStringContainsString('Saved now: copyfield field2copy key · the key', $cells['relation........'], 'the key box differs');
        $this->assertStringNotContainsString('Saved now', $cells['text...........1'], 'a row as it is saved');
        $this->assertSame(2, substr_count($html, 'class="aa-import-differs"'));
        $text = self::text($html);
        $this->assertStringContainsString('Saved now: —', $text, 'no filter saved');
        $this->assertStringContainsString('Saved now: Update existing items and insert new ones', $text);
        $this->assertSame(4, substr_count($text, 'Saved now:'), 'not where the bins, checks and expression after a stream are as saved');
    }

    /** a post refused for another reason differs from the stored mapping by the edits it brings */
    public function test_formHtml_refusedPost_marksNothing(): void
    {
        $post = self::changed(['headline........' => ['kind' => 'text', 'text' => 'Mine']]);

        $html = self::editor()->formHtml(self::mapping(), 'h', 1, $post, 'refused');

        $this->assertStringNotContainsString('Saved now', $html);
        $this->assertStringNotContainsString('aa-import-differs', $html);
    }

    /** the post of the form as made, refused as stale against the same mapping: nothing differs, also not by the line ends of a text area */
    public function test_formHtml_stalePostAsStored_marksNothing(): void
    {
        self::definition(['mapping' => self::json([['to' => 'headline........', 't' => 'value', 'p' => ['new_flag' => 't', 'new_content' => "{index:a}\n{index:b}"]], self::KEY_ROW]), 'filter' => "{index:x}\n1"]);
        $post = self::browserPost(self::form());

        $this->assertStringNotContainsString('Saved now', self::editor()->formHtml(self::mapping(), 'h', 1, $post, 'stale', [], true));
    }

    /** the settings make what the source reads: a dry run with others shows other columns */
    public function test_formHtml_pairsOfOtherSettings_sayTheyChanged(): void
    {
        self::dryRun([['source' => ['key' => 'k1'], 'result' => [], 'why' => '']]);
        $this->assertStringNotContainsString('changed since this dry run', self::pageHtml());

        self::storedSet(self::DEF, 'settings', '{"region":"other"}');

        $this->assertStringContainsString('The mapping or the settings of the source changed since this dry run', self::pageHtml());
    }

    public function test_formHtml_pairsOfAnotherSource_areNotShown(): void
    {
        $run      = self::dryRun([['source' => ['theirs' => 'v'], 'result' => [], 'why' => '']]);
        $snapshot = json_decode(self::stored($run)['snapshot'], true);
        self::storedSet($run, 'snapshot', json_encode(['source' => 'custom:other'] + $snapshot, JSON_THROW_ON_ERROR));

        $html = self::pageHtml();

        $this->assertStringNotContainsString('theirs', $html);
        $this->assertStringContainsString('a dry run reads them', self::text($html), 'as without a dry run');
    }

    /** a check of the source reads its first rows: the mapping is written from them before any dry run */
    public function test_formHtml_rowsOfACheck_giveTheColumns(): void
    {
        $check = self::dryRun([['source' => ['fromcheck' => 'v'], 'result' => null, 'why' => Run::SOURCE_ONLY]]);
        self::storedSet($check, 'mode', 'check');
        self::storedSet($check, 'dry', '');

        $html = self::pageHtml();

        $this->assertStringContainsString('{index:fromcheck}', $html);
        $text = self::text($html);
        $this->assertStringContainsString('Sample row of the last check of the source', $text);
        $this->assertStringContainsString('A dry run shows what the mapping makes of it.', $text);
        $this->assertStringNotContainsString('changed since this dry run', $text);
        $this->assertStringNotContainsString('a dry run reads them', $text);
    }

    /** a dry run of the settings the import has shows the result too, so it goes first; the rows of a
     *  check of other settings are of another source */
    public function test_formHtml_rowsOfACheck_afterADryRunOfTheseSettingsOnly(): void
    {
        $check = self::dryRun([['source' => ['fromcheck' => 'v'], 'result' => null, 'why' => Run::SOURCE_ONLY]]);
        self::storedSet($check, 'mode', 'check');
        self::storedSet($check, 'dry', '');
        self::dryRun([['source' => ['fromdry' => 'v'], 'result' => [], 'why' => '']]);

        $html = self::pageHtml();
        $this->assertStringContainsString('{index:fromdry}', $html);
        $this->assertStringNotContainsString('fromcheck', $html);

        self::storedSet(self::DEF, 'settings', '{"region":"other"}');
        $html = self::pageHtml();
        $this->assertStringContainsString('{index:fromdry}', $html, 'no check of the new settings yet: the old dry run, marked');
        $this->assertStringContainsString('changed since this dry run', $html);
        $this->assertStringNotContainsString('fromcheck', $html);
    }

    /** the file may get other columns after the dry run: a newer check that read other columns tells
     *  what the source has now - also one that failed, on the columns the mapping names */
    public function test_formHtml_newerCheckWithOtherColumns_goesBeforeTheDryRun(): void
    {
        $dry   = self::dryRun([['source' => ['fromdry' => 'v'], 'result' => [], 'why' => '']]);
        $check = self::dryRun([['source' => ['fromdry' => 'v'], 'result' => null, 'why' => Run::SOURCE_ONLY]]);
        self::storedSet($dry, 'started', '1000');
        foreach (['mode' => 'check', 'dry' => '', 'started' => '2000'] as $property => $value) {
            self::storedSet($check, $property, $value);
        }
        $this->assertStringNotContainsString('Sample row of the last check of the source', self::text(self::pageHtml()), 'the same columns: the dry run, which shows the result too');

        self::storedSet($check, 'pairs', json_encode([['source' => ['renamed' => 'v'], 'result' => null, 'why' => Run::SOURCE_ONLY]], JSON_THROW_ON_ERROR));
        self::storedSet($check, 'state', Run::ENDED);
        self::storedSet($check, 'error_code', 'COLUMNS');
        $html = self::pageHtml();
        $this->assertStringContainsString('{index:renamed}', $html);
        $this->assertStringNotContainsString('fromdry', $html);
    }

    public function test_formHtml_columnWithABrace_hasNoInsertButton(): void
    {
        $pairs = [['source' => ['a{b' => '1', 'c}' => '2', 'Datum: od' => '3', 'Kč (s DPH)' => '4', 'x##Sx1' => '5', 'y~@|_z' => '6'], 'result' => [], 'why' => '']];

        $html = self::editor($pairs)->columnsHtml(self::mapping(), 1);

        $inserts = [];
        foreach ((new \DOMXPath(self::dom($html)))->query('//button[@data-aa-insert]') ?: [] as $b) {
            $inserts[] = $b instanceof \DOMElement ? $b->getAttribute('data-aa-insert') : '';
        }
        $this->assertSame(['{index:Datum#: od}', '{index:Kč (s DPH)}'], $inserts, 'a separator AA uses inside parameters would split the name');
        $this->assertStringContainsString('a{b', self::text($html), 'listed all the same');
        $this->assertStringContainsString('x##Sx1 (the name holds ##S', self::text($html));
        $this->assertStringContainsString('y~@|_z (the name holds ~@|_', self::text($html));
        $this->assertSame('button', (new \DOMXPath(self::dom($html)))->query('//button[@data-aa-insert]')?->item(0)?->attributes?->getNamedItem('type')?->nodeValue, 'it sends nothing');
        $this->assertGreaterThan(0, (new \DOMXPath(self::dom(self::editor($pairs)->formHtml(self::mapping(), 'h', 1))))->query('//textarea[@data-aa-expr]')?->length, 'the expressions are marked for the script');
    }

    public function test_formHtml_refusedPost_showsThePostedValues(): void
    {
        $post = self::changed(['headline........' => ['kind' => 'expr', 'expr' => "{typed}\r\nline", 'flag' => 'h', 'key' => '1']]);
        $post['filter'] = '{mine}';
        $post['m']['relation........']['kind'] = 'none';

        $msg = self::act($post);

        $this->assertStringContainsString('The mapping does not fill the key field relation.........', $msg);
        $this->assertSame(self::NO_PARAM_MAPPING, self::stored(self::DEF)['mapping']);
        $html = self::pageHtml();
        $this->assertSame('expr', self::selected($html, 'm[headline........][kind]'));
        // libxml versions differ in whether they normalise the line end of a textarea
        $this->assertSame("{typed}\nline", str_replace("\r\n", "\n", self::valueOf($html, 'm[headline........][expr]')));
        $this->assertSame('none', self::selected($html, 'm[relation........][kind]'));
        $this->assertSame('{mine}', self::valueOf($html, 'filter'));
        $this->assertStringContainsString('The mapping does not fill the key field relation.........', self::text($html), 'the form says why');
        $this->assertSame('copyfield', json_decode(self::stored(self::DEF)['mapping'], true)['rows'][0]['t']);
        $this->assertSame('key', self::valueOf(self::pageHtml(), 'm[relation........][col]'), 'once: then the stored mapping again');
    }

    public function test_formHtml_resultColumn_showsTheChosenSample(): void
    {
        $pairs = [
            ['source' => ['key' => 'k1'], 'result' => ['relation........' => ['k1']], 'why' => ''],
            ['source' => ['key' => 'k2'], 'result' => ['relation........' => ['k2', '<b>']], 'why' => 'SAME'],
        ];
        $editor = self::editor($pairs);

        $this->assertSame('k1', self::rowCells($editor->formHtml(self::mapping(), 'h', 1))['relation........']);
        $html = $editor->columnsHtml(self::mapping(), 2) . $editor->formHtml(self::mapping(), 'h', 2);
        $this->assertSame('k2<b>', self::rowCells($html)['relation........']);
        $this->assertStringContainsString('It would stay unchanged', self::text($html));
        $this->assertStringContainsString('save the changes first', self::text($html), 'the links and Dry run lose what is not saved');
        $this->assertMatchesRegularExpression('~<small class="aa-import-unsaved" hidden>[^<]*save the changes first~', $html, 'a reminder for a changed form only - the script shows it - not a reason beside a disabled button');
        $this->assertMatchesRegularExpression('~<small class="aa-import-unsaved">[^<]*save the changes first~', $editor->formHtml(self::mapping(), 'h', 1, ['m' => []]), 'a form shown again with what was typed is changed already');
        $this->assertStringContainsString('sample=1', $html, 'a link to the other');
        $this->assertSame('k2<b>', self::rowCells($editor->formHtml(self::mapping(), 'h', 99))['relation........'], 'past the last: the last');
    }

    public function test_formHtml_itemError_isSaidInWords(): void
    {
        foreach (['VALIDATE' => 'it failed a check before storing', 'COMPLETE' => 'it could not be completed', 'STORE' => 'storing failed'] as $why => $words) {
            $html = self::text(self::editor([['source' => ['key' => 'k1'], 'result' => null, 'why' => $why]])->columnsHtml(self::mapping(), 1));
            $this->assertStringContainsString("It would not be stored: $words", $html);
            $this->assertStringNotContainsString($why, $html);
        }
    }

    public function test_formHtml_allowedKinds_offersOnlyThose(): void
    {
        $options = static function (string $html): array {
            $values = [];
            foreach ((new \DOMXPath(self::dom($html)))->query('//select[@name="m[headline........][kind]"]/option') ?: [] as $o) {
                $values[] = $o instanceof \DOMElement ? $o->getAttribute('value') : '';
            }
            return $values;
        };

        $this->assertSame(['none', 'column', 'text', 'expr'], $options(self::form()));
        $this->assertSame(['none', 'column', 'text'], $options(self::editor(kinds: ['text', 'column'])->formHtml(self::mapping(), 'h', 1)));
    }

    /** nothing to read for a dry run until a file is uploaded: no button that would only refuse */
    public function test_formHtml_fileSource_hasNoDryRun(): void
    {
        self::sources('upload');
        self::definition(['source' => 'custom:file']);

        $html = self::page()->config()->mappingHtml();

        $this->assertStringNotContainsString('>Dry run<', $html);
        $this->assertStringNotContainsString('aa-import-mapdry', $html);
        $this->assertStringNotContainsString(DetailPage::reasonText('NEEDS_FILE'), $html);
        $this->assertFalse(self::submit($html, 'Save mapping')->hasAttribute('disabled'));
    }

    /** a start of an import fed by a file would only be refused: the page offers its upload form instead */
    public function test_startHtml_fileSource_offersTheUploadNotStarts(): void
    {
        self::sources('upload');
        self::definition(['source' => 'custom:file']);

        $html = self::actions(self::page(), time());

        $this->assertStringNotContainsString('value="run"', $html);
        $this->assertStringContainsString('<input type="file"', $html);
    }

    /** a source without settings: no settings could change the mapping, so no text says they no longer do */
    public function test_handle_mapping_sourceWithoutSettings_saysNothingOfSettings(): void
    {
        self::sources('upload');
        self::definition(['source' => 'custom:file']);
        $this->assertStringContainsString('The mapping is as the source gives it.', self::pageHtml());

        $saved = self::act(self::changed(['text...........1' => ['kind' => 'text', 'text' => 'x']]));

        $this->assertStringContainsString('The mapping is saved.', $saved);
        $this->assertStringNotContainsString('settings', $saved);
        $html = self::pageHtml();
        $this->assertStringContainsString('The mapping was edited by hand. ', $html);
        $this->assertStringNotContainsString('stored settings', $html, 'the help of the reset');
        $this->assertStringNotContainsString('settings', DetailConfig::outcomeHtml('mapping_reset', 'MARK_ONLY_NO_SETTINGS'));
    }

    public function test_formHtml_fileSource_offersTheColumnsOfTheStoredRowsAndAsksForNoDryRun(): void
    {
        self::sources('upload');
        self::definition(['source' => 'custom:file']);

        $html = self::text(self::pageHtml());

        $this->assertStringContainsString('there is no sample of the source here yet', $html);
        $this->assertStringNotContainsString('a dry run reads them', $html);
        $this->assertStringContainsString('{index:key}', $html);
    }

    // ------------------------------------------------------------ the page

    public function test_handle_mapping_whoMayNotManage_isRefused(): void
    {
        \ServiceSource::$credentials = [['vendor' => 'm5keys', 'context' => '']];
        $post = self::changed(['headline........' => ['kind' => 'column', 'col' => 'h']]);
        TableDb::$log = [];

        $msg = self::act($post);

        $this->assertStringContainsString('only a superadmin may change', $msg);
        $this->assertSame([], TableDb::writes());
        $this->assertArrayNotHasKey('aa_dataimport_mapping_post', $_SESSION, 'his post is not kept');

        self::perms(PS_EDIT_ALL_ITEMS, '');
        $this->assertNull(DetailPage::forRequest(self::SLICE, self::DEF, AuthGetUid()), 'an uploader does not reach the page at all');
    }

    public function test_mappingHtml_whoMayNotManage_seesTheReadOnlyList(): void
    {
        \ServiceSource::$credentials = [['vendor' => 'm5list', 'context' => '']];
        self::definition();

        $html = self::page()->config()->mappingHtml();

        $this->assertStringNotContainsString('aa-import-mapform', $html);
        $this->assertStringNotContainsString('name="m[', $html);
        $this->assertStringContainsString('aa-import-mapping', $html);
        $this->assertStringContainsString('as the source gives it', $html);
        $this->assertTrue(self::submit($html, 'Reset mapping from the source')->hasAttribute('disabled'));

        $GLOBALS['r_superuser'] = [AA_ID => true];
        $this->assertStringContainsString('aa-import-mapform', self::page()->config()->mappingHtml());
    }

    /** saved: the definition has the mapping, marked as edited by hand, and the section says so */
    public function test_handle_mapping_saves(): void
    {
        $post = self::changed(['headline........' => ['kind' => 'column', 'col' => 'h']]);

        $page    = self::page();
        $outcome = $page->handle($post + ['token' => self::token()], [], self::POST);

        $this->assertSame(['mapping_saved', ''], $outcome);
        $page->afterPost($outcome);
        $this->assertStringContainsString('aa-ok', $page->outcomeOnceHtml());
        $this->assertSame('1', self::stored(self::DEF)['mapping_edited']);
        $this->assertStringContainsString('edited by hand', self::page()->config()->mappingHtml());
        $this->assertStringContainsString('changed meanwhile', self::act($post), 'the form of the old mapping');
    }

    /** a form shown again after a refusal keeps the mapping it was made from: a change saved
     *  meanwhile is not overwritten; after that refusal the form is of the mapping now and saves */
    public function test_handle_mapping_refusedThenChangedMeanwhile_isStaleThenSaves(): void
    {
        $this->assertStringContainsString('names no column', self::act(self::changed(['headline........' => ['kind' => 'column', 'col' => ' ']])));
        self::storedSet(self::DEF, 'filter', '{index:other}');

        $post = self::browserPost(self::pageHtml());
        $post['m']['headline........']['col'] = 'h';
        $this->assertStringContainsString('changed meanwhile', self::act($post));
        $this->assertSame('{index:other}', self::stored(self::DEF)['filter'], 'the change of the other one stays');

        $html = self::pageHtml();
        $this->assertStringContainsString('Saved now: <code>{index:other}</code>', $html, 'the change of the other one is shown');
        $post = self::browserPost($html);
        $this->assertSame('h', $post['m']['headline........']['col'], 'what was sent is shown');

        // another refusal before the save: the form still shows what is saved
        $post['m']['text...........1'] = ['kind' => 'column', 'col' => ' '];
        $this->assertStringContainsString('names no column', self::act($post));
        $html = self::pageHtml();
        $this->assertStringContainsString('Saved now: <code>{index:other}</code>', $html, 'still shown');

        $post = self::browserPost($html);
        $post['m']['text...........1'] = ['kind' => 'none'];
        $this->assertStringContainsString('The mapping is saved', self::act($post));
        $this->assertStringNotContainsString('Saved now', self::pageHtml(), 'saved: nothing is shown again');
    }

    /** a post without the hash is refused as stale, but nobody changed anything - nothing is marked */
    public function test_handle_mapping_postWithoutHash_marksNothing(): void
    {
        $post = self::changed(['headline........' => ['kind' => 'text', 'text' => 'Mine']]);
        unset($post['stored']);

        $this->assertStringContainsString('did not say which mapping it was made from', self::act($post));
        $this->assertStringNotContainsString('Saved now', self::pageHtml());
    }

    /** a big slice: a field mapped meanwhile is not in the form - its post is stale, not forged, and
     *  the form shown again has the row as stored */
    public function test_handle_mapping_fieldMappedMeanwhile_isStaleAndShownAsStored(): void
    {
        self::bigSlice(70);
        self::definition();
        $post = self::browserPost(self::form());
        $other = ['to' => 'text...........5', 't' => 'copyfield', 'p' => ['field2copy' => 'theirs']];
        self::storedSet(self::DEF, 'mapping', self::json([self::KEY_ROW, $other]));

        $this->assertStringContainsString('changed meanwhile', self::act($post));

        $html = self::pageHtml();
        $this->assertSame('column', self::selected($html, 'm[text...........5][kind]'));
        $this->assertSame('theirs', self::valueOf($html, 'm[text...........5][col]'));
        $this->assertStringContainsString('The mapping is saved', self::act(self::browserPost($html) + ['filter' => '{x}']));
        $this->assertContains($other, json_decode(self::stored(self::DEF)['mapping'], true)['rows']);
    }

    public function test_handle_mapping_keptRowMadeEditableMeanwhile_isShownAsStored(): void
    {
        self::definition(['mapping' => self::json([['to' => 'text...........1', 't' => 'replace', 'p' => ['searchpattern' => '/a/', 'replacestring' => 'b']], self::KEY_ROW])]);
        $post = self::browserPost(self::form());
        $this->assertSame('keep', $post['m']['text...........1']['kind']);
        self::storedSet(self::DEF, 'mapping', self::json([['to' => 'text...........1', 't' => 'copyfield', 'p' => ['field2copy' => 'theirs']], self::KEY_ROW]));

        $this->assertStringContainsString('changed meanwhile', self::act($post));

        $html = self::pageHtml();
        $this->assertSame('column', self::selected($html, 'm[text...........1][kind]'), 'not "do not import"');
        $this->assertSame('theirs', self::valueOf($html, 'm[text...........1][col]'));
        $this->assertStringContainsString('does not fit the saved row', self::valueCells($html)['text...........1'], 'what was sent gave way, and it says so');
    }

    public function test_handle_mapping_failure_keepsThePost(): void
    {
        $post = self::changed(['headline........' => ['kind' => 'column', 'col' => 'typed']]);
        // the write of the definition fails, the log of the failure does not
        TableDb::$fail = static fn(string $sql): bool => str_contains($sql, '`object_text`') && !str_starts_with($sql, 'SELECT');

        $page    = self::page();
        $outcome = $page->handle($post + ['token' => self::token()], [], self::POST);
        TableDb::$fail = null;

        $this->assertSame(['failed', ''], $outcome);
        $this->assertStringEndsWith('#aa-import-mapping', $page->afterPost($outcome));
        $page->outcomeOnceHtml();
        $html = self::pageHtml();
        $this->assertSame('typed', self::valueOf($html, 'm[headline........][col]'));
        $this->assertStringContainsString('The action failed', self::text($html), 'the form says why');

        $expired = self::page();
        $expired->afterPost((array) $expired->handle($post + ['token' => 'wrong'], [], self::POST));
        $this->assertSame('', self::valueOf(self::pageHtml(), 'm[headline........][col]'), 'a post with a wrong token is not shown');
    }

    // ------------------------------------------------------------ helpers

    /** the custom sources of fixtures/$dir */
    private static function sources(string $dir): void
    {
        $path = __DIR__ . '/fixtures/' . $dir;
        Registry::setCustomRootForTests(dirname($path), $path);
        Registry::sources();
    }

    /** @param array<string, string> $fields id => name: the fields of SLICE  @param list<string> $dates those that hold a date
     *  @param list<string> $now those of the insert function "now" */
    private static function fields(array $fields, array $dates = [], array $now = []): void
    {
        $list = [];
        foreach ($fields as $id => $name) {
            $list[] = new \AA_Field([
                'id'                => $id,
                'name'              => $name,
                'slice_id'          => self::SLICE,
                'text_stored'       => 1,
                'in_item_tbl'       => '',
                'input_show_func'   => 'fld',
                'input_insert_func' => str_starts_with($id, 'password') ? 'pwd' : (in_array($id, $now, true) ? 'now' : 'qte'),
                'input_validate'    => in_array($id, $dates, true) ? 'date' : '',
                'content_edit'      => 0,
                'html_default'      => 0,
                'multiple'          => 0,
            ]);
        }
        self::slice()->setFields(new FakeFields(self::SLICE, $list));
    }

    /** a slice of $n offered fields - relation and text...........N - and the ones the form never offers */
    private static function bigSlice(int $n): void
    {
        $fields = ['relation........' => 'Relation'];
        for ($i = 1; count($fields) < $n; $i++) {
            $fields[str_pad('text', 16 - strlen((string) $i), '.') . $i] = "Text $i";
        }
        self::fields($fields + ['id..............' => 'Id', 'password.......1' => 'Password']);
    }

    private static function slice(): \Tests\Unit\Legacy\Fixtures\FakeSlice
    {
        $slice = \AA_Slice::getModule(self::SLICE);
        self::assertInstanceOf(\Tests\Unit\Legacy\Fixtures\FakeSlice::class, $slice);
        return $slice;
    }

    /** @param array<string, string> $props  a stored definition over ServiceSource, replacing one stored before */
    private static function definition(array $props = []): Definition
    {
        TableDb::$tables['object_text'] = array_values(array_filter(TableDb::$tables['object_text'] ?? [], static fn(array $r): bool => $r['object_id'] !== self::DEF));
        $def = new Definition();
        $def->setNew(self::DEF, self::SLICE, 'prices');
        $props += [
            'source'     => self::SOURCE,
            'mapping'    => self::NO_PARAM_MAPPING,
            'key_fields' => '["relation........"]',
            'store_mode' => 'update/insert',
            'enabled'    => '1',
        ];
        foreach ($props as $property => $value) {
            $def->setProperty($property, $value);
        }
        self::assertSame(self::DEF, $def->save());
        return $def;
    }

    private static function def(): Definition
    {
        return Definition::fresh(self::DEF) ?? self::definition();
    }

    private static function mapping(): Mapping
    {
        return self::def()->mapping();
    }

    /** @param list<array<string, mixed>> $rows */
    private static function json(array $rows): string
    {
        return (new Mapping($rows))->toJson();
    }

    /** @param list<string> $kinds */
    private static function editor(array $pairs = [], bool $current = true, array $kinds = MappingEditor::KINDS): MappingEditor
    {
        return new MappingEditor(self::def(), self::slice(), $pairs, $current, $kinds);
    }

    /** the form of the stored definition, as its page shows it */
    private static function form(): string
    {
        return self::editor()->formHtml(self::mapping(), Service::mappingHash(self::def()), 1);
    }

    /** the form posted back with the rows of $rows replaced
     *  @param array<string, array<string, mixed>> $rows  @return array<string, mixed> */
    private static function changed(array $rows): array
    {
        $post = self::browserPost(self::form());
        foreach ($rows as $id => $in) {
            $post['m'][$id] = $in;
        }
        return $post;
    }

    private static function read(array $post): Mapping
    {
        return self::editor()->fromPost($post, self::mapping())[0];
    }

    private static function readBins(array $post): ?int
    {
        return self::editor()->fromPost($post, self::mapping())[1];
    }

    /** @return array{string, string} the reason and detail fromPost() refuses $post with */
    private static function refusal(array $post, ?MappingEditor $editor = null): array
    {
        try {
            ($editor ?? self::editor())->fromPost($post, self::mapping());
        } catch (SourceRefused $e) {
            return [$e->reason, $e->detail];
        }
        self::fail('Not refused');
    }

    /** a finished dry run of DEF with $pairs, run with the mapping the definition has now */
    private static function dryRun(array $pairs): string
    {
        $def = self::def();
        $id  = (string) DB_AA::transaction(static fn() => Run::start([
            'subject'     => self::DEF,
            'user'        => self::USER,
            'position'    => RunCursor::START,
            'mode'        => 'run',
            'dry'         => '1',
            'snapshot'    => json_encode($def->snapshot(), JSON_THROW_ON_ERROR),
            'stream_keys' => '["s1"]',
            'trigger'     => 'manual',
        ]))->getId();
        self::storedSet($id, 'state', Run::DONE);
        self::storedSet($id, 'pairs', json_encode($pairs, JSON_THROW_ON_ERROR));
        return $id;
    }

    private static function page(): DetailPage
    {
        return DetailPage::forRequest(self::SLICE, self::DEF, AuthGetUid()) ?? throw new \LogicException('No page');
    }

    /** the mapping tab of the page, as after a redirect */
    private static function pageHtml(): string
    {
        \ServiceSource::$failProperties = new \RuntimeException('not shown');
        try {
            return self::page()->pageHtml(self::NOW, ['tab' => 'mapping']);
        } finally {
            \ServiceSource::$failProperties = null;
        }
    }

    private static function token(): string
    {
        return FormToken::get('import-' . self::DEF);
    }

    /** posts $post with the token, follows the redirect: the message the GET page shows */
    private static function act(array $post): string
    {
        $page    = self::page();
        $outcome = $page->handle($post + ['token' => self::token()], [], self::POST);
        if ($outcome === null) {
            return '';
        }
        $page->afterPost($outcome);
        return $page->outcomeOnceHtml();
    }

    /**
     * What a browser posts of the mapping form in $html: every control, an unchecked box or radio not,
     * a select its selected option or the first, a text area its text without the line break after
     * the tag and with \r\n line ends - as $_POST, without the token and the buttons.
     * @return array<string, mixed>
     */
    private static function browserPost(string $html): array
    {
        $pairs = [];
        foreach (self::controls($html) as $el) {
            $name = $el->getAttribute('name');
            if (($name === '') || ($name === 'token') || $el->hasAttribute('disabled')) {
                continue;
            }
            $type = strtolower($el->getAttribute('type') ?: 'text');
            if (($el->nodeName === 'input') && in_array($type, ['checkbox', 'radio'], true) && !$el->hasAttribute('checked')) {
                continue;
            }
            $value = match ($el->nodeName) {
                'textarea' => str_replace("\n", "\r\n", (string) preg_replace('/^\n/', '', $el->textContent)),
                'select'   => self::selectedOf($el),
                default    => $el->getAttribute('value'),
            };
            $pairs[] = rawurlencode($name) . '=' . rawurlencode($value);
        }
        parse_str(implode('&', $pairs), $post);
        return $post;
    }

    /** @return list<\DOMElement> the controls of the mapping form, in order - a button only when it names a value */
    private static function controls(string $html): array
    {
        $doc  = self::dom($html);
        $list = [];
        foreach ((new \DOMXPath($doc))->query('//form[@id="aa-import-mapform"]//*[self::input or self::select or self::textarea]') ?: [] as $el) {
            if ($el instanceof \DOMElement) {
                $list[] = $el;
            }
        }
        self::assertNotSame([], $list, 'a mapping form');
        return $list;
    }

    private static function selectedOf(\DOMElement $select): string
    {
        $first = null;
        foreach ($select->getElementsByTagName('option') as $option) {
            $first ??= $option->getAttribute('value');
            if ($option->hasAttribute('selected')) {
                return $option->getAttribute('value');
            }
        }
        return $first ?? '';
    }

    private static function selected(string $html, string $name): string
    {
        foreach (self::controls($html) as $el) {
            if (($el->nodeName === 'select') && ($el->getAttribute('name') === $name)) {
                return self::selectedOf($el);
            }
        }
        throw new \LogicException("No select $name");
    }

    /** the value of the input or text area $name, as a browser would send it but with \n line ends */
    private static function valueOf(string $html, string $name): string
    {
        foreach (self::controls($html) as $el) {
            if ($el->getAttribute('name') === $name) {
                return match ($el->nodeName) {
                    'textarea' => (string) preg_replace('/^\n/', '', $el->textContent),
                    'select'   => self::selectedOf($el),
                    default    => $el->getAttribute('value'),
                };
            }
        }
        throw new \LogicException("No control $name");
    }

    /** @return list<string> the fields with a row in the table of the form */
    private static function rowsOf(string $html): array
    {
        return array_keys(self::rowCells($html));
    }

    /** @return array<string, string> field id => the text of its result cell */
    private static function rowCells(string $html): array
    {
        return self::cellsOf($html, 'aa-import-mapres');
    }

    /** @return array<string, string> field id => the text of its value cell */
    private static function valueCells(string $html): array
    {
        return self::cellsOf($html, 'aa-import-mapval');
    }

    /** @return array<string, string> field id => the text of its cell of class $class */
    private static function cellsOf(string $html, string $class): array
    {
        $cells = [];
        $path  = new \DOMXPath(self::dom($html));
        foreach ($path->query('//table[@class="aa-import-mapedit"]/tbody/tr') ?: [] as $tr) {
            if ($tr instanceof \DOMElement) {
                $cells[$tr->getAttribute('data-aa-field')] = trim((string) $path->query('./td[@class="' . $class . '"]', $tr)?->item(0)?->textContent);
            }
        }
        return $cells;
    }

    private static function submit(string $html, string $label): \DOMElement
    {
        $dom = self::dom($html);
        foreach ($dom->getElementsByTagName('button') as $button) {
            if (trim($button->textContent) === $label) {
                return $button;
            }
        }
        // the saving buttons are inputs, the save with its shortcut in the label
        foreach ($dom->getElementsByTagName('input') as $input) {
            if (($input->getAttribute('type') === 'submit') && (trim(str_replace('[^S]', '', $input->getAttribute('value'))) === $label)) {
                return $input;
            }
        }
        throw new \LogicException("No button $label");
    }

    private static function dom(string $html): \DOMDocument
    {
        $doc = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>');
        return $doc;
    }

    private static function text(string $html): string
    {
        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5);
    }

    /** how the import starts: now, and when by itself */
    private static function actions(DetailPage $page, int $now): string
    {
        return $page->startHtml($now) . $page->planHtml($now);
    }
}
