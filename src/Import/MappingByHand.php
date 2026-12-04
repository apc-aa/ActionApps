<?php

declare(strict_types=1);

namespace AA\Import;

/**
 * A source that gives no mapping: which field takes what is set on the page. Saving its settings
 * leaves the stored mapping as it is, and there is nothing to reset the mapping from.
 */
interface MappingByHand {}
