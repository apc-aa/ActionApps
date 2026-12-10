<?php

declare(strict_types=1);

namespace AA\Tts;

/** What a conversion reads from an item and writes back. */
interface ItemAccess
{
    /** Always fresh from the database: a store made during a long run must be seen.
     *  null - the item or the field is gone, or the field is not read aloud any more */
    public function load(string $item_id, string $field_id): ?Subject;

    /** the Text expression over the item as plain UTF-8, '' - nothing to read */
    public function text(Subject $subject): string;

    /** the Condition expression over the item; an empty condition passes, an empty result or 0 does not */
    public function passes(Subject $subject): bool;

    /** stores $address ('' empties the field) without an event, feeding or a new last_edit */
    public function write(Subject $subject, string $address): bool;
}
