<?php

declare(strict_types=1);

namespace AA\Import;

/**
 * A source whose data are one stream - a file, a single address. Its pages do not speak of streams:
 * no list of them, no choice of one, no count of those done. Read from the class - the pages never
 * create a source to learn it.
 */
interface OneStream {}
