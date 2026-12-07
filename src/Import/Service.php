<?php

declare(strict_types=1);

namespace AA\Import;

use AA\IO\DB\DB_AA;
use AA\IO\ImportFile;
use AA\IO\SourceFailure;
use AA\IO\SourceRefused;
use AA\Later\BatchBudget;
use AA\Later\BatchBudgetSpent;
use AA\Later\BatchFailed;
use AA\Later\BatchRun;
use AA\Later\CronFallback;
use AA\Util\LogOnce;
use AA_Log;
use AA_Slice;
use Files;
use JsonException;
use Throwable;

/**
 * The one way to start, continue and end an import run, and to change what runs are made of - the
 * source, its settings, the mapping. Starts and changes of a definition take the lock of its rows,
 * so they happen one after another: a double click, or a plan and a click at once, get one run.
 * Starting only queues the run; its steps run in the queue, never in the request.
 */
final class Service
{
    /** finished runs a definition keeps for its page */
    private const KEEP_RUNS = 20;

    /** source items a dry run reads unless told */
    public const DRY_LIMIT = 500;

    private const MODES = ['run', 'changed', 'check', 'baseline'];

    private const TRIGGER = '/^(manual|(plan|event):[0-9a-f]{32})\z/';

    /** characters of a setting whose property sets no maximum */
    private const MAX_SETTING = 1000;

    /** what adopt() may spend on the network - it runs in the request of the page */
    private const ADOPT_SECONDS = 20;

    /** the source of the import addCsvImport() sets up */
    private const CSV_SOURCE = 'core:csvfile';

    /** names addCsvImport() tries: "Import CSV", "Import CSV 2", ... */
    private const CSV_NAMES = 100;

    /** when (time()) this request last queued a run that someone waits for - see hurryQueue() */
    private static ?int $waits = null;

    /**
     * Queues a run of the definition $d of the slice $d belongs to, with the definition as stored now.
     * Each start checks that $user runs the imports of the slice - for a planned one the user who
     * saved the task; a manual start checks his right to the slices the settings name too, a planned
     * one keeps the right of whoever set them. A planned start ends a run in error or hanging
     * (blocking()) in the transaction that starts the new one, which names it; its refusal is logged,
     * as no page shows it.
     * @param array{dry?: bool, streams?: list<string>, limit?: int} $opt  streams = some of the source's
     * @param string $mode    run | changed | check | baseline - a baseline by hand only, by whoever may
     *                        manage the definition, of a Probeable source (else NO_VERSIONS): it records
     *                        versions no run fetched; logged with its user
     * @param string $trigger manual | plan:<task id> | event:<task id> - set by the caller, never from the request
     */
    public static function start(Definition $d, string $mode, array $opt, string $trigger, string $user): StartResult
    {
        if (preg_match(self::TRIGGER, $trigger) !== 1) {
            throw new \InvalidArgumentException('An import starts manual, plan:<task id> or event:<task id>');
        }
        $r = self::startOrRefuse($d, $mode, $opt, $trigger, $user);
        // a bug of the source is logged where it is caught, with its place; a plan runs every few
        // minutes, so once a day says enough
        if (($trigger !== 'manual') && ($r->code === 'invalid') && ($r->reason !== 'SOURCE')) {
            LogOnce::daily(Definition::ERROR_EVENT, 'Import_' . $d->getId(), '#' . $d->getId() . ' ' . $r->reason);
        }
        if (($trigger === 'manual') && ($r->code === 'queued')) {
            self::$waits = time();
        }
        return $r;
    }

    /** the run this request started is over already - its page took its steps itself (a check of the source) */
    public static function waitsNoMore(): void
    {
        self::$waits = null;
    }

    /** Whoever started or continued a run by hand waits for it: the queue is asked to run now, not
     *  at its next round. Only for a run the queue steps - one of an uploaded file is not hurried to it. Call it when the request has started all it starts (once after a bulk
     *  action); inside a transaction it waits for the commit - a runner that came before would find nothing.
     *  @return bool whether a run of this request waits for the queue */
    public static function hurryQueue(): bool
    {
        $waits       = self::$waits;
        self::$waits = null;
        if ($waits === null) {
            return false;
        }
        DB_AA::afterCommit(static fn() => CronFallback::fireNow($waits), 'import_hurry');
        return true;
    }

    /**
     * Queues a run of the file $file uploaded into the definition $d of the slice $d belongs to - for
     * whoever may upload into the slice (Definition::mayUpload()), even with the definition switched
     * off. The file is stored under a generated name the run carries; a refused start deletes it.
     * Instead of the file the user may paste its content as $text - one of the two, never both.
     * A run in error or hanging is ended and replaced, as by a planned start. Refusals are not
     * logged - the page shows them.
     * @param array<mixed> $file an entry of $_FILES; [] or one without a file chosen = none
     */
    public static function startUpload(Definition $d, array $file, string $user, string $text = ''): StartResult
    {
        $name = self::storeUpload($d, $file, $user, $text);
        return is_string($name) ? self::startStored($d, $name, $user) : $name;
    }

    /**
     * Stores the file $file uploaded into the definition $d - or the pasted $text, as startUpload()
     * takes them - as the file of $d waiting for its mapping (Definition::stagedFile()); the one that
     * waited before goes, and so do a check and a dry run of it no step works on. Then the source is
     * checked on a copy, which the page steps (Run::pageLook()), so the columns and the first rows are
     * there to map: CHANGED with the check as its run, or with the detail NO_CHECK when a run in the way
     * kept the check from starting - the file waits all the same.
     * Refused as startUpload() refuses: FORBIDDEN (also an import of another slice), NOT_UPLOADABLE,
     * UPLOAD or the code of a failure of the source.
     * @param array<mixed> $file an entry of $_FILES; [] or one without a file chosen = none
     */
    public static function stageUpload(Definition $d, array $file, string $user, string $text = ''): ChangeResult
    {
        $name = self::storeUpload($d, $file, $user, $text);
        if (!is_string($name)) {
            return new ChangeResult(($name->code === 'unknown') ? 'FORBIDDEN' : $name->reason, $name->detail);
        }
        $id     = (string) $d->getId();
        $slice  = strtolower((string) $d->getOwnerId());
        $dir    = ImportFile::dirOf($slice);
        $staged = null;
        try {
            $staged = DB_AA::transaction(static function () use ($id, $slice, $name): string|ChangeResult {
                $def = Definition::fresh($id, true);
                if (!self::isOf($def, $slice)) {
                    return new ChangeResult('FORBIDDEN');
                }
                // the source may have changed since the first look
                if (!Definition::sourceUploadable($def->sourceType())) {
                    return new ChangeResult('NOT_UPLOADABLE');
                }
                $old = $def->stagedFile();
                $def->setProperty('upload', $name);
                $def->update(['upload']);
                return $old;
            });
        } finally {
            // also when the commit failed - no definition names the file
            if (!is_string($staged)) {
                ImportFile::delete($dir, $name);
            }
        }
        if ($staged instanceof ChangeResult) {
            return $staged;
        }
        // only once nothing names it any more; '' deletes nothing
        ImportFile::delete($dir, (string) $staged);
        $copy  = ImportFile::copy($dir, $name);
        $check = ($copy === null) ? null : self::startStored($d, $copy, $user, 'check');
        return ($check?->code === 'queued') ? new ChangeResult('CHANGED', runId: $check->runId) : new ChangeResult('CHANGED', 'NO_CHECK');
    }

    /**
     * Starts a run of the file waiting in the definition $d (stageUpload()): a dry run reads a copy
     * and the file goes on waiting; an import takes the file over - it waits no more once the run is
     * queued, and a refused start (busy, DEFINITION, ...) leaves it waiting. NEEDS_FILE when no file
     * waits. Both are stepped by the page of whoever started them, so the queue is not hurried to them.
     */
    public static function startStaged(Definition $d, bool $dry, string $user): StartResult
    {
        $slice = strtolower((string) $d->getOwnerId());
        $def   = Definition::fresh((string) $d->getId());
        if (!self::isOf($def, $slice)) {
            return new StartResult('unknown');
        }
        if (!$dry) {
            return self::startOrRefuse($d, 'run', [], Run::UPLOAD, $user, takeOver: true);
        }
        $copy = ($def->stagedFile() === '') ? null : ImportFile::copy(ImportFile::dirOf($slice), $def->stagedFile());
        return ($copy === null) ? new StartResult('invalid', reason: 'NEEDS_FILE') : self::startStored($d, $copy, $user, 'run', ['dry' => true]);
    }

    /**
     * The checks of startUpload() and stageUpload() before the file is stored, and the storing.
     * @param array<mixed> $file an entry of $_FILES; [] or one without a file chosen = none
     * @return string|StartResult the name of the stored file, or why not
     */
    private static function storeUpload(Definition $d, array $file, string $user, string $text): string|StartResult
    {
        $id    = (string) $d->getId();
        $slice = strtolower((string) $d->getOwnerId());
        $def   = Definition::fresh($id);
        if (!self::isOf($def, $slice)) {
            return new StartResult('unknown');
        }
        if (!Definition::mayUpload($user, $slice)) {
            return new StartResult('invalid', reason: 'FORBIDDEN');
        }
        if (!Definition::sourceUploadable($def->sourceType())) {
            return new StartResult('invalid', reason: 'NOT_UPLOADABLE');
        }
        // the run of the file would refuse it - said before the file is stored
        if (self::passwordsRefused($def->snapshot(), $slice, $user)) {
            return new StartResult('invalid', reason: 'READER_PASSWORD');
        }
        try {
            $maxBytes = Registry::create($def->sourceType(), Definition::settingsOf($def->snapshot()))->maxBytes();
        } catch (Throwable $e) {
            return new StartResult('invalid', reason: self::sourceFailure($id, $e), detail: SourceFailure::detailOf($e));
        }
        $dir = ImportFile::dirOf($slice);
        if ($dir !== '') {
            // what runs in error or deleted imports left, a week old
            Files::deleteTmpFiles(ImportFile::PREFIX, AA_Slice::getModule($slice));
        }
        $hasFile = ($file !== []) && (($file['error'] ?? null) !== UPLOAD_ERR_NO_FILE);
        $hasText = (trim($text) !== '');
        if ($hasFile === $hasText) {
            return new StartResult('invalid', reason: 'UPLOAD', detail: $hasFile ? 'both' : '');
        }
        $tooLarge = $hasFile
            ? (in_array($file['error'] ?? null, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || ((int) ($file['size'] ?? 0) > $maxBytes))
            : (strlen($text) > $maxBytes);
        if ($tooLarge) {
            return new StartResult('invalid', reason: 'UPLOAD', detail: 'max:' . self::limitOf($maxBytes, $hasFile));
        }
        $name = $hasFile ? ImportFile::store($file, $dir, $maxBytes) : ImportFile::storeText($text, $dir, $maxBytes);
        return $name ?? new StartResult('invalid', reason: 'UPLOAD');
    }

    /** The most a form uploading into $d may bring, in bytes: the limit of its source and PHP's limit of a form
     *  body - a body over it arrives as nothing, so the page names this one. Without $d (or with a source that
     *  cannot be created) only PHP's. */
    public static function uploadLimit(?Definition $d): int
    {
        $maxBytes = PHP_INT_MAX;
        if ($d !== null) {
            try {
                $maxBytes = Registry::create($d->sourceType(), Definition::settingsOf($d->snapshot()))->maxBytes();
            } catch (Throwable) {
                // the start says why the source fails; the limit stays that of PHP
            }
        }
        return self::limitOf($maxBytes, false);
    }

    /** $maxBytes, or a smaller limit of PHP on a form body or, for a $file, on an uploaded file (0 = none) */
    private static function limitOf(int $maxBytes, bool $file): int
    {
        $limits = [$maxBytes];
        foreach ($file ? ['upload_max_filesize', 'post_max_size'] : ['post_max_size'] as $ini) {
            $bytes = ini_parse_quantity((string) ini_get($ini));
            if ($bytes > 0) {
                $limits[] = $bytes;
            }
        }
        return min($limits);
    }

    /**
     * A run of the file stored in the upload directory of the slice as $name (ImportFile): of an
     * uploaded file (startUpload()), or of a copy of the waiting one - its check or dry run. The run
     * carries the name; a refusal, or a start that throws, deletes the file. Public for tests - PHP
     * moves no file a test hands it as uploaded.
     * @internal
     * @param string $mode run | check
     * @param array{dry?: bool} $opt [] or a dry run
     */
    public static function startStored(Definition $d, string $name, string $user, string $mode = 'run', array $opt = []): StartResult
    {
        $r = null;
        try {
            $r = self::startOrRefuse($d, $mode, $opt, Run::UPLOAD, $user, $name);
            return $r;
        } finally {
            // also when the start threw - no run carries the name
            if ($r?->code !== 'queued') {
                ImportFile::delete(ImportFile::dirOf((string) $d->getOwnerId()), $name);
            }
        }
    }

    /**
     * @param array{dry?: bool, streams?: list<string>, limit?: int} $opt
     * @param string $upload   the name of the stored file of a run with the trigger upload
     * @param bool   $takeOver the run takes over the file waiting in the definition (startStaged()) in place of $upload
     */
    private static function startOrRefuse(Definition $d, string $mode, array $opt, string $trigger, string $user, string $upload = '', bool $takeOver = false): StartResult
    {
        $fromFile = ($trigger === Run::UPLOAD);
        if (!in_array($mode, self::MODES, true) || (($mode === 'baseline') && ($trigger !== 'manual')) || ($fromFile && !in_array($mode, ['run', 'check'], true))) {
            return new StartResult('invalid', reason: 'MODE');
        }
        // a file is imported, checked or tried out - nothing else a page could ask for
        $options = ($fromFile && !in_array($opt, [[], ['dry' => true]], true)) ? null : self::options($mode, $opt);
        if ($options === null) {
            return new StartResult('invalid', reason: 'OPTIONS');
        }
        $id     = (string) $d->getId();
        $slice  = strtolower((string) $d->getOwnerId());
        $manual = ($trigger === 'manual');
        $fresh  = Definition::fresh($id);
        if (!self::isOf($fresh, $slice)) {
            return new StartResult('unknown');
        }
        // before the old runs are touched: a planned start would end a run in error, and delete its file, only to be refused
        if (Definition::sourceUploadable($fresh->sourceType()) !== $fromFile) {
            return new StartResult('invalid', reason: $fromFile ? 'NOT_UPLOADABLE' : 'NEEDS_FILE');
        }
        if (!$manual && !$fromFile && !self::isTaskOf($trigger, $slice)) {
            return new StartResult('invalid', reason: 'TRIGGER');
        }
        // the right to run imports of the slice, as for Continue and End; a planned start reads it as
        // it is now, not as the session of the queue's request keeps it
        $allowed = $fromFile ? Definition::mayUpload($user, $slice) : Definition::mayImportInto($user, $slice, !$manual);
        if (!$allowed) {
            return new StartResult('invalid', reason: 'FORBIDDEN');
        }
        try {
            BatchRun::requireTransactional([]);
        } catch (BatchFailed $e) {
            return new StartResult('invalid', reason: $e->reason);
        }
        // it refuses to run inside a transaction; the newest import stays, so the page still tells when
        // the data last changed after many checks, and so do the newest dry run and the newest checks,
        // whose rows the mapping and the source tab show - runs of a frequent plan would push them out
        [, $import, $dry, $check, $over] = Run::newestIds($id);
        $kept = array_values(array_unique(array_filter([$import, $dry, $check, $over], is_string(...))));
        Run::cleanup($id, self::KEEP_RUNS, $kept);

        return DB_AA::transaction(static function () use ($id, $slice, $mode, $options, $trigger, $manual, $fromFile, $user, $upload, $takeOver): StartResult {
            $def = Definition::fresh($id, true);
            if (!self::isOf($def, $slice)) {
                return new StartResult('unknown');
            }
            // the source may have changed since the check above
            if (Definition::sourceUploadable($def->sourceType()) !== $fromFile) {
                return new StartResult('invalid', reason: $fromFile ? 'NOT_UPLOADABLE' : 'NEEDS_FILE');
            }
            // read under the lock: a file uploaded meanwhile replaces the waiting one and deletes it
            if ($takeOver) {
                $upload = $def->stagedFile();
                if (($upload === '') || (ImportFile::path(ImportFile::dirOf($slice), $upload) === null)) {
                    return new StartResult('invalid', reason: 'NEEDS_FILE');
                }
            }
            // the switch is for the plan; who uploads a file starts it by hand
            if (!$manual && !$fromFile && !$def->isEnabled()) {
                return new StartResult('off');
            }
            $refused = ($mode === 'baseline') ? $def->manageRefusal($user) : null;
            if ($refused !== null) {
                return new StartResult('invalid', reason: $refused);
            }
            // only stageUpload() checks a file
            $newFile = $fromFile && ($mode === 'check');
            $toEnd   = [];
            $busy    = self::busy($id, $trigger, $toEnd, $newFile);
            if ($busy !== null) {
                return $busy;
            }
            $snapshot = $def->snapshot();
            if (self::passwordsRefused($snapshot, $slice, $user)) {
                return new StartResult('invalid', reason: 'READER_PASSWORD');
            }
            try {
                $settings = Definition::settingsOf($snapshot);
                $mapping  = Definition::mappingOf($snapshot);
                // a check reads the source only: what the mapping lacks does not stop it
                $problems = in_array($mode, Run::SOURCE_ONLY_MODES, true) ? [] : $mapping->runProblems($slice, Run::stores($mode, $options['dry']), Definition::runsPasswords($mapping, $user, $slice));
                // a mask the run could not read would fail it at its first step
                Definition::keyBinsOf($snapshot);
                $json     = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            } catch (SourceRefused|JsonException) {
                return new StartResult('invalid', reason: 'DEFINITION');
            }
            if ($problems) {
                return new StartResult('invalid', reason: 'DEFINITION');
            }
            if ($manual) {
                $settings = self::checkSettings($id, $def->sourceType(), $settings, $user);
                if (is_string($settings)) {
                    return new StartResult('invalid', reason: $settings);
                }
            }
            try {
                $source = Registry::create($def->sourceType(), $settings);
                // a source without versions has no state to record: a baseline would only drop versions
                if (($mode === 'baseline') && !($source instanceof Probeable)) {
                    return new StartResult('invalid', reason: 'NO_VERSIONS');
                }
                $keys = array_map('strval', array_keys(Run::streamsOf($source)));
            } catch (Throwable $e) {
                return new StartResult('invalid', reason: self::sourceFailure($id, $e), detail: SourceFailure::detailOf($e));
            }
            if ($options['streams'] !== null) {
                if (array_diff($options['streams'], $keys)) {
                    return new StartResult('invalid', reason: 'STREAMS');
                }
                $keys = array_values(array_intersect($keys, $options['streams']));
            }
            // the last moment: a start refused above must leave the old run as it was
            $busy = self::endInTheWay($toEnd, $trigger, $user, $newFile);
            if ($busy !== null) {
                return $busy;
            }
            $run = Run::start([
                'subject'        => $id,
                'user'           => $user,
                'position'       => RunCursor::START,
                'mode'           => $mode,
                'dry'            => $options['dry'] ? '1' : '',
                'limit'          => $options['limit'],
                'snapshot'       => $json,
                'stream_keys'    => json_encode($keys, JSON_THROW_ON_ERROR),
                'streams_chosen' => ($options['streams'] !== null) ? '1' : '',
                'trigger'        => $trigger,
                'upload'         => $upload,
                'replaced'       => $toEnd ? json_encode($toEnd, JSON_THROW_ON_ERROR) : '',
            ]);
            if ($takeOver) {
                // the run deletes the file at its end - it must not be taken twice
                $def->setProperty('upload', '');
                $def->update(['upload']);
            }
            if ($mode === 'baseline') {
                // the run is cleaned away with the older ones; the log keeps who recorded versions nobody imported
                AA_Log::write(Definition::BASELINE_EVENT, 'Import_' . $id, "#$id " . $run->getId() . " $user");
            }
            return new StartResult('queued', (string) $run->getId());
        });
    }

    /** Continue: a run in error goes on from its position, one waiting for a retry, hanging or whose
     *  step died tries now (BatchRun::mayResume()).
     *  A run the user may not control is unknown, as one that is not there. The caller checks the run
     *  belongs to a definition of its page's slice. */
    public static function resume(string $runId, string $user): StartResult
    {
        $r = self::resumeOrRefuse($runId, $user);
        // not a run of an uploaded file: its steps belong to the page of whoever uploaded it, in his rights
        if (($r->code === 'queued') && !(Run::get($runId)?->isUpload() ?? true)) {
            self::$waits = time();
        }
        return $r;
    }

    private static function resumeOrRefuse(string $runId, string $user): StartResult
    {
        return DB_AA::transaction(static function () use ($runId, $user): StartResult {
            $run = Run::lockForUpdate($runId);
            if (($run === null) || !$run->mayControl($user)) {
                return new StartResult('unknown');
            }
            // whoever may start it - a baseline of a source with keys is a superadmin's
            if ($run->mode() === 'baseline') {
                $def     = Definition::fresh($run->definitionId());
                $refused = ($def === null) ? 'FORBIDDEN' : $def->manageRefusal($user);
                if ($refused !== null) {
                    return new StartResult('invalid', $runId, $refused);
                }
            }
            // a manual action, as a manual start: the slices of the settings are checked for this user;
            // not for a run of an uploaded file - whoever manages the import chose them
            $snapshot = $run->snapshot();
            try {
                $settings = Definition::settingsOf($snapshot);
                $checked  = $run->isUpload() ? $settings : self::checkSettings($run->definitionId(), $snapshot['source'] ?? '', $settings, $user);
            } catch (SourceRefused) {
                $checked = 'DEFINITION';
            }
            if (is_string($checked)) {
                return new StartResult('invalid', $runId, $checked);
            }
            try {
                $run->resume($user);
            } catch (BatchFailed $e) {
                // finished for good, or its step is on its way
                $finished = in_array($run->progress($user)['role'], ['done', 'ended'], true);
                return new StartResult($finished ? 'invalid' : 'busy', $runId, $e->reason);
            }
            return new StartResult('queued', $runId);
        });
    }

    /** End: the run stops for good, what it stored stays. The caller checks the run belongs to a
     *  definition of its page's slice.
     *  @throws BatchFailed UNKNOWN when there is no such run the user may control, WRONG_STATE when it is finished */
    public static function end(string $runId, string $user): void
    {
        DB_AA::transaction(static function () use ($runId, $user): void {
            $run = Run::lockForUpdate($runId);
            if (($run === null) || !$run->mayControl($user)) {
                throw new BatchFailed('UNKNOWN');
            }
            $run->end($user);
        });
    }

    /** A check the page answered itself failed: it is over and said so, there is nothing to go on with -
     *  ended with the note CHECK_FAILED, and its copy of the file goes. So is a dry run of an uploaded
     *  file, never an import of it: that may go on. Only while it still stands in error: a Continue
     *  pressed meanwhile keeps its run. */
    public static function endFailedCheck(string $runId, string $user): void
    {
        DB_AA::transaction(static function () use ($runId, $user): void {
            $run = Run::lockForUpdate($runId);
            if (($run !== null) && (($run->mode() === 'check') || ($run->isUpload() && !$run->storesItems())) && ($run->state() === Run::ERROR) && $run->mayControl($user)) {
                $run->end($user, 'CHECK_FAILED');
            }
        });
    }

    /**
     * A new import of an uploaded CSV file into slice $slice, for whoever may upload into it
     * (Definition::mayUpload()) - so an editor of the items sets up his own. Named "Import CSV", or the
     * first of "Import CSV 2", "Import CSV 3"... the slice has not; off for planned tasks, with the
     * mapping of the source - an empty one, set on the page of the import.
     * @return ChangeResult CHANGED with the id of the new import as its detail; FORBIDDEN, NO_SOURCE,
     *                      NO_MAPPING, NAME (with why in the message) or NOT_OF_SLICE (not stored)
     */
    public static function addCsvImport(string $slice, string $user): ChangeResult
    {
        $slice = strtolower($slice);
        if (!Definition::mayUpload($user, $slice)) {
            return new ChangeResult('FORBIDDEN');
        }
        if (!isset(Registry::sources()[self::CSV_SOURCE])) {
            return new ChangeResult('NO_SOURCE');
        }
        try {
            $mapping = Registry::create(self::CSV_SOURCE, [])->defaultMapping();
        } catch (Throwable) {
            return new ChangeResult('NO_MAPPING');
        }
        $id = new_id();
        return DB_AA::transaction(static function () use ($slice, $id, $mapping): ChangeResult {
            // two users adding one at once would both find the same name free: the row of the slice lets
            // one in at a time (an existing row - FOR UPDATE on a missing one locks a gap and deadlocks)
            DB_AA::select([], 'SELECT id FROM `module` ' . DB_AA::makeWhere([['id', $slice, 'l']]) . ' FOR UPDATE');
            [$name, $why] = self::freeCsvName($slice, $id);
            if ($why !== null) {
                return new ChangeResult('NAME', '', $why);
            }
            $def = new Definition();
            $def->setNew($id, $slice, $name);
            $def->setProperty('source', self::CSV_SOURCE)->setProperty('enabled', '');
            $def->applyMapping($mapping);
            $saved = $def->save();
            return is_string($saved) ? new ChangeResult('CHANGED', $saved) : new ChangeResult('NOT_OF_SLICE');
        });
    }

    /** @return array{string, ?string} the first of "Import CSV", "Import CSV 2"... that no import of $slice
     *          but $id has, and why none is free */
    private static function freeCsvName(string $slice, string $id): array
    {
        $base  = _m('Import CSV');
        $names = [$base, ...array_map(static fn(int $i): string => "$base $i", range(2, self::CSV_NAMES))];
        $taken = Definition::namesOf($slice);
        [$name, $why] = [$base, null];
        foreach ($names as $i => $name) {
            // a name stored as it is is taken; the one picked is asked as any name is - the collation may still find it taken
            if (isset($taken[$name]) && ($i < count($names) - 1)) {
                continue;
            }
            $why = Definition::nameRefusal($slice, $id, $name);
            if ($why === null) {
                break;
            }
        }
        return [$name, $why];
    }

    /**
     * A new source or new settings: the unfinished run ends (SETTINGS_CHANGED), the stream state and
     * the catalog go, the definition takes them with the source's default mapping for them - its
     * expressions may hold a setting - all in one transaction under the lock of the definition, so
     * stream versions of the old settings never decide what the new ones import. Unchanged ones
     * change nothing (SAME), and the run goes on. A mapping edited by hand (changeMapping()) stays
     * when the source stays and it still fits the slice - CHANGED with the detail MAPPING_KEPT; it is
     * refused (MAPPING) when it no longer fits. Any other change takes defaultMapping() again. The
     * mapping of a source that gives none (MappingByHand) stays as it is, complete or not - CHANGED
     * with the detail MAPPING_BY_HAND; coming from another source it starts empty (MAPPING_EMPTIED).
     * @param array<mixed> $settings setting => text, only those the source declares
     * @param ?string $expected settingsHash() of the definition the form was made from; another one = STALE
     * @throws BatchFailed FORBIDDEN when an open run cannot be ended by this user
     */
    public static function changeSettings(Definition $d, string $source, array $settings, string $user, ?string $expected = null): ChangeResult
    {
        $id    = (string) $d->getId();
        $slice = strtolower((string) $d->getOwnerId());
        // one answer, so the page learns nothing of other slices' imports
        if (!self::isOf(Definition::fresh($id), $slice)) {
            return new ChangeResult('FORBIDDEN');
        }
        $refused = self::manageRefusal($d, $user, $source);
        if ($refused !== null) {
            return $refused;
        }
        $bad      = '';
        $settings = self::checkSettings($id, $source, $settings, $user, $bad);
        if (is_string($settings)) {
            return new ChangeResult($settings, $bad);
        }
        try {
            $new = Registry::create($source, $settings);
        } catch (Throwable $e) {
            // SETTINGS: each setting passed alone, the source refused them together
            return self::settingsRefused($id, $source, $e, 'SOURCE');
        }
        // valid UTF-8 - checkSettings() made sure
        $json = $settings ? json_encode($settings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) : '';

        return DB_AA::transaction(static function () use ($id, $slice, $source, $settings, $json, $new, $user, $expected): ChangeResult {
            $def = Definition::fresh($id, true);
            if (!self::isOf($def, $slice)) {
                return new ChangeResult('NOT_OF_SLICE');
            }
            if (($expected !== null) && !hash_equals(self::settingsHash($def), $expected)) {
                return new ChangeResult('STALE');
            }
            if (($def->sourceType() === $source) && self::sameSettings($def, $settings)) {
                return new ChangeResult('SAME');
            }
            $byHand  = ($new instanceof MappingByHand);
            $kept    = ($def->sourceType() === $source) && ($byHand || $def->isMappingEdited());
            // what happens to the mapping, and the detail of the change that says so
            [$refused, $detail] = match (true) {
                // set on the page, and a run checks it at its start
                $kept && $byHand => [null, 'MAPPING_BY_HAND'],
                $kept            => [self::editedMappingRefusal($def, $slice), 'MAPPING_KEPT'],
                // the empty mapping of a source that gives none
                $byHand          => [self::takeDefaultMapping($def, $new, $slice), 'MAPPING_EMPTIED'],
                default          => [self::takeDefaultMapping($def, $new, $slice), ''],
            };
            if ($refused !== null) {
                return $refused;
            }
            // the stored source, and the mapping it ends with: an editor's may hold no expression
            $refused = self::manageRefusal($def, $user, $source);
            if ($refused !== null) {
                return $refused;
            }
            if (!$kept) {
                $def->setProperty('mapping_edited', '');
            }
            foreach (Run::unfinished($id) as $open) {
                try {
                    Run::lockForUpdate((string) $open->getId())?->end($user, 'SETTINGS_CHANGED');
                } catch (BatchFailed $e) {
                    // done in between - nothing left to end
                    if ($e->reason !== 'WRONG_STATE') {
                        throw $e;
                    }
                }
            }
            StreamState::deleteFor($id);
            Catalog::deleteFor($id);
            $def->setProperty('source', $source)->setProperty('settings', $json);
            $def->update([...Definition::MAPPING_PROPS, 'mapping_edited', 'source', 'settings']);
            return new ChangeResult('CHANGED', $detail);
        });
    }

    /**
     * The name of the import and whether planned tasks may start it - what else a stored import has
     * besides its source and mapping. No run is touched: a run carries the id, and a start by hand
     * needs no "enabled". The same values change nothing (SAME); a name the slice cannot take is NAME
     * with why in the message - asked only of a new name, so an import whose stored name is no longer
     * allowed can still be switched off.
     * @param ?string $name null = as stored: the switch of the planned starts sends no name
     * @param ?bool $enabled null = as stored: the form of the name has no switch. The switch is for the
     *                      planned tasks, so only whoever imports into the slice sends it - else FORBIDDEN
     * @param ?string $expected basicsHash() of the definition the form was made from; another one = STALE
     */
    public static function changeBasics(Definition $d, ?string $name, ?bool $enabled, string $user, ?string $expected = null): ChangeResult
    {
        $id    = (string) $d->getId();
        $slice = strtolower((string) $d->getOwnerId());
        // one answer, so the page learns nothing of other slices' imports
        if (!self::isOf(Definition::fresh($id), $slice)) {
            return new ChangeResult('FORBIDDEN');
        }
        $refused = self::manageRefusal($d, $user);
        if ($refused !== null) {
            return $refused;
        }
        if (($enabled !== null) && !Definition::mayImportInto($user, $slice)) {
            return new ChangeResult('FORBIDDEN');
        }
        $name = ($name === null) ? null : trim($name);

        return DB_AA::transaction(static function () use ($id, $slice, $name, $enabled, $user, $expected): ChangeResult {
            $def = Definition::fresh($id, true);
            if (!self::isOf($def, $slice)) {
                return new ChangeResult('NOT_OF_SLICE');
            }
            // the mapping may have got an expression meanwhile
            $refused = self::manageRefusal($def, $user);
            if ($refused !== null) {
                return $refused;
            }
            // a page left open must not undo what another user saved meanwhile
            if (($expected !== null) && !hash_equals(self::basicsHash($def), $expected)) {
                return new ChangeResult('STALE');
            }
            $enabled ??= $def->isEnabled();
            $name    ??= (string) $def->getName();
            $renamed   = (string) $def->getName() !== $name;
            if (!$renamed && ($def->isEnabled() === $enabled)) {
                return new ChangeResult('SAME');
            }
            $why = $renamed ? Definition::nameRefusal($slice, $id, $name) : null;
            if ($why !== null) {
                return new ChangeResult('NAME', '', $why);
            }
            $def->setName($name)->setProperty('enabled', $enabled ? '1' : '');
            $def->update(['aa_name', 'enabled']);
            return new ChangeResult('CHANGED');
        });
    }

    /** the name, "Enabled" and the source of a definition as stored: what the form of the name and the
     *  switch of the planned starts carry to tell the definition they were made from */
    public static function basicsHash(Definition $def): string
    {
        return hash('sha256', $def->getName() . "\0" . ($def->isEnabled() ? '1' : '') . "\0" . $def->sourceType());
    }

    /** The source and settings of a definition as stored, or of the copy a run works with: what a
     *  settings form carries to tell the definition it was made from, and what tells a run of the
     *  settings in force from one of older ones. */
    public static function settingsHash(Definition|Run $of): string
    {
        $snapshot = $of->snapshot();
        return hash('sha256', ($snapshot['source'] ?? '') . "\0" . ($snapshot['settings'] ?? ''));
    }

    /** The mapping of a definition as stored, or of the copy a run works with: what the mapping form
     *  carries to tell the definition it was made from. A property a run's older copy lacks reads as
     *  '' - else the same mapping would look like another one. */
    public static function mappingHash(Definition|Run $of): string
    {
        $snapshot = $of->snapshot();
        $values   = array_map(static fn(string $p): string => $snapshot[$p] ?? '', Definition::MAPPING_PROPS);
        // the expressions are free text - no separator could tell where one ends
        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** Definition::manageRefusal() as a result */
    private static function manageRefusal(Definition $d, string $user, ?string $source = null): ?ChangeResult
    {
        $code = $d->manageRefusal($user, $source);
        return ($code === null) ? null : new ChangeResult($code);
    }

    /**
     * "Reset mapping": the mapping, key, store mode, validation, expression after a stream and filter the
     * source gives for the stored settings - which the user must be allowed to set - with the key looking
     * where the source says. A new mapping drops the stream state in the same transaction: its versions
     * were read with the old one, and a changed run would skip those streams for good. So it waits for a
     * run in the way of a start by hand (BUSY), which would record them again; the catalog stays. The same
     * mapping changes nothing (SAME), unless it was edited by hand: then the reset drops only the mark, so
     * new settings change it again (CHANGED with the detail MARK_ONLY) - the stream state stays true.
     * A source that gives no mapping (MappingByHand) has nothing to reset it from: BY_HAND - unless the
     * stored mapping cannot be read, which the reset then replaces by the empty one.
     */
    public static function resetMapping(Definition $d, string $user): ChangeResult
    {
        $id    = (string) $d->getId();
        $slice = strtolower((string) $d->getOwnerId());
        $refused = self::manageRefusal($d, $user);
        if ($refused !== null) {
            return $refused;
        }
        return DB_AA::transaction(static function () use ($id, $slice, $user): ChangeResult {
            $def = Definition::fresh($id, true);
            if (!self::isOf($def, $slice)) {
                return new ChangeResult('NOT_OF_SLICE');
            }
            // a mapping set on the page is not replaced by the empty one of its source - unless it
            // cannot be read, when that is the one way to set it again
            if (Definition::sourceMappingByHand($def->sourceType()) && self::mappingReadable($def)) {
                return new ChangeResult('BY_HAND');
            }
            $bad = '';
            try {
                $settings = self::checkSettings($id, $def->sourceType(), Definition::settingsOf($def->snapshot()), $user, $bad);
            } catch (SourceRefused) {
                $settings = 'SETTINGS';
            }
            if (is_string($settings)) {
                return new ChangeResult($settings, $bad);
            }
            try {
                $source = Registry::create($def->sourceType(), $settings);
            } catch (Throwable $e) {
                return self::settingsRefused($id, $def->sourceType(), $e, 'NO_MAPPING');
            }
            $stored  = self::mappingProps($def);
            $edited  = $def->isMappingEdited();
            $refused = self::takeDefaultMapping($def, $source, $slice) ?? self::manageRefusal($def, $user);
            if ($refused !== null) {
                return $refused;
            }
            $same = (self::mappingProps($def) === $stored);
            if ($same && !$edited) {
                return new ChangeResult('SAME');
            }
            if ($same) {
                // the mark is not in a run's copy: no run is in the way
                $def->setProperty('mapping_edited', '');
                $def->update(['mapping_edited']);
                return new ChangeResult('CHANGED', 'MARK_ONLY');
            }
            return self::storeMapping($def, $id, '');
        });
    }

    /**
     * "Save mapping": $m becomes the mapping of the definition, marked as edited by hand, so new
     * settings of the same source no longer replace it (changeSettings()). As resetMapping(): for
     * whoever may manage the definition; the stream state goes in the same transaction, a run in the
     * way refuses it (BUSY) and an open run keeps working with its own copy. No code of the source runs.
     * @param ?int $keyBins AA_BIN_* mask the key looks in, stored with the mapping; null = as the source says
     * @param ?string $expected mappingHash() of the definition the form was made from; another one = STALE
     * @return ChangeResult CHANGED, SAME (the stored mapping already), STALE, MAPPING (with the problems
     *                      of $m), BUSY, or a refusal of manageRefusal() - of the stored mapping and of $m,
     *                      EXPRESSION for an editor's expression - / NOT_OF_SLICE
     */
    public static function changeMapping(Definition $d, Mapping $m, ?int $keyBins, string $user, ?string $expected = null): ChangeResult
    {
        $id    = (string) $d->getId();
        $slice = strtolower((string) $d->getOwnerId());
        $refused = self::manageRefusal($d, $user);
        if ($refused !== null) {
            return $refused;
        }
        if (($keyBins !== null) && !Definition::isKeyBinsMask($keyBins)) {
            return new ChangeResult('MAPPING', Mapping::joinProblems(['KEY_BINS']));
        }
        return DB_AA::transaction(static function () use ($id, $slice, $m, $keyBins, $user, $expected): ChangeResult {
            $def = Definition::fresh($id, true);
            if (!self::isOf($def, $slice)) {
                return new ChangeResult('NOT_OF_SLICE');
            }
            // the source may have changed meanwhile to one only a superadmin manages
            $refused = self::manageRefusal($def, $user);
            if ($refused !== null) {
                return $refused;
            }
            if (($expected !== null) && !hash_equals(self::mappingHash($def), $expected)) {
                return new ChangeResult('STALE');
            }
            // the user's own rows: a password only of whoever manages the feeding
            $misfit = self::misfit($m, $slice, Definition::mayImportInto($user, $slice));
            if ($misfit !== null) {
                return $misfit;
            }
            $stored = self::mappingProps($def);
            $def->applyMapping($m);
            // an expression of a forged post, too, is refused to whoever may not write them
            $refused = self::manageRefusal($def, $user);
            if ($refused !== null) {
                return $refused;
            }
            $def->setProperty('key_bins', ($keyBins === null) ? '' : (string) $keyBins);
            // saving the form unchanged must not take the mapping from the source's hands
            if (self::mappingProps($def) === $stored) {
                return new ChangeResult('SAME');
            }
            return self::storeMapping($def, $id, '1');
        });
    }

    /**
     * Stores the mapping set into $def, marked as edited by hand ('1') or not (''), and drops the
     * stream state it was read with - unless a run is in the way (BUSY).
     */
    private static function storeMapping(Definition $def, string $id, string $edited): ChangeResult
    {
        $toEnd = [];
        $busy  = self::busy($id, 'manual', $toEnd);
        if ($busy !== null) {
            return new ChangeResult('BUSY', $busy->reason);
        }
        StreamState::deleteFor($id);
        $def->setProperty('mapping_edited', $edited);
        $def->update([...Definition::MAPPING_PROPS, 'mapping_edited']);
        return new ChangeResult('CHANGED');
    }

    /**
     * Add/Update of a catalog entry: the source turns the entry the last check stored under $key into
     * a stream - only the key comes from the request. As other changes of what runs are made of, for
     * whoever may manage the definition and set its settings, and he must edit all items of the slice
     * the source writes to. Runs the source's own code, which writes through storeItem() itself.
     * Not while a run is in the way of a start by hand (busy()): the new stream would change the
     * streams it goes through, or a step still finishing would store with the old ones. No lock is
     * held over the call - the lock of the definition for up to ADOPT_SECONDS of network would stop
     * every start and step; a change of the settings meanwhile only lets the source write with the old
     * ones into the slice whose rights were checked.
     * @return ChangeResult CHANGED; NO_ENTRY, NOT_ADOPTABLE, ADOPT_SLICE, BUSY (with the state of the
     *                      open run, or LEASE), a refusal of manageRefusal() or checkSettings(), TRANSPORT when
     *                      the time ran out, or the code of a failure of the source
     */
    public static function adopt(Definition $d, string $key, string $user): ChangeResult
    {
        $id  = (string) $d->getId();
        $def = Definition::fresh($id);
        if (!self::isOf($def, strtolower((string) $d->getOwnerId()))) {
            return new ChangeResult('FORBIDDEN');
        }
        // it runs the source as a start from the network does - never an editor's
        if (!Definition::mayImportInto($user, strtolower((string) $d->getOwnerId()))) {
            return new ChangeResult('FORBIDDEN');
        }
        $refused = self::manageRefusal($def, $user);
        if ($refused !== null) {
            return $refused;
        }
        // in the way as of a start by hand - so the two cannot drift apart
        $toEnd = [];
        $busy  = self::busy($id, 'manual', $toEnd);
        if ($busy !== null) {
            return new ChangeResult('BUSY', $busy->reason);
        }
        $entry = Catalog::forDefinition($id)?->entry($key);
        if ($entry === null) {
            return new ChangeResult('NO_ENTRY');
        }
        try {
            $settings = self::checkSettings($id, $def->sourceType(), Definition::settingsOf($def->snapshot()), $user);
        } catch (SourceRefused) {
            $settings = 'SETTINGS';
        }
        if (is_string($settings)) {
            return new ChangeResult($settings);
        }
        try {
            $source = Registry::create($def->sourceType(), $settings);
            if (!($source instanceof CatalogAdoptable)) {
                return new ChangeResult('NOT_ADOPTABLE');
            }
            $slice = $source->adoptSlice();
            if (!is_long_id($slice) || !CheckPerms($user, 'slice', strtolower($slice), PS_EDIT_ALL_ITEMS)) {
                return new ChangeResult('ADOPT_SLICE');
            }
            $source->adopt($entry, Context::forSource($source, Definition::sourceCredentials($def->sourceType()), new BatchBudget(microtime(true) + self::ADOPT_SECONDS)));
        } catch (BatchBudgetSpent) {
            // the time ran out: no answer in time, not a bug of the source
            return new ChangeResult('TRANSPORT');
        } catch (Throwable $e) {
            return new ChangeResult(self::sourceFailure($id, $e), SourceFailure::detailOf($e));
        }
        return new ChangeResult('CHANGED');
    }

    /**
     * Whether the unfinished run $r keeps a new run of its definition from starting. For a manual
     * start each one does - the user ends it or lets it go on. A planned start, and a new uploaded
     * file, end a run in error or hanging instead, else one outage of the source would stop the
     * planned imports for good - but never one whose step may still be working: both would store
     * the same items. The check of a new file ($newFile) ends a check or a dry run of the file it replaced.
     */
    private static function blocking(Run $r, string $trigger, int $now, bool $newFile = false): bool
    {
        if ($r->stepMayStillWork($now)) {
            return true;
        }
        // it reads the file a new one replaced
        if ($newFile && $r->isUpload() && !$r->storesItems()) {
            return false;
        }
        if (!str_starts_with($trigger, 'plan:') && ($trigger !== Run::UPLOAD)) {
            return true;
        }
        return ($r->state() !== Run::ERROR) && !$r->isStuck($now);
    }

    /**
     * busy when a run is in the way: unfinished, or ended while a step may still store items with its snapshot
     * @param list<string> $toEnd the runs a planned start ends
     * @param bool $newFile see blocking()
     */
    private static function busy(string $id, string $trigger, array &$toEnd, bool $newFile = false): ?StartResult
    {
        $now = Run::clock();
        foreach (Run::unfinished($id) as $run) {
            if (self::blocking($run, $trigger, $now, $newFile)) {
                return new StartResult('busy', (string) $run->getId(), $run->state());
            }
            $toEnd[] = (string) $run->getId();
        }
        $leased = Run::leasedOf($id, $now);
        return $leased ? new StartResult('busy', $leased[0], 'LEASE') : null;
    }

    /** Ends the runs busy() let a planned start end. Each is decided again under its lock - a step
     *  or a Continue may have taken it since - and all of them before the first is ended: a refusal
     *  ends none. The answer when one is in the way now, else null.
     *  @param list<string> $toEnd left with the runs it ended  @param bool $newFile see blocking() */
    private static function endInTheWay(array &$toEnd, string $trigger, string $user, bool $newFile = false): ?StartResult
    {
        $now  = Run::clock();
        $runs = [];
        foreach ($toEnd as $runId) {
            $run = Run::lockForUpdate($runId);
            if ($run === null) {
                continue;
            }
            if (in_array($run->state(), [Run::DONE, Run::ENDED], true)) {
                if ($run->hasLiveLease($now)) {
                    return new StartResult('busy', $runId, 'LEASE');
                }
                continue;
            }
            if (self::blocking($run, $trigger, $now, $newFile)) {
                return new StartResult('busy', $runId, $run->state());
            }
            // whoever set the plan has lost the right to the imports of the slice
            if (!$run->mayControl($user)) {
                return new StartResult('invalid', reason: 'FORBIDDEN');
            }
            $runs[] = $run;
        }
        foreach ($runs as $run) {
            $run->end($user, ($trigger === Run::UPLOAD) ? 'UPLOAD_START' : 'SCHEDULED_START');
        }
        $toEnd = array_map(static fn(Run $run): string => (string) $run->getId(), $runs);
        return null;
    }

    /** A planned start comes from a task of the slice. A task run on an event never imports: the import
     *  saves items, and the event would run the task again. */
    private static function isTaskOf(string $trigger, string $slice): bool
    {
        [$kind, $task] = explode(':', $trigger);
        if ($kind !== 'plan') {
            return false;
        }
        $rows = DB_AA::select(['property' => 'value'], 'SELECT property, value FROM `object_text`', [['object_id', $task], ['property', ['aa_type', 'aa_owner']]]);
        return (($rows['aa_type'] ?? '') === \AA_Plannedtask::class) && (strtolower((string) ($rows['aa_owner'] ?? '')) === $slice);
    }

    /** @return array<string, string> the properties of Definition::MAPPING_PROPS, as stored */
    private static function mappingProps(Definition $def): array
    {
        return array_intersect_key($def->snapshot(), array_flip(Definition::MAPPING_PROPS));
    }

    /** Why the mapping edited by hand that $def keeps does not fit the slice (any more); null = it fits */
    private static function editedMappingRefusal(Definition $def, string $slice): ?ChangeResult
    {
        try {
            $mapping = $def->mapping();
        } catch (SourceRefused) {
            // only a reset from the source repairs it
            return new ChangeResult('DEFINITION');
        }
        return self::misfit($mapping, $slice, true);
    }

    /** Whether the mapping of $snapshot fills the password of a reader and $user may not run it
     *  (Definition::runsPasswords()); one that cannot be read the start refuses anyway
     *  @param array<string, string> $snapshot */
    private static function passwordsRefused(array $snapshot, string $slice, string $user): bool
    {
        try {
            $mapping = Definition::mappingOf($snapshot);
        } catch (SourceRefused) {
            return false;
        }
        return $mapping->fillsPassword($slice) && !Definition::runsPasswords($mapping, $user, $slice);
    }

    /** MAPPING with the problems of $mapping in slice $slice, or null when it fits
     *  @param bool $passwords see Mapping::problems() */
    private static function misfit(Mapping $mapping, string $slice, bool $passwords): ?ChangeResult
    {
        $problems = $mapping->problems($slice, $passwords);
        return $problems ? new ChangeResult('MAPPING', Mapping::joinProblems($problems, $mapping->problemFields($slice, $passwords))) : null;
    }

    /** whether the stored mapping and the bins of its key can be read */
    private static function mappingReadable(Definition $def): bool
    {
        try {
            $def->mapping();
            $def->keyBins();
            return true;
        } catch (SourceRefused) {
            return false;
        }
    }

    /** The source's default mapping into $def, unless it does not fit the slice - it would only refuse every start.
     *  The empty one of a source that gives none (MappingByHand) is taken as it is: the page completes it.
     *  @return ?ChangeResult why not */
    private static function takeDefaultMapping(Definition $def, SourceInterface $source, string $slice): ?ChangeResult
    {
        try {
            $mapping = $source->defaultMapping();
        } catch (Throwable $e) {
            self::sourceFailure((string) $def->getId(), $e);
            return new ChangeResult('NO_MAPPING');
        }
        // the code of the source, not a user, wrote it
        $misfit = ($source instanceof MappingByHand) ? null : self::misfit($mapping, $slice, true);
        if ($misfit !== null) {
            return $misfit;
        }
        $def->applyMapping($mapping);
        // the source's mapping looks for the key where the source says
        $def->setProperty('key_bins', '');
        return null;
    }

    /**
     * Each setting by the validator of the property the source declares for it - which may normalise
     * it (a slice id loses its spaces) - and each slice it names one the user imports into. A setting
     * left blank, or a bool one switched off, is not stored (isUnset()): a form posts every field it
     * has, and the stored settings must not change only by the empty ones.
     * @param array<mixed> $settings
     * @param string $bad set to the label of the setting refused with SETTINGS or SLICE
     * @return array<string, string>|string the settings to store, or why not: NO_SOURCE, SETTINGS, SLICE,
     *                                      SOURCE (the source's code failed)
     */
    private static function checkSettings(string $id, string $source, array $settings, string $user, string &$bad = ''): array|string
    {
        $class = Registry::sources()[$source] ?? null;
        if ($class === null) {
            return 'NO_SOURCE';
        }
        try {
            $declared = $class::getClassProperties();
        } catch (Throwable $e) {
            return self::sourceFailure($id, $e);
        }
        $checked = [];
        foreach ($settings as $name => $value) {
            $property = $declared[$name] ?? null;
            $bad      = ($property instanceof \AA_Property) ? (string) $property->getName() : (string) $name;
            if (!($property instanceof \AA_Property) || !is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
                return 'SETTINGS';
            }
            $validator = $property->getValidator();
            if ($validator->varempty($value)) {
                continue;
            }
            // a validator that fails without a word must not pass on the one before
            \AA_Validate::lastErr(0, '');
            if (!$validator->validate($value)) {
                return 'SETTINGS';
            }
            // int, bool and date validators hand back an int
            $value = (string) $value;
            if ((mb_strlen($value) > self::MAX_SETTING) && !($validator->getHtmlInputAttr()['maxlength'] ?? 0)) {
                return 'SETTINGS';
            }
            // however the source declared it, and wherever in the value - SliceIdSetting is the strict way
            foreach (self::slicesIn($value) as $named) {
                if (!Definition::mayImportInto($user, $named)) {
                    return 'SLICE';
                }
            }
            if (!self::isUnset($property, $value)) {
                $checked[(string) $name] = $value;
            }
        }
        $bad = '';
        return $checked;
    }

    /** Blank, or a bool setting switched off - an unchecked checkbox posts 0. To a source, off and
     *  absent are the same, so neither is stored. */
    private static function isUnset(\AA_Property $property, string $value): bool
    {
        return (trim($value) === '') || (($property->getType() === 'bool') && ($value === '0'));
    }

    /** @return list<string> the slices whose ids stand anywhere in $value, however written - a
     *                       command such as {ids:} splits a value and reads each */
    private static function slicesIn(string $value): array
    {
        preg_match_all('/(?<![0-9a-f])[0-9a-f]{32}(?![0-9a-f])/i', $value, $found);
        $ids = array_unique(array_map('strtolower', $found[0]));
        return array_values(array_filter($ids, static fn(string $id): bool => DB_AA::test('module', [['id', $id, 'l'], ['type', 'S']])));
    }

    /** SETTINGS with the source's own words (Definition::refusalWords()) when fromSettings() of $source
     *  refused the settings together, else $otherwise */
    private static function settingsRefused(string $id, string $source, Throwable $e, string $otherwise): ChangeResult
    {
        if ((self::sourceFailure($id, $e) !== 'SETTINGS') || !($e instanceof SourceFailure)) {
            return new ChangeResult($otherwise);
        }
        return new ChangeResult('SETTINGS', '', Definition::refusalWords($source, $e));
    }

    /** The code of a failure of the source's own code. A bug is logged (class and line, never its
     *  text); a refusal is the caller's to show. */
    private static function sourceFailure(string $id, Throwable $e): string
    {
        if (!($e instanceof SourceFailure)) {
            Definition::logError($id, $e);
        }
        return ($e instanceof SourceFailure) ? $e->reason : 'SOURCE';
    }

    /**
     * @param array<mixed> $opt
     * @return ?array{dry: bool, streams: ?list<string>, limit: string} null when not valid
     */
    private static function options(string $mode, array $opt): ?array
    {
        if (array_diff_key($opt, ['dry' => 0, 'streams' => 0, 'limit' => 0])) {
            return null;
        }
        $dry   = $opt['dry'] ?? false;
        $limit = $opt['limit'] ?? null;
        if (!is_bool($dry) || (($limit !== null) && (!is_int($limit) || ($limit < 1)))) {
            return null;
        }
        // these store nothing in the slice to try out - the run would end them in error
        if ($dry && in_array($mode, Run::SOURCE_ONLY_MODES, true)) {
            return null;
        }
        $streams = null;
        if (isset($opt['streams'])) {
            if (!is_array($opt['streams']) || !$opt['streams'] || !array_is_list($opt['streams'])) {
                return null;
            }
            $streams = [];
            foreach ($opt['streams'] as $key) {
                if (!is_string($key)) {
                    return null;
                }
                $streams[] = $key;
            }
        }
        return ['dry' => $dry, 'streams' => $streams, 'limit' => (string) ($limit ?? ($dry ? self::DRY_LIMIT : ''))];
    }

    /** Whether the stored settings are $settings (from checkSettings()), the unset ones of older
     *  stored settings left out as checkSettings() leaves them out. A setting at its default is the
     *  same as none: the form shows the default for a setting never stored.
     *  @param array<string, string> $settings */
    private static function sameSettings(Definition $def, array $settings): bool
    {
        try {
            $stored   = Definition::settingsOf($def->snapshot());
            $class    = Registry::sources()[$def->sourceType()] ?? null;
            $declared = ($class === null) ? [] : $class::getClassProperties();
        } catch (Throwable) {
            return false;
        }
        foreach ($stored as $name => $value) {
            $property = $declared[$name] ?? null;
            if (($property instanceof \AA_Property) ? self::isUnset($property, $value) : (trim($value) === '')) {
                unset($stored[$name]);
            }
        }
        $stored   = self::withoutDefaults($stored, $declared);
        $settings = self::withoutDefaults($settings, $declared);
        ksort($stored);
        ksort($settings);
        return $stored === $settings;
    }

    /** @param array<string, string> $settings  @param array<mixed> $declared the properties of the source
     *  @return array<string, string> $settings without those at the default of their property */
    private static function withoutDefaults(array $settings, array $declared): array
    {
        foreach ($settings as $name => $value) {
            $property = $declared[$name] ?? null;
            if (($property instanceof \AA_Property) && ($value === self::settingDefault($property))) {
                unset($settings[$name]);
            }
        }
        return $settings;
    }

    /** What a source reads for a setting left blank (SourceInterface::getClassProperties()); null =
     *  none. Never for a bool: blank is off there, a default on could never be switched off. */
    public static function settingDefault(\AA_Property $property): ?string
    {
        $default = $property->getDefault();
        return (($default === null) || $default->isEmpty() || ($property->getType() === 'bool')) ? null : (string) $default->getValue();
    }

    /** @phpstan-assert-if-true Definition $def */
    private static function isOf(?Definition $def, string $slice): bool
    {
        return ($def !== null) && (strtolower((string) $def->getOwnerId()) === $slice);
    }
}
