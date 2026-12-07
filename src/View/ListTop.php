<?php

declare(strict_types=1);

namespace AA\View;

use zids;

/** The first ids of a listing and the count of the whole listing (QueryZidsTop()). */
final class ListTop
{
    public function __construct(
        public readonly zids $zids,
        public readonly ListCount $count,
    ) {}
}
