<?php

/**
 * File contains definition of inputform class - used for displaying input form
 * for item add/edit and other form utility functions
 *
 * Should be included to other scripts (as /admin/itemedit.php)
 *
 * PHP version 7.2+
 *
 * LICENSE: This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program (LICENSE); if not, write to the Free Software
 * Foundation, Inc., 59 Temple Place, Suite 330, Boston, MA  02111-1307  USA
 *
 * @version   $Id$
 * @author    Honza Malik <honza.malik@ecn.cz>
 * @license   http://opensource.org/licenses/gpl-license.php GNU Public License
 * @copyright Copyright (C) 1999, 2000 Association for Progressive Communications
 * @link      https://www.apc.org/ APC
 *
 */

use AA\IO\DB\DB_AA;
use AA\Later\LaterInterface;
use AA\Later\Toexecute;

/** Task executed at planed time
 */
class AA_Plannedtask extends AA_Object implements LaterInterface, AA\Util\NamedInterface, AA\Expand\InternalExpandInterface
{
    protected $task = '';
    protected $condition = '';
    protected $event = '';
    protected $time = '';
    protected $shift = 0;
    protected $item_id = '';
    /** who saved the task last - its {import} runs with his right to the slice. A uid: a task of a
     *  deleted user keeps it, so a new user given the same uid would inherit the task's imports. */
    protected $saved_by = '';
    /** when the task last ran (unix time) and how it ended - resultCode(); the run writes them, never the form */
    protected $lastrun = '';
    protected $lastresult = '';

    /** the properties the form neither shows nor posts - the task records them itself */
    private const NOT_IN_FORM = ['saved_by' => 1, 'lastrun' => 1, 'lastresult' => 1];

    /** a run with the result of the last one is noted again only after so many seconds - an event
     *  task runs on every item an import or a bulk action saves */
    private const RECORD_AGAIN_AFTER = 60;

    /** the task whose toexecutelater() runs now - an expression may act only inside a task */
    private static ?self $running = null;

    /** allows storing form in database
     *  AA_Object's method
     * @return array
     */
    public static function getClassProperties(): array
    {
        return [          //           id            name              type        multi  persist validator, required, help, morehelp, example
            'task' => new AA_Property('task', _m("Task"), 'text', false, true, '', true),
            'condition' => new AA_Property('condition', _m("Condition"), 'text', false, true, '', false, _m('If specified, the task is performed only if Condition is evaluated to value different from zero or empty value')),
            'event' => new AA_Property('event', _m("Event to run"), 'string', true, true, [
                'enum',
                ['ITEM_NEW' => _m('New Item'), 'ITEM_UPDATED' => _m('Item Updated')],
            ], false, _m('Event, when the task should be executed. It is independent on Time setting below (so you can run the task when Event occures and also on specific time). If you do not specify "+ seconds" parameter or set it to 0, then the task is executed directly. If the "+ seconds" offset is set, then the task is planed to execute once after x seconds.')),
            'time' => new AA_Property('time', _m("Time to run"), 'string', false, true, '', false, _m("Specify the time, when the task should be executed. It will be then processed periodically at this time. The specification of the time should be in \"<a href=\"https://www.php.net/manual/en/datetime.formats.relative.php\">Relative Format</a>\", so the time like:<br>\"midnight\" - runs every midnight <br>\"+1 hour\" - runs every hour, <br>\"+30 min\" - runs every 30 minutes, <br>\"16:00\" - runs every day at 16:00<br>\"Monday 10:00\" - runs every Monday at 16:00<br>\"first day of this month 10:00\"<br>The times are not exact, the tasks are performed one after another by the script, which runs every 5 minutes, or so.")),
            'shift' => new AA_Property('shift', _m("+ seconds"), 'int', false, true, '', false, _m('Optionally specify the extra time offset added to previous time (in seconds).<br>It is hard to specify the "15-th in the month" by previous row, so you can combine both:<br> - "time" = "first day of this month 10:00"<br> - "+ seconds" = "1209600"<br> (60 seconds * 60 minutes * 24 hours * 14 days) - mention the 14 (1st + 14 = 15th)')),
            'item_id' => new AA_Property('item_id', _m("Item ID"), 'string', false, true, 'id', false, _m("Optionally specify the context - the long Item Id for which the task will be executed. You can then use {id..............} and other aliases of the item in the task. The id of item could be also obtained in variable {var:aa_event_for}. For \"event\" tasks (Item updated/new) it is always filled with id of modified item.")),
            'saved_by' => new AA_Property('saved_by', _m("Saved by"), 'string', false, true),
            // text, not int: save() then reads both values with one object_text query
            'lastrun' => new AA_Property('lastrun', _m("Last run"), 'string', false, true),
            'lastresult' => new AA_Property('lastresult', _m("Result of the last run"), 'string', false, true),
        ];
    }

    /** The form leaves out who saved the task and its last run - the task records them. */
    public static function addFormrows(AA_Form $form): void
    {
        if (static::USES_NAME) {
            self::getPropertyObject('aa_name')?->addPropertyFormrows($form);
        }
        foreach (array_diff_key(static::getClassProperties(), self::NOT_IN_FORM) as $property) {
            $property->addPropertyFormrows($form);
        }
    }

    /** Records who saves the task - never a value of the form - and keeps its last run as stored now:
     *  the object of the form does not carry it, and save() rewrites every property. A run noted
     *  between this read and the rewrite is lost - the previous run shows until the next one. */
    public function save(): false|string
    {
        $this->saved_by = AuthGetUid();
        $stored = self::textRows((string) $this->getId(), false, ['lastrun', 'lastresult']);
        $this->lastrun    = $stored['lastrun'] ?? '';
        $this->lastresult = $stored['lastresult'] ?? '';
        return parent::save();
    }

    /** A short code of how a run ended, for the task list: the output itself may be long or hold
     *  data, so only an {import} code passes as it is. */
    public static function resultCode(string $output): string
    {
        $output = trim($output);
        return match (true) {
            $output === ''                              => 'empty',
            in_array($output, AA_Stringexpand_Import::codes(), true) => $output,
            default                                     => 'ok',
        };
    }

    /** Notes the run in the stored task - only these two properties, so a user's edit saved meanwhile
     *  stays. Under the lock of the task's rows; a task deleted meanwhile gets nothing back. The same
     *  result within RECORD_AGAIN_AFTER is not written again, so the column may show a run up to
     *  a minute older. */
    private function recordRun(string $result): void
    {
        if (($result === $this->lastresult) && ((time() - (int) $this->lastrun) < self::RECORD_AGAIN_AFTER)) {
            return;
        }
        $id = (string) $this->getId();
        try {
            DB_AA::transaction(function () use ($id, $result): void {
                if ((self::textRows($id, DB_AA::inTransaction(), ['aa_type'])['aa_type'] ?? '') !== self::class) {
                    return;
                }
                $this->lastrun    = (string) time();
                $this->lastresult = $result;
                $this->update(['lastrun', 'lastresult']);
            });
        } catch (\Throwable) {
            // a failed commit or a second DB handle must not replace the task's own result or exception;
            // a failed statement still ends the request - DB_PDO::halt() dies, it does not throw
        }
    }

    // static function factoryFromForm($oowner, $otype=null)        ... could be redefined here, but we use the standard one from AA_Object
    // static function getForm($oid=null, $owner=null, $otype=null) ... could be redefined here, but we use the standard one from AA_Object


    /**
     * @inheritDoc
     * needed as title to Alias manager page /modules/site/aliases.php
     */
    public static function name(): string
    {
        return _m('Planned tasks');
    }

    /**
     * @inheritDoc
     */
    public static function description(): string
    {
        return '';
    }

    /** @inheritDoc */
    protected static function getAdminUrlTemplate(): string
    {
        return get_admin_url('se_tasks.php', ['id=_#AA_ID___','module_id=_#AA_OWNER']);
    }

    /** Manager top HTML  */
    protected static function getManagerTopHtml($fields): string
    {
        return _m('Current time on server') . ' ' . date('Y-m-d H:i')
            . '
          <table>
            <thead>
            <tr>
              <th>' . implode("</th>\n<th scope=col>", ['', _m('Action'), _m('Name'), _m('Event'), _m('Time') . '<br>' . _m('+ seconds'), _m('Computed time'), _m('Condition'), _m('Scheduled to'), _m('Last run'), _m('Task'), _m('ID'), _m('Module')]) . '</th>
            </tr>
            </thead>
            <tbody>
            ';
    }

    /** Manager row HTML  */
    protected static function getManagerRowHtml($fields, $aliases, $buttons): string
    {
        return '
            <tr>
              <td><input name="chb[x_#AA_ID___]" value="" type="checkbox"></td>
              <td style="white-space:nowrap;">'
            . $buttons['Edit'] . ' '
            . ($buttons['Runnow'] ?? '') . ' '
            /* `RLIKE` (= "begins with" -> `selector LIKE 'AA_Plannedtask:{id}%'`) so the
               button finds both the rows written before AA_Logentry_Obj
               (`AA_Plannedtask:{id}`) and the ones written since
               (`AA_Plannedtask:{id}:Obj`). A prefix, not a substring: it cannot match
               an id that merely appears somewhere inside another selector, and it is
               the only form a `selector` index could ever serve. */
            . a_href(AA_Log::getAdminUrl('', 'AA_Plannedtask:_#AA_ID___', 'RLIKE'), _m('Log'), ['class' => 'aa-button-show']) . ' '
            . $buttons['DeleteObject'] . ' </td>
              <td>_#AA_NAME_</td>
              <td>_#EVENT___</td>
              <td>_#TIME____<br>{ifeq:{_#SHIFT___}:::0::+_#1s}</td>
              <td>{internal:' . self::class . ':computedtime}</td>
              <td>{expandable:{_#CONDITIO}:30:...:&raquo;:&laquo;}</td>
              <td>{internal:' . self::class . ':scheduledto}</td>
              <td>{internal:' . self::class . ':lastrun}</td>
              <td>{expandable:{_#TASK____}:30:...:&raquo;:&laquo;}</td>
              <td><small>_#AA_ID___</small></td>
              <td><small title="_#AA_OWNER">_#AA_OW_NM</small></td>
            </tr>
            ';
    }

    /** the time the task names, read at $now (default the current time); 0 = it names none */
    public function nexttime(?int $now = null): int
    {
        // every 5 min
        if (!strlen($time = trim($this->getProperty('time')))) {
            return 0;
        }
        return (int) strtotime($time, $now ?? time()) + (int) $this->getProperty('shift');
    }

    /** When the task is queued to run next, at $now or later. schedule() queues only a time not yet
     *  past, so a time past today (03:00 at noon) comes on a later day - read here at the start of
     *  each day, as the scheduler reads it on its rounds. 0 = never within a year. */
    public function nextStart(int $now): int
    {
        if (!strlen(trim($this->getProperty('time')))) {
            return 0;
        }
        for ($day = 0; $day <= 366; ++$day) {
            $base = ($day === 0) ? $now : (int) strtotime("today +$day days", $now);
            $at   = $this->nexttime($base);
            if ($at >= $base) {
                return $at;
            }
        }
        return 0;
    }

    /** Implement internal aliases for Admin interface Such aliases then could be called as {internal:AA_Plannedtask:lastrun:...},
     * @implements InternalExpandInterface::internal_expand()
     */
    public static function internal_expand(?AA_Content $content, ...$params): string
    {
        [$info] = $params;
        if ($task_id = $content?->getId()) {
            switch ($info) {
                case 'scheduledto':
                    $task = Toexecute::scheduledTask(self::toexecuteSelector($task_id));
                    return '<span title="task.id:' . $task['id'] . '">' . ($task['execute_after'] ? date('Y-m-d H:i:s', $task['execute_after']) : '--') . '</span>';
                case 'lastrun':
                    $at = (int) $content->getAaValue('lastrun')->getValue();
                    if (!$at) {
                        return '--';
                    }
                    $code = (string) $content->getAaValue('lastresult')->getValue();
                    $text = match ($code) {
                        'ok'      => _m('done'),
                        'empty'   => _m('done, no output'),
                        'skipped' => _m('condition not met'),
                        'error'   => _m('failed'),
                        default   => $code,
                    };
                    return '<span title="' . safe($code) . '">' . date('Y-m-d H:i:s', $at) . '</span><br>' . safe($text);
                case 'computedtime':
                    $task = AA_Object::load($task_id, 'AA_Plannedtask');
                    $time = $task?->nexttime();
                    return $time ? date('Y-m-d H:i:s', $time) : '--';
            }
        }
        return '';
    }

    /** special function called from AA\Later\Toexecute class - used for queued tasks (ran form cron)
     * @param array $params - numeric array of additional parameters for the execution passed in time of call
     * @return string - message about execution to be logged
     * @see \AA\Later\LaterInterface
     */
    public function toexecutelater($params = []): string
    {
        // a task run by an event inside another task hands the context back when it ends
        $outer         = self::$running;
        $outer_slice   = AA::$slice_id;
        $outer_event   = AA::Contentcache()->get('define:aa_event_for');   // false = not defined
        class_exists('AA_Perm');          // include/perm_core.php sets AA::$perm at file scope - loaded on demand
        $perm          = AA::$perm;
        $outer_mode    = $perm->getPermMode();
        self::$running = $this;
        $result = 'error';
        try {
            // a task that an event runs at once is inside a page request, not in the queue - it may edit
            // a slice set to "Only by Planned tasks" (ANONYMOUS_EDIT_CRON) all the same
            $perm->setPermMode('cron');
            $ret = $this->aa_name;
            AA::$slice_id = $this->getOwnerId();
            if (is_long_id($this->item_id)) {
                AA::Un('{define:aa_event_for:' . $this->item_id . '}');
            }
            $condition = trim($this->condition);
            $condition_res = strlen($condition) ? trim(AA::Un($condition)) : '1';
            if (!strlen($condition_res) || ($condition_res === '0')) {
                $ret .= ":Cond not met - $condition ($condition_res)";
                $result = 'skipped';
            } else {
                $output = is_long_id($this->item_id) ? AA::Un($this->task, '', AA_Items::getItem(new zids($this->item_id, 'l'))) : AA::Un($this->task);
                $ret .= ':=' . $output;
                $result = self::resultCode($output);
            }
        } finally {
            $perm->setPermMode($outer_mode);
            self::$running = $outer;
            AA::$slice_id  = $outer_slice;
            // also when the task template itself defined it
            AA::Contentcache()->set('define:aa_event_for', ($outer_event === false) ? '' : $outer_event);
            $this->recordRun($result);
        }
        // AA_Log::write('TOEXECUTE', get_class($this) . ':' . $this->getId(), 'end' . ":$ret:x".AA::$slice_id);  // logged in Toexecute
        return $ret;
    }

    /** The task whose toexecutelater() runs now - from the queue, an event or "Run now"; null outside a task */
    public static function running(): ?self
    {
        return self::$running;
    }

    /** Whether the task or its condition calls {import} - the admin then asks for the feeding permission.
     *  A safeguard against a slip in the admin, not a permission boundary: an expression can put the
     *  command together only when it runs. Command names are case-insensitive. */
    public function usesImport(): bool
    {
        return (bool) self::importCalls($this->task . "\n" . $this->condition);
    }

    /** The first argument of each {import} call in $text - {import:<arg>:..}, {import(<arg>)}, or ''
     *  for a bare {import}; the import's name or id.
     *  @return list<string> */
    public static function importCalls(string $text): array
    {
        return array_column(self::importCallArgs($text), 0);
    }

    /** importCalls() with the mode of each call as written ('' = none; ending in '{' = an expression
     *  sets it) and the delimiter after the command name: ':', '(' or '' for a bare {import}
     *  @return list<array{string, string, string}> */
    public static function importCallArgs(string $text): array
    {
        // the '{' of an expression in the mode is only looked at - it may open another {import}
        preg_match_all('/\{import(?:\(([^)}]*)\)?|:([^:}]*)(?::([^:{}]*)(?:(?=(\{))|))?|(?=\}))/i', $text, $calls, PREG_SET_ORDER);
        return array_map(static fn(array $call): array => [($call[1] ?? '') . ($call[2] ?? ''), ($call[3] ?? '') . ($call[4] ?? ''), substr($call[0], 7, 1)], $calls);
    }

    /** {import} normalized as it runs: the import trimmed, the mode trimmed and lower-cased, '' = run
     *  @return array{string, string} */
    public static function importCall(string $ref, string $mode): array
    {
        $mode = strtolower(trim($mode));
        return [trim($ref), ($mode === '') ? 'run' : $mode];
    }

    /** Whether the task's own text (task or condition) calls {import:$ref:$mode}, normalized as
     *  importCall() - a call in a view, an included text or an item the task shows is not the task's.
     *  The import is compared as Definition::nameKey() compares names. */
    public function callsImport(string $ref, string $mode): bool
    {
        foreach (self::importCallArgs($this->task . "\n" . $this->condition) as [$own_ref, $own_mode, $form]) {
            [$own_ref, $own_mode] = self::importCall($own_ref, $own_mode);
            if (($form === ':') && ($own_mode === $mode) && (\AA\Import\Definition::nameKey($own_ref) === \AA\Import\Definition::nameKey($ref))) {
                return true;
            }
        }
        return false;
    }

    /** whether an event runs the task - besides its time, if it has one */
    public function hasEvent(): bool
    {
        return (bool) array_filter((array) $this->event, static fn(mixed $e): bool => trim((string) $e) !== '');
    }

    /** The page of the tasks also lets in users who only edit the forms, but an import belongs to
     *  the users who manage the feeding of the slice. A task run on an event would run again on the
     *  items its import saves - for good. */
    public function formRefusal(): ?string
    {
        if (!$this->usesImport()) {
            return null;
        }
        if ($this->hasEvent()) {
            return _m('The task was not saved - a task run on an event may not call {import}: the items it imports would run the task again.');
        }
        if (!IfSlPerm(PS_FEEDING, $this->getOwnerId())) {
            return _m('The task was not saved - only a user who manages the feeding of the slice may save a task with {import}.');
        }
        return null;
    }

    /** A link may open a new task with a name, a time and a plain {import} call - another
     *  expression from a link is dropped, the user would save it without reading it.
     *  @inheritDoc
     */
    public static function formPrefill(mixed $requested): array
    {
        if (!is_array($requested)) {
            return [];
        }
        $valid = [
            // the name is shown in lists - no markup, no expression
            'aa_name' => static fn(string $v): bool => (bool) preg_match('/\A[^<>&"{}\x00-\x1f]{1,100}\z/u', $v),
            'task'    => static fn(string $v): bool => (bool) preg_match('/\A\{import:[0-9a-f]{32}:(?:run|changed|check)\}\z/', $v),
            // strtotime() reads only up to a NUL byte, so control characters are refused first
            'time'    => static fn(string $v): bool => !preg_match('/[\x00-\x1f]/', $v) && (strtotime($v) !== false),
        ];
        $prefill = [];
        foreach ($valid as $key => $is_valid) {
            if (is_string($requested[$key] ?? null) && $is_valid($requested[$key])) {
                $prefill[$key] = $requested[$key];
            }
        }
        return $prefill;
    }

    /**
     * @param string $id
     * @return string
     */
    public static function toexecuteSelector($id): string
    {
        return "Plannedtask_$id";
    }

    /** method called after save */
    public function aftersave(): void
    {
        $toexecute = new Toexecute();
        $toexecute->cancel_all(self::toexecuteSelector($this->getId()));
        // a waiting "Run now" and the runs waiting for the items of an event hold a copy of the task
        // as it was - the old version must not run
        $toexecute->cancelBeginning(self::toexecuteSelector($this->getId()) . ':');
        $this->schedule();
    }

    /** check if the task is scheduled and if not - schedule it for future execution
     *  @param ?string $event_item  the item whose event runs the task: each item waits for its own run -
     *                              under one row of the task an item saved while another waits would get none
     */
    public function schedule($force_time = null, ?string $event_item = null): string
    {
        $time = is_null($force_time) ? $this->nexttime() : $force_time;
        if ($time >= time()) {
            $toexecute = new Toexecute();
            $toexecute->laterOnce($this, [], self::toexecuteSelector($this->getId()) . ($event_item ? ":$event_item" : ''), 100, $time);
        }
        return "$time>=" . time() . ' ';
    }

    public static function getForm($oid = null, $owner = null, $otype = null)
    {
        $form = parent::getForm($oid, $owner, $otype);
        $next_time = DB_AA::select1('execute_after', "SELECT execute_after FROM `toexecute`", [['selector', "Plannedtask_$oid"]]);
        $next_time = $next_time ? date('Y-m-d H:i', $next_time) : _m('not scheduled, yet');
        // $last_execution = DB_AA::select1("SELECT time FROM `log`", 'time', array(array('type','TOEXECUTE'),array('selector',"Plannedtask_$oid")));
        // $last_execution = $last_execution ? date('Y-m-d H:i',$last_execution) : _m('no log entry, yet');

        $form->addRow(new AA_Formrow_Text(_m('next run') . ": $next_time"));
        // $form->addRow(new AA_Formrow_Text(_m('last execution'). ": $last_execution" ));
        return $form;
    }

    public static function executeForEvent(string $module_id, string $event_id, string $item_id): void
    {
        $tasks = AA::Contentcache()->get_result(['AA_Plannedtask', 'getModuleTasks'], [$module_id, $event_id], '', true);
        foreach ($tasks as $task) {
            if (is_long_id($item_id)) {
                $task->setProperty('item_id', $item_id);
            }
            if (($shift = (int) $task->getProperty('shift')) === 0) {
                $task->toexecutelater();
            } else {
                $task->schedule(time() + $shift, is_long_id($item_id) ? $item_id : null);
            }
        }
    }

    /** get tasks for module and event (used mainly for caching - when moved multiple items to trash...))
     * @param string $module_id
     * @param string $event_id
     * @return AA_Plannedtask[]
     */
    public static function getModuleTasks($module_id, $event_id): array
    {
        $aa_set = new AA_Set();
        $aa_set->setModules([$module_id]);
        $aa_set->addCondition(new AA_Condition('event', '==', $event_id));

        $zids = AA_Object::querySet('AA_Plannedtask', $aa_set);
        $tasks = [];

        foreach ($zids as $id) {
            $task = AA_Object::load($id, 'AA_Plannedtask');
            if ($task instanceof self) {
                $tasks[] = $task;
            }
        }
        return $tasks;
    }

}
