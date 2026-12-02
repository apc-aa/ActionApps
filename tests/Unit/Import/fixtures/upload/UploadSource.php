<?php

declare(strict_types=1);

use AA\Import\AbstractSource;
use AA\Import\Context;
use AA\Import\Stream;
use AA\Import\Uploadable;

/** A source fed by an uploaded file; making it fails, as the list of such imports must not need it */
final class UploadSource extends AbstractSource implements Uploadable
{
    public static function name(): string
    {
        return 'Upload';
    }

    public static function description(): string
    {
        return 'Fed by a file';
    }

    public static function accept(): string
    {
        return '.xml,text/xml';
    }

    public static function getClassProperties(): array
    {
        return [];
    }

    public static function fromSettings(array $settings): static
    {
        throw new \LogicException('The list of uploadable imports made a source');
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
