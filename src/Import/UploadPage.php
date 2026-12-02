<?php

declare(strict_types=1);

namespace AA\Import;

use AA\IO\DB\DB_AA;
use AA\Util\FormToken;
use Session;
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

    /** @var ?list<Definition> read once per page */
    private ?array $importers = null;

    /** seconds till the result page looks again; null = no run goes on */
    private ?int $refresh = null;

    /** @param array<mixed> $get */
    private function __construct(private readonly string $slice, private readonly string $uid, private readonly array $get) {}

    /**
     * What the page does for user $uid on slice $slice: 'refuse' who neither manages the imports nor
     * edits all items; 'csv' - the CSV wizard - for an editor coming by the Import item (?upload=1) to a
     * slice with no import fed by a file; 'refuse' an editor who came otherwise to such a slice; else
     * 'page'.
     * @param array<mixed> $get $_GET
     */
    public static function route(string $slice, string $uid, array $get): string
    {
        $manages = Definition::mayImportInto($uid, $slice);
        $uploads = Definition::mayUpload($uid, $slice);
        if (!$manages && !$uploads) {
            return 'refuse';
        }
        if ($uploads && (($get['upload'] ?? '') === '1') && !Definition::uploadablesOf($slice)) {
            return 'csv';
        }
        if (!$manages && !Definition::uploadablesOf($slice)) {
            return 'refuse';
        }
        return 'page';
    }

    /** the section for user $uid on slice $slice; null when he neither uploads nor manages the imports
     *  @param array<mixed> $get $_GET: the import picked (imp) */
    public static function forRequest(string $slice, string $uid, array $get): ?self
    {
        $slice = strtolower($slice);
        return (Definition::mayUpload($uid, $slice) || Definition::mayImportInto($uid, $slice)) ? new self($slice, $uid, $get) : null;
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
     * Starts a run of the uploaded file. The caller then redirects (afterPost()). Anything but a POST
     * with action=upload does nothing. A queued run takes its first step here, with the session closed.
     * @param array<mixed> $post   $_POST
     * @param array<mixed> $files  $_FILES
     * @param array<mixed> $server $_SERVER
     * @return ?array{0: string, 1: string, 2?: string} the outcome - a code of outcomeHtml(), the run id
     *         of a queued run or a reason code, maybe the detail of a refusal of the source; null = nothing asked
     */
    public function handle(array $post, array $files, array $server): ?array
    {
        if (($server['REQUEST_METHOD'] ?? '') !== 'POST') {
            return null;
        }
        // a body over post_max_size arrives as nothing at all
        if (($post === []) && ($files === []) && ((int) ($server['CONTENT_LENGTH'] ?? 0) > 0)) {
            return ['refused', 'UPLOAD'];
        }
        if (($post['action'] ?? null) !== 'upload') {
            return null;
        }
        $token = $post['token'] ?? '';
        if (!FormToken::checkPost(self::tokenPurpose($this->slice), is_string($token) ? $token : '', $server)) {
            return ['expired', ''];
        }
        if (!Definition::mayUpload($this->uid, $this->slice)) {
            return ['refused', 'FORBIDDEN'];
        }
        $def = $this->importer($post['imp'] ?? null);
        if ($def === null) {
            return ['gone', ''];
        }
        $file = $files['file'] ?? null;
        try {
            $r = Service::startUpload($def, is_array($file) ? $file : [], $this->uid);
        } catch (Throwable $e) {
            Definition::logError((string) $def->getId(), $e);
            return ['failed', ''];
        }
        if ($r->code !== 'queued') {
            return match ($r->code) {
                'busy'    => ['busy', $r->reason],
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
        $_SESSION[self::FLASH][$this->slice] = $outcome;
        $picked = $this->picked();
        return $this->url(($picked === null) ? [] : ['imp' => (string) $picked->getId()]);
    }

    /** the refusal of the last upload, once; '' = none. Read it before resultHtml() closes the session. */
    public function outcomeOnceHtml(): string
    {
        $outcome = $_SESSION[self::FLASH][$this->slice] ?? null;
        unset($_SESSION[self::FLASH][$this->slice]);
        return is_array($outcome) ? self::outcomeHtml((string) ($outcome[0] ?? ''), (string) ($outcome[1] ?? ''), (string) ($outcome[2] ?? '')) : '';
    }

    /** a refused upload for the user, by the outcome of handle() */
    public static function outcomeHtml(string $code, string $reason, string $detail = ''): string
    {
        return match (true) {
            $code === 'expired'                                  => MsgErr(_m('The form has expired; reload the page and try again.')),
            $code === 'gone'                                     => MsgErr(_m('There is no such import in this slice.')),
            $code === 'busy'                                     => MsgErr(_m('Not started.') . ' ' . safe(DetailPage::busyText($reason))),
            ($code === 'refused') && ($reason === 'FORBIDDEN')   => MsgErr(_m('You do not have permissions to import into this slice')),
            $code === 'refused'                                  => MsgErr(safe(DetailPage::failureText($reason, $detail))),
            $code === 'failed'                                   => MsgErr(_m('The action failed. The log of import failures has its cause.')),
            default                                              => '',
        };
    }

    /** The form: the imports fed by a file (the CSV wizard last), the description of the one picked,
     *  the file and the button. '' when the slice has no such import or the user may not upload. */
    public function formHtml(): string
    {
        $def = $this->picked();
        if (($def === null) || !Definition::mayUpload($this->uid, $this->slice)) {
            return '';
        }
        $links = [];
        foreach ($this->importers() as $d) {
            $current = ($d === $def) ? ' aria-current="page"' : '';
            $links[] = '<a href="' . safe($this->url(['imp' => (string) $d->getId()])) . '"' . $current . '>' . safe((string) $d->getName()) . '</a>';
        }
        // an editor has no other way to the CSV wizard
        $links[] = '<a href="' . safe(get_admin_url('se_csv_import.php', ['change_id' => $this->slice])) . '">' . _m('Import CSV') . '</a>';
        $class = Registry::sources()[$def->sourceType()] ?? null;
        $rows  = [_m('Importer') => '<ul class="aa-import-pick"><li>' . implode('</li><li>', $links) . '</li></ul>'];
        $about = self::sourceText($class, 'description');
        if ($about !== '') {
            $rows[_m('Source')] = safe($about);
        }
        $accept = self::sourceText($class, 'accept');
        $rows['<label for="aa-import-file">' . _m('File') . '</label>'] = '<input' . htmlattr(['type' => 'file', 'id' => 'aa-import-file', 'name' => 'file', 'required' => 'required'] + (($accept === '') ? [] : ['accept' => $accept])) . '>';
        return DetailPage::section('upload', _m('Import from a file'), '<form method="post" enctype="multipart/form-data" action="' . safe($this->url(['imp' => (string) $def->getId()])) . '" class="aa-import-upload">'
            . FormToken::field(self::tokenPurpose($this->slice)) . DetailPage::hiddenInput('action', 'upload') . DetailPage::hiddenInput('imp', (string) $def->getId())
            . DetailPage::factsHtml($rows)
            . '<p>' . DetailPage::button(_m('Import'), '', ['class' => 'aa-once']) . '</p></form>', false);
    }

    /** a static text of source class $class - the code of another install, so a failure only hides it */
    private static function sourceText(?string $class, string $method): string
    {
        if (($class === null) || (($method === 'accept') && !is_subclass_of($class, Uploadable::class))) {
            return '';
        }
        try {
            $text = $class::$method();
        } catch (Throwable) {
            return '';
        }
        return is_string($text) ? $text : '';
    }

    /**
     * The result of run $runId: how it went, its counts, the first item errors, the holding bin and
     * the form again. null for anything but an upload run of an import of this slice the user may
     * control - the same for a run that does not exist. While it goes on its due step runs here,
     * with the session closed, and refreshAfter() says when to look again.
     */
    public function resultHtml(string $runId, int $now): ?string
    {
        $run = $this->runOfThis($runId);
        if ($run === null) {
            return null;
        }
        if ($run->state() === Run::RUNNING) {
            $wait = $this->look($runId);
            $run  = Run::get($runId) ?? $run;
            $now  = Run::clock();
            $this->refresh = (($wait === null) || ($run->state() !== Run::RUNNING)) ? null : max(1, $wait);
        }
        $outcome = RunView::outcome($run, $now);
        $html    = '<p class="aa-import-health">' . RunView::markHtml($outcome['kind']) . ' <strong>' . safe($outcome['word']) . '</strong>'
            . (($outcome['then'] === '') ? '' : ', ' . safe($outcome['then'])) . '</p>';
        $code = (string) $run->getProperty('error_code');
        if ($code !== '') {
            $html .= '<p class="aa-import-alert">' . safe(DetailPage::failureText($code, (string) $run->getProperty('error_detail'))) . '</p>';
        }
        if ($this->refresh !== null) {
            $html .= '<p>' . _m('The page looks again in a few seconds, until the run ends.') . '</p>';
        }
        $html .= self::countsHtml($run) . self::itemErrorsHtml($run->errors());
        $more  = [
            '<a href="' . safe(get_admin_url('index.php', ['change_id' => $this->slice, 'Tab2' => '1'])) . '">' . _m('Open the holding bin') . '</a>',
            '<a href="' . safe($this->url(['imp' => $run->definitionId(), 'upload' => '1'])) . '">' . _m('Import another file') . '</a>',
        ];
        return DetailPage::section('upload', _m('Import from a file'), $html . '<p class="aa-import-open">' . implode(' ', $more) . '</p>', false);
    }

    /** seconds till the result page looks again; null = the run does not go on */
    public function refreshAfter(): ?int
    {
        return $this->refresh;
    }

    /** the run $runId of the request, when it is an upload run of this slice the user may control */
    private function runOfThis(string $runId): ?Run
    {
        if (preg_match(DetailPage::ID, $runId) !== 1) {
            return null;
        }
        $run = Run::get($runId);
        if (($run === null) || !$run->isUpload()) {
            return null;
        }
        $def = Definition::fresh($run->definitionId());
        return (($def !== null) && ($def->getOwnerId() === $this->slice) && $run->mayControl($this->uid)) ? $run : null;
    }

    /** the due step of the run, in this request - the session closed first, as the step may take the
     *  whole round and the other pages of the user must not wait for it */
    private function look(string $runId): ?int
    {
        if (DB_AA::inTransaction()) {
            throw new \LogicException('A step of the page does not run inside a transaction');
        }
        Session::page_close();
        session_write_close();
        return Run::pageLook([$runId], $this->uid);
    }

    /** read, new, skipped and item errors; nothing read gets its own words */
    private static function countsHtml(Run $run): string
    {
        $nothing = RunView::nothingReadText($run);
        if ($nothing !== '') {
            return '<p class="aa-import-sub">' . safe($nothing) . '</p>';
        }
        $counts = $run->counts();
        $html   = '';
        foreach (['read' => _m('Read'), 'new' => _m('New'), 'skipped' => _m('Skipped'), 'errors' => _m('Item errors')] as $key => $label) {
            $bad   = (($key === 'errors') && ($counts[$key] > 0));
            $html .= '<div' . ($bad ? ' data-kind="warn"' : '') . '><dt>' . $label . '</dt><dd>' . (int) $counts[$key] . '</dd></div>';
        }
        return '<dl class="aa-import-counts">' . $html . '</dl>';
    }

    /** @param list<array{stream: string, job: string, code: string, msg: string}> $errors text of the file */
    private static function itemErrorsHtml(array $errors): string
    {
        if (!$errors) {
            return '';
        }
        $rows = '';
        foreach ($errors as $e) {
            $rows .= '<tr><td>' . safe($e['job']) . '</td><td><code>' . safe($e['code']) . '</code></td><td>' . safe($e['msg']) . '</td></tr>';
        }
        return '<details open><summary>' . _m('The first item errors (%1)', [count($errors)]) . '</summary>'
            . '<table><thead><tr><th scope="col">' . _m('Job') . '</th><th scope="col">' . _m('Code') . '</th><th scope="col">' . _m('Message') . '</th></tr></thead>'
            . '<tbody>' . $rows . '</tbody></table></details>';
    }

    /** @param array<string, string> $more further parameters of the page */
    private function url(array $more = []): string
    {
        return get_admin_url('se_dataimports.php', ['change_id' => $this->slice] + $more);
    }
}
