<?php

declare(strict_types=1);

use AA\Import\AbstractSource;
use AA\Import\Context;
use AA\Import\Mapping;
use AA\Import\Stream;
use AA\Import\Uploadable;

/** A source fed by an uploaded file that a run can be started with - one stream, no jobs */
final class FileSource extends AbstractSource implements Uploadable
{
    /** the largest file it takes */
    public static int $maxBytes = 100;

    /** its default mapping; null = none */
    public static ?Mapping $mapping = null;

    public static function name(): string
    {
        return 'File';
    }

    public static function description(): string
    {
        return 'Fed by a file, started';
    }

    public static function accept(): string
    {
        return '.txt';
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
        return [new Stream('file', 'The file', [])];
    }

    public function jobs(Stream $stream, Context $ctx, ?string $known): iterable
    {
        return [];
    }

    public function maxBytes(): int
    {
        return self::$maxBytes;
    }

    public function defaultMapping(): Mapping
    {
        return self::$mapping ?? parent::defaultMapping();
    }
}
