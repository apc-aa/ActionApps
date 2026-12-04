<?php

declare(strict_types=1);

namespace Tests\Unit\Import\Fixtures;

use AA\Import\CheckResult;
use AA\Import\ColumnsCheckable;
use AA\Import\Context;
use AA\IO\DB\DB_AA;

require_once __DIR__ . '/ScriptedSource.php';

/** A ScriptedSource that answers check() as the test sets it, and records whether a transaction was
 *  open, the seconds left in the budget of the newest Context and the columns the run told it */
final class CheckedSource extends ScriptedSource implements ColumnsCheckable
{
    /** the answer, or what check() throws */
    public CheckResult|\Exception $check;

    /** @var ?\Closure(self, Context): void runs first in check() - a test changes the source there */
    public ?\Closure $onCheck = null;

    /** @var list<array{tx: bool, left: ?float}> the check() calls */
    public array $checkCalls = [];

    /** @var list<list<string>> the columns of each checkColumns() */
    public array $columnsAsked = [];

    public function __construct()
    {
        $this->check = new CheckResult(true, '', '');
    }

    public function checkColumns(Context $ctx, array $columns): CheckResult
    {
        $this->columnsAsked[] = $columns;
        return $this->check($ctx);
    }

    public function check(Context $ctx): CheckResult
    {
        if ($this->onCheck) {
            ($this->onCheck)($this, $ctx);
        }
        $budget             = end(TestRun::$contextBudgets);
        $this->checkCalls[] = ['tx' => DB_AA::inTransaction(), 'left' => $budget ? $budget->secondsLeft() : null];
        if ($this->check instanceof \Exception) {
            throw $this->check;
        }
        return $this->check;
    }
}
