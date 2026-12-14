<?php

declare(strict_types=1);

namespace AA\Later;

use AA\IO\DB\DB_AA;
use AA\Util\ChangesMonitor;
use AA_Object;
use AA_Slice;
use RuntimeException;

/** Deletes the stored history of the items of a slice, as a queue task.
 *
 *  Two uses: the nightly run deletes what is older than the slice setting "Store item history for
 *  N days", and the History page of a slice with the history switched off deletes all that was
 *  stored before (History_Purge). Nothing is deleted from a slice that keeps all its history.
 *
 *  The `change` table does not know the slice, so the task goes through the items of the slice in
 *  the order of their ids. A run works BUDGET seconds and queues itself again with the id of the last
 *  item done - the history of a big slice is tens of millions of rows. The weekly OptimizeTables
 *  gives the space back.
 */
class HistoryPrune implements LaterInterface
{
    /** seconds of deleting per run; the rest goes to a follow-up task, the queue serves the others in between */
    public const BUDGET = 20;

    /** items whose history one step deletes */
    public const ITEMS = 500;

    /** items the estimate counts the history of */
    public const SAMPLE = 200;

    /**
     * @param string $slice_id '' = the nightly run, which plans a task for each slice keeping its history N days
     * @param bool   $all      asked for on the History page of a slice which stores none: all of it goes, not only the old
     * @param string $after    id of the last item done by the runs before
     */
    public function __construct(private string $slice_id = '', private bool $all = false, private string $after = '') {}

    /** @see \AA\Later\LaterInterface */
    public function toexecutelater($params = []): string
    {
        if ($this->slice_id === '') {
            $kept = self::keptDays();
            foreach (array_keys($kept) as $slice_id) {
                self::plan($slice_id);
            }
            return sprintf('history is deleted by age in %d slices', count($kept));
        }
        // asked by every run: the setting may change while the task waits, and what the slice keeps now must stay
        $days = AA_Slice::getOwnModule($this->slice_id)?->historyDays();
        if ($this->all ? ($days !== 0) : (($days ?? 0) === 0)) {
            return 'nothing deleted - the slice keeps its history another way now';
        }
        $budget = min(self::BUDGET, (Toexecute::timeLeft() ?? self::BUDGET) / 2);
        return $this->prune(new BatchBudget(microtime(true) + $budget), $this->all ? null : time() - (int) $days * 86400);
    }

    /** Deletes step by step till the budget is spent (asked after each step, so a run always moves on);
     *  the items left go to a follow-up task.
     *  @param ?int $before unixtime - only the history older than it is deleted; null - all of it */
    public function prune(BatchBudget $budget, ?int $before): string
    {
        $start   = microtime(true);
        $deleted = $items = 0;
        $after   = $this->after;
        do {
            $ids      = self::itemIds($this->slice_id, $after, self::ITEMS);
            $deleted += ChangesMonitor::deleteChanges($ids, ['h'], $before);
            $items   += count($ids);
            $more     = count($ids) === self::ITEMS;
            // only a whole id can be asked from (an old one may be shorter); the items after it are done once more
            $whole    = array_filter($ids, is_long_id(...));
            if ($more && !$whole) {
                throw new RuntimeException("HistoryPrune: no item of the slice {$this->slice_id} after '$after' has an id to go on from");
            }
            $after    = $whole ? (string) end($whole) : $after;
        } while ($more && !$budget->spent());
        $ret = sprintf('%d changes of %d items deleted in %.1f s', $deleted, $items, microtime(true) - $start);
        if ($more) {
            // at the round's end, not now: the queue would take it again at once and leave the tasks behind it waiting.
            // later(), not laterOnce(): that one would see the row of this very task and add nothing
            $left = Toexecute::timeLeft();
            (new Toexecute())->later(new self($this->slice_id, $this->all, $after), [], self::selector($this->slice_id, $this->all), 10, ($left === null) ? null : time() + (int) ceil($left) + 1);
            $ret .= "; goes on after the item $after";
        }
        return $ret;
    }

    /** Queues the deleting of the slice's history: all of it ($all, for a slice storing none), or what is
     *  older than its days. Nothing is added while such a run for the slice waits or works. */
    public static function plan(string $slice_id, bool $all = false): void
    {
        (new Toexecute())->laterOnce(new self($slice_id, $all), [], self::selector($slice_id, $all), 10);
    }

    /** a run deleting all the history of the slice waits in the queue or works */
    public static function isPlanned(string $slice_id): bool
    {
        return (bool) Toexecute::scheduledTask(self::selector($slice_id, true))['id'];
    }

    /** The two kinds wait apart: a run by age still queued when the slice is switched to store none ends
     *  without deleting, and must not stand in the way of the one asked for then. */
    private static function selector(string $slice_id, bool $all): string
    {
        return "HistoryPrune_$slice_id" . ($all ? ':all' : '');
    }

    /** The slices which keep their history a number of days.
     * @return array<string, int> slice id => days
     */
    public static function keptDays(): array
    {
        $objects = [];
        foreach (DB_AA::select(['object_id' => 'value'], 'SELECT `object_id`, `value` FROM `object_text`', [['property', 'historylog']]) as $object_id => $value) {
            if ((int) trim((string) $value) > 0) {
                $objects[] = (string) $object_id;
            }
        }
        $ret = [];
        foreach ($objects ? AA_Object::loadProperties($objects, 'aa_owner') : [] as $owners) {
            $slice_id = (string) reset($owners);
            // the slice says it: the row may be of settings of another kind, or of a slice that is gone
            $days     = AA_Slice::getOwnModule($slice_id)?->historyDays();
            if ($days) {
                $ret[$slice_id] = $days;
            }
        }
        return $ret;
    }

    /** How many changes the history of the slice's items holds. Counting them all reads the history of
     *  every item, so in a slice of more than SAMPLE items they are counted on SAMPLE of them - the first
     *  by id: the ids are hashes, which makes them a sample as good as any other.
     * @return array{?int, bool} the count, and whether it is an estimate; null - some, their number unknown
     */
    public static function estimate(string $slice_id): array
    {
        $sample  = self::itemIds($slice_id, '', self::SAMPLE);
        $changes = $sample ? DB_AA::count('change', [['type', 'h'], ['resource_id', $sample]]) : 0;
        $items   = (count($sample) < self::SAMPLE) ? count($sample) : DB_AA::count('item', [['slice_id', $slice_id, 'l']]);
        if ($items <= count($sample)) {
            return [$changes, false];
        }
        if ($changes) {
            return [(int) round($changes * $items / count($sample)), true];
        }
        // none in the sample is not none in the slice; without any, this asks about every item of the slice
        $some = DB_AA::test(['item', 'change'], [['item.slice_id', $slice_id, 'l'], ['change.type', 'h'], ['change.resource_id', 'LOWER(HEX(`item`.`id`))', 'j']]);
        return $some ? [null, true] : [0, false];
    }

    /** Ids of the slice's items in all bins, in the order of the ids: the first $limit after $after.
     * @return list<string>
     */
    private static function itemIds(string $slice_id, string $after, int $limit): array
    {
        $where = [['slice_id', $slice_id, 'l'], ...(($after === '') ? [] : [['id', $after, 'l>']])];
        return DB_AA::select('unpackid', 'SELECT LOWER(HEX(`id`)) AS unpackid FROM `item`', $where, ['`id`'], null, $limit);
    }
}
