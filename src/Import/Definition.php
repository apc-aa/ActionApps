<?php

declare(strict_types=1);

namespace AA\Import;

use AA;
use AA\Expand\InternalExpandInterface;
use AA\IO\DB\DB_AA;
use AA\IO\Grabber\ObjectForm;
use AA\IO\ImportFile;
use AA\IO\SourceFailure;
use AA\IO\SourceRefused;
use AA\Later\BatchBudget;
use AA\Later\BatchFailed;
use AA\Later\BatchRun;
use AA\Later\Toexecute;
use AA\Managed;
use AA\Manager;
use AA\Manageraction\AbstractManageraction;
use AA\Manageraction\Import_Delete;
use AA\Manageraction\Import_Run;
use AA\Manageraction\Manageractions;
use AA\Util\Searchfields;
use AA\Widget\ChbWidget;
use AA_Content;
use AA_Form;
use AA_Log;
use AA_Object;
use AA_Plannedtask;
use AA_Property;
use JsonException;
use LogicException;
use Throwable;

/**
 * An import definition: which source fills the slice that owns it, with which settings and mapping.
 * Every property is text, so the whole record lies in object_text. Settings never hold a secret -
 * keys come through AA\Credential.
 *
 * The Manager form edits only the name, the source of a new definition and "enabled". Saving an
 * existing definition therefore rewrites only the name and "enabled", under the lock a starting run
 * takes; settings and mapping change through update() in the import detail - so neither a form
 * opened earlier nor a forged field can overwrite them.
 */
final class Definition extends AA_Object implements InternalExpandInterface
{
    /** log type of a failure of the imports outside a queue step (log.type is varbinary(10)) */
    public const ERROR_EVENT = 'IMPORT_ERR';

    /** the AA log type of a baseline started - who recorded versions no run imported */
    public const BASELINE_EVENT = 'IMPORT_BL';

    /** what applyMapping() sets, and where the key looks - saved, reset and compared as one */
    public const MAPPING_PROPS = ['mapping', 'key_fields', 'store_mode', 'validate', 'after_stream', 'filter', 'key_bins', 'id_column', 'update_mode', 'silent'];

    /** what a run works with - the same for its whole life, whatever is changed in the meantime */
    private const SNAPSHOT = ['source', 'settings', ...self::MAPPING_PROPS];

    /** type of the source: core:<name> | custom:<name> */
    protected $source = '';
    /** JSON object of the source's settings */
    protected $settings = '';
    /** JSON {"rows": [...]} of Mapping */
    protected $mapping = '';
    /** JSON list of field ids */
    protected $key_fields = '';
    /** one of Mapping::STORE_MODES */
    protected $store_mode = '';
    /** JSON list of validation expressions */
    protected $validate = '';
    /** expression run after a stream */
    protected $after_stream = '';
    /** expression over a source item; '' or 0 leaves it out. Evaluated as a template, so a source never
     *  builds it from its settings or data */
    protected $filter = '';
    /** '1' = a planned task starts it; by hand it runs always */
    protected $enabled = '';
    /** '1' = the mapping was saved by hand, so new settings of the same source keep it; '' = the source's */
    protected $mapping_edited = '';
    /** AA_BIN_* mask as text: the bins the key looks for a stored item in; '' = as the source says */
    protected $key_bins = '';
    /** the column of the source holding the id of the item, the key in place of key_fields; '' = none */
    protected $id_column = '';
    /** how an item the key finds is updated (Mapping::UPDATE_MODES); '' = update, as every import before it */
    protected $update_mode = '';
    /** '1' = the import stores without feeding and events, the date of the last edit kept; '' = as every import before it */
    protected $silent = '';
    /** the file uploaded for a source fed by one, waiting for its run (ImportFile::newName()); '' = none.
     *  No run's snapshot: a check or dry run reads a copy, the import takes it over (Service::startStaged()) */
    protected $upload = '';

    /** set by factoryFromForm() when the source gave no default mapping */
    private bool $noDefaultMapping = false;

    /** lastAdded() */
    private static ?string $added = null;

    public static function getClassProperties(): array
    {
        $sources = static fn(): array => array_map(static fn(string $class): string => $class::name(), self::sourcesFor(AuthGetUid()));
        return [
            'source'       => new AA_Property('source', _m('Source'), 'string', false, true, ['enum', $sources], true),
            'settings'     => new AA_Property('settings', _m('Settings'), 'text', false, true, 'text'),
            'mapping'      => new AA_Property('mapping', _m('Mapping'), 'text', false, true, 'text'),
            'key_fields'   => new AA_Property('key_fields', _m('Key fields'), 'text', false, true, 'text'),
            'store_mode'   => new AA_Property('store_mode', _m('Store mode'), 'string', false, true, 'text'),
            'validate'     => new AA_Property('validate', _m('Validation'), 'text', false, true, 'text'),
            'after_stream' => new AA_Property('after_stream', _m('After a stream'), 'text', false, true, 'text'),
            'filter'       => new AA_Property('filter', _m('Filter'), 'text', false, true, 'text'),
            'enabled'      => new AA_Property('enabled', _m('Enabled'), 'string', false, true, 'text'),
            'mapping_edited' => new AA_Property('mapping_edited', _m('Mapping edited'), 'string', false, true, 'text'),
            'key_bins'     => new AA_Property('key_bins', _m('Key looks in'), 'string', false, true, 'text'),
            'id_column'    => new AA_Property('id_column', _m('Item id column'), 'text', false, true, 'text'),
            'update_mode'  => new AA_Property('update_mode', _m('Update mode'), 'string', false, true, 'text'),
            'silent'       => new AA_Property('silent', _m('Silently'), 'string', false, true, 'text'),
            'upload'       => new AA_Property('upload', _m('Waiting file'), 'string', false, true, 'text'),
        ];
    }

    /** the runs, the stream state and the catalog go with the definition */
    protected static function deleteAction(): AbstractManageraction
    {
        return new Import_Delete('DeleteObject');
    }

    /** The form that adds an import. The rest - and all of a stored import - is edited in the import
     *  detail, which knows the source. */
    public static function addFormrows(AA_Form $form): void
    {
        self::getPropertyObject('aa_name')?->addPropertyFormrows($form);
        $properties = self::getClassProperties();
        $properties['source']->addPropertyFormrows($form);
        $properties['enabled']->addPropertyFormrows($form, new ChbWidget());
    }

    /** The Manager of imports: it may search and list a definition by its name, source and "enabled"
     *  only - the settings and the expressions are shown by the import detail - and it runs them. */
    public static function getManagerConf(?Manageractions $actions = null, ?Manageractions $switches = null): Managed
    {
        $actions ??= new Manageractions();
        $actions->addAction(new Import_Run(Import_Run::ID));
        $managed    = parent::getManagerConf($actions, $switches);
        // a stored import is renamed and switched in its detail (Service::changeBasics()): the form here only adds one
        $managed->setAction('edit', false);
        $settings   = $managed->getSettings();
        $properties = self::getClassProperties();
        $settings['searchbar']['fields'] = Searchfields::factoryFromProperties(['aa_name' => self::getPropertyObject('aa_name'), 'source' => $properties['source'], 'enabled' => $properties['enabled']]);
        $settings['itemview']['format']['noitem_msg'] = _m('The slice has no import yet.') . '<br>';
        return $managed->setSettings($settings);
    }

    protected static function getManagerTopHtml($fields): string
    {
        $heads = ['', _m('Import'), _m('Where the data come from'), _m('Status'), _m('Runs'), _m('Starts'), _m('Action')];
        return '
          <table class="aa-import-list">
          <thead>
            <tr>
              <th scope=col><span class="aa-import-sr">' . safe(_m('Select')) . '</span></th>
<th scope=col>' . implode("</th>\n<th scope=col>", array_slice($heads, 1)) . '</th>
            </tr>
          </thead><tbody>
            ';
    }

    /** The name leads and links to the detail, where the import is also renamed and switched on or
     *  off - the form here only adds one. Detail is a link that only reads; Run and
     *  Delete are buttons that POST. An import fed by a file gets the link to its upload form in place
     *  of Run, which would only be refused (the condition of the Run button, Import_Run). The slice
     *  tells the imports apart on the overview of all slices; each cell carries its label for the
     *  stacked layout of a narrow screen. */
    protected static function getManagerRowHtml($fields, $aliases, $buttons): string
    {
        $url     = get_admin_url('se_dataimport.php', ['change_id=_#AA_OWNER', 'id=_#AA_ID___']);
        $name    = a_href($url, '_#AA_NAME_', ['class' => 'aa-import-name']);
        $detail  = a_href($url, _m('Detail'), ['class' => 'aa-button-show']);
        $cell    = static fn(string $info): string => '{internal:' . self::class . ':' . $info . '}';
        $actions = [$buttons[Import_Run::ID] ?? '', $cell('upload'), $detail, $buttons['DeleteObject'] ?? ''];
        $label   = static fn(string $text): string => ' data-label="' . safe($text) . '"';
        return '
            <tr>
              <td class="aa-import-sel"><input name="chb[x_#AA_ID___]" value="" type="checkbox"></td>
              <td class="aa-import-lead"' . $label(_m('Import')) . '>' . $name . '<small class="aa-import-sub">' . _m('into the slice %1', ['<span title="_#AA_OWNER">_#AA_OW_NM</span>']) . '</small></td>
              <td' . $label(_m('Where the data come from')) . '>' . $cell('from') . '</td>
              <td' . $label(_m('Status')) . '>' . $cell('status') . '</td>
              <td' . $label(_m('Runs')) . '>' . $cell('runs') . $cell('lastrun') . '</td>
              <td' . $label(_m('Starts')) . '>' . $cell('nextplan') . '</td>
              <td class="aa-import-act"' . $label(_m('Action')) . '>' . implode(' ', array_filter($actions)) . '</td>
            </tr>
            ';
    }

    /** The cells of the imports Manager: source, where the data come from (from), status, how many runs
     *  (runs), lastrun, nextplan, how it starts (start: run or upload) and the link to the upload form
     *  of an import fed by a file (upload) - HTML, every value escaped. {internal} works in any
     *  template, so it gives only what the list shows. */
    public static function internal_expand(?AA_Content $content, ...$params): string
    {
        $id = (string) $content?->getId();
        if (($content === null) || (preg_match('/^[0-9a-f]{32}\z/', $id) !== 1)) {
            return '';
        }
        $now    = Run::clock();
        $upload = self::sourceUploadable((string) $content->getValue('source'));
        return match ((string) ($params[0] ?? '')) {
            'source'   => safe(self::sourceName((string) $content->getValue('source'))),
            'from'     => self::fromHtml($content, $upload),
            'status'   => self::statusCellHtml($content, $now),
            'runs'     => RunView::runKindsHtml(AA::Contentcache()->get_result([self::class, 'latestRunsFromDb'], [$id])[2]),
            'lastrun'  => RunView::lastRunHtml($now, ...self::latestRuns($id)),
            'nextplan' => $upload ? safe(_m('When a file is uploaded')) : self::nextPlanHtml($content, $now),
            'start'    => $upload ? 'upload' : 'run',
            'upload'   => ($upload && self::mayUpload(AuthGetUid(), strtolower((string) $content->getOwnerId()))) ? a_href(get_admin_url('se_dataimports.php', ['change_id' => strtolower((string) $content->getOwnerId()), 'imp' => $id]) . '#aa-import-upload', _m('Upload a file'), ['class' => 'aa-button-run']) : '',
            default    => '',
        };
    }

    /** where the data of the import of a row come from: the source and how it gets them */
    private static function fromHtml(AA_Content $content, bool $upload): string
    {
        $type = (string) $content->getValue('source');
        $html = '<strong>' . safe(self::sourceName($type)) . '</strong>';
        if (!isset(Registry::sources()[$type])) {
            return $html . '<small class="aa-import-sub">' . safe(_m('This source is not available.')) . '</small>';
        }
        // no setting of the source here: {internal} works in any template
        return $html . '<small class="aa-import-sub">' . safe($upload ? _m('you upload the file; each upload is imported') : _m('read again at every run')) . '</small>';
    }

    /** the verdict on the import of a row; one that needs a hand links to where it is given */
    private static function statusCellHtml(AA_Content $content, int $now): string
    {
        $health = self::rowHealth($content, $now);
        $url    = DetailPage::urlFor(strtolower((string) $content->getOwnerId()), (string) $content->getId());
        return RunView::statusHtml($health) . (($health['kind'] === 'bad') ? '<small class="aa-import-sub">' . a_href($url, _m('Resolve it in the detail')) . '</small>' : '');
    }

    /** Whether a planned task of $slice calls import $id named $name - as plannedTasks() lists them,
     *  from the same read, without working out when */
    public static function isPlanned(string $slice, string $id, string $name): bool
    {
        foreach (self::plannedTasksOf($slice) as $task) {
            if (self::modesCalling($task, $id, $name)) {
                return true;
            }
        }
        return false;
    }

    /**
     * When a planned task of the slice starts the import next, at $now or later: the earliest queued
     * step of each task calling {import} with the id or the name of the import (its "Run now" too),
     * else when the scheduler queues it (AA_Plannedtask::nextStart()); null = no task does.
     */
    public function nextPlanned(int $now): ?int
    {
        return self::nextPlannedOf((string) $this->getOwnerId(), (string) $this->getId(), (string) $this->aa_name, $now);
    }

    private static function nextPlannedOf(string $slice, string $id, string $name, int $now): ?int
    {
        $times = array_filter(array_column(self::tasksCalling($slice, $id, $name, $now), 'next'), static fn(int $at): bool => $at > 0);
        return $times ? min($times) : null;
    }

    /**
     * The planned tasks of the slice that call this import by its id or its name, soonest first:
     * the modes they call it with, and when they start it next - see nextPlanned().
     * @return list<array{id: string, name: string, modes: list<string>, next: int, queued: bool, saved: bool}> next 0 = never
     */
    public function plannedTasks(int $now): array
    {
        return self::tasksCalling((string) $this->getOwnerId(), (string) $this->getId(), (string) $this->aa_name, $now);
    }

    /** @return list<array{id: string, name: string, modes: list<string>, next: int, queued: bool, saved: bool}> */
    private static function tasksCalling(string $slice, string $id, string $name, int $now): array
    {
        $tasks = [];
        foreach (self::plannedTasksOf($slice) as $task) {
            if (!($modes = self::modesCalling($task, $id, $name))) {
                continue;
            }
            $tasks[] = [
                'id'     => $task['id'],
                'name'   => $task['name'],
                'modes'  => array_values(array_unique($modes)),
                'next'   => $task['queued'] ?? (new AA_Plannedtask(['time' => $task['time'], 'shift' => $task['shift']]))->nextStart($now),
                'queued' => $task['queued'] !== null,
                'saved'  => $task['saved'],
            ];
        }
        // a task with no time to start comes last
        usort($tasks, static fn(array $a, array $b): int => [$a['next'] ?: PHP_INT_MAX, $a['name']] <=> [$b['next'] ?: PHP_INT_MAX, $b['name']]);
        return $tasks;
    }

    /** @return list<array{id: string, name: string, slice: string, calls: list<array{string, string}>, time: string, shift: int, queued: ?int, saved: bool}> */
    private static function plannedTasksOf(string $slice): array
    {
        if (!is_long_id($slice)) {
            return [];
        }
        // read once for the installation: a list of the imports of all slices asks for many
        $tasks = AA::Contentcache()->get_result([self::class, 'plannedTasksFromDb']);
        // the id goes into the link to the task
        return array_values(array_filter($tasks, static fn(array $t): bool => ($t['slice'] === strtolower($slice)) && is_long_id($t['id'])));
    }

    /** whether a planned task of the slice calls the import by its name: a call that giving the import another name breaks */
    public function calledByName(): bool
    {
        $name = self::nameKey((string) $this->aa_name);
        return (bool) array_filter(self::plannedTasksOf((string) $this->getOwnerId()), static fn(array $task): bool => in_array($name, array_column($task['calls'], 0), true));
    }

    /** the modes planned task $task calls import $id named $name with; [] = it does not call it
     *  @return list<string> */
    private static function modesCalling(array $task, string $id, string $name): array
    {
        $refs  = [self::nameKey($id), self::nameKey($name)];
        $modes = [];
        foreach ($task['calls'] as [$ref, $mode]) {
            if (in_array($ref, $refs, true)) {
                $modes[] = $mode;
            }
        }
        return $modes;
    }

    /**
     * For the cache of nextPlanned(): the planned tasks that call {import} - their id, name and slice,
     * each call's import name or id (nameKey()) and mode as {import} reads them (AA_Plannedtask::importCall()),
     * their time, the earliest step queued for them and whether the task says who saved it - {import}
     * of a task saved before tasks recorded it is denied.
     * @return list<array{id: string, name: string, slice: string, calls: list<array{string, string}>, time: string, shift: int, queued: ?int, saved: bool}>
     */
    public static function plannedTasksFromDb(): array
    {
        $ids = array_values(array_unique(array_map('strval', DB_AA::select('object_id', 'SELECT object_id FROM `object_text`', [['property', 'aa_type'], ['value', AA_Plannedtask::class]]))));
        if (!$ids) {
            return [];
        }
        $rows = [];
        foreach (DB_AA::select([], 'SELECT object_id, property, value FROM `object_text`', [['object_id', $ids], ['property', ['aa_owner', 'aa_name', 'task', 'time', 'shift', 'saved_by']]]) as $row) {
            $rows[(string) $row['object_id']][(string) $row['property']] = (string) $row['value'];
        }
        $tasks = [];
        foreach ($rows as $taskId => $task) {
            $calls = [];
            foreach (AA_Plannedtask::importCallArgs($task['task'] ?? '') as [$ref, $mode, $form]) {
                [$ref, $mode] = AA_Plannedtask::importCall($ref, $mode);
                // a bare {import} names no import, {import(x)} never reaches the import x
                if (($form === ':') && ($ref !== '')) {
                    $calls[] = [self::nameKey($ref), $mode];
                }
            }
            if ($calls) {
                $tasks[AA_Plannedtask::toexecuteSelector((string) $taskId)] = [
                    'id'     => (string) $taskId,
                    'name'   => $task['aa_name'] ?? '',
                    'slice'  => strtolower($task['aa_owner'] ?? ''),
                    'calls'  => $calls,
                    'time'   => $task['time'] ?? '',
                    'shift'  => (int) ($task['shift'] ?? 0),
                    'queued' => null,
                    'saved'  => ($task['saved_by'] ?? '') !== '',
                ];
            }
        }
        if (!$tasks) {
            return [];
        }
        // the rows schedule() and "Run now" queue; one of priority 0 never runs
        $selectors = array_keys($tasks);
        foreach (DB_AA::select([], 'SELECT selector, execute_after, priority FROM `toexecute`', [['selector', [...$selectors, ...array_map(static fn(string $s): string => "$s:now", $selectors)]]]) as $row) {
            $selector = preg_replace('/:now\z/', '', (string) $row['selector']);
            if (((int) $row['priority'] > 0) && isset($tasks[$selector])) {
                $at = (int) $row['execute_after'];
                $tasks[$selector]['queued'] = min($tasks[$selector]['queued'] ?? $at, $at);
            }
        }
        return array_values($tasks);
    }

    /** the verdict on the import of $content for its row; the mapping is not checked in a list
     *  @return array{kind: string, word: string, reason: string} */
    private static function rowHealth(AA_Content $content, int $now): array
    {
        $type               = (string) $content->getValue('source');
        $hasSource          = isset(Registry::sources()[$type]);
        [$newest, $import] = self::latestRuns((string) $content->getId());
        // once it ran, its runs tell - the source is not asked
        $refusal = '';
        $lacks   = ($hasSource && ($newest === null)) ? self::setUpLacks($type, (string) $content->getValue('settings'), $refusal) : null;
        return RunView::health($hasSource, $lacks, true, $newest, $import, $now, $refusal);
    }

    /** Run::newestOf() of definition $id, read once for the cells of its row
     *  @return array{0: ?Run, 1: ?Run} */
    private static function latestRuns(string $id): array
    {
        [$newest, $import] = AA::Contentcache()->get_result([self::class, 'latestRunsFromDb'], [$id]);
        $run = $newest ? new Run($newest) : null;
        // one object when the newest run is the import: a copy gets an id of its own and would read as another run
        return [$run, match (true) {
            !$import            => null,
            $import === $newest => $run,
            default             => new Run($import),
        }];
    }

    /** For the cache of latestRuns(): the properties of each run of Run::overviewOf(), [] = none, and its kinds.
     *  @return array{0: array<string, string>, 1: array<string, string>, 2: array{all: int, imports: int, dry: int, checks: int}} */
    public static function latestRunsFromDb(string $id): array
    {
        $props = static function (?Run $run): array {
            $props = [];
            if ($run !== null) {
                foreach (array_keys(Run::getClassProperties()) as $property) {
                    $props[$property] = (string) $run->getProperty($property);
                }
            }
            return $props;
        };
        [$newest, $import, $kinds] = Run::overviewOf($id);
        return [$props($newest), $props($import), $kinds];
    }

    private static function nextPlanHtml(AA_Content $content, int $now): string
    {
        // a planned start of a disabled import does nothing
        if ((string) $content->getValue('enabled') !== '1') {
            return '<span class="aa-import-none">' . safe(_m('Runs only by hand.')) . '</span>';
        }
        $next = self::nextPlannedOf((string) $content->getOwnerId(), (string) $content->getId(), (string) $content->getName(), $now);
        return ($next === null) ? '<span class="aa-import-none">' . safe(_m('Not planned - no task starts it')) . '</span>' : date('Y-m-d H:i', $next);
    }

    /** what source $type is, in a sentence; '' when the source is not available or its code fails */
    public static function sourceDescription(string $type): string
    {
        $class = Registry::sources()[$type] ?? null;
        try {
            return ($class === null) ? '' : $class::description();
        } catch (\Throwable) {
            return '';
        }
    }

    /** the name of source $type, or the type when the source is not available */
    public static function sourceName(string $type): string
    {
        $class = ($type === '') ? null : (Registry::sources()[$type] ?? null);
        return ($class === null) ? $type : $class::name();
    }

    /**
     * Only the posted name, source and "enabled" - not through parent::factoryFromForm(), which takes
     * every property from the request. The mapping is the source's default, which only a new
     * definition stores (save()). The source's code runs only for a user who may manage the import
     * (manageRefusal()), and its default is taken only when he may manage the import with it - an editor
     * of the items never with an expression or a password.
     */
    public static function factoryFromForm($oowner, $otype = null): self
    {
        $grabber = new ObjectForm();
        $grabber->prepare();
        $content = $grabber->getItem() ?? throw new LogicException('No definition in the form');
        $grabber->finish();

        $def = new self();
        $def->setNew($content->getId(), $oowner, (string) $content->getName());
        $def->source  = (string) ($content->getAaValue('source')->getValues()[0] ?? '');
        $def->enabled = (($content->getAaValue('enabled')->getValues()[0] ?? '') === '1') ? '1' : '';
        if ($def->mayManage(AuthGetUid())) {
            $def->takeDefaultMapping();
            if (!$def->mayManage(AuthGetUid())) {
                // what the source wrote would be stored as the editor's own
                $def->applyMapping(new Mapping([]));
                $def->noDefaultMapping = true;
            }
        }
        return $def;
    }

    /**
     * Checked when the definition is saved from a form; saving from code is not. An existing
     * definition is checked only for what the form changes, so a broken one can still be renamed or
     * disabled - by whoever may change it (manageRefusal()), a superadmin when its source needs keys.
     * HTML: the Manager shows it as it is.
     */
    public function formRefusal(): ?string
    {
        $refused = $this->formRefusalText();
        return ($refused === null) ? null : safe($refused);
    }

    /** formRefusal() as plain text - it names the fields the mapping lacks, translations are data too */
    private function formRefusalText(): ?string
    {
        // the form switches "enabled" - the planned tasks' switch, never an editor's
        $refused = $this->adminRefusal(AuthGetUid());
        if ($refused !== null) {
            return self::refusal($refused);
        }
        $refused = self::nameRefusal((string) $this->getOwnerId(), (string) $this->getId(), (string) $this->aa_name);
        if ($refused !== null) {
            return $refused;
        }
        $stored = self::textRows((string) $this->getId(), false, ['aa_type', 'aa_owner', 'source']);
        if ($stored) {
            if (!$this->isOwn($stored)) {
                return self::refusal('NOT_OF_SLICE');
            }
            // a run, the stream state and the catalog belong to the old source - they go with the change
            return (($stored['source'] ?? '') !== (string) $this->source) ? _m('Change the source in the import detail.') : null;
        }
        if (!isset(Registry::sources()[(string) $this->source])) {
            return self::refusal('NO_SOURCE');
        }
        try {
            BatchRun::requireTransactional([]);
        } catch (BatchFailed) {
            return _m('Imports cannot run here: their database tables (object_text, toexecute) do not support transactions (InnoDB).');
        }
        if ($this->noDefaultMapping) {
            return self::refusal('NO_MAPPING');
        }
        try {
            // the source's mapping, of a user who imports into the slice (above)
            $problems = $this->mapping()->problems((string) $this->getOwnerId(), true);
            $fields   = $problems ? $this->mapping()->problemFields((string) $this->getOwnerId(), true) : [];
        } catch (SourceRefused) {
            return _m('The mapping of the import is not valid.');
        }
        // the key comes later - with the settings or on the page of the import -, which only a stored
        // definition can have; no run starts without it
        if (self::hasSettings((string) $this->source) || self::sourceMappingByHand((string) $this->source)) {
            $problems = array_diff($problems, ['NO_KEY']);
        }
        if ($problems) {
            return self::refusal('MAPPING', Mapping::joinProblems(array_values($problems), $fields));
        }
        return null;
    }

    /** Why import $id of slice $slice cannot be called $name, plain text; null = it can */
    public static function nameRefusal(string $slice, string $id, string $name): ?string
    {
        if ($name === '') {
            return _m('The import needs a name.');
        }
        // object_text is cp1250 or utf8mb3 on many installs: a character past U+FFFF would cut the name or fail the write
        if (!mb_check_encoding($name, 'UTF-8') || (preg_match('/[\x{10000}-\x{10FFFF}]/u', $name) === 1)) {
            return _m('The name of an import may not contain an emoji or another character outside the basic set.');
        }
        // {import:<name>:<mode>} - and a name like an id would hide the definition of that id
        if (str_contains($name, ':') || (preg_match('/^[0-9a-f]{32}\z/i', $name) === 1)) {
            return _m('The name of an import may not contain a colon (:) or look like an id.');
        }
        if (array_diff(self::named($slice, $name), [$id])) {
            return _m('Another import of the slice has this name.');
        }
        return null;
    }

    /**
     * Why a definition or a change of it is refused, for the user - plain text.
     * @param string $code FORBIDDEN, KEYS, RESTRICTED, EXPRESSION, READER_PASSWORD, NOT_OF_SLICE, NO_SOURCE, NO_MAPPING, MAPPING (with the problem
     *                     codes in $detail), SETTINGS and SLICE (with the label of the setting in $detail,
     *                     if known), STALE, NAME (with why in $message); any other = the source refused the settings
     * @param string $message the source's own words on refused SETTINGS (ChangeResult::$message)
     */
    public static function refusal(string $code, string $detail = '', string $message = ''): string
    {
        if (($code === 'SETTINGS') && ($message !== '')) {
            return ($detail === '') ? _m('The import source refused these settings: %1', [$message]) : _m('The setting "%1" of the import source is not valid: %2', [$detail, $message]);
        }
        return match ($code) {
            'FORBIDDEN'    => _m('Only a user who manages the feeding of the slice may change its imports.'),
            'KEYS'         => _m('This import uses API keys, so only a superadmin may change or delete it.'),
            'RESTRICTED'   => _m('Only a superadmin may add or change an import from this source.'),
            'EXPRESSION'   => _m('The mapping has an expression (a validation and a filter are expressions too). Only a user who manages the feeding of the slice may write expressions or change an import whose mapping has them.'),
            'READER_PASSWORD' => _m('The mapping imports the passwords of readers. Only a user who manages the feeding of the slice may change or run such an import.'),
            'NOT_OF_SLICE' => _m('The import was not saved - it is not an import of this slice.'),
            'NO_SOURCE'    => _m('The import source is not available.'),
            'NO_MAPPING'   => _m('The import source did not give its mapping.'),
            'BY_HAND'      => _m('The mapping of this import is set on this tab; its source gives none to reset it from.'),
            'MAPPING'      => ($detail === '') ? _m('The mapping of the import does not fit the slice.') : Mapping::problemsText($detail),
            'SETTINGS'     => ($detail === '') ? _m('A setting of the import source is not valid.') : _m('The setting "%1" of the import source is not valid.', [$detail]),
            'SLICE'        => ($detail === '') ? _m('The settings name a slice whose feeding you do not manage.') : _m('The setting "%1" names a slice whose feeding you do not manage.', [$detail]),
            'STALE'        => _m('The settings of the import changed meanwhile. Reload the page and set them again.'),
            'DEFINITION'   => _m('The stored mapping of the import cannot be read. Reset it on the tab Mapping to fields.'),
            'NAME'         => $message,
            default        => _m('The import source refused these settings.'),
        };
    }

    /** @param ?string $source the source the definition is to have; null = its own */
    public function mayManage(string $uid, ?string $source = null): bool
    {
        return $this->manageRefusal($uid, $source) === null;
    }

    /**
     * The one check of who may create, change or delete a definition - its name, settings, mapping,
     * the definition itself: whoever imports into the slice, and only a superadmin when the source
     * needs keys, before or after a change, as its settings decide where the keys are sent, or when
     * the source is restricted. Running it stays the slice's. An editor of all its items manages an
     * import of an uploaded file without expressions too (editorRefusal()) - but neither "enabled",
     * nor its deletion: the callers ask mayImportInto() for those.
     * @param ?string $source the source the definition is to have; null = its own
     * @return ?string null = he may; FORBIDDEN, EXPRESSION / READER_PASSWORD (an editor, its mapping has one), or KEYS /
     *                 RESTRICTED when only the source stops him
     */
    public function manageRefusal(string $uid, ?string $source = null): ?string
    {
        if (!self::mayImportInto($uid, (string) $this->getOwnerId())) {
            return $this->editorRefusal($uid, $source);
        }
        if (self::isSuperadmin($uid)) {
            return null;
        }
        $keyed = (self::sourceKeys($this->sourceType()) !== []) || (($source !== null) && (self::sourceKeys($source) !== []));
        if ($keyed) {
            return 'KEYS';
        }
        $restricted = self::sourceRestricted($this->sourceType()) || (($source !== null) && self::sourceRestricted($source));
        return $restricted ? 'RESTRICTED' : null;
    }

    /** manageRefusal() for what only whoever imports into the slice does - "enabled", the delete: an editor
     *  of its items is refused (FORBIDDEN) even where he may change the import */
    private function adminRefusal(string $uid): ?string
    {
        return self::mayImportInto($uid, (string) $this->getOwnerId()) ? $this->manageRefusal($uid) : 'FORBIDDEN';
    }

    /**
     * manageRefusal() of whoever does not import into the slice: one who edits all its items could
     * write them by hand, so he manages an import that reads an uploaded file - before and after a
     * change of its source - from a source neither restricted nor with keys. Its mapping must hold no
     * expression and fill no password of a reader: a run of a file goes in the rights of whoever uploaded
     * it, and both are the feeding right's. A mapping that cannot be read may hold anything.
     */
    private function editorRefusal(string $uid, ?string $source): ?string
    {
        if (!self::mayUpload($uid, (string) $this->getOwnerId())) {
            return 'FORBIDDEN';
        }
        foreach ([$this->sourceType(), $source ?? $this->sourceType()] as $type) {
            if (!self::sourceUploadable($type) || (self::sourceKeys($type) !== []) || self::sourceRestricted($type)) {
                return 'FORBIDDEN';
            }
        }
        try {
            $mapping = $this->mapping();
        } catch (SourceRefused) {
            return 'FORBIDDEN';
        }
        return match (true) {
            $mapping->hasExpression()                                       => 'EXPRESSION',
            $mapping->fillsPassword(strtolower((string) $this->getOwnerId())) => 'READER_PASSWORD',
            default                                                         => null,
        };
    }

    /** Whether only a superadmin may add an import from source $type - SourceInterface::restricted().
     *  A source that did not load, or whose answer fails, is restricted: what it would allow is unknown. */
    public static function sourceRestricted(string $type): bool
    {
        $class = Registry::sources()[$type] ?? null;
        return ($class === null) ? Registry::isRejected($type) : self::classRestricted($class);
    }

    /** the sources $uid may choose for an import: a restricted one only a superadmin
     *  @return array<string, class-string<SourceInterface>> */
    public static function sourcesFor(string $uid): array
    {
        $sources = Registry::sources();
        return self::isSuperadmin($uid) ? $sources : array_filter($sources, static fn(string $class): bool => !self::classRestricted($class));
    }

    /** SourceInterface::restricted() of a loaded source class; one whose answer fails is restricted
     *  @param class-string<SourceInterface> $class */
    private static function classRestricted(string $class): bool
    {
        try {
            return $class::restricted();
        } catch (Throwable) {
            return true;
        }
    }

    /** whether the source of type $type declares $interface (Uploadable, OneStream, Probeable…) - by
     *  its class, so no code of the source runs; a source that is gone declares nothing
     *  @param class-string $interface */
    public static function sourceIs(string $type, string $interface): bool
    {
        $class = Registry::sources()[$type] ?? null;
        return ($class !== null) && is_subclass_of($class, $interface);
    }

    /** whether the source of type $type takes an uploaded file */
    public static function sourceUploadable(string $type): bool
    {
        return self::sourceIs($type, Uploadable::class);
    }

    /** whether the mapping of the source of type $type is set on the page of the import - the source gives none */
    public static function sourceMappingByHand(string $type): bool
    {
        return self::sourceIs($type, MappingByHand::class);
    }

    /** whether the source of type $type says its data are one stream - its pages then do not speak
     *  of streams. A source that is gone says nothing, so its pages stay as they were. */
    public static function sourceOneStream(string $type): bool
    {
        return self::sourceIs($type, OneStream::class);
    }

    /** whether $uid is a superadmin - IsSuperadmin() knows the logged-in user only, so any other is not */
    public static function isSuperadmin(string $uid): bool
    {
        return ($uid === AuthGetUid()) && IsSuperadmin();
    }

    /** The keys of source $type as Context takes them - the list the right to change the definition
     *  was judged by, whatever class the source makes itself. Unknown keys = none: a secret is not
     *  handed out.
     *  @return list<array{vendor: string, context: string}> */
    public static function sourceCredentials(string $type): array
    {
        return array_map(static fn(array $k): array => ['vendor' => $k[0], 'context' => $k[1]], self::sourceKeys($type) ?? []);
    }

    /**
     * The keys source $type needs - SourceInterface::credentials(), static, so no code of the source
     * runs beyond it. [] for a source that is gone.
     * @return ?list<array{string, string}> vendor and context of each; null when it is unknown - the
     *                                      source did not load, or its list fails or has another shape
     */
    public static function sourceKeys(string $type): ?array
    {
        $class = Registry::sources()[$type] ?? null;
        if ($class === null) {
            return Registry::isRejected($type) ? null : [];
        }
        try {
            return self::keysOf($class::credentials());
        } catch (Throwable) {
            return null;
        }
    }

    /** @return ?list<array{string, string}> */
    private static function keysOf(mixed $declared): ?array
    {
        if (!is_array($declared) || !array_is_list($declared)) {
            return null;
        }
        $keys = [];
        foreach ($declared as $key) {
            if (!is_array($key) || !is_string($key['vendor'] ?? null) || !is_string($key['context'] ?? null)) {
                return null;
            }
            $keys[] = [$key['vendor'], $key['context']];
        }
        return $keys;
    }

    /** Whether the actions of an imports Manager are offered on its page. The overview of all slices
     *  is a superadmin's - the module selected in the session may be no slice; the action then checks
     *  each import on its own slice (actionable(), Service, deleteWithRuns()). */
    public static function mayActOn(Manager $manager): bool
    {
        return $manager->isAllModules() ? IsSuperadmin() : self::mayImportInto(AuthGetUid(), (string) $manager->getModuleId());
    }

    /** The one rule of imports: whoever manages the feeding of a slice imports into it - defines its
     *  imports and controls their runs. Only a slice: the admin role of a site or alerts module holds
     *  PS_FEEDING too. With $fresh, or for another user than the logged-in one (who saved a planned
     *  task, whose run a queue step goes on with), it is read from the perm storage: the session keeps
     *  the logged-in user's rights as they were at login, and CheckPerms() would put another user's
     *  rights into it. */
    public static function mayImportInto(string $uid, string $slice, bool $fresh = false): bool
    {
        return self::hasSliceRight($uid, $slice, PS_FEEDING, $fresh);
    }

    /** The $passwords of Mapping::problems() for a run of $uid: the mapping fills the password of a reader
     *  and $uid manages the feeding of the slice - read fresh, as the right may have gone since the mapping
     *  was saved. A mapping without a password asks for no right. */
    public static function runsPasswords(Mapping $mapping, string $uid, string $slice): bool
    {
        return $mapping->fillsPassword($slice) && self::mayImportInto($uid, $slice, true);
    }

    /** Whoever edits all items of a slice may upload a file into its imports and see that run -
     *  he could write the items by hand anyway. Read as mayImportInto() reads its right. */
    public static function mayUpload(string $uid, string $slice, bool $fresh = false): bool
    {
        return self::hasSliceRight($uid, $slice, PS_EDIT_ALL_ITEMS, $fresh);
    }

    private static function hasSliceRight(string $uid, string $slice, string $perm, bool $fresh): bool
    {
        if (!is_long_id($slice) || (\AA_Slice::getOwnModule(strtolower($slice)) === null)) {
            return false;
        }
        return ($fresh || ($uid !== AuthGetUid())) ? AA::$perm->hasSlicePerm($uid, $slice, $perm) : CheckPerms($uid, 'slice', $slice, $perm);
    }

    /** the definition this request stored as a new one - the page that added it goes on to its detail; null = none */
    public static function lastAdded(): ?string
    {
        return self::$added;
    }

    /**
     * A new definition is stored whole. An existing one of this slice changes only its name and
     * "enabled" - the rest changes through update() in the import detail; false when the id holds an
     * object of another class or slice, or the stored source differs. Decided by one read, locked
     * as a starting run locks it (on a table without transactions the lock does nothing - no run
     * can exist there).
     */
    public function save(): false|string
    {
        $id = DB_AA::transaction(function (): false|string {
            $stored = self::textRows((string) $this->getId(), DB_AA::inTransaction());
            if (!$stored) {
                if (!self::ownsRecords((string) $this->getId())) {
                    $new = parent::save();
                    self::$added = is_string($new) ? $new : self::$added;
                    return $new;
                }
                // what a deleted definition left at the id would become this one's - a stale form or a forged id
                AA_Log::write(self::ERROR_EVENT, 'Import_' . $this->getId(), '#' . $this->getId() . ' LEFTOVERS');
                return false;
            }
            if (!$this->isOwn($stored) || (($stored['source'] ?? '') !== (string) $this->source)) {
                return false;
            }
            $this->update(['aa_name', 'enabled']);
            return (string) $this->getId();
        });
        return is_string($id) ? $id : false;
    }

    /**
     * Deletes the definition with what it owns: its runs, its stream state, its catalog and its queued
     * steps - left behind, they would lie orphaned with nothing to show or delete them. One transaction
     * under the lock of the definition, which a starting run takes too, so no run starts meanwhile.
     * A step working during the delete may still store items until its lease ends (the step's budget,
     * a minute at most, plus 60 s); its run is gone, so it writes nothing back. The waiting file and the files
     * of the runs go after the commit. Nothing happens when the definition is no longer stored.
     * @throws BatchFailed FORBIDDEN (also whoever does not import into the slice), KEYS or RESTRICTED
     *                     (manageRefusal()) when $uid may not delete it
     */
    public function deleteWithRuns(string $uid): void
    {
        $id   = (string) $this->getId();
        $done = DB_AA::transaction(static function () use ($id, $uid): ?array {
            $def = self::fresh($id, true);
            if ($def === null) {
                return null;
            }
            // decided by the stored slice and source under the lock, not by the page that asks;
            // an editor who may change the import may not delete it
            $refused = $def->adminRefusal($uid);
            if ($refused !== null) {
                throw new BatchFailed($refused);
            }
            // a run in error keeps its file to go on with - no afterClose() of a deleted run deletes it
            $files = array_filter([$def->stagedFile(), ...Run::uploadsOf($id)]);
            $runs  = self::deleteRecordsOf($id)['runs'];
            self::deleteObjects([$id]);
            return ['slice' => (string) $def->getOwnerId(), 'runs' => $runs, 'files' => $files];
        });
        if ($done === null) {
            return;
        }
        // the delete has committed - stale pages or files left are no reason to report it failed
        try {
            // a run's afterClose() no longer comes - a step that died, or the one working meanwhile, stored items;
            // a definition never run stored nothing
            if ($done['runs'] > 0) {
                AA::Pagecache()->invalidateFor([$done['slice']]);
            }
        } catch (\Throwable $e) {
            self::logError($id, $e);
        }
        try {
            $dir = $done['files'] ? ImportFile::dirOf($done['slice']) : '';
            foreach ($done['files'] as $name) {
                ImportFile::delete($dir, $name);
            }
        } catch (\Throwable $e) {
            self::logError($id, $e);
        }
    }

    /**
     * What definition $id owns - its runs, stream state, catalog and queued steps - deleted in the
     * caller's transaction, which holds the lock of the definition (or knows it is gone). A step working
     * meanwhile finds no run at its end and writes nothing back.
     * @return array{runs: int, records: int} the runs deleted, and the stream state and catalog
     */
    public static function deleteRecordsOf(string $id): array
    {
        Run::logDeleted($id);
        $runs    = Run::deleteOfSubject($id);
        $records = (int) StreamState::deleteFor($id) + (int) Catalog::deleteFor($id);
        // the safety row of a finished run's final phase - the core cancels only the steps of unfinished runs
        (new Toexecute())->cancel_all('Import_' . $id);
        return ['runs' => $runs, 'records' => $records];
    }

    /** whether anything is stored for definition $id: its runs, stream state and catalog are owned
     *  by it, its queued steps carry its selector */
    private static function ownsRecords(string $id): bool
    {
        return DB_AA::test('object_text', [['property', 'aa_owner'], ['value', $id]]) || DB_AA::test('toexecute', [['selector', 'Import_' . $id]]);
    }

    /** How the names of two definitions compare when {import} looks one up - as object_text.value does
     *  in its case-insensitive collation, trailing spaces ignored. */
    public static function nameKey(string $name): string
    {
        return mb_strtolower(rtrim($name, ' '));
    }

    /** A failure of the imports outside a queue step, as a failed step is logged: the class and the
     *  line, or the code of a source's refusal - never the text, it may carry source data or a secret. */
    public static function logError(string $id, \Throwable $e): void
    {
        // a refusal of the source says enough by its code
        $params = ($e instanceof SourceFailure) ? "#$id " . $e->reason : Toexecute::failureParams($id, $e);
        AA_Log::write(self::ERROR_EVENT, 'Import_' . $id, $params);
    }

    /**
     * The definition as stored now - AA_Object::load() caches per request; null when $id is none.
     * With $lock its rows stay locked until the caller's transaction ends: one locking read, so the
     * values are the ones locked, not an older snapshot.
     */
    public static function fresh(string $id, bool $lock = false): ?self
    {
        if (preg_match('/^[0-9a-f]{32}\z/', $id) !== 1) {
            return null;
        }
        if ($lock && !DB_AA::inTransaction()) {
            throw new LogicException('A definition is locked only inside a transaction');
        }
        $rows = self::textRows($id, $lock);
        if (($rows['aa_type'] ?? '') !== self::class) {
            return null;
        }
        $def = new self();
        $def->setNew($id, $rows['aa_owner'] ?? '', $rows['aa_name'] ?? '');
        foreach (array_keys(self::getClassProperties()) as $property) {
            $def->$property = $rows[$property] ?? '';
        }
        return $def;
    }

    /**
     * The definition of slice $sliceId given by its id or name; never one of another slice, so a
     * slice cannot start the import of another one. null also for a name two definitions share -
     * named() tells them.
     */
    public static function byNameOrId(string $sliceId, string $ref): ?self
    {
        $sliceId = strtolower($sliceId);
        if (preg_match('/^[0-9a-f]{32}\z/i', $ref) === 1) {
            $def = self::fresh(strtolower($ref));
            return (($def !== null) && ($def->getOwnerId() === $sliceId)) ? $def : null;
        }
        $ids = self::named($sliceId, $ref);
        return (count($ids) === 1) ? self::fresh($ids[0]) : null;
    }

    /** The imports of slice $slice fed by an uploaded file, by name - by the class of their source,
     *  so no code of a source runs.
     *  @return list<self> */
    public static function uploadablesOf(string $slice): array
    {
        $slice = strtolower($slice);
        $names = AA_Object::getNameArray(self::class, $slice);
        if (!$names) {
            return [];
        }
        $sources = AA_Object::loadProperties(array_map('strval', array_keys($names)), 'source');
        $defs    = [];
        foreach (array_keys($names) as $id) {
            if (self::sourceUploadable((string) ($sources[$id][0] ?? '')) && (($def = self::fresh((string) $id)) !== null) && ($def->getOwnerId() === $slice)) {
                $defs[] = $def;
            }
        }
        usort($defs, static fn(self $a, self $b): int => strnatcasecmp((string) $a->getName(), (string) $b->getName()));
        return $defs;
    }

    /** @return array<string, string> the target slice and the properties a run works with - its copy for a whole run */
    public function snapshot(): array
    {
        $snapshot = ['slice' => (string) $this->getOwnerId()];
        foreach (self::SNAPSHOT as $property) {
            $snapshot[$property] = (string) $this->$property;
        }
        return $snapshot;
    }

    /** @throws SourceRefused DEFINITION when a stored property is not valid */
    public function mapping(): Mapping
    {
        return self::mappingOf($this->snapshot());
    }

    /** The columns the mapping copies into the password of a reader now: a run made before kept their
     *  values as it read them, and they are shown masked. None of a mapping that cannot be read.
     *  @return list<string> */
    public function passwordColumns(): array
    {
        try {
            return $this->mapping()->passwordColumns(strtolower((string) $this->getOwnerId()));
        } catch (SourceRefused) {
            return [];
        }
    }

    /**
     * The mapping of a snapshot(), so a run reads it the same way as the definition.
     * @param array<string, string> $snapshot
     * @throws SourceRefused DEFINITION when a property is not valid
     */
    public static function mappingOf(array $snapshot): Mapping
    {
        return new Mapping(
            Mapping::fromJson($snapshot['mapping'] ?? '')->rows,
            self::listOf($snapshot['key_fields'] ?? '', 'key fields'),
            $snapshot['store_mode'] ?? '',
            self::listOf($snapshot['validate'] ?? '', 'validation'),
            $snapshot['after_stream'] ?? '',
            $snapshot['filter'] ?? '',
            $snapshot['id_column'] ?? '',
            $snapshot['update_mode'] ?? '',
            ($snapshot['silent'] ?? '') === '1',
        );
    }

    /**
     * The bins the key looks in, as stored; null = as the source says.
     * @throws SourceRefused DEFINITION when they are not a mask of AA_BIN_* bins
     */
    public function keyBins(): ?int
    {
        return self::keyBinsOf($this->snapshot());
    }

    /**
     * The key bins of a snapshot(), so a run reads them the same way as the definition. A run started
     * before a definition could say them lacks them - it keeps the source's.
     * @param array<string, string> $snapshot
     * @throws SourceRefused DEFINITION when they are not a mask of AA_BIN_* bins
     */
    public static function keyBinsOf(array $snapshot): ?int
    {
        $bins = $snapshot['key_bins'] ?? '';
        if ($bins === '') {
            return null;
        }
        // only the text the definition stores: '7abc' or '07' is no mask it wrote
        if (!ctype_digit($bins) || ((string) (int) $bins !== $bins) || !self::isKeyBinsMask((int) $bins)) {
            throw new SourceRefused('DEFINITION', 'Definition: key bins are not a mask of bins');
        }
        return (int) $bins;
    }

    /** whether $bins is a mask of AA_BIN_* bins the key can look in */
    public static function isKeyBinsMask(int $bins): bool
    {
        return ($bins >= 1) && ($bins <= \AA_BIN_ALL);
    }

    /**
     * The settings of a snapshot() as the source gets them: text values only, and of a snapshot that
     * names its source only those the source declares.
     * @param array<string, string> $snapshot
     * @return array<string, string>
     * @throws SourceRefused DEFINITION when they are not a JSON object
     */
    public static function settingsOf(array $snapshot): array
    {
        $json = $snapshot['settings'] ?? '';
        if ($json === '') {
            return [];
        }
        try {
            $settings = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $settings = null;
        }
        // a list or numbered keys name no setting
        if (!is_array($settings) || array_filter(array_keys($settings), 'is_int')) {
            throw new SourceRefused('DEFINITION', 'Definition: settings are not a JSON object');
        }
        $settings = array_map('strval', array_filter($settings, 'is_scalar'));
        // a setting only an older version of the source declared is not read: it must not refuse the stored ones
        $declared = Registry::declaredSettings($snapshot['source'] ?? '');
        return ($declared === null) ? $settings : array_intersect_key($settings, $declared);
    }

    public function applyMapping(Mapping $m): void
    {
        $this->mapping      = $m->toJson();
        $this->key_fields   = json_encode($m->keyFields, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $this->store_mode   = $m->storeMode;
        $this->validate     = json_encode($m->validate, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $this->after_stream = $m->afterStream;
        $this->filter       = $m->filter;
        $this->id_column    = $m->idColumn;
        $this->update_mode  = $m->updateMode;
        $this->silent       = $m->silent ? '1' : '';
    }

    public function sourceType(): string
    {
        return (string) $this->source;
    }

    /** the name of the file waiting for a run (ImportFile); '' = none */
    public function stagedFile(): string
    {
        return (string) $this->upload;
    }

    public function isEnabled(): bool
    {
        return (string) $this->enabled === '1';
    }

    /** whether the mapping was saved by hand (Service::changeMapping()) rather than taken from the source */
    public function isMappingEdited(): bool
    {
        return (string) $this->mapping_edited === '1';
    }

    /** @param array<string, string> $rows of textRows() */
    private function isOwn(array $rows): bool
    {
        return (($rows['aa_type'] ?? '') === self::class) && (($rows['aa_owner'] ?? '') === strtolower((string) $this->getOwnerId()));
    }

    /**
     * What an import still needs before it can run: null when source $type takes the stored settings
     * $json - or fails for another reason, which the page says apart - else, as the source refuses
     * them (SETTINGS), the labels of the settings of the form it requires and lacks; [] when no blank
     * one explains the refusal. Asks the source's code, never the network.
     * @param string $refusal set to the source's words (refusalWords()) when it returns []
     * @return ?list<string>
     */
    public static function setUpLacks(string $type, string $json, string &$refusal = ''): ?array
    {
        $refusal = '';
        try {
            $settings = self::settingsOf(['source' => $type, 'settings' => $json]);
        } catch (SourceRefused) {
            // the settings section says the stored settings cannot be read
            return null;
        }
        try {
            Registry::create($type, $settings);
            return null;
        } catch (SourceRefused $e) {
            if ($e->reason !== 'SETTINGS') {
                return null;
            }
            $lacks = self::unsetSettings($type, $settings);
            // nothing blank: only the source can say what to fix
            $refusal = $lacks ? '' : self::refusalWords($type, $e);
            return $lacks;
        } catch (Throwable) {
            return null;
        }
    }

    /** What source $type said refusing its settings, kept as a remark of a run is: the words may hold
     *  what the form posted or, by mistake, a key. '' when it said nothing. */
    public static function refusalWords(string $type, SourceFailure $e): string
    {
        // SourceFailure gives its reason as the message when it got none
        return ($e->getMessage() === $e->reason) ? '' : (new Context(self::sourceCredentials($type), new BatchBudget(microtime(true))))->remarkText($e->getMessage());
    }

    /**
     * The labels of the settings of the form that source $type requires without a default and
     * $settings lack. [] for a source that is not available or whose code fails here.
     * @param array<string, string> $settings as settingsOf() gives them
     * @return list<string>
     */
    private static function unsetSettings(string $type, array $settings): array
    {
        $unset = [];
        foreach (Registry::declaredSettings($type) ?? [] as $name => $property) {
            if (($property instanceof \AA_Property) && Registry::isEditable($property) && $property->isRequired()
                && (trim($settings[$name] ?? '') === '') && (Service::settingDefault($property) === null)) {
                $unset[] = (string) $property->getName();
            }
        }
        return $unset;
    }

    /** whether source $type declares settings; a source whose code fails here has none to set */
    private static function hasSettings(string $type): bool
    {
        return (bool) Registry::declaredSettings($type);
    }

    /** A new definition has no settings yet, so the source is asked without them. An unknown source
     *  is left to formRefusal(); any other failure of the source's code is reported there too. */
    private function takeDefaultMapping(): void
    {
        if (!isset(Registry::sources()[(string) $this->source])) {
            return;
        }
        try {
            $this->applyMapping(Registry::create((string) $this->source, [])->defaultMapping());
        } catch (SourceRefused $e) {
            // a source that needs its settings gives the mapping with them
            if ($e->reason === 'SETTINGS') {
                $this->applyMapping(new Mapping([]));
            } else {
                $this->noDefaultMapping = true;
            }
        } catch (Throwable) {
            $this->noDefaultMapping = true;
        }
    }

    /** @return array<string, true> the names of the definitions of slice $sliceId, as stored - named() compares by the collation */
    public static function namesOf(string $sliceId): array
    {
        $ids = array_values(array_unique(array_map('strval', DB_AA::select('object_id', 'SELECT object_id FROM `object_text`', [['property', 'aa_owner'], ['value', strtolower($sliceId)]]))));
        if (!$ids) {
            return [];
        }
        $records = [];
        foreach (DB_AA::select([], 'SELECT object_id, property, value FROM `object_text`', [['object_id', $ids], ['property', ['aa_type', 'aa_name']]]) as $row) {
            $records[(string) $row['object_id']][(string) $row['property']] = (string) $row['value'];
        }
        $names = array_column(array_filter($records, static fn(array $r): bool => (($r['aa_type'] ?? '') === self::class) && (($r['aa_name'] ?? '') !== '')), 'aa_name');
        return array_fill_keys(array_map('strval', $names), true);
    }

    /** @return list<string> ids of the definitions of slice $sliceId called $name */
    public static function named(string $sliceId, string $name): array
    {
        if ($name === '') {
            return [];
        }
        $ids = array_values(array_unique(array_map('strval', DB_AA::select('object_id', 'SELECT object_id FROM `object_text`', [['property', 'aa_name'], ['value', $name]]))));
        if (!$ids) {
            return [];
        }
        $records = [];
        foreach (DB_AA::select([], 'SELECT object_id, property, value FROM `object_text`', [['object_id', $ids], ['property', ['aa_type', 'aa_owner']]]) as $row) {
            $records[(string) $row['object_id']][(string) $row['property']] = (string) $row['value'];
        }
        $own = array_filter($records, static fn(array $r): bool => (($r['aa_type'] ?? '') === self::class) && (($r['aa_owner'] ?? '') === strtolower($sliceId)));
        return array_map('strval', array_keys($own));
    }

    /** @return array<mixed> Mapping checks it is a list of strings */
    private static function listOf(string $json, string $what): array
    {
        if ($json === '') {
            return [];
        }
        try {
            $list = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $list = null;
        }
        if (!is_array($list)) {
            throw new SourceRefused('DEFINITION', "Definition: $what is not JSON");
        }
        return $list;
    }
}
