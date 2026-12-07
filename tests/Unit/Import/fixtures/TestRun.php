<?php

declare(strict_types=1);

namespace Tests\Unit\Import\Fixtures;

use AA\Import\Context;
use AA\Import\Mapping;
use AA\Import\Run;
use AA\Import\SourceInterface;
use AA\IO\Grabber\AbstractGrabber;
use AA\IO\Saver;
use AA\Later\BatchBudget;
use AA\Later\BatchStepResult;
use AA;
use AA_Item;
use AA_Set;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Unit\IO\Fixtures\RecordingSaver;
use zids;

require_once __DIR__ . '/../../IO/fixtures/RecordingSaver.php';
require_once __DIR__ . '/ScriptedSource.php';

/**
 * A Run over the test's source, with savers that record instead of storing, an HTTP connection
 * that never leaves the process and the test's clock. Each item a saver looks up by its key (or,
 * without a key, by the id of its row) costs $itemSeconds of that clock, so a test decides how much
 * of a job fits in a step. What earlier savers stored, a saver finds in the database.
 */
final class TestRun extends Run
{
    public static ?int $now = null;
    public static ?float $microNow = null;
    public static float $itemSeconds = 0.0;
    /** null = the source of the snapshot, from the Registry */
    public static ?SourceInterface $source = null;
    /** @var array<string, string> key values => item id the savers' key lookup finds */
    public static array $existing = [];
    /** @var array<string, array<string, list<string>>> item id => field => values the savers read as stored */
    public static array $current = [];
    /** @var array<string, string> item id => slice the savers' lookup by item id finds it in */
    public static array $itemSlices = [];
    /** @var list<RecordingSaver> the savers of the jobs, in order */
    public static array $savers = [];
    /** @var list<int> the bins of each key lookup of the savers, in order */
    public static array $keyBins = [];
    /** @var list<BatchBudget> the budget of each work() */
    public static array $budgets = [];
    /** @var list<BatchStepResult> what each step handed to commitStep() */
    public static array $committed = [];
    /** @var list<BatchBudget> the budget of each Context made */
    public static array $contextBudgets = [];
    /** null = the core's */
    public static ?int $overrun = null;
    /** @var ?\Closure(string, AA_Item, string): void runs in place of the expression after a stream:
     *  expression, its item, AA::$slice_id; null = AA::Un() itself */
    public static ?\Closure $evaluate = null;
    /** @var list<array{string, array<string, mixed>, string}> the expressions run: expression, item fields, slice */
    public static array $evaluated = [];
    /** @var ?\Closure(string, string): MockResponse answers the run's requests (method, URL); null = none may be made */
    public static ?\Closure $http = null;
    /** @var list<string> "METHOD url" of the requests answered by $http */
    public static array $requests = [];
    /** how many times a step planned the upkeep of the readers' logins */
    public static int $readersUpkeep = 0;

    public static function reset(): void
    {
        self::$now       = null;
        self::$microNow  = null;
        self::$itemSeconds = 0.0;
        self::$source    = null;
        self::$existing  = [];
        self::$current   = [];
        self::$itemSlices = [];
        self::$savers    = [];
        self::$keyBins   = [];
        self::$budgets   = [];
        self::$committed = [];
        self::$contextBudgets = [];
        self::$overrun   = null;
        self::$evaluate  = null;
        self::$evaluated = [];
        self::$http      = null;
        self::$requests  = [];
        self::$readersUpkeep = 0;
        ScriptedSource::$credentials = [];
    }

    /** @return list<array<string, list<string>>> what the savers stored: field => values of each item */
    public static function stored(): array
    {
        $items = [];
        foreach (self::$savers as $saver) {
            foreach ($saver->stored as $stored) {
                $items[] = array_map(
                    static fn(array $values): array => array_map(static fn($v): string => (string) (is_array($v) ? ($v['value'] ?? '') : $v), $values),
                    array_filter($stored['content']->getContent(), 'is_array'),
                );
            }
        }
        return $items;
    }

    /** @return list<string> the first value of $field of each stored item */
    public static function storedValues(string $field): array
    {
        return array_map(static fn(array $item): string => $item[$field][0] ?? '', self::stored());
    }

    protected function keepReaders(): void
    {
        self::$readersUpkeep++;
    }

    protected function source(): SourceInterface
    {
        return self::$source ?? parent::source();
    }

    protected function saver(AbstractGrabber $g, array $transformations, Mapping $mapping): Saver
    {
        $saver = new class ($g, $transformations, $this->targetSlice(), $mapping->storeMode, $this->idMode($mapping)) extends RecordingSaver {
            protected function findByKey(AA_Set $set): zids
            {
                TestRun::$microNow = (TestRun::$microNow ?? 0.0) + TestRun::$itemSeconds;
                TestRun::$keyBins[] = $set->getBins();
                return parent::findByKey($set);
            }

            /** an import without a key looks up the id of each row instead */
            protected function isStored(string $id): bool
            {
                TestRun::$microNow = (TestRun::$microNow ?? 0.0) + TestRun::$itemSeconds;
                return parent::isStored($id);
            }
        };
        $saver->existing     = self::$existing;
        $saver->current      = self::$current;
        $saver->itemSlices   = self::$itemSlices + array_fill_keys(array_merge([], ...array_map(static fn(RecordingSaver $s): array => $s->storedIds(), self::$savers)), $this->targetSlice());
        $saver->storedBefore = array_merge([], ...array_map(static fn(RecordingSaver $s): array => $s->storedIds(), self::$savers));
        self::$savers[]  = $saver;
        return $saver;
    }

    /** the keys the test's source declares - a custom test source is not in the Registry */
    protected function keys(): array
    {
        return $this->source()::credentials();
    }

    protected function connection(BatchBudget $budget): array
    {
        self::$contextBudgets[] = $budget;
        $offline = new MockHttpClient(static function (string $method, string $url): MockResponse {
            self::$requests[] = "$method $url";
            return (self::$http ?? throw new \LogicException('A test run went to the network'))($method, $url);
        });
        return [$offline, static fn(): array => []];
    }

    protected function work(array $from, BatchBudget $budget, mixed $fetched): BatchStepResult
    {
        self::$budgets[] = $budget;
        return parent::work($from, $budget, $fetched);
    }

    /** one work() of a step from $from, outside the queue, with the step's 27 s */
    public function workOnce(array $from): BatchStepResult
    {
        return $this->work($from, new BatchBudget((self::$microNow ?? 0.0) + 27.0, 0, 0, static fn(): float => self::$microNow ?? 0.0), null);
    }

    /** onRetriesExhausted() called directly, as the core calls it after three steps without progress */
    public function exhausted(BatchStepResult $last): ?BatchStepResult
    {
        // as in a step, which holds the lease: the hook's budget ends 30 s before it
        $this->lease = ($this->lease !== '') ? $this->lease : (string) (static::now() + 600);
        return $this->onRetriesExhausted($last);
    }

    protected function commitStep(BatchStepResult $r): void
    {
        self::$committed[] = $r;
        parent::commitStep($r);
    }

    protected function unalias(string $expression, AA_Item $item): void
    {
        $fields = [];
        foreach ($item->getContent() as $name => $values) {
            $fields[(string) $name] = is_array($values) ? array_map(static fn($v) => is_array($v) ? ($v['value'] ?? '') : $v, $values) : $values;
        }
        self::$evaluated[] = [$expression, $fields, (string) AA::$slice_id];
        if (self::$evaluate) {
            (self::$evaluate)($expression, $item, (string) AA::$slice_id);
            return;
        }
        parent::unalias($expression, $item);
    }

    protected function overrun(): int
    {
        return self::$overrun ?? parent::overrun();
    }

    protected static function now(): int
    {
        return self::$now ?? parent::now();
    }

    protected static function microNow(): float
    {
        return self::$microNow ?? parent::microNow();
    }
}
