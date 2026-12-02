<?php

declare(strict_types=1);

use AA\Import\AbstractSource;
use AA\Import\Context;
use AA\Import\Stream;

/** A source only a superadmin adds; the test can make restricted() fail */
final class RestrictedSource extends AbstractSource
{
    /** thrown by restricted() */
    public static ?\Throwable $fail = null;

    public static function name(): string
    {
        return 'Restricted';
    }

    public static function description(): string
    {
        return 'Only for a superadmin';
    }

    public static function restricted(): bool
    {
        if (self::$fail) {
            throw self::$fail;
        }
        return true;
    }

    public static function getClassProperties(): array
    {
        return [];
    }

    public static function fromSettings(array $settings): static
    {
        return new static();
    }

    public function streams(): iterable
    {
        return [];
    }

    public function jobs(Stream $stream, Context $ctx, ?string $known): iterable
    {
        return [];
    }
}
