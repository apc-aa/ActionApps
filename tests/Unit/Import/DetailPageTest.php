<?php

declare(strict_types=1);

namespace Tests\Unit\Import;

use AA\Api\JsonResponse;
use AA\Import\Catalog;
use AA\Import\CatalogPage;
use AA\Import\CheckResult;
use AA\Import\Definition;
use AA\Import\DetailPage;
use AA\Import\Registry;
use AA\Import\Run;
use AA\Import\RunCursor;
use AA\Import\Service;
use AA\Import\Stream;
use AA\Import\StreamState;
use AA\IO\DB\DB_AA;
use AA\IO\ImportFile;
use AA\Util\FormToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Api\Fixtures\JsonResponseReader;
use Tests\Unit\Central\Package\Fixtures\TableDb;
use Tests\Unit\Import\Fixtures\RunSteps;

require_once __DIR__ . '/fixtures/RunSteps.php';
require_once __DIR__ . '/../Api/Fixtures/JsonResponseReader.php';

/**
 * The detail page of an import: an overview, the actions - each only a POST with the token of
 * this import, through Service - and the last runs with their errors and samples, all escaped.
 * Each test in its own process: FakeSlice loads include/locsess.php, whose getDB() collides with
 * the stub tests/Unit/IO/DB loads when that directory runs first.
 */
#[RunTestsInSeparateProcesses]
final class DetailPageTest extends TestCase
{
    use RunSteps {
        setUp as private stepsSetUp;
        tearDown as private stepsTearDown;
    }

    private const SOURCE = 'custom:service';
    /** another import of SLICE */
    private const SIBLING = 'fedcba9876543210fedcba9876543210';
    /** an import of OTHER */
    private const FOREIGN = 'abcdefabcdefabcdefabcdefabcdef01';
    private const POST    = ['REQUEST_METHOD' => 'POST'];
    /** a site module */
    private const SITE = 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1';
    /** an import stored under SITE */
    private const OF_SITE = 'a2a2a2a2a2a2a2a2a2a2a2a2a2a2a2a2';
    /** what a start disables while a run is in the way */
    private const STARTS = ['run', 'changed', 'check', 'dry', 'stream', 'baseline'];
    /** a file of the CSV source: two rows, one value of them HTML */
    private const CSV = "key,name\nk1,<b>x</b>\nk2,y";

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
        \ServiceSource::$failMapping    = null;
        TableDb::$tables['module'] = [['id' => self::SLICE, 'type' => 'S'], ['id' => self::OTHER, 'type' => 'S'], ['id' => self::SITE, 'type' => 'W']];
        \AA::$module_id = self::SLICE;
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        \AA::$module_id = null;
        session_id('');
        // the files share the directory of the slice with the other tests
        array_map('unlink', glob(ImportFile::dirOf(self::SLICE) . '/' . ImportFile::PREFIX . '_*') ?: []);
        Registry::setCustomRootForTests(null);
        $this->stepsTearDown();
    }

    // ------------------------------------------------------------ the page of a definition

    /** unknown, foreign or malformed - one answer, so the page tells nothing of other slices' imports */
    public function test_forRequest_onlyDefinitionOfTheSlice(): void
    {
        self::definition();
        self::definition([], self::FOREIGN, self::OTHER);

        $this->assertInstanceOf(DetailPage::class, DetailPage::forRequest(self::SLICE, self::DEF, AuthGetUid()));
        foreach (['foreign' => self::FOREIGN, 'unknown' => 'ffffffffffffffffffffffffffffffff', 'name' => 'prices ' . self::DEF, 'upper' => strtoupper(self::DEF), 'array' => [self::DEF], 'null' => null, 'empty' => ''] as $case => $id) {
            $this->assertNull(DetailPage::forRequest(self::SLICE, $id, AuthGetUid()), $case);
        }
        $this->assertNull(DetailPage::forRequest(self::OTHER, self::DEF, AuthGetUid()), 'not on the page of another slice');
    }

    // ------------------------------------------------------------ an editor of the items

    /** an editor of all items of the slice opens an import of an uploaded file - also one he may only upload into */
    public function test_forRequest_editor_uploadableImport_opens(): void
    {
        self::csvFile();
        self::definition(['source' => 'core:ctk', 'settings' => ''], self::SIBLING);
        self::perms(PS_EDIT_ALL_ITEMS, '');

        $this->assertInstanceOf(DetailPage::class, DetailPage::forRequest(self::SLICE, self::DEF, AuthGetUid()));
        $this->assertInstanceOf(DetailPage::class, DetailPage::forRequest(self::SLICE, self::SIBLING, AuthGetUid()), 'one he may not change: he uploads into it');
        self::perms(PS_EDIT_SELF_ITEMS, PS_EDIT_ALL_ITEMS);
        $this->assertNull(DetailPage::forRequest(self::SLICE, self::DEF, AuthGetUid()), 'not an editor of all items of this slice');
    }

    /** an import that reads its source itself is the feeding right's - its page, its sections, of this slice or another */
    public function test_forRequest_editor_networkImport_isRefused(): void
    {
        self::definition();
        self::definition(['source' => 'core:csvurl', 'mapping' => '', 'key_fields' => ''], self::SIBLING);
        self::definition(['source' => 'core:csvfile'], self::FOREIGN, self::OTHER);
        self::loggedIn();
        self::perms(PS_EDIT_ALL_ITEMS, PS_EDIT_ALL_ITEMS);

        foreach (['network' => self::DEF, 'csv at an address' => self::SIBLING, 'of another slice' => self::FOREIGN] as $case => $id) {
            $this->assertNull(DetailPage::forRequest(self::SLICE, $id, AuthGetUid()), $case);
        }
        $answer = DetailPage::sectionsAnswer(self::SLICE, self::DEF, AuthGetUid(), time());
        $this->assertInstanceOf(JsonResponse::class, $answer);
        $this->assertSame(403, JsonResponseReader::read($answer)['status']);
    }

    /** the script of his page follows the run of his file as it follows any other */
    public function test_forRequest_editor_progressJsonOfHisImport_isServed(): void
    {
        self::loggedIn();
        self::csvFile(['key_fields' => '[]', 'store_mode' => 'insert']);
        self::perms(PS_EDIT_ALL_ITEMS, '');
        self::stage();
        $page = self::page();
        $page->afterPost((array) $page->handle(['action' => 'run', 'token' => self::token()], [], self::POST, ['tab' => 'mapping']));
        $runId = (string) Run::newestIds(self::DEF)[1];

        ['status' => $status, 'body' => $body] = JsonResponseReader::read(DetailPage::progressJson(self::SLICE, self::DEF, $runId, AuthGetUid()));

        $this->assertSame([200, Run::RUNNING], [$status, $body['state'] ?? null]);
        $this->assertIsString(DetailPage::sectionsAnswer(self::SLICE, self::DEF, AuthGetUid(), time()), 'and the sections of the page');
    }

    /** what is the feeding right's is not offered him: a plan, a start that reads the network, the
     *  switch of the planned starts, a source he could not manage */
    public function test_pageHtml_editor_noPlanNoNetworkRunNoEnabledNoDelete(): void
    {
        self::csvFile();
        self::perms(PS_EDIT_ALL_ITEMS, '');

        $status = self::page()->pageHtml(time(), ['tab' => 'status']);
        $source = self::page()->pageHtml(time(), ['tab' => 'source']);

        $buttons = self::buttons($status . $source);
        $this->assertSame([], array_intersect(['run', 'changed', 'check', 'dry', 'stream', 'baseline', 'enabled', 'reset_mapping', 'adopt'], array_keys($buttons)));
        $this->assertArrayHasKey('upload', $buttons, 'he uploads');
        $this->assertStringContainsString('name="action" value="basics"', $status, 'he names it');
        $this->assertArrayHasKey('stage', $buttons, 'he uploads a file to set it up');
        $this->assertStringNotContainsString('On a schedule', $status);
        $this->assertStringNotContainsString('planned starts', $status);
        $this->assertStringNotContainsString('Delete', $status . $source);
        $this->assertStringNotContainsString('<select name="source"', $source, 'no other source he could manage: nothing to choose');
        $this->assertStringNotContainsString('core:csvurl', $source);
    }

    /** he came from the item manager: the page stays in its menu, not in the settings of the slice */
    public function test_pageHtml_editor_hasTheItemManagerMenu(): void
    {
        self::csvFile();
        $this->assertSame(['sliceadmin', 'dataimports'], self::page()->frame());

        self::perms(PS_EDIT_ALL_ITEMS, '');
        $this->assertSame(['itemmanager', 'CSVimport'], self::page()->frame());
    }

    // ------------------------------------------------------------ overview

    public function test_overview_showsLastCheck(): void
    {
        self::definition();
        self::check(new CheckResult(false, 'AUTH', 'Key <b>refused</b> {user:password}'), self::NOW - 60);

        $html = self::overview(self::page(), time()) . self::actions(self::page(), time());

        $this->assertStringContainsString(date('Y-m-d H:i', self::NOW - 60), $html);
        $this->assertStringContainsString('Failed', $html);
        $this->assertStringContainsString('AUTH', $html);
        $this->assertStringContainsString('Key &lt;b&gt;refused&lt;/b&gt; {user:password}', $html, 'escaped, never expanded');
        $this->assertStringNotContainsString('<b>refused', $html);
    }

    /** a refusal the source threw is stored with its code and no message - the code tells it */
    public function test_overview_checkRefusalShowsItsCode(): void
    {
        self::definition();
        self::check(new CheckResult(false, 'NO_CREDENTIAL', ''), self::NOW);
        $this->assertStringContainsString('NO_CREDENTIAL', self::actions(self::page(), time()));

        self::check(new CheckResult(true, '', ''), self::NOW);
        $this->assertStringContainsString('Passed', self::actions(self::page(), time()));
    }

    public function test_overview_neverCheckedNeverRan(): void
    {
        self::definition();

        $html = self::overview(self::page(), time()) . self::actions(self::page(), time());

        $this->assertStringContainsString('Never ran', $html);
        $this->assertStringContainsString('Never checked', $html);
        $this->assertStringContainsString('Service', $html, 'the name of the source');
    }

    public function test_overview_lastRunAndOpenRun(): void
    {
        self::definition();
        $id = self::start()->runId;
        self::storedSet($id, 'counts', '{"read":7,"new":3,"updated":2,"same":5,"skipped":1,"filtered":4,"errors":1}');
        self::storedSet($id, 'progress', '{"label":"s2","done":1,"total":3}');
        self::storedSet($id, 'state', Run::ERROR);
        self::storedSet($id, 'error_code', 'TRANSPORT');
        self::storedSet($id, 'error_path', 's2:<i>job</i>');

        $html = self::overview(self::page(), time());

        $this->assertStringContainsString('Stopped by an error', $html);
        $this->assertStringContainsString('by hand', $html);
        $this->assertStringContainsString('Stopped by an error: 7 read, 3 added, 2 updated, 5 unchanged, 1 skipped, 4 filtered out, 1 item error. ', $html, 'how far the run got: its counts that are not zero');
        $this->assertStringNotContainsString('Last import:', $html, 'the import that still stands is not told twice');
        $this->assertStringContainsString('data-kind="bad"', $html, 'a stopped run is marked, not only worded');
        $this->assertStringContainsString('1 of 3', $html, 'how far the open run got');
        $this->assertStringContainsString('TRANSPORT', $html);
        $this->assertStringContainsString('s2:&lt;i&gt;job&lt;/i&gt;', $html);
        $this->assertMatchesRegularExpression('~<div class="aa-import-openrun">.*<div class="aa-import-fail">.*TRANSPORT.*value="resume".*value="end"~s', $html, 'why it stopped and what to do about it, in one block');
    }

    /** the verdict is one thing, how the import starts another: the schedule stands with the start buttons */
    public function test_overview_healthAndNextStart(): void
    {
        self::definition();
        $this->assertStringNotContainsString('Not planned', self::overview(self::page(), time()));
        $html = self::actions(self::page(), time());
        $this->assertStringContainsString('<dt>On a schedule</dt>', $html);
        $this->assertStringContainsString('Not planned', $html);
        $this->assertSame(1, substr_count($html, 'add a planned task'), 'the reason is said once');

        self::definition(['enabled' => '0']);
        $off = self::overview(self::page(), time());
        $this->assertStringContainsString('data-kind="idle"', $off, 'never ran - whether a task starts it is another fact');
        $this->assertStringNotContainsString('by hand', $off);
        $plan = self::actions(self::page(), time());
        $this->assertStringContainsString('Planned tasks do not start the import now.', $plan);
        $this->assertMatchesRegularExpression('~<button type="submit" class="aa-import-quiet aa-once">Switch planned starts on</button>~', $plan, 'the switch stands right there');
    }

    /** a new import of a source that needs settings: they come first, open, and the page says it once */
    public function test_detail_newImport_opensOnItsSource_messageOnce(): void
    {
        self::definition(['source' => 'core:csvurl', 'mapping' => '', 'key_fields' => '']);
        $reason = 'Fill in these settings of the source: URL of the file.';

        $html = self::page()->pageHtml(time(), []);

        $this->assertMatchesRegularExpression('~<a href="[^"]*tab=source"\s+aria-current="page">Source</a>~', $html, 'the tab of the one thing it needs');
        $this->assertMatchesRegularExpression('~<a href="[^"]*tab=status" >Status and runs</a>~', $html, 'the first tab is still one click away');
        $this->assertStringContainsString('id="aa-import-runs"', self::page()->pageHtml(time(), ['tab' => 'status']));
        $this->assertStringContainsString('id="aa-import-settings"', $html);
        $this->assertStringNotContainsString('id="aa-import-actions"', $html);
        $this->assertStringNotContainsString('id="aa-import-mapping"', $html);
        $this->assertSame(1, substr_count($html, $reason));
        $this->assertStringContainsString('data-kind="idle"', $html);
        $this->assertStringContainsString('Not set up', $html);
        $this->assertStringNotContainsString('Failing', $html);
        $this->assertStringNotContainsString('The mapping does not fit', $html, 'its mapping is empty only for want of the settings');
        $status = self::page()->pageHtml(time(), ['tab' => 'status']);
        $this->assertSame(1, substr_count($status, 'The source is not set up yet.</p>'), 'the actions say their common reason once');
        $this->assertStringNotContainsString('id="aa-import-settings"', $status);

        // the address is given, the mapping not yet: the import is still new, and nothing fails
        self::definition(['source' => 'core:csvurl', 'mapping' => '{"rows":[]}', 'key_fields' => '', 'settings' => '{"url":"https://example.org/a.csv"}'], self::SIBLING);
        $set = (DetailPage::forRequest(self::SLICE, self::SIBLING, AuthGetUid()) ?? throw new \LogicException('No page'))->pageHtml(time(), []);
        $this->assertMatchesRegularExpression('~<a href="[^"]*"\s+aria-current="page">Status and runs</a>~', $set, 'the source is set up, how it runs leads');
        $this->assertStringContainsString('id="aa-import-actions"', $set);
        $this->assertStringNotContainsString('id="aa-import-settings"', $set);
        $this->assertStringContainsString('The mapping is not complete yet', $set);
        $this->assertStringNotContainsString('Failing', $set);
        $this->assertStringNotContainsString('The mapping does not fit', $set);
        $this->assertStringContainsString('<a href="https://example.org/a.csv">https://example.org/a.csv</a>', $set, 'what the import reads, above the tabs');
    }

    /** "Not set up" is what the source says: it refuses the stored settings; a declaration that is
     *  no setting is passed over */
    public function test_newImport_sourceRefusingItsSettings_isNotSetUp(): void
    {
        \ServiceSource::$moreProperties = ['junk' => 'no property', 'needed' => new \AA_Property('needed', 'Needed', 'string', false, true, 'text', true)];
        \ServiceSource::$refuse         = new \AA\IO\SourceRefused('SETTINGS', 'Needed is missing');
        self::definition();

        $html = self::overview(self::page(), time()) . self::actions(self::page(), time());

        $this->assertStringContainsString('Not set up', $html);
        $this->assertStringContainsString('Fill in these settings of the source: Needed.', $html);
        $this->assertStringContainsString('The source is not set up yet.', $html);
    }

    /** settings all filled in, yet refused: the page says the source's words, not to fill something in */
    public function test_newImport_sourceRefusingFilledSettings_saysItsWords(): void
    {
        \ServiceSource::$refuse = new \AA\IO\SourceRefused('SETTINGS', 'The key column <b>Code</b> must be one of the columns');
        self::definition();

        $html = self::overview(self::page(), time()) . self::actions(self::page(), time());

        $this->assertStringContainsString('Not set up', $html);
        $this->assertStringContainsString('<p class="aa-import-reason">The source refuses its settings: The key column &lt;b&gt;Code&lt;/b&gt; must be one of the columns</p>', $html);
        $this->assertStringContainsString('<p class="aa-import-why aa-import-whybox">The source refuses its settings: The key column &lt;b&gt;Code&lt;/b&gt; must be one of the columns</p>', $html, 'the starts say why they are off');
        $this->assertStringNotContainsString('Fill in', $html);
        $this->assertStringNotContainsString('The source is not set up yet.', $html);
        $this->assertStringNotContainsString('<b>', $html);
    }

    // a required setting the source takes blank blocks nothing - Service would not refuse the start
    public function test_newImport_requiredSettingTheSourceTakesBlank_blocksNothing(): void
    {
        \ServiceSource::$moreProperties = ['needed' => new \AA_Property('needed', 'Needed', 'string', false, true, 'text', true)];
        self::definition();

        $html = self::overview(self::page(), time()) . self::actions(self::page(), time());

        $this->assertStringNotContainsString('Not set up', $html);
        $this->assertStringNotContainsString('The source is not set up yet.', $html);
    }

    public function test_noDisabledLabelAnywhere(): void
    {
        self::definition(['enabled' => '0']);
        $page = self::page();

        $html = self::overview($page, time()) . self::actions($page, time()) . $page->runsHtml(time());

        foreach (['Disabled', 'is disabled', 'import off', '>Off<', 'switched off'] as $label) {
            $this->assertStringNotContainsString($label, $html);
        }
    }

    /** the call a planned task makes is for whoever may write one by hand, and never live template code */
    public function test_overview_taskCallOnlyForASuperadmin(): void
    {
        self::definition();
        $call = '<code>&#123;import:' . self::DEF . ':changed&#125;</code>';
        $this->assertStringNotContainsString($call, self::actions(self::page(), time()));
        $GLOBALS['r_superuser'] = [AA_ID => true];
        try {
            $html = self::actions(self::page(), time());
        } finally {
            unset($GLOBALS['r_superuser']);
        }
        $this->assertStringContainsString($call, $html);
        $this->assertStringNotContainsString('{import', $html);
    }

    /** the page is rendered for its user, whoever is logged in */
    public function test_overview_taskCallByTheUserOfThePage(): void
    {
        self::definition();
        $call  = '<code>&#123;import:' . self::DEF . ':changed&#125;</code>';
        $other = 'uid-9';
        // the perms of the page's user, read from the storage, then those of the superadmin logged in
        $perm     = \AA::$perm;
        \AA::$perm = new class ([]) extends \AA_Perm {
            public function getUserPerms($uid, $objectType, $flags = 0): array
            {
                return (($uid === 'uid-9') && ($objectType === 'slice')) ? ['5b5b5b5b5b5b5b5b5b5b5b5b5b5b5b5b' => PS_FEEDING] : [];
            }
        };
        $page = DetailPage::forRequest(self::SLICE, self::DEF, $other) ?? throw new \LogicException('No page');
        \AA::$perm = $perm;
        $GLOBALS['r_superuser'] = [AA_ID => true];
        try {
            // alone: the rest of the overview asks for the perms of the page's user again
            $html = (new \ReflectionMethod($page, 'taskCallHtml'))->invoke($page);
        } finally {
            unset($GLOBALS['r_superuser']);
        }
        $this->assertStringNotContainsString($call, $html, 'the superadmin logged in is not the user of the page');
    }

    /** the runs table and the list read a run ended after an error the same way: failed */
    public function test_runs_showARunEndedAfterAnErrorAsFailed(): void
    {
        self::definition();
        $a = self::start()->runId;
        self::storedSet($a, 'state', Run::ENDED);
        self::storedSet($a, 'error_code', 'COLUMNS');
        self::storedSet($a, 'progress', '{"note":"SETTINGS_CHANGED"}');
        self::storedSet($a, 'started', (string) (time() - 900));
        $b = self::startMode('check');
        self::storedSet($b, 'state', Run::DONE);

        $html = self::page()->runsHtml(time());

        $this->assertMatchesRegularExpression('~<tr class="aa-import-run" data-outcome="error">.*?<strong>Stopped by an error</strong><small class="aa-import-then">then ended - the settings changed</small>~s', $html);
    }

    /** a check or a dry run is not an import: it never fills the last-import block or hides a real result */
    public function test_overview_lastImportIsToldApartFromANewerCheck(): void
    {
        self::definition();
        $import = self::start()->runId;
        self::storedSet($import, 'counts', '{"read":31,"new":1,"updated":30}');
        self::storedSet($import, 'state', Run::DONE);
        self::storedSet($import, 'started', (string) (time() - 7200));
        $check = self::startMode('check');
        self::storedSet($check, 'state', Run::DONE);
        self::storedSet($check, 'started', (string) (time() - 600));

        $html = self::overview(self::page(), time());

        $this->assertStringContainsString('Healthy', $html);
        $this->assertMatchesRegularExpression('~Last import: [^<]*2 h ago[^<]*31 read, 1 added, 30 updated</p>~', $html, 'the time and the counts are the import\'s');
        $this->assertMatchesRegularExpression('~value="check".*?Last time</strong> [-0-9: ]+: <span[^>]*>.*?</span> Passed~s', self::actions(self::page(), time()), 'the newer check is told by its button');
    }

    /** with no import, nothing is "since" it */
    public function test_overview_noImportSaysTheLatestRun(): void
    {
        self::definition();
        $check = self::startMode('check');
        self::storedSet($check, 'state', Run::DONE);

        $html = self::overview(self::page(), time());

        $this->assertStringContainsString('No import yet', $html);
        $this->assertStringNotContainsString('Last import:', $html);
    }

    public function test_overview_checkRunFillsInWhenTheStreamStateHoldsNoCheck(): void
    {
        self::definition();
        $check = self::startMode('check');
        self::storedSet($check, 'state', Run::DONE);

        $html = self::overview(self::page(), time()) . self::actions(self::page(), time());

        $this->assertStringNotContainsString('Never checked', $html);
        $this->assertStringContainsString('Passed', $html);
    }

    /** a check of the settings before a change says nothing of the new ones */
    public function test_overview_checkRunOfOldSettingsDoesNotCount(): void
    {
        self::definition();
        $check = self::startMode('check');
        self::storedSet($check, 'state', Run::DONE);
        self::storedSet(self::DEF, 'settings', '{"territory":"at"}');

        $html = self::overview(self::page(), time()) . self::actions(self::page(), time());

        $this->assertStringContainsString('Never checked', $html);
        $this->assertStringNotContainsString('Passed', $html);
    }

    /** the last import is found however many runs that stored nothing came after it */
    public function test_overview_lastImportBehindManyChecks(): void
    {
        self::definition();
        $import = self::importRun();
        self::storedSet($import, 'counts', '{"read":4,"new":4}');
        self::storedSet($import, 'started', (string) (self::NOW - 90000));
        for ($i = 0; $i < DetailPage::RUNS_SHOWN + 2; $i++) {
            $check = self::startMode('check');
            self::storedSet($check, 'state', Run::DONE);
            self::storedSet($check, 'started', (string) (self::NOW - 80000 + $i));
            TableDb::$tables['toexecute'] = [];
        }

        $html = self::overview(self::page(), self::NOW);

        $this->assertStringNotContainsString('No import yet', $html);
        $this->assertStringContainsString('Healthy', $html);
        $this->assertStringContainsString('4 read, 4 added</p>', $html);
    }

    /** the history is a table - a row per run saying when, what ran and how it went; no row of icons to decode */
    public function test_runs_tableSaysWhatRanInWords(): void
    {
        self::definition();
        $a = self::start()->runId;
        self::storedSet($a, 'state', Run::DONE);
        self::storedSet($a, 'counts', '{"read":2,"new":2}');
        self::storedSet($a, 'started', (string) (time() - 900));
        $b = self::startMode('check');
        self::storedSet($b, 'state', Run::DONE);

        $this->assertStringNotContainsString('aa-import-ribbon', self::overview(self::page(), time()));
        $html = self::page()->runsHtml(time());

        $this->assertSame(2, substr_count($html, '<tr class="aa-import-run"'));
        $this->assertMatchesRegularExpression('~<th scope="col">Started</th><th scope="col">What ran</th><th scope="col">Outcome</th>~', $html);
        $this->assertMatchesRegularExpression('~<td data-label="What ran">Source check<small>by hand</small></td><td class="aa-import-outcome" data-label="Outcome">.*?<strong>Finished</strong>~', $html, 'a check is named, not drawn');
        $this->assertStringContainsString('<td data-label="What ran">Import<small>by hand</small></td>', $html);
        $this->assertStringContainsString('A run is one start of the import', $html, 'the word is explained where its rows are');
    }

    public function test_overview_firstItemErrorIsShownEscaped(): void
    {
        self::definition();
        $id = self::start()->runId;
        self::storedSet($id, 'state', Run::DONE);
        self::storedSet($id, 'counts', '{"read":5,"new":3,"errors":2}');
        self::storedSet($id, 'errors', '[{"stream":"s1","job":"j","code":"BAD_ROW","msg":"<b>x</b>"}]');

        $html = self::overview(self::page(), time());

        $this->assertStringContainsString('Needs attention', $html);
        $this->assertStringContainsString('First item error:', $html);
        $this->assertStringContainsString('BAD_ROW: &lt;b&gt;x&lt;/b&gt; (s1 j)', $html);
    }

    public function test_overview_mappingProblemsInWords(): void
    {
        self::definition(['key_fields' => '["headline........"]']);

        $html = self::overview(self::page(), time());

        $this->assertStringContainsString('KEY_NOT_TARGET', $html);
        $this->assertStringContainsString('The mapping does not fill the key field headline.........', $html);
    }

    // ------------------------------------------------------------ actions

    public function test_post_withoutTokenDoesNothing(): void
    {
        self::definition();
        self::definition([], self::SIBLING);
        $page = self::page();
        TableDb::$log = [];

        foreach (['none' => [], 'wrong' => ['token' => 'x'], 'of another import' => ['token' => FormToken::get('import-' . self::SIBLING)], 'array' => ['token' => [self::token()]]] as $case => $token) {
            $msg = self::shown($page, $page->handle(['action' => 'run'] + $token, [], self::POST));

            $this->assertStringContainsString('expired', $msg, $case);
            $this->assertSame([], TableDb::writes(), $case);
        }
    }

    public function test_get_withActionDoesNothing(): void
    {
        self::definition();
        TableDb::$log = [];

        foreach (['GET', 'HEAD', ''] as $method) {
            $this->assertNull(self::page()->handle(['action' => 'run', 'token' => self::token()], [], ['REQUEST_METHOD' => $method]), $method);
        }
        $this->assertNull(self::page()->handle(['token' => self::token()], [], self::POST), 'a POST without an action');
        $this->assertSame([], TableDb::writes());
    }

    public function test_get_pageChangesNothing(): void
    {
        self::definition();
        self::start();
        TableDb::$log = [];

        $html = self::page()->html(time());

        $this->assertStringContainsString('<form method="post"', $html);
        $this->assertSame([], TableDb::writes());
    }

    public function test_post_runQueues(): void
    {
        self::definition();

        $msg = self::post('run');

        $runs = Run::unfinished(self::DEF);
        $this->assertCount(1, $runs);
        $this->assertSame(['run', 'manual', AuthGetUid(), false], [$runs[0]->mode(), (string) $runs[0]->getProperty('trigger'), (string) $runs[0]->getProperty('user'), $runs[0]->isDry()]);
        $this->assertStringContainsString('queued', $msg);
        $this->assertStringContainsString('aa-ok', $msg);
    }

    /** @return iterable<string, array{array<string, string>, string, string, string, list<string>}> post, mode, dry, limit, streams */
    public static function startActions(): iterable
    {
        yield 'changed'        => [['action' => 'changed'], 'changed', '', '', ['s1', 's2', 's3']];
        yield 'check'          => [['action' => 'check'], 'check', '', '', ['s1', 's2', 's3']];
        yield 'dry'            => [['action' => 'dry'], 'run', '1', '500', ['s1', 's2', 's3']];
        yield 'stream'         => [['action' => 'stream', 'stream_key' => 's2'], 'run', '', '', ['s2']];
        yield 'run of stream'  => [['action' => 'stream', 'stream_key' => 's1', 'dry' => '0'], 'run', '', '', ['s1']];
        yield 'dry of stream'  => [['action' => 'stream', 'stream_key' => 's3', 'dry' => '1'], 'run', '1', '500', ['s3']];
        yield 'baseline'       => [['action' => 'baseline'], 'baseline', '', '', ['s1', 's2', 's3']];
    }

    /** @param array<string, string> $post @param list<string> $streams */
    #[DataProvider('startActions')]
    public function test_post_eachStartAction(array $post, string $mode, string $dry, string $limit, array $streams): void
    {
        self::definition();

        self::act($post);

        $run = self::stored((string) Run::unfinished(self::DEF)[0]->getId());
        $this->assertSame([$mode, $dry, $limit, $streams], [$run['mode'], $run['dry'], $run['limit'], json_decode($run['stream_keys'], true)]);
    }

    /** @return iterable<string, array{array<string, string>, string}> post, what ran as the list says it */
    public static function runKinds(): iterable
    {
        yield 'run'           => [['action' => 'run'], 'Import<small>by hand</small>'];
        yield 'dry'           => [['action' => 'dry'], 'Dry run<small>by hand</small>'];
        yield 'check'         => [['action' => 'check'], 'Source check<small>by hand</small>'];
        yield 'run of stream' => [['action' => 'stream', 'stream_key' => 's2', 'dry' => '0'], 'Import<small>one stream: s2, by hand</small>'];
        yield 'dry of stream' => [['action' => 'stream', 'stream_key' => 's3', 'dry' => '1'], 'Dry run<small>one stream: s3, by hand</small>'];
        yield 'first items'   => [['action' => 'stream', 'stream_key' => 's2', 'dry' => '0', 'limit' => '3'], 'Import<small>one stream: s2, first 3 items, by hand</small>'];
        yield 'dry, first'    => [['action' => 'stream', 'stream_key' => 's2', 'dry' => '1', 'limit' => '7'], 'Dry run<small>one stream: s2, first 7 items, by hand</small>'];
        yield 'changed'       => [['action' => 'changed'], 'Import<small>changed only, by hand</small>'];
    }

    /** @param array<string, string> $post */
    #[DataProvider('runKinds')]
    public function test_runs_sayWhatKindOfRunItWas(array $post, string $kind): void
    {
        self::definition();
        self::act($post);

        $this->assertStringContainsString('<td data-label="What ran">' . $kind . '</td>', self::page()->runsHtml(time()));
    }

    /** more than one chosen - only a start from outside the page can choose them */
    public function test_runs_severalChosenStreamsAreCounted(): void
    {
        self::definition();
        $r = Service::start(Definition::fresh(self::DEF) ?? throw new \LogicException('No definition'), 'run', ['streams' => ['s1', 's3']], 'manual', AuthGetUid());
        $this->assertSame('queued', $r->code);

        $this->assertStringContainsString('>Import<small>2 streams, by hand</small></td>', self::page()->runsHtml(time()));
    }

    /** a source of one stream: a run of all it has names no stream */
    public function test_runs_fullRunOfOneStreamNamesNoStream(): void
    {
        self::definition();
        $id = self::start()->runId;
        self::storedSet($id, 'stream_keys', '["s1"]');

        $this->assertStringContainsString('>Import<small>by hand</small></td>', self::page()->runsHtml(time()));
    }

    public function test_post_badStreamOrActionRefused(): void
    {
        self::definition();

        foreach (['unknown stream' => ['action' => 'stream', 'stream_key' => 's9'], 'bad key' => ['action' => 'stream', 'stream_key' => 'a:b'], 'no key' => ['action' => 'stream'], 'array key' => ['action' => 'stream', 'stream_key' => ['s1']], 'unknown action' => ['action' => 'delete'], 'array action' => ['action' => ['run']]] as $case => $post) {
            $msg = self::act($post);

            $this->assertStringContainsString('aa-err', $msg, $case);
            $this->assertSame([], Run::unfinished(self::DEF), $case);
        }
    }

    public function test_post_withoutFeedingDoesNothing(): void
    {
        self::definition();
        $page = self::page();
        self::perms(PS_EDIT_ALL_ITEMS, PS_FEEDING);
        TableDb::$log = [];

        $msg = self::shown($page, $page->handle(['action' => 'run', 'token' => self::token()], [], self::POST));

        $this->assertStringContainsString('aa-err', $msg);
        $this->assertSame([], TableDb::writes());
    }

    /** Review Focus 3: a run of another definition - of this slice or another - is unknown here */
    public function test_post_definitionOfOtherSliceRefused(): void
    {
        self::definition();
        self::definition([], self::SIBLING);
        self::definition([], self::FOREIGN, self::OTHER);
        self::perms(PS_FEEDING, PS_FEEDING);
        $foreign  = self::start(self::FOREIGN)->runId;
        $sibling  = self::start(self::SIBLING)->runId;
        foreach ([$foreign, $sibling] as $id) {
            self::storedSet($id, 'state', Run::ERROR);
        }
        TableDb::$tables['toexecute'] = [];
        $before = TableDb::$tables;

        foreach (['foreign' => $foreign, 'sibling' => $sibling, 'junk' => 'x', 'array' => [$sibling]] as $case => $run) {
            foreach (['resume', 'end'] as $action) {
                $msg = self::act(['action' => $action, 'run' => $run]);

                $this->assertStringContainsString('No such run', $msg, "$case $action");
            }
        }
        $this->assertSame($before, TableDb::$tables);
        $this->assertNull(DetailPage::forRequest(self::SLICE, self::FOREIGN, AuthGetUid()));
    }

    public function test_post_resumeAndEndUseService(): void
    {
        self::definition();
        $id = self::start()->runId;
        self::storedSet($id, 'state', Run::ERROR);
        self::storedSet($id, 'error_code', 'TRANSPORT');
        TableDb::$tables['toexecute'] = [];

        $msg = self::act(['action' => 'resume', 'run' => $id]);

        $this->assertSame([Run::RUNNING, ''], [self::stored($id)['state'], self::stored($id)['error_code']]);
        $this->assertSame(['Import_' . self::DEF], array_column(self::queue(), 'selector'));
        $this->assertStringContainsString('aa-ok', $msg);

        $again = self::act(['action' => 'resume', 'run' => $id]);
        $this->assertStringContainsString('aa-err', $again, 'its step is queued already');
        $this->assertStringContainsString('already on its way', $again);
        $this->assertStringNotContainsString('Not started', $again, 'Continue starts no run');

        $msg = self::act(['action' => 'end', 'run' => $id]);

        $this->assertSame(Run::ENDED, self::stored($id)['state']);
        $this->assertStringContainsString('aa-ok', $msg);
        $this->assertStringContainsString('finished already', self::act(['action' => 'end', 'run' => $id]), 'ended already');
    }

    /** a start while a run stopped by an error: Continue or End is the way on */
    public function test_post_startWhileErrorExplainsContinueEnd(): void
    {
        self::definition();
        $id = self::start()->runId;
        self::storedSet($id, 'state', Run::ERROR);

        $msg = self::post('run');

        $this->assertMatchesRegularExpression('~Continue.*End~s', $msg);
        $this->assertCount(1, self::runIds());
    }

    public function test_post_failureOfServiceLoggedByCode(): void
    {
        self::definition();
        \ServiceSource::$failStreams = new \RuntimeException('secret <b>key</b>');

        $msg = self::post('run');

        $this->assertStringContainsString('SOURCE', $msg);
        $this->assertStringNotContainsString('secret', $msg);
    }

    // ------------------------------------------------------------ buttons

    public function test_buttons_disabledWithReasonWhileBusy(): void
    {
        self::definition();
        $state = StreamState::create(self::DEF);
        $state->record('s1', ['v' => '1']);
        $state->store();
        $free = self::buttons(self::page()->html(time()));
        foreach (self::STARTS as $action) {
            $this->assertFalse($free[$action]['disabled'], $action);
        }
        $this->assertArrayNotHasKey('resume', $free, 'no run, nothing to continue');
        $this->assertArrayNotHasKey('end', $free, 'no run, nothing to end');

        $id   = self::start()->runId;
        $busy = self::buttons($html = self::actions(self::page(), time()));
        self::assertReasonShown($busy, self::STARTS, $html);
        $this->assertStringContainsString('still running', $html);
        $this->assertArrayNotHasKey('resume', $busy, 'Continue and End stand with the run they act on, not among the starts');
        $open = self::runButtons();
        $this->assertTrue($open['resume']['disabled'], 'its first step is queued');
        $this->assertFalse($open['end']['disabled']);

        self::storedSet($id, 'state', Run::ERROR);
        $error = self::buttons($html = self::actions(self::page(), time()));
        self::assertReasonShown($error, self::STARTS, $html);
        $this->assertMatchesRegularExpression('~stopped by an error.*Continue.*End~s', $html);
        $open = self::runButtons();
        $this->assertFalse($open['resume']['disabled']);
        $this->assertSame($id, $open['resume']['run']);
        $this->assertMatchesRegularExpression('~<div class="aa-import-openrun">.*value="resume".*value="end".*?</div></div>~s', self::overview(self::page(), time()), 'the stopped run and its two buttons are one block');

        self::storedSet($id, 'state', Run::RUNNING);
        self::storedSet($id, 'next_at', (string) (time() + 600));
        $waiting = self::runButtons();
        $this->assertFalse($waiting['resume']['disabled']);
        $this->assertSame('Try now', $waiting['resume']['label']);

        self::storedSet($id, 'state', Run::ENDED);
        self::storedSet($id, 'lease', (string) (time() + 600));
        self::storedSet($id, 'lease_tok', 'working');
        $finishing = self::buttons($html = self::actions(self::page(), time()));
        self::assertReasonShown($finishing, self::STARTS, $html);
        $this->assertStringContainsString('still finishing', $html);
        $this->assertArrayNotHasKey('end', self::runButtons(), 'an ended run is not open');
    }

    /** the page does not call the source: the streams it knows are those of the stream state and of the last runs */
    public function test_buttons_streamsKnownFromStateAndRuns(): void
    {
        self::definition();
        $this->assertTrue(self::buttons(self::actions(self::page(), time()))['stream']['disabled'], 'no stream known yet');

        $state = StreamState::create(self::DEF);
        $state->record('s2', ['v' => '2026']);
        $state->store();
        self::storedSet(StreamState::idOf(self::DEF), 'streams', '{"s2":{"v":"2026"},"<x>":{"v":"1"}}');
        $id = self::importRun();
        self::storedSet($id, 'stream_keys', '["s1","s2","<y>"]');
        TableDb::$log = [];

        $html = self::actions(self::page(), time());

        $this->assertStringContainsString('<option value="s1">s1</option>', $html);
        $this->assertSame(1, substr_count($html, '<option value="s2">s2</option>'));
        foreach (['x', 'y'] as $bad) {
            $this->assertStringNotContainsString("<$bad>", $html);
            $this->assertStringNotContainsString("&lt;$bad&gt;", $html, 'a key the run would refuse is not offered');
        }
        $this->assertFalse(self::buttons($html)['stream']['disabled']);
        $this->assertSame([], TableDb::writes(), 'read only');
        $this->assertSame([[]], \ServiceSource::$created, 'only built once, to know an import that never ran is set up - not asked for its streams');
    }

    /** the stream table names a stream by its name from the stored catalog, the key small under it */
    public function test_streams_showNameThenKey(): void
    {
        self::definition();
        $state = StreamState::create(self::DEF);
        $state->record('s1', ['v' => '1']);
        $state->record('s2', ['v' => '2']);
        $state->store();
        self::catalogStreams([new Stream('s1', 'Počet <b>obyvatel</b>', [], 'e1')]);
        TableDb::$log = [];

        $html = self::page()->streamsHtml();

        $this->assertStringContainsString('<th scope="row" data-label="Stream">Počet &lt;b&gt;obyvatel&lt;/b&gt;<small class="aa-import-key">s1</small></th>', $html);
        $this->assertStringContainsString('<th scope="row" data-label="Stream">s2</th>', $html, 'no name known: the key alone');
        $this->assertSame([], TableDb::writes(), 'read only');
        $this->assertSame([], \ServiceSource::$created, 'the source is not asked');
    }

    /** one stream is chosen by its name; the key is what the form sends */
    public function test_oneStreamSelect_listsNames_sortedByName(): void
    {
        self::definition();
        $state = StreamState::create(self::DEF);
        foreach (['s1', 's2', 's3', 's4'] as $key) {
            $state->record($key, ['v' => '1']);
        }
        $state->store();
        self::catalogStreams([new Stream('s1', 'Wages', [], 'e1'), new Stream('s2', 'Čistota', [], 'e2'), new Stream('s3', 'Ceny', [], 'e3')]);

        preg_match_all('~<option value="([^"]*)">([^<]*)</option>~', self::actions(self::page(), time()), $options, PREG_SET_ORDER);

        $this->assertSame([['s3', 'Ceny (s3)'], ['s2', 'Čistota (s2)'], ['s4', 's4'], ['s1', 'Wages (s1)']], array_map(static fn(array $m): array => [$m[1], $m[2]], $options));
    }

    /** a run of one stream says which by its name */
    public function test_runKind_namesTheStream(): void
    {
        self::definition();
        self::catalogStreams([new Stream('s2', 'Počet obyvatel', [], 'e2')]);
        self::act(['action' => 'stream', 'stream_key' => 's2', 'dry' => '0']);

        $this->assertStringContainsString('>Import<small>one stream: Počet obyvatel (s2), by hand</small></td>', self::page()->runsHtml(time()));
    }

    // keys that end in a number, by their number
    public function test_oneStreamSelect_numbersInOrder(): void
    {
        self::definition();
        $state = StreamState::create(self::DEF);
        foreach (['s10', 's2', 's1'] as $key) {
            $state->record($key, ['v' => '1']);
        }
        $state->store();

        preg_match_all('~<option value="([^"]*)">~', self::actions(self::page(), time()), $options);

        $this->assertSame(['s1', 's2', 's10'], $options[1]);
    }

    // the refresh while a run goes on reads the names of the streams, not the catalog's entries (up to 5 MB)
    public function test_liveSections_doNotReadTheCatalogEntries(): void
    {
        self::definition();
        self::knownStream();
        self::catalogStreams([new Stream('s1', 'Wages', [], 'e1')]);
        TableDb::$log = [];

        $html = self::page()->html(time());

        $this->assertStringContainsString('Wages (s1)', $html);
        $catalogReads = array_filter(TableDb::$log, static fn(string $sql): bool => str_contains($sql, Catalog::idOf(self::DEF)));
        $this->assertNotEmpty($catalogReads);
        foreach ($catalogReads as $sql) {
            $this->assertStringNotContainsString("'entries'", $sql);
            $this->assertStringContainsString("'streams'", $sql, 'only the properties it needs');
        }
    }

    // Enter in the number field sends the form with its first button: that must store nothing
    public function test_oneStreamForm_firstButtonIsTheDryRun(): void
    {
        self::definition();
        self::knownStream();

        $doc = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="UTF-8"><body>' . self::actions(self::page(), time()) . '</body>');
        $first = null;
        foreach ($doc->getElementsByTagName('form') as $form) {
            if ($form->getElementsByTagName('select')->length > 0) {
                $first = $form->getElementsByTagName('button')->item(0);
            }
        }

        $this->assertNotNull($first);
        $this->assertSame(['dry', '1'], [$first->getAttribute('name'), $first->getAttribute('value')]);
    }

    /** a small live batch of one stream: the form of one stream says at most how many items */
    public function test_oneStreamForm_hasLimit(): void
    {
        self::definition();
        $state = StreamState::create(self::DEF);
        $state->record('s1', ['v' => '1']);
        $state->store();

        $doc = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="UTF-8"><body>' . self::actions(self::page(), time()) . '</body>');
        $limits = [];
        foreach ($doc->getElementsByTagName('form') as $form) {
            foreach ($form->getElementsByTagName('input') as $input) {
                if ($input->getAttribute('name') === 'limit') {
                    $limits[] = [$form->getElementsByTagName('select')->item(0)?->getAttribute('name'), $input->getAttribute('type'), $input->getAttribute('min'), $input->getAttribute('value'), trim((string) $input->parentNode?->textContent)];
                }
            }
        }

        $this->assertSame([['stream_key', 'number', '1', '', 'At most (items)']], $limits, 'only in the form of one stream, empty = all items');
    }

    /** @return iterable<string, array{array<string, string>, string, string}> post, dry, limit of the run */
    public static function streamLimits(): iterable
    {
        yield 'run, limit'      => [['dry' => '0', 'limit' => '3'], '', '3'];
        yield 'run, no limit'   => [['dry' => '0', 'limit' => ''], '', ''];
        yield 'run, spaces'     => [['dry' => '0', 'limit' => ' 12 '], '', '12'];
        yield 'dry, limit'      => [['dry' => '1', 'limit' => '7'], '1', '7'];
        yield 'dry, no limit'   => [['dry' => '1', 'limit' => ''], '1', '500'];
        yield 'dry, no field'   => [['dry' => '1'], '1', '500'];
    }

    /** @param array<string, string> $post */
    #[DataProvider('streamLimits')]
    public function test_oneStreamPost_passesLimit(array $post, string $dry, string $limit): void
    {
        self::definition();

        self::act(['action' => 'stream', 'stream_key' => 's2'] + $post);

        $run = self::stored((string) Run::unfinished(self::DEF)[0]->getId());
        $this->assertSame([$dry, $limit, ['s2']], [$run['dry'], $run['limit'], json_decode($run['stream_keys'], true)]);
    }

    /** @return iterable<string, array{mixed}> */
    public static function badLimits(): iterable
    {
        yield 'zero'     => ['0'];
        yield 'negative' => ['-2'];
        yield 'text'     => ['abc'];
        yield 'fraction' => ['2.5'];
        yield 'too big'  => ['99999999999999999999'];
        yield 'array'    => [['3']];
    }

    #[DataProvider('badLimits')]
    public function test_oneStreamPost_badLimit_isRefused(mixed $limit): void
    {
        self::definition();

        $msg = self::act(['action' => 'stream', 'stream_key' => 's2', 'dry' => '1', 'limit' => $limit]);

        $this->assertStringContainsString('aa-err', $msg);
        $this->assertStringContainsString('At most (items)', $msg);
        $this->assertStringContainsString('500 in a dry run', $msg, 'empty is not all items in a dry run');
        $this->assertSame([], Run::unfinished(self::DEF));
    }

    public function test_buttons_formsCarryTheTokenOfTheImport(): void
    {
        self::definition();

        $html = self::actions(self::page(), time());

        preg_match_all('~<form method="post"~', $html, $forms);
        preg_match_all('~name="token" value="' . self::token() . '"~', $html, $tokens);
        $this->assertNotEmpty($forms[0]);
        $this->assertCount(count($forms[0]), $tokens[0]);
    }

    // ------------------------------------------------------------ runs

    public function test_runs_listEscapesErrorsAndSamples(): void
    {
        self::definition();
        $id = self::start()->runId;
        self::storedSet($id, 'dry', '1');
        self::storedSet($id, 'state', Run::DONE);
        self::storedSet($id, 'errors', json_encode([['stream' => 's1', 'job' => '<script>x()</script>', 'code' => 'VALIDATE', 'msg' => 'Item 1: <img src=x onerror=alert(1)> {user:password} _#AA_ID___']], JSON_THROW_ON_ERROR));
        self::storedSet($id, 'samples', json_encode([['headline........' => ['<b>bold</b>', '{now}']], ['<i>field</i>' => 'scalar <u>x</u>']], JSON_THROW_ON_ERROR));
        self::storedSet($id, 'error_path', '<svg onload=alert(1)>');

        $html = self::page()->runsHtml(time());

        foreach (['<script>', '<img', '<b>bold', '<i>field', '<u>x', '<svg onload'] as $markup) {
            $this->assertStringNotContainsString($markup, $html);
        }
        $this->assertStringContainsString('&lt;script&gt;x()&lt;/script&gt;', $html);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt; {user:password} _#AA_ID___', $html, 'never expanded');
        $this->assertStringContainsString('VALIDATE', $html);
        $this->assertStringContainsString('&lt;b&gt;bold&lt;/b&gt;', $html);
        $this->assertStringContainsString('{now}', $html);
        $this->assertStringContainsString('&lt;i&gt;field&lt;/i&gt;', $html);
        $this->assertStringContainsString('dry run', $html);
    }

    public function test_runs_listEscapesEmptyKeySamples(): void
    {
        self::definition();
        $id = self::start()->runId;
        self::storedSet($id, 'state', Run::DONE);
        self::storedSet($id, 'empty_keys', json_encode(['count' => 7, 'samples' => [
            ['stream' => 's1', 'job' => '<i>job</i>', 'values' => ['<b>geo</b>' => '<script>alert(1)</script> {user:password}']],
        ]], JSON_THROW_ON_ERROR));

        $html = self::page()->runsHtml(time());

        foreach (['<script>', '<b>geo', '<i>job'] as $markup) {
            $this->assertStringNotContainsString($markup, $html);
        }
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; {user:password}', $html, 'never expanded');
        $this->assertStringContainsString('&lt;b&gt;geo&lt;/b&gt;', $html);
        $this->assertStringContainsString('id="aa-import-nokey-' . $id . '"', $html);
        $this->assertStringContainsString('(7)', $html, 'all of them counted, not only the samples');
    }

    /** without the history of items the log has no rows of its stores: the page says why there is no list */
    public function test_runItems_sliceWithoutHistory_saysWhyTheListIsEmpty(): void
    {
        self::definition();
        $id = self::importRun();
        self::storedSet($id, 'counts', '{"read":3,"new":2,"updated":1}');
        $before = count(TableDb::$log);

        $html = self::page()->runsHtml(time(), $id);

        $this->assertStringContainsString('id="aa-import-items-' . $id . '" open><summary>Items of the run (3)</summary>', $html);
        $this->assertStringContainsString('The slice keeps no history of its items', $html);
        $this->assertSame([], array_filter(array_slice(TableDb::$log, $before), static fn(string $sql): bool => str_contains($sql, '`log`')), 'the log is not asked');
    }

    /** the items of a run are read only when the page asks for them: each view and each look of the
     *  script of the page shows a link that asks */
    public function test_runs_itemsOnlyWhenAsked(): void
    {
        self::definition();
        $id = self::importRun();
        self::storedSet($id, 'counts', '{"read":1,"new":1}');
        \AA_Slice::getModule(self::SLICE)->historylog = '';
        self::logStored($id, 'ab000000000000000000000000000001', 'ITEM_NEW');
        $before = count(TableDb::$log);

        $html = self::page()->runsHtml(time()) . self::page()->html(time());

        $this->assertSame([], array_filter(array_slice(TableDb::$log, $before), static fn(string $sql): bool => str_contains($sql, '`log`')), 'the log is not asked');
        $this->assertStringContainsString('items=' . $id, $html);
        $this->assertMatchesRegularExpression('~#aa-import-items-' . $id . '"\s*>Items of the run \(1\)</a>~', $html);
        $this->assertStringNotContainsString('<details id="aa-import-items-', $html);
    }

    /** a run that stored items the log names none of - it ran before the runs marked them - has no list */
    public function test_runItems_noMarkedRow_saysTheListIsNotAvailable(): void
    {
        self::definition();
        $id = self::importRun();
        self::storedSet($id, 'counts', '{"read":2,"new":2}');
        \AA_Slice::getModule(self::SLICE)->historylog = '';

        $html = self::page()->runsHtml(time(), $id);

        $this->assertStringContainsString('The log names no item of this run', $html);
        $this->assertStringNotContainsString('deleted, moved to another slice', $html);
    }

    /** an item the log names is listed only when the user may read it in the slice of the import now:
     *  its _#HEADLINE as the text of the link - data, never expanded */
    public function test_runItems_itemTheUserMayNotRead_isNotListed(): void
    {
        self::definition();
        $id = self::importRun();
        self::storedSet($id, 'counts', '{"read":3,"new":2,"updated":1}');
        \AA_Slice::getModule(self::SLICE)->historylog = '';
        [$mine, $hidden, $moved] = ['ab000000000000000000000000000001', 'ab000000000000000000000000000002', 'ab000000000000000000000000000003'];
        foreach ([[$mine, 'ITEM_NEW'], [$hidden, 'ITEM_NEW'], [$moved, 'ITEM_UPD']] as [$item, $type]) {
            self::logStored($id, $item, $type);
        }
        \AA_Items::singleton()->_store(self::item($mine, self::SLICE, '<b>Mine</b> {user:password}'));
        \AA_Items::singleton()->_store(self::item($moved, self::OTHER, 'Moved away'));
        // the reading password of the slice hides it: GetItemContent() gives nothing
        TableDb::$answer = static fn(string $sql): ?array => str_contains($sql, '`item`') ? [] : null;

        $html = self::page()->runsHtml(time(), $id);

        $this->assertStringContainsString('>&lt;b&gt;Mine&lt;/b&gt; {user:password}</a>', $html, 'the text of the alias, not of headline........');
        $this->assertStringContainsString(safe(\AA\Util\Adminlink::itemUrl($mine, self::SLICE)), $html);
        $this->assertStringNotContainsString('<b>Mine', $html);
        $this->assertStringNotContainsString('Not the title', $html);
        $this->assertStringNotContainsString($hidden, $html);
        $this->assertStringNotContainsString('Moved away', $html);
        $this->assertStringNotContainsString($moved, $html);
    }

    private function runStarted(string $id): string
    {
        return (string) (self::stored($id)['started'] ?? '');
    }

    /** the log row ItemContent::storeItem() writes for an item run $id stored */
    private static function logStored(string $id, string $item, string $type): void
    {
        TableDb::$tables['log'][] = [
            'id' => count(TableDb::$tables['log'] ?? []) + 1, 'time' => (int) (self::stored($id)['started'] ?? 0) + 1, 'user' => self::USER, 'type' => $type,
            'selector' => (new \AA_Logentry_Qa(['ident' => $item, 'module' => self::SLICE, 'ip' => '127.0.0.1', 'uri' => 'http/x']))->serializeToString(true),
            'params' => (new \AA_Logentry_Iu(['mode' => 'update/insert', 'flags' => '', 'context' => 'import:' . $id]))->serializeToString(),
        ];
    }

    /** an item of $slice whose _#HEADLINE is $headline - the alias of another field than headline........, as AA_Items caches it */
    private static function item(string $id, string $slice, string $headline): \AA_Item
    {
        return new \AA_Item([
            'short_id........' => [['value' => hexdec(substr($id, -4))]],
            'unpacked_id.....' => [['value' => $id]],
            'u_slice_id......' => [['value' => $slice]],
            'headline........' => [['value' => 'Not the title']],
            'abstract........' => [['value' => $headline, 'flag' => 0]],
        ], ['_#HEADLINE' => ['fce' => 'f_h', 'param' => 'abstract........', 'hlp' => '']]);
    }

    public function test_runs_emptyKeysWithoutSamples_onlyTheCount(): void
    {
        self::definition();
        $id = self::start()->runId;
        self::storedSet($id, 'state', Run::DONE);
        self::storedSet($id, 'empty_keys', json_encode(['count' => 3, 'samples' => []], JSON_THROW_ON_ERROR));

        $html = self::page()->runsHtml(time());

        $this->assertStringContainsString('<p>Skipped - the key came out empty (3)</p>', $html);
        $this->assertStringNotContainsString('aa-import-nokey-', $html, 'no empty table');
    }

    public function test_runs_filterKeptNone_aRemarkWithTheCount(): void
    {
        self::definition();
        $id = self::start()->runId;
        self::storedSet($id, 'state', Run::DONE);
        self::storedSet($id, 'counts', '{"read":9,"filtered":9,"same":3}');
        self::storedSet($id, 'warnings', json_encode([Run::FILTER_KEPT_NONE => 2], JSON_THROW_ON_ERROR));

        $html = self::page()->runsHtml(time());

        $this->assertStringContainsString('The filter kept no item of 2 jobs.', $html);
        $this->assertMatchesRegularExpression('~<td data-label="Filtered out">9</td>~', $html, 'a column of its own, apart from Skipped');
        $this->assertMatchesRegularExpression('~<td data-label="Updated" class="aa-import-zero">0</td><td data-label="Unchanged">3</td>~', $html, 'items found as stored, apart from Updated');
        $this->assertStringNotContainsString('aa-import-some', $html, 'no item error');
    }

    public function test_runs_remarksEscapedWithTheirCount(): void
    {
        self::definition();
        $id = self::start()->runId;
        self::storedSet($id, 'state', Run::DONE);
        self::storedSet($id, 'warnings', json_encode([Run::REMARK => ['DUPLICATE_ICO' => 41, 'INCOMPLETE_YEAR' => 1]], JSON_THROW_ON_ERROR));
        self::storedSet($id, 'remarks', json_encode(['list' => [
            ['code' => 'DUPLICATE_ICO', 'text' => '<script>alert(1)</script> {user:password} _#AA_ID___'],
            ['code' => '<b>BAD</b>', 'text' => 'a code of no allowed shape is dropped'],
        ]], JSON_THROW_ON_ERROR));

        $html = self::page()->runsHtml(time());

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; {user:password} _#AA_ID___', $html, 'never expanded');
        $this->assertStringNotContainsString('a code of no allowed shape', $html);
        $this->assertStringContainsString('id="aa-import-remarks-' . $id . '"', $html);
        $this->assertStringContainsString('Remarks of the source (42)', $html, 'all of them counted, not only those listed');
        $this->assertStringNotContainsString('aa-import-some', $html, 'no item error');
    }

    /** the note of the CSV source on the encoding is its code and the encoding: the page words it - for the
     *  language of the user; another text under the code (an older run, a source of an install) is shown as it is */
    public function test_runs_encodingRemark_wordedByThePage(): void
    {
        self::definition();
        $id = self::start()->runId;
        self::storedSet($id, 'state', Run::DONE);
        self::storedSet($id, 'remarks', json_encode(['list' => [
            ['code' => 'ENCODING', 'text' => 'windows-1250'],
            ['code' => 'ENCODING', 'text' => 'The file is not in UTF-8; it was read as iso-8859-2'],
            ['code' => 'ENCODING', 'text' => 'koi8-r'],
        ]], JSON_THROW_ON_ERROR));

        $html = self::page()->runsHtml(time());

        $this->assertStringContainsString('<td>The file is not in UTF-8; it was read as windows-1250.</td>', $html);
        $this->assertStringContainsString('<td>The file is not in UTF-8; it was read as iso-8859-2</td>', $html);
        $this->assertStringContainsString('<td>koi8-r</td>', $html);
    }

    /** a stream skipped as the source went round: said on its own, the stream named in the remarks, escaped */
    public function test_runs_sourceCycle_saidWithTheStreamNamed(): void
    {
        self::definition();
        $id = self::start()->runId;
        self::storedSet($id, 'state', Run::DONE);
        self::storedSet($id, 'warnings', json_encode([Run::SOURCE_CYCLE => 2, Run::REMARK => [Run::SOURCE_CYCLE => 1]], JSON_THROW_ON_ERROR));
        self::storedSet($id, 'remarks', json_encode(['list' => [
            ['code' => Run::SOURCE_CYCLE, 'text' => 'Stream <b>Pop</b> {user:password} (s1): the source handed out the same job twice in a row; the rest of the stream was skipped'],
        ]], JSON_THROW_ON_ERROR));

        $html = self::page()->runsHtml(time());

        $this->assertStringContainsString('The source went round in 2 streams; the rest of each was skipped.', $html);
        $this->assertStringContainsString('Stream &lt;b&gt;Pop&lt;/b&gt; {user:password} (s1): the source handed out', $html, 'escaped, never expanded');
        $this->assertStringNotContainsString('<b>Pop</b>', $html);
    }

    public function test_runs_remarksWithoutList_onlyTheCount(): void
    {
        self::definition();
        $id = self::start()->runId;
        self::storedSet($id, 'state', Run::DONE);
        self::storedSet($id, 'warnings', json_encode([Run::REMARK => ['DUPLICATE_ICO' => 3]], JSON_THROW_ON_ERROR));

        $html = self::page()->runsHtml(time());

        $this->assertStringContainsString('<p>Remarks of the source (3)</p>', $html);
        $this->assertStringNotContainsString('aa-import-remarks-', $html, 'no empty table');
    }

    public function test_runs_remarksAtTheCap_saySoMany(): void
    {
        self::definition();
        $id = self::start()->runId;
        self::storedSet($id, 'state', Run::DONE);
        self::storedSet($id, 'warnings', json_encode([Run::REMARK => ['DUPLICATE_ICO' => 600, 'INCOMPLETE_YEAR' => 400]], JSON_THROW_ON_ERROR));

        $html = self::page()->runsHtml(time());

        $this->assertStringContainsString('Remarks of the source (1000+)', $html);
    }

    public function test_runs_lastTwenty(): void
    {
        self::definition();
        for ($i = 0; $i < 22; $i++) {
            $id = self::importRun();
            self::storedSet($id, 'started', (string) (self::NOW + $i));
        }

        $html = self::page()->runsHtml(time());

        $this->assertSame(20, substr_count($html, '<tr class="aa-import-run"'));
        $this->assertStringContainsString(date('Y-m-d H:i:s', self::NOW + 21), $html, 'the newest');
        $this->assertStringNotContainsString(date('Y-m-d H:i:s', self::NOW + 1), $html, 'the two oldest are left out');
    }

    public function test_runs_none(): void
    {
        self::definition();

        $this->assertStringContainsString('No run yet', self::page()->runsHtml(time()));
    }

    // ------------------------------------------------------------ baseline: the state of the source recorded

    public function test_baseline_postAndPermOnly(): void
    {
        self::definition();
        $page = self::page();
        TableDb::$log = [];

        $this->assertNull($page->handle(['action' => 'baseline', 'token' => self::token()], [], ['REQUEST_METHOD' => 'GET']), 'a GET');
        $this->assertStringContainsString('expired', self::shown($page, $page->handle(['action' => 'baseline'], [], self::POST)), 'no token');
        self::perms(PS_EDIT_ALL_ITEMS, PS_FEEDING);
        $this->assertStringContainsString('aa-err', self::shown($page, $page->handle(['action' => 'baseline', 'token' => self::token()], [], self::POST)), 'no right to the imports of the slice');
        $this->assertSame([], TableDb::writes());

        self::perms(PS_FEEDING . PS_EDIT_ALL_ITEMS, PS_EDIT_ALL_ITEMS);
        \ServiceSource::$credentials = [['vendor' => 'csu', 'context' => '']];
        $html   = self::actions(self::page(), time());
        $button = self::buttons($html)['baseline'];
        $this->assertTrue($button['disabled'], 'a source with keys, not a superadmin');
        $this->assertStringContainsString('superadmin', $button['title']);
        $this->assertStringContainsString($button['title'], html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5));
        $this->assertStringContainsString('superadmin', self::act(['action' => 'baseline']), 'a POST all the same');
        $this->assertSame([], self::runIds());

        $GLOBALS['r_superuser'] = [AA_ID => true];
        $this->assertFalse(self::buttons(self::actions(self::page(), time()))['baseline']['disabled']);
        $this->assertStringContainsString('queued', self::act(['action' => 'baseline']));
        $runs = Run::unfinished(self::DEF);
        $this->assertSame(['baseline', 'manual'], [$runs[0]->mode(), (string) $runs[0]->getProperty('trigger')]);

        // a run in the way is the reason, said once above the forms
        $GLOBALS['r_superuser'] = [AA_ID => false];
        $busy = self::buttons(self::actions(self::page(), time()))['baseline'];
        $this->assertTrue($busy['disabled']);
        $this->assertStringContainsString('still running', $busy['title']);
    }

    /** the page asks before a baseline: it cannot be taken back */
    public function test_baseline_formAsksFirst(): void
    {
        self::definition();
        $doc = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="UTF-8"><body>' . self::actions(self::page(), time()) . '</body>');

        $asks = (new \DOMXPath($doc))->query('//form[.//input[@name="action"][@value="baseline"]]/@data-aa-confirm');
        $this->assertSame(1, $asks?->length);
        $this->assertStringContainsString('will not be imported', (string) $asks->item(0)?->nodeValue);
    }

    public function test_baseline_sourceWithoutProbeDisabled(): void
    {
        $dir = __DIR__ . '/fixtures/definition';
        Registry::setCustomRootForTests(dirname($dir), $dir);
        self::definition(['source' => 'custom:definitionplain']);

        $html   = self::actions(self::page(), time());
        $button = self::buttons($html)['baseline'];

        $this->assertTrue($button['disabled']);
        $this->assertStringContainsString('cannot tell whether its data changed', $button['title']);
        $this->assertStringContainsString($button['title'], html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5));
        $this->assertFalse(self::buttons($html)['run']['disabled'], 'only the baseline');
        $this->assertStringContainsString('cannot tell whether its data changed', self::act(['action' => 'baseline']));
        $this->assertSame([], self::runIds());
    }

    public function test_baseline_runShownWithItsCounts(): void
    {
        self::definition();
        $id = self::importRun();
        self::storedSet($id, 'mode', 'baseline');
        self::storedSet($id, 'counts', '{"streams":3,"unversioned":1}');

        $text = html_entity_decode(strip_tags(self::page()->runsHtml(time())), ENT_QUOTES | ENT_HTML5);

        $this->assertStringContainsString('Recording the state of the source', $text);
        $this->assertStringContainsString('Recorded the state of 3 streams - nothing imported. 1 without a version', $text);
        $this->assertStringNotContainsString('read 0', $text);
    }

    /** a stream a baseline recorded is told apart from one imported - until an import comes after it */
    public function test_baseline_streamsTableSaysBaseline(): void
    {
        self::definition();
        $state = StreamState::create(self::DEF);
        $state->record('s1', ['v' => '1', 'imported' => 1000, 'baseline' => 2000000000]);
        $state->record('s2', ['v' => '2', 'imported' => 2000000000, 'baseline' => 1000]);
        $state->record('s3', ['baseline' => 2000000000]);
        $state->store();

        $rows = [];
        $doc  = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="UTF-8"><body>' . self::page()->streamsHtml() . '</body>');
        foreach ($doc->getElementsByTagName('tr') as $tr) {
            $cells = array_map(static fn(\DOMNode $td): string => trim($td->textContent), iterator_to_array($tr->getElementsByTagName('td')));
            $head  = $tr->getElementsByTagName('th')->item(0);
            if ($cells && $head) {
                $rows[trim($head->textContent)] = trim($tr->getElementsByTagName('span')->item(0)->textContent) . ' ' . $cells[2];
            }
        }

        $at = date('Y-m-d H:i', 2000000000);
        $this->assertSame(['s1' => "Baseline only $at", 's2' => "Imported $at", 's3' => "Baseline only $at"], $rows);
    }

    /** a stream without a version says why, not a bare "--" */
    public function test_streams_missingVersionExplained(): void
    {
        self::definition();
        $state = StreamState::create(self::DEF);
        $state->record('s1', ['probed' => 2000000000]);
        $state->record('s2', ['imported' => 2000000000]);
        $state->record('s3', ['v' => '7', 'imported' => 2000000000]);
        $state->record('s4', ['baseline' => 2000000000]);
        $state->store();

        $html = self::page()->streamsHtml();

        $this->assertSame(2, substr_count($html, '<small>None yet - an import records it</small>'), 'neither a check nor a baseline of a stream versioned by a field records one');
        $this->assertSame(1, substr_count($html, '<small>None - the source gives no version</small>'));
        $this->assertStringContainsString('<code class="aa-import-version">7</code>', $html);
    }

    /** a probe in the same second as the import came with it, not after it */
    public function test_streams_probeOfTheImportIsNotAskedAgain(): void
    {
        self::definition();
        $state = StreamState::create(self::DEF);
        $state->record('s1', ['v' => '1', 'imported' => 2000000000, 'probed' => 2000000000]);
        $state->record('s2', ['v' => '1', 'imported' => 2000000000, 'probed' => 2000000001]);
        $state->store();

        $html = self::page()->streamsHtml();

        $this->assertSame(1, substr_count($html, 'The source has not been asked since.'));
        $this->assertSame(1, substr_count($html, 'The source was asked again after the import.'));
    }

    // ------------------------------------------------------------ redirect after an action

    /** the page is one of three tabs; an answer returns to the tab its form stood on */
    public function test_tabs_eachAPageOfItsOwn_postReturnsToItsTab(): void
    {
        self::definition();
        $page = self::page();

        $this->assertSame('status', $page->tabOf(null));
        $this->assertSame('status', $page->tabOf('nonsense'));
        $this->assertSame('status', $page->tabOf(['mapping']));
        $source = $page->pageHtml(time(), ['tab' => 'source']);
        $this->assertSame(1, substr_count($source, 'aria-current="page"'));
        $this->assertStringContainsString('id="aa-import-head"', $source, 'what the import is and the verdict stand above every tab');
        $this->assertStringNotContainsString('id="aa-import-runs"', $source);
        $this->assertStringNotContainsString('id="aa-import-mapping"', $source);
        $mapping = $page->pageHtml(time(), ['tab' => 'mapping']);
        $this->assertStringContainsString('id="aa-import-mapping"', $mapping);
        $this->assertStringNotContainsString('id="aa-import-settings"', $mapping);
        $this->assertStringNotContainsString('id="aa-import-mapping"', $page->html(time()), 'the script refreshes the head and the first tab only');
        $this->assertStringContainsString('id="aa-import-runs"', $page->html(time()));
        $this->assertStringContainsString('id="aa-import-head"', $page->html(time(), 'mapping'));
        $this->assertStringNotContainsString('id="aa-import-runs"', $page->html(time(), 'mapping'), 'a page of another tab gets only the head it shows');

        $outcome = $page->handle(['action' => 'check', 'token' => self::token()], [], self::POST, ['tab' => 'mapping']);
        $this->assertStringContainsString('tab=mapping', $page->afterPost((array) $outcome));
        $page    = self::page();
        $outcome = $page->handle(['action' => 'check', 'token' => self::token()], [], self::POST, ['tab' => '<b>']);
        $this->assertStringNotContainsString('tab=', $page->afterPost((array) $outcome), 'an unknown tab is none: the page opens as without one');
        $this->assertMatchesRegularExpression('~<form method="post" action="[^"]*tab=status" class="aa-import-actions aa-import-start">~', $page->startHtml(time()), 'the forms of the first tab name it');
    }

    /** a run that waits for a decision is one click away from every tab */
    public function test_head_stoppedRun_linksToItsDecision(): void
    {
        self::definition();
        $this->assertStringNotContainsString('Decide about the run', self::page()->headHtml(time()));
        $id = self::start()->runId;
        self::storedSet($id, 'state', Run::ERROR);

        $head = self::page()->headHtml(time());

        $this->assertMatchesRegularExpression('~<a href="[^"]*#aa-import-open"[^>]*>Decide about the run</a>~', $head);
        $this->assertStringContainsString('<details id="aa-import-open"', self::overview(self::page(), time()));
        Service::end($id, AuthGetUid());
        $this->assertStringContainsString('<div id="aa-import-open" data-aa-live hidden></div>', self::overview(self::page(), time()), 'the place stays for the script to fill');
    }

    /** the history unfolds the newest runs; the older ones wait one click away in a table of the same columns */
    public function test_runs_olderOnesFolded(): void
    {
        self::definition();
        for ($i = 0; $i < 7; $i++) {
            $check = self::startMode('check');
            self::storedSet($check, 'state', Run::DONE);
            self::storedSet($check, 'started', (string) (self::NOW - 1000 + $i));
            TableDb::$tables['toexecute'] = [];
        }

        $html = self::page()->runsHtml(self::NOW);

        $this->assertStringContainsString('<summary>Older runs (2)</summary>', $html);
        [$newest, $older] = explode('<details id="aa-import-older"', $html);
        $this->assertSame(5, substr_count($newest, '<tr class="aa-import-run"'));
        $this->assertSame(2, substr_count($older, '<tr class="aa-import-run"'));
        $this->assertStringContainsString('<thead class="aa-import-conthead">', $older, 'its heads are read, not shown twice');
    }

    /** the page reads the newest runs only: what is older is not said to be missing, and the count is of all */
    public function test_runs_moreThanThePageReads(): void
    {
        self::definition();
        $import = self::start()->runId;
        self::storedSet($import, 'state', Run::DONE);
        self::storedSet($import, 'started', (string) (self::NOW - 5000));
        TableDb::$tables['toexecute'] = [];
        $this->assertStringContainsString('<strong>Last time</strong> not yet', self::page()->startHtml(self::NOW), 'no dry run among all the runs');
        for ($i = 0; $i < DetailPage::RUNS_SHOWN; $i++) {
            $check = self::startMode('check');
            self::storedSet($check, 'state', Run::DONE);
            self::storedSet($check, 'started', (string) (self::NOW - 1000 + $i));
            TableDb::$tables['toexecute'] = [];
        }

        $page = self::page();

        $this->assertStringContainsString('<strong>Last time</strong> not among the last 20 runs', $page->startHtml(self::NOW));
        $this->assertStringNotContainsString('not yet', $page->startHtml(self::NOW));
        $this->assertStringContainsString('<span class="aa-import-count">21</span>', $page->runsHtml(self::NOW));
        $this->assertSame(DetailPage::RUNS_SHOWN, substr_count($page->runsHtml(self::NOW), '<tr class="aa-import-run"'));
    }

    /** missing columns: both ways out are said also while Continue has to wait */
    public function test_openRun_missingColumns_waysOutSaidWhileContinueWaits(): void
    {
        self::definition();
        $id = self::start()->runId;
        self::storedSet($id, 'state', Run::ERROR);
        self::storedSet($id, 'error_code', 'COLUMNS');

        $html = self::page()->openRunHtml(time());
        $this->assertStringContainsString('<strong>Was the file wrong?</strong>', $html);
        $this->assertMatchesRegularExpression('~Are the columns named wrongly here\?</strong> End the run, correct them on the tab <a href="[^"]*tab=mapping" >Mapping to fields</a> and run the import again~', $html);
        $this->assertStringNotContainsString('What to do:', $html, 'said once, by the buttons');

        self::storedSet($id, 'lease', (string) (time() - Run::DEAD_GRACE + 60));
        self::storedSet($id, 'lease_tok', 'dead-step');
        $html = self::page()->openRunHtml(time());
        $this->assertStringContainsString('Its last step may still be working. <strong>Was the file wrong?</strong>', $html);
        $this->assertStringContainsString('Are the columns named wrongly here?', $html);
    }

    /** an uploaded file has no address to fix it at: a corrected file is uploaded, which replaces the run */
    public function test_openRun_uploadMissingColumns_asksForAnotherFile(): void
    {
        self::definition();
        $id = self::start()->runId;
        self::storedSet($id, 'trigger', Run::UPLOAD);
        self::storedSet($id, 'state', Run::ERROR);
        self::storedSet($id, 'error_code', 'COLUMNS');

        $html = self::page()->openRunHtml(time());
        $this->assertStringContainsString('<strong>Was the file wrong?</strong> Upload a file with these columns', $html);
        $this->assertStringNotContainsString('address of the source', $html);
        $this->assertMatchesRegularExpression('~Are the columns named wrongly here\?</strong> End the run, correct them on the tab <a [^>]*>Mapping to fields</a> and upload the file again~', $html);
    }

    /** a POST is answered by the GET page, which shows the outcome once - a reload repeats nothing */
    public function test_post_redirectsToGetPageShowingOutcomeOnce(): void
    {
        self::definition();
        self::definition([], self::SIBLING);
        $page = self::page();

        $outcome = $page->handle(['action' => 'dry', 'token' => self::token()], [], self::POST);
        $url     = $page->afterPost((array) $outcome);

        $this->assertSame(['queued', ''], $outcome);
        $this->assertStringContainsString('admin/se_dataimport.php?', $url);
        $this->assertStringContainsString('change_id=' . self::SLICE, $url);
        $this->assertStringContainsString('id=' . self::DEF, $url);
        $this->assertStringNotContainsString('action', $url);
        $this->assertSame('', (DetailPage::forRequest(self::SLICE, self::SIBLING, AuthGetUid()) ?? throw new \LogicException())->outcomeOnceHtml(), 'not on the page of another import');
        $this->assertStringContainsString('queued', self::page()->outcomeOnceHtml());
        $this->assertSame('', self::page()->outcomeOnceHtml(), 'once');
        $this->assertCount(1, self::runIds());
    }

    /** a check of the source does not wait for the queue: its step runs in the request that asked for
     *  it, and the page after the redirect says how it went */
    public function test_post_check_isAnsweredAtOnce(): void
    {
        \ServiceSource::$streamKeys = ['s1'];
        self::definition();
        $page = self::page();

        $outcome = $page->handle(['action' => 'check', 'token' => self::token()], [], self::POST);
        $url     = $page->afterPost((array) $outcome);
        $page->stepStarted();

        [$runId] = self::runIds();
        $this->assertSame(['checked', $runId], $outcome);
        $this->assertStringNotContainsString($runId, $url);
        $this->assertSame(Run::DONE, Run::get($runId)?->state());
        $shown = self::page()->outcomeOnceHtml();
        $this->assertStringContainsString('The source was checked: it works.', $shown);
        $this->assertStringNotContainsString('queued', $shown);
        $this->assertFalse(Service::hurryQueue(), 'answered in the page - nothing waits for the queue');
        $this->assertSame('', self::page()->outcomeOnceHtml(), 'once');
    }

    /** the run of another import is never read as the check this one started */
    public function test_post_check_runOfAnotherImport_showsNothing(): void
    {
        self::definition();
        self::definition([], self::SIBLING);
        $other = self::start(self::SIBLING)->runId;
        $page  = self::page();

        $page->afterPost(['checked', $other]);

        $this->assertSame('', self::page()->outcomeOnceHtml());
    }

    /** a check that failed says so and why, with the code */
    public function test_post_check_failed_saysWhy(): void
    {
        self::definition();
        $page = self::page();
        $page->handle(['action' => 'check', 'token' => self::token()], [], self::POST);
        [$runId] = self::runIds();
        self::storedSet($runId, 'state', Run::ERROR);
        self::storedSet($runId, 'error_code', 'TRANSPORT');

        $page->afterPost(['checked', $runId]);
        $shown = self::page()->outcomeOnceHtml();

        $this->assertStringContainsString('The source was checked: it does not work.', $shown);
        $this->assertStringContainsString(DetailPage::failureText('TRANSPORT', ''), self::text($shown));

        // ended before it found out - by new settings saved in another tab: not "goes on in the background"
        self::storedSet($runId, 'state', Run::ENDED);
        self::storedSet($runId, 'error_code', '');
        $page->afterPost(['checked', $runId]);
        $this->assertStringContainsString('was ended before it found out', self::page()->outcomeOnceHtml());
    }

    /** A check that failed stored nothing to go on with: the page that ran it ends it, so the next save
     *  or start meets no open run and nothing asks to "Continue it or End it first" - only the result stays. */
    public function test_post_check_failedInTheRequest_isOverAndNotInTheWay(): void
    {
        self::definition();
        $page    = self::page();
        $outcome = $page->handle(['action' => 'check', 'token' => self::token()], [], self::POST, ['tab' => 'source']);
        $url     = $page->afterPost((array) $outcome);
        \ServiceSource::$failStreams = new \AA\IO\SourceRefused('SOURCE', 'HTTP 404 from https://1.1.1.1/x?token=tok3n6262', 'http:404');
        try {
            $page->stepStarted();
        } finally {
            \ServiceSource::$failStreams = null;
        }

        [$runId] = self::runIds();
        $this->assertStringEndsWith('tab=source#aa-import-check', $url);
        $this->assertSame(Run::ENDED, Run::get($runId)?->state());
        $this->assertSame([], Run::unfinished(self::DEF));
        $this->assertSame('', \AA\Import\RunView::outcome(Run::get($runId) ?? throw new \LogicException(), time())['then'], 'nobody ended it by hand');
        $shown = self::page()->outcomeOnceHtml();
        $this->assertStringContainsString('The source was checked: it does not work.', $shown);
        $this->assertStringNotContainsString('tok3n6262', $shown);
        $fresh = self::page();
        $this->assertStringNotContainsString('Failing', self::overview($fresh, time()));
        $this->assertFalse(self::buttons($fresh->startHtml(time()))['check']['disabled']);
        $check = $fresh->checkHtml(time());
        $this->assertStringContainsString('aa-import-fail', $check);
        $this->assertStringContainsString('Failed', $check);
        // the check is over: the advice stays, without a Continue it does not have
        $this->assertStringContainsString('Check the address of the source in its settings, then start again.', self::text($check));
        $this->assertStringNotContainsString('Continue', self::text($check));
        $this->assertStringNotContainsString('Continue', self::text($fresh->runsHtml(time())));
        $this->assertFalse(Service::hurryQueue(), 'answered in the page - nothing waits for the queue');
        $this->assertFalse(self::buttons($check)['check']['disabled']);
        $this->assertStringNotContainsString('data-aa-confirm="Save', $fresh->pageHtml(time(), ['tab' => 'source']), 'no run is open for the save to end');
    }

    /** the tab of the source has the check and what it read: the rows counted, the columns, the first
     *  rows - data of the source, escaped - and the way on to the mapping */
    public function test_checkHtml_showsWhatTheCheckRead(): void
    {
        self::definition();
        $run = self::start()->runId;
        self::storedSet($run, 'mode', 'check');
        self::storedSet($run, 'state', Run::DONE);
        self::storedSet($run, 'counts', '{"read":12,"new":0,"updated":0,"same":0,"skipped":0,"filtered":0,"errors":0}');
        self::storedSet($run, 'pairs', json_encode([
            ['source' => ['Name' => '<b>A</b>', 'Code' => 'K1'], 'names' => ['Name', 'Code', 'Secret'], 'result' => null, 'why' => Run::SOURCE_ONLY],
            ['source' => ['Name' => 'B', 'Code' => 'K2'], 'names' => ['Name', 'Code', 'Secret'], 'result' => null, 'why' => Run::SOURCE_ONLY],
        ], JSON_THROW_ON_ERROR));

        $html = self::page()->checkHtml(time());

        $this->assertStringContainsString('id="aa-import-check"', $html);
        $text = self::text($html);
        $this->assertStringContainsString('Rows: 12.', $text);
        $this->assertStringContainsString('&lt;b&gt;A&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>A</b>', $html);
        $text = self::text(str_replace('&lt;', '', $html));
        $this->assertMatchesRegularExpression('~<th scope="row">Name</th><td>.*?</td><td>B</td></tr><tr><th scope="row">Code</th><td>K1</td><td>K2</td>~s', $html);
        $this->assertStringContainsString('And 1 more columns the sample does not show.', $text);
        $this->assertStringContainsString('tab=mapping', $html);
        $this->assertSame(['check'], array_keys(self::buttons($html)));
        $this->assertStringContainsString($html, self::page()->pageHtml(time(), ['tab' => 'source']));
        $this->assertStringNotContainsString('aa-import-check"', self::page()->pageHtml(time(), ['tab' => 'mapping']));
    }

    /** the rows of a check of other settings are not those of this source any more; a failed check shows its error */
    public function test_checkHtml_otherSettingsOrFailed_noRows(): void
    {
        self::definition();
        $run = self::start()->runId;
        self::storedSet($run, 'mode', 'check');
        self::storedSet($run, 'state', Run::DONE);
        self::storedSet($run, 'pairs', json_encode([['source' => ['Name' => 'A'], 'result' => null, 'why' => Run::SOURCE_ONLY]], JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('Its columns and first rows', self::page()->checkHtml(time()));

        // a check that failed on the columns of the mapping read the rows: its error and what the source has
        self::storedSet($run, 'state', Run::ERROR);
        self::storedSet($run, 'error_code', 'COLUMNS');
        $columns = self::page()->checkHtml(time());
        $this->assertStringContainsString('Its columns and first rows', $columns);
        $this->assertStringContainsString('aa-import-fail', $columns);

        self::storedSet($run, 'error_code', 'TRANSPORT');
        self::storedSet($run, 'pairs', '[]');
        $failed = self::page()->checkHtml(time());
        $this->assertStringNotContainsString('Its columns and first rows', $failed);
        $this->assertStringContainsString('aa-import-fail', $failed);
        self::storedSet($run, 'pairs', json_encode([['source' => ['Name' => 'A'], 'result' => null, 'why' => Run::SOURCE_ONLY]], JSON_THROW_ON_ERROR));

        self::storedSet($run, 'state', Run::DONE);
        self::storedSet(self::DEF, 'settings', '{"region":"other"}');
        $this->assertStringNotContainsString('Its columns and first rows', self::page()->checkHtml(time()));
    }

    public function test_outcome_unknownCodeShowsNothing(): void
    {
        $this->assertSame('', DetailPage::outcomeHtml('<b>', 'X'));
        $this->assertStringContainsString('The import source refused: &lt;b&gt;', DetailPage::outcomeHtml('refused', '<b>'));
    }

    /** a start of an import deleted meanwhile: the import is gone, not "no such run" */
    public function test_post_startOfDeletedImport(): void
    {
        self::definition();
        $page = self::page();
        TableDb::$tables['object_text'] = array_values(array_filter(TableDb::rows('object_text'), static fn(array $r): bool => $r['object_id'] !== self::DEF));

        $msg = self::shown($page, $page->handle(['action' => 'run', 'token' => self::token()], [], self::POST));

        $this->assertStringContainsString('no longer exists', $msg);
    }

    // ------------------------------------------------------------ what Service would refuse

    public function test_buttons_disabledWhenSourceUnavailable(): void
    {
        self::definition(['source' => 'custom:gone']);
        self::knownStream();

        $html = self::actions(self::page(), time());

        self::assertReasonShown(self::buttons($html), self::STARTS, $html);
        $this->assertStringContainsString('The import source is not available.', $html);
        $this->assertStringContainsString('<strong>custom:gone</strong> and stores them in the slice', self::overview(self::page(), time()));
        $this->assertStringContainsString('This source is not available.', self::overview(self::page(), time()));
    }

    public function test_buttons_disabledWhenMappingDoesNotFit(): void
    {
        self::definition(['key_fields' => '["headline........"]']);
        self::knownStream();

        $html = self::actions(self::page(), time());

        self::assertReasonShown(self::buttons($html), self::STARTS, $html);
        $this->assertStringContainsString('(DEFINITION)', $html);

        self::storedSet(self::DEF, 'mapping', '{broken');
        $html = self::actions(self::page(), time());
        self::assertReasonShown(self::buttons($html), self::STARTS, $html);
        $this->assertStringContainsString('cannot be read', self::overview(self::page(), time()));
    }

    // ------------------------------------------------------------ slices only

    /** the admin role of a site holds PS_FEEDING too - imports fill slices only */
    public function test_slicesOnly(): void
    {
        $GLOBALS['permission_to']['slice'][self::SITE] = PS_FEEDING;
        // the type of each module, as AA_Module::getModuleInfo() reads it - TableDb has no HEX()
        TableDb::$answer = static fn(string $sql): ?array => str_contains($sql, 'LOWER(HEX(`id`))') ? [['unpackid' => self::SITE, 'type' => 'W']] : null;
        $def = self::definition([], self::OF_SITE, self::SITE);

        $this->assertTrue(Definition::mayImportInto(AuthGetUid(), self::SLICE));
        $this->assertFalse(Definition::mayImportInto(AuthGetUid(), self::SITE));
        $this->assertNull(DetailPage::forRequest(self::SITE, self::OF_SITE, AuthGetUid()));
        $this->assertSame(['invalid', 'FORBIDDEN'], [($r = Service::start($def, 'run', [], 'manual', AuthGetUid()))->code, $r->reason]);
        $this->assertSame([], self::runIds());
    }

    // ------------------------------------------------------------ states of the open run

    /** no step for long: Continue and End are the way, said once and the same everywhere */
    public function test_hangingRun(): void
    {
        self::definition();
        self::knownStream();
        $id = self::start()->runId;
        self::storedSet($id, 'started', '1000');
        self::storedSet($id, 'next_at', '');
        TableDb::$tables['toexecute'] = [];

        $actions  = self::actions(self::page(), time());
        $overview = self::overview(self::page(), time());
        $buttons  = self::buttons($actions);

        $this->assertFalse(self::runButtons()['resume']['disabled']);
        $this->assertSame('Continue', self::runButtons()['resume']['label']);
        self::assertReasonShown($buttons, self::STARTS, $actions);
        $this->assertStringContainsString('No step has worked on the last run for a long time. Continue it or End it first', $actions);
        $this->assertMatchesRegularExpression('~No step has worked on it for a long time.*TOEXECUTE_ALLOWED_TIME.*Continue.*End~s', $overview);
        $this->assertStringNotContainsString('waits in the task queue', $overview);
        $this->assertStringContainsString('No step has worked on the last run', self::post('run'));
    }

    /** no planned start ends a run of an uploaded file - the next upload does */
    public function test_uploadRun_inErrorOrHanging_namesTheNextUpload(): void
    {
        self::definition();
        self::knownStream();
        $id = self::start()->runId;
        self::storedSet($id, 'trigger', Run::UPLOAD);
        self::storedSet($id, 'state', Run::ERROR);

        $overview = self::overview(self::page(), time());
        $this->assertStringContainsString('the next upload replaces this run', $overview);
        $this->assertStringNotContainsString('planned task starts', $overview);
        $this->assertStringContainsString('The next upload replaces it', self::actions(self::page(), time()));

        self::storedSet($id, 'state', Run::RUNNING);
        self::storedSet($id, 'started', '1000');
        self::storedSet($id, 'next_at', '');
        TableDb::$tables['toexecute'] = [];
        $overview = self::overview(self::page(), time());
        $this->assertStringContainsString('the next upload replaces this run.', $overview);
        $this->assertStringNotContainsString('A planned start', $overview);
        $this->assertStringContainsString('No step has worked on the last run for a long time. The next upload replaces it', self::actions(self::page(), time()));
    }

    public function test_runWithStepWorking(): void
    {
        self::definition();
        $id = self::start()->runId;
        self::storedSet($id, 'lease', (string) (time() + 600));
        self::storedSet($id, 'lease_tok', 'working');

        $resume  = self::runButtons()['resume'];

        $this->assertSame([true, 'Its step is working now.'], [$resume['disabled'], $resume['title']]);
        $this->assertStringContainsString('A step is working now.', self::overview(self::page(), time()));

        // stopped by an error while its last step still holds the lease: the error is what to act on,
        // once that step is surely gone
        self::storedSet($id, 'state', Run::ERROR);
        $overview = self::overview(self::page(), time());
        $this->assertStringContainsString('Stopped by an error', $overview);
        $this->assertStringNotContainsString('A step is working now.', $overview);
        $this->assertSame([true, 'Its step is working now.'], [self::runButtons()['resume']['disabled'], self::runButtons()['resume']['title']]);
        self::storedSet($id, 'lease', (string) (time() - Run::DEAD_GRACE));
        $this->assertFalse(self::runButtons()['resume']['disabled']);
    }

    /** its step died holding the lease: the page offers what Continue does - the same rule */
    public function test_deadStep_tryNow(): void
    {
        self::definition();
        $id = self::start()->runId;
        self::storedSet($id, 'lease', (string) (time() - Run::DEAD_GRACE + 60));
        self::storedSet($id, 'lease_tok', 'dead-step');
        $grace = self::runButtons()['resume'];
        $this->assertSame([true, 'Its last step may still be working.'], [$grace['disabled'], $grace['title']]);
        $this->assertStringContainsString('Its last step may still be working.', self::overview(self::page(), time()));
        $this->assertStringNotContainsString('waits in the task queue', self::overview(self::page(), time()));
        $this->assertStringContainsString('Its last step may still be working. Try again in a few minutes.', self::act(['action' => 'resume', 'run' => $id]));
        self::storedSet($id, 'lease', (string) (time() - Run::DEAD_GRACE));

        $resume = self::runButtons()['resume'];
        $this->assertSame([false, 'Try now'], [$resume['disabled'], $resume['label']]);
        $this->assertStringContainsString('Its last step stopped without finishing', self::overview(self::page(), time()));

        $this->assertStringContainsString('its next step is queued', self::act(['action' => 'resume', 'run' => $id]));
        $again = self::runButtons()['resume'];
        $this->assertSame([true, 'Its next step waits in the task queue.'], [$again['disabled'], $again['title']]);
        $this->assertStringNotContainsString('Its last step stopped without finishing', self::overview(self::page(), time()));
    }

    /** the queue holds its step back (a queue round could not run it): the page says till when */
    public function test_queuedStep_saysUntilWhen(): void
    {
        self::definition();
        self::start();
        $until = time() + 1200;
        TableDb::$tables['toexecute'] = array_map(static fn(array $row): array => ['execute_after' => $until] + $row, TableDb::rows('toexecute'));

        $said = 'Its next step waits in the task queue until ' . date('H:i', $until) . '.';
        $this->assertStringContainsString($said, self::overview(self::page(), time()));
        $this->assertSame([true, $said], [self::runButtons()['resume']['disabled'], self::runButtons()['resume']['title']]);

        TableDb::$tables['toexecute'] = array_map(static fn(array $row): array => ['execute_after' => time() - 1] + $row, TableDb::rows('toexecute'));
        $this->assertStringContainsString('Its next step waits in the task queue.', self::overview(self::page(), time()));
    }

    /** a step at work keeps its queue row leased for the whole claim - the page says it works, not that it waits */
    public function test_workingStep_notQueuedUntil(): void
    {
        self::definition();
        $id = self::start()->runId;
        TableDb::$tables['toexecute'] = array_map(static fn(array $row): array => ['execute_after' => time() + 1800] + $row, TableDb::rows('toexecute'));
        self::storedSet($id, 'lease', (string) (time() + 600));
        self::storedSet($id, 'lease_tok', 'working-step');

        $overview = self::overview(self::page(), time());
        $this->assertStringContainsString('A step is working now.', $overview);
        $this->assertStringNotContainsString('waits in the task queue', $overview);
        $this->assertSame('Its step is working now.', self::runButtons()['resume']['title']);
    }

    public function test_waitingRun_failedTriesOnlyWhenAny(): void
    {
        self::definition();
        $id = self::start()->runId;
        self::storedSet($id, 'next_at', (string) (time() + 600));

        self::storedSet($id, 'failures', '0');
        $this->assertStringNotContainsString('failed tr', self::overview(self::page(), time()));
        self::storedSet($id, 'failures', '1');
        $this->assertStringContainsString('after 1 failed try.', self::overview(self::page(), time()));
        self::storedSet($id, 'failures', '2');
        $this->assertStringContainsString('after 2 failed tries', self::overview(self::page(), time()));
    }

    public function test_overview_namesTheFieldTheSliceLacks(): void
    {
        self::definition(['mapping' => '{"rows":[{"to":"relation........","t":"copyfield","p":{"field2copy":"key"}},{"to":"text...........9","t":"copyfield","p":{"field2copy":"x"}}]}']);

        $html = self::overview(self::page(), time());

        $this->assertStringContainsString('The mapping fills a field the slice does not have: text...........9. <code>UNKNOWN_FIELD</code>', $html);
    }

    /** Continue and End act on the unfinished run: without one the page has neither, not two dead buttons */
    public function test_noOpenRun_noContinueOrEnd(): void
    {
        self::definition();

        $html = self::page()->html(time());

        $this->assertStringNotContainsString('value="resume"', $html);
        $this->assertStringNotContainsString('value="end"', $html);
        $this->assertStringNotContainsString('aa-import-openrun', $html);
    }

    /** a source of one stream (OneStream): its page has no word about streams */
    public function test_oneStreamSource_pageDoesNotSpeakOfStreams(): void
    {
        self::definition(['source' => 'core:csvurl', 'settings' => '{"url":"https://example.org/a.csv"}', 'mapping' => '{"rows":[{"to":"headline........","t":"copyfield","p":{"field2copy":"A"}}]}', 'key_fields' => '["headline........"]']);
        $state = StreamState::create(self::DEF);
        $state->record('csv', ['v' => '1']);
        $state->store();
        $id = self::start()->runId;
        self::storedSet($id, 'progress', '{"label":"csv","done":0,"total":1}');
        self::storedSet($id, 'state', Run::ERROR);
        self::storedSet($id, 'error_code', 'COLUMNS');

        $page = self::page();
        $html = $page->html(time()) . $page->streamsHtml() . $page->config()->settingsHtml() . $page->config()->mappingHtml();

        // also what is folded and what a confirmation asks; names of inputs and classes are not read
        $said = html_entity_decode(strip_tags((string) preg_replace('~data-aa-confirm="([^"]*)"~', '>$1<', $html)), ENT_QUOTES | ENT_HTML5);
        $this->assertStringNotContainsStringIgnoringCase('stream', $said);
        $this->assertStringNotContainsString('id="aa-import-streams"', $html);
        $this->assertStringNotContainsString('name="stream_key"', $html);
        $this->assertArrayHasKey('changed', self::buttons($html), 'changed only stays, among the rare ways to run');
        $this->assertMatchesRegularExpression('~<details id="aa-import-more".*value="changed"~s', $html);
    }

    /** a key that comes out empty stops the runs that store items - not a check of the source, which reads
     *  no mapping, nor a dry run, which says it at every item */
    public function test_emptyKey_stopsOnlyRunsThatStore(): void
    {
        self::definition(['source' => 'core:csvurl', 'settings' => '{"url":"https://example.org/a.csv"}', 'mapping' => '{"rows":[{"to":"headline........","t":"exactvalues","p":{"new_content":""}}]}', 'key_fields' => '["headline........"]']);
        $page    = self::page();
        $buttons = self::buttons($page->startHtml(time()));

        $this->assertSame([false, false, true], [$buttons['check']['disabled'], $buttons['dry']['disabled'], $buttons['run']['disabled']]);
        $this->assertFalse(self::buttons($page->checkHtml(time()))['check']['disabled']);
        $this->assertStringContainsString('no import starts until it is fixed', $page->pageHtml(time(), []));
    }

    /** a source of one stream keeps the run of the first items only: its form sends the limit and no stream */
    public function test_oneStreamSource_runsTheFirstItems(): void
    {
        self::definition(['source' => 'core:csvurl', 'settings' => '{"url":"https://example.org/a.csv"}', 'mapping' => '{"rows":[{"to":"headline........","t":"copyfield","p":{"field2copy":"A"}}]}', 'key_fields' => '["headline........"]']);

        $html = self::actions(self::page(), time());
        $this->assertMatchesRegularExpression('~<details id="aa-import-more".*name="action" value="stream".*name="limit"[^>]*required.*</details>~s', $html);
        $this->assertStringNotContainsString('name="stream_key"', $html);

        self::act(['action' => 'stream', 'dry' => '0', 'limit' => '3']);

        $run = Run::unfinished(self::DEF)[0];
        $this->assertSame([false, 3, null], [$run->isDry(), $run->limit(), $run->chosenStreams()], 'the whole source, cut at three items');
        $this->assertStringContainsString('>Import<small>first 3 items, by hand</small></td>', self::page()->runsHtml(time()));
    }

    /** the errors of a source of one stream are listed without the column that would name it in every row */
    public function test_itemErrors_ofAOneStreamSource_haveNoStreamColumn(): void
    {
        $errors = [['stream' => 'csv', 'job' => 'row 2', 'code' => 'EMPTY', 'msg' => 'no headline']];

        $this->assertStringContainsString('<td>csv</td><td>row 2</td>', DetailPage::itemErrorsHtml($errors, 'r1'));
        $html = DetailPage::itemErrorsHtml($errors, 'r1', false, false);
        $this->assertStringNotContainsString('csv', $html);
        $this->assertStringNotContainsString('Stream', $html);
        $this->assertStringContainsString('<td>row 2</td><td><code>EMPTY</code></td>', $html);
    }

    /** a source read from an uploaded file: no start buttons that would only be refused - the way to its upload form */
    public function test_actions_sourceFedByAFile_linksToTheUpload(): void
    {
        self::definition(['source' => 'core:ctk', 'settings' => '']);

        $html = self::actions(self::page(), time());

        $this->assertSame(['upload'], array_keys(self::buttons($html)), 'no start but the upload');
        $this->assertMatchesRegularExpression('~<form method="post" enctype="multipart/form-data" action="[^"]*se_dataimports\.php\?[^"]*\bimp=' . self::DEF . '"[^>]*>.*name="token" value="' . FormToken::get('import-upload-' . self::SLICE) . '".*<input type="file"[^>]*name="file"~s', $html, 'the form of the imports page, with its token');
        $this->assertStringNotContainsString('On a schedule', $html, 'no planned task can start it');
        $this->assertStringNotContainsString('Check source', $html, 'nothing to check between the uploads');
    }

    /** the upload form is for who may edit all items: who may not gets the reason, not a link to no form */
    public function test_actions_sourceFedByAFile_withoutTheRightToUpload_saysSo(): void
    {
        self::definition(['source' => 'core:ctk', 'settings' => '']);
        $GLOBALS['permission_to']['slice'][self::SLICE] = PS_FEEDING;

        $html = self::actions(self::page(), time());

        $this->assertStringNotContainsString('<form', $html);
        $this->assertStringContainsString('Uploading a file needs the permission to edit all items of the slice.', $html);
    }

    // ------------------------------------------------------------ the file waiting for the import

    /** the file or the pasted text sent on the tab Source waits for the import; its check runs in the
     *  request, so the page after it shows what the file holds - the queue is not asked */
    public function test_handle_stagePost_storesTheFile(): void
    {
        self::csvFile();
        $page = self::page();

        $outcome = $page->handle(['action' => 'stage', 'token' => self::token(), 'text' => self::CSV], [], self::POST, ['tab' => 'source']);
        $url     = $page->afterPost((array) $outcome);
        $page->stepStarted();

        [$runId] = self::runIds();
        $this->assertSame(['staged', $runId], $outcome);
        $this->assertStringContainsString('tab=source', $url);
        $staged = (Definition::fresh(self::DEF) ?? throw new \LogicException())->stagedFile();
        $this->assertSame(self::CSV, ImportFile::read(ImportFile::dirOf(self::SLICE), $staged));
        $this->assertSame([Run::UPLOAD, 'check', Run::DONE], [Run::get($runId)?->getProperty('trigger'), Run::get($runId)?->mode(), Run::get($runId)?->state()]);
        $this->assertFalse(Service::hurryQueue(), 'its steps are the page\'s, in the rights of who uploaded it');
        $shown = self::text(self::page()->outcomeOnceHtml());
        $this->assertStringContainsString('The file is uploaded', $shown);
        $this->assertStringContainsString('Rows: 2.', $shown);
    }

    /** the texts of the refusals are those of an upload - not of a change of the import nor of its feeding */
    public function test_handle_stagePost_refused_saysWhy(): void
    {
        self::csvFile();
        $stage = static fn(array $post = ['text' => self::CSV]): string => self::shown(self::page(), self::page()->handle(['action' => 'stage', 'token' => self::token()] + $post, [], self::POST));

        $this->assertStringContainsString('did not arrive whole or is empty', $stage(['text' => '']), 'neither a file nor text');
        $this->assertStringContainsString('did not arrive whole or is empty', $stage(['text' => ['a']]), 'not a text');
        $GLOBALS['permission_to']['slice'][self::SLICE] = PS_FEEDING;
        $forbidden = $stage();
        $this->assertStringContainsString('Uploading a file needs the permission to edit all items of the slice.', $forbidden);
        $this->assertStringNotContainsString('feeding', $forbidden);
        $this->assertStringNotContainsString('settings', $forbidden);
        self::perms(PS_FEEDING . PS_EDIT_ALL_ITEMS, '');
        self::definition([], self::SIBLING);
        $page = DetailPage::forRequest(self::SLICE, self::SIBLING, AuthGetUid()) ?? throw new \LogicException();
        $this->assertStringContainsString(DetailPage::reasonText('NOT_UPLOADABLE'), self::shown($page, $page->handle(['action' => 'stage', 'token' => FormToken::get('import-' . self::SIBLING), 'text' => self::CSV], [], self::POST)));
        $this->assertSame('', (Definition::fresh(self::DEF) ?? throw new \LogicException())->stagedFile());
        $this->assertSame([], self::runIds());
    }

    /** only with the token of this import - not with that of the upload form of the imports page */
    public function test_handle_stagePost_needsTheToken(): void
    {
        self::csvFile();

        foreach (['none' => [], 'wrong' => ['token' => 'x'], 'imports page' => ['token' => FormToken::get('import-upload-' . self::SLICE)]] as $case => $token) {
            $this->assertSame(['expired', ''], self::page()->handle(['action' => 'stage', 'text' => self::CSV] + $token, [], self::POST), $case);
        }
        $this->assertSame('', (Definition::fresh(self::DEF) ?? throw new \LogicException())->stagedFile());
        $this->assertSame([], glob(ImportFile::dirOf(self::SLICE) . '/' . ImportFile::PREFIX . '_*') ?: []);
        $this->assertSame([], self::runIds());
    }

    /** a body over post_max_size arrives as an empty POST: too large, said on the tab it was sent from - not an expired form */
    public function test_handle_bodyOverPostMaxSize_saysTooBig(): void
    {
        self::csvFile();
        $page = self::page();

        $outcome = $page->handle([], [], self::POST + ['CONTENT_LENGTH' => '90000000'], ['tab' => 'source']);

        $this->assertNotNull($outcome);
        $this->assertStringContainsString('tab=source', $page->afterPost($outcome));
        $shown = $page->outcomeOnceHtml();
        $this->assertMatchesRegularExpression('~too large: the import takes at most [0-9.]+ (bytes|kB|MB)\.~', $shown, 'the limit named');
        $this->assertStringNotContainsString('not both', $shown);
        $this->assertStringNotContainsString('expired', $shown);
        $this->assertNull(self::page()->handle([], [], self::POST), 'an empty POST');
    }

    /** the tab Source of an import fed by a file: the upload form; once a file waits, its size, when
     *  it came, its rows and the first ones - data of the file, escaped - and a way to upload another */
    public function test_sourceTab_stagedFile_showsItsSizeAndRows(): void
    {
        self::csvFile();
        $before = self::page()->pageHtml(time(), ['tab' => 'source']);
        $this->assertMatchesRegularExpression('~<form[^>]*method="post"[^>]*enctype="multipart/form-data"[^>]*>.*name="token" value="' . self::token() . '".*name="action" value="stage".*<input type="file"[^>]*name="file".*<textarea[^>]*name="text"~s', $before);
        $this->assertSame('Upload and check', self::buttons($before)['stage']['label']);
        $this->assertStringNotContainsString('Upload another file', $before);

        self::stage();
        $html = self::page()->pageHtml(time(), ['tab' => 'source']);

        $text = self::text($html);
        $this->assertStringContainsString(strlen(self::CSV) . ' bytes', $text);
        $this->assertStringContainsString(date('Y-m-d'), $text);
        $this->assertStringContainsString('Rows: 2.', $text);
        $this->assertStringContainsString('<td>&lt;b&gt;x&lt;/b&gt;</td>', $html);
        $this->assertStringNotContainsString('<b>x', $html);
        $this->assertStringContainsString('Upload another file', $html);
        $this->assertStringContainsString('Go on to the mapping to fields', $html);
    }

    /** a file that waits can be tried and imported from the mapping: a dry run reads a copy, Run takes
     *  the file over; the page takes their steps - they never wait for the queue */
    public function test_mappingTab_stagedFile_offersDryRunAndRun(): void
    {
        // every row a new item: the fake database answers no search for an item by its key
        self::csvFile(['key_fields' => '[]', 'store_mode' => 'insert']);
        $this->assertStringNotContainsString('aa-import-mapdry', self::page()->pageHtml(time(), ['tab' => 'mapping']), 'no file waits');
        $staged = self::stage();

        $html = self::page()->pageHtml(time(), ['tab' => 'mapping']);

        $this->assertMatchesRegularExpression('~<form method="post" action="[^"]*" id="aa-import-mapdry" class="aa-import-actions">.*name="action" value="dry"~', $html);
        $this->assertMatchesRegularExpression('~<form method="post" action="[^"]*" id="aa-import-maprun" class="aa-import-actions">.*name="action" value="run"~', $html);
        $page    = self::page();
        $outcome = $page->handle(['action' => 'dry', 'token' => self::token()], [], self::POST, ['tab' => 'mapping']);
        $page->afterPost((array) $outcome);
        $page->stepStarted();
        // a finished dry run: it was not left to the queue
        $dry = Run::get((string) Run::newestIds(self::DEF)[2]) ?? throw new \LogicException();
        $this->assertSame(['dry_of_file', (string) $dry->getId()], $outcome);
        $this->assertSame([Run::UPLOAD, true, Run::DONE], [$dry->getProperty('trigger'), $dry->isDry(), $dry->state()]);
        $this->assertSame($staged, (Definition::fresh(self::DEF) ?? throw new \LogicException())->stagedFile(), 'the file goes on waiting');

        $runId = self::runStaged();
        $run   = Run::get($runId) ?? throw new \LogicException();
        $this->assertSame([Run::UPLOAD, false, $staged], [$run->getProperty('trigger'), $run->isDry(), $run->getProperty('upload')]);
        $this->assertSame('', (Definition::fresh(self::DEF) ?? throw new \LogicException())->stagedFile(), 'taken over');
        $this->assertFalse(Service::hurryQueue());
    }

    /** an import of the waiting file goes on the result page of the upload, which takes its steps on
     *  every view until it ends - never the queue, which would store in its own rights */
    public function test_handle_runStaged_goesToItsResultPage(): void
    {
        self::csvFile(['key_fields' => '[]', 'store_mode' => 'insert']);
        self::stage();
        $page    = self::page();
        $outcome = $page->handle(['action' => 'run', 'token' => self::token()], [], self::POST, ['tab' => 'mapping']);
        $url     = $page->afterPost((array) $outcome);
        $page->stepStarted();

        $runId = (string) Run::newestIds(self::DEF)[1];
        $this->assertStringContainsString('admin/se_dataimports.php?', $url);
        $this->assertStringContainsString('change_id=' . self::SLICE, $url);
        $this->assertStringContainsString('run=' . $runId, $url);
        $this->assertSame(Run::RUNNING, Run::get($runId)?->state(), 'left to its result page');
        $this->assertSame('', self::page()->outcomeOnceHtml(), 'the result page says how it went');
        $this->assertFalse(Service::hurryQueue());
        $this->assertNull(self::page()->lookOpen(), 'not stepped by the detail - its result page does');

        $result = (\AA\Import\UploadPage::forRequest(self::SLICE, AuthGetUid(), ['run' => $runId]) ?? throw new \LogicException())->resultHtml($runId, time());

        $this->assertNotNull($result);
        // the fake database stores no item, so the step ends it in error - but the page took it
        $this->assertNotSame(Run::RUNNING, Run::get($runId)?->state(), 'stepped by the result page');
    }

    /** a dry run of the waiting file the request did not finish goes on with every view of the detail,
     *  which looks again until it ends; what the session holds for the page is shown all the same */
    public function test_view_stagedDryRun_isSteppedUntilItEnds(): void
    {
        self::csvFile(['key_fields' => '[]', 'store_mode' => 'insert']);
        self::stage();
        $post = self::page();
        $post->afterPost((array) $post->handle(['action' => 'dry', 'token' => self::token()], [], self::POST, ['tab' => 'mapping']));
        $runId = (string) Run::newestIds(self::DEF)[0];
        $this->assertSame(Run::RUNNING, Run::get($runId)?->state());
        // its step is not due yet
        foreach (TableDb::$tables['toexecute'] as $n => $row) {
            TableDb::$tables['toexecute'][$n]['execute_after'] = time() + 3;
        }

        $page = self::page();
        $wait = $page->lookOpen();

        $this->assertIsInt($wait);
        $this->assertGreaterThan(0, $wait);
        $this->assertSame(Run::RUNNING, Run::get($runId)?->state());
        $this->assertStringContainsString('The dry run goes on.', $page->outcomeOnceHtml(), 'taken before the step closed the session');
        $this->assertArrayNotHasKey(self::DEF, $_SESSION['aa_dataimport_outcome'] ?? [], 'and gone from it');
        $this->assertSame($wait, $page->refreshOn('status'), 'the tab of the runs looks again by itself');
        $this->assertNull($page->refreshOn('mapping'), 'a reload would empty the form being edited');
        $this->assertNull($page->refreshOn('source'));
        $this->assertStringContainsString('The page looks again in a few seconds', $page->pageHtml(time(), ['tab' => 'status']));
        $mapping = $page->pageHtml(time(), ['tab' => 'mapping']);
        $this->assertStringNotContainsString('The page looks again', $mapping);
        $this->assertStringContainsString('the tab Status and runs does so by itself', $mapping, 'it says where the run goes on');

        foreach (TableDb::$tables['toexecute'] as $n => $row) {
            TableDb::$tables['toexecute'][$n]['execute_after'] = time() - 1;
        }
        // as the refreshed page looks again - on a busy machine a step may run out of its time and queue
        // the next one a second later, so a view may find nothing due yet
        for ($views = 0; ((($wait = ($page = self::page())->lookOpen()) !== null) && ($views < 50)); $views++) {
            usleep(200_000);
        }
        $this->assertNull($wait);
        $this->assertSame(Run::DONE, Run::get($runId)?->state());
        $this->assertStringNotContainsString('The page looks again', $page->pageHtml(time(), ['tab' => 'mapping']));
        $this->assertNull(self::page()->lookOpen(), 'nothing left to step');
    }

    /** Continue of a stopped import of the file leads to its result page, which steps it */
    public function test_resume_importOfTheFile_goesToItsResultPage(): void
    {
        self::csvFile(['key_fields' => '[]', 'store_mode' => 'insert']);
        self::stage();
        $runId = self::runStaged();
        $this->assertSame(Run::ERROR, Run::get($runId)?->state());

        $page = self::page();
        $url  = $page->afterPost((array) $page->handle(['action' => 'resume', 'run' => $runId, 'token' => self::token()], [], self::POST));

        $this->assertSame(Run::RUNNING, Run::get($runId)?->state());
        $this->assertStringContainsString('admin/se_dataimports.php?', $url);
        $this->assertStringContainsString('run=' . $runId, $url);
    }

    /** a dry run of the waiting file is stepped by the page of whoever started it - in his rights, not
     *  in those of another one who looks */
    public function test_view_stagedDryRunOfAnother_isNotStepped(): void
    {
        self::csvFile(['key_fields' => '[]', 'store_mode' => 'insert']);
        self::stage();
        $post = self::page();
        $post->afterPost((array) $post->handle(['action' => 'dry', 'token' => self::token()], [], self::POST, ['tab' => 'mapping']));
        $runId = (string) Run::newestIds(self::DEF)[0];
        self::storedSet($runId, 'user', 'uid-other');

        $this->assertNull(self::page()->lookOpen());
        $this->assertSame(Run::RUNNING, Run::get($runId)?->state());

        self::storedSet($runId, 'user', AuthGetUid());
        // on a busy machine a step runs out of its time and queues the next one a second later - a view
        // before that steps nothing, so look until the run ends, as the page reloads do
        for ($views = 0; (Run::get($runId)?->state() === Run::RUNNING) && ($views < 50); $views++) {
            if (self::page()->lookOpen() !== null) {
                usleep(200_000);
            }
        }
        $this->assertSame(Run::DONE, Run::get($runId)?->state(), 'his own is stepped');
    }

    /** a dry run of the waiting file that failed has nothing to go on with: the page ends it, and its copy
     *  of the file goes - an import is not ended so, it may go on */
    public function test_stagedDryRun_failed_isEndedAndItsCopyGoes(): void
    {
        self::csvFile(['key_fields' => '[]', 'store_mode' => 'insert']);
        self::stage();
        $page = self::page();
        $page->afterPost((array) $page->handle(['action' => 'dry', 'token' => self::token()], [], self::POST, ['tab' => 'mapping']));
        $runId = (string) Run::newestIds(self::DEF)[0];
        $copy  = (string) self::stored($runId)['upload'];
        // the field the mapping fills is gone from the slice since
        $snapshot = json_decode(self::stored($runId)['snapshot'], true);
        self::storedSet($runId, 'snapshot', (string) json_encode(['mapping' => '{"rows":[{"to":"text...........9","t":"copyfield","p":{"field2copy":"key"}}]}'] + $snapshot));

        $page->stepStarted();

        $this->assertSame([Run::ENDED, 'CHECK_FAILED'], [self::stored($runId)['state'], json_decode(self::stored($runId)['progress'], true)['note'] ?? '']);
        // the queue closes the ended run
        for ($steps = 0; self::queue() && ($steps < 5); $steps++) {
            self::runQueued();
        }
        $this->assertNull(ImportFile::path(ImportFile::dirOf(self::SLICE), $copy));
        $this->assertNotSame('', (Definition::fresh(self::DEF) ?? throw new \LogicException())->stagedFile(), 'the file waits');
    }

    /** the page after a dry run of the waiting file says how it went - not that it is queued */
    public function test_outcome_stagedDryRun_finished_isNotQueued(): void
    {
        self::csvFile(['key_fields' => '[]', 'store_mode' => 'insert']);
        self::stage();
        $page = self::page();
        $page->afterPost((array) $page->handle(['action' => 'dry', 'token' => self::token()], [], self::POST, ['tab' => 'mapping']));
        $page->stepStarted();

        $shown = self::page()->outcomeOnceHtml();

        $this->assertStringContainsString('The dry run is done', $shown);
        $this->assertStringNotContainsString('queued', $shown);
        $this->assertStringNotContainsString('goes on', $shown);
    }

    /** a refused start says why in the words of an upload and leaves the file waiting */
    public function test_handle_runStaged_refused_saysWhyAndKeepsTheFile(): void
    {
        self::csvFile();
        $GLOBALS['mgettext_lang'] = 'en-utf8';
        // the check of the file is not stepped: it is the run in the way
        self::page()->handle(['action' => 'stage', 'token' => self::token(), 'text' => self::CSV], [], self::POST);
        $staged = (Definition::fresh(self::DEF) ?? throw new \LogicException())->stagedFile();

        foreach (['run', 'dry'] as $action) {
            $shown = self::post($action);
            $this->assertStringContainsString('Not started.', $shown, $action);
            $this->assertStringContainsString(DetailPage::busyText(Run::RUNNING), self::text($shown), $action);
        }
        self::storedSet((string) Run::newestIds(self::DEF)[0], 'state', Run::DONE);
        TableDb::$tables['toexecute'] = [];
        $GLOBALS['permission_to']['slice'][self::SLICE] = PS_FEEDING;
        $forbidden = self::post('run');
        $this->assertStringContainsString('Uploading a file needs the permission to edit all items of the slice.', $forbidden);
        $this->assertStringNotContainsString('feeding', $forbidden);

        $this->assertSame($staged, (Definition::fresh(self::DEF) ?? throw new \LogicException())->stagedFile());
        $this->assertNotNull(ImportFile::path(ImportFile::dirOf(self::SLICE), $staged));
        $this->assertCount(1, self::runIds(), 'only the check');
    }

    /** rows a check read before a column was mapped into a password: its values are not shown any more */
    public function test_sourceTab_columnMappedToAPasswordSince_showsNoValue(): void
    {
        self::csvFile();
        self::stage();
        self::withPassword();
        self::storedSet(self::DEF, 'mapping', '{"rows":[{"to":"relation........","t":"copyfield","p":{"field2copy":"key"}},{"to":"password........","t":"copyfield","p":{"field2copy":"name"}}]}');

        foreach (['source', 'mapping'] as $tab) {
            $html = self::page()->pageHtml(time(), ['tab' => $tab]);
            $this->assertStringNotContainsString('&lt;b&gt;x', $html, $tab);
            $this->assertStringContainsString('***', $html, $tab);
            $this->assertStringContainsString('k1', $html, $tab);
        }
    }

    /** an import of the passwords of readers is the admin's: an editor sees why, uploads no file into it */
    public function test_passwordMapping_editor_toldWhyAndUploadRefused(): void
    {
        self::withPassword();
        self::csvFile(['mapping' => '{"rows":[{"to":"relation........","t":"copyfield","p":{"field2copy":"key"}},{"to":"password........","t":"copyfield","p":{"field2copy":"name"}}]}']);
        self::perms(PS_EDIT_ALL_ITEMS, '');
        $why = Definition::refusal('READER_PASSWORD');

        $this->assertStringContainsString(safe($why), self::page()->pageHtml(time(), ['tab' => 'mapping']));
        $this->assertStringContainsString($why, self::text(self::act(['action' => 'stage', 'text' => self::CSV])));
        $this->assertSame([], self::runIds());
        $this->assertSame('', (Definition::fresh(self::DEF) ?? throw new \LogicException())->stagedFile());
    }

    /** an error stops the clock at the last progress, not at now */
    public function test_took_stopsWithTheRun(): void
    {
        self::definition();
        $id = self::start()->runId;
        self::storedSet($id, 'started', (string) (self::NOW - 7000));
        self::storedSet($id, 'moved', (string) (self::NOW - 6880));
        self::storedSet($id, 'state', Run::ERROR);

        $this->assertMatchesRegularExpression('~>2 min</td>~', self::page()->runsHtml(self::NOW));

        self::storedSet($id, 'state', Run::ENDED);
        self::storedSet($id, 'finished', (string) (self::NOW - 6400));
        $this->assertMatchesRegularExpression('~>10 min</td>~', self::page()->runsHtml(self::NOW));

        self::storedSet($id, 'state', Run::RUNNING);
        self::storedSet($id, 'finished', '');
        $this->assertMatchesRegularExpression('~>116 min</td>~', self::page()->runsHtml(self::NOW));
    }

    /** the waits in the task queue count in Took; the steps' own time stands under it when it reads otherwise */
    public function test_took_workingTimeApart(): void
    {
        self::definition();
        $id = self::start()->runId;
        self::storedSet($id, 'started', (string) (self::NOW - 110));
        self::storedSet($id, 'finished', (string) self::NOW);
        self::storedSet($id, 'state', Run::DONE);

        $this->assertStringNotContainsString('working', self::page()->runsHtml(self::NOW), 'a run from before working time was counted');

        self::storedSet($id, 'work_ms', '2400');
        $this->assertStringContainsString('>1 min 50 s<small>working 2 s</small></td>', self::page()->runsHtml(self::NOW));

        self::storedSet($id, 'work_ms', '110300');
        $this->assertStringNotContainsString('working', self::page()->runsHtml(self::NOW), 'no wait worth telling');

        // in error Took ends at the last progress, the failed tries worked on after it
        self::storedSet($id, 'state', Run::ERROR);
        self::storedSet($id, 'finished', '');
        self::storedSet($id, 'moved', '');
        self::storedSet($id, 'work_ms', '90000');
        $html = self::page()->runsHtml(self::NOW);
        $this->assertStringContainsString('>0 s</td>', $html);
        $this->assertStringNotContainsString('working', $html, 'never more working than Took');
    }

    public function test_runs_endedSaysWhyByItsNote(): void
    {
        self::definition();
        $id = self::start()->runId;
        self::storedSet($id, 'state', Run::ENDED);
        $this->assertStringContainsString('Ended by hand', self::page()->runsHtml(self::NOW));

        self::storedSet($id, 'progress', '{"note":"SETTINGS_CHANGED"}');
        $html = self::page()->runsHtml(self::NOW);
        $this->assertStringContainsString('Ended - the settings changed', $html);
        $this->assertStringNotContainsString('Ended by hand', $html);

        self::storedSet($id, 'progress', '{"note":"SCHEDULED_START"}');
        $this->assertStringContainsString('Ended - a planned run started', self::page()->runsHtml(self::NOW));
    }

    public function test_runs_errorTellsWhatToDoAndThatEndedCameAfter(): void
    {
        self::definition();
        $id = self::start()->runId;
        self::storedSet($id, 'state', Run::ERROR);
        self::storedSet($id, 'error_code', 'COLUMNS');
        $html = self::page()->runsHtml(self::NOW);
        $this->assertStringContainsString('What to do:', $html);
        $this->assertStringContainsString('<code class="aa-import-code">COLUMNS</code>', $html);
        $this->assertStringNotContainsString('afterwards', $html);

        self::storedSet($id, 'state', Run::ENDED);
        $html = self::page()->runsHtml(self::NOW);
        $this->assertStringContainsString('data-outcome="error"', $html, 'ending it does not hide that it failed');
        $this->assertStringContainsString('<strong>Stopped by an error</strong><small class="aa-import-then">then ended by hand</small>', $html);
        $this->assertStringContainsString('Stopped before reading anything', $html, 'no row of zeros');
    }

    // a commit the database refused: no fault of the source, and an item error STORE of the Saver is another thing
    public function test_runs_refusedCommitTellsWhatToDo(): void
    {
        self::definition();
        $id = self::start()->runId;
        self::storedSet($id, 'state', Run::ERROR);
        self::storedSet($id, 'error_code', Run::COMMIT);
        self::storedSet($id, 'error_path', 's1:a');

        $html = self::page()->runsHtml(self::NOW);

        $this->assertStringContainsString('The database did not store the imported items; the source is not at fault.', $html);
        $this->assertStringContainsString('<strong>What to do:</strong> The run is stopped; decide about it above, in &quot;The stopped run&quot;.', $html, 'what to do about the run that stands is said once, with its buttons');
        $this->assertStringContainsString('<strong>What to do:</strong> Continue the run later; if the database keeps refusing, tell its administrator.', self::overview(self::page(), self::NOW));
        $this->assertStringContainsString('<code>s1:a</code>', $html);
    }

    // ------------------------------------------------------------ why the source failed

    public function test_runs_errorShowsItsDetailInWords(): void
    {
        self::definition();
        $id = self::start()->runId;
        self::storedSet($id, 'state', Run::ERROR);
        self::storedSet($id, 'error_code', 'SOURCE');
        self::storedSet($id, 'error_detail', 'http:404');

        $html = self::page()->runsHtml(self::NOW);

        $this->assertStringContainsString('The source answered 404 Not Found.', $html);
        $this->assertStringContainsString('<code class="aa-import-code">SOURCE</code>', $html);
        $this->assertStringNotContainsString('class and line', $html, 'a status is no bug of the source code');

        self::storedSet($id, 'error_code', 'TRANSPORT');
        self::storedSet($id, 'error_detail', 'http:503');
        $this->assertStringContainsString('The source is not available now. The source answered 503 Service Unavailable.', self::page()->runsHtml(self::NOW));
    }

    // a run stored before the detail existed reads as it did
    public function test_runs_oldErrorWithoutDetailAsBefore(): void
    {
        self::definition();
        $id = self::start()->runId;
        self::storedSet($id, 'state', Run::ERROR);
        self::storedSet($id, 'error_code', 'TRANSPORT');
        TableDb::$tables['object_text'] = array_values(array_filter(TableDb::rows('object_text'), static fn(array $r): bool => !(($r['object_id'] === $id) && in_array($r['property'], ['error_detail', 'retry_code'], true))));

        $html = self::page()->runsHtml(self::NOW);

        $this->assertStringContainsString('The source could not be reached.', $html);
        $this->assertStringContainsString('What to do:', $html);
        $this->assertStringNotContainsString('The source answered', $html);
    }

    // a forged or damaged detail is not shown at all - the code and its words stay
    public function test_runs_detailNotOfTheSetIsNotShown(): void
    {
        self::definition();
        $id = self::start()->runId;
        self::storedSet($id, 'state', Run::ERROR);
        self::storedSet($id, 'error_code', 'TRANSPORT');
        self::storedSet($id, 'error_detail', '<img src=x onerror=alert(1)>');

        $html = self::page()->runsHtml(self::NOW) . self::overview(self::page(), self::NOW);

        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('onerror', $html);
        $this->assertStringContainsString('The source could not be reached.', $html);
        $this->assertSame('', \AA\Import\RunView::detailText('dns2'));
    }

    /** the next step fits what the source answered */
    #[DataProvider('sourceDetailSteps')]
    public function test_runs_nextStepOfARefusalByItsDetail(string $detail, bool $checkAddress): void
    {
        self::definition();
        $id = self::start()->runId;
        self::storedSet($id, 'state', Run::ERROR);
        self::storedSet($id, 'error_code', 'SOURCE');
        self::storedSet($id, 'error_detail', $detail);

        $html = self::overview(self::page(), self::NOW) . self::page()->runsHtml(self::NOW);

        $this->assertSame($checkAddress, str_contains($html, 'Check the address of the source'));
        $this->assertStringNotContainsString('log of import failures', $html, 'an answer of the source is no bug to look up');
    }

    public static function sourceDetailSteps(): array
    {
        return [
            '404'       => ['http:404', true],
            '410'       => ['http:410', true],
            'address'   => ['address', true],
            'redirects' => ['redirects', true],
            'too large' => ['too_large', false],
            '100'       => ['http:100', false],
            'not XML'   => ['xml_1:25', true],
        ];
    }

    /** a source down between two tries: the open run says why, the URL with its token goes nowhere */
    public function test_waitingRun_showsWhyTheLastTryFailed(): void
    {
        self::definition();
        $id = self::start()->runId;
        \ServiceSource::$failStreams = new \AA\IO\SourceUnavailable('TRANSPORT', 'Host name not found: https://1.1.1.1/x?token=tok3n6161', 'dns');

        self::runOne();

        $html = self::page()->runsHtml(time()) . self::overview(self::page(), time());
        $this->assertStringContainsString('Last try failed:', $html);
        $this->assertStringNotContainsString('What to do:', $html, 'nothing to do yet - it tries again by itself');
        $this->assertStringContainsString('The address of the source could not be resolved (DNS).', $html);
        $this->assertStringNotContainsString('tok3n6161', $html);
        $this->assertStringNotContainsString('tok3n6161', json_encode(self::stored($id), JSON_THROW_ON_ERROR));
    }

    public function test_errorRun_refusalDetailWithoutItsUrl(): void
    {
        self::definition();
        $id = self::start()->runId;
        \ServiceSource::$failStreams = new \AA\IO\SourceRefused('SOURCE', 'HTTP 410 from https://1.1.1.1/x?token=tok3n6262', 'http:410');

        self::runOne();

        $html = self::page()->runsHtml(self::NOW) . self::overview(self::page(), self::NOW);
        $this->assertSame(Run::ERROR, self::stored($id)['state']);
        $this->assertStringContainsString('The source answered 410 Gone.', $html);
        $this->assertStringNotContainsString('tok3n6262', $html);
        $this->assertStringNotContainsString('tok3n6262', json_encode(self::stored($id), JSON_THROW_ON_ERROR));
    }

    public function test_post_startRefusedBySourceSaysItsDetail(): void
    {
        self::definition();
        \ServiceSource::$failStreams = new \AA\IO\SourceUnavailable('TRANSPORT', 'down at https://1.1.1.1/?token=tok3n6363', 'timeout');
        $page = self::page();

        $outcome = $page->handle(['action' => 'run', 'token' => self::token()], [], self::POST);
        $page->afterPost((array) $outcome);

        $this->assertSame(['refused', 'TRANSPORT', 'timeout'], $outcome);
        $html = self::page()->outcomeOnceHtml();
        $this->assertStringContainsString('The source did not answer in time.', $html);
        $this->assertStringNotContainsString('tok3n6363', $html);
    }

    public function test_runs_itemErrorsLinkToTheirList(): void
    {
        self::definition();
        $id = self::start()->runId;
        self::storedSet($id, 'state', Run::DONE);
        self::storedSet($id, 'counts', '{"read":3,"new":1,"updated":0,"skipped":0,"errors":2}');
        self::storedSet($id, 'errors', json_encode([['stream' => 's', 'job' => 'j', 'code' => 'VALIDATE', 'msg' => 'm']], JSON_THROW_ON_ERROR));
        $html = self::page()->runsHtml(self::NOW);
        $this->assertStringContainsString('<a href="#aa-import-errors-' . $id . '" data-aa-open>2</a>', $html);
        $this->assertStringContainsString('id="aa-import-errors-' . $id . '"', $html);
    }

    public function test_runs_startedShowsAge(): void
    {
        self::definition();
        $id = self::start()->runId;
        self::storedSet($id, 'started', (string) (self::NOW - 300));
        $this->assertStringContainsString('<small class="aa-import-since">5 min ago</small>', self::page()->runsHtml(self::NOW));
    }

    public function test_took_secondsBelowTenMinutes(): void
    {
        self::definition();
        $id = self::start()->runId;
        self::storedSet($id, 'started', (string) (self::NOW - 129));
        self::storedSet($id, 'state', Run::DONE);
        self::storedSet($id, 'finished', (string) self::NOW);
        $this->assertMatchesRegularExpression('~>2 min 9 s</td>~', self::page()->runsHtml(self::NOW));
        self::storedSet($id, 'finished', (string) (self::NOW - 84));
        $this->assertMatchesRegularExpression('~>45 s</td>~', self::page()->runsHtml(self::NOW));
    }

    // ------------------------------------------------------------ runs, pinned

    /** the open run is listed even when twenty newer ones are done */
    public function test_runs_openRunOutsideNewestListed(): void
    {
        self::definition();
        $open = self::start()->runId;
        self::storedSet($open, 'started', (string) (self::NOW - 100));
        self::storedSet($open, 'state', Run::ERROR);
        for ($i = 0; $i < 22; $i++) {
            self::storedSet(self::importRun(), 'started', (string) (self::NOW + $i));
        }

        $html = self::page()->runsHtml(time());

        $this->assertSame(20, substr_count($html, '<tr class="aa-import-run"'));
        $this->assertStringContainsString(date('Y-m-d H:i:s', self::NOW - 100), $html);
    }

    public function test_runs_dryRunWithoutSamples(): void
    {
        self::definition();
        $id = self::importRun();
        self::storedSet($id, 'dry', '1');

        $this->assertStringContainsString('The dry run found no item to store.', self::page()->runsHtml(time()));

        self::storedSet($id, 'state', Run::RUNNING);
        $this->assertStringNotContainsString('found no item', self::page()->runsHtml(time()), 'it may still find some');
    }

    public function test_overview_damagedLastCheck(): void
    {
        self::definition();
        self::check(new CheckResult(true, '', ''), self::NOW);
        self::storedSet(StreamState::idOf(self::DEF), 'check', '{broken');

        $this->assertStringContainsString('The stored result cannot be read.', self::overview(self::page(), time()) . self::actions(self::page(), time()));
    }

    /** the stored lists are data of the source: whatever they hold comes out as text */
    public function test_run_errorsAndSamplesNormalised(): void
    {
        $run = new Run([
            'errors'  => '[{"stream":["x"],"job":"j","code":7,"msg":null}, "loose", {"stream":"s"}]',
            'samples' => '[{"f":{"a":"b","c":["d"]},"g":3}, "loose", {"h":null}]',
        ]);

        $this->assertSame([['stream' => '', 'job' => 'j', 'code' => '7', 'msg' => ''], ['stream' => 's', 'job' => '', 'code' => '', 'msg' => '']], $run->errors());
        $this->assertSame([['f' => ['b', ''], 'g' => ['3']], ['h' => ['']]], $run->samples());
        $this->assertSame([], (new Run(['errors' => '{"a":{"stream":"s"}}', 'samples' => '{broken']))->errors());
        $this->assertSame([], (new Run(['samples' => '{"a":{"f":["x"]}}']))->samples(), 'an object is no list');
    }

    // ------------------------------------------------------------ helpers

    /** a user is logged in: the endpoints of the script tell nobody (uid '') from a user */
    private static function loggedIn(): void
    {
        $GLOBALS['auth'] = new class {
            public function getUid(): string
            {
                return '1';
            }
        };
    }

    private static function page(): DetailPage
    {
        return DetailPage::forRequest(self::SLICE, self::DEF, AuthGetUid()) ?? throw new \LogicException('No page');
    }

    private static function token(): string
    {
        return FormToken::get('import-' . self::DEF);
    }

    /** DEF over the CSV file source, its mapping copying the column key - by default its key too */
    /** @param array<string, string> $props */
    private static function csvFile(array $props = []): void
    {
        $GLOBALS['mgettext_lang'] = 'en-utf8';   // Files names the file in the charset of the language
        self::definition($props + ['source' => 'core:csvfile']);
    }

    /** Run of the waiting file from the mapping, and its steps as its result page takes them
     *  @return string the id of the run */
    private static function runStaged(): string
    {
        $page = self::page();
        $page->afterPost((array) $page->handle(['action' => 'run', 'token' => self::token()], [], self::POST, ['tab' => 'mapping']));
        $runId = (string) Run::newestIds(self::DEF)[1];
        (\AA\Import\UploadPage::forRequest(self::SLICE, AuthGetUid(), ['run' => $runId]) ?? throw new \LogicException())->resultHtml($runId, time());
        return $runId;
    }

    /** CSV staged in DEF from the tab Source, its check stepped by the page
     *  @return string the name of the waiting file */
    private static function stage(): string
    {
        $page = self::page();
        $page->afterPost((array) $page->handle(['action' => 'stage', 'token' => self::token(), 'text' => self::CSV], [], self::POST, ['tab' => 'source']));
        $page->stepStarted();
        self::page()->outcomeOnceHtml();
        return (Definition::fresh(self::DEF) ?? throw new \LogicException())->stagedFile();
    }

    /** the text of $html, entities decoded */
    private static function text(string $html): string
    {
        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5);
    }

    private static function post(string $action): string
    {
        return self::act(['action' => $action]);
    }

    /** posts $post with the token, follows the redirect: the message the GET page shows
     *  @param array<string, mixed> $post */
    private static function act(array $post): string
    {
        $page = self::page();
        return self::shown($page, $page->handle($post + ['token' => self::token()], [], self::POST));
    }

    /** @param ?array{string, string} $outcome  @return string what the page after the redirect shows */
    private static function shown(DetailPage $page, ?array $outcome): string
    {
        self::assertNotNull($outcome, 'the POST did something');
        $page->afterPost($outcome);
        return $page->outcomeOnceHtml();
    }

    private static function start(string $id = self::DEF): \AA\Import\StartResult
    {
        $r = Service::start(Definition::fresh($id) ?? throw new \LogicException('No definition'), 'run', [], 'manual', AuthGetUid());
        self::assertSame('queued', $r->code);
        return $r;
    }

    /** the id of a new run of $mode */
    private static function startMode(string $mode): string
    {
        $r = Service::start(Definition::fresh(self::DEF) ?? throw new \LogicException('No definition'), $mode, [], 'manual', AuthGetUid());
        self::assertSame('queued', $r->code);
        return $r->runId;
    }

    /** the streams of the source as the last check stored them with its catalog - their names
     *  @param list<Stream> $streams */
    private static function catalogStreams(array $streams): void
    {
        $catalog = Catalog::create(self::DEF);
        $catalog->listStreams($streams);
        $catalog->addPage(new CatalogPage([], ''), self::NOW);
        $catalog->store();
    }

    /** a stream the page can offer */
    private static function knownStream(): void
    {
        $state = StreamState::create(self::DEF);
        $state->record('s1', ['v' => '1']);
        $state->store();
    }

    private static function check(CheckResult $r, int $time): void
    {
        $state = StreamState::forDefinition(self::DEF) ?? StreamState::create(self::DEF);
        $state->recordCheck($r, $time);
        $state->store();
    }

    /** @param array<string, string> $props  a stored definition over ServiceSource */
    private static function definition(array $props = [], string $id = self::DEF, string $slice = self::SLICE): Definition
    {
        $def = new Definition();
        $def->setNew($id, $slice, 'prices ' . $id);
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

    /** @return string a done run of DEF, as Service starts it */
    private static function importRun(): string
    {
        $def = Definition::fresh(self::DEF) ?? throw new \LogicException('No definition');
        $id  = (string) DB_AA::transaction(static fn() => Run::start([
            'subject'     => self::DEF,
            'user'        => self::USER,
            'position'    => RunCursor::START,
            'mode'        => 'run',
            'snapshot'    => json_encode($def->snapshot(), JSON_THROW_ON_ERROR),
            'stream_keys' => '["s1"]',
            'trigger'     => 'manual',
        ]))->getId();
        self::storedSet($id, 'state', Run::DONE);
        TableDb::$tables['toexecute'] = [];
        return $id;
    }

    /** @return list<string> the ids of the stored import runs */
    private static function runIds(): array
    {
        $rows = array_filter(TableDb::rows('object_text'), static fn(array $r): bool => ($r['property'] === 'aa_type') && ($r['value'] === Run::class));
        return array_values(array_map(static fn(array $r): string => (string) $r['object_id'], $rows));
    }

    /** buttons() of the unfinished run: Continue and End, shown with it in the overview
     *  @return array<string, array{disabled: bool, title: string, label: string, run: string}> */
    private static function runButtons(): array
    {
        return self::buttons(self::overview(self::page(), time()));
    }

    /** @return array<string, array{disabled: bool, title: string, label: string, run: string}> the action buttons by their action */
    private static function buttons(string $html): array
    {
        $doc = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>');
        $buttons = [];
        foreach ($doc->getElementsByTagName('form') as $form) {
            $action = '';
            $run    = '';
            foreach ($form->getElementsByTagName('input') as $input) {
                if ($input->getAttribute('name') === 'action') {
                    $action = $input->getAttribute('value');
                }
                if ($input->getAttribute('name') === 'run') {
                    $run = $input->getAttribute('value');
                }
            }
            foreach ($form->getElementsByTagName('button') as $button) {
                $name = ($button->getAttribute('name') === 'action') ? $button->getAttribute('value') : $action;
                // the stream form has two buttons: the run of the stream decides
                $buttons[$name] ??= ['disabled' => $button->hasAttribute('disabled'), 'title' => $button->getAttribute('title'), 'label' => trim($button->textContent), 'run' => $run];
            }
        }
        return $buttons;
    }

    /** each disabled button of $actions says why, in its title and in text on the page
     *  @param array<string, array{disabled: bool, title: string, label: string, run: string}> $buttons
     *  @param list<string> $actions */
    private static function assertReasonShown(array $buttons, array $actions, string $html): void
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5);
        foreach ($actions as $action) {
            self::assertTrue($buttons[$action]['disabled'], $action);
            self::assertNotSame('', $buttons[$action]['title'], "$action: the reason in its title");
            self::assertStringContainsString($buttons[$action]['title'], $text, "$action: the reason in text on the page");
        }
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
