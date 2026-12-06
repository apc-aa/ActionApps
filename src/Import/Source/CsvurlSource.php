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
use AA\Import\Probe;
use AA\Import\Probeable;
use AA\Import\Stream;
use AA\IO\Grabber\CSV;
use AA\IO\SourceFailure;
use AA\IO\SourceRefused;
use AA_Property;
use AA_Validate;

/**
 * A CSV file at a public http(s) address, its first row naming the columns. Which column fills which
 * field is set on the page (MappingByHand): a dry run reads the columns, the mapping copies them.
 */
final class CsvurlSource extends AbstractSource implements ColumnsCheckable, MappingByHand, OneStream, Probeable
{
    /** the grabber parses the whole file into memory, several times its size */
    public const MAX_BYTES = 5 * 1024 * 1024;

    /**
     * Host without user:password@ - a key belongs in credentials(), not in a setting anyone managing the
     * import reads. It ends by (?![\s\S]), not $~D: $ lets a trailing \n pass, and the form hands the
     * pattern to the browser without its delimiters, where a modifier would break it.
     */
    private const URL = '~^https?://[^\/?#@\s]+([\/?#]\S*)?(?![\s\S])~';

    /**
     * \t as the grabber takes a tab, or one printable ASCII character - but the quote that encloses the
     * values and the backslash that escapes in them. A space alone is a blank setting: the comma.
     */
    private const DELIMITER = '/^(\\\\t|[!#-\[\]-~])(?![\s\S])/';

    private function __construct(private readonly string $url, private readonly string $delimiter) {}

    public static function name(): string
    {
        return _m('CSV file at a URL');
    }

    public static function description(): string
    {
        return _m('Imports the rows of a CSV file at a public http(s) address; its first row names the columns.');
    }

    public static function getClassProperties(): array
    {
        return [
            'url'        => new AA_Property('url', _m('URL of the file'), 'string', false, true, ['regexp', ['pattern' => self::URL]], true, _m('http or https only, on a public address, without a user name and password'), '', 'https://example.org/data.csv'),
            'delimiter'  => self::delimiterProperty(),
        ];
    }

    /**
     * The delimiters of the CSV grabber are presets of a text field, so another character can be typed
     * - one byte, fgetcsv() takes no other, and not the quote that encloses the values. A blank one is
     * shown as the comma it is read as.
     */
    private static function delimiterProperty(): AA_Property
    {
        $presets  = array_diff_key((array) CSV::getClassProperties()['delimiter']->getConstants(), ['' => true]);
        $property = new AA_Property('delimiter', _m('Delimiter of fields'), 'string', false, true, ['enum', $presets], false, _m('One character; write \t for a tab. The list offers the usual ones.'));
        // after the presets: as an enum they would refuse a typed character
        $property->setValidator(['regexp', ['pattern' => self::DELIMITER, 'maxlength' => 2]]);
        return $property->setDefault(',');
    }

    /** Validated here again - stored settings reach a run without the form. A required setting left
     *  blank refuses them too: the page then shows a new import as not set up. */
    public static function fromSettings(array $settings): static
    {
        foreach (self::getClassProperties() as $name => $property) {
            $value     = $settings[$name] ?? '';
            $validator = $property->getValidator();
            // a validator that fails without a word must not pass on the one before
            AA_Validate::lastErr(0, '');
            if ($validator->varempty($value)) {
                if ($property->isRequired() && ($property->getDefault() === null)) {
                    throw new SourceRefused('SETTINGS', "The setting $name is missing");
                }
            } elseif (!$validator->validate($value)) {
                $why = AA_Validate::lastErrMsg();
                throw new SourceRefused('SETTINGS', "The setting $name is not valid" . (($why === '') ? '' : ": $why"));
            }
        }
        // the grabber reads '' as a comma and \t as a tab
        return new self($settings['url'] ?? '', $settings['delimiter'] ?? '');
    }

    public function streams(): iterable
    {
        return [new Stream('csv', 'CSV', [])];
    }

    public function jobs(Stream $stream, Context $ctx, ?string $known): iterable
    {
        yield new Job('csv', (new CSV($this->url(), '', $this->delimiter))->setHttp($ctx->http()), [], $this->url);
    }

    public function maxBytes(): int
    {
        return self::MAX_BYTES;
    }

    public function defaultMapping(): Mapping
    {
        return new Mapping([]);
    }

    /** reachable, and it has a first row */
    public function check(Context $ctx): CheckResult
    {
        return $this->checkColumns($ctx, []);
    }

    /**
     * The first row names every column the mapping copies: a missing one would store '' into its field
     * in every item, and a missing key column would skip every row. A column named only inside an
     * expression is not looked for.
     */
    public function checkColumns(Context $ctx, array $columns): CheckResult
    {
        $body   = $this->download($ctx);
        $header = ($body === '') ? [] : (new CSV('', $body, $this->delimiter))->firstRow();
        if (!$header) {
            return new CheckResult(false, 'COLUMNS', 'The file has no first row with the names of the columns');
        }
        $missing = array_diff($columns, $header);

        return $missing ? new CheckResult(false, 'COLUMNS', 'Columns missing in the first row: ' . implode(', ', $missing)) : new CheckResult(true, '', '');
    }

    /** The version is a hash of the file: exact whatever the server says of it (ETag, Last-Modified), and the size is capped */
    public function probe(Stream $s, Context $ctx, ?string $known): Probe
    {
        $version = sha1($this->download($ctx));
        return new Probe(($version === $known) ? Probe::UNCHANGED : Probe::CHANGED, $version);
    }

    /** @throws SourceFailure by the status, as a grabber would */
    private function download(Context $ctx): string
    {
        $answer  = $ctx->http()->request('GET', $this->url());
        $failure = SourceFailure::forStatus($answer->status, 'HTTP ' . $answer->status . ' from the CSV file');
        if (!is_null($failure)) {
            throw $failure;
        }
        // also for probe(): the hash of a page must not become the version of the file
        CSV::refuseWebPage($answer->body);
        return $answer->body;
    }

    private function url(): string
    {
        return ($this->url !== '') ? $this->url : throw new SourceRefused('SETTINGS', 'No URL of the CSV file');
    }
}
