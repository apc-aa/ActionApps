<?php

declare(strict_types=1);

namespace AA\Import\Source;

use AA\Import\AbstractSource;
use AA\Import\Context;
use AA\Import\Job;
use AA\Import\Mapping;
use AA\Import\OneStream;
use AA\Import\Stream;
use AA\Import\Uploadable;
use AA\IO\Grabber\CtkNewsML;

/**
 * News of the ČTK agency from the NewsML file an editor uploads, into the holding bin of the slice.
 * The mapping is fixed: the slice of the news is set up for it, and nothing in it is an expression.
 */
final class CtkSource extends AbstractSource implements OneStream, Uploadable
{
    /** the file is parsed whole in memory, several times its size */
    public const MAX_BYTES = 5 * 1024 * 1024;

    public static function name(): string
    {
        return _m('ČTK news (XML file)');
    }

    public static function description(): string
    {
        return _m('Imports the news of an XML file exported from ČTK into the holding bin; news already in the slice, outside the trash, are skipped.');
    }

    public static function accept(): string
    {
        return '.xml,text/xml,application/xml';
    }

    /** the fixed mapping fits only a slice set up for the news, so a superadmin decides where it goes */
    public static function restricted(): bool
    {
        return true;
    }

    public static function getClassProperties(): array
    {
        return [];
    }

    public static function fromSettings(array $settings): static
    {
        return new self();
    }

    /** a news item is stored once, wherever the editors moved it - except the trash: from there it is read again */
    public function keyBins(): int
    {
        return \AA_BIN_ALL & ~\AA_BIN_TRASH;
    }

    public function maxBytes(): int
    {
        return self::MAX_BYTES;
    }

    public function streams(): iterable
    {
        return [new Stream('ctk', 'ČTK', [])];
    }

    public function jobs(Stream $stream, Context $ctx, ?string $known): iterable
    {
        yield new Job('ctk', new CtkNewsML('', $ctx->upload()), []);
    }

    /** status 2 = the holding bin, where the editors pick what to publish; the expiry date is "never" */
    public function defaultMapping(): Mapping
    {
        $rows = [];
        foreach (['headline........' => 'headline', 'place..........3' => 'city', 'publish_date....' => 'created', 'full_text......1' => 'body'] as $to => $from) {
            $rows[] = ['to' => $to, 't' => 'copyfield', 'p' => ['field2copy' => $from]];
        }
        foreach (['expiry_date.....' => '2145913199', 'source.........1' => 'ČTK', 'source_href.....' => 'https://www.ctk.cz/', 'status_code.....' => '2'] as $to => $value) {
            $rows[] = ['to' => $to, 't' => 'exactvalues', 'p' => ['new_content' => $value]];
        }
        return new Mapping($rows, ['headline........', 'publish_date....'], 'insert');
    }
}
