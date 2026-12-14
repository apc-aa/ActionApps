<?php

declare(strict_types=1);

namespace AA\Later;

use AA\IO\DB\DB_AA;
use AA\Util\ChangesMonitor;
use AA_Object;
use AA_Slice;
use zids;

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
    private const ITEMS = 200;

    /** items the estimate counts the history of */
    private const SAMPLE = 200;

    /**
     * @param string   $slice_id '' = the nightly run, which plans a task for each slice keeping its history N days
     * @param int|null $before   unixtime - the history older than it is deleted; null - all of it
     * @param string   $after    id of the last item done by the runs before
     */
    public function __construct(private string $slice_id = '', private ?int $before = null, private string $after = '') {}

    /** @see \AA\Later\LaterInterface */
    public function toexecutelater($params = []): string
    {
        if ($this->slice_id === '') {
            $kept = self::keptDays();
            foreach ($kept as $slice_id => $days) {
                self::plan($slice_id, time() - $days * 86400);
            }
            return sprintf('history is deleted by age in %d slices', count($kept));
        }
        // a follow-up of the run before may still wait - two runs would do the same items
        if (($this->after === '') && Toexecute::scheduledTask(self::selector($this->slice_id, true))['id']) {
            return 'the previous run is not finished yet';
        }
        $start  = microtime(true);
        $budget = min(self::BUDGET, (Toexecute::timeLeft() ?? self::BUDGET) / 2);
        return $this->prune(static fn(): bool => (microtime(true) - $start) >= $budget);
    }

    /** Deletes step by step till $spent() says the time is over (asked after each step, so a run always
     *  moves on); the items left go to a follow-up task.
     *  @param callable(): bool $spent */
    public function prune(callable $spent): string
    {
        $ids     = self::itemIds($this->slice_id, $this->after);
        $start   = microtime(true);
        $deleted = $items = 0;
        $after   = $this->after;
        while ($ids) {
            $step     = array_splice($ids, 0, self::ITEMS);
            $deleted += ChangesMonitor::deleteChanges($step, ['h'], $this->before);
            $items   += count($step);
            $after    = (string) end($step);
            if ($spent()) {
                break;
            }
        }
        $ret = sprintf('%d changes of %d items deleted in %.1f s', $deleted, $items, microtime(true) - $start);
        if ($ids) {
            (new Toexecute())->later(new self($this->slice_id, $this->before, $after), [], self::selector($this->slice_id, true), 10);
            $ret .= sprintf('; %d items left', count($ids));
        }
        return $ret;
    }

    /** Queues the deleting of the history of the slice's items older than $before (null - all of it). */
    public static function plan(string $slice_id, ?int $before): void
    {
        (new Toexecute())->laterOnce(new self($slice_id, $before), [], self::selector($slice_id), 10);
    }

    /** a run for the slice waits in the queue or works */
    public static function isPlanned(string $slice_id): bool
    {
        return Toexecute::scheduledTask(self::selector($slice_id))['id'] || Toexecute::scheduledTask(self::selector($slice_id, true))['id'];
    }

    /** The follow-up has a selector of its own: laterOnce() on the selector of the task being executed
     *  would see the row of that very task and add nothing. */
    private static function selector(string $slice_id, bool $follow_up = false): string
    {
        return "HistoryPrune_$slice_id" . ($follow_up ? ':rest' : '');
    }

    /** Days of the slice setting "Store item history for N days"; null - nothing is deleted by age
     *  (ALL or empty keeps the history for good, 0 stores none). */
    public static function days(mixed $historylog): ?int
    {
        $value = trim((string) $historylog);
        return (ctype_digit($value) && ((int) $value > 0)) ? (int) $value : null;
    }

    /** The slices which keep their history a number of days.
     * @return array<string, int> slice id => days
     */
    public static function keptDays(): array
    {
        $objects = [];
        foreach (DB_AA::select(['object_id' => 'value'], 'SELECT `object_id`, `value` FROM `object_text`', [['property', 'historylog']]) as $object_id => $value) {
            if (self::days($value) !== null) {
                $objects[] = (string) $object_id;
            }
        }
        $ret = [];
        foreach ($objects ? AA_Object::loadProperties($objects, 'aa_owner') : [] as $owners) {
            $slice_id = (string) reset($owners);
            // asked the slice again: the row may be of a deleted slice, or of another kind of settings
            $days     = self::days(AA_Slice::getOwnModule($slice_id)?->getProperty('historylog'));
            if ($days !== null) {
                $ret[$slice_id] = $days;
            }
        }
        return $ret;
    }

    /** How many changes the history of the slice's items holds. Counting them all reads the history of
     *  every item, so above SAMPLE items the number is counted on SAMPLE of them spread over the whole slice.
     * @return array{int, bool} the count, and whether it is an estimate
     */
    public static function estimate(string $slice_id): array
    {
        $ids    = self::itemIds($slice_id);
        $sample = self::sample($ids, self::SAMPLE);
        if (!$sample) {
            return [0, false];
        }
        $changes = DB_AA::count('change', [['type', 'h'], ['resource_id', $sample]]);
        return (count($sample) === count($ids)) ? [$changes, false] : [(int) round($changes * count($ids) / count($sample)), true];
    }

    /** at most $size of $ids, spread evenly over the whole list
     * @param list<string> $ids
     * @return list<string>
     */
    public static function sample(array $ids, int $size): array
    {
        if (count($ids) <= $size) {
            return $ids;
        }
        $ret  = [];
        $step = count($ids) / $size;
        for ($i = 0; $i < $size; ++$i) {
            $ret[] = $ids[(int) floor($i * $step)];
        }
        return $ret;
    }

    /** Ids of the slice's items in all bins, in the order of the ids, only those after $after. All at once:
     *  no index gives the items of a slice in this order, and a million ids is some 100 MB.
     * @return list<string>
     */
    private static function itemIds(string $slice_id, string $after = ''): array
    {
        $ids = (new zids(DB_AA::select('id', 'SELECT `id` FROM `item`', [['slice_id', $slice_id, 'l']]), 'p'))->longids();
        sort($ids, SORT_STRING);
        return ($after === '') ? $ids : array_values(array_filter($ids, static fn(string $id): bool => strcmp($id, $after) > 0));
    }
}
