<?php

declare(strict_types=1);

namespace Tests\Unit\Import;

use AA\Import\Definition;
use AA\Import\DetailConfig;
use AA\Import\DetailPage;
use AA\Import\Mapping;
use AA\Import\Registry;
use AA\Import\Run;
use AA\Import\RunCursor;
use AA\Import\Service;
use AA\Import\StreamState;
use AA\IO\DB\DB_AA;
use AA\IO\ImportFile;
use AA\IO\SourceRefused;
use AA\Managed_Object;
use AA\Util\FormToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Central\Package\Fixtures\TableDb;
use Tests\Unit\Import\Fixtures\RunSteps;
use Tests\Unit\Legacy\Fixtures\FakeFields;

require_once __DIR__ . '/fixtures/RunSteps.php';

/**
 * The parts of the import detail that change what runs are made of: the mapping (read only, reset
 * from the source), the settings of the source and the source itself, and the state of the keys
 * the source needs - set or missing for all, the end of a key for a superadmin only, never a key.
 * Each test in its own process, as DetailPageTest: FakeSlice loads include/locsess.php, and the
 * key constants stay defined.
 */
#[RunTestsInSeparateProcesses]
final class DetailConfigTest extends TestCase
{
    use RunSteps {
        setUp as private stepsSetUp;
        tearDown as private stepsTearDown;
    }

    private const SOURCE    = 'custom:service';
    private const GONE      = 'custom:gone';
    private const POST      = ['REQUEST_METHOD' => 'POST'];
    private const OTHER_DEF = 'fedcba9876543210fedcba9876543210';

    protected function setUp(): void
    {
        $this->stepsSetUp();
        session_id('test-session');
        $dir = __DIR__ . '/fixtures/service';
        Registry::setCustomRootForTests(dirname($dir), $dir);
        Registry::sources();
        \ServiceSource::$streamKeys     = ['s1', 's2', 's3'];
        \ServiceSource::$refuse         = null;
        \ServiceSource::$failStreams    = null;
        \ServiceSource::$created        = [];
        \ServiceSource::$mapping        = null;
        \ServiceSource::$failProperties = null;
        \ServiceSource::$activeOn       = false;
        \ServiceSource::$failMapping    = null;
        \ServiceSource::$credentials    = [];
        TableDb::$tables['module'] = [['id' => self::SLICE, 'type' => 'S'], ['id' => self::OTHER, 'type' => 'S']];
        \AA::$module_id = self::SLICE;
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        \AA::$module_id = null;
        unset($GLOBALS['r_superuser']);
        session_id('');
        // the files share the directory of the slice with the other tests
        array_map('unlink', glob(ImportFile::dirOf(self::SLICE) . '/' . ImportFile::PREFIX . '_*') ?: []);
        Registry::setCustomRootForTests(null);
        $this->stepsTearDown();
    }

    // ------------------------------------------------------------ mapping

    /** the mapping holds expressions the queue evaluates - the list shows them as text, never expands them */
    public function test_mapping_renderedEscaped(): void
    {
        self::listOnly();
        self::definition([
            'mapping'      => '{"rows":[{"to":"relation........","t":"value","p":{"new_flag":"t","new_content":"<script>alert(1)</script>{user:password}"}},'
                . '{"to":"param:fld","t":"copyfield","p":{"field2copy":"a\"b"}}]}',
            'validate'     => '["{ids:<b>x</b>}"]',
            'after_stream' => '<i>{item:x:_#HEADLINE}</i>',
            'filter'       => '<u>{index:kod}</u>',
        ]);
        self::nameField('relation........', '<b>Rel</b>');

        $html = self::config()->mappingHtml();

        $rows = self::tableRows($html, 'aa-import-mapping');
        $this->assertCount(2, $rows);
        $this->assertSame('<b>Rel</b> relation........', $rows[0][0], 'the name of the field and its id');
        $this->assertSame('value', $rows[0][1]);
        $this->assertStringContainsString('<script>alert(1)</script>{user:password}', $rows[0][2]);
        $this->assertStringContainsString('param:fld', $rows[1][0]);
        $this->assertStringContainsString('a"b', $rows[1][2]);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;{user:password}', $html);
        $this->assertStringContainsString('{ids:&lt;b&gt;x&lt;/b&gt;}', $html, 'the validation');
        $this->assertStringContainsString('&lt;i&gt;{item:x:_#HEADLINE}&lt;/i&gt;', $html, 'the expression after a stream');
        $this->assertStringContainsString('&lt;u&gt;{index:kod}&lt;/u&gt;', $html, 'the filter');
        $this->assertStringContainsString('update/insert', $html, 'the store mode');
        foreach (['<script>', '<b>x', '<i>{', '<u>{', '<b>Rel'] as $raw) {
            $this->assertStringNotContainsString($raw, $html);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function hostileMappings(): iterable
    {
        yield 'not json'        => ['not json'];
        yield 'target a number' => ['{"rows":[{"to":5,"t":"value","p":{}}]}'];
        yield 'target an object' => ['{"rows":[{"to":{"a":1},"t":"value","p":{}}]}'];
        yield 'no target'       => ['{"rows":[{"t":"value","p":{}}]}'];
        yield 'name a list'     => ['{"rows":[{"to":"relation........","t":["value"],"p":{}}]}'];
        yield 'params a text'   => ['{"rows":[{"to":"relation........","t":"value","p":"x"}]}'];
        yield 'param a list'    => ['{"rows":[{"to":"relation........","t":"value","p":{"new_flag":["t"],"new_content":"x"}}]}'];
        yield 'params numbers'  => ['{"rows":[{"to":"relation........","t":"value","p":[1,2]}]}'];
        yield 'row a text'      => ['{"rows":["x"]}'];
    }

    /** whatever is stored, the page says the mapping cannot be read - never a failure of the page */
    #[DataProvider('hostileMappings')]
    public function test_mapping_hostileJsonUnreadable(string $json): void
    {
        self::definition(['mapping' => $json]);

        $html = self::config()->mappingHtml();

        $this->assertStringContainsString('cannot be read', $html);
        $this->assertSame([], self::tableRows($html, 'aa-import-mapping'));
        $this->assertStringContainsString('cannot be read', self::page()->html(time()), 'the overview too');
    }

    public function test_mapping_saysWhereTheKeyLooks(): void
    {
        self::listOnly();
        self::definition();
        $this->assertStringContainsString('<th scope="row">Key looks in</th><td>as the source says</td>', self::config()->mappingHtml());

        self::storedSet(self::DEF, 'key_bins', (string) (AA_BIN_ALL & ~AA_BIN_TRASH));
        $this->assertStringContainsString('<td>Active, Pending, Expired, Holding</td>', self::config()->mappingHtml());

        self::storedSet(self::DEF, 'key_bins', '<b>7</b>');
        $html = self::config()->mappingHtml();
        $this->assertStringContainsString('cannot be read', $html);
        $this->assertStringNotContainsString('<b>7', $html);
    }

    /** read only for whoever may not manage the import: no form of the mapping, only the reset of it */
    public function test_mapping_readOnly(): void
    {
        self::listOnly();
        self::definition();

        $doc = self::dom(self::config()->mappingHtml());

        $this->assertSame(0, $doc->getElementsByTagName('textarea')->length);
        $names = [];
        foreach ($doc->getElementsByTagName('input') as $input) {
            $names[] = $input->getAttribute('name') . '=' . (($input->getAttribute('name') === 'token') ? '' : $input->getAttribute('value'));
        }
        $this->assertSame(['token=', 'action=reset_mapping'], $names);
        $form = $doc->getElementsByTagName('form')->item(0);
        $this->assertStringStartsWith('Reset the mapping from the source?', (string) $form?->getAttribute('data-aa-confirm'), 'it replaces the stored mapping');
    }

    // ------------------------------------------------------------ reset mapping

    public function test_resetMapping_postOnly(): void
    {
        self::definition();
        $page = self::page();
        TableDb::$log = [];

        $this->assertNull($page->handle(['action' => 'reset_mapping', 'token' => self::token()], [], ['REQUEST_METHOD' => 'GET']), 'a GET');
        $msg = self::shown($page, $page->handle(['action' => 'reset_mapping'], [], self::POST));
        $this->assertStringContainsString('expired', $msg, 'no token');
        $msg = self::shown($page, $page->handle(['action' => 'reset_mapping', 'token' => FormToken::get('import-' . self::OTHER)], [], self::POST));
        $this->assertStringContainsString('expired', $msg, 'a token of another import');
        $this->assertSame([], TableDb::writes());
        $this->assertSame(self::NO_PARAM_MAPPING, self::stored(self::DEF)['mapping']);

        $msg = self::act(['action' => 'reset_mapping']);

        $this->assertStringContainsString('aa-ok', $msg);
        $this->assertSame((new \ServiceSource())->defaultMapping()->toJson(), self::stored(self::DEF)['mapping']);
        $this->assertSame(['headline........'], json_decode(self::stored(self::DEF)['key_fields'], true));
    }

    /** a refusal says why and where to fix it */
    public function test_resetMapping_refusalPointsToSettings(): void
    {
        self::definition(['settings' => '{"slice":"' . self::OTHER . '"}']);
        self::perms(PS_FEEDING, PS_EDIT_ALL_ITEMS);
        TableDb::$log = [];

        $msg = self::act(['action' => 'reset_mapping']);

        $this->assertStringContainsString('aa-err', $msg);
        $this->assertStringContainsString('The setting &quot;Slice of definitions&quot; names a slice whose feeding you do not manage.', $msg);
        $this->assertMatchesRegularExpression('~<a href="[^"]*tab=source">Source</a>~', $msg, 'the tab where the settings are');
        $this->assertSame([], TableDb::writes());
    }

    /** a reset waits for an open run, and says when nothing changed */
    public function test_resetMapping_busyAndSameSaid(): void
    {
        $def = self::definition();
        $run = Service::start($def, 'run', [], 'manual', AuthGetUid())->runId;

        $html   = self::page()->config()->mappingHtml();
        $button = self::submit($html, 'Reset mapping from the source');
        $this->assertTrue($button->hasAttribute('disabled'));
        $this->assertSame('The last run is still running.', $button->getAttribute('title'));
        // the page does not follow the end of the run here: a Save turned off would stay off over what was filled in meanwhile
        $this->assertFalse(self::submit($html, 'Save mapping')->hasAttribute('disabled'));
        $this->assertSame(1, substr_count(self::text($html), 'The last run is still running.'), 'the common reason once');
        $this->assertStringContainsString('The last run is still running. Until it ends a save is refused; the form keeps what you filled in.', self::text($html));
        $this->assertMatchesRegularExpression('~<a href="[^"]*tab=status#aa-import-open" >See it on the tab Status and runs</a>~', $html);
        $msg = self::act(['action' => 'reset_mapping']);
        $this->assertStringContainsString('aa-err', $msg);
        $this->assertStringContainsString('The mapping was not reset: The last run is still running.', $msg);
        $this->assertSame(self::NO_PARAM_MAPPING, self::stored(self::DEF)['mapping']);

        self::storedSet($run, 'state', 'error');
        $html = self::page()->config()->mappingHtml();
        $this->assertSame('The last run stopped by an error. Continue it or End it first.', self::submit($html, 'Reset mapping from the source')->getAttribute('title'), 'no word of planned starts');
        $save = self::submit($html, 'Save mapping');
        $this->assertSame([true, 'The last run stopped by an error. Continue it or End it first.'], [$save->hasAttribute('disabled'), $save->getAttribute('title')], 'a run that waits for a decision: said before the work');
        $this->assertMatchesRegularExpression('~<a href="[^"]*tab=status#aa-import-open" >Resolve it on the tab Status and runs</a>~', $html);
        $this->assertStringNotContainsString('Until it ends', $html);
        Service::end($run, AuthGetUid());

        $this->assertFalse(self::submit(self::page()->config()->mappingHtml(), 'Reset mapping from the source')->hasAttribute('disabled'));
        $this->assertFalse(self::submit(self::page()->config()->mappingHtml(), 'Save mapping')->hasAttribute('disabled'));
        $this->assertStringNotContainsString('Resolve it on the tab', self::page()->config()->mappingHtml());
        $this->assertStringContainsString('aa-ok', self::act(['action' => 'reset_mapping']));
        $msg = self::act(['action' => 'reset_mapping']);
        $this->assertStringContainsString('aa-ok', $msg);
        $this->assertStringContainsString('nothing changed', $msg);
    }

    /** only a reset that changed the mapping makes the next run read everything again - and says so */
    public function test_resetMapping_onlyTheMark_saysNothingOfReadingAgain(): void
    {
        $mark = DetailConfig::outcomeHtml('mapping_reset', 'MARK_ONLY');
        $this->assertStringContainsString('only its mark of a mapping edited by hand is dropped', $mark);
        $this->assertStringNotContainsString('whole source again', $mark);
        $this->assertStringContainsString('The next run reads the whole source again.', DetailConfig::outcomeHtml('mapping_reset', ''));
    }

    /** only a refusal the settings or the source cause points to them */
    public function test_resetMapping_pointerOnlyForSettingsRefusals(): void
    {
        foreach (['SETTINGS:', 'SLICE:Slice', 'NO_MAPPING:', 'SOURCE:'] as $reason) {
            $this->assertStringContainsString('on the tab Source', DetailConfig::outcomeHtml('mapping_refused', $reason), $reason);
        }
        foreach (['KEYS:', 'FORBIDDEN:', 'MAPPING:UNKNOWN_FIELD', 'NOT_OF_SLICE:'] as $reason) {
            $this->assertStringNotContainsString('the tab Source', DetailConfig::outcomeHtml('mapping_refused', $reason), $reason);
        }
        $this->assertStringContainsString('UNKNOWN_FIELD', DetailConfig::outcomeHtml('mapping_refused', 'MAPPING:UNKNOWN_FIELD'));
        $this->assertStringContainsString('the tab Source', DetailConfig::outcomeHtml('mapping_refused', 'MAPPING:UNKNOWN_FIELD, NO_KEY'), 'the settings give the key');
    }

    /** the field the slice lacks is named, as text */
    public function test_unknownField_namedEscaped(): void
    {
        self::perms(PS_FEEDING, PS_FEEDING);
        self::definition();
        $def  = Definition::fresh(self::DEF) ?? throw new \LogicException('No definition');
        $copy = static fn(string $field, string $column): array => ['to' => $field, 't' => 'copyfield', 'p' => ['field2copy' => $column]];
        \ServiceSource::$mapping = new Mapping([$copy('relation........', 'Code'), $copy('text...........9', 'X')], ['relation........']);

        $r = Service::changeSettings($def, self::SOURCE, ['territory' => 'cz'], AuthGetUid());

        $this->assertSame('MAPPING', $r->code);
        $this->assertStringContainsString('does not have: text...........9.', (string) $r->refusal());
        $html = DetailConfig::outcomeHtml('settings_refused', 'MAPPING:' . Mapping::joinProblems(['UNKNOWN_FIELD'], ['UNKNOWN_FIELD' => ['<b>x</b>']]));
        $this->assertStringContainsString('does not have: &lt;b&gt;x&lt;/b&gt;.', $html);
        $this->assertStringNotContainsString('<b>x', $html);
    }

    public function test_resetMapping_disabledWithoutSource(): void
    {
        self::definition(['source' => self::GONE]);

        $html = self::config()->mappingHtml();

        $this->assertTrue(self::submit($html, 'Reset mapping from the source')->hasAttribute('disabled'));
        $this->assertStringContainsString('The import source is not available.', self::text($html));
    }

    // ------------------------------------------------------------ a new import of a source mapped on the page

    /** a new definition of the CSV source: 'prices', stored by the form of the Manager */
    private static function newCsvImport(): Definition
    {
        self::perms(PS_FEEDING, PS_FEEDING);
        $_POST['aa'] = ['n1_' . self::SLICE => ['aa_name' => ['prices'], 'source' => ['core:csvurl'], 'enabled' => ['1']]];
        self::assertNull((new Managed_Object(Definition::class))->save(self::SLICE, ''));
        return Definition::byNameOrId(self::SLICE, 'prices') ?? throw new \LogicException('No definition');
    }

    /** The Manager form has neither settings nor mapping: the new definition is saved, the detail says
     *  what it still needs, the address alone leaves the mapping to the page, and the saved mapping lets it run. */
    public function test_newCsvImport_runsOnceTheMappingIsWritten(): void
    {
        $def = self::newCsvImport();
        $id  = (string) $def->getId();
        $this->assertSame([], TableDb::rows('toexecute'));
        $page = DetailPage::forRequest(self::SLICE, $id, AuthGetUid()) ?? throw new \LogicException('No page');
        $this->assertStringContainsString('Not set up', self::overview($page, time()));
        $this->assertStringContainsString('The source is not set up yet.', self::actions($page, time()), 'the start buttons say why they are off');
        $this->assertSame($id, Definition::lastAdded(), 'the page that added it goes on to its detail');
        // the first save of the settings: nothing runs, nothing is lost - no question, no word of a run
        $form = $page->config()->settingsHtml();
        $this->assertStringNotContainsString('data-aa-confirm', $form);
        $this->assertStringNotContainsString(' run', self::text($form));
        $post = self::browserPost($form);
        $post['aa']['u' . $id]['url'] = ['https://example.org/data.csv'];
        $outcome = $page->handle($post + ['token' => FormToken::get('import-' . $id)], [], self::POST);
        $this->assertSame(['settings_saved', 'MAPPING_BY_HAND', ''], $outcome);
        $this->assertSame('The settings are saved.', self::text(DetailPage::outcomeHtml(...$outcome)));
        // the saved source is checked at once - the page after the save shows its columns and first rows
        [$newest, , , ] = Run::newestIds($id);
        $this->assertSame('check', Run::get((string) $newest)?->mode());
        $this->assertStringEndsWith('#aa-import-check', $page->afterPost($outcome));
        self::storedSet((string) $newest, 'state', Run::DONE);
        TableDb::$tables['toexecute'] = [];

        $saved = Service::changeSettings($def, 'core:csvurl', ['url' => 'https://example.org/data.csv'], AuthGetUid());
        $this->assertSame('SAME', $saved->code);

        $def = Definition::fresh($id) ?? throw new \LogicException('No definition');
        $this->assertSame([], $def->mapping()->rows, 'the source gives no mapping');
        $page     = DetailPage::forRequest(self::SLICE, $id, AuthGetUid()) ?? throw new \LogicException('No page');
        $overview = self::overview($page, time());
        $this->assertStringContainsString('Not set up', $overview);
        $this->assertStringContainsString('The mapping is not complete yet', $overview);
        $this->assertStringNotContainsString('could not be found again', $overview, 'nothing fails yet');
        $this->assertStringContainsString('The mapping has no key yet', self::actions($page, time()));
        $refused = Service::start($def, 'run', [], 'manual', AuthGetUid());
        $this->assertSame(['invalid', 'DEFINITION'], [$refused->code, $refused->reason]);

        $mapping = new Mapping([['to' => 'headline........', 't' => 'copyfield', 'p' => ['field2copy' => 'Name']], ['to' => 'text...........1', 't' => 'copyfield', 'p' => ['field2copy' => 'Code']]], ['text...........1']);
        $this->assertSame('CHANGED', Service::changeMapping($def, $mapping, null, AuthGetUid())->code);

        $def = Definition::fresh($id) ?? throw new \LogicException('No definition');
        $this->assertSame('queued', Service::start($def, 'run', [], 'manual', AuthGetUid())->code);
        $this->assertContains('Import_' . $id, array_column(self::queue(), 'selector'));
    }

    /** the columns of the source come from a dry run, so it starts before the mapping says a key */
    public function test_newCsvImport_dryRunStartsBeforeTheMappingIsWritten(): void
    {
        $def = self::newCsvImport();
        $this->assertSame('CHANGED', Service::changeSettings($def, 'core:csvurl', ['url' => 'https://example.org/data.csv'], AuthGetUid())->code);
        $def  = Definition::fresh((string) $def->getId()) ?? throw new \LogicException('No definition');
        $page = DetailPage::forRequest(self::SLICE, (string) $def->getId(), AuthGetUid()) ?? throw new \LogicException('No page');

        $start = self::dom($page->startHtml(time()));
        $off   = [];
        foreach ($start->getElementsByTagName('button') as $button) {
            $off[trim($button->textContent)] = $button->hasAttribute('disabled');
        }
        // what stores nothing starts, what stores items waits for the key
        $this->assertSame(
            // in the order a new import is set up
            ['Check source' => false, 'Dry run' => false, 'Run' => true, 'Run changed only' => true, 'Dry run of the first items' => false, 'Run the first items' => true],
            array_intersect_key($off, ['Run' => 0, 'Dry run' => 0, 'Check source' => 0, 'Run changed only' => 0, 'Dry run of the first items' => 0, 'Run the first items' => 0]),
        );
        $this->assertSame(1, substr_count($page->startHtml(time()), 'aa-import-whybox">The mapping has no key yet'), 'said once, above the buttons');
        $this->assertSame(['invalid', 'DEFINITION'], [($r = Service::start($def, 'run', ['limit' => 5], 'manual', AuthGetUid()))->code, $r->reason]);
        $this->assertSame('queued', Service::start($def, 'check', [], 'manual', AuthGetUid())->code, 'a check asks the source only');
    }

    /** as the plain dry run, the one of the first items starts without a key */
    public function test_newCsvImport_dryRunOfTheFirstItemsStartsToo(): void
    {
        $def = self::newCsvImport();
        $this->assertSame('CHANGED', Service::changeSettings($def, 'core:csvurl', ['url' => 'https://example.org/data.csv'], AuthGetUid())->code);
        $def = Definition::fresh((string) $def->getId()) ?? throw new \LogicException('No definition');

        $this->assertSame('queued', Service::start($def, 'run', ['dry' => true, 'limit' => 5], 'manual', AuthGetUid())->code);
    }

    /** the mapping of the CSV source is set on the page only: its tab offers no reset from the source,
     *  and a forged one is refused */
    public function test_csvImport_noResetOfTheMapping(): void
    {
        self::perms(PS_FEEDING, PS_FEEDING);
        self::definition(['source' => 'core:csvurl', 'settings' => '{"url":"https://example.org/data.csv"}']);

        $html = self::config()->mappingHtml();

        $this->assertStringNotContainsString('Reset mapping from the source', $html);
        $this->assertStringNotContainsString('as the source gives it', $html);
        $refused = Service::resetMapping(Definition::fresh(self::DEF) ?? throw new \LogicException('No definition'), AuthGetUid());
        $this->assertSame('BY_HAND', $refused->code);
        $this->assertStringContainsString('is set on this tab', DetailConfig::outcomeHtml('mapping_refused', 'BY_HAND:'));
        $this->assertStringNotContainsString('the tab Source', DetailConfig::outcomeHtml('mapping_refused', 'BY_HAND:'));
    }

    /** a stored mapping that cannot be read has one way out, also where the source gives none: the reset to the empty one */
    public function test_csvImport_unreadableMapping_isResetToTheEmptyOne(): void
    {
        self::perms(PS_FEEDING, PS_FEEDING);
        self::definition(['source' => 'core:csvurl', 'settings' => '{"url":"https://example.org/data.csv"}', 'mapping' => '{not json']);

        $html = self::config()->mappingHtml();
        $this->assertStringContainsString('cannot be read. Reset it and set it again.', self::text($html));
        $this->assertFalse(self::submit($html, 'Reset the mapping')->hasAttribute('disabled'));

        $this->assertSame(['mapping_reset', 'EMPTIED'], self::config()->resetMapping());
        $this->assertStringContainsString('The mapping is empty again', DetailConfig::outcomeHtml('mapping_reset', 'EMPTIED'));
        $def = Definition::fresh(self::DEF) ?? throw new \LogicException('No definition');
        $this->assertSame([[], []], [$def->mapping()->rows, $def->mapping()->keyFields]);
        $this->assertStringNotContainsString('Reset the mapping', self::config()->mappingHtml(), 'readable again: set on the page');
    }

    /** a change to the CSV source drops the mapping of the old source: the new one gives none, and
     *  the form says so before it is sent */
    public function test_changeToCsvSource_emptiesTheMapping(): void
    {
        self::perms(PS_FEEDING, PS_FEEDING);
        self::definition();
        $def = Definition::fresh(self::DEF) ?? throw new \LogicException('No definition');

        $this->assertStringContainsString('empties the mapping', self::text(self::config()->settingsHtml('core:csvurl')));
        $changed = Service::changeSettings($def, 'core:csvurl', ['url' => 'https://example.org/data.csv'], AuthGetUid());

        $this->assertSame(['CHANGED', 'MAPPING_EMPTIED'], [$changed->code, $changed->detail]);
        $def = Definition::fresh(self::DEF) ?? throw new \LogicException('No definition');
        $this->assertSame([[], []], [$def->mapping()->rows, $def->mapping()->keyFields]);
        $this->assertStringContainsString('the mapping is empty', self::text(DetailConfig::outcomeHtml('settings_saved', 'MAPPING_EMPTIED')));
    }

    /** an import of an older version stored the columns among its settings: they are not shown, the
     *  form sent back as shown changes nothing, the import starts, and a new address keeps the mapping */
    public function test_csvImport_olderStoredColumns_ignored(): void
    {
        self::perms(PS_FEEDING, PS_FEEDING);
        $url = 'https://example.org/data.csv';
        self::definition(['source' => 'core:csvurl', 'settings' => json_encode(['url' => $url, 'columns' => '{"Code": "relation........"}', 'key_column' => 'Code'])]);
        $def     = Definition::fresh(self::DEF) ?? throw new \LogicException('No definition');
        $mapping = $def->snapshot()['mapping'];

        $this->assertStringNotContainsString('Key column', self::text(self::config()->settingsHtml()));
        $this->assertSame('SAME', Service::changeSettings($def, 'core:csvurl', ['url' => $url], AuthGetUid())->code);
        $changed = Service::changeSettings($def, 'core:csvurl', ['url' => $url . '?v=2'], AuthGetUid());
        $this->assertSame(['CHANGED', 'MAPPING_BY_HAND'], [$changed->code, $changed->detail]);

        $def = Definition::fresh(self::DEF) ?? throw new \LogicException('No definition');
        $this->assertSame($mapping, $def->snapshot()['mapping'], 'the mapping stays');
        $this->assertSame(['url' => $url . '?v=2'], json_decode(self::stored(self::DEF)['settings'], true));
        $this->assertSame('queued', Service::start($def, 'run', [], 'manual', AuthGetUid())->code);
    }

    // only a single text setting without a list of values loses the code editor - not a list nor a choice
    public function test_settings_plainTextAreaOnlyForSingleText(): void
    {
        $choice = new \AA_Property('choice', 'Choice', 'text', false, true, 'text');
        $choice->setConstants(['a' => 'Alpha', 'b' => 'Beta']);
        \ServiceSource::$moreProperties = ['note' => new \AA_Property('note', 'Note', 'text', false, true, 'text'), 'lines' => new \AA_Property('lines', 'Lines', 'text', true, true, 'text'), 'choice' => $choice];
        self::definition();

        $html = self::config()->settingsHtml();

        $this->assertStringContainsString('aa-widget-txt aa-stdwidget" id="widget-aa-u' . self::DEF . '-note"', $html);
        $this->assertStringContainsString('aa-widget-mfl aa-stdwidget" id="widget-aa-u' . self::DEF . '-lines"', $html);
        $this->assertStringContainsString('aa-widget-sel aa-stdwidget" id="widget-aa-u' . self::DEF . '-choice"', $html);
    }

    // ------------------------------------------------------------ refused starts point to the settings

    /** the stored settings no longer pass for this user: start and Continue are refused, the page says where to fix it */
    public function test_startAndContinue_settingsRefusalPointsToSettings(): void
    {
        self::definition(['settings' => '{"slice":"' . self::OTHER . '"}']);
        self::perms(PS_FEEDING, PS_FEEDING);
        $id = Service::start(Definition::fresh(self::DEF) ?? throw new \LogicException('No definition'), 'run', [], 'manual', AuthGetUid())->runId;
        self::storedSet($id, 'state', Run::ERROR);
        TableDb::$tables['toexecute'] = [];
        self::perms(PS_FEEDING, PS_EDIT_ALL_ITEMS);

        foreach (['continue' => ['action' => 'resume', 'run' => $id], 'start, after End' => ['action' => 'run']] as $case => $post) {
            if ($post['action'] === 'run') {
                Service::end($id, AuthGetUid());
            }
            $msg = self::act($post);

            $this->assertStringContainsString('The settings name a slice whose feeding you do not manage.', $msg, $case);
            $this->assertMatchesRegularExpression('~<a href="[^"]*tab=source">Source</a>~', $msg, $case);
            $this->assertStringContainsString('Planned starts', $msg, $case);
        }
        $this->assertNotContains('Import_' . self::DEF, array_column(self::queue(), 'selector'), 'no step queued');
    }

    /** other refusals say no more than before */
    public function test_refusal_otherReasonsNoPointer(): void
    {
        $this->assertStringNotContainsString('the tab Source', DetailPage::outcomeHtml('refused', 'FORBIDDEN'));
        $this->assertStringNotContainsString('the tab Source', DetailPage::outcomeHtml('refused', 'NO_MAPPING'));
        $this->assertStringContainsString('the tab Source', DetailPage::outcomeHtml('refused', 'SETTINGS'));
    }

    // ------------------------------------------------------------ settings

    /** a form from the source's own properties, filled with the stored settings - outside the live sections */
    public function test_settings_formFromSourceProperties(): void
    {
        self::definition(['settings' => '{"territory":"<b>cz</b>\"","active":"1","fixed":"<i>F</i>","object":"O1"}']);
        TableDb::$log = [];

        $page = self::page();
        $html = $page->config()->settingsHtml();
        $this->assertSame([], TableDb::writes(), 'the page only reads');
        $doc = self::dom($html);

        $inputs = [];
        foreach ($doc->getElementsByTagName('input') as $input) {
            $inputs[$input->getAttribute('name')][] = $input;
        }
        $base = 'aa[u' . self::DEF . ']';
        $this->assertSame('<b>cz</b>"', $inputs["{$base}[territory][0]"][0]->getAttribute('value'));
        $this->assertStringNotContainsString('<b>cz', $html);
        $this->assertSame('', $inputs["{$base}[from_year][0]"][0]->getAttribute('value'));
        $this->assertTrue($inputs["{$base}[active][chb][0]"][0]->hasAttribute('checked'));
        $this->assertArrayHasKey("{$base}[slice][0]", $inputs);
        $this->assertSame(['settings'], array_map(static fn(\DOMElement $i): string => $i->getAttribute('value'), $inputs['action']));
        $this->assertSame(self::SOURCE, $inputs['source'][0]->getAttribute('value'));
        $this->assertSame(Service::settingsHash(Definition::fresh(self::DEF) ?? throw new \LogicException('No definition')), $inputs['stored'][0]->getAttribute('value'));
        $this->assertCount(1, $inputs['token']);

        // a setting the page only shows: as text, escaped, no field of it
        foreach (['fixed', 'object'] as $name) {
            $this->assertSame([], preg_grep('/\[' . $name . '\]/', array_keys($inputs)), $name);
        }
        $this->assertStringContainsString('Fixed<i>F</i>', self::text($html));
        $this->assertStringContainsString('&lt;i&gt;F&lt;/i&gt;', $html);
        $this->assertStringContainsString('ObjectO1', self::text($html));

        // before it is sent, the form says what a change does - and nothing of a run while none is open
        $text = self::text($html);
        $this->assertStringNotContainsString('run of the import is open', $text);
        $this->assertStringContainsString('the mapping', $text);
        $this->assertStringNotContainsString('No other source is available.', $text, 'a core source is always there to pick');
        // besides the GET form choosing another source
        $posts = static fn(string $html): array => array_values(array_filter(iterator_to_array(self::dom($html)->getElementsByTagName('form')), fn(\DOMElement $f): bool => $f->getAttribute('method') !== 'get'));
        $forms = $posts($html);
        $this->assertCount(1, $forms);
        $this->assertFalse($forms[0]->hasAttribute('data-aa-confirm'), 'nothing is lost: nothing to ask');
        $this->assertSame('post', $forms[0]->getAttribute('method'));

        // a pick that is no source shows the current one
        $this->assertStringContainsString('name="source" value="' . self::SOURCE . '"', self::config()->settingsHtml('custom:nonsense'));
        $this->assertStringNotContainsString('You are changing the source', self::config()->settingsHtml('custom:nonsense'));

        // the live refresh would replace it while the user types
        $this->assertMatchesRegularExpression('~<details id="aa-import-settings"~', $html);
        $this->assertStringNotContainsString('data-aa-live', $html);
        $this->assertStringNotContainsString('aa-import-settings', $page->html(time()), 'not among the live sections');
        $this->assertStringNotContainsString('data-aa-live', $page->config()->mappingHtml());
    }

    /** a browser posts every field - blank ones, an unchecked box: nothing changed, the run goes on */
    public function test_settings_browserRoundTripUnchanged(): void
    {
        self::definition(['settings' => '{"territory":"cz","from_year":"2006","active":"1","fixed":"F1"}']);
        $run    = Service::start(Definition::fresh(self::DEF) ?? throw new \LogicException('No definition'), 'run', [], 'manual', AuthGetUid())->runId;
        $before = self::stored(self::DEF)['settings'];

        $msg = self::act(self::browserPost(self::config()->settingsHtml()));

        $this->assertStringContainsString('nothing changed', $msg);
        $this->assertSame(Run::RUNNING, self::stored($run)['state']);
        $this->assertSame($before, self::stored(self::DEF)['settings']);
    }

    public function test_settings_changeEndsRun(): void
    {
        self::definition(['settings' => '{"territory":"cz"}']);
        $run = Service::start(Definition::fresh(self::DEF) ?? throw new \LogicException('No definition'), 'run', [], 'manual', AuthGetUid())->runId;
        $form = self::text(self::config()->settingsHtml());
        $this->assertStringContainsString('A run of the import is open now: saving changed settings ends it.', $form);
        $this->assertStringContainsString('data-aa-confirm="Save the settings? A run of the import is open now: if the settings changed, it ends."', self::config()->settingsHtml(), 'asked only when a run would end');

        $msg = self::act(self::settingsPost(['territory' => 'sk', 'from_year' => '2006']));

        $this->assertStringContainsString('aa-ok', $msg);
        $this->assertStringContainsString('saved', $msg);
        $this->assertStringContainsString('The run that was open is ended.', $msg, 'said because it happened');
        $this->assertSame(['territory' => 'sk', 'from_year' => '2006'], json_decode(self::stored(self::DEF)['settings'], true));
        $this->assertSame(Run::ENDED, self::stored($run)['state']);
        $this->assertSame('SETTINGS_CHANGED', json_decode(self::stored($run)['progress'], true)['note']);
        $this->assertSame((new \ServiceSource())->defaultMapping()->toJson(), self::stored(self::DEF)['mapping'], 'the mapping is rebuilt');
    }

    /** What a change of the settings drops is said only when there is something to drop: a check alone
     *  notes when it asked the stream, a baseline records its state without any import. */
    public function test_settings_rereadSaidOnlyWhenTheSourceIsRemembered(): void
    {
        self::definition(['settings' => '{"territory":"cz"}']);
        $state = StreamState::create(self::DEF);
        $state->record('s1', ['probed' => 1700000000]);
        $state->store();
        $this->assertStringNotContainsString('reads the whole source again', self::text(self::config()->settingsHtml()));

        $state = StreamState::forDefinition(self::DEF) ?? throw new \LogicException('No state');
        $state->record('s1', ['baseline' => 1700000000]);
        $state->store();
        $this->assertStringContainsString('After a save of changed settings the next run reads the whole source again.', self::text(self::config()->settingsHtml()));
        $this->assertStringNotContainsString('data-aa-confirm="Save', self::config()->settingsHtml(), 'said, not asked');

        $msg = self::act(self::settingsPost(['territory' => 'sk', 'from_year' => '2006']));
        $this->assertStringContainsString('The next run reads the whole source again.', $msg);
    }

    /** a mapping edited by hand is not set again from new settings - the form says so before, the message after */
    public function test_settingsFormHtml_editedMapping_saysTheSettingsNoLongerChangeIt(): void
    {
        $def   = self::definition(['settings' => '{"territory":"cz"}']);
        $plain = self::text(self::config()->settingsHtml());
        $this->assertStringContainsString('set the mapping again from the source', $plain);
        $this->assertStringNotContainsString('no longer change', $plain);

        $edited = new Mapping([['to' => 'relation........', 't' => 'copyfield', 'p' => ['field2copy' => 'key']]], ['relation........'], 'update');
        $this->assertSame('CHANGED', Service::changeMapping($def, $edited, null, AuthGetUid())->code);
        $edited = self::text(self::config()->settingsHtml());
        $this->assertStringContainsString('the settings no longer change it', $edited);
        $this->assertStringContainsString('Reset mapping from the source', $edited);
        $this->assertStringNotContainsString('set the mapping again from the source', $edited);

        $msg = self::act(self::settingsPost(['territory' => 'sk']));
        $this->assertStringContainsString('aa-ok', $msg);
        $this->assertStringContainsString('the mapping edited by hand stays', $msg);
        $this->assertSame(['["relation........"]', 'update'], [self::stored(self::DEF)['key_fields'], self::stored(self::DEF)['store_mode']]);
    }

    /** settings are stored as they are, so a source declaring a secret gets no field for it, and a value
     *  stored anyway is not shown */
    public function test_settings_aSecretIsNeitherEditedNorShown(): void
    {
        \ServiceSource::$moreProperties = ['key' => new \AA_Property('key', 'Key', 'secret', false)];
        try {
            self::definition(['settings' => '{"territory":"cz","key":"sk-stored-key"}']);

            $html = self::config()->settingsHtml();
            $this->assertStringNotContainsString('[key]', $html);
            $this->assertStringNotContainsString('sk-stored-key', $html);
            $this->assertStringContainsString('Key--', preg_replace('~\s+~', '', self::text($html)));

            $this->assertStringContainsString('aa-ok', self::act(self::settingsPost(['territory' => 'sk', 'key' => 'sk-posted-key'])));
            $this->assertSame(['territory' => 'sk', 'key' => 'sk-stored-key'], json_decode(self::stored(self::DEF)['settings'], true));
        } finally {
            \ServiceSource::$moreProperties = [];
        }
    }

    /** a setting the page only shows keeps its stored value - whatever is posted for it */
    public function test_settings_fixedSettingsKept(): void
    {
        self::definition(['settings' => '{"territory":"cz","fixed":"F1","object":"O1"}']);
        $post = self::settingsPost(['territory' => 'sk', 'fixed' => 'forged', 'object' => 'forged']);

        $this->assertStringContainsString('aa-ok', self::act($post));

        $this->assertSame(['territory' => 'sk', 'fixed' => 'F1', 'object' => 'O1'], json_decode(self::stored(self::DEF)['settings'], true));
    }

    /** only the settings the chosen source declares are taken; a checkbox posts as its widget does */
    public function test_settings_onlyDeclaredOnesTaken(): void
    {
        self::definition();
        $post = self::settingsPost(['territory' => 'cz', 'evil' => 'x']);
        $post['aa']['u' . self::DEF]['active'] = ['chb' => ['0' => '1', 'def' => '0']];
        $post['aa']['u' . self::OTHER] = ['territory' => ['other']];

        $this->assertStringContainsString('aa-ok', self::act($post));

        $this->assertSame(['territory' => 'cz', 'active' => '1'], json_decode(self::stored(self::DEF)['settings'], true));
    }

    /** a value the form cannot send, or more values for one setting, are refused - nothing is cut off */
    public function test_settings_nonTextOrMoreValuesRefused(): void
    {
        self::definition(['settings' => '{"territory":"cz"}']);
        TableDb::$log = [];
        foreach (['nested' => ['territory', [['nested']], 'Territory'], 'two values' => ['tags', ['a', 'b'], 'Tags'], 'two of a single one' => ['territory', ['a', 'b'], 'Territory']] as $case => [$name, $values, $label]) {
            $post = self::settingsPost([]);
            $post['aa']['u' . self::DEF][$name] = $values;

            $msg = self::act($post);

            $this->assertStringContainsString('The setting &quot;' . $label . '&quot; of the import source is not valid.', $msg, $case);
        }
        $this->assertSame([], TableDb::writes());

        $this->assertStringContainsString('aa-ok', self::act(self::settingsPost(['tags' => 'a'])), 'one value of a multiple one');
    }

    /** a refused save names the setting at fault */
    public function test_settings_refusalNamesTheSetting(): void
    {
        self::definition();

        $msg = self::act(self::settingsPost(['year' => 'MMVI']));

        $this->assertStringContainsString('The settings were not saved:', $msg);
        $this->assertStringContainsString('The setting &quot;From year&quot; of the import source is not valid.', $msg);
    }

    /** settings the source refuses together: the page shows its words, escaped and cut, or the generic text without them */
    public function test_settings_sourceRefusalShowsItsWords(): void
    {
        self::definition();
        \ServiceSource::$refuse = new SourceRefused('SETTINGS', '<b>missing: importer</b> ' . str_repeat('x', 500));

        $msg = self::act(self::settingsPost(['territory' => 'sk']));

        $this->assertStringContainsString('The settings were not saved: The import source refused these settings: &lt;b&gt;missing: importer&lt;/b&gt; x', $msg);
        $this->assertStringNotContainsString('<b>missing', $msg);
        $this->assertStringNotContainsString(str_repeat('x', 300), $msg, 'cut');

        $msg = self::act(['action' => 'reset_mapping']);
        $this->assertStringContainsString('The mapping was not reset: The import source refused these settings: &lt;b&gt;missing: importer', $msg);
        $this->assertStringContainsString('tab=source">Source</a>', $msg);

        \ServiceSource::$refuse = new SourceRefused('SETTINGS');
        $this->assertStringContainsString('The settings were not saved: A setting of the import source is not valid.', self::act(self::settingsPost(['territory' => 'sk'])));
    }

    /** another source is picked by a GET that only shows its settings; one save changes both */
    public function test_settings_switchSourceInOneSave(): void
    {
        self::definition(['source' => self::GONE, 'settings' => '{"territory":"old","fixed":"OLD"}']);
        $run   = self::openRun();
        $state = StreamState::create(self::DEF);
        $state->record('s1', ['v' => '1']);
        $state->store();
        TableDb::$log = [];

        $html = self::config()->settingsHtml(self::SOURCE);

        $this->assertSame([], TableDb::writes(), 'picking only shows');
        $this->assertStringContainsString('You are changing the source from custom:gone to Service.', self::text($html));
        $this->assertFalse(self::submit($html, 'Change the source and save')->hasAttribute('disabled'));
        $post = self::browserPost($html);
        $this->assertSame(self::SOURCE, $post['source']);
        $this->assertSame([''], $post['aa']['u' . self::DEF]['territory'], 'the settings of the old source are not the new one\'s');
        $this->assertStringNotContainsString('OLD', $html, 'nor a fixed one of the same name');
        $post['aa']['u' . self::DEF]['territory'] = ['cz'];

        $msg = self::act($post);

        $this->assertStringContainsString('aa-ok', $msg);
        $stored = self::stored(self::DEF);
        $this->assertSame([self::SOURCE, '{"territory":"cz"}'], [$stored['source'], $stored['settings']], 'the source with its settings at once');
        $this->assertSame((new \ServiceSource())->defaultMapping()->toJson(), $stored['mapping']);
        $this->assertSame(Run::ENDED, self::stored($run)['state']);
        $this->assertNull(StreamState::forDefinition(self::DEF));
    }

    /** a refused switch comes back to the form of the picked source, not of the current one */
    public function test_settings_refusedSwitchStaysOnPickedSource(): void
    {
        self::definition(['source' => self::GONE]);
        $page = self::page();
        $post = self::browserPost(self::config()->settingsHtml(self::SOURCE));
        $post['aa']['u' . self::DEF]['year'] = ['MMVI'];

        $outcome = $page->handle($post + ['token' => self::token()], [], self::POST);

        $this->assertSame('settings_refused', $outcome[0] ?? null);
        $this->assertStringContainsString('source=' . rawurlencode(self::SOURCE), $page->afterPost($outcome));

        $post['aa']['u' . self::DEF]['year'] = ['2006'];
        $outcome = $page->handle($post + ['token' => self::token()], [], self::POST);
        $this->assertSame('settings_saved', $outcome[0] ?? null);
        $this->assertStringNotContainsString('source=', $page->afterPost($outcome));

        $page    = self::page();
        $outcome = $page->handle(self::settingsPost(['year' => 'MMVI']) + ['token' => self::token()], [], self::POST);
        $this->assertSame('settings_refused', $outcome[0] ?? null);
        $this->assertStringNotContainsString('source=', $page->afterPost($outcome), 'the current source needs no pick');
    }

    /** a new CSV import has no delimiter stored, which the grabber reads as a comma - the form shows the comma,
     *  in a text field with the usual delimiters to choose from */
    public function test_settings_csvDelimiterShowsTheComma(): void
    {
        self::definition(['source' => 'core:csvurl']);

        $dom   = self::dom(self::config()->settingsHtml());
        $input = null;
        foreach ($dom->getElementsByTagName('input') as $el) {
            $input = str_contains($el->getAttribute('name'), '[delimiter]') ? $el : $input;
        }
        $this->assertNotNull($input);
        $this->assertSame(['text', ','], [$input->getAttribute('type'), $input->getAttribute('value')]);
        $presets = [];
        foreach ($dom->getElementById($input->getAttribute('list'))?->getElementsByTagName('option') ?? [] as $option) {
            $presets[] = $option->getAttribute('value');
        }
        $this->assertSame([',', ';', '\t', '|', '~'], $presets);

        // the form sent back as shown changes nothing
        self::perms(PS_FEEDING, PS_FEEDING);
        $def      = Definition::fresh(self::DEF) ?? throw new \LogicException('No definition');
        $settings = ['url' => 'https://example.org/data.csv'];
        $this->assertSame('CHANGED', Service::changeSettings($def, 'core:csvurl', $settings, AuthGetUid())->code);
        $def = Definition::fresh(self::DEF) ?? throw new \LogicException('No definition');
        $this->assertSame('SAME', Service::changeSettings($def, 'core:csvurl', $settings + ['delimiter' => ','], AuthGetUid())->code);
        $this->assertSame('CHANGED', Service::changeSettings($def, 'core:csvurl', $settings + ['delimiter' => ';'], AuthGetUid())->code);
    }

    /** a delimiter that is not among the presets goes the way of the form: posted, validated, stored */
    public function test_settings_csvDelimiterTypedIsStored(): void
    {
        self::definition(['source' => 'core:csvurl']);
        self::perms(PS_FEEDING, PS_FEEDING);

        $fields = ['url' => 'https://example.org/data.csv'];
        $this->assertStringContainsString('aa-ok', self::act(['source' => 'core:csvurl'] + self::settingsPost($fields + ['delimiter' => '#'])));
        $this->assertSame('#', json_decode(self::stored(self::DEF)['settings'], true)['delimiter']);
        $this->assertStringContainsString('aa-err', self::act(['source' => 'core:csvurl'] + self::settingsPost($fields + ['delimiter' => '##'])));
        $this->assertSame('#', json_decode(self::stored(self::DEF)['settings'], true)['delimiter']);
    }

    /** a bool default on could never be switched off - blank is off, so it is neither shown nor taken as unchanged */
    public function test_settings_boolDefaultIgnored(): void
    {
        \ServiceSource::$activeOn = true;
        self::definition(['settings' => '{"territory":"cz"}']);

        $checked = false;
        foreach (self::dom(self::config()->settingsHtml())->getElementsByTagName('input') as $input) {
            $checked = $checked || (str_contains($input->getAttribute('name'), '[active]') && $input->hasAttribute('checked'));
        }
        $this->assertFalse($checked);

        $def = Definition::fresh(self::DEF) ?? throw new \LogicException('No definition');
        $this->assertSame('CHANGED', Service::changeSettings($def, self::SOURCE, ['territory' => 'cz', 'active' => '1'], AuthGetUid())->code, 'on is stored, not dropped as the default');
        $stored = Definition::settingsOf((Definition::fresh(self::DEF) ?? throw new \LogicException('No definition'))->snapshot());
        $this->assertSame('1', $stored['active'] ?? null);
    }

    /** the save of the settings is the button of the other forms of the administration - Ctrl+S, sent once -
     *  with Cancel back to the tab; one bar, since the form asks before it is sent */
    public function test_settings_saveButtonsOfTheAdministration(): void
    {
        self::definition(['source' => 'core:csvurl']);
        self::perms(PS_FEEDING, PS_FEEDING);

        $html = self::config()->settingsHtml();
        $save = self::submit($html, 'Save the settings');
        $this->assertSame(['update', 'S', 'btn-l aa-once'], [$save->getAttribute('name'), $save->getAttribute('accesskey'), $save->getAttribute('class')]);
        $this->assertSame(1, substr_count($html, 'class="aa-tab-buttons"'));
        $this->assertMatchesRegularExpression('~<input type="button" name="cancel"[^>]* data-url="[^"]*tab=source"~', $html);
    }

    public function test_settings_noCustomSources_theCoreOnesToPick(): void
    {
        $root = sys_get_temp_dir() . '/aa-detailconfig-' . getmypid();
        @mkdir("$root/empty", 0o700, true);
        Registry::setCustomRootForTests($root, "$root/empty");
        try {
            self::definition(['source' => 'core:csvurl']);

            $html = self::config()->settingsHtml();
        } finally {
            rmdir("$root/empty");
            rmdir($root);
        }

        $this->assertStringContainsString('Kind of sourceCSV file at a URL', self::text($html), 'the source is a fact of the import');
        // two core sources are open to everyone, so whoever may manage the import always has another one to pick
        $this->assertStringContainsString('Change the kind of source', $html);
        $this->assertStringContainsString('<option value="core:csvfile">CSV file</option>', $html);
        $this->assertStringNotContainsString('core:ctk', $html, 'a restricted source is not offered');
    }

    /** a source with nothing to set: a note, not a form whose button would save nothing */
    public function test_settings_sourceWithoutSettings_hasNoForm(): void
    {
        self::definition(['source' => 'core:ctk', 'settings' => '']);

        $html = self::config()->settingsHtml();

        $this->assertStringContainsString('The source has no settings.', $html);
        $this->assertStringNotContainsString('Save the settings', $html);
        $this->assertStringNotContainsString('method="post"', $html);
    }

    /** the choice of a source is a GET form of the page; an unknown pick shows the current source */
    public function test_settings_sourceChoiceIsGet(): void
    {
        self::definition(['source' => self::GONE]);

        $html = self::config()->settingsHtml('custom:nonsense');
        $doc  = self::dom($html);

        $get = null;
        foreach ($doc->getElementsByTagName('form') as $form) {
            $get = ($form->getAttribute('method') === 'get') ? $form : $get;
        }
        $this->assertNotNull($get);
        $fields = [];
        foreach ($get->getElementsByTagName('input') as $input) {
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }
        $this->assertSame(self::SLICE, $fields['change_id'] ?? null);
        $this->assertSame(self::DEF, $fields['id'] ?? null);
        $this->assertArrayNotHasKey('token', $fields, 'it changes nothing');
        $options = [];
        foreach ($get->getElementsByTagName('option') as $option) {
            $options[$option->getAttribute('value')] = $option->hasAttribute('selected');
        }
        $this->assertSame(['core:csvfile' => false, 'core:csvurl' => false, self::SOURCE => false], $options);
        $this->assertStringContainsString('not available', $html, 'the settings of the missing current source');
        $this->assertStringNotContainsString('name="stored"', $html, 'no settings form for it');
    }

    /** a source only a superadmin adds is not offered to others; the current one stays to be seen */
    public function test_sourceChoiceHtml_nonSuperadmin_doesNotOfferRestricted(): void
    {
        $dir = __DIR__ . '/fixtures/keys';
        Registry::setCustomRootForTests(dirname($dir), $dir);
        self::definition(['source' => 'custom:keyless']);
        self::definition(['source' => 'custom:restricted'], self::OTHER_DEF);
        $options = static function (string $id): array {
            $values = [];
            foreach (self::dom(self::page($id)->config()->settingsHtml())->getElementsByTagName('option') as $option) {
                $values[] = $option->getAttribute('value');
            }
            return $values;
        };

        $this->assertNotContains('custom:restricted', $options(self::DEF));
        $this->assertContains('custom:keyed', $options(self::DEF));
        $this->assertContains('custom:restricted', $options(self::OTHER_DEF), 'the current source');

        $GLOBALS['r_superuser'] = [AA_ID => true];
        $this->assertContains('custom:restricted', $options(self::DEF));
    }

    public function test_settings_sliceIdWithoutFeedingRefused(): void
    {
        self::definition();
        self::perms(PS_FEEDING, PS_EDIT_ALL_ITEMS);
        TableDb::$log = [];

        $msg = self::act(self::settingsPost(['slice' => self::OTHER]));

        $this->assertStringContainsString('aa-err', $msg);
        $this->assertStringContainsString('names a slice whose feeding you do not manage.', $msg);
        $this->assertSame([], TableDb::writes());

        self::perms(PS_FEEDING, PS_FEEDING);
        $this->assertStringContainsString('aa-ok', self::act(self::settingsPost(['slice' => self::OTHER])));
        $this->assertSame(['slice' => self::OTHER], json_decode(self::stored(self::DEF)['settings'], true));
    }

    /** a form made before another save - of the settings or the source - would undo it */
    public function test_settings_staleFormRefused(): void
    {
        self::definition(['settings' => '{"territory":"cz"}']);
        $old = self::settingsPost(['territory' => 'at']);
        $this->assertStringContainsString('aa-ok', self::act(self::settingsPost(['territory' => 'sk'])), 'saved meanwhile');
        TableDb::$log = [];

        foreach (['made before' => $old['stored'], 'none' => null, 'array' => [$old['stored']]] as $case => $stored) {
            $post           = $old;
            $post['stored'] = $stored;

            $msg = self::act($post);

            $this->assertStringContainsString('aa-err', $msg, $case);
            $this->assertStringContainsString('changed meanwhile', $msg, $case);
        }
        foreach (['no source' => null, 'array' => [self::SOURCE]] as $case => $source) {
            $post           = self::settingsPost(['territory' => 'at']);
            $post['source'] = $source;
            $this->assertStringContainsString('aa-err', self::act($post), $case);
        }
        $this->assertSame([], TableDb::writes());
        $this->assertSame(['territory' => 'sk'], json_decode(self::stored(self::DEF)['settings'], true));
    }

    public function test_settings_postOnly(): void
    {
        self::definition();
        $page = self::page();
        TableDb::$log = [];

        $this->assertNull($page->handle(self::settingsPost(['territory' => 'sk']) + ['token' => self::token()], [], ['REQUEST_METHOD' => 'GET']));
        $this->assertStringContainsString('expired', self::shown($page, $page->handle(self::settingsPost(['territory' => 'sk']), [], self::POST)));
        $this->assertSame([], TableDb::writes());
    }

    public function test_settings_sourceWithoutPropertiesOrFailing(): void
    {
        self::definition();
        \ServiceSource::$failProperties = new \RuntimeException('bug <b>');
        TableDb::$log = [];

        $html = self::config()->settingsHtml();

        $this->assertStringContainsString('did not describe its settings', $html);
        $this->assertStringNotContainsString('bug', $html);
        $this->assertStringNotContainsString('Access keys', $html, 'the source declares none');
        \ServiceSource::$credentials = [['vendor' => 'd4keys', 'context' => '']];
        $this->assertStringContainsString('<code>d4keys</code>', self::config()->settingsHtml(), 'a missing key may be why: its state is still shown');
        \ServiceSource::$credentials = [];
        $this->assertSame([], TableDb::writes(), 'a page that only reads logs nothing');
    }

    /** a source with keys: the feeding right sees its settings, only a superadmin changes them */
    public function test_settings_keysSourceDisabledForEditor(): void
    {
        \ServiceSource::$credentials = [['vendor' => 'd4keys', 'context' => '']];
        self::definition(['settings' => '{"territory":"cz"}']);
        $config = self::config();
        $html   = $config->settingsHtml() . $config->mappingHtml();
        $reason = 'This import uses API keys, so only a superadmin may change or delete it.';

        foreach (['Save the settings', 'Reset mapping from the source'] as $label) {
            $button = self::submit($html, $label);
            $this->assertTrue($button->hasAttribute('disabled'), $label);
            $this->assertSame($reason, $button->getAttribute('title'), $label);
        }
        $this->assertStringContainsString($reason, self::text($html), 'said on the page, not only in a title');
        $this->assertMatchesRegularExpression('~name="aa\[[^"]*\]\[tags\].*<div class="aa-import-rowname">Access keys</div>.*<code>d4keys</code>.*Save the settings~s', $html, 'the keys are a row of the settings, under their fields and above the button');
        $this->assertStringNotContainsString('<h3>', $config->settingsHtml(), 'no section of their own');
        $this->assertStringContainsString($reason, self::act(self::settingsPost(['territory' => 'sk'])));
        $this->assertStringContainsString($reason, self::act(['action' => 'reset_mapping']));
        $this->assertSame(['territory' => 'cz'], json_decode(self::stored(self::DEF)['settings'], true));

        $GLOBALS['r_superuser'] = [AA_ID => true];
        $this->assertFalse(self::submit(self::config()->settingsHtml(), 'Save the settings')->hasAttribute('disabled'));
        $this->assertStringContainsString('aa-ok', self::act(self::settingsPost(['territory' => 'sk'])));
    }

    /** unreadable stored settings are said by the settings form; the keys do not depend on them */
    public function test_settings_unreadableStoredSettings(): void
    {
        \ServiceSource::$credentials = [['vendor' => 'd4unread', 'context' => '']];
        self::definition(['settings' => '{"broken"']);

        $html = self::config()->settingsHtml();

        $this->assertStringContainsString('The stored settings cannot be read', $html);
        $this->assertSame([['d4unread', 'Key is missing']], self::tableRows($html, 'aa-import-keys'));
    }

    // ------------------------------------------------------------ the name and the switch of planned starts

    /** the form a browser posts back unchanged changes nothing; open, the first thing of the page, with the save bar of the administration */
    public function test_basics_formRoundTripUnchanged(): void
    {
        self::definition();
        $html = self::config()->basicsHtml();

        $this->assertMatchesRegularExpression('~<details id="aa-import-basics" class="aa-page-section" open>~', $html, 'open, and not replaced while a run goes on');
        $this->assertStringContainsString('value="prices ' . self::DEF . '"', $html);
        $this->assertStringNotContainsString('type="checkbox"', $html, 'the switch of planned starts stands with the plan');
        $this->assertFalse(self::submit($html, 'Save')->hasAttribute('disabled'));
        $this->assertStringContainsString('nothing changed', self::act(self::browserPost($html, 'basics')));
        $page = self::page()->pageHtml(time(), ['tab' => 'status']);
        $this->assertStringStartsWith('<details id="aa-import-basics"', substr($page, (int) strpos($page, '<details')), 'the first section of the first tab');
        $this->assertSame('1', self::stored(self::DEF)['enabled']);
    }

    /** the name is saved, the switch stays; the open run goes on - it carries the id */
    public function test_basics_renamed(): void
    {
        self::definition();
        $run  = self::openRun();
        $post = self::browserPost(self::config()->basicsHtml(), 'basics');
        $key  = array_key_first($post['aa']['u' . self::DEF]);
        $post['aa']['u' . self::DEF] = [$key => ['  Prices of <b>today</b> ']];

        $this->assertStringContainsString('The name is saved.', self::act($post));

        $stored = self::stored(self::DEF);
        $this->assertSame('Prices of <b>today</b>', $stored['aa_name'], 'trimmed, stored as typed');
        $this->assertSame('1', $stored['enabled'], 'the form of the name has no switch');
        $this->assertNotNull(Run::unfinished(self::DEF)[0] ?? null);
        $this->assertSame($run, (string) Run::unfinished(self::DEF)[0]->getId());
        $this->assertStringContainsString('value="Prices of &lt;b&gt;today&lt;/b&gt;"', self::config()->basicsHtml(), 'escaped in the form');
    }

    /** @return array<string, array{string, string}> */
    public static function badNames(): array
    {
        return [
            'empty'      => ['   ', 'The import needs a name.'],
            'colon'      => ['prices: daily', 'may not contain a colon'],
            'like an id' => ['0123456789abcdef0123456789abcdef', 'may not contain a colon'],
            'taken'      => ['prices ' . self::OTHER_DEF, 'Another import of the slice has this name.'],
            'an emoji'   => ["news \u{1F4F0}", 'may not contain an emoji'],
            'not UTF-8'  => ["news \xE9", 'may not contain an emoji'],
        ];
    }

    #[DataProvider('badNames')]
    public function test_basics_nameRefused(string $name, string $why): void
    {
        self::definition();
        self::definition([], self::OTHER_DEF);
        $post = self::browserPost(self::config()->basicsHtml(), 'basics');
        $key  = array_key_first($post['aa']['u' . self::DEF]);
        $post['aa']['u' . self::DEF][$key] = [$name];

        $shown = self::act($post);

        $this->assertStringContainsString('The import was not saved:', $shown);
        $this->assertStringContainsString($why, $shown);
        $this->assertSame('prices ' . self::DEF, self::stored(self::DEF)['aa_name']);
    }

    /** a post without the name - a forged or cut one - saves nothing */
    public function test_basics_postWithoutName_refused(): void
    {
        $def = self::definition();

        $this->assertStringContainsString('The import needs a name.', self::act(['action' => 'basics', 'stored' => Service::basicsHash($def)]));
        $this->assertStringContainsString('it changed meanwhile', self::act(['action' => 'basics']), 'nor one that does not say what it was made from');
        $this->assertSame('1', self::stored(self::DEF)['enabled']);
    }

    /** a page left open does not undo what another user saved meanwhile - the name by an old switch, the switch by an old name form */
    public function test_basics_formOfAnOlderState_refused(): void
    {
        self::definition();
        $name   = self::browserPost(self::config()->basicsHtml(), 'basics');
        $switch = self::browserPost(self::page()->planHtml(time()), 'enabled');
        $this->assertStringContainsString('Planned starts are switched off.', self::act($switch));

        $this->assertStringContainsString('The import was not saved: it changed meanwhile.', self::act($name));
        $this->assertStringContainsString('The import was not saved: it changed meanwhile.', self::act($switch), 'pressed twice on an old page');
        $this->assertSame('', self::stored(self::DEF)['enabled'] ?? '', 'still off');
    }

    /** a save of the name comes back to the tab of its form, the switch to the plan it stands in */
    public function test_basics_returnsToItsPlace(): void
    {
        self::definition();
        $post = self::browserPost(self::config()->basicsHtml(), 'basics');
        $key  = array_key_first($post['aa']['u' . self::DEF]);
        $post['aa']['u' . self::DEF][$key] = ['a: b'];
        $page = self::page();

        $this->assertStringEndsWith('tab=status', $page->afterPost($page->handle($post + ['token' => self::token()], [], self::POST, ['tab' => 'mapping'])));

        $page = self::page();
        $this->assertStringEndsWith('tab=status#aa-import-plan', $page->afterPost($page->handle(self::browserPost(self::page()->planHtml(time()), 'enabled') + ['token' => self::token()], [], self::POST)));
    }

    /** a planned task that calls the import by its name stops calling it: the rename says so; one calling the id goes on */
    public function test_basics_renamed_plannedTaskCallingTheOldName_warned(): void
    {
        self::definition();
        $task = static function (string $id, string $call): void {
            foreach (['aa_type' => 'AA_Plannedtask', 'aa_owner' => self::SLICE, 'aa_name' => 'nightly', 'task' => $call, 'time' => '0 3 * * *', 'shift' => '0'] as $property => $value) {
                TableDb::$tables['object_text'][] = ['id' => 800000 + count(TableDb::rows('object_text')), 'object_id' => $id, 'property' => $property, 'priority' => 0, 'value' => $value, 'flag' => null];
            }
        };
        $task(str_repeat('7', 32), '{import:' . self::DEF . '}');
        $rename = static function (string $name): string {
            $post = self::browserPost(self::config()->basicsHtml(), 'basics');
            $post['aa']['u' . self::DEF][array_key_first($post['aa']['u' . self::DEF])] = [$name];
            return self::act($post);
        };

        $this->assertStringNotContainsString('aa-err', $rename('Prices "two"'), 'called by the id');

        // one task calls it by both, another calls the name the import gets: as many tasks call it after as before
        $task(str_repeat('8', 32), '{import:prices "two"} {import:' . self::DEF . '}');
        $task(str_repeat('9', 32), '{import:prices 3}');
        \AA::Contentcache()->clear();
        $this->assertStringNotContainsString('aa-err', $rename('PRICES "TWO" '), 'the same name to {import}');
        $shown = $rename('prices 3');

        $this->assertStringContainsString('The name is saved.', $shown);
        $this->assertStringContainsString('calls the import by its old name &quot;PRICES &quot;TWO&quot;&quot; and no longer starts it', $shown);
    }

    /** the switch stands with the plan: one button, saying what it does; pressed, it says what happened */
    public function test_switch_offAndOnAgain(): void
    {
        self::definition();
        $plan = self::page()->planHtml(time());
        $this->assertSame('', self::submit($plan, 'Switch planned starts off')->getAttribute('disabled'));

        $this->assertStringContainsString('Planned starts are switched off. By hand the import starts as before.', self::act(self::browserPost($plan, 'enabled')));
        $this->assertSame('', self::stored(self::DEF)['enabled'] ?? '');
        $this->assertSame('prices ' . self::DEF, self::stored(self::DEF)['aa_name'], 'the name stays');

        $plan = self::page()->planHtml(time());
        $this->assertStringContainsString('Switched off', self::text($plan));
        $this->assertStringContainsString('Planned starts are switched on.', self::act(self::browserPost($plan, 'enabled')));
        $this->assertSame('1', self::stored(self::DEF)['enabled']);
        $this->assertStringContainsString('No such action.', self::act(['action' => 'enabled', 'stored' => Service::basicsHash(Definition::fresh(self::DEF) ?? throw new \LogicException('No definition'))]), 'a post that does not say which way');
    }

    /** an import whose stored name the slice would no longer take - two of one name - can still be switched off */
    public function test_switch_storedNameNoLongerAllowed_switchedOff(): void
    {
        self::definition();
        self::definition(['aa_name' => 'prices ' . self::DEF], self::OTHER_DEF);
        $this->assertSame('prices ' . self::DEF, self::stored(self::OTHER_DEF)['aa_name']);

        $this->assertStringContainsString('aa-ok', self::act(self::browserPost(self::page()->planHtml(time()), 'enabled')));
        $this->assertSame('', self::stored(self::DEF)['enabled'] ?? '');
    }

    /** an import that uses API keys is renamed or switched by a superadmin only, as its old form had it */
    public function test_basics_keysSourceForSuperadminOnly(): void
    {
        \ServiceSource::$credentials = [['vendor' => 'd4keys', 'context' => '']];
        $def    = self::definition();
        $reason = 'This import uses API keys, so only a superadmin may change or delete it.';
        $html   = self::config()->basicsHtml();
        $plan   = self::page()->planHtml(time());
        $post   = ['action' => 'enabled', 'enabled' => '0', 'stored' => Service::basicsHash($def)];

        $this->assertTrue(self::submit($html, 'Save')->hasAttribute('disabled'));
        $this->assertStringContainsString($reason, self::text($html));
        $this->assertTrue(self::submit($plan, 'Switch planned starts off')->hasAttribute('disabled'));
        $this->assertStringContainsString($reason, self::act($post));
        $this->assertSame('1', self::stored(self::DEF)['enabled'], 'not switched off');

        $GLOBALS['r_superuser'] = [AA_ID => true];
        $this->assertStringContainsString('aa-ok', self::act($post));
        $this->assertSame('', self::stored(self::DEF)['enabled'] ?? '');
    }

    /** @return array<string, array{array<string, string>}> */
    public static function brokenImports(): array
    {
        return ['a source no longer installed' => [['source' => self::GONE]], 'settings that cannot be read' => [['settings' => '{"broken"']]];
    }

    /** a broken import can still be renamed or switched off: neither asks its source
     *  @param array<string, string> $props */
    #[DataProvider('brokenImports')]
    public function test_basics_shownWhateverTheSource(array $props): void
    {
        $def  = self::definition($props);
        $html = self::config()->basicsHtml();
        $this->assertStringContainsString('name="aa[u' . self::DEF . ']', $html);
        $post = self::browserPost($html, 'basics');
        $key  = array_key_first($post['aa']['u' . self::DEF]);
        $post['aa']['u' . self::DEF][$key] = ['renamed'];
        $this->assertStringContainsString('aa-ok', self::act($post));
        $this->assertSame('renamed', self::stored(self::DEF)['aa_name']);
        $this->assertStringContainsString('aa-ok', self::act(['action' => 'enabled', 'enabled' => '0', 'stored' => Service::basicsHash(Definition::fresh(self::DEF) ?? $def)]));
        $this->assertSame('', self::stored(self::DEF)['enabled'] ?? '');
    }

    /** an import fed by a file starts by its upload, never by a plan: it has a name and no switch */
    public function test_basics_uploadSource_nameOnly(): void
    {
        $def = self::definition(['source' => 'core:ctk', 'settings' => '', 'enabled' => '1']);
        $GLOBALS['r_superuser'] = [AA_ID => true];
        $html = self::config()->basicsHtml();

        $this->assertStringContainsString('<h2 class="aa-tab-title">Name</h2>', $html);
        $this->assertSame('', self::config()->switchHtml());
        $post = self::browserPost($html, 'basics');
        $key  = array_key_first($post['aa']['u' . self::DEF]);
        $post['aa']['u' . self::DEF][$key] = ['news'];
        $this->assertStringContainsString('The name is saved.', self::act($post));
        $this->assertSame('news', self::stored(self::DEF)['aa_name']);
        $this->assertStringContainsString('No such action.', self::act(['action' => 'enabled', 'enabled' => '0', 'stored' => Service::basicsHash($def)]));
        $this->assertSame('1', self::stored(self::DEF)['enabled']);
    }

    // ------------------------------------------------------------ keys

    public function test_keys_hintOnlyForSuperadmin(): void
    {
        define('AA_APIKEY_D4SET_LOGIN', 'abcdefghijklmnop<Z9>');
        \ServiceSource::$credentials = [['vendor' => 'd4set', 'context' => 'login'], ['vendor' => 'd4missing', 'context' => '']];
        self::definition();

        $rows = self::tableRows(self::config()->settingsHtml(), 'aa-import-keys');
        $this->assertSame([['d4set login', 'Key is set'], ['d4missing', 'Key is missing']], $rows, 'the state, no hint');

        $GLOBALS['r_superuser'] = [AA_ID => true];
        $html = self::config()->settingsHtml();
        $rows = self::tableRows($html, 'aa-import-keys');
        $this->assertSame(['d4set login', 'Key is set'], array_slice($rows[0], 0, 2));
        $this->assertStringContainsString('<Z9>', $rows[0][2], 'the end of the key');
        $this->assertStringContainsString('&lt;Z9&gt;', $html, 'escaped');
        $this->assertStringNotContainsString('abcdefghijklmnop', $html);
        $this->assertStringContainsString('AA_APIKEY_D4MISSING', $rows[1][2], 'where to set it');
    }

    public function test_keys_valueNeverRendered(): void
    {
        define('AA_APIKEY_D4KEY', 'Secret-Value-1234567890');
        define('AA_APIKEY_D4BROKEN', "Broken-Value\nsecond-line-0987");
        \ServiceSource::$credentials = [['vendor' => 'd4key', 'context' => ''], ['vendor' => 'd4broken', 'context' => ''], ['vendor' => '<i>v</i>', 'context' => '<b>c</b>']];
        self::definition();

        foreach (['editor' => [], 'superadmin' => [AA_ID => true]] as $case => $superuser) {
            $GLOBALS['r_superuser'] = $superuser;
            $page = self::page();
            $html = $page->config()->settingsHtml() . $page->config()->mappingHtml() . $page->html(time());

            foreach (['Secret-Value', '1234567890', 'Broken-Value', 'second-line'] as $part) {
                $this->assertStringNotContainsString($part, $html, "$case: $part");
            }
            $rows = self::tableRows($html, 'aa-import-keys');
            $this->assertSame(['Key is set', 'Key is damaged', 'Key is missing'], array_column($rows, 1), $case);
            $this->assertSame('<i>v</i> <b>c</b>', $rows[2][0], "$case: the names the source gives, as text");
            $this->assertStringNotContainsString('<i>v', $html, $case);
        }
    }

    public function test_keys_noneOrSourceFailing(): void
    {
        self::definition();
        $this->assertStringNotContainsString('Access keys', self::config()->settingsHtml(), 'a source that needs no key says nothing of keys');

        \ServiceSource::$refuse = new \RuntimeException('bug');
        $this->assertStringNotContainsString('Access keys', self::config()->settingsHtml(), 'the keys need no instance');

        \ServiceSource::$failKeys = new \RuntimeException('bug');
        $this->assertStringContainsString('did not say which keys', self::config()->settingsHtml());

        \ServiceSource::$failKeys    = null;
        \ServiceSource::$credentials = ['csu'];
        $this->assertStringContainsString('did not say which keys', self::config()->settingsHtml(), 'a list of another shape');
    }

    // ------------------------------------------------------------ an editor of the items: his CSV import

    /** an editor sets up and runs his import of an uploaded file from its page; what is the feeding
     *  right's - the switch of planned starts, a mapping from the source, a start from the network -
     *  stays refused, and so does an expression of a forged post */
    public function test_handle_editor_actionsOfAnUploadableImport_pass(): void
    {
        self::editorCsv();
        foreach (['enabled' => ['enabled' => '1'], 'reset_mapping' => [], 'adopt' => ['key' => 'a'], 'check' => [], 'changed' => [], 'baseline' => []] as $action => $more) {
            $this->assertSame(['refused', 'FORBIDDEN'], self::page()->handle(['action' => $action, 'token' => self::token()] + $more, [], self::POST), $action);
        }

        $name = self::browserPost(self::config()->basicsHtml(), 'basics');
        $name['aa']['u' . self::DEF] = [array_key_first($name['aa']['u' . self::DEF]) => ['Prices']];
        $this->assertStringContainsString('The name is saved.', self::act($name));
        $settings = self::browserPost(self::config()->settingsHtml());
        $settings['aa']['u' . self::DEF]['delimiter'] = [';'];
        $this->assertSame('settings_saved', self::page()->handle($settings + ['token' => self::token()], [], self::POST)[0] ?? null);

        $page   = self::page();
        $staged = $page->handle(['action' => 'stage', 'token' => self::token(), 'text' => "key;name\nk1;x\nk2;y"], [], self::POST, ['tab' => 'source']);
        $this->assertSame('staged', $staged[0] ?? null);
        $page->afterPost($staged);
        $page->stepStarted();
        self::page()->outcomeOnceHtml();

        $mapping = self::browserPost(self::config()->mappingHtml(), 'mapping');
        $mapping['m']['headline........'] = ['kind' => 'column', 'col' => 'name'];
        $this->assertStringContainsString('aa-ok', self::act($mapping));
        $this->assertContains(['to' => 'headline........', 't' => 'copyfield', 'p' => ['field2copy' => 'name']], (Definition::fresh(self::DEF) ?? throw new \LogicException())->mapping()->rows);

        $stored = self::stored(self::DEF)['mapping'];
        $forged = self::browserPost(self::config()->mappingHtml(), 'mapping');
        $forged['m']['text...........1'] = ['kind' => 'expr', 'expr' => '{user:password}'];
        $this->assertStringContainsString(Definition::refusal('EXPRESSION'), self::text(self::act($forged)), 'a row of an expression');
        $forged = self::browserPost(self::config()->mappingHtml(), 'mapping') + ['filter' => '{user:password}'];
        $this->assertStringContainsString(Definition::refusal('EXPRESSION'), self::text(self::act($forged)), 'a filter');
        $this->assertSame($stored, self::stored(self::DEF)['mapping'], 'nothing stored');

        $page = self::page();
        $dry  = $page->handle(['action' => 'dry', 'token' => self::token()], [], self::POST, ['tab' => 'mapping']);
        $this->assertSame('dry_of_file', $dry[0] ?? null);
        $page->afterPost($dry);
        $page->stepStarted();
        $page = self::page();
        $this->assertStringContainsString('se_dataimports.php?', $page->afterPost((array) $page->handle(['action' => 'run', 'token' => self::token()], [], self::POST, ['tab' => 'mapping'])), 'the run of his file goes to its result page');
    }

    /** his mapping form: a column or a fixed text - no expression, nor the filter, the checks and the
     *  expression after the import, nor a reset from the source */
    public function test_mappingHtml_editor_offersColumnAndTextOnly(): void
    {
        self::editorCsv();

        $html = self::config()->mappingHtml();

        $this->assertStringContainsString('id="aa-import-mapform"', $html, 'his to change');
        $this->assertSame(['none', 'column', 'text'], self::options($html, 'm[relation........][kind]'));
        foreach (['m[relation........][expr]', 'filter', 'validate[]', 'after_stream'] as $name) {
            $this->assertStringNotContainsString('name="' . $name . '"', $html, $name);
        }
        $this->assertStringNotContainsString('data-aa-insert', $html, 'no column to put into an expression');
        $this->assertStringNotContainsString('reset_mapping', $html);

        self::perms(PS_FEEDING . PS_EDIT_ALL_ITEMS, '');
        $all = self::config()->mappingHtml();
        $this->assertSame(['none', 'column', 'text', 'expr'], self::options($all, 'm[relation........][kind]'), 'the feeding right writes expressions');
        $this->assertStringContainsString('name="filter"', $all);
        $this->assertStringContainsString('data-aa-insert', $all);
    }

    /** a mapping with an expression - of the feeding right - he sees as text, with why he may not change it */
    public function test_mappingHtml_editor_expressionMapping_isReadOnly(): void
    {
        self::editorCsv(['mapping' => (new Mapping([['to' => 'relation........', 't' => 'value', 'p' => ['new_flag' => 'h', 'new_content' => '{index:key}']]]))->toJson()]);
        $stored = self::stored(self::DEF)['mapping'];

        $html = self::config()->mappingHtml();

        $this->assertStringNotContainsString('id="aa-import-mapform"', $html);
        $this->assertStringContainsString('<code>{index:key}</code>', $html, 'its rows as text');
        $this->assertStringContainsString(Definition::refusal('EXPRESSION'), self::text($html), 'why he may not change it');
        $this->assertStringNotContainsString('reset_mapping', $html);
        $msg = self::act(['action' => 'mapping', 'stored' => Service::mappingHash(Definition::fresh(self::DEF) ?? throw new \LogicException()), 'end' => '1', 'm' => ['relation........' => ['kind' => 'column', 'col' => 'key']], 'store_mode' => 'insert', 'keyless' => '1']);
        $this->assertStringContainsString(Definition::refusal('EXPRESSION'), self::text($msg));
        $this->assertSame($stored, self::stored(self::DEF)['mapping']);
    }

    // ------------------------------------------------------------ helpers

    /** DEF over the CSV file source, every row a new item; the user edits all items, without the feeding right
     *  @param array<string, string> $props */
    private static function editorCsv(array $props = []): void
    {
        // Files names the file in the charset of the language
        $GLOBALS['mgettext_lang'] = 'en-utf8';
        self::definition($props + ['source' => 'core:csvfile', 'key_fields' => '[]', 'store_mode' => 'insert', 'enabled' => '']);
        self::perms(PS_EDIT_ALL_ITEMS, '');
    }

    /** @return list<string> the values of the options of the select $name in $html */
    private static function options(string $html, string $name): array
    {
        $values = [];
        foreach (self::dom($html)->getElementsByTagName('select') as $select) {
            if ($select->getAttribute('name') === $name) {
                foreach ($select->getElementsByTagName('option') as $option) {
                    $values[] = $option->getAttribute('value');
                }
            }
        }
        return $values;
    }

    /** a source with keys: the user, no superadmin, gets the mapping as a list */
    private static function listOnly(): void
    {
        \ServiceSource::$credentials = [['vendor' => 'd4list', 'context' => '']];
    }

    private static function page(string $id = self::DEF): DetailPage
    {
        return DetailPage::forRequest(self::SLICE, $id, AuthGetUid()) ?? throw new \LogicException('No page');
    }

    private static function config(): DetailConfig
    {
        return self::page()->config();
    }

    private static function token(): string
    {
        return FormToken::get('import-' . self::DEF);
    }

    /** posts $post with the token, follows the redirect: the message the GET page shows
     *  @param array<string, mixed> $post */
    private static function act(array $post): string
    {
        $page = self::page();
        return self::shown($page, $page->handle($post + ['token' => self::token()], [], self::POST));
    }

    /** @param ?array{string, string} $outcome */
    private static function shown(DetailPage $page, ?array $outcome): string
    {
        self::assertNotNull($outcome, 'the POST did something');
        $page->afterPost($outcome);
        return $page->outcomeOnceHtml();
    }

    /** the settings form of DEF as its widgets post it, made from the definition as stored now
     *  @param array<string, string> $fields  @return array<string, mixed> */
    private static function settingsPost(array $fields): array
    {
        $def = Definition::fresh(self::DEF) ?? throw new \LogicException('No definition');
        return ['action' => 'settings', 'source' => self::SOURCE, 'stored' => Service::settingsHash($def), 'aa' => ['u' . self::DEF => array_map(static fn(string $v): array => [$v], $fields)]];
    }

    /** What a browser posts of the settings form in $html: every field, an unchecked box not, the
     *  token too - as $_POST.
     *  @return array<string, mixed> */
    private static function browserPost(string $html, string $action = 'settings'): array
    {
        $doc = self::dom($html);
        foreach ($doc->getElementsByTagName('form') as $form) {
            if ($form->getAttribute('method') !== 'post') {
                continue;
            }
            $pairs = [];
            foreach ((new \DOMXPath($doc))->query('.//input|.//select|.//textarea', $form) ?: [] as $el) {
                $name = ($el instanceof \DOMElement) ? $el->getAttribute('name') : '';
                if (($name === '') || $el->hasAttribute('disabled')) {
                    continue;
                }
                $type = strtolower($el->getAttribute('type') ?: 'text');
                if (($el->nodeName === 'input') && (in_array($type, ['submit', 'button'], true) || (in_array($type, ['checkbox', 'radio'], true) && !$el->hasAttribute('checked')))) {
                    continue;
                }
                $value = match ($el->nodeName) {
                    'textarea' => $el->textContent,
                    'select'   => (new \DOMXPath($doc))->query('.//option[@selected]', $el)?->item(0)?->getAttribute('value') ?? '',
                    default    => $el->getAttribute('value'),
                };
                $pairs[] = rawurlencode($name) . '=' . rawurlencode($value);
            }
            parse_str(implode('&', $pairs), $post);
            if (($post['action'] ?? '') === $action) {
                unset($post['token']);
                return $post;
            }
        }
        throw new \LogicException("No $action form");
    }

    /** @param array<string, string> $props  a stored definition over ServiceSource */
    private static function definition(array $props = [], string $id = self::DEF): Definition
    {
        $def = new Definition();
        $def->setNew($id, self::SLICE, 'prices ' . $id);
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
        self::assertSame($id, $def->save());
        return $def;
    }

    /** @return string a running run of DEF, stored as Service stores one - for a source Service would not start */
    private static function openRun(): string
    {
        $def = Definition::fresh(self::DEF) ?? throw new \LogicException('No definition');
        return (string) DB_AA::transaction(static fn() => Run::start([
            'subject'     => self::DEF,
            'user'        => self::USER,
            'position'    => RunCursor::START,
            'mode'        => 'run',
            'snapshot'    => json_encode($def->snapshot(), JSON_THROW_ON_ERROR),
            'stream_keys' => '["s1"]',
            'trigger'     => 'manual',
        ]))->getId();
    }

    /** the slice's field $id gets the name $name */
    private static function nameField(string $id, string $name): void
    {
        $slice = \AA_Slice::getModule(self::SLICE);
        self::assertInstanceOf(\AA_Slice::class, $slice);
        $field = $slice->getField($id) ?? throw new \LogicException("No field $id");
        $slice->setFields(new FakeFields(self::SLICE, [new \AA_Field(['name' => $name] + iterator_to_array($field))]));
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

    /** @return list<list<string>> the text of the cells of the body rows of the table of class $class */
    private static function tableRows(string $html, string $class): array
    {
        $rows = [];
        foreach (self::dom($html)->getElementsByTagName('table') as $table) {
            if (!in_array($class, explode(' ', $table->getAttribute('class')), true)) {
                continue;
            }
            foreach ($table->getElementsByTagName('tbody')->item(0)?->getElementsByTagName('tr') ?? [] as $tr) {
                $cells = [];
                foreach ($tr->childNodes as $td) {
                    if ($td instanceof \DOMElement) {
                        $cells[] = trim((string) preg_replace('/\s+/', ' ', $td->textContent));
                    }
                }
                $rows[] = $cells;
            }
        }
        return $rows;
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

    /** what says how the import is now: the head and the unfinished run */
    private static function overview(DetailPage $page, int $now): string
    {
        return $page->headHtml($now) . $page->openRunHtml($now);
    }

    /** how the import starts: now, and when by itself */
    private static function actions(DetailPage $page, int $now): string
    {
        return $page->startHtml($now) . $page->planHtml($now);
    }
}
