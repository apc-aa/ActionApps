<?php

declare(strict_types=1);

namespace AA\Import\Source;

use AA\Import\AbstractSource;
use AA\Import\CheckResult;
use AA\Import\ColumnsCheckable;
use AA\Import\Context;
use AA\Import\Job;
use AA\Import\Mapping;
use AA\Import\MappingByHand;
use AA\Import\OneStream;
use AA\Import\Stream;
use AA\Import\Uploadable;
use AA\IO\Grabber\CSV;
use AA\IO\SourceRefused;

/**
 * A CSV file uploaded in the import of the slice (or its text pasted there). Which column fills which
 * field is set on the page (MappingByHand). A file not in UTF-8 is read in the encoding of the
 * settings - Excel saves "CSV" in the encoding of the Windows.
 */
final class CsvfileSource extends AbstractSource implements Uploadable, ColumnsCheckable, MappingByHand, OneStream
{
    /** the grabber parses the whole file into memory, several times its size, and again in each step */
    public const MAX_BYTES = 5 * 1024 * 1024;

    private function __construct(
        private readonly string $delimiter,
        private readonly string $enclosure,
        private readonly bool $caption,
        private readonly string $encoding,
    ) {}

    public static function name(): string
    {
        return _m('CSV file');
    }

    public static function description(): string
    {
        return _m('Imports the rows of a CSV file you upload, or of its text pasted in; a file not in UTF-8 is read in the encoding set here.');
    }

    /** the grabber decides by the content: a web page is refused, anything else is read as rows */
    public static function accept(): string
    {
        return '.csv,.txt,text/csv,text/plain';
    }

    public static function getClassProperties(): array
    {
        return [
            'delimiter' => CsvSettings::delimiter(),
            'enclosure' => CsvSettings::enclosure(),
            'caption'   => CsvSettings::caption(),
            'encoding'  => CsvSettings::encoding(),
        ];
    }

    /** blank settings read as the defaults of their properties */
    public static function fromSettings(array $settings): static
    {
        CsvSettings::validate(self::getClassProperties(), $settings);
        $delimiter = $settings['delimiter'] ?? '';
        $enclosure = (($settings['enclosure'] ?? '') === '') ? (string) CsvSettings::enclosure()->getDefault()?->getValue() : $settings['enclosure'];
        // fgetcsv() would read every delimiter as the start of an enclosed value
        if ($delimiter === $enclosure) {
            throw new SourceRefused('SETTINGS', 'The delimiter of fields cannot be the enclosure');
        }
        $encoding = (($settings['encoding'] ?? '') === '') ? (string) CsvSettings::encoding()->getDefault()?->getValue() : $settings['encoding'];
        // the grabber reads '' as a comma and \t as a tab
        return new self($delimiter, $enclosure, ($settings['caption'] ?? '') !== '0', $encoding);
    }

    public function maxBytes(): int
    {
        return self::MAX_BYTES;
    }

    public function streams(): iterable
    {
        return [new Stream('csv', 'CSV', [])];
    }

    public function jobs(Stream $stream, Context $ctx, ?string $known): iterable
    {
        [$text, $converted] = CsvSettings::toUtf8($ctx->upload(), $this->encoding);
        // the grabber would take an empty text for "no text" and read its file, which is none
        if ($text === '') {
            throw new SourceRefused('SOURCE', 'The uploaded file is empty');
        }
        if ($converted) {
            $ctx->remark('ENCODING', "The file is not in UTF-8; it was read as {$this->encoding}");
        }
        yield new Job('csv', $this->grabber($text), []);
    }

    public function defaultMapping(): Mapping
    {
        return new Mapping([]);
    }

    /** it has a first row */
    public function check(Context $ctx): CheckResult
    {
        return $this->checkColumns($ctx, []);
    }

    /**
     * The first row names every column the mapping copies: a missing one would store '' into its field
     * in every item, and a missing key column would skip every row. A column named only inside an
     * expression is not looked for. Without a caption the columns are field1, field2, ... of the first row.
     */
    public function checkColumns(Context $ctx, array $columns): CheckResult
    {
        [$text] = CsvSettings::toUtf8($ctx->upload(), $this->encoding);
        $row    = ($text === '') ? [] : $this->grabber($text)->firstRow();
        if (!$row) {
            return new CheckResult(false, 'COLUMNS', 'The file has no first row with the names of the columns');
        }
        $header  = $this->caption ? $row : array_map(static fn(int $i): string => 'field' . ($i + 1), array_keys($row));
        $missing = array_diff($columns, $header);

        return $missing ? new CheckResult(false, 'COLUMNS', 'Columns missing in the first row: ' . implode(', ', $missing)) : new CheckResult(true, '', '');
    }

    private function grabber(string $text): CSV
    {
        return new CSV('', $text, $this->delimiter, $this->enclosure, $this->caption);
    }
}
