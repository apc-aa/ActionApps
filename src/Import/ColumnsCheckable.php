<?php

declare(strict_types=1);

namespace AA\Import;

/**
 * A source whose data name their columns once for all items (the first row of a CSV file). Its check
 * is told the columns the mapping copies and fails when the data lack one: the import would store ''
 * into that field of every item.
 */
interface ColumnsCheckable extends Checkable
{
    /** @param list<string> $columns the columns the mapping copies as they are */
    public function checkColumns(Context $ctx, array $columns): CheckResult;
}
