<?php

declare(strict_types=1);

namespace AA\View;

use Closure;
use Stringable;

/**
 * The number of items of a listing: known, or counted when first asked. A listing that read only its first rows
 * learns the count from the whole query - run only when a template asks for it, at most once.
 */
final class ListCount implements Stringable
{
    /** @param int|Closure(): int $count the number, or what counts it */
    private function __construct(private int|Closure $count) {}

    public static function known(int $count): self
    {
        return new self($count);
    }

    /** @param Closure(): int $counter */
    public static function later(Closure $counter): self
    {
        return new self($counter);
    }

    public function get(): int
    {
        if ($this->count instanceof Closure) {
            $this->count = ($this->count)();
        }
        return $this->count;
    }

    public function isKnown(): bool
    {
        return is_int($this->count);
    }

    /** the count as the _#ID_COUNT alias of a listing prints it - zero, or no count at all, as " 0" */
    public static function aliasText(self|int|string|null $count): string
    {
        return ((string) $count) ?: ' 0';
    }

    /** code that reads the count as a number from $GLOBALS['QueryIDsCount'] gets it so */
    public function __toString(): string
    {
        return (string) $this->get();
    }
}
