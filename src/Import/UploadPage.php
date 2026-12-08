<?php

declare(strict_types=1);

namespace AA\Import;

use AA\IO\DB\DB_AA;
use AA\Util\FormToken;
use AA_Items;
use Session;
use zids;
use Throwable;

/**
 * The section "Import from a file" of the imports page (admin/se_dataimports.php): an editor of the
 * slice picks one of its imports fed by a file and uploads the file; the run it starts is shown on
 * the same page until it ends, and its steps run from that page. The upload is a POST with the token
 * of the slice, answered by a redirect - to the run, or to the form with the refusal shown once.
 * Whatever came from the file - item errors, names - goes out through safe(), never through {...}.
 */
final class UploadPage
{
    /** $_SESSION key of a refused upload, per slice, until the page after the redirect shows it */
    private const FLASH = 'aa_dataimport_upload';

    /** RunView::outcome() kinds as the kinds of RunView::chipHtml() */
    private const CHIPS = ['ok' => 'ok', 'warn' => 'warn', 'error' => 'bad', 'running' => 'run', 'ended' => 'idle'];

    /** the items of a run whose bins choose the link to the item manager - as many as the page lists */
    private const BIN_ITEMS = 100;

    /** @var ?list<Definition> read once per page */
    private ?array $importers = null;

    /** seconds till the result page looks again; null = no run goes on */
    private ?int $refresh = null;

    /** Definition::mayImportInto(), asked once per page */
    private ?bool $manages = null;

    /** Definition::mayUpload(), asked once per page */
    private ?bool $uploads = null;

    /** the name of the import whose run resultHtml() shows; null on the form */
    private ?string $runName = null;

    /** @param array<mixed> $get */
    private function __construct(private readonly string $slice, private readonly string $uid, private readonly array $get) {}

    /** the page for user $uid on slice $slice; null when he neither uploads nor manages the imports
     *  @param array<mixed> $get $_GET: the import picked (imp), the Import item (upload) */
    public static function forRequest(string $slice, string $uid, array $get): ?self
    {
        $page = new self(strtolower($slice), $uid, $get);
        return ($page->uploads() || $page->manages()) ? $page : null;
    }

    /**
     * What the page does: 'refuse' who neither manages the imports nor edits all items; 'csv' - the
     * CSV wizard - for whoever manages the imports and edits all items, coming by the Import item
     * (?upload=1) to a slice with no import fed by a file; else 'page' - an editor sets up his own there.
     */
    public function route(): string
    {
        if (!$this->manages() && !$this->uploads()) {
            return 'refuse';
        }
        if ($this->manages() && $this->uploads() && (($this->get['upload'] ?? '') === '1') && !$this->importers()) {
            return 'csv';
        }
        return 'page';
    }

    /** whether the user manages the imports of the slice - he gets their list and its actions too */
    public function manages(): bool
    {
        return $this->manages ??= Definition::mayImportInto($this->uid, $this->slice);
    }

    private function uploads(): bool
    {
        return $this->uploads ??= Definition::mayUpload($this->uid, $this->slice);
    }

    /** the imports of the slice fed by a file, by name
     *  @return list<Definition> */
    public function importers(): array
    {
        return $this->importers ??= Definition::uploadablesOf($this->slice);
    }

    /** the import of the request (?imp=), when it is one of importers(); else the first; null = none */
    public function picked(): ?Definition
    {
        $importers = $this->importers();
        return $this->importer($this->get['imp'] ?? null) ?? ($importers[0] ?? null);
    }

    /** one of importers() by its id from the request; null for anything else */
    private function importer(mixed $id): ?Definition
    {
        if (!is_string($id)) {
            return null;
        }
        foreach ($this->importers() as $def) {
            if ((string) $def->getId() === $id) {
                return $def;
            }
        }
        return null;
    }

    /** the token of the upload form of slice $slice - one of the import detail does not work here */
    public static function tokenPurpose(string $slice): string
    {
        return 'import-upload-' . $slice;
    }

    /**
     * Starts a run of the uploaded file, or sets up a new import of a CSV file (action add_csv). The
     * caller then redirects (afterPost()). Anything but a POST with one of the two actions does nothing.
     * A queued run takes its first step here, with the session closed.
     * @param array<mixed> $post   $_POST
     * @param array<mixed> $files  $_FILES
     * @param array<mixed> $server $_SERVER
     * @return ?array{0: string, 1: string, 2?: string} the outcome - a code of outcomeHtml(), the run id
     *         of a queued run, the id of the import added or a reason code, maybe the detail of a refusal
     *         of the source or the run in the way of a busy one; null = nothing asked
     */
    public function handle(array $post, array $files, array $server): ?array
    {
        if (($server['REQUEST_METHOD'] ?? '') !== 'POST') {
            return null;
        }
        // a body over post_max_size arrives as nothing at all
        if (($post === []) && ($files === []) && ((int) ($server['CONTENT_LENGTH'] ?? 0) > 0)) {
            // which of a file and text it held is gone with it - the limit is known
            return ['refused', 'UPLOAD', 'max:' . Service::uploadLimit($this->picked())];
        }
        $action = $post['action'] ?? null;
        if (!in_array($action, ['upload', 'add_csv'], true)) {
            return null;
        }
        $token = $post['token'] ?? '';
        if (!FormToken::checkPost(self::tokenPurpose($this->slice), is_string($token) ? $token : '', $server)) {
            return ['expired', ''];
        }
        if (!$this->uploads()) {
            return ['refused', 'FORBIDDEN'];
        }
        if ($action === 'add_csv') {
            $r = Service::addCsvImport($this->slice, $this->uid);
            return ($r->code === 'CHANGED') ? ['added', $r->detail] : ['not_added', $r->code, ...(($r->message === '') ? [] : [$r->message])];
        }
        $def = $this->importer($post['imp'] ?? null);
        if ($def === null) {
            return ['gone', ''];
        }
        $file = $files['file'] ?? null;
        $text = $post['text'] ?? '';
        if (!is_string($text)) {
            return ['refused', 'UPLOAD'];
        }
        try {
            $r = Service::startUpload($def, is_array($file) ? $file : [], $this->uid, $text);
        } catch (Throwable $e) {
            Definition::logError((string) $def->getId(), $e);
            return ['failed', ''];
        }
        if ($r->code !== 'queued') {
            return match ($r->code) {
                'busy'    => ['busy', $r->reason, $r->runId],
                'unknown' => ['gone', ''],
                default   => ['refused', ($r->reason !== '') ? $r->reason : strtoupper($r->code), ...(($r->detail === '') ? [] : [$r->detail])],
            };
        }
        try {
            $this->look($r->runId);
        } catch (Throwable $e) {
            // the run is queued - the queue goes on with it
            Definition::logError((string) $def->getId(), $e);
        }
        return ['queued', $r->runId];
    }

    /** Keeps a refusal from handle() for the page after the redirect, which shows it once; a queued
     *  run is shown by its own page - the session is closed by then.
     *  @param array{0: string, 1: string, 2?: string} $outcome
     *  @return string the GET page to redirect to (303) */
    public function afterPost(array $outcome): string
    {
        if ($outcome[0] === 'queued') {
            return $this->url(['run' => $outcome[1]]);
        }
        if ($outcome[0] === 'added') {
            // a new import needs its source first
            return DetailPage::urlFor($this->slice, $outcome[1], ['tab' => 'source']);
        }
        $_SESSION[self::FLASH][$this->slice] = $outcome;
        $picked = $this->picked();
        return $this->url(($picked === null) ? [] : ['imp' => (string) $picked->getId()]);
    }

    /** the refusal of the last upload, once; '' = none. Read it before resultHtml() closes the session. */
    public function outcomeOnceHtml(): string
    {
        $outcome = $_SESSION[self::FLASH][$this->slice] ?? null;
        unset($_SESSION[self::FLASH][$this->slice]);
        if (!is_array($outcome)) {
            return '';
        }
        [$code, $reason, $detail] = array_map('strval', array_slice($outcome, 0, 3) + ['', '', '']);
        return $this->outcomeHtml($code, $reason, $detail);
    }

    /** a refused upload for the user, by the outcome of handle() */
    private function outcomeHtml(string $code, string $reason, string $detail): string
    {
        return match (true) {
            $code === 'gone'                                     => MsgErr(_m('There is no such import in this slice.')),
            $code === 'busy'                                     => MsgErr(_m('Not started.') . ' ' . safe(DetailPage::busyText($reason, true, true)) . $this->runLinkHtml($detail)),
            ($code === 'refused') && ($reason === 'FORBIDDEN')   => MsgErr(_m('You do not have permissions to import into this slice')),
            $code === 'not_added'                                => MsgErr(safe(Definition::refusal($reason, '', $detail))),
            // without the pointer of the import detail to its settings - this page has none
            $code === 'refused'                                  => MsgErr(safe(DetailPage::failureText($reason, $detail))),
            in_array($code, ['expired', 'failed'], true)         => DetailPage::outcomeHtml($code, $reason),
            default                                              => '',
        };
    }

    /** a link to run $runId when it is one the user may see here; '' otherwise */
    private function runLinkHtml(string $runId): string
    {
        return (($runId !== '') && ($this->runOfThis($runId) !== null)) ? ' <a href="' . safe($this->url(['run' => $runId])) . '">' . _m('Show the last run') . '</a>' : '';
    }

    /** The ways to bring data in, a row each: a file into a saved import (the imports fed by a file,
     *  the description of the one picked, the file and the button), a new import of CSV files, the CSV
     *  wizard - another page - and, for whoever manages the imports, a new saved import. '' when the
     *  user has none of them. */
    public function formHtml(): string
    {
        $rows = '';
        $def  = $this->picked();
        if (($def !== null) && $this->uploads()) {
            $links = [];
            foreach ($this->importers() as $d) {
                $current = ($d === $def) ? ' aria-current="page"' : '';
                $links[] = '<a href="' . safe($this->url(['imp' => (string) $d->getId()])) . '"' . $current . '>' . safe((string) $d->getName()) . '</a>';
            }
            // what the file goes through; an editor changes it there when it is his to change
            $saved = ' ' . a_href(DetailPage::urlOf($def), _m('The runs, source and mapping of this import'));
            $about = Definition::sourceDescription($def->sourceType());
            $rows .= DetailPage::rowHtml(_m('Upload a file into a saved import'), self::uploadFormHtml(
                $def,
                '<span class="aa-import-label" id="aa-import-pick">' . _m('Import') . '</span>'
                . '<div><ul class="aa-import-pick" aria-labelledby="aa-import-pick"><li>' . implode('</li><li>', $links) . '</li></ul>'
                . (($about === '') ? '' : '<small class="aa-import-about">' . safe($about) . '</small>')
                . '<small class="aa-import-about">' . _m('Listed are the imports that read an uploaded file.') . ($this->manages() ? ' ' . _m('An import that fetches its data itself starts by Run in the table below.') : '') . $saved . '</small></div>',
            ), _m('the same mapping as last time'));
        }
        if ($this->uploads()) {
            // an editor sets up the import of his CSV files himself
            $rows .= DetailPage::rowHtml(_m('New CSV import'), '<form' . htmlattr(['method' => 'post', 'action' => $this->url(), 'class' => 'aa-import-actions']) . '>'
                . DetailPage::tokenFields(self::tokenPurpose($this->slice), 'add_csv') . DetailPage::button(_m('New CSV import'), '', ['class' => 'aa-once aa-button-new']) . '</form>'
                . '<small class="aa-import-about">' . _m('a saved import of CSV files: you set its columns and fields once, then upload a file whenever you need') . '</small>');
            // an editor has no other way to the CSV wizard
            $rows .= DetailPage::rowHtml(_m('Import a CSV file once'), _m('The wizard %1 imports one CSV file; its columns and fields are set for that one file.', ['<a href="' . safe(get_admin_url('se_csv_import.php', ['change_id' => $this->slice])) . '">' . _m('Import CSV') . '</a>']));
        }
        if ($this->manages()) {
            $rows .= DetailPage::rowHtml(_m('New saved import'), a_href($this->url(['add' => '1']), _m('Add import'), ['class' => 'aa-button-new'])
                . '<small class="aa-import-about">' . _m('for a source you will take data from again and again: by hand, by an upload or on a schedule') . '</small>');
        }
        return ($rows === '') ? '' : DetailPage::section('upload', _m('Import data'), '<div class="aa-import-rows">' . $rows . '</div>', false);
    }

    /** The upload form of import $def alone, for its detail page. The post goes to the imports page of
     *  the slice - the one place that takes a file, starts its run and shows it. '' for a source that
     *  reads no file and for a user who may not upload into the slice. */
    public static function formOf(Definition $def, string $uid): string
    {
        $slice = strtolower((string) $def->getOwnerId());
        if (!Definition::sourceUploadable($def->sourceType()) || !Definition::mayUpload($uid, $slice)) {
            return '';
        }
        return self::uploadFormHtml($def);
    }

    /** the form that uploads a file into import $def: the token of the slice, the import, $picker -
     *  the choice among the imports, where there is one - and the file or its pasted content */
    private static function uploadFormHtml(Definition $def, string $picker = ''): string
    {
        $slice = strtolower((string) $def->getOwnerId());
        $id    = (string) $def->getId();
        return self::fileFormHtml($def, get_admin_url('se_dataimports.php', ['change_id' => $slice, 'imp' => $id]), DetailPage::tokenFields(self::tokenPurpose($slice), 'upload') . DetailPage::hiddenInput('imp', $id) . $picker, _m('Import the file'));
    }

    /** A form that sends a file of import $def, or its pasted content, to $url: $fields - the token,
     *  the action and what else the page needs - the file input limited to what the source reads, the
     *  text area and the button $button. One per page: the ids of its inputs are fixed. */
    public static function fileFormHtml(Definition $def, string $url, string $fields, string $button): string
    {
        // of an Uploadable source only; a text failing in the code of a source is left out
        /** @var ?class-string<SourceInterface&Uploadable> $class */
        $class = Registry::sources()[$def->sourceType()] ?? null;
        try {
            $accept = ($class === null) ? '' : $class::accept();
        } catch (Throwable) {
            $accept = '';
        }
        return '<form' . htmlattr(['method' => 'post', 'enctype' => 'multipart/form-data', 'action' => $url, 'class' => 'aa-import-upload']) . '>'
            . $fields
            . '<label class="aa-import-label" for="aa-import-file">' . _m('File') . '</label>'
            // not required: either the file or the text, the server tells which came
            . '<div><input' . htmlattr(['type' => 'file', 'id' => 'aa-import-file', 'name' => 'file'] + (($accept === '') ? [] : ['accept' => $accept])) . '></div>'
            . '<label class="aa-import-label" for="aa-import-text">' . _m('or paste the content of the file') . '</label>'
            . '<div><textarea' . htmlattr(['id' => 'aa-import-text', 'name' => 'text', 'rows' => '6', 'cols' => '60', 'spellcheck' => 'false']) . '></textarea></div>'
            . '<div class="aa-import-go">' . DetailPage::button($button, '', ['class' => 'aa-once btn-primary']) . '</div>'
            . '</form>';
    }

    /**
     * The result of run $runId: how it went, its counts, the first item errors, the bin of its items and
     * the form again. null for anything but an upload run of an import of this slice the user may
     * control - the same for a run that does not exist. While it goes on its due step runs here,
     * with the session closed, and refreshAfter() says when to look again.
     */
    public function resultHtml(string $runId, int $now): ?string
    {
        $run = $this->runOfThis($runId, $def);
        if (($run === null) || ($def === null)) {
            return null;
        }
        if ($run->state() === Run::RUNNING) {
            $wait = $this->look($runId);
            $run  = Run::get($runId) ?? $run;
            $now  = Run::clock();
            $this->refresh = (($wait === null) || ($run->state() !== Run::RUNNING)) ? null : max(1, $wait);
        }
        $this->runName = (string) $def->getName();
        $outcome = RunView::outcome($run, $now);
        // the chip holds the word only: a long "then …" in it would not wrap
        $html = '<p class="aa-import-health">' . RunView::chipHtml(self::CHIPS[$outcome['kind']] ?? 'idle', $outcome['word'])
            . (($outcome['then'] === '') ? '' : ' <span>' . safe($outcome['then']) . '</span>') . '</p>'
            // what to do names Continue and End - actions of the import detail, not of this page
            . DetailPage::runErrorHtml($run->lastFailure(), $run->state() === Run::RUNNING, false);
        if ($this->refresh !== null) {
            $html .= '<p>' . _m('The page looks again in a few seconds, until the run ends.') . '</p>';
        }
        $html .= DetailPage::countsHtml($run, ['read', 'new', 'updated', 'same', 'skipped', 'errors'], ((int) $run->getProperty('started') > 0) ? DetailPage::took($run, $now) : '') . DetailPage::itemErrorsHtml($run->errors(), $runId, true, !Definition::sourceOneStream($def->sourceType()))
            . DetailPage::runItemsHtml($run, $this->slice);
        $more  = [
            $this->binLinkHtml($run),
            '<a class="btn btn-secondary" href="' . safe($this->url(['imp' => $run->definitionId(), 'upload' => '1'])) . '">' . _m('Import another file') . '</a>',
        ];
        // one block: the section paints each of its children as a card of its own
        return DetailPage::section('upload', _m('Import from a file'), '<div class="aa-import-result">' . $html . '<p class="aa-import-next">' . implode(' ', $more) . '</p></div>', false);
    }

    /** The item manager on the bin the items of $run are in - as the log of item changes names them; the manager
     *  as it is when they are in more bins, or the log cannot tell (no history, more items than read) */
    private function binLinkHtml(Run $run): string
    {
        $found = $run->storedItems(self::BIN_ITEMS);
        $ids   = [...$found['new'], ...$found['updated']];
        $bins  = [];
        // at once; an item since deleted is not cached, and getItem() would ask for it again
        AA_Items::preload(new zids($ids, 'l'));
        foreach ($ids as $id) {
            $item = AA_Items::singleton()->_getFromCache(new zids($id, 'l'));
            if ($item?->getSliceID() === $this->slice) {
                $bins[$item->getBin()] = true;
            }
        }
        $bin = ((count($bins) === 1) && !$found['more']) ? (int) array_key_first($bins) : 0;
        [$tab, $label] = match ($bin) {
            \AA_BIN_ACTIVE  => ['Tab1a', _m('Open the active items')],
            \AA_BIN_PENDING => ['Tab1b', _m('Open the pending items')],
            \AA_BIN_EXPIRED => ['Tab1c', _m('Open the expired items')],
            \AA_BIN_HOLDING => ['Tab2', _m('Open the holding bin')],
            \AA_BIN_TRASH   => ['Tab3', _m('Open the trash')],
            default         => ['', _m('Open the item manager')],
        };
        return '<a class="btn" href="' . safe(get_admin_url('index.php', ['change_id' => $this->slice] + (($tab === '') ? [] : [$tab => '1']))) . '">' . $label . '</a>';
    }

    /** the title of the page: the name of the import whose run is shown, else plain Import. HTML */
    public function title(): string
    {
        return (($this->runName ?? '') === '') ? _m('Import') : _m('Import: %1', [safe($this->runName)]);
    }

    /** seconds till the result page looks again; null = the run does not go on */
    public function refreshAfter(): ?int
    {
        return $this->refresh;
    }

    /** the run $runId of the request, when it is an upload run of this slice the user may control;
     *  $def gets its import */
    private function runOfThis(string $runId, ?Definition &$def = null): ?Run
    {
        $def = null;
        if (preg_match(DetailPage::ID, $runId) !== 1) {
            return null;
        }
        $run = Run::get($runId);
        if (($run === null) || !$run->isUpload()) {
            return null;
        }
        $def = Definition::fresh($run->definitionId());
        if (($def === null) || ($def->getOwnerId() !== $this->slice) || !$run->mayControl($this->uid)) {
            $def = null;
            return null;
        }
        return $run;
    }

    /** the due step of the run, in this request */
    private function look(string $runId): ?int
    {
        return self::stepOf($runId, $this->uid);
    }

    /** The due step of run $runId, in this request, for the page of $uid that waits for it - the session
     *  closed first, as the step may take the whole round and the other pages of the user must not wait for it.
     *  @return ?int Run::pageLook(): seconds till the next look, null = the run does not go on */
    public static function stepOf(string $runId, string $uid): ?int
    {
        if (DB_AA::inTransaction()) {
            throw new \LogicException('A step of the page does not run inside a transaction');
        }
        Session::page_close();
        session_write_close();
        return Run::pageLook([$runId], $uid);
    }

    /** the result page of run $runId of an uploaded file into slice $slice - it takes the steps of the run */
    public static function resultUrl(string $slice, string $runId): string
    {
        return get_admin_url('se_dataimports.php', ['change_id' => strtolower($slice), 'run' => $runId]);
    }

    /** @param array<string, string> $more further parameters of the page */
    private function url(array $more = []): string
    {
        return get_admin_url('se_dataimports.php', ['change_id' => $this->slice] + $more);
    }
}
