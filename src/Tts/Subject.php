<?php

declare(strict_types=1);

namespace AA\Tts;

/** One field of one item as a conversion sees it. */
final class Subject
{
    public function __construct(
        public readonly string $slice_id,
        public readonly string $item_id,
        public readonly string $field_id,
        public readonly Setting $setting,
        /** the item may be heard by anyone: active bin (pending too), not expired, slice without a reading password */
        public readonly bool $convertible,
        /** what the field holds now - untrusted, an import or a copy may write anything there */
        public readonly string $address,
        /** unix time of the item's last store by an editor or an import - the task's own write keeps it */
        public readonly int $last_edit,
    ) {}
}
