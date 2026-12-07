<?php

declare(strict_types=1);

namespace Tests\Unit\Import;

use AA\Import\Definition;
use AA\Import\Registry;
use AA\Import\Run;
use AA\Import\RunCursor;
use AA\Import\Service;
use AA\Import\UploadPage;
use AA\IO\DB\DB_AA;
use AA\IO\ImportFile;
use AA\Util\FormToken;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Central\Package\Fixtures\TableDb;
use Tests\Unit\Import\Fixtures\RunSteps;

require_once __DIR__ . '/fixtures/RunSteps.php';

/**
 * The upload section of the imports page: who gets the page, the CSV wizard or a refusal, the form
 * of the imports of the slice fed by a file, the upload - a POST with the token of the slice - and
 * the result of the run it started, shown only for an upload run of this slice the user may control.
 * Each test in its own process, as DetailPageTest: FakeSlice loads include/locsess.php.
 */
#[RunTestsInSeparateProcesses]
final class UploadPageTest extends TestCase
{
    use RunSteps {
        setUp as private stepsSetUp;
        tearDown as private stepsTearDown;
    }

    /** another import of SLICE */
    private const SIBLING = 'fedcba9876543210fedcba9876543210';
    /** an import of OTHER */
    private const FOREIGN = 'abcdefabcdefabcdefabcdefabcdef01';
    private const FILE    = 'custom:file';
    private const POST    = ['REQUEST_METHOD' => 'POST'];

    protected function setUp(): void
    {
        $this->stepsSetUp();
        session_id('test-session');
        $dir = __DIR__ . '/fixtures/upload';
        Registry::setCustomRootForTests(dirname($dir), $dir);
        Registry::sources();
        \FileSource::$maxBytes = 100;
        TableDb::$tables['module'] = [['id' => self::SLICE, 'type' => 'S'], ['id' => self::OTHER, 'type' => 'S']];
        TableDb::$answer = static fn(string $sql): ?array => str_contains($sql, 'INNER JOIN object_text as o2') ? self::namesOf($sql) : null;
        \AA::$module_id = self::SLICE;
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        \AA::$module_id = null;
        session_id('');
        array_map('unlink', glob(ImportFile::dirOf(self::SLICE) . '/' . ImportFile::PREFIX . '_*') ?: []);
        Registry::setCustomRootForTests(null);
        $this->stepsTearDown();
    }

    // ------------------------------------------------------------ route()

    public function test_route_readerOnly_isRefused(): void
    {
        self::definition();
        self::perms(PS_EDIT_SELF_ITEMS, PS_EDIT_ALL_ITEMS . PS_FEEDING);

        $this->assertSame('refuse', self::route([]));
        $this->assertSame('refuse', self::route(['upload' => '1']));
    }

    /** an editor of a slice without an import of a file gets the page - its button sets one up */
    public function test_route_editorWithoutImports_getsThePage(): void
    {
        self::definition([], self::SIBLING, self::SLICE, 'core:csvurl');
        self::definition([], self::FOREIGN, self::OTHER);
        self::perms(PS_EDIT_ALL_ITEMS, '');

        $this->assertSame('page', self::route(['upload' => '1']), 'the Import item of the item manager');
        $this->assertSame('page', self::route([]));
    }

    public function test_route_editor_sliceWithFileImporter_isPage(): void
    {
        self::definition();
        self::perms(PS_EDIT_ALL_ITEMS, '');

        $this->assertSame('page', self::route([]));
        $this->assertSame('page', self::route(['upload' => '1']));
    }

    /** who manages the imports keeps their list; the Import item still leads him to the wizard */
    public function test_route_feedingAdmin_sliceWithoutFileImporter_isPage(): void
    {
        self::perms(PS_FEEDING . PS_EDIT_ALL_ITEMS, '');

        $this->assertSame('page', self::route([]));
        $this->assertSame('csv', self::route(['upload' => '1']));
    }

    public function test_forRequest_readerOnly_isNull(): void
    {
        self::definition();
        self::perms(PS_EDIT_SELF_ITEMS, PS_EDIT_ALL_ITEMS);

        $this->assertNull(UploadPage::forRequest(self::SLICE, AuthGetUid(), []));
        $this->assertNull(UploadPage::forRequest('not-an-id', AuthGetUid(), []));
    }

    // ------------------------------------------------------------ the form

    /** an editor has no other way to the CSV wizard */
    public function test_formHtml_oneImporter_stillLinksImportCsv(): void
    {
        self::definition();
        self::perms(PS_EDIT_ALL_ITEMS, '');

        $html = self::page()->formHtml();

        $this->assertStringContainsString('se_csv_import.php', $html);
        $this->assertStringContainsString('Import CSV', $html);
        $this->assertStringContainsString('enctype="multipart/form-data"', $html);
        $this->assertStringContainsString('accept=".txt"', $html);
        $this->assertStringContainsString('Fed by a file, started', $html, 'the description of the source');
        $this->assertStringContainsString('value="' . FormToken::get('import-upload-' . self::SLICE) . '"', $html);
        $this->assertStringContainsString('value="' . self::DEF . '"', $html, 'the import the file goes to');
        $this->assertMatchesRegularExpression('/<button[^>]*class="[^"]*aa-once/', $html, 'sent once');
        $this->assertDoesNotMatchRegularExpression('~<ul class="aa-import-pick".*?se_csv_import\.php.*?</ul>~s', $html, 'the wizard is another page, not one of the imports to pick');
        $this->assertStringContainsString('the same mapping as last time', $html);
        $this->assertMatchesRegularExpression('~<a href="[^"]*se_dataimport\\.php\\?[^"]*\\bid=' . self::DEF . '"[^>]*>The runs, source and mapping of this import</a>~', $html, 'he sees what the file goes through');
        $this->assertStringNotContainsString('table below', $html, 'and so is their list');
        $this->assertStringNotContainsString('add=1', $html, 'a new import too');
    }

    /** who manages the imports gets from the form to the mapping and the past runs of the import picked */
    public function test_formHtml_manager_linksTheDetailOfTheImport(): void
    {
        self::definition();

        $this->assertMatchesRegularExpression('~<a href="[^"]*se_dataimport\.php\?[^"]*\bid=' . self::DEF . '"[^>]*>The runs, source and mapping of this import</a>~', self::page()->formHtml());
        $this->assertStringContainsString('starts by Run in the table below', self::page()->formHtml());
    }

    public function test_formHtml_twoImporters_linksEachAndImportCsv(): void
    {
        self::definition();
        self::definition([], self::SIBLING, self::SLICE, 'custom:upload', 'Agentura');

        $html = self::page(['imp' => self::DEF])->formHtml();

        $this->assertStringContainsString('imp=' . self::SIBLING, $html);
        $this->assertStringContainsString('imp=' . self::DEF, $html);
        $this->assertStringContainsString('se_csv_import.php', $html);
        $this->assertMatchesRegularExpression('/aria-current="page"[^>]*>zpravy</', $html, 'the import picked');
        $this->assertStringContainsString('accept=".txt"', $html, 'of the import picked');
        $this->assertStringNotContainsString('Fed by a file<', $html);
    }

    /** the content can be pasted instead of a file; the server decides which of the two came */
    public function test_formHtml_offersTheTextarea(): void
    {
        self::definition();

        $html = self::page()->formHtml();

        $this->assertMatchesRegularExpression('~<textarea[^>]*name="text"~', $html);
        $this->assertMatchesRegularExpression('~<label[^>]*for="aa-import-text"~', $html);
        $this->assertMatchesRegularExpression('~<input[^>]*type="file"~', $html);
        $this->assertDoesNotMatchRegularExpression('~<input[^>]*type="file"[^>]*required~', $html, 'the file is no longer the only way');
        $this->assertMatchesRegularExpression('~<textarea[^>]*name="text"~', UploadPage::formOf(self::definition(), AuthGetUid()), 'in the detail of the import too');
    }

    public function test_formHtml_escapesTheImporterName(): void
    {
        self::definition([], self::DEF, self::SLICE, self::FILE, '<b>ČTK</b> {user:password}');

        $html = self::page()->formHtml();

        $this->assertStringContainsString('&lt;b&gt;ČTK&lt;/b&gt; {user:password}', $html);
        $this->assertStringNotContainsString('<b>ČTK', $html);
    }

    /** a feeding admin without the right to edit all items has nothing to upload with */
    public function test_formHtml_noUploadRight_offersOnlyANewImport(): void
    {
        self::definition();
        self::perms(PS_FEEDING, '');

        $html = self::page()->formHtml();

        $this->assertStringNotContainsString('<form', $html);
        $this->assertStringNotContainsString('se_csv_import.php', $html);
        $this->assertMatchesRegularExpression('~<a href="[^"]*se_dataimports\.php\?[^"]*add=1"[^>]*>Add import</a>~', $html, 'who manages the imports adds one');
    }

    /** whoever edits all items sets up an import of a CSV file of their own: a POST with the token of the slice, sent once */
    public function test_formHtml_offersNewCsvImport(): void
    {
        self::perms(PS_EDIT_ALL_ITEMS, '');

        $html = self::page()->formHtml();

        $this->assertMatchesRegularExpression('~<form method="post" action="[^"]*se_dataimports\\.php\\?[^"]*change_id=' . self::SLICE . '[^"]*"[^>]*>(?:(?!</form>).)*name="token" value="' . self::token() . '"(?:(?!</form>).)*name="action" value="add_csv"(?:(?!</form>).)*<button[^>]*class="[^"]*aa-once[^"]*"[^>]*>New CSV import</button>~s', $html);
        self::perms(PS_FEEDING . PS_EDIT_ALL_ITEMS, '');
        $this->assertStringContainsString('value="add_csv"', self::page()->formHtml(), 'who manages the imports too');
        self::perms(PS_FEEDING, '');
        $this->assertStringNotContainsString('add_csv', self::page()->formHtml(), 'not without the right to upload');
    }

    public function test_picked_idOfAnotherSlice_fallsBackToTheFirst(): void
    {
        self::definition();
        self::definition([], self::SIBLING, self::SLICE, 'custom:upload', 'Agentura');
        self::definition([], self::FOREIGN, self::OTHER);
        self::definition([], '2123456789abcdef0123456789abcdef', self::SLICE, 'core:csvurl', 'Aaa csv');

        $this->assertSame(self::SIBLING, self::page(['imp' => self::FOREIGN])->picked()?->getId());
        $this->assertSame(self::SIBLING, self::page(['imp' => '2123456789abcdef0123456789abcdef'])->picked()?->getId(), 'not fed by a file');
        $this->assertSame(self::SIBLING, self::page(['imp' => [self::DEF]])->picked()?->getId());
        $this->assertSame(self::DEF, self::page(['imp' => self::DEF])->picked()?->getId());
        $this->assertSame(['Agentura', 'zpravy'], array_map(static fn(Definition $d): string => (string) $d->getName(), self::page()->importers()));
    }

    // ------------------------------------------------------------ handle()

    public function test_handle_badToken_isExpired(): void
    {
        self::definition();
        $page = self::page();

        foreach (['none' => [], 'wrong' => ['token' => 'x'], 'of another slice' => ['token' => FormToken::get('import-upload-' . self::OTHER)], 'of the import detail' => ['token' => FormToken::get('import-' . self::DEF)], 'array' => ['token' => [self::token()]]] as $case => $token) {
            $this->assertSame(['expired', ''], $page->handle(['action' => 'upload', 'imp' => self::DEF] + $token, ['file' => self::file()], self::POST), $case);
        }
        $this->assertNull($page->handle(self::post(), ['file' => self::file()], ['REQUEST_METHOD' => 'GET']), 'a GET');
        $this->assertNull($page->handle(['token' => self::token()], ['file' => self::file()], self::POST), 'no action');
        $this->assertSame([], self::runIds());
    }

    /** a new import of a CSV file opens on its source, the first thing it needs */
    public function test_handle_addCsv_redirectsToTheSourceTab(): void
    {
        self::perms(PS_EDIT_ALL_ITEMS, '');
        $page = self::page();

        $outcome = $page->handle(['action' => 'add_csv', 'token' => self::token()], [], self::POST);

        $this->assertSame('added', $outcome[0] ?? null);
        $def = Definition::fresh((string) $outcome[1]) ?? throw new \LogicException('not stored');
        $this->assertSame([self::SLICE, 'core:csvfile'], [strtolower((string) $def->getOwnerId()), $def->sourceType()]);
        $url = $page->afterPost($outcome);
        $this->assertMatchesRegularExpression('~se_dataimport\\.php\\?.*\\bid=' . $def->getId() . '\\b~', $url);
        $this->assertStringContainsString('tab=source', $url);
        $this->assertSame('', self::page()->outcomeOnceHtml(), 'its page says the rest');
        $this->assertSame([], self::runIds());
    }

    public function test_handle_addCsv_needsTheToken(): void
    {
        self::perms(PS_EDIT_ALL_ITEMS, '');
        $page = self::page();

        foreach (['none' => [], 'wrong' => ['token' => 'x'], 'of the import detail' => ['token' => FormToken::get('import-' . self::DEF)], 'of another slice' => ['token' => FormToken::get('import-upload-' . self::OTHER)]] as $case => $token) {
            $this->assertSame(['expired', ''], $page->handle(['action' => 'add_csv'] + $token, [], self::POST), $case);
        }
        $this->assertNull($page->handle(['action' => 'add_csv', 'token' => self::token()], [], ['REQUEST_METHOD' => 'GET']), 'a GET');
        self::perms(PS_FEEDING, '');
        $this->assertSame(['refused', 'FORBIDDEN'], self::page()->handle(['action' => 'add_csv', 'token' => self::token()], [], self::POST), 'not without the right to upload');
        $this->assertSame([], array_filter(TableDb::rows('object_text'), static fn(array $r): bool => ($r['property'] === 'aa_type') && ($r['value'] === Definition::class)));
    }

    public function test_handle_readerOnly_isRefused(): void
    {
        self::definition();
        $page = self::page();
        self::perms(PS_EDIT_SELF_ITEMS, PS_EDIT_ALL_ITEMS);

        $outcome = $page->handle(self::post(), ['file' => self::file()], self::POST);

        $this->assertSame(['refused', 'FORBIDDEN'], $outcome);
        $this->assertSame([], self::runIds());
        $this->assertStringContainsString('You do not have permissions to import into this slice', self::shown($page, $outcome));
    }

    public function test_handle_definitionOfAnotherSlice_isRefused(): void
    {
        self::definition();
        self::definition([], self::FOREIGN, self::OTHER);
        self::definition([], self::SIBLING, self::SLICE, 'core:csvurl');
        $page = self::page();

        foreach (['of another slice' => self::FOREIGN, 'not fed by a file' => self::SIBLING, 'unknown' => 'ffffffffffffffffffffffffffffffff', 'name' => 'zpravy', 'none' => null] as $case => $imp) {
            $this->assertSame(['gone', ''], $page->handle(['imp' => $imp] + self::post(), ['file' => self::file()], self::POST), $case);
        }
        $this->assertSame([], self::runIds());
    }

    /** the refusal of the start, once, on the page the redirect leads to */
    public function test_handle_refusedStart_carriesTheReason(): void
    {
        self::definition();
        $page = self::page();

        $outcome = $page->handle(self::post(), ['file' => self::file(['error' => UPLOAD_ERR_PARTIAL])], self::POST);

        $this->assertSame(['refused', 'UPLOAD'], $outcome);
        $this->assertSame(['refused', 'UPLOAD'], $page->handle(self::post(), [], self::POST), 'no file at all');
        $this->assertSame(['refused', 'UPLOAD', 'max:' . \FileSource::$maxBytes], $page->handle([], [], self::POST + ['CONTENT_LENGTH' => '90000000']), 'larger than PHP takes');
        $this->assertNull($page->handle([], [], self::POST), 'an empty POST');
        $url = $page->afterPost($outcome);
        $this->assertStringContainsString('se_dataimports.php', $url);
        $this->assertStringContainsString('imp=' . self::DEF, $url);
        $this->assertStringContainsString('The file or the pasted text did not arrive whole or is empty.', $page->outcomeOnceHtml());
        $this->assertSame('', $page->outcomeOnceHtml(), 'once');
        $this->assertSame([], self::runIds());
    }

    /** pasted text is sent like a file: only with the token of the slice */
    public function test_handle_textPost_needsTheToken(): void
    {
        self::definition();
        self::perms(PS_EDIT_ALL_ITEMS, '');
        $GLOBALS['mgettext_lang'] ??= 'en-utf8';   // Files names the file in the charset of the language
        $noFile = ['file' => self::file(['error' => UPLOAD_ERR_NO_FILE, 'size' => 0, 'tmp_name' => ''])];
        $page   = self::page();

        $this->assertSame(['expired', ''], $page->handle(['action' => 'upload', 'imp' => self::DEF, 'token' => 'x', 'text' => 'a;b'], $noFile, self::POST));
        $this->assertSame([], self::runIds());

        $outcome = $page->handle(self::post() + ['text' => 'a;b'], $noFile, self::POST);

        $this->assertSame('queued', $outcome[0]);
        $this->assertSame([$outcome[1]], self::runIds());
        $this->assertSame(['refused', 'UPLOAD'], $page->handle(self::post() + ['text' => ['a;b']], [], self::POST), 'not a text');
    }

    /** a body over post_max_size arrives as an empty POST - too large, not an expired form */
    public function test_handle_textOverPostMaxSize_saysTooBig(): void
    {
        self::definition();
        $page = self::page();

        $outcome = $page->handle([], [], self::POST + ['CONTENT_LENGTH' => '90000000']);

        $this->assertSame(['refused', 'UPLOAD', 'max:100'], $outcome);
        $shown = self::shown($page, $outcome);
        $this->assertStringContainsString('The file or the pasted text is too large: the import takes at most 100 bytes.', $shown);
        $this->assertStringNotContainsString('not both', $shown, 'PHP dropped the body: nothing tells what came');
        $this->assertStringNotContainsString('expired', $shown);
        $this->assertStringContainsString('not both', self::shown($page, ['refused', 'UPLOAD', 'both']));
        $this->assertStringContainsString('at most 5 MB', self::shown($page, ['refused', 'UPLOAD', 'max:' . (5 * 1024 * 1024)]));
    }

    /** only a file PHP received in the request is taken */
    public function test_handle_fileNotUploadedInTheRequest_isRefused(): void
    {
        self::definition();
        self::perms(PS_EDIT_ALL_ITEMS, '');
        $GLOBALS['mgettext_lang'] ??= 'en-utf8';   // Files names the file in the charset of the language

        $this->assertSame(['refused', 'UPLOAD'], self::page()->handle(self::post(), ['file' => self::file()], self::POST));
        $this->assertSame([], self::runIds());
    }

    /** the redirect shows the run; its step runs from the page */
    public function test_afterPost_queuedRun_showsItAndItsStepRunsFromThePage(): void
    {
        self::definition();
        self::perms(PS_EDIT_ALL_ITEMS, '');
        $runId = self::upload();
        $page  = self::page();

        $this->assertStringContainsString('run=' . $runId, $page->afterPost(['queued', $runId]));
        $this->assertSame('', $page->outcomeOnceHtml(), 'nothing kept for the page after it');
        $this->assertSame(Run::UPLOAD, self::stored($runId)['trigger']);
        $page->resultHtml($runId, time());
        $this->assertSame(Run::DONE, self::stored($runId)['state'], 'its one step ran from the page');
    }

    /** a step at work keeps the next file out; the editor may look at that run, never be told to Continue or End it */
    public function test_handle_busy_linksTheRunInTheWay(): void
    {
        self::definition();
        self::perms(PS_EDIT_ALL_ITEMS, '');
        $runId = self::upload();
        self::storedSet($runId, 'state', Run::ERROR);
        self::storedSet($runId, 'lease', (string) (time() + 600));
        self::storedSet($runId, 'lease_tok', 'working');
        $page = self::page();

        $html = self::shown($page, ['busy', Run::ERROR, $runId]);

        $this->assertStringContainsString('The next upload replaces it', $html);
        $this->assertStringNotContainsString('Continue', $html);
        $this->assertStringNotContainsString('planned', $html);
        $this->assertStringContainsString('run=' . $runId, $html);
        $this->assertStringNotContainsString('run=', self::shown($page, ['busy', Run::ERROR, 'ffffffffffffffffffffffffffffffff']), 'no run he may see');
    }

    // ------------------------------------------------------------ resultHtml()

    /** another slice, an unknown or malformed id - one answer */
    public function test_resultHtml_runOfAnotherSlice_isNull(): void
    {
        self::definition();
        $runId = self::upload();
        self::perms(PS_FEEDING . PS_EDIT_ALL_ITEMS, PS_FEEDING . PS_EDIT_ALL_ITEMS);
        $page = UploadPage::forRequest(self::OTHER, AuthGetUid(), []) ?? throw new \LogicException('no page');

        $this->assertNull($page->resultHtml($runId, time()));
        foreach (['unknown' => 'ffffffffffffffffffffffffffffffff', 'upper' => strtoupper($runId), 'empty' => ''] as $case => $id) {
            $this->assertNull(self::page()->resultHtml($id, time()), $case);
        }
        $this->assertNotNull(self::page()->resultHtml($runId, time()), 'on the page of its slice');
    }

    /** a run started by hand is the import detail's, not this page's */
    public function test_resultHtml_manualRun_isNull(): void
    {
        $def   = self::definition();
        $runId = (string) DB_AA::transaction(static fn() => Run::start([
            'subject'     => self::DEF,
            'user'        => AuthGetUid(),
            'position'    => RunCursor::START,
            'mode'        => 'run',
            'snapshot'    => json_encode($def->snapshot(), JSON_THROW_ON_ERROR),
            'stream_keys' => '["file"]',
            'trigger'     => 'manual',
        ]))->getId();

        $this->assertTrue(Run::get($runId)?->mayControl(AuthGetUid()), 'he may control it');
        $this->assertNull(self::page()->resultHtml($runId, time()));
    }

    public function test_resultHtml_runTheUserMayNotControl_isNull(): void
    {
        self::definition();
        $runId = self::upload();
        $page  = self::page();
        self::perms(PS_EDIT_SELF_ITEMS, '');

        $this->assertNull($page->resultHtml($runId, time()));
    }

    public function test_resultHtml_doneRun_showsCountsAndTheHoldingBinLink(): void
    {
        self::definition();
        $runId = self::upload();
        self::storedSet($runId, 'state', Run::DONE);
        self::storedSet($runId, 'counts', '{"read":17,"new":9,"updated":2,"same":1,"skipped":5,"errors":0}');
        $page = self::page();

        $html = $page->resultHtml($runId, time()) ?? '';

        $this->assertStringContainsString('Finished', $html);
        foreach (['Read' => 17, 'New items' => 9, 'Updated' => 2, 'Unchanged' => 1, 'Skipped' => 5, 'Item errors' => 0] as $label => $count) {
            $this->assertMatchesRegularExpression('~<dt>' . $label . '</dt><dd>' . $count . '</dd>~', $html, $label);
        }
        $this->assertStringContainsString('Open the item manager', $html, 'no list of its items tells their bin');
        $this->assertStringNotContainsString('Tab', $html);
        $this->assertMatchesRegularExpression('~href="[^"]*se_dataimports\.php[^"]*imp=' . self::DEF . '~', $html, 'another file');
        $this->assertNull($page->refreshAfter(), 'nothing goes on');
        $this->assertStringContainsString('aa-import-chip" data-kind="ok"', $html, 'the outcome as a chip');
        $this->assertMatchesRegularExpression('~<dt>Took</dt><dd>[^<]+</dd>~', $html);
        $this->assertSame('Import: zpravy', $page->title(), 'the name of the import');
    }

    /** the items the run stored, as the detail of the import lists them */
    public function test_resultHtml_finishedRun_listsItsItems(): void
    {
        self::definition();
        $runId = self::upload();
        self::storedSet($runId, 'state', Run::DONE);
        self::storedSet($runId, 'counts', '{"read":3,"new":2,"updated":1}');

        $html = self::page()->resultHtml($runId, time()) ?? '';

        $this->assertStringContainsString('id="aa-import-items-' . $runId . '"><summary>Items of the run (3)</summary>', $html);
        $this->assertStringContainsString('The slice keeps no history of its items', $html);
    }

    /** the link leads to the bin the items of the run are in; to the manager as it is when they are in more */
    public function test_resultHtml_linksTheBinOfTheItems(): void
    {
        self::definition();
        $runId = self::upload();
        self::storedSet($runId, 'state', Run::DONE);
        self::storedSet($runId, 'counts', '{"read":2,"new":1,"updated":1}');
        \AA_Slice::getModule(self::SLICE)->historylog = '';
        [$a, $b] = ['ab000000000000000000000000000001', 'ab000000000000000000000000000002'];
        self::logStored($runId, $a, 'ITEM_NEW');
        self::logStored($runId, $b, 'ITEM_UPD');

        foreach (['active' => [1, 1, 'Tab1a=1', 'Open the active items'], 'holding' => [2, 2, 'Tab2=1', 'Open the holding bin'], 'trash' => [3, 3, 'Tab3=1', 'Open the trash'], 'mixed' => [1, 2, '', 'Open the item manager']] as $case => [$binA, $binB, $tab, $label]) {
            \AA_Items::singleton()->_store(self::item($a, $binA));
            \AA_Items::singleton()->_store(self::item($b, $binB));

            $html = self::page()->resultHtml($runId, time()) ?? '';

            $this->assertMatchesRegularExpression('~<a class="btn" href="[^"]*index\.php\?[^"]*' . preg_quote($tab, '~') . '[^"]*">' . $label . '</a>~', $html, $case);
            if ($tab === '') {
                $this->assertStringNotContainsString('Tab', $html, $case);
            }
        }
    }

    /** the items whose bins choose the link are read at once, not one by one - also the ones deleted since */
    public function test_resultHtml_binOfTheItems_readInOneQuery(): void
    {
        self::definition();
        $runId = self::upload();
        self::storedSet($runId, 'state', Run::DONE);
        self::storedSet($runId, 'counts', '{"read":3,"new":3}');
        \AA_Slice::getModule(self::SLICE)->historylog = '';
        foreach (['ab000000000000000000000000000001', 'ab000000000000000000000000000002', 'ab000000000000000000000000000003'] as $id) {
            self::logStored($runId, $id, 'ITEM_NEW');
        }
        $before = count(TableDb::$log);

        self::page()->resultHtml($runId, time());

        $reads = array_filter(array_slice(TableDb::$log, $before), static fn(string $sql): bool => (bool) preg_match('~FROM\s+`?item`?\b~i', $sql));
        $this->assertSame([], array_values(array_filter($reads, static fn(string $sql): bool => str_contains($sql, 'item.id ='))), 'none one by one');
        $this->assertLessThanOrEqual(2, count($reads), 'the list of the items and the link: ' . implode("\n", $reads));
    }

    /** the chip holds the outcome word only; what came after stands beside it, where it may wrap */
    public function test_resultHtml_failedThenReplaced_saysSoBesideTheChip(): void
    {
        self::definition();
        $runId = self::upload();
        self::storedSet($runId, 'state', Run::ENDED);
        self::storedSet($runId, 'error_code', 'FILE');
        self::storedSet($runId, 'progress', '{"note":"UPLOAD_START"}');

        $html = self::page()->resultHtml($runId, time()) ?? '';

        $this->assertMatchesRegularExpression('~data-kind="bad">.*Stopped by an error</span> <span>then ended - a new file was uploaded</span>~', $html);
    }

    public function test_title_ofTheForm_isPlain_andTheImportNameIsEscaped(): void
    {
        self::definition([], self::DEF, self::SLICE, self::FILE, '<b>ČTK</b>');
        $page = self::page();
        $this->assertSame('Import', $page->title());

        $runId = self::upload();
        self::storedSet($runId, 'state', Run::DONE);
        $page->resultHtml($runId, time());

        $this->assertSame('Import: &lt;b&gt;ČTK&lt;/b&gt;', $page->title());
    }

    public function test_resultHtml_itemErrors_areEscaped(): void
    {
        self::definition();
        $runId = self::upload();
        self::storedSet($runId, 'state', Run::DONE);
        self::storedSet($runId, 'counts', '{"read":2,"new":1,"errors":1}');
        self::storedSet($runId, 'errors', json_encode([['stream' => 'file', 'job' => '<i>j</i>', 'code' => 'VALIDATE', 'msg' => 'Bad <script>x</script> {user:password}']], JSON_THROW_ON_ERROR));

        $html = self::page()->resultHtml($runId, time()) ?? '';

        $this->assertStringContainsString('Finished with item errors', $html);
        $this->assertStringContainsString('Bad &lt;script&gt;x&lt;/script&gt; {user:password}', $html);
        $this->assertStringContainsString('&lt;i&gt;j&lt;/i&gt;', $html);
        $this->assertStringNotContainsString('<script>x', $html);
    }

    /** a run that goes on: the page looks again in the seconds pageLook() names */
    public function test_resultHtml_runningRun_asksToRefresh(): void
    {
        self::definition();
        $runId = self::upload();
        // its next step is not due yet: nothing runs, the page only waits for it
        foreach (TableDb::$tables['toexecute'] as $i => $row) {
            TableDb::$tables['toexecute'][$i]['execute_after'] = time() + 5;
        }
        $page = self::page();

        $html = $page->resultHtml($runId, time()) ?? '';

        $this->assertSame(Run::RUNNING, self::stored($runId)['state']);
        $this->assertStringContainsString('Queued', $html);
        $refresh = $page->refreshAfter();
        $this->assertNotNull($refresh);
        $this->assertGreaterThanOrEqual(1, $refresh);
        $this->assertLessThanOrEqual(Run::LOOK_AGAIN, $refresh);
    }

    // ------------------------------------------------------------ helpers

    /** @param array<string, mixed> $get */
    private static function page(array $get = []): UploadPage
    {
        return UploadPage::forRequest(self::SLICE, AuthGetUid(), $get) ?? throw new \LogicException('no page');
    }

    /** an import of $slice fed by a file, stored
     *  @param array<string, string> $props */
    private static function definition(array $props = [], string $id = self::DEF, string $slice = self::SLICE, string $source = self::FILE, string $name = 'zpravy'): Definition
    {
        $def = new Definition();
        $def->setNew($id, $slice, $name);
        $props += [
            'source'     => $source,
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

    /** a run of DEF started by an uploaded file, as the page starts one once the file is stored - PHP moves no file a test hands it */
    private static function upload(): string
    {
        $name = ImportFile::newName();
        file_put_contents(ImportFile::dirOf(self::SLICE) . '/' . $name, 'a;b');
        $r = Service::startStored(Definition::fresh(self::DEF) ?? throw new \LogicException('no import'), $name, AuthGetUid());
        self::assertSame('queued', $r->code);
        return $r->runId;
    }

    /** what the page does for the logged-in user on SLICE
     *  @param array<mixed> $get */
    private static function route(array $get): string
    {
        return UploadPage::forRequest(self::SLICE, AuthGetUid(), $get)?->route() ?? 'refuse';
    }

    /** @param array<string, mixed> $set  @return array<string, mixed> an entry of $_FILES */
    private static function file(array $set = []): array
    {
        return $set + ['name' => '<b>zpravy</b>.txt', 'type' => 'text/plain', 'tmp_name' => '/tmp/php-upload', 'error' => UPLOAD_ERR_OK, 'size' => 3];
    }

    private static function token(): string
    {
        return FormToken::get('import-upload-' . self::SLICE);
    }

    /** @return array<string, mixed> the POST of the form */
    private static function post(): array
    {
        return ['action' => 'upload', 'imp' => self::DEF, 'token' => self::token()];
    }

    /** what the page after the redirect shows of $outcome
     *  @param array{0: string, 1: string, 2?: string} $outcome */
    private static function shown(UploadPage $page, array $outcome): string
    {
        $page->afterPost($outcome);
        return $page->outcomeOnceHtml();
    }

    /** the log row ItemContent::storeItem() writes for an item run $id stored */
    private static function logStored(string $id, string $item, string $type): void
    {
        TableDb::$tables['log'][] = [
            'id' => count(TableDb::$tables['log'] ?? []) + 1, 'time' => (int) (self::stored($id)['started'] ?? time()) + 1, 'user' => self::USER, 'type' => $type,
            'selector' => (new \AA_Logentry_Qa(['ident' => $item, 'module' => self::SLICE, 'ip' => '127.0.0.1', 'uri' => 'http/x']))->serializeToString(true),
            'params' => (new \AA_Logentry_Iu(['mode' => 'update/insert', 'flags' => '', 'context' => 'import:' . $id]))->serializeToString(),
        ];
    }

    /** an item of SLICE in bin $status (1 = active: published, not expired) */
    private static function item(string $id, int $status): \AA_Item
    {
        $values = [
            'short_id........' => hexdec(substr($id, -4)),
            'unpacked_id.....' => $id,
            'u_slice_id......' => self::SLICE,
            'headline........' => 'Item ' . $id,
            'status_code.....' => $status,
            'publish_date....' => time() - 3600,
            'expiry_date.....' => time() + 3600,
        ];
        return new \AA_Item(array_map(static fn($v): array => [['value' => $v, 'flag' => 0]], $values), ['_#HEADLINE' => ['fce' => 'f_h', 'param' => 'headline........', 'hlp' => '']]);
    }

    /** @return list<string> the ids of the stored runs */
    private static function runIds(): array
    {
        $ids = [];
        foreach (TableDb::rows('object_text') as $row) {
            if (($row['property'] === 'aa_type') && ($row['value'] === Run::class)) {
                $ids[] = (string) $row['object_id'];
            }
        }
        return $ids;
    }

    /** AA_Object::getNameArray() over TableDb, which takes no such join: id => name of the definitions of the slice the SQL names
     *  @return list<array{object_id: string, value: string}> */
    private static function namesOf(string $sql): array
    {
        $objects = [];
        foreach (TableDb::rows('object_text') as $row) {
            $objects[(string) $row['object_id']][(string) $row['property']] = (string) $row['value'];
        }
        $names = [];
        foreach ($objects as $id => $o) {
            if ((($o['aa_type'] ?? '') === Definition::class) && str_contains($sql, "'" . ($o['aa_owner'] ?? '') . "'")) {
                $names[] = ['object_id' => $id, 'value' => $o['aa_name'] ?? ''];
            }
        }
        return $names;
    }
}
