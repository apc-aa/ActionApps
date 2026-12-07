<?php

declare(strict_types=1);

namespace AA\Import;

use AA\Api\JsonResponse;
use AA\Import\Source\CsvSettings;
use AA\Http\TransportException;
use AA\IO\ImportFile;
use AA\IO\SourceFailure;
use AA\IO\SourceRefused;
use AA\Later\BatchFailed;
use AA\Later\LogCleanup;
use AA\Later\Toexecute;
use AA\Util\Adminlink;
use AA\Util\FormToken;
use AA\Util\Langs;
use AA_Items;
use AA_Plannedtask;
use AA_Slice;
use zids;
use Throwable;

/**
 * The detail of one import definition (admin/se_dataimport.php): an overview, the actions, the
 * last runs and the state of the streams; the catalog is DetailCatalog's, the settings of the source
 * and the mapping are DetailConfig's. Every action is a POST with the token of this import, done
 * through Service and answered by a redirect to the GET page, which shows its outcome once - a
 * reload never repeats it. A GET only reads. Whatever came from the source - errors, samples, check
 * messages, stream keys and versions - is text: it goes out through safe() and never through {...}
 * or unalias.
 */
final class DetailPage
{
    /** the runs the page lists */
    public const RUNS_SHOWN = 20;

    /** streams or catalog entries listed on one page */
    public const PAGE_SIZE = 50;

    /** where the streams section starts, for a link back to it */
    public const STREAMS_ANCHOR = '#aa-import-streams';

    /** the tabs of the page (?tab=), the first one the default: how it runs, where from, what into */
    public const TABS = ['status', 'source', 'mapping'];

    /** $_SESSION key of the outcome of the last action, per import, until its page shows it */
    private const FLASH = 'aa_dataimport_outcome';

    /** $_SESSION key of a post of the mapping form the form shows again, with its outcome, per import, until its page shows them */
    private const POSTED = 'aa_dataimport_mapping_post';

    /** the actions that start a run: action => mode, options of Service::start() */
    private const STARTS = [
        'run'      => ['run', []],
        'changed'  => ['changed', []],
        'check'    => ['check', []],
        'dry'      => ['run', ['dry' => true]],
        'stream'   => ['run', []],
        'baseline' => ['baseline', []],
    ];

    /** an open run no step has worked on for long (BatchRun::isStuck()) - a page's own code, no state */
    private const HANGING = 'HANGING';

    /** an id of the request: 32 lower-case hex */
    public const ID = '/^[0-9a-f]{32}\z/';

    /** @var ?list<Run> newest first, read once per page */
    private ?array $runs = null;

    /** @var ?array{0: ?Run, 1: ?Run, 2: array{all: int, imports: int, dry: int, checks: int}} Run::overviewOf(), read once per page */
    private ?array $overview = null;

    /** read once per page; false = not read yet */
    private StreamState|false|null $state = false;

    /** @var ?array<string, string> stream key => its name, read once per page */
    private ?array $names = null;

    /** the catalog record, read once per page for all its parts; false = not read yet */
    private Catalog|false|null $catalogRecord = false;

    /** @var list<string>|null|false the mapping problems; null = the mapping cannot be read, false = not read yet */
    private array|false|null $problems = false;

    /** @var list<string>|null|false Definition::setUpLacks() of the stored settings, read once per page; false = not read yet */
    private array|false|null $lacks = false;

    /** Definition::setUpLacks() gives the source's words with it */
    private string $refusal = '';

    /** @var array<string, int> run id => Run::queuedUntil(), read once per page */
    private array $queuedUntil = [];

    /** the source a refused save picked, so the page after the redirect shows its form again */
    private ?string $picked = null;

    /** @var array<string, string> further parameters of the page an action returns to */
    private array $back = [];

    /** the section of the page an action returns to */
    private string $anchor = '';

    /** @var ?array{why: string, goesOn: bool, where: string, run: string, dry: string} mappingBlock(), read once per page */
    private ?array $mappingBlock = null;

    /** the check of the source the action started: its step runs in this request (stepStarted()) */
    private ?string $started = null;

    /** an import of the file waiting for the import: the page after the action is its result page, which takes its steps */
    private ?string $result = null;

    /** @var ?list<string> masked(), once known */
    private ?array $masked = null;

    /** @var ?array<string, mixed> the outcome (FLASH) and the post of the mapping form (POSTED) the session held for this page, taken out
     *  before a step closes the session (takeSession()); null = still in the session */
    private ?array $fromSession = null;

    /** seconds till the page looks again at the run it steps (lookOpen()); null = it steps none */
    private ?int $refresh = null;

    /** what an editor without the feeding right does with an import of a file: uploads, sets up, runs it
     *  - Service decides whether he may change this one */
    private const EDITOR_ACTIONS = ['stage', 'dry', 'run', 'resume', 'end', 'mapping', 'settings', 'basics'];

    /** seconds stepStarted() goes on taking the steps that are due at once */
    private const LOOK_SECONDS = 20;

    /** @var ?array{post: array<string, mixed>, outcome: array{0: string, 1: string, 2?: string}} a post of the mapping form shown again, with
     *       its outcome, for the page after the redirect */
    private ?array $posted = null;

    private function __construct(private readonly Definition $def, private readonly string $uid) {}

    /**
     * The page of import $id of $slice for user $uid. null when there is no such import of the slice
     * - one of another slice is no different - or the user may not open it (mayOpen()).
     */
    public static function forRequest(string $slice, mixed $id, string $uid): ?self
    {
        if (!is_string($id) || (preg_match(self::ID, $id) !== 1) || (!Definition::mayImportInto($uid, $slice) && !Definition::mayUpload($uid, $slice))) {
            return null;
        }
        $def = Definition::byNameOrId($slice, $id);
        return (($def === null) || !self::mayOpen($def, $uid)) ? null : new self($def, $uid);
    }

    /** Whether $uid opens the page of import $def: whoever imports into its slice; an editor of all its
     *  items an import of an uploaded file - he uploads into it, and maybe sets it up (manageRefusal()). */
    public static function mayOpen(Definition $def, string $uid): bool
    {
        $slice = strtolower((string) $def->getOwnerId());
        return Definition::mayImportInto($uid, $slice) || (Definition::mayUpload($uid, $slice) && Definition::sourceUploadable($def->sourceType()));
    }

    /** the frame of the page (AA_Adminpageutil): the settings of the slice for whoever imports into it,
     *  else the item manager, where the Import item led the editor to his imports
     *  @return array{0: string, 1: string} */
    public function frame(): array
    {
        return Definition::mayImportInto($this->uid, $this->slice()) ? ['sliceadmin', 'dataimports'] : ['itemmanager', 'CSVimport'];
    }

    /**
     * The progress of run $runId of import $id of $slice for the script of the page, as JSON:
     * liveFacts(). Not logged in = 401 - a page left open overnight must learn its session is gone,
     * not get the login form; a run the user may not see = 403, the same for a run of another import
     * or slice as for none. Reads only.
     * @param string $uid '' = nobody is logged in
     */
    public static function progressJson(mixed $slice, mixed $id, mixed $runId, string $uid): JsonResponse
    {
        if ($uid === '') {
            return self::loggedOut();
        }
        $page  = self::ofRequest($slice, $id, $uid);
        $run   = $page?->runOfThis($runId);
        $facts = (($page === null) || ($run === null)) ? null : $page->liveFacts($run, Run::clock());
        return ($facts === null) ? self::refused() : JsonResponse::ok($facts);
    }

    /**
     * The sections the script of the page replaces while a run goes on (html()), with the same rights
     * as the page; never the outcome of an action, which its own page shows once. Reads only.
     * @param string $uid '' = nobody is logged in
     * @param ?\Closure(string): void $prepare sets up the rendering for the slice, once the user may see it
     * @param mixed $tab the tab the asking page shows
     * @return JsonResponse|string the refusal, or the HTML
     */
    public static function sectionsAnswer(mixed $slice, mixed $id, string $uid, int $now, ?\Closure $prepare = null, mixed $tab = null): JsonResponse|string
    {
        if ($uid === '') {
            return self::loggedOut();
        }
        $page = self::ofRequest($slice, $id, $uid);
        if ($page === null) {
            return self::refused();
        }
        if ($prepare !== null) {
            $prepare($page->slice());
        }
        return $page->html($now, $tab);
    }

    /** forRequest() of a slice id from the request */
    private static function ofRequest(mixed $slice, mixed $id, string $uid): ?self
    {
        return (is_string($slice) && (preg_match(self::ID, $slice) === 1)) ? self::forRequest($slice, $id, $uid) : null;
    }

    private static function loggedOut(): JsonResponse
    {
        return JsonResponse::error(401, 'LOGIN');
    }

    /** the one answer to whatever may not be seen */
    public static function refused(): JsonResponse
    {
        return JsonResponse::error(403, 'FORBIDDEN');
    }

    /** the token of the forms of import $id - a token of another import's page does not work here */
    public static function tokenPurpose(string $id): string
    {
        return 'import-' . $id;
    }

    public function definition(): Definition
    {
        return $this->def;
    }

    /**
     * Does the action a POST asks for. The caller then redirects (afterPost()) before the page reads
     * anything. A GET, or a POST without an action, does nothing.
     * @param array<mixed> $post   $_POST
     * @param array<mixed> $files  $_FILES: the file the tab Source uploads
     * @param array<mixed> $server $_SERVER
     * @param array<mixed> $get    $_GET: the tab the form was on, where its answer returns
     * @return ?array{0: string, 1: string, 2?: string} the outcome - a code of outcomeHtml(), a reason code and maybe the detail of a
     *         refusal of the source or its words on refused settings; null = nothing asked
     */
    public function handle(array $post, array $files, array $server, array $get = []): ?array
    {
        if (($server['REQUEST_METHOD'] ?? '') !== 'POST') {
            return null;
        }
        // the forms name their tab; an address without one opens the tab it came from
        $this->back = in_array($get['tab'] ?? null, self::TABS, true) ? ['tab' => $get['tab']] : [];
        // a body over post_max_size arrives as nothing at all - its token too
        if (($post === []) && ($files === []) && ((int) ($server['CONTENT_LENGTH'] ?? 0) > 0)) {
            return ['upload_refused', 'UPLOAD', 'max:' . Service::uploadLimit($this->def)];
        }
        if (!isset($post['action'])) {
            return null;
        }
        $id    = $this->id();
        $token = $post['token'] ?? '';
        if (!FormToken::checkPost(self::tokenPurpose($id), is_string($token) ? $token : '', $server)) {
            return ['expired', ''];
        }
        $action = $post['action'];
        if (!self::mayOpen($this->def, $this->uid) || (!Definition::mayImportInto($this->uid, $this->slice()) && !in_array($action, self::EDITOR_ACTIONS, true))) {
            return ['refused', 'FORBIDDEN'];
        }
        try {
            return match (true) {
                !is_string($action)          => ['no_action', ''],
                isset(self::STARTS[$action]) => $this->start($action, $post),
                $action === 'resume'         => $this->resume($post['run'] ?? null),
                $action === 'end'            => $this->end($post['run'] ?? null),
                $action === 'reset_mapping'  => $this->config()->resetMapping(),
                $action === 'mapping'        => $this->changeMapping($post),
                $action === 'settings'       => $this->changeSettings($post),
                $action === 'basics'         => $this->changeBasics($post),
                $action === 'enabled'        => $this->changeEnabled($post),
                $action === 'adopt'          => $this->adopt($post),
                $action === 'stage'          => $this->stage($post, $files),
                default                      => ['no_action', ''],
            };
        } catch (Throwable $e) {
            Definition::logError($id, $e);
            if ($action === 'mapping') {
                // the token was right: what was typed is shown again, not lost with the failure
                $this->backToMapping($post, ['failed', '']);
            }
            return ['failed', ''];
        }
    }

    /** Keeps the outcome of handle() for the GET page, which shows it once.
     *  @param array{0: string, 1: string, 2?: string} $outcome
     *  @return string the GET page to redirect to (303) */
    public function afterPost(array $outcome): string
    {
        if ($this->result !== null) {
            return UploadPage::resultUrl($this->slice(), $this->result);
        }
        $_SESSION[self::FLASH][$this->id()] = $outcome;
        if ($this->posted !== null) {
            $_SESSION[self::POSTED][$this->id()] = $this->posted;
        }
        return ($this->picked === null) ? self::urlOf($this->def, $this->back) . $this->anchor : self::urlOf($this->def, ['tab' => 'source', 'source' => $this->picked]);
    }

    /**
     * The run the action started takes its steps in this request, so the page after the redirect shows
     * its result - the one who asked does not wait for the queue. A check of the source, which evaluates
     * nothing of the mapping, or a dry run of the file waiting for the import, which steps in the rights
     * of who started it (Run::stepsFromPage()). Call it after afterPost(): the session is closed first,
     * as a step may take a while and the other pages of the user must not wait for it. A run of more
     * steps than fit LOOK_SECONDS goes on in the queue - or, of the file, by the next views (lookOpen()).
     */
    public function stepStarted(): void
    {
        if ($this->started === null) {
            return;
        }
        try {
            $until = microtime(true) + self::LOOK_SECONDS;
            do {
                $wait = UploadPage::stepOf($this->started, $this->uid);
            } while (($wait === 0) && (microtime(true) < $until));
            // a check that failed stored nothing to go on with: it is over and said so, not a run in the
            // way of the next save or start until someone ends it
            Service::endFailedCheck($this->started, $this->uid);
            if ($wait === null) {
                // answered here: nothing of it is left to the queue
                Service::waitsNoMore();
            }
        } catch (Throwable $e) {
            // the run is queued - the queue goes on with it
            Definition::logError($this->id(), $e);
        }
    }

    /**
     * The due step of a dry run or a check of the file waiting for the import: started on this page,
     * it is stepped by each view of its starter's page until it ends, in his rights - the queue would
     * take it in its own rights (Run::stepsFromPage()); another viewer's rights may differ, so he only
     * watches. Call it before the page reads anything:
     * the session closes first, so what the page shows once is taken out of it before.
     * @return ?int seconds till the page looks again; null = no such run goes on
     */
    public function lookOpen(): ?int
    {
        $open = null;
        foreach (Run::unfinished($this->id()) as $run) {
            if (($run->state() === Run::RUNNING) && $run->isUpload() && (($run->mode() === 'check') || $run->isDry()) && ($run->user() === $this->uid) && $run->mayControl($this->uid)) {
                $open = $run;
                break;
            }
        }
        if ($open === null) {
            return null;
        }
        $this->takeSession();
        $runId = (string) $open->getId();
        try {
            $wait = UploadPage::stepOf($runId, $this->uid);
            Service::endFailedCheck($runId, $this->uid);
        } catch (Throwable $e) {
            // the run is queued - the queue goes on with it
            Definition::logError($this->id(), $e);
            return null;
        }
        return $this->refresh = (($wait === null) || (Run::get($runId)?->state() !== Run::RUNNING)) ? null : max(1, $wait);
    }

    /** seconds till the page of $tab reloads itself to step the run lookOpen() stepped; null = it does not. Only
     *  the first tab does: the others hold the forms of the source and the mapping, which a reload would empty. */
    public function refreshOn(string $tab): ?int
    {
        return ($tab === self::TABS[0]) ? $this->refresh : null;
    }

    /** @return list<string> the columns whose values the page never shows: the mapping hashes them as passwords */
    private function masked(): array
    {
        return $this->masked ??= $this->def->passwordColumns();
    }

    /** what the session holds for this page, taken out of it - the session no longer stores once a step closes it */
    private function takeSession(): void
    {
        $this->fromSession = [self::FLASH => $_SESSION[self::FLASH][$this->id()] ?? null, self::POSTED => $_SESSION[self::POSTED][$this->id()] ?? null];
        unset($_SESSION[self::FLASH][$this->id()], $_SESSION[self::POSTED][$this->id()]);
    }

    /** what the session held for this page under $key (FLASH, POSTED) - taken before or now - once */
    private function sessionOnce(string $key): mixed
    {
        $value = $this->fromSession[$key] ?? $_SESSION[$key][$this->id()] ?? null;
        if ($this->fromSession !== null) {
            $this->fromSession[$key] = null;
        }
        unset($_SESSION[$key][$this->id()]);
        return $value;
    }

    /** The file or the pasted text waits for the import; its check takes its steps in this request
     *  (stepStarted()), so the tab Source after the redirect shows what the file holds
     *  @param array<mixed> $post @param array<mixed> $files @return array{0: string, 1: string, 2?: string} */
    private function stage(array $post, array $files): array
    {
        $this->back   = ['tab' => 'source'];
        $this->anchor = '#aa-import-check';
        $file = $files['file'] ?? null;
        $text = $post['text'] ?? '';
        if (!is_string($text)) {
            return ['upload_refused', 'UPLOAD'];
        }
        $r = Service::stageUpload($this->def, is_array($file) ? $file : [], $this->uid, $text);
        if (!$r->done()) {
            return ['upload_refused', $r->code, ...(($r->detail === '') ? [] : [$r->detail])];
        }
        $this->started = ($r->runId === '') ? null : $r->runId;
        return ['staged', $r->runId, ...(($r->detail === '') ? [] : [$r->detail])];
    }

    /** @param array<mixed> $post @return array{0: string, 1: string, 2?: string} */
    private function adopt(array $post): array
    {
        $page       = self::pageOf($post['catalog_page'] ?? null, PHP_INT_MAX);
        $this->back   = ['tab' => 'source'] + (($page > 1) ? ['catalog_page' => (string) $page] : []);
        $this->anchor = DetailCatalog::ANCHOR;
        return $this->catalog()->adopt($post['key'] ?? null);
    }

    /** Save of the name; it comes back to the tab of its form
     *  @param array<mixed> $post @return array{0: string, 1: string, 2?: string} */
    private function changeBasics(array $post): array
    {
        $this->back = ['tab' => self::TABS[0]];
        return $this->config()->changeBasics($post);
    }

    /** The switch of the planned starts; it comes back to where the switch is
     *  @param array<mixed> $post @return array{0: string, 1: string, 2?: string} */
    private function changeEnabled(array $post): array
    {
        $this->back   = ['tab' => self::TABS[0]];
        $this->anchor = '#aa-import-plan';
        return $this->config()->changeEnabled($post);
    }

    /** Save mapping; the form comes back with what was sent unless it was saved
     *  @param array<mixed> $post @return array{0: string, 1: string, 2?: string} */
    private function changeMapping(array $post): array
    {
        [$outcome, $keep] = $this->config()->changeMapping($post);
        $this->backToMapping($post, $keep ? $outcome : null);
        return $outcome;
    }

    /** Back to the mapping section; the form there shows the values of $post again unless $outcome is
     *  null. The form carries the hash of the mapping it was made from - after a change saved meanwhile
     *  the hash of the mapping now, else saving it again would be refused for ever.
     *  @param array<mixed> $post @param ?array{0: string, 1: string, 2?: string} $outcome */
    private function backToMapping(array $post, ?array $outcome): void
    {
        $this->anchor = '#aa-import-mapping';
        $sample       = self::positiveInt($post['sample'] ?? null);
        $this->back   = ['tab' => 'mapping'] + ((($sample ?? 1) > 1) ? ['sample' => (string) $sample] : []);
        if ($outcome === null) {
            return;
        }
        $values = MappingEditor::postedValues($post);
        if ($outcome[0] === 'mapping_stale') {
            unset($values['stored']);
        }
        $this->posted = ['post' => $values, 'outcome' => $outcome];
    }

    /** why the mapping form shows a post again, as plain text: what backToMapping() kept with it
     *  @param mixed $outcome */
    private static function formOutcomeText(mixed $outcome): string
    {
        if (!is_array($outcome)) {
            return '';
        }
        $code = (string) ($outcome[0] ?? '');
        return ($code === 'failed') ? self::failedText() : DetailConfig::mappingOutcomeText($code, (string) ($outcome[1] ?? ''), (string) ($outcome[2] ?? ''));
    }

    private static function failedText(): string
    {
        return _m('The action failed. The log of import failures has its cause.');
    }

    /** @param array<mixed> $post @return array{0: string, 1: string, 2?: string} */
    private function changeSettings(array $post): array
    {
        $outcome = $this->config()->changeSettings($post);
        $source       = $post['source'] ?? null;
        $this->picked = (($outcome[0] === 'settings_refused') && is_string($source) && ($source !== $this->def->sourceType())) ? $source : null;
        if ($outcome[0] === 'settings_saved') {
            $this->checkSaved();
        }
        return $outcome;
    }

    /** New settings of a source of columns are checked right away: the page after the save shows whether
     *  the source works, its columns and first rows - what the mapping is written from. A start refused
     *  (a run in the way) is no failure of the save; the button of the check says why then. */
    private function checkSaved(): void
    {
        $def = Definition::fresh($this->id());
        if (($def === null) || !Definition::sourceIs($def->sourceType(), ColumnsCheckable::class) || Definition::sourceUploadable($def->sourceType())) {
            return;
        }
        try {
            $r = Service::start($def, 'check', [], 'manual', $this->uid);
        } catch (Throwable $e) {
            // the settings are saved: the page says so, the check can be asked for by its button
            Definition::logError($this->id(), $e);
            return;
        }
        if ($r->code === 'queued') {
            $this->started = $r->runId;
            $this->anchor  = '#aa-import-check';
        }
    }

    /** the outcome of the last action on this import, once; '' = none */
    public function outcomeOnceHtml(): string
    {
        $outcome = $this->sessionOnce(self::FLASH);
        if (!is_array($outcome)) {
            return '';
        }
        if (($outcome[0] ?? '') === 'checked') {
            return $this->checkedHtml($outcome[1] ?? null);
        }
        if (($outcome[0] ?? '') === 'staged') {
            return $this->stagedHtml((string) ($outcome[1] ?? ''), (string) ($outcome[2] ?? ''));
        }
        if (($outcome[0] ?? '') === 'dry_of_file') {
            return $this->dryOfFileHtml($outcome[1] ?? null);
        }
        return self::outcomeHtml((string) ($outcome[0] ?? ''), (string) ($outcome[1] ?? ''), (string) ($outcome[2] ?? ''), self::urlOf($this->def, ['tab' => 'source']));
    }

    /** how the check the action started went - read from its run, which ran before this page */
    private function checkedHtml(mixed $runId): string
    {
        $run = $this->runOfThis($runId);
        if ($run === null) {
            return '';
        }
        if ($run->state() === Run::DONE) {
            $rows = $run->pairs() ? ' ' . safe(self::rowsText($run)) : '';
            return MsgOk(trim(_m('The source was checked: it works.') . $rows));
        }
        if (self::checkOutcome($run) === false) {
            $error = $this->progressOf($run)['error'] ?? [];
            $code  = (string) ($error['code'] ?? '');
            // the source answered: what is wrong are the columns the mapping takes
            $lead  = (($code === 'COLUMNS') && $run->pairs()) ? _m('The source was checked: it answers, but without columns the mapping takes.') : _m('The source was checked: it does not work.');
            return MsgErr($lead . ' ' . safe(self::failureText($code, (string) ($error['detail'] ?? '')))
                . DetailConfig::settingsPointer($code, true, '', self::urlOf($this->def, ['tab' => 'source'])));
        }
        if ($run->state() === Run::ENDED) {
            return MsgErr(_m('The check of the source was ended before it found out. Check the source again.'));
        }
        return MsgOk(_m('The check of the source goes on in the background - it takes more steps. Its result shows on this page once it is done.'));
    }

    /** a file uploaded to wait for the import, and how its check went - or why it was not checked */
    private function stagedHtml(string $runId, string $detail): string
    {
        $html = MsgOk(_m('The file is uploaded and waits for the import: Dry run and Run on the tab Mapping to fields read it.'));
        if (($runId === '') || ($detail === 'NO_CHECK')) {
            return $html . MsgErr(_m('The file was not checked, so its columns and first rows are not shown. A dry run reads them all the same.'));
        }
        return $html . $this->checkedHtml($runId);
    }

    /** how the dry run of the waiting file went - read from its run, which this page steps */
    private function dryOfFileHtml(mixed $runId): string
    {
        $run = $this->runOfThis($runId);
        return match ($run?->state()) {
            null        => '',
            Run::RUNNING => MsgOk(_m('The dry run goes on. The page looks again in a few seconds, until it ends.')),
            Run::DONE    => MsgOk(_m('The dry run is done: the result for the sample item shows what it would store.')),
            default      => MsgErr(_m('The dry run did not finish. The tab Status and runs says why.')),
        };
    }

    /** how many rows the check read: all of them, or the first ones of a longer source; '' when it did not count them */
    private static function rowsText(Run $run): string
    {
        $read = $run->counts()['read'];
        return match (true) {
            $read === 0                  => '',
            $read >= Service::DRY_LIMIT  => _m('It has %1 rows or more.', [(string) $read]),
            default                      => _m('Rows: %1.', [(string) $read]),
        };
    }

    /** How a check of the source went: true = it passed, false = it failed - stopped by an error, and
     *  ended since (the page ends a failed check it ran itself, stepStarted()) or not; null = it says
     *  nothing (yet): it runs, or was ended before it found out. */
    private static function checkOutcome(Run $run): ?bool
    {
        return match ($run->state()) {
            Run::DONE  => true,
            Run::ERROR => false,
            Run::ENDED => ($run->lastFailure() === null) ? null : false,
            default    => null,
        };
    }

    /** The whole page: what the import is and whether it is in order, then one of its tabs - how it
     *  runs and ran (the default), its source, its mapping. An import not set up yet opens on its
     *  source, the one thing it needs.
     *  @param array<mixed> $get $_GET: the tab, the source picked, the pages of the listings and the sample of the mapping */
    public function pageHtml(int $now, array $get): string
    {
        $tab = $this->tabOf($get['tab'] ?? null);
        return $this->liveHtml($now, $tab) . $this->headHtml($now) . $this->steppedHtml($tab)
            . $this->tabsHtml($tab) . match ($tab) {
                'source'  => $this->config()->settingsHtml($get['source'] ?? null) . $this->checkHtml($now) . $this->catalog()->html($get['catalog_page'] ?? null),
                'mapping' => $this->mappingTabHtml($get),
                default   => $this->config()->basicsHtml() . $this->statusHtml($now, $this->streamsHtml($get['streams_page'] ?? null) . $this->planHtml($now), $get['items'] ?? null),
            };
    }

    /** what the page says of the run it steps (lookOpen()): it looks again by itself, or where it does */
    private function steppedHtml(string $tab): string
    {
        return match (true) {
            $this->refresh === null          => '',
            $this->refreshOn($tab) !== null  => '<p class="aa-import-sub">' . _m('The page looks again in a few seconds, until the run ends.') . '</p>',
            default                          => '<p class="aa-import-sub">' . _m('The run takes its next step when this page loads again; the tab Status and runs does so by itself.')
                . ' ' . a_href($this->openRunUrl(), _m('Follow the run there')) . '</p>',
        };
    }

    /** the tab the request asks for; without one the first - the source of an import not set up yet */
    public function tabOf(mixed $tab): string
    {
        return match (true) {
            in_array($tab, self::TABS, true) => $tab,
            $this->notSetUp()                => 'source',
            default                          => self::TABS[0],
        };
    }

    /** the tabs as links - each is a page of its own, so a form half filled in on one is never lost by a look at another */
    private function tabsHtml(string $current): string
    {
        $names = ['status' => _m('Status and runs'), 'source' => _m('Source'), 'mapping' => _m('Mapping to fields')];
        $html  = '';
        foreach ($names as $tab => $name) {
            $html .= a_href(self::urlOf($this->def, ['tab' => $tab]), $name, ['aria-current' => ($tab === $current) ? 'page' : '']);
        }
        return '<nav class="aa-import-tabs" aria-label="' . safe(_m('Parts of the import')) . '">' . $html . '</nav>';
    }

    /** the mapping tab; a post of its form the form shows again is taken from the session here, where it is shown
     *  @param array<mixed> $get */
    private function mappingTabHtml(array $get): string
    {
        $posted = $this->sessionOnce(self::POSTED);
        $post   = is_array($posted['post'] ?? null) ? $posted['post'] : [];
        // a form shown after a stale save keeps showing what is saved until it saves; a post without the hash is no change of anyone
        $stale  = ((($posted['outcome'][0] ?? null) === 'mapping_stale') && (($posted['outcome'][1] ?? null) !== 'NO_HASH'))
            || (($post[MappingEditor::STALE] ?? null) === '1');
        return $this->config()->mappingHtml($get['sample'] ?? null, $post, self::formOutcomeText($posted['outcome'] ?? null), $stale);
    }

    /** What the script of the page replaces while a run goes on: the verdict above the tabs and, for
     *  a page showing the first tab, its sections.
     *  @param mixed $tab the tab of the page that asks */
    public function html(int $now, mixed $tab = null): string
    {
        $tab = $this->tabOf($tab);
        return $this->liveHtml($now, $tab) . $this->headHtml($now) . (($tab === self::TABS[0]) ? $this->statusHtml($now) : '');
    }

    /** the sections of the first tab that follow a running run; $still: the streams of the source
     *  and the schedule, which no run changes, in their place among them; $items: the run whose items
     *  the page lists (?items=) - the script of the page asks for none */
    private function statusHtml(int $now, string $still = '', mixed $items = null): string
    {
        return $this->openRunHtml($now) . $this->startHtml($now) . $still . $this->runsHtml($now, $items);
    }

    /** the catalog of the source: a section no run but a check changes, and only at its end */
    public function catalog(): DetailCatalog
    {
        return new DetailCatalog($this->def, $this->uid, $this->catalogRecord(...));
    }

    /** the settings of the source and the mapping: the sections no run changes */
    public function config(): DetailConfig
    {
        return new DetailConfig($this->def, $this->uid, $this->mappingBlock(...));
    }

    /** What is in the way of a change of the mapping now: why ('' = nothing), whether it goes on by
     *  itself - not a run that waits for Continue or End - and where that run is decided about; and
     *  why Run and Dry run cannot start now, as on the first tab.
     *  @return array{why: string, goesOn: bool, where: string, run: string, dry: string} */
    private function mappingBlock(): array
    {
        if ($this->mappingBlock !== null) {
            return $this->mappingBlock;
        }
        $now  = Run::clock();
        $open = $this->openRun();
        $why  = $this->runInTheWay($now, false);
        // a run in the way is said once, in the words of a change of the mapping
        [$run, $dry] = ($why === '') ? $this->startBlocked($now, true) : [$why, $why];
        return $this->mappingBlock = [
            'why'    => $why,
            'goesOn' => ($open === null) || (($open->state() === Run::RUNNING) && !$open->isStuck($now)),
            'where'  => ($open === null) ? '' : $this->openRunUrl(),
            'run'    => $run,
            'dry'    => $dry,
        ];
    }

    /** the address of the unfinished run on the page */
    private function openRunUrl(): string
    {
        return self::urlOf($this->def, ['tab' => self::TABS[0]]) . '#aa-import-open';
    }

    /** What the script of the page follows a running run by (javascript/dataimport.js): where to ask,
     *  what the page shows now, what to say when the page cannot follow any more - it fills the empty
     *  live region then. Nothing when no run goes on by itself. */
    private function liveHtml(int $now, string $tab): string
    {
        $open = $this->openRun();
        if (($open === null) || ($open->state() !== Run::RUNNING) || (($facts = $this->liveFacts($open, $now)) === null)) {
            return '';
        }
        $ask = ['change_id' => $this->slice(), 'id' => $this->id()];
        return '<div id="aa-import-live" role="status"'
            . ' data-aa-progress="' . safe(get_admin_url('se_dataimport.php', $ask + ['progress' => (string) $open->getId()])) . '"'
            . ' data-aa-sections="' . safe(get_admin_url('se_dataimport.php', $ask + ['sections' => '1', 'tab' => $tab])) . '"'
            . ' data-aa-shown="' . safe((string) json_encode($facts, JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE)) . '"'
            . ' data-aa-stale="' . safe(_m('This page is out of date – reload it.')) . '"></div>';
    }

    /** What stands above the tabs, on each of them: what the import is, the verdict on it with the
     *  last import, and any mapping problems. The script of the page keeps it fresh while a run goes on. */
    public function headHtml(int $now): string
    {
        $runs   = $this->runs();
        $health = RunView::health($this->hasSource(), $this->lacks(), $this->problems() === [], $runs[0] ?? null, $this->lastImport(), $now, $this->refusal, Mapping::onlyKeyMissing($this->problems()));
        return '<div id="aa-import-head" class="aa-import-head" data-aa-live>'
            . '<p class="aa-import-what">' . $this->whatHtml() . '</p>'
            . $this->healthHtml($health, $now) . $this->lastImportHtml($now) . $this->problemsHtml()
            . '</div>';
    }

    /** The import in a sentence: where the data come from, where they go, and whether a run reads
     *  the source again or waits for a file - so nobody has to guess what Run remembers. */
    private function whatHtml(): string
    {
        $type   = $this->def->sourceType();
        $source = '<strong>' . safe(Definition::sourceName($type)) . '</strong>';
        // a source read from an address names it in the setting "url"
        $url    = $this->storedSetting('url');
        if (preg_match('~^https?://~i', $url) === 1) {
            $source .= ' <a href="' . safe($url) . '">' . safe($url) . '</a>';
        }
        $name  = \AA_Slice::getModuleName($this->slice());
        $slice = '<strong>' . safe(($name === '') ? $this->slice() : $name) . '</strong>';
        return _m('Takes the data from %1 and stores them in the slice %2.', [$source, $slice]) . ' ' . match (true) {
            !$this->hasSource()               => _m('This source is not available.'),
            Definition::sourceUploadable($type) => _m('It reads a file you upload: every upload is one run, with the mapping saved here.'),
            default                           => _m('Every run reads the source again.'),
        };
    }

    /** a stored setting of the source as text; '' when it has none or the settings cannot be read */
    private function storedSetting(string $name): string
    {
        try {
            return Definition::settingsOf($this->def->snapshot())[$name] ?? '';
        } catch (SourceRefused) {
            return '';
        }
    }

    /** How the import starts now: a button for each way with what it does and how it went last time -
     *  or, for a source read from a file, an upload. A button that cannot be used now is disabled
     *  and says why. Streams are named only for a source that has several. */
    public function startHtml(int $now): string
    {
        if (Definition::sourceUploadable($this->def->sourceType())) {
            $form = UploadPage::formOf($this->def, $this->uid);
            return self::section('actions', _m('Upload a file'), (($form === '') ? self::whyHtml(self::fileRefusalText('FORBIDDEN')) : $form)
                . '<p class="aa-import-sub">' . _m('The import starts right after the upload, with the mapping saved here, and is listed among the runs below. This import starts only by an upload; a file can be uploaded in the list of imports too.') . '</p>');
        }
        [$why, $whyNoStore] = $this->startBlocked($now);
        $multi   = $this->hasManyStreams();
        $runs    = $this->runs();
        $last    = static fn(\Closure $is): ?Run => array_values(array_filter($runs, $is))[0] ?? null;
        $all     = count($runs) < self::RUNS_SHOWN;
        $changed = self::button(_m('Run changed only'), $why, ['name' => 'action', 'value' => 'changed', 'class' => 'aa-import-quiet aa-once']);
        $html    = ($why === '') ? '' : '<p class="aa-import-why aa-import-whybox">' . safe($why) . '</p>';
        $html   .= '<form method="post" action="' . safe($this->url()) . '" class="aa-import-actions aa-import-start">' . $this->hidden('');
        // in the order a new import is set up: the source, a try, the import
        $html   .= '<table class="aa-import-acts"><tbody>'
            . self::actHtml(self::button(_m('Check source'), $whyNoStore, ['name' => 'action', 'value' => 'check', 'class' => 'aa-import-quiet aa-once']), _m('Asks the source whether it works. Stores nothing.'), $this->lastCheckHtml($runs, $now))
            . self::actHtml(
                self::button(_m('Dry run'), $whyNoStore, ['name' => 'action', 'value' => 'dry', 'class' => 'aa-import-quiet aa-once']),
                _m('Reads up to 500 items and shows what it would store. Stores nothing.'),
                $this->lastlyHtml($last(static fn(Run $r): bool => $r->isDry()), $now, $all),
            )
            . self::actHtml(
                self::button(_m('Run'), $why, ['name' => 'action', 'value' => 'run', 'class' => 'aa-button-run aa-import-primary aa-once']),
                _m('Reads the source now and stores its items as the mapping says.'),
                $this->lastlyHtml($last(static fn(Run $r): bool => $r->storesItems() && ($r->mode() === 'run')), $now, $all),
            )
            . ($multi ? self::actHtml($changed, _m('Skips the streams the source says did not change.'), $this->lastlyHtml($last(static fn(Run $r): bool => $r->storesItems() && ($r->mode() === 'changed')), $now, $all)) : '')
            . '</tbody></table>';
        $html .= '</form>';
        // the id lets a refreshed page keep it open
        $html .= '<details id="aa-import-more" class="aa-import-more"><summary>' . ($multi
                ? _m('More ways to run: one stream, recording the state of the source')
                : _m('More ways to run: changed only, the first items only, recording the state of the source')) . '</summary>'
            . ($multi ? $this->streamFormHtml($why, $whyNoStore) : '<form method="post" action="' . safe($this->url()) . '" class="aa-import-actions aa-import-rare">' . $this->hidden('')
                . $changed . '<p><small>' . _m('Imports only when the source changed since the last import.') . '</small></p></form>'
                . $this->firstItemsFormHtml($why, $whyNoStore))
            . $this->baselineFormHtml($whyNoStore)
            . '</details>';
        return self::section('actions', _m('Run now'), $html);
    }

    /** when the import starts: by hand, and by the planned tasks that call it; a source read from a
     *  file starts by its upload only */
    public function planHtml(int $now): string
    {
        if (Definition::sourceUploadable($this->def->sourceType())) {
            return '';
        }
        return self::section('plan', _m('When it runs'), '<dl class="aa-import-when">'
            . '<dt>' . _m('By hand') . '</dt><dd>' . _m('By the button Run, here or in the list of imports.') . '</dd>'
            . '<dt>' . _m('On a schedule') . '</dt><dd>' . $this->nextPlanHtml($now) . $this->plannedTasksHtml($now) . $this->config()->switchHtml() . '</dd>'
            . '</dl>', false);
    }

    /** how the newest run of a kind went, beside the button that starts one: when and what it did; a
     *  dry run links to what it would store
     *  @param ?Run $run null = none among the runs the page reads  @param bool $all whether those are all the runs of the import */
    private function lastlyHtml(?Run $run, int $now, bool $all): string
    {
        if ($run === null) {
            return self::lastly($all ? _m('not yet') : _m('not among the last %1 runs', [self::RUNS_SHOWN]));
        }
        $started = (int) $run->getProperty('started');
        $samples = ($run->isDry() && $run->samples()) ? ' <a href="#aa-import-samples-' . safe((string) $run->getId()) . '" data-aa-open>' . _m('What it would store') . '</a>' : '';
        return self::lastly(($started ? date('Y-m-d H:i', $started) : '--') . ': ' . safe(RunView::resultText($run, $now)) . $samples);
    }

    /** @param string $html what happened last time */
    private static function lastly(string $html): string
    {
        return '<strong>' . _m('Last time') . '</strong> ' . $html;
    }

    /** whether the page speaks of streams: not for a source that says it has one */
    private function hasManyStreams(): bool
    {
        return !Definition::sourceOneStream($this->def->sourceType());
    }

    /** A run or a dry run of the first items only, of a source of one stream - what the form of one
     *  stream gives the others. */
    private function firstItemsFormHtml(string $why, string $whyDry): string
    {
        return '<form method="post" action="' . safe($this->url()) . '" class="aa-import-actions aa-import-rare">' . $this->hidden('stream')
            . '<label>' . _m('At most (items)') . ' <input' . htmlattr(['type' => 'number', 'name' => 'limit', 'min' => '1', 'required' => 'required']) . '></label> '
            // first: Enter in the number field sends the form with it, and a dry run stores nothing
            . self::button(_m('Dry run of the first items'), $whyDry, ['name' => 'dry', 'value' => '1', 'class' => 'aa-import-quiet aa-once'])
            . ' ' . self::button(_m('Run the first items'), $why, ['name' => 'dry', 'value' => '0', 'class' => 'aa-import-quiet aa-once'])
            . '<p><small>' . _m('Takes only the first items of the source - to try the import on a few.') . '</small></p>'
            . '</form>';
    }

    /** a button, what it does and how it went last time - one row
     *  @param string $lastly HTML */
    private static function actHtml(string $button, string $hint, string $lastly): string
    {
        return '<tr><td>' . $button . '</td><td>' . safe($hint) . '</td><td class="aa-import-lastly">' . $lastly . '</td></tr>';
    }

    /** how many of the newest runs the history shows unfolded */
    private const RUNS_OPEN = 5;

    /** The history: the last runs as a table, newest first - when, what ran, how it went and its
     *  counts; under a run its failure, its item errors and what a dry run would store. The older
     *  ones are one click away.
     *  @param mixed $items the run whose items are listed (?items=); the others have a link that asks */
    public function runsHtml(int $now, mixed $items = null): string
    {
        $items = (is_string($items) && (preg_match(self::ID, $items) === 1)) ? $items : '';
        $runs = array_slice($this->runs(), 0, self::RUNS_SHOWN);
        if (!$runs) {
            return self::section('runs', _m('Runs'), '<p class="aa-empty-note">' . _m('No run yet.') . '</p>');
        }
        $older = array_slice($runs, self::RUNS_OPEN);
        $html  = $this->runsTableHtml(array_slice($runs, 0, self::RUNS_OPEN), $now, true, $items)
            // the id lets a refreshed page keep it open
            . ($older ? '<details id="aa-import-older" class="aa-import-older"><summary>' . _m('Older runs (%1)', [count($older)]) . '</summary>' . $this->runsTableHtml($older, $now, false, $items) . '</details>' : '')
            . '<p class="aa-import-sub">' . _m('A run is one start of the import - also a dry run or a check of the source, which store nothing. Newest first, the last %1.', [self::RUNS_SHOWN]) . '</p>';
        $count = (count($runs) < self::RUNS_SHOWN) ? count($runs) : $this->overview()[2]['all'];
        return self::section('runs', _m('Runs') . ' <span class="aa-import-count">' . $count . '</span>', $html);
    }

    /** @param list<Run> $runs
     *  @param bool $heads with the visible heads of the columns - the table of the older runs continues the first one
     *  @param string $items the run whose items are listed */
    private function runsTableHtml(array $runs, int $now, bool $heads, string $items = ''): string
    {
        $names = [_m('Started'), _m('What ran'), _m('Outcome'), _m('Took'), _m('Read'), _m('New items'), _m('Updated'), _m('Unchanged'), _m('Skipped'), _m('Filtered out'), _m('Item errors')];
        $html  = '<table class="aa-import-runs"><thead' . ($heads ? '' : ' class="aa-import-conthead"') . '><tr><th scope="col">' . implode('</th><th scope="col">', $names) . '</th></tr></thead><tbody>';
        $open  = $this->openRun();
        foreach ($runs as $run) {
            $p       = $this->progressOf($run);
            $started = (int) $run->getProperty('started');
            $outcome = RunView::outcome($run, $now);
            $errors  = $run->errors();
            $worked  = self::worked($run, $now);
            $isOpen  = ($open !== null) && ((string) $open->getId() === (string) $run->getId());
            [$what, $how] = $this->kindOfRun($run);
            $html   .= '<tr class="aa-import-run" data-outcome="' . $outcome['kind'] . '">'
                . '<th scope="row">' . ($started ? date('Y-m-d H:i:s', $started) . self::ageHtml($started, $now) : '--') . '</th>'
                . '<td data-label="' . safe($names[1]) . '">' . safe($what) . (($how === '') ? '' : '<small>' . safe($how) . '</small>') . '</td>'
                . '<td class="aa-import-outcome" data-label="' . safe($names[2]) . '">' . RunView::markHtml($outcome['kind']) . ' <strong>' . safe($outcome['word']) . '</strong>'
                . (($outcome['then'] === '') ? '' : '<small class="aa-import-then">' . safe($outcome['then']) . '</small>') . '</td>'
                . '<td data-label="' . safe($names[3]) . '">' . self::took($run, $now) . (($worked === '') ? '' : '<small>' . _m('working %1', [$worked]) . '</small>') . '</td>'
                . self::countCellsHtml($run, $now, array_slice($names, 4), $errors ? (string) $run->getId() : '')
                . '</tr>';
            $samples = $run->samples();
            // what to do about the run that stands is said with it, above; a run long closed has nothing to do
            $failure = ($isOpen && ($run->state() === Run::ERROR))
                ? self::runErrorHtml($p['error'] ?? null, false, false, _m('The run is stopped; decide about it above, in "The stopped run".'))
                : self::runErrorHtml($p['error'] ?? null, ($p['role'] ?? '') === 'active', true, '', $run->state() === Run::ENDED);
            $more    = $failure . self::itemErrorsHtml($errors, (string) $run->getId(), false, $this->hasManyStreams()) . $this->runItemsAskedHtml($run, $items) . self::emptyKeysHtml($run->emptyKeys($this->masked()), (string) $run->getId(), $this->hasManyStreams()) . self::filterKeptNoneHtml((int) ($p['warnings'][Run::FILTER_KEPT_NONE] ?? 0)) . self::sourceCycleHtml((int) ($p['warnings'][Run::SOURCE_CYCLE] ?? 0)) . self::remarksHtml($run->remarks(), $p['warnings'][Run::REMARK] ?? [], (string) $run->getId()) . (($samples || ($run->isDry() && ($run->state() === Run::DONE))) ? self::samplesHtml($samples, (string) $run->getId()) : '');
            if ($more !== '') {
                $html .= '<tr class="aa-import-run-more"' . ($isOpen ? ' data-open' : '') . '><td colspan="' . count($names) . '">' . $more . '</td></tr>';
            }
        }
        return $html . '</tbody></table>';
    }

    /** What the imports know of each stream: a verdict, the volume of the run that imported it, when it was
     *  imported and the source asked, and its data version. Read from the stored state, whatever it holds,
     *  page by page; not refreshed while a run goes on - a source may have thousands of streams.
     *  @param mixed $page the page of the listing (?streams_page=), from the request */
    public function streamsHtml(mixed $page = null, ?int $now = null): string
    {
        // one stream is the whole source: its imports are in the history, a list of one would only add a word to learn
        if (!$this->hasManyStreams()) {
            return '';
        }
        $now     = $now ?? Run::clock();
        $state   = $this->streamState();
        $streams = $state?->streams() ?? [];
        if (!$streams) {
            $html = ($state?->streamsDamaged())
                ? '<p class="aa-empty-note">' . _m('The stored state of the streams cannot be read.') . '</p>'
                : '<p class="aa-import-empty">' . _m('No stream has been imported or checked yet. %1 or %2 fills this list.', ['<a href="#aa-import-actions">' . _m('Run') . '</a>', '<a href="#aa-import-actions">' . _m('Check source') . '</a>']) . '</p>';
            return self::section('streams', _m('Streams'), $html, false);
        }
        $pages   = self::pagesOf(count($streams));
        $page    = self::pageOf($page, $pages);
        $streams = array_slice($streams, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE, true);
        $runs    = [];
        foreach ($this->runs() as $run) {
            $runs[(string) $run->getId()] = $run;
        }
        $heads = [_m('Stream'), _m('State'), _m('Records'), _m('Last recorded'), _m('Source checked'), _m('Data version')];
        $html  = '<p class="aa-import-sub">' . _m('A stream is a part of the source that is imported and watched on its own.') . '</p><table class="aa-import-streams"><thead><tr><th scope="col">' . implode('</th><th scope="col">', $heads) . '</th></tr></thead><tbody>';
        foreach ($streams as $key => $stream) {
            $key  = (string) $key;
            // a run older than those listed is gone from the page
            $run  = is_string($stream['run'] ?? null) ? ($runs[$stream['run']] ?? null) : null;
            $since = self::timeOf($run ? (int) $run->getProperty('started') : null);
            [$kind, $mark, $word, $reason, $time] = self::streamKind($stream, $key, $run);
            $name  = $this->streamNames()[$key] ?? null;
            $html .= '<tr><th scope="row" data-label="' . safe($heads[0]) . '">' . (($name === null) ? safe($key) : safe($name) . '<small class="aa-import-key">' . safe($key) . '</small>') . '</th>'
                . '<td data-label="' . safe($heads[1]) . '"><span class="aa-import-state aa-import-state-' . $kind . '">' . RunView::markHtml($mark) . $word . '</span>'
                . '<small class="aa-import-reason">' . $reason . '</small></td>'
                . '<td data-label="' . safe($heads[2]) . '">' . (($kind === 'imported' || $kind === 'warn') ? self::recordsHtml($run, $key) : '--') . '</td>'
                . '<td data-label="' . safe($heads[3]) . '">' . self::timeOf($time) . self::ageHtml($time, $now)
                . (($since !== '--') ? '<small class="aa-import-since">' . _m('by the run started %1', [$since]) . '</small>' : '') . '</td>'
                . '<td data-label="' . safe($heads[4]) . '">' . self::timeOf($stream['probed'] ?? null) . self::ageHtml($stream['probed'] ?? null, $now) . '</td>'
                . '<td data-label="' . safe($heads[5]) . '">' . self::versionHtml($stream['v'] ?? '', $kind) . '</td>'
                . '</tr>';
        }
        $html .= '</tbody></table>' . self::pagerHtml($this->def, 'streams_page', self::STREAMS_ANCHOR, _m('Pages of the streams'), $page, $pages);
        return self::section('streams', _m('Streams'), $html, false);
    }

    /** the page of a listing the request asks for: a whole number from 1, past the end the last */
    public static function pageOf(mixed $page, int $pages): int
    {
        return min(self::positiveInt($page) ?? 1, $pages);
    }

    /** a whole number from 1 the request sent; null for anything else */
    public static function positiveInt(mixed $value): ?int
    {
        $n = is_string($value) ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
        return ($n === false) ? null : $n;
    }

    /** how many pages $count rows of a listing take - one at least */
    public static function pagesOf(int $count): int
    {
        return max(1, intdiv($count + self::PAGE_SIZE - 1, self::PAGE_SIZE));
    }

    /** links to the page before and after of a listing of the page of $def, by its GET parameter $param
     *  @param array<string, string> $more further parameters of the links - the tab of the listing */
    public static function pagerHtml(Definition $def, string $param, string $anchor, string $label, int $page, int $pages, array $more = []): string
    {
        if ($pages < 2) {
            return '';
        }
        $link = static fn(int $to, string $text): string => '<a href="' . safe(self::urlOf($def, $more + [$param => (string) $to]) . $anchor) . '">' . $text . '</a>';
        return '<nav class="aa-import-pages" aria-label="' . safe($label) . '">'
            . (($page > 1) ? $link($page - 1, _m('Previous')) . ' ' : '')
            . _m('Page %1 of %2', [$page, $pages])
            . (($page < $pages) ? ' ' . $link($page + 1, _m('Next')) : '')
            . '</nav>';
    }

    // ------------------------------------------------------------ actions

    /** @param array<mixed> $post  @return array{0: string, 1: string, 2?: string} */
    private function start(string $action, array $post): array
    {
        [$mode, $opt] = self::STARTS[$action];
        if ($action === 'stream') {
            // a source of one stream has none to choose: its form sends the limit only
            $one = Definition::sourceOneStream($this->def->sourceType());
            $key = $post['stream_key'] ?? '';
            if (!$one && (!is_string($key) || (preg_match(Stream::KEY, $key) !== 1))) {
                return ['no_stream', ''];
            }
            // a live run cut by the limit stores at most that many items and leaves the stream unread
            $raw   = $post['limit'] ?? '';
            $empty = is_string($raw) && (trim($raw) === '');
            $limit = $empty ? null : self::positiveInt($raw);
            if (!$empty && ($limit === null)) {
                return ['bad_limit', ''];
            }
            $opt = ($one ? [] : ['streams' => [$key]]) + ((($post['dry'] ?? '') === '1') ? ['dry' => true] : []) + (($limit === null) ? [] : ['limit' => $limit]);
        }
        // a source fed by a file runs the file waiting for the import
        $file = Definition::sourceUploadable($this->def->sourceType()) && in_array($action, ['run', 'dry'], true);
        $r    = $file ? Service::startStaged($this->def, $opt['dry'] ?? false, $this->uid) : Service::start($this->def, $mode, $opt, 'manual', $this->uid);
        // an import started from the mapping is watched where the runs are
        if (($r->code === 'queued') && Run::stores($mode, $opt['dry'] ?? false) && (($this->back['tab'] ?? self::TABS[0]) !== self::TABS[0])) {
            $this->back   = ['tab' => self::TABS[0]];
            $this->anchor = '#aa-import-open';
        }
        if (($r->code === 'queued') && ($mode === 'check')) {
            // answered in this request: the page after it says how the check went, not that it waits
            $this->started = $r->runId;
            $this->anchor  = (($this->back['tab'] ?? '') === 'source') ? '#aa-import-check' : '';
            return ['checked', $r->runId];
        }
        if (($r->code === 'queued') && $file) {
            // the pages of who started it take its steps, in his rights - not the queue: a dry run this
            // one, an import the result page of the upload
            if ($opt['dry'] ?? false) {
                $this->started = $r->runId;
                return ['dry_of_file', $r->runId];
            }
            $this->result = $r->runId;
        }
        return match ($r->code) {
            'queued'  => ['queued', ''],
            'busy'    => ['busy', $this->busyReason($r)],
            'unknown' => ['gone', ''],
            default   => [$file ? 'file_refused' : 'refused', ($r->reason !== '') ? $r->reason : strtoupper($r->code), ...(($r->detail === '') ? [] : [$r->detail])],
        };
    }

    /** @return array{string, string} */
    private function resume(mixed $runId): array
    {
        $run = $this->runOfThis($runId);
        if ($run === null) {
            return ['no_run', ''];
        }
        $r = Service::resume((string) $run->getId(), $this->uid);
        if (($r->code === 'queued') && $run->isUpload() && $run->storesItems()) {
            // the queue does not step an import of a file: its result page does
            $this->result = (string) $run->getId();
        }
        return match ($r->code) {
            'queued'  => ['resumed', ''],
            'busy'    => ($r->reason === 'LEASE') ? ['still_working', ''] : ['busy_resume', $r->reason],
            'unknown' => ['no_run', ''],
            default   => ['refused', $r->reason],
        };
    }

    /** @return array{string, string} */
    private function end(mixed $runId): array
    {
        $run = $this->runOfThis($runId);
        if ($run === null) {
            return ['no_run', ''];
        }
        try {
            Service::end((string) $run->getId(), $this->uid);
        } catch (BatchFailed $e) {
            return match ($e->reason) {
                'UNKNOWN'     => ['no_run', ''],
                'WRONG_STATE' => ['finished', ''],
                default       => ['refused', $e->reason],
            };
        }
        return ['ended', ''];
    }

    /** the run $runId of the request, when it is one of this import - never one of another */
    private function runOfThis(mixed $runId): ?Run
    {
        if (!is_string($runId) || (preg_match(self::ID, $runId) !== 1)) {
            return null;
        }
        $run = Run::get($runId);
        return (($run !== null) && ($run->definitionId() === $this->id())) ? $run : null;
    }

    /** a running run in the way that no step works on is told apart: Continue or End helps it */
    private function busyReason(StartResult $r): string
    {
        return (($r->reason === Run::RUNNING) && (Run::get($r->runId)?->isStuck(Run::clock()))) ? self::HANGING : $r->reason;
    }

    /** What an action did, by the outcome of handle(), for the GET page after it. Codes only - the
     *  source's own words may carry its data - but for settings the source refused, whose words say
     *  what to fix (DetailConfig::outcomeHtml()).
     *  @param string $detail of a failure of the source, as AA\IO\SourceFailure::$detail, or for a
     *                        settings or mapping outcome the source's words
     *  @param string $sourceUrl the tab with the settings of the source, for a refusal they cause; '' = no link */
    public static function outcomeHtml(string $code, string $reason, string $detail = '', string $sourceUrl = ''): string
    {
        return match ($code) {
            'queued'      => MsgOk(_m('The run is queued. It goes on in the background; reload the page to see how far it got.')),
            'resumed'     => MsgOk(_m('The run goes on - its next step is queued.')),
            'ended'       => MsgOk(_m('The run is ended. What it imported stays.')),
            'expired'     => MsgErr(_m('The form has expired; reload the page and try again.')),
            'no_action'   => MsgErr(_m('No such action.')),
            'no_stream'   => MsgErr(_m('Choose a stream of the source.')),
            'bad_limit'   => MsgErr(_m('At most (items) takes a whole number greater than 0, or nothing for all items (500 in a dry run).')),
            'busy'        => MsgErr(_m('Not started.') . ' ' . safe(self::busyText($reason))),
            'busy_resume' => MsgErr(safe(self::busyText($reason))),
            'still_working' => MsgErr(_m('Its last step may still be working. Try again in a few minutes.')),
            'gone'        => MsgErr(_m('This import no longer exists in this slice.')),
            'no_run'      => MsgErr(_m('No such run of this import.')),
            'finished'    => MsgErr(_m('The run is finished already.')),
            'refused'     => MsgErr(safe(self::failureText($reason, $detail)) . DetailConfig::settingsPointer($reason, true, '', $sourceUrl)),
            'file_refused' => MsgErr(_m('Not started.') . ' ' . safe(self::fileRefusalText($reason, $detail)) . DetailConfig::settingsPointer($reason, true, '', $sourceUrl)),
            'upload_refused' => MsgErr(_m('The file was not uploaded.') . ' ' . safe(self::fileRefusalText($reason, $detail))),
            'failed'      => MsgErr(self::failedText()),
            'adopted', 'no_entry', 'adopt_busy', 'adopt_refused' => DetailCatalog::outcomeHtml($code, $reason, $detail),
            default       => DetailConfig::outcomeHtml($code, $reason, $detail, $sourceUrl),
        };
    }

    /** why a run is in the way, by the reason of a busy StartResult, or HANGING; $start: of a run, which
     *  a planned start may end itself - not of a change such as a reset of the mapping; $upload: the
     *  run in the way is of an uploaded file, which no planned start ends - the next upload does */
    public static function busyText(string $reason, bool $start = true, bool $upload = false): string
    {
        return match ($reason) {
            Run::ERROR    => match (true) {
                !$start => _m('The last run stopped by an error. Continue it or End it first.'),
                $upload => _m('The last run stopped by an error. The next upload replaces it once its last step has finished.'),
                default => _m('The last run stopped by an error. Continue it or End it first. A planned start ends it on its own; a start by hand does not.'),
            },
            self::HANGING => match (true) {
                !$start => _m('No step has worked on the last run for a long time. Continue it or End it first.'),
                $upload => _m('No step has worked on the last run for a long time. The next upload replaces it once its last step has finished.'),
                default => _m('No step has worked on the last run for a long time. Continue it or End it first. A planned start ends it on its own; a start by hand does not.'),
            },
            'LEASE'       => _m('The last step of the previous run is still finishing. Try again in a few minutes.'),
            'WRONG_STATE' => _m('Its next step is already on its way.'),
            default       => _m('The last run is still running.'),
        };
    }

    /** A refusal for the user, by its code. A code of the source is shown as it is - the source's
     *  own words may carry its data. Plain text. */
    public static function reasonText(string $code): string
    {
        return match ($code) {
            'FORBIDDEN'      => _m('Only a user who manages the feeding of the slice may run its imports.'),
            'NO_TRANSACTION' => _m('Imports cannot run here: their database tables (object_text, toexecute) do not support transactions (InnoDB).'),
            'NO_SOURCE'      => _m('The import source is not available.'),
            'DEFINITION'     => _m('The definition of the import cannot be used - its mapping does not fit the slice or cannot be read (DEFINITION).'),
            'SETTINGS'       => _m('A setting of the import source is not valid.'),
            'SLICE'          => _m('The settings name a slice whose feeding you do not manage.'),
            'STREAMS'        => _m('The source has no such stream now.'),
            'SOURCE'         => _m('The code of the import source failed (SOURCE). The log of import failures has its class and line.'),
            'COLUMNS'        => _m('The first row of the file lacks columns the mapping needs.'),
            'AUTH'           => _m('The source did not accept the key.'),
            'NO_CREDENTIAL'  => _m('The key of the source is damaged in the configuration.'),
            'TRANSPORT'      => _m('The source could not be reached.'),
            Run::COMMIT      => _m('The database did not store the imported items; the source is not at fault.'),
            'WRONG_STATE'    => _m('The run is finished; it cannot go on.'),
            'OFF'            => _m('The import runs only by hand, so a planned task does not start it.'),
            'KEYS'           => _m('This import uses API keys, so only a superadmin may do this.'),
            'RESTRICTED'     => Definition::refusal('RESTRICTED'),
            'EXPRESSION'     => Definition::refusal('EXPRESSION'),
            'READER_PASSWORD' => Definition::refusal('READER_PASSWORD'),
            'NO_VERSIONS'    => _m('The import source cannot tell whether its data changed, so there is no state of it to record.'),
            'NEEDS_FILE'     => _m('This import reads an uploaded file, so it starts only when a file is uploaded.'),
            'NOT_UPLOADABLE' => _m('This import does not read an uploaded file.'),
            'UPLOAD'         => _m('The file or the pasted text did not arrive whole or is empty.'),
            'NO_UPLOAD'      => _m('The uploaded file of the run is missing.'),
            'FILE'           => _m('The uploaded file is not in the format this import reads.'),
            default          => _m('The import source refused: %1', [$code]),
        };
    }

    /** Why a file was not uploaded to wait for the import, or its run not started - the user manages
     *  the imports, so what he lacks is the right to upload. Plain text. */
    public static function fileRefusalText(string $code, string $detail = ''): string
    {
        return match ($code) {
            'FORBIDDEN'  => _m('Uploading a file needs the permission to edit all items of the slice.'),
            'NEEDS_FILE' => _m('No file waits for the import. Upload one on the tab Source.'),
            default      => self::failureText($code, $detail),
        };
    }

    /** reasonText() with what the detail of the failure adds. SOURCE with a detail is an answer of the
     *  source (a status, a too large answer), not a failure of its code; TRANSPORT with a status was
     *  reached, only it was down. Plain text. */
    public static function failureText(string $code, string $detail): string
    {
        if ($code === 'UPLOAD') {
            // the detail of Service::storeUpload(): both sent, or too large and the limit
            return match (true) {
                $detail === 'both' => _m('Send a file or the pasted text, not both.'),
                preg_match('/^max:([0-9]{1,18})$/D', $detail, $m) === 1 => _m('The file or the pasted text is too large: the import takes at most %1.', [self::sizeText((int) $m[1])]),
                default => self::reasonText($code),
            };
        }
        $reason = match (true) {
            $detail === ''                                                => self::reasonText($code),
            ($code === 'SOURCE') && (str_starts_with($detail, 'xml_') || ($detail === SourceFailure::WEB_PAGE)) => _m('The source did not answer with the data.'),
            $code === 'SOURCE'                                            => _m('The request to the source failed.'),
            ($code === 'TRANSPORT') && str_starts_with($detail, 'http:') => _m('The source is not available now.'),
            default                                                       => self::reasonText($code),
        };
        return trim($reason . ' ' . RunView::detailText($detail));
    }

    // ------------------------------------------------------------ overview parts

    /** the last import in a line under the verdict: when, how it ran, how long it took and its counts;
     *  '' before the first one */
    private function lastImportHtml(int $now): string
    {
        $import = $this->lastImport();
        // the import that still stands is said by the verdict and has its own section
        if (($import === null) || ((string) $import->getId() === (string) $this->openRun()?->getId())) {
            return '';
        }
        $how     = RunView::howItRan($import);
        $about   = array_filter([RunView::whenText((int) $import->getProperty('started'), $now), $how, ($import->state() === Run::DONE) ? '' : RunView::outcomeText($import, $now), self::tookText($import, $now)]);
        return '<p class="aa-import-sub aa-import-lastimport">' . _m('Last import: %1', [safe(implode(', ', $about))]) . ' &ndash; ' . safe(RunView::countsText($import)) . '</p>';
    }

    /** the verdict in words with a mark, why, and what went wrong - colour is never the only signal
     *  @param array{kind: string, word: string, reason: string} $health */
    private function healthHtml(array $health, int $now): string
    {
        // a run that waits for a decision: the way to it from any tab
        $open = $this->openRun();
        $link = (($open !== null) && (($open->state() === Run::ERROR) || $open->isStuck($now)))
            ? ' <a href="' . safe($this->openRunUrl()) . '" data-aa-open>' . _m('Decide about the run') . '</a>' : '';
        return '<div class="aa-import-health" data-kind="' . $health['kind'] . '">'
            . RunView::chipHtml($health['kind'], $health['word'])
            . '<p class="aa-import-reason">' . safe($health['reason']) . $link . '</p></div>'
            . $this->firstErrorHtml();
    }

    /** The first item error of the last import, in the source's words; why an open run stopped is
     *  said with that run (openRunHtml()). Not shown when there is none. */
    private function firstErrorHtml(): string
    {
        if ($this->openRun()?->state() === Run::ERROR) {
            return '';
        }
        $import = $this->lastImport();
        $first  = ($import === null) ? null : ($import->errors()[0] ?? null);
        if (($first === null) || ($import->counts()['errors'] === 0)) {
            return '';
        }
        $where = trim(($this->hasManyStreams() ? $first['stream'] . ' ' : '') . $first['job']);
        return self::alertHtml(_m('First item error:'), $first['code'] . (($first['msg'] === '') ? '' : ': ' . $first['msg']) . (($where === '') ? '' : ' (' . $where . ')'));
    }

    /** @param string $label plain text */
    private static function alertHtml(string $label, string $text): string
    {
        return '<p class="aa-import-alert">' . RunView::markHtml('warn') . ' <strong>' . safe($label) . '</strong> ' . safe($text) . '</p>';
    }

    /** the counts of an import as numbers under their names; item errors get a mark when there are any
     *  @param list<string> $keys the counts shown, of Run::counts()
     *  @param string $took took() of the run, shown after the counts; '' = not shown */
    public static function countsHtml(Run $run, array $keys = ['read', 'new', 'updated', 'same', 'skipped', 'filtered', 'errors'], string $took = ''): string
    {
        $nothing = RunView::nothingReadText($run);
        if ($nothing !== '') {
            return '<p class="aa-import-sub">' . safe($nothing) . '</p>';
        }
        $counts = $run->counts();
        $html   = '';
        $labels = ['read' => _m('Read'), 'new' => _m('New items'), 'updated' => _m('Updated'), 'same' => _m('Unchanged'), 'skipped' => _m('Skipped'), 'filtered' => _m('Filtered out'), 'errors' => _m('Item errors')];
        foreach (array_intersect_key($labels, array_flip($keys)) as $key => $label) {
            $bad   = (($key === 'errors') && ($counts[$key] > 0));
            $html .= '<div' . ($bad ? ' data-kind="warn"' : '') . '><dt>' . $label . '</dt><dd>' . ($bad ? RunView::markHtml('warn') . ' ' : '') . (int) $counts[$key] . '</dd></div>';
        }
        if ($took !== '') {
            $html .= '<div><dt>' . _m('Took') . '</dt><dd>' . safe($took) . '</dd></div>';
        }
        return '<dl class="aa-import-counts">' . $html . '</dl>';
    }

    /** The run that is not finished - one at most - as the first section: why it stopped or how far
     *  it is, and Continue and End, each beside what it is for. Streams are counted only when the run
     *  has several. Without such a run an empty place of the same id, which the script fills when one starts. */
    public function openRunHtml(int $now): string
    {
        $run = $this->openRun();
        $p   = ($run === null) ? null : $this->progressOf($run);
        if (($run === null) || ($p === null)) {
            return '<div id="aa-import-open" data-aa-live hidden></div>';
        }
        $started = (int) $run->getProperty('started');
        $stopped = ($run->state() === Run::ERROR);
        $how     = RunView::howItRan($run);
        // what the run is and how far it got: its counts stand nowhere else above the list of runs
        $html = '<div class="aa-import-openrun">'
            . '<p>' . ($started ? _m('Started %1.', [safe(implode(', ', array_filter([RunView::whenText($started, $now), $how])))]) . ' ' : '')
            . safe(RunView::outcomeText($run, $now)) . ': ' . safe(RunView::countsText($run)) . '. ';
        if ($this->hasManyStreams()) {
            if ($p['total'] > 0) {
                $html .= _m('Streams done: %1 of %2.', [$p['done'], $p['total']]) . ' ';
            }
            if ($p['label'] !== '') {
                $html .= _m('Now at: %1.', [safe($p['label'])]) . ' ';
            }
        }
        $html .= _m('Last progress: %1.', [$p['moved'] ? date('Y-m-d H:i', $p['moved']) : '--']) . '</p>'
            // missing columns: the two ways out below say what to do, each by its button
            . self::runErrorHtml($p['error'] ?? null, !$stopped, ($p['error']['code'] ?? '') !== 'COLUMNS');
        // an error first: a step of it may still hold its lease
        $html .= match (true) {
            $stopped              => '',
            $run->isStuck($now)   => '<p>' . _m('No step has worked on it for a long time - check that cron runs the task queue and that its rounds are long enough for a step (TOEXECUTE_ALLOWED_TIME in config.php).') . '</p>',
            $p['running']         => '<p>' . _m('A step is working now.') . '</p>',
            $run->isWaiting($now) => '<p>' . match (true) {
                $p['failures'] === 1 => _m('Waiting to try again at %1 after 1 failed try.', [date('H:i', $p['next_at'])]),
                $p['failures'] > 1   => _m('Waiting to try again at %1 after %2 failed tries.', [date('H:i', $p['next_at']), $p['failures']]),
                default              => _m('Waiting to try again at %1.', [date('H:i', $p['next_at'])]),
            } . '</p>',
            $run->stepMayStillWork($now) => '<p>' . _m('Its last step may still be working.') . '</p>',
            $run->hasDeadStep($now) => '<p>' . _m('Its last step stopped without finishing. The task queue tries it again within %1 minutes; Try now does it at once.', [intdiv(Toexecute::CLAIM_LEASE, 60)]) . '</p>',
            default               => '<p>' . $this->queuedText($run, $now) . '</p>',
        };
        $html .= $this->controlFormHtml($run, $now, (string) ($p['error']['code'] ?? ''));
        if ($stopped || $run->isStuck($now)) {
            $html .= '<p class="aa-import-sub">' . ($run->isUpload()
                ? _m('Nothing more of the uploaded file is imported until you act; the next upload replaces this run.')
                : _m('Nothing more is imported until you act or a planned task starts the import again (that ends this run).')) . '</p>';
        }
        $title = ($stopped || $run->isStuck($now)) ? _m('The stopped run: decide what to do') : _m('The run in progress');
        return self::section('open', $title, $html . '</div>');
    }

    private function queuedText(Run $run, int $now): string
    {
        $until = $this->heldBackUntil($run, $now);
        return $until ? _m('Its next step waits in the task queue until %1.', [date('H:i', $until)]) : _m('Its next step waits in the task queue.');
    }

    /** When the queue lets the run's step go, if later than $now; 0 = it does not hold it back. A step
     *  at work keeps its queue row leased for the whole claim, which is no waiting. */
    private function heldBackUntil(Run $run, int $now): int
    {
        if ($run->hasLiveLease($now) || $run->stepMayStillWork($now)) {
            return 0;
        }
        $until = $this->queuedUntil[(string) $run->getId()] ??= $run->queuedUntil();
        return ($until > $now) ? $until : 0;
    }

    private function nextPlanHtml(int $now): string
    {
        // a planned start of a disabled import does nothing; the switch stands under the tasks
        if (!$this->def->isEnabled()) {
            return '<p class="aa-import-value">' . _m('Switched off') . '</p><p class="aa-import-sub">' . _m('Planned tasks do not start the import now. By hand it starts as before.') . '</p>';
        }
        $next = $this->def->nextPlanned($now);
        if ($next !== null) {
            return '<p class="aa-import-value">' . date('Y-m-d H:i', $next) . '</p>';
        }
        return '<p class="aa-import-value">' . _m('Not planned') . '</p>' . ($this->def->plannedTasks($now)
            ? '<p class="aa-import-sub">' . _m('A planned task calls it, but none has a time to start it.') . '</p>'
            : '<p class="aa-import-sub">' . _m('It runs only when you start it. To run it on a schedule, add a planned task.') . '</p>' . $this->taskCallHtml());
    }

    /** For a superadmin, who may write a planned task by hand: the call that starts this import. The
     *  braces are entities, so no template expansion of the page can ever run it. */
    private function taskCallHtml(): string
    {
        if (!Definition::isSuperadmin($this->uid)) {
            return '';
        }
        $call = '<code>&#123;import:' . safe($this->id()) . ':changed&#125;</code>';
        return '<p class="aa-import-sub"><small>' . _m('Written by hand, a planned task starts it with %1.', [$call]) . '</small></p>';
    }

    /** The planned tasks that start this import, each linked to its form, and Schedule - a link to the
     *  form of a new task filled in for this import, saved only when the user posts it. Both open the
     *  page of the planned tasks, which asks for the Forms permission; without it the user learns only
     *  how many tasks there are and when the first starts. */
    private function plannedTasksHtml(int $now): string
    {
        $tasks = $this->def->plannedTasks($now);
        if (!CheckPerms($this->uid, 'slice', $this->slice(), PS_FORMS)) {
            $why  = _m('Planned tasks need the Forms permission');
            $next = array_filter(array_column($tasks, 'next'));
            $html = match (true) {
                !$tasks => '',
                !$next  => '<p>' . _m('Planned tasks: %1', [count($tasks)]) . '</p>',
                default => '<p>' . _m('Planned tasks: %1, next %2', [count($tasks), date('Y-m-d H:i', min($next))]) . '</p>',
            };
            return $html . htmltag('button', _m('Schedule'), ['type' => 'button', 'disabled' => 'disabled', 'title' => $why]) . self::whyHtml($why);
        }
        // a task must not look as if it started an import that runs only by hand
        $off   = $this->def->isEnabled() ? '' : ' ' . _m('(does not start it now)');
        $items = '';
        foreach ($tasks as $task) {
            $edit = new AA_Plannedtask();
            $edit->setNew($task['id'], $this->slice());
            $name   = a_href($edit->getAdminUrl(), safe(($task['name'] === '') ? $task['id'] : $task['name']));
            $modes  = implode(', ', array_unique(array_map(self::modeText(...), $task['modes'])));
            $next   = $task['next'] ? _m('next %1', [date('Y-m-d H:i', $task['next'])]) : _m('no time set');
            $unsaved = $task['saved'] ? '' : ' - ' . _m('save the task again to let it start the import');
            $items  .= '<li>' . $name . ': ' . $modes . ', ' . $next . ', ' . ($task['queued'] ? _m('queued') : _m('not queued')) . $off . $unsaved . '</li>';
        }
        $html = ($items === '') ? '' : '<ul class="aa-import-tasks">' . $items . '</ul>';
        return $html . a_href(self::scheduleUrl($this->def), _m('Schedule'), ['class' => 'aa-button-new']);
    }

    /** the form of a new planned task that runs import $def changed only, nightly */
    private static function scheduleUrl(Definition $def): string
    {
        $prefill = ['aa_name' => self::taskName($def), 'task' => '{import:' . $def->getId() . ':changed}', 'time' => '03:00'];
        return get_admin_url('se_tasks.php', ['module_id' => strtolower((string) $def->getOwnerId()), 'add' => '1', 'prefill' => $prefill]);
    }

    /** the name of the import as a task name may be - the form drops a name with markup or braces */
    private static function taskName(Definition $def): string
    {
        $name = trim((string) preg_replace('/[\s<>&"{}\x00-\x1f\x7f]+/u', ' ', mb_scrub((string) $def->getName(), 'UTF-8')));
        $name = trim(mb_substr($name, 0, 100));
        return ($name === '') ? _m('Import %1', [$def->getId()]) : $name;
    }

    /** the mode of an {import} call in the words of the buttons that run the same */
    private static function modeText(string $mode): string
    {
        return match ($mode) {
            'run'      => _m('Run'),
            'changed'  => _m('Run changed only'),
            'check'    => _m('Check source'),
            default    => str_ends_with($mode, '{') ? _m('mode set by an expression') : _m('unknown mode %1', [safe($mode)]),
        };
    }

    /** How the last check of the source went, beside its button: the newer of the result the stream
     *  state holds and the newest finished check run of the settings in force - saving other settings
     *  resets the state, while the run list keeps the history.
     *  @param list<Run> $runs newest first */
    private function lastCheckHtml(array $runs, int $now): string
    {
        $state   = $this->streamState();
        $check   = $state?->lastCheck();
        $current = Service::settingsHash($this->def);
        $fromRun = null;
        foreach ($runs as $run) {
            if (($run->mode() === 'check') && (self::checkOutcome($run) !== null) && hash_equals($current, Service::settingsHash($run))) {
                $fromRun = $run;
                break;
            }
        }
        $word    = static fn(bool $ok): string => RunView::markHtml($ok ? 'ok' : 'error') . ' ' . ($ok ? _m('Passed') : _m('Failed'));
        $runTime = ($fromRun === null) ? 0 : ((int) $fromRun->getProperty('finished') ?: (int) $fromRun->getProperty('started'));
        if (($fromRun !== null) && ($runTime > (int) ($check['time'] ?? 0))) {
            $ok   = (bool) self::checkOutcome($fromRun);
            $code = $ok ? '' : (string) ($this->progressOf($fromRun)['error']['code'] ?? '');
            return self::lastly(date('Y-m-d H:i', $runTime) . ': ' . $word($ok) . (($code === '') ? '' : ' <code>' . safe($code) . '</code>'));
        }
        if ($check === null) {
            return self::lastly($state?->checkDamaged() ? _m('The stored result cannot be read.') : _m('Never checked'));
        }
        return self::lastly(date('Y-m-d H:i', $check['time']) . ': ' . $word($check['ok'])
            . (($check['code'] === '') ? '' : ' <code>' . safe($check['code']) . '</code>')
            . (($check['msg'] === '') ? '' : ': ' . safe($check['msg'])));
    }

    /**
     * The check of the source where its settings are: the button, how it went last time and - of a
     * source of columns - what it read: how many rows, and the first ones column by column. Data of
     * the source: escaped, never expanded. A source fed by a file has the file there (fileHtml()); '' for
     * a source not set up yet.
     */
    public function checkHtml(int $now): string
    {
        if (!$this->hasSource() || $this->notSetUp()) {
            return '';
        }
        if (Definition::sourceUploadable($this->def->sourceType())) {
            return $this->fileHtml();
        }
        [, $why] = $this->startBlocked($now);
        $runs    = $this->runs();
        $html    = '<form method="post" action="' . safe(self::urlOf($this->def, ['tab' => 'source'])) . '" class="aa-import-actions">' . $this->hidden('')
            . self::button(_m('Check source'), $why, ['name' => 'action', 'value' => 'check', 'class' => 'aa-import-quiet aa-once'])
            . ' <span class="aa-import-lastly">' . $this->lastCheckHtml($runs, $now) . '</span>' . self::whyHtml($why) . '</form>';
        $current = Service::settingsHash($this->def);
        // the newest check is kept past the runs the page lists (Service::start())
        $overId  = Run::newestIds($this->id())[4];
        $listed  = array_map(static fn(Run $run): string => (string) $run->getId(), $runs);
        $kept    = (($overId === null) || in_array($overId, $listed, true)) ? null : Run::get($overId);
        foreach (($kept === null) ? $runs : [...$runs, $kept] as $run) {
            if (($run->mode() !== 'check') || (self::checkOutcome($run) === null) || !hash_equals($current, Service::settingsHash($run))) {
                continue;
            }
            // the newest check of these settings: one that failed shows no rows of an older one - its own
            // when it read them (the source answered, only the columns of the mapping are not there)
            $pairs = $run->pairs($this->masked());
            if (self::checkOutcome($run) === false) {
                $html .= self::runErrorHtml($this->progressOf($run)['error'] ?? null, false, true, '', $run->state() === Run::ENDED);
            }
            if ($pairs) {
                $html .= '<p>' . safe(self::rowsText($run)) . ' ' . _m('Its columns and first rows:') . '</p>' . self::sampleRowsHtml($pairs)
                    . '<p>' . a_href(self::urlOf($this->def, ['tab' => 'mapping']), _m('Go on to the mapping to fields')) . '</p>';
            }
            break;
        }
        return self::section('check', _m('What the source gives'), $html, false);
    }

    /** The file of an import fed by one: the form that uploads it - it is checked at once and waits for
     *  the import - and, while a file waits, its size, when it came, its rows and the first ones. Data
     *  of the file: escaped, never expanded; the name it had is not kept. */
    private function fileHtml(): string
    {
        $title = _m('The file to import');
        if (!Definition::mayUpload($this->uid, $this->slice())) {
            return self::section('check', $title, '<p>' . self::fileRefusalText('FORBIDDEN') . '</p>', false);
        }
        $form   = UploadPage::fileFormHtml($this->def, self::urlOf($this->def, ['tab' => 'source']), $this->hidden('stage'), _m('Upload and check'));
        $staged = $this->def->stagedFile();
        // the name stays when the week-old sweep took the file
        $path   = ($staged === '') ? null : ImportFile::path(ImportFile::dirOf($this->slice()), $staged);
        if ($path === null) {
            return self::section('check', $title, '<p>' . _m('Upload the file or paste its content. It is checked at once and waits for the import: its columns and first rows show here, and Dry run and Run on the tab Mapping to fields read it.') . '</p>' . $form, false);
        }
        $time  = (int) filemtime($path);
        $html  = self::factsHtml([_m('Size') => safe(self::sizeText((int) filesize($path))), _m('Uploaded') => safe(date('Y-m-d H:i', $time))]);
        $check = $this->checkOfFile($time);
        $html .= match (true) {
            $check === null                     => '<p>' . _m('The file was not checked, so its columns and first rows are not shown. A dry run reads them all the same.') . '</p>',
            self::checkOutcome($check) === null => '<p>' . _m('The check of the file goes on. Reload the page to see its columns and first rows.') . '</p>',
            default                             => '',
        };
        if (($check !== null) && (self::checkOutcome($check) === false)) {
            $html .= self::runErrorHtml($this->progressOf($check)['error'] ?? null, false, true, '', $check->state() === Run::ENDED);
        }
        $pairs = $check?->pairs($this->masked()) ?? [];
        if ($pairs) {
            $html .= '<p>' . safe(self::rowsText($check)) . ' ' . _m('Its columns and first rows:') . '</p>' . self::sampleRowsHtml($pairs)
                . '<p>' . a_href(self::urlOf($this->def, ['tab' => 'mapping']), _m('Go on to the mapping to fields')) . '</p>';
        }
        return self::section('check', $title, $html . '<details id="aa-import-another" class="aa-import-more"><summary>' . _m('Upload another file') . '</summary>' . $form . '</details>', false);
    }

    /** the newest check of the file that came at $since; null when it was not checked. A check started
     *  before read the file that waited before. */
    private function checkOfFile(int $since): ?Run
    {
        foreach ($this->runs() as $run) {
            // the clock of the file system may run a little apart from that of the page
            if (($run->mode() === 'check') && ((int) $run->getProperty('started') >= $since - 5)) {
                return $run;
            }
        }
        return null;
    }

    private static function sizeText(int $bytes): string
    {
        return match (true) {
            $bytes < 1024        => _m('%1 bytes', [(string) $bytes]),
            $bytes < 1024 * 1024 => _m('%1 kB', [number_format($bytes / 1024, 1)]),
            default              => _m('%1 MB', [(string) round($bytes / (1024 * 1024), 1)]),
        };
    }

    /** the rows of a check, a column of the source on each line - a source may have many columns and long values
     *  @param list<array{source: array<string, string>, names?: list<string>, result: ?array<string, list<string>>, why: string}> $pairs */
    private static function sampleRowsHtml(array $pairs): string
    {
        $columns = [];
        foreach ($pairs as $pair) {
            $columns += array_fill_keys(array_map('strval', array_keys($pair['source'])), true);
        }
        $head = '';
        foreach (array_keys($pairs) as $n) {
            $head .= '<th scope="col">' . _m('Row %1', [(string) ($n + 1)]) . '</th>';
        }
        $body = '';
        foreach (array_keys($columns) as $name) {
            $body .= '<tr><th scope="row">' . safe((string) $name) . '</th>';
            foreach ($pairs as $pair) {
                $body .= '<td>' . safe($pair['source'][$name] ?? '') . '</td>';
            }
            $body .= '</tr>';
        }
        $more = count(array_unique(array_merge(...array_map(static fn(array $pair): array => $pair['names'] ?? [], $pairs)))) - count($columns);
        return '<div class="aa-import-scroll"><table class="aa-import-cols aa-import-samplerows"><thead><tr><th scope="col">' . _m('Column') . '</th>' . $head . '</tr></thead><tbody>' . $body . '</tbody></table></div>'
            . (($more > 0) ? '<p><small>' . _m('And %1 more columns the sample does not show.', [(string) $more]) . '</small></p>' : '');
    }

    /** the problems of the mapping in words - each refuses every start (DEFINITION); none before the
     *  import is set up, as its mapping may come from the settings */
    private function problemsHtml(): string
    {
        if ($this->notSetUp()) {
            return '';
        }
        $problems = $this->problems();
        if ($problems === null) {
            return '<div class="aa-err">' . _m('The mapping of the import cannot be read; no run starts until it is set again.') . '</div>';
        }
        // a mapping that only lacks its key before the first import is not written yet: the verdict says so
        if (!$problems || (Mapping::onlyKeyMissing($problems) && ($this->lastImport() === null))) {
            return '';
        }
        $fields  = $this->def->mapping()->problemFields($this->slice(), true);
        $items   = array_map(static fn(string $code): string => '<li>' . safe(Mapping::problemText($code, $fields[$code] ?? [])) . ' <code>' . safe($code) . '</code></li>', $problems);
        return '<div class="aa-err">' . _m('The mapping does not fit the slice; no import starts until it is fixed:') . '<ul>' . implode('', $items) . '</ul></div>';
    }

    // ------------------------------------------------------------ action parts

    /** Why a new run cannot start now - what Service would refuse it with; '' = it can. A run that
     *  stores nothing (a dry run, a check of the source) needs no key (Mapping::runProblems()).
     *  @param bool $onMapping said on the tab of the mapping, where the key is set
     *  @return array{string, string} for a run that stores items, for one that stores nothing */
    private function startBlocked(int $now, bool $onMapping = false): array
    {
        $busy     = $this->runInTheWay($now);
        $problems = $this->problems();
        $noKey    = Mapping::onlyKeyMissing($problems);
        $why      = fn(bool $unfit): string => match (true) {
            $busy !== ''        => $busy,
            !$this->hasSource() => self::reasonText('NO_SOURCE'),
            $this->notSetUp()   => $this->lacks() ? _m('The source is not set up yet.') : RunView::refusedText($this->refusal),
            $unfit              => self::reasonText('DEFINITION'),
            default             => '',
        };
        $stores = $why(($problems !== []) && !$noKey);
        $key    = $onMapping
            ? _m('The mapping has no key yet - tick "Key" at one field at least and save.')
            : _m('The mapping has no key yet - tick "Key" at one field at least, on the tab Mapping to fields.');
        // a mapping that cannot be read (null) stops every run; a problem of the key only one that stores
        return [(($stores === '') && $noKey) ? $key : $stores, $why(($problems === null) || (array_diff($problems, Mapping::KEY_PROBLEMS) !== []))];
    }

    /** why a run is in the way of a start by hand ($start) or a reset of the mapping; '' = none */
    private function runInTheWay(int $now, bool $start = true): string
    {
        $open = $this->openRun();
        return match (true) {
            $open !== null                          => self::busyText($open->isStuck($now) ? self::HANGING : $open->state(), $start, $open->isUpload()),
            (bool) Run::leasedOf($this->id(), $now) => self::busyText('LEASE', $start),
            default                                 => '',
        };
    }

    /** One stream, chosen from those the page knows without asking the source: the stream state and
     *  the last runs. */
    private function streamFormHtml(string $why, string $whyDry): string
    {
        $keys = array_map('strval', array_keys($this->streamState()?->streams() ?? []));
        foreach ($this->runs() as $run) {
            $stored = json_decode((string) $run->getProperty('stream_keys'), true);
            foreach (is_array($stored) ? $stored : [] as $key) {
                if (is_string($key)) {
                    $keys[] = $key;
                }
            }
        }
        $names  = $this->streamNames();
        $labels = [];
        foreach (array_filter($keys, static fn(string $k): bool => preg_match(Stream::KEY, $k) === 1) as $key) {
            $labels[$key] = Stream::displayName($key, $names[$key] ?? '');
        }
        Langs::sortLocale($labels, numeric: true);
        $none = $labels ? '' : _m('No stream is known yet - run the import or check the source first.');
        $off  = static fn(string $why): string => ($why !== '') ? $why : $none;
        $options = implode('', array_map(static fn(string $k, string $label): string => '<option value="' . safe($k) . '">' . safe($label) . '</option>', array_map('strval', array_keys($labels)), $labels));
        return '<form method="post" action="' . safe($this->url()) . '" class="aa-import-actions aa-import-rare">' . $this->hidden('stream')
            . '<label>' . _m('One stream') . ' <select name="stream_key"' . ($labels ? '' : ' disabled') . '>' . $options . '</select></label> '
            . '<label>' . _m('At most (items)') . ' <input' . htmlattr(['type' => 'number', 'name' => 'limit', 'min' => '1', 'disabled' => $labels ? '' : 'disabled']) . '></label> '
            // first: Enter in the number field sends the form with it, and a dry run stores nothing
            . self::button(_m('Dry run of the stream'), $off($whyDry), ['name' => 'dry', 'value' => '1', 'class' => 'aa-import-quiet aa-once'])
            . ' ' . self::button(_m('Run the stream'), $off($why), ['name' => 'dry', 'value' => '0', 'class' => 'aa-import-quiet aa-once'])
            // a run in the way is said above the form already
            . ((($why === '') && ($none !== '')) ? '<p class="aa-import-why">' . safe($none) . '</p>' : '')
            . '</form>';
    }

    /** Record the current state of the source: for whoever may manage the import, of a source that
     *  tells versions, as Service decides - the reason a run is in the way, $why, is said above the
     *  forms already */
    private function baselineFormHtml(string $why): string
    {
        $refused = ($why === '') ? ($this->def->manageRefusal($this->uid) ?? ($this->sourceProbes() ? null : 'NO_VERSIONS')) : null;
        $off     = ($refused === null) ? $why : self::reasonText($refused);
        return '<form method="post" action="' . safe($this->url()) . '" class="aa-import-actions aa-import-rare" data-aa-confirm="' . safe(_m('Record the state the source has now, as if it were imported? What does not change afterwards will not be imported.')) . '">' . $this->hidden('baseline')
            . self::button(_m('Record the current state of the source'), $off, ['class' => 'aa-import-quiet aa-once'])
            . (($refused === null) ? '' : self::whyHtml($off))
            . '<p><small>' . _m('Saves the state the source has now without importing, so Run changed only then takes just what changes later. Use it only when the source data are already in the slice.') . '</small></p>'
            . '</form>';
    }

    /** whether the source can tell the versions of its streams - by its class, the page does not create it */
    private function sourceProbes(): bool
    {
        return Definition::sourceIs($this->def->sourceType(), Probeable::class);
    }

    /** Continue and End of the open run $open - shown with it, as they act on nothing else - each
     *  beside the case it is for
     *  @param string $code of the error the run stopped by; '' = none */
    private function controlFormHtml(Run $open, int $now, string $code = ''): string
    {
        $whyGo  = match (true) {
            $open->mayResume($now)    => '',
            $open->hasLiveLease($now) => _m('Its step is working now.'),
            $open->stepMayStillWork($now) => _m('Its last step may still be working.'),
            default                   => $this->queuedText($open, $now),
        };
        $retry  = ($open->isWaiting($now) || $open->continueKeepsCount($now));
        $resume = $retry ? _m('Try now') : _m('Continue');
        $run    = self::hiddenInput('run', (string) $open->getId());
        $go     = match (true) {
            $whyGo !== '' => safe($whyGo),
            $retry        => _m('Tries the step that failed again at once, without waiting.'),
            default       => _m('Continue goes on from where the run stopped - use it once the cause is fixed.'),
        };
        $end    = _m('End stops the run for good. What it imported stays; the next run starts from the beginning.');
        if ($code === 'COLUMNS') {
            // Continue reads the same uploaded file again; only a new upload brings other columns
            $file = '<strong>' . _m('Was the file wrong?') . '</strong> ' . ($open->isUpload()
                ? _m('Upload a file with these columns - it replaces this run.')
                : _m('Fix it at the address of the source and press Continue. The import goes on from where it stopped.'));
            $go   = (($whyGo !== '') || $retry) ? $go . ' ' . $file : $file;
            // the columns the check asks for are those the mapping copies
            $mapping = a_href(self::urlOf($this->def, ['tab' => 'mapping']), _m('Mapping to fields'));
            $end  = '<strong>' . _m('Are the columns named wrongly here?') . '</strong> ' . ($open->isUpload()
                ? _m('End the run, correct them on the tab %1 and upload the file again. What was imported stays.', [$mapping])
                : _m('End the run, correct them on the tab %1 and run the import again. What was imported stays.', [$mapping]));
        }
        return '<div class="aa-import-decide">'
            . '<form method="post" action="' . safe($this->url()) . '" class="aa-import-actions">' . $this->hidden('resume') . $run
            . self::button($resume, $whyGo, ['class' => 'aa-import-primary']) . '</form><p>' . $go . '</p>'
            . '<form method="post" action="' . safe($this->url()) . '" class="aa-import-actions" data-aa-confirm="' . safe(_m('End the run for good? What it imported stays; the next run starts from the beginning.')) . '">' . $this->hidden('end') . $run
            . self::button(_m('End'), '', ['class' => 'aa-import-primary']) . '</form><p>' . $end . '</p>'
            . '</div>';
    }

    /** the token, and the action when the form has one */
    private function hidden(string $action): string
    {
        return self::tokenFields(self::tokenPurpose($this->id()), $action);
    }

    /** the token of $purpose (tokenPurpose() of the import), and the action when the form has one */
    public static function tokenFields(string $purpose, string $action): string
    {
        return FormToken::field($purpose) . (($action === '') ? '' : self::hiddenInput('action', $action));
    }

    public static function hiddenInput(string $name, string $value): string
    {
        return '<input type="hidden" name="' . safe($name) . '" value="' . safe($value) . '">';
    }

    /** the reason next to a disabled button */
    public static function whyHtml(string $why): string
    {
        return ($why === '') ? '' : ' <span class="aa-import-why">' . safe($why) . '</span>';
    }

    /** a table of label => value rows; the values are HTML
     *  @param array<string, string> $rows */
    public static function factsHtml(array $rows): string
    {
        $html = '<table class="aa-import-facts"><tbody>';
        foreach ($rows as $label => $value) {
            $html .= '<tr><th scope="row">' . $label . '</th><td>' . $value . '</td></tr>';
        }
        return $html . '</tbody></table>';
    }

    /** a submit button; one that cannot be used now is disabled and says why in its title
     *  @param array<string, string> $attr */
    public static function button(string $label, string $why, array $attr): string
    {
        $attr = ['type' => 'submit'] + $attr;
        if ($why !== '') {
            $attr['disabled'] = 'disabled';
            $attr['title']    = $why;
        }
        return htmltag('button', safe($label), $attr);
    }

    /**
     * The saving buttons as the forms of the administration have them: the save with Ctrl+S, and Cancel,
     * which shows the page again as it is stored. A save that is off ($why) is a plain disabled button -
     * no shortcut leads to it.
     * @param array<string, array{value: string, why?: string, form?: string}> $more other submit buttons of
     *        the bar by name; "form" = the id of the form the button sends instead of the one it stands in
     * @param string $prefix of the ids when a page has two bars; 'top' = the bar stays in the window while the form scrolls
     */
    public static function saveButtonsHtml(string $label, string $why, string $cancelUrl, array $more = [], string $prefix = ''): string
    {
        // every key the helper reads, so that it meets no undefined one
        $blank   = ['title' => '', 'type' => '', 'value' => '', 'js' => '', 'url' => '', 'accesskey' => '', 'add' => ''];
        $off     = static fn(string $why): string => ($why === '') ? '' : ' disabled';
        $buttons = ($why === '')
            ? ['update' => ['value' => $label] + $blank]
            : ['save' => ['type' => 'submit', 'value' => $label, 'title' => $why, 'add' => $off($why)] + $blank];
        $buttons['cancel'] = ['url' => $cancelUrl] + $blank;
        foreach ($more as $name => $b) {
            $buttons[$name] = [
                'type'  => 'submit',
                'value' => $b['value'],
                'title' => $b['why'] ?? '',
                'add'   => (isset($b['form']) ? ' form="' . safe($b['form']) . '"' : '') . $off($b['why'] ?? ''),
                // a start or a reset sent twice would answer the second click, not the first
                'once'  => true,
            ] + $blank;
        }
        return getFrmInputButtons($buttons, false, $prefix);
    }

    // ------------------------------------------------------------ runs parts

    /** the ids of the details let a refreshed page keep them open
     *  @param list<array{stream: string, job: string, code: string, msg: string}> $errors
     *  @param bool $open shown unfolded - the page of one run
     *  @param bool $streams with the column of the stream - not for a source of one stream */
    public static function itemErrorsHtml(array $errors, string $runId, bool $open = false, bool $streams = true): string
    {
        if (!$errors) {
            return '';
        }
        $rows = '';
        foreach ($errors as $e) {
            $rows .= '<tr>' . ($streams ? '<td>' . safe($e['stream']) . '</td>' : '') . '<td>' . safe($e['job']) . '</td><td><code>' . safe($e['code']) . '</code></td><td>' . safe($e['msg']) . '</td></tr>';
        }
        return '<details id="aa-import-errors-' . safe($runId) . '"' . ($open ? ' open' : '') . '><summary>' . _m('The first item errors (%1)', [count($errors)]) . '</summary>'
            . '<table><thead><tr>' . ($streams ? '<th scope="col">' . _m('Stream') . '</th>' : '') . '<th scope="col">' . _m('Job') . '</th><th scope="col">' . _m('Code') . '</th><th scope="col">' . _m('Message') . '</th></tr></thead>'
            . '<tbody>' . $rows . '</tbody></table></details>';
    }

    /** how many items of a run the list shows at most, of the new and of the updated each */
    private const RUN_ITEMS_SHOWN = 100;

    /** The items of a run when the page asks for them (?items=<run>), else a link that asks: a list reads
     *  the log and the items, too much for each view and each look of the script of the page. */
    private function runItemsAskedHtml(Run $run, string $items): string
    {
        $id = (string) $run->getId();
        if ($items === $id) {
            return self::runItemsHtml($run, $this->slice(), true);
        }
        $stored = self::storedCount($run);
        return ($stored === 0) ? '' : '<p id="aa-import-items-' . safe($id) . '">'
            . a_href(self::urlOf($this->def, ['tab' => self::TABS[0], 'items' => $id]) . '#aa-import-items-' . $id, _m('Items of the run (%1)', [$stored])) . '</p>';
    }

    /** how many items a finished run stored, which runItemsHtml() lists; 0 = it lists none */
    private static function storedCount(Run $run): int
    {
        $counts = $run->counts();
        return (!$run->storesItems() || ($run->state() === Run::RUNNING)) ? 0 : ($counts['new'] + $counts['updated']);
    }

    /** The items a finished import run stored, from the log (Run::storedItems()), each a link to the item
     *  editor with its _#HEADLINE - only the items of $slice the user may read now; '' for a run that stored
     *  none. Where the log has no rows of them it says why: the counts are all there is then.
     *  @param bool $open shown unfolded - the page asked for it */
    public static function runItemsHtml(Run $run, string $slice, bool $open = false): string
    {
        $stored = self::storedCount($run);
        if ($stored === 0) {
            return '';
        }
        $html = '<p class="aa-import-sub">' . _m('The list is taken from the log of item changes, which keeps them %1 days, and only for a slice that keeps the history of its items.', [LogCleanup::KEEP_DAYS]) . '</p>';
        if ((string) AA_Slice::getModule($slice)?->getProperty('historylog') === '0') {
            $html = '<p>' . _m('The slice keeps no history of its items, so the items of a run cannot be listed - only counted.') . '</p>';
        } elseif ($run->storeWindow() === Run::LOG_TOO_OLD) {
            $html = '<p>' . _m('The log keeps the items of a run %1 days; this run is older.', [LogCleanup::KEEP_DAYS]) . '</p>';
        } else {
            $found = $run->storedItems(self::RUN_ITEMS_SHOWN);
            $html  = ([...$found['new'], ...$found['updated']] === [])
                ? '<p>' . _m('The log names no item of this run, so they cannot be listed - only counted. Runs of an older version did not mark their items there.') . '</p>'
                : $html . self::storedItemsHtml($found, $slice);
        }
        return '<details id="aa-import-items-' . safe((string) $run->getId()) . '"' . ($open ? ' open' : '') . '><summary>' . _m('Items of the run (%1)', [$stored]) . '</summary>' . $html . '</details>';
    }

    /** the lists of the items the log names (Run::storedItems()), new and updated, each a link to the item
     *  editor with its _#HEADLINE - only the items of $slice the user may read now
     *  @param array{new: list<string>, updated: list<string>, more: bool} $found */
    private static function storedItemsHtml(array $found, string $slice): string
    {
        // as the item manager shows them; also an item in the trash
        $titles = AA_Items::getFormatted(new zids([...$found['new'], ...$found['updated']], 'l'), '_#HEADLINE', AA_BIN_ALL);
        $html   = '';
        foreach (['new' => _m('New items'), 'updated' => _m('Updated')] as $kind => $label) {
            $links = [];
            foreach ($found[$kind] as $id) {
                // deleted, moved to another slice or hidden by the reading password since
                if (!isset($titles[$id]) || (AA_Items::getItem(new zids($id, 'l'))?->getSliceID() !== $slice)) {
                    continue;
                }
                // a slice without the alias gives it back as it is
                $title   = ($titles[$id] === '_#HEADLINE') ? '' : trim(Adminlink::headlineText((string) $titles[$id]));
                $links[] = '<li><a href="' . safe(Adminlink::itemUrl($id, $slice)) . '">' . (($title === '') ? safe($id) : $title) . '</a></li>';
            }
            $html .= $links ? '<h4>' . $label . ' (' . count($links) . ')</h4><ul>' . implode('', $links) . '</ul>' : '';
        }
        if ($html === '') {
            $html = '<p>' . _m('None of them can be listed now: deleted, moved to another slice, or not to be read.') . '</p>';
        }
        return $html . ($found['more'] ? '<p>' . _m('There are more; the list shows the first %1 of each.', [self::RUN_ITEMS_SHOWN]) . '</p>' : '');
    }

    /** items skipped as their key came out empty: the source values the key was computed from
     *  @param array{count: int, samples: list<array{stream: string, job: string, values: array<string, string>}>} $skipped
     *  @param bool $streams with the column of the stream - not for a source of one stream */
    private static function emptyKeysHtml(array $skipped, string $runId, bool $streams): string
    {
        if ($skipped['count'] === 0) {
            return '';
        }
        $summary = _m('Skipped - the key came out empty (%1)', [$skipped['count']]);
        if (!$skipped['samples']) {
            return '<p>' . $summary . '</p>';
        }
        $rows = '';
        foreach ($skipped['samples'] as $s) {
            $values = array_map(static fn(string $field, string $value): string => safe($field) . ' = ' . safe($value), array_keys($s['values']), $s['values']);
            $rows  .= '<tr>' . ($streams ? '<td>' . safe($s['stream']) . '</td>' : '') . '<td>' . safe($s['job']) . '</td><td>' . implode('<br>', $values) . '</td></tr>';
        }
        return '<details id="aa-import-nokey-' . safe($runId) . '"><summary>' . $summary . '</summary>'
            . '<table><thead><tr>' . ($streams ? '<th scope="col">' . _m('Stream') . '</th>' : '') . '<th scope="col">' . _m('Job') . '</th><th scope="col">' . _m('Source value') . '</th></tr></thead>'
            . '<tbody>' . $rows . '</tbody></table></details>';
    }

    /** jobs the filter kept no item of - fine when that is what it is for, so a remark, not an error */
    private static function filterKeptNoneHtml(int $jobs): string
    {
        if ($jobs === 0) {
            return '';
        }
        return '<p>' . (($jobs === 1) ? _m('The filter kept no item of 1 job.') : _m('The filter kept no item of %1 jobs.', [$jobs]))
            . ' ' . _m('If those items should be imported, check the filter in Mapping.') . '</p>';
    }

    /** streams skipped as the source went round - the remarks name them, unless the source's own fill the list */
    private static function sourceCycleHtml(int $streams): string
    {
        if ($streams === 0) {
            return '';
        }
        return '<p>' . (($streams === 1) ? _m('The source went round in 1 stream; the rest of it was skipped.') : _m('The source went round in %1 streams; the rest of each was skipped.', [$streams]))
            . ' ' . _m('The source pages wrongly or changed its paging; check the source, then run the import again.') . '</p>';
    }

    /** what the source remarked - no error; the count comes from the warnings, which also hold the
     *  remarks past the listed ones
     *  @param list<array{code: string, text: string}> $remarks
     *  @param mixed $counts code => count, as stored */
    private static function remarksHtml(array $remarks, mixed $counts, string $runId): string
    {
        $total = is_array($counts) ? (int) array_sum(array_filter($counts, is_int(...))) : 0;
        if (!$remarks && ($total === 0)) {
            return '';
        }
        $total   = max($total, count($remarks));
        // past the cap the run counts no more
        $summary = _m('Remarks of the source (%1)', [($total >= Context::REMARKS_COUNTED) ? Context::REMARKS_COUNTED . '+' : $total]);
        if (!$remarks) {
            return '<p>' . $summary . '</p>';
        }
        $rows = '';
        foreach ($remarks as $r) {
            $rows .= '<tr><td><code>' . safe($r['code']) . '</code></td><td>' . safe(self::remarkText($r['code'], $r['text'])) . '</td></tr>';
        }
        return '<details id="aa-import-remarks-' . safe($runId) . '"><summary>' . $summary . '</summary>'
            . '<table><thead><tr><th scope="col">' . _m('Code') . '</th><th scope="col">' . _m('Remark') . '</th></tr></thead>'
            . '<tbody>' . $rows . '</tbody></table></details>';
    }

    /** A remark of a source as the page shows it: the core CSV source keeps only the encoding it read a file in
     *  (ENCODING), the page words it in the language of the user; any other text is the source's own. Plain text. */
    private static function remarkText(string $code, string $text): string
    {
        return (($code === 'ENCODING') && in_array($text, CsvSettings::ENCODINGS, true)) ? _m('The file is not in UTF-8; it was read as %1.', [$text]) : $text;
    }

    /** What a dry run would store: its first items side by side, a row per field any of them fills -
     *  the fields left empty are only counted.
     *  @param list<array<string, list<string>>> $samples */
    private static function samplesHtml(array $samples, string $runId): string
    {
        if (!$samples) {
            return '<p><small>' . _m('The dry run found no item to store.') . '</small></p>';
        }
        $fields = [];
        $empty  = [];
        foreach ($samples as $item) {
            foreach ($item as $field => $values) {
                $filled = (implode('', $values) !== '');
                $fields[$field] = ($fields[$field] ?? false) || $filled;
            }
        }
        $heads = '';
        foreach (array_keys($samples) as $i) {
            $heads .= '<th scope="col">' . _m('Item %1', [$i + 1]) . '</th>';
        }
        $rows = '';
        foreach ($fields as $field => $filled) {
            if (!$filled) {
                $empty[] = $field;
                continue;
            }
            $rows .= '<tr><th scope="row">' . safe((string) $field) . '</th>';
            foreach ($samples as $item) {
                $rows .= '<td>' . implode('<br>', array_map(safe(...), $item[$field] ?? [])) . '</td>';
            }
            $rows .= '</tr>';
        }
        $rest = match (count($empty)) {
            0       => '',
            1       => '<p><small>' . _m('1 more field would stay empty.') . '</small></p>',
            default => '<p><small>' . _m('%1 more fields would stay empty.', [count($empty)]) . '</small></p>',
        };
        return '<details id="aa-import-samples-' . safe($runId) . '"><summary>' . _m('What the dry run would store - the first %1 items', [count($samples)]) . '</summary>'
            . '<table class="aa-import-sample"><thead><tr><th scope="col">' . _m('Field') . '</th>' . $heads . '</tr></thead><tbody>' . $rows . '</tbody></table>' . $rest . '</details>';
    }

    /** The failure of a stopped run in words, what to do about it, and where it stopped; the code is
     *  for the log. A run that still tries again shows why its last try failed, with nothing to do yet.
     *  @param ?array{code: string, where: string, detail?: string} $error
     *  @param bool $todo with what to do - not for whoever has none of the actions it names
     *  @param string $advice what to do, in place of the advice for the error; plain text
     *  @param bool $over the run is ended: the advice names none of its buttons (Continue, End) */
    public static function runErrorHtml(?array $error, bool $retrying = false, bool $todo = true, string $advice = '', bool $over = false): string
    {
        if ($error === null) {
            return '';
        }
        $detail  = (string) ($error['detail'] ?? '');
        $message = self::failureText($error['code'], $detail);
        $todo    = match (true) {
            $advice !== ''       => $advice,
            $retrying || !$todo  => '',
            default              => self::nextStep($error['code'], $detail, $over),
        };
        return '<div class="aa-import-fail"><p>' . RunView::markHtml('error') . ' <strong>' . ($retrying ? _m('Last try failed:') : _m('Error:')) . '</strong> ' . safe($message)
            . (($error['where'] === '') ? '' : ' <span class="aa-import-where">' . _m('At: %1', ['<code>' . safe($error['where']) . '</code>']) . '</span>')
            . (str_contains($message, $error['code']) ? '' : ' <code class="aa-import-code">' . safe($error['code']) . '</code>') . '</p>'
            . (($todo === '') ? '' : '<p class="aa-import-todo"><strong>' . _m('What to do:') . '</strong> ' . safe($todo) . '</p>')
            . '</div>';
    }

    /** the next step for an error code the source or the run throws; '' when none is known
     *  @param bool $over the run is ended - nothing of it to continue or to end */
    private static function nextStep(string $code, string $detail = '', bool $over = false): string
    {
        if (($code === 'SOURCE') && ($detail !== '')) {
            // the address is wrong, moved or gone (a page instead of the data, too); other answers (too large, 1xx) have no advice of their own
            if ((preg_match('/^(?:http:[34][0-9]{2}|xml_[0-9]+(?::[0-9]+)?)$/D', $detail) !== 1) && !in_array($detail, [TransportException::ADDRESS, SourceFailure::REDIRECTS, SourceFailure::WEB_PAGE], true)) {
                return '';
            }
            // a run that stands refuses a new start, and the save of another address ends it
            return $over
                ? _m('Check the address of the source in its settings, then start again.')
                : _m('Check the address of the source in its settings. If it is right, Continue the run later; if not, correct it - the save ends this run - and start again.');
        }
        if ($over) {
            $ended = match ($code) {
                'COLUMNS'   => _m('If the file was wrong, fix it. If the columns are named wrongly here, correct them in Mapping.'),
                'TRANSPORT' => _m('The source could not be reached. Check its address in the settings; if it is right, try again later.'),
                'SOURCE'    => _m('Look the failure up in the log of import failures.'),
                Run::COMMIT => '',
                default     => null,
            };
            if ($ended !== null) {
                return $ended;
            }
        }
        return match ($code) {
            'COLUMNS'       => _m('If the file was wrong, fix it and Continue. If the columns are named wrongly here, End the run, correct them in Mapping, and run the import again.'),
            'AUTH'          => _m('Check the key of the source in its settings, then run Check source.'),
            'NO_CREDENTIAL' => _m('Enter the key of the source again in its settings, then run Check source.'),
            'TRANSPORT'     => _m('The source could not be reached. Check its address in the settings; if it is right, Continue the run later.'),
            'SETTINGS'      => _m('Correct the settings of the source, then run Check source.'),
            'STREAMS'       => _m('Choose a stream the source still has, then start the import again.'),
            'DEFINITION'    => _m('Check that every mapped field exists in the slice, then start the import again.'),
            'SOURCE'        => _m('Look the failure up in the log of import failures, then Continue or End the run.'),
            'FILE'          => _m('Upload the file again in the right format; the next upload replaces this run.'),
            Run::COMMIT     => _m('Continue the run later; if the database keeps refusing, tell its administrator.'),
            default         => '',
        };
    }

    /** What kind of run it was, for the history: its name - an import, or one of the runs that store
     *  nothing - and the rest in a few words: the streams when only some were chosen, changed only,
     *  a limit, who started it.
     *  @return array{0: string, 1: string} plain text */
    private function kindOfRun(Run $run): array
    {
        $what = match (true) {
            $run->isDry()               => _m('Dry run'),
            $run->mode() === 'check'    => _m('Source check'),
            $run->mode() === 'baseline' => _m('Recording the state of the source'),
            default                     => _m('Import'),
        };
        $chosen  = ($run->mode() === 'run') ? $run->chosenStreams() : null;
        $streams = match (true) {
            $chosen === null      => '',
            count($chosen) === 1  => _m('one stream: %1', [Stream::displayName($chosen[0], $this->streamNames()[$chosen[0]] ?? '')]),
            default               => _m('%1 streams', [count($chosen)]),
        };
        return [$what, implode(', ', array_filter([$streams, RunView::howItRan($run, false)]))];
    }

    /** the count cells; a run that imports nothing, or stopped before it read anything, says so in one cell
     *  @param list<string> $labels */
    private static function countCellsHtml(Run $run, int $now, array $labels, string $errorsOf = ''): string
    {
        $nothing = in_array($run->mode(), Run::SOURCE_ONLY_MODES, true) ? RunView::resultText($run, $now) : RunView::nothingReadText($run);
        if ($nothing !== '') {
            return '<td colspan="' . count($labels) . '" class="aa-import-nocounts">' . safe($nothing) . '</td>';
        }
        $counts = $run->counts();
        $html   = '';
        foreach (['read', 'new', 'updated', 'same', 'skipped', 'filtered', 'errors'] as $i => $key) {
            $n     = (int) $counts[$key];
            $class = ($n === 0) ? ' class="aa-import-zero"' : (($key === 'errors') ? ' class="aa-import-some"' : '');
            $cell  = (($key === 'errors') && ($n > 0) && ($errorsOf !== '')) ? '<a href="#aa-import-errors-' . safe($errorsOf) . '" data-aa-open>' . $n . '</a>' : (string) $n;
            $html .= '<td data-label="' . safe($labels[$i]) . '"' . $class . '>' . $cell . '</td>';
        }
        return $html;
    }

    /** What the stream is, for the eye and for the operator: css kind (the mark's shape differs, not only
     *  its colour), the verdict word, a line saying what follows from it, and the time that state began -
     *  the import, or the baseline when that came later. The stored state keeps one version per stream, so
     *  it cannot say the source changed since: nothing here claims it.
     *  @param array<string, string|int> $stream
     *  @return array{string, string, string, string, int|null} kind, mark, word, reason (html), time */
    private static function streamKind(array $stream, string $key = '', ?Run $run = null): array
    {
        $imported = is_int($stream['imported'] ?? null) ? $stream['imported'] : 0;
        $baseline = is_int($stream['baseline'] ?? null) ? $stream['baseline'] : 0;
        $probed   = is_int($stream['probed'] ?? null) ? $stream['probed'] : 0;
        if ($baseline > $imported) {
            return ['baseline', 'baseline', _m('Baseline only'), _m('Nothing imported yet. Run changed only takes what changes after this.'), $baseline];
        }
        if ($imported > 0) {
            $bad = 0;
            foreach ($run?->errors() ?? [] as $error) {
                $bad += ($error['stream'] === $key) ? 1 : 0;
            }
            return match (true) {
                $bad === 1 => ['warn', 'warn', _m('Imported with item errors'), _m('1 item error in the run that imported it - see Runs.'), $imported],
                $bad > 1   => ['warn', 'warn', _m('Imported with item errors'), _m('%1 item errors in the run that imported it - see Runs.', [$bad]), $imported],
                // a probe in the same second came with the import
                default    => ['imported', 'ok', _m('Imported'), (($probed > $imported) ? _m('The source was asked again after the import.') : _m('The source has not been asked since.')), $imported],
            };
        }
        return ($probed > 0)
            ? ['checked', 'checked', _m('Checked, not imported yet'), _m('Run imports it; Run changed only too, as it has no version to compare.'), null]
            : ['never', 'never', _m('Not seen yet'), _m('No run has imported or checked it.'), null];
    }

    /** the records of the run that imported the stream. The state keeps no count per stream, so a run of
     *  one stream gives its own numbers and a run of several is given as a whole and said to be */
    private static function recordsHtml(?Run $run, string $key): string
    {
        if (($run === null) || !in_array($run->mode(), ['run', 'changed'], true)) {
            return '--';
        }
        $counts = $run->counts();
        $keys   = json_decode((string) $run->getProperty('stream_keys'), true);
        $alone  = is_array($keys) && ($keys === [$key]);
        $html   = '<strong>' . _m('%1 read', [$counts['read']]) . '</strong><small class="aa-import-reason">'
            . _m('%1 new, %2 updated, %3 skipped', [$counts['new'], $counts['updated'], $counts['skipped']])
            . (($counts['same'] > 0) ? ', ' . _m('%1 unchanged', [$counts['same']]) : '')
            . (($counts['filtered'] > 0) ? ', ' . _m('%1 filtered out', [$counts['filtered']]) : '') . '</small>';
        $note   = $run->isDry() ? _m('dry run - nothing stored') : ($alone ? '' : _m('all streams of the run together'));
        return $html . (($note === '') ? '' : '<small class="aa-import-reason">' . $note . '</small>');
    }

    /** "25 min ago" under an absolute time, so the freshness reads at a glance */
    private static function ageHtml(mixed $time, int $now): string
    {
        $age = is_int($time) ? RunView::ageText($time, $now) : '';
        return ($age === '') ? '' : '<small class="aa-import-since">' . safe($age) . '</small>';
    }

    /** The data version is for the technical eye: a short head; a long one opens to the whole value,
     *  which a touch screen has no tooltip for. None says why: a check records none, nor does a
     *  baseline of a stream versioned by a field.
     *  @param string $kind of streamKind() */
    private static function versionHtml(mixed $version, string $kind = ''): string
    {
        if (!is_string($version) || ($version === '')) {
            return match ($kind) {
                'checked', 'baseline' => '<small>' . _m('None yet - an import records it') . '</small>',
                'imported', 'warn'    => '<small>' . _m('None - the source gives no version') . '</small>',
                default               => '--',
            };
        }
        if (mb_strlen($version) <= 12) {
            return '<code class="aa-import-version">' . safe($version) . '</code>';
        }
        return '<details class="aa-import-vfull"><summary><code class="aa-import-version">' . safe(mb_substr($version, 0, 10)) . '…</code></summary>'
            . '<code class="aa-import-version">' . safe($version) . '</code></details>';
    }

    private static function timeOf(mixed $time): string
    {
        return (is_int($time) && ($time > 0)) ? date('Y-m-d H:i', $time) : '--';
    }

    /** how long the run took: till it finished, till its last progress when it stopped by an error,
     *  till now while it runs */
    public static function took(Run $run, int $now): string
    {
        $seconds = self::tookSeconds($run, $now);
        return ($seconds === null) ? '--' : self::duration($seconds);
    }

    /** took() in seconds; null before the run started */
    private static function tookSeconds(Run $run, int $now): ?int
    {
        $started = (int) $run->getProperty('started');
        if (!$started) {
            return null;
        }
        $end = (int) $run->getProperty('finished') ?: (($run->state() === Run::ERROR) ? ((int) $run->getProperty('moved') ?: $started) : $now);
        return max(0, $end - $started);
    }

    /** How long the steps of the run worked, when shorter than took() reads - the rest the run waited
     *  in the task queue; '' when the run did not count it. A run in error took till its last progress,
     *  while its failed tries worked on after it: then only Took is shown. */
    private static function worked(Run $run, int $now): string
    {
        $worked = $run->workedSeconds();
        $took   = self::tookSeconds($run, $now);
        if (($worked === null) || ($took === null) || ($worked >= $took)) {
            return '';
        }
        return (self::duration($worked) === self::duration($took)) ? '' : self::duration($worked);
    }

    /** "took …" of the last import, with its working time when that differs */
    private static function tookText(Run $run, int $now): string
    {
        $took   = self::took($run, $now);
        $worked = self::worked($run, $now);
        return ($worked === '') ? _m('took %1', [$took]) : _m('took %1, working %2', [$took, $worked]);
    }

    private static function duration(int $seconds): string
    {
        if ($seconds < 60) {
            return _m('%1 s', [$seconds]);
        }
        if ($seconds < 600) {
            return ($seconds % 60) ? _m('%1 min %2 s', [intdiv($seconds, 60), $seconds % 60]) : _m('%1 min', [intdiv($seconds, 60)]);
        }
        return ($seconds < 7200) ? _m('%1 min', [intdiv($seconds, 60)]) : _m('%1 h', [intdiv($seconds, 3600)]);
    }

    // ------------------------------------------------------------ reading

    /** @return list<Run> the runs of the import, newest first - the open one always among them. Each
     *                    run is read on its own (BatchRun::get()); 20 small reads are fine here. */
    private function runs(): array
    {
        if ($this->runs === null) {
            $runs = Run::ofSubject($this->id(), self::RUNS_SHOWN);
            $ids  = array_map(static fn(Run $r): string => (string) $r->getId(), $runs);
            foreach (Run::unfinished($this->id()) as $open) {
                if (!in_array((string) $open->getId(), $ids, true)) {
                    array_unshift($runs, $open);
                }
            }
            $this->runs = $runs;
        }
        return $this->runs;
    }

    /** the unfinished run - Service keeps at most one */
    private function openRun(): ?Run
    {
        foreach ($this->runs() as $run) {
            if (in_array($run->state(), [Run::RUNNING, Run::ERROR], true)) {
                return $run;
            }
        }
        return null;
    }

    /** the newest import, however many runs that stored nothing came after it */
    /** Run::overviewOf() of the import, read once
     *  @return array{0: ?Run, 1: ?Run, 2: array{all: int, imports: int, dry: int, checks: int}} */
    private function overview(): array
    {
        return $this->overview ??= Run::overviewOf($this->id());
    }

    private function lastImport(): ?Run
    {
        return $this->overview()[1];
    }

    /** the catalog record; its entries are read only when the catalog section needs them, not on a refresh */
    private function catalogRecord(): ?Catalog
    {
        if ($this->catalogRecord === false) {
            $this->catalogRecord = Catalog::forDefinition($this->id());
        }
        return $this->catalogRecord;
    }

    /** @return array<string, string> stream key => its name, as the last check of the source stored the
     *  streams with its catalog - the page never asks the source for them; a stream without a name is left out */
    private function streamNames(): array
    {
        if ($this->names === null) {
            $this->names = [];
            foreach ($this->catalogRecord()?->streams() ?? [] as $stream) {
                $name = trim($stream->label);
                if (($name !== '') && ($name !== $stream->key)) {
                    $this->names[$stream->key] = $name;
                }
            }
        }
        return $this->names;
    }

    private function streamState(): ?StreamState
    {
        if ($this->state === false) {
            $this->state = StreamState::forDefinition($this->id());
        }
        return $this->state;
    }

    /** @return ?list<string> the problems of the mapping in the slice; null = it cannot be read */
    private function problems(): ?array
    {
        if ($this->problems === false) {
            try {
                // stored: whoever saved it might map the passwords
                $this->problems = $this->def->mapping()->problems($this->slice(), true);
            } catch (SourceRefused) {
                $this->problems = null;
            }
        }
        return $this->problems;
    }

    private function hasSource(): bool
    {
        return isset(Registry::sources()[$this->def->sourceType()]);
    }

    /** @return ?list<string> Definition::setUpLacks() of the stored settings; asked only of an import that never ran */
    private function lacks(): ?array
    {
        if ($this->lacks === false) {
            $this->lacks = ($this->hasSource() && ($this->runs() === [])) ? Definition::setUpLacks($this->def->sourceType(), $this->def->snapshot()['settings'] ?? '', $this->refusal) : null;
        }
        return $this->lacks;
    }

    /** RunView::health() says "Not set up": its starts would be refused, its settings come first */
    private function notSetUp(): bool
    {
        return RunView::notSetUp($this->lacks(), $this->runs()[0] ?? null);
    }

    /** @return ?array{role: string, state: string, label: string, done: int, total: int, moved: int, started: int,
     *                 running: bool, next_at: int, failures: int, counts: array, warnings: array,
     *                 error: ?array{code: string, where: string, detail: string}, note: string, warning: string, extra: array} */
    private function progressOf(Run $run): ?array
    {
        try {
            return $run->progress($this->uid);
        } catch (BatchFailed) {
            return null;
        }
    }

    /** progressOf() and what only time changes - a run that hangs, a retry that is due, when the
     *  queue lets its step go - so the script learns of those too
     *  @return ?array<string, mixed> */
    private function liveFacts(Run $run, int $now): ?array
    {
        $progress = $this->progressOf($run);
        return ($progress === null) ? null : $progress + ['stuck' => $run->isStuck($now), 'waiting' => self::waits($run, $now), 'dead' => $run->hasDeadStep($now), 'queued_until' => $this->heldBackUntil($run, $now)];
    }

    /** Open, and no step works on it, hangs or died: it waits for its retry or for the queue to take
     *  its next step - a run just started waits too, though the run itself set no time. */
    private static function waits(Run $run, int $now): bool
    {
        return $run->isWaiting($now)
            || (($run->state() === Run::RUNNING) && !$run->stepMayStillWork($now) && !$run->isStuck($now) && !$run->hasDeadStep($now));
    }

    private function url(): string
    {
        return self::urlOf($this->def, ['tab' => self::TABS[0]]);
    }

    /** the page of definition $def
     *  @param array<string, string> $more further parameters of the page */
    public static function urlOf(Definition $def, array $more = []): string
    {
        return self::urlFor(strtolower((string) $def->getOwnerId()), (string) $def->getId(), $more);
    }

    /** the page of import $id of slice $slice
     *  @param array<string, string> $more further parameters of the page */
    public static function urlFor(string $slice, string $id, array $more = []): string
    {
        return get_admin_url('se_dataimport.php', ['change_id' => $slice, 'id' => $id] + $more);
    }

    /** a row of facts that is no table: its name, a note under it and what is to be said
     *  @param string $name HTML  @param string $html  @param string $note HTML */
    public static function rowHtml(string $name, string $html, string $note = ''): string
    {
        return '<div class="aa-import-row"><div class="aa-import-rowname">' . $name . (($note === '') ? '' : '<small class="aa-import-about">' . $note . '</small>') . '</div><div>' . $html . '</div></div>';
    }

    private function id(): string
    {
        return (string) $this->def->getId();
    }

    private function slice(): string
    {
        return strtolower((string) $this->def->getOwnerId());
    }

    /** $live: the script replaces the section by the one of a fresh page while a run moves */
    public static function section(string $name, string $title, string $body, bool $live = true, bool $open = true): string
    {
        // one child: the stylesheet of the admin pads each direct child of a section as a block of its own
        return '<details id="aa-import-' . $name . '" class="aa-page-section"' . ($open ? ' open' : '') . ($live ? ' data-aa-live' : '') . '><summary><h2 class="aa-tab-title">' . $title . '</h2></summary><div>' . $body . '</div></details>';
    }
}
