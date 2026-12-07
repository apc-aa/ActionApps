<?php

declare(strict_types=1);

namespace AA\Import\Source;

use AA\Import\CheckResult;
use AA\IO\Grabber\CSV;
use AA\IO\SourceRefused;
use AA_Property;
use AA_Validate;

/** Settings every CSV source offers, so a file reads the same wherever it comes from */
final class CsvSettings
{
    /** the encodings a file not in UTF-8 may be in - what Excel saves as "CSV" in the Czech and western Windows */
    public const ENCODINGS = ['windows-1250', 'iso-8859-2', 'windows-1252'];

    /**
     * \t as the grabber takes a tab, or one printable ASCII character - but the quote that encloses the
     * values and the backslash that escapes in them. A space alone is a blank setting: the comma.
     */
    public const DELIMITER = '/^(\\\\t|[!#-\[\]-~])(?![\s\S])/';

    /**
     * The delimiters of the CSV grabber are presets of a text field, so another character can be typed
     * - one byte, fgetcsv() takes no other, and not the quote that encloses the values. A blank one is
     * shown as the comma it is read as.
     */
    public static function delimiter(): AA_Property
    {
        $presets  = array_diff_key((array) CSV::getClassProperties()['delimiter']->getConstants(), ['' => true]);
        $property = new AA_Property('delimiter', _m('Delimiter of fields'), 'string', false, true, ['enum', $presets], false, _m('One character; write \t for a tab. The list offers the usual ones.'));
        // after the presets: as an enum they would refuse a typed character
        $property->setValidator(['regexp', ['pattern' => self::DELIMITER, 'maxlength' => 2]]);
        return $property->setDefault(',');
    }

    public static function enclosure(): AA_Property
    {
        $property = new AA_Property('enclosure', _m('Enclosure'), 'string', false, true, ['enum', ['"' => '" (' . _m('double quote') . ')', "'" => "' (" . _m('single quote') . ')']], false, _m('The character around a value that holds the delimiter or a line break'));
        return $property->setDefault('"');
    }

    /** an enum, not a bool: a bool setting has no default, and blank must read as the usual caption */
    public static function caption(): AA_Property
    {
        $property = new AA_Property('caption', _m('First row'), 'string', false, true, ['enum', ['1' => _m('names the columns'), '0' => _m('is data; the columns are field1, field2, ...')]], false);
        return $property->setDefault('1');
    }

    public static function encoding(): AA_Property
    {
        $property = new AA_Property('encoding', _m('Encoding'), 'string', false, true, ['enum', array_combine(self::ENCODINGS, self::ENCODINGS)], false, _m('A file in UTF-8 is read as UTF-8 whatever is set here; a file in another encoding is read in this one.'));
        return $property->setDefault('windows-1250');
    }

    /**
     * Every setting checked by the validator of its property - stored settings reach a run without
     * the form. A required setting left blank refuses them too: the page then shows a new import as
     * not set up.
     * @param array<string, AA_Property> $properties
     * @param array<string, string> $settings
     * @throws SourceRefused SETTINGS
     */
    public static function validate(array $properties, array $settings): void
    {
        foreach ($properties as $name => $property) {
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
    }

    /**
     * A check of the columns of the first row $header (CSV::columnNames()): it names every column the mapping
     * copies - a missing one would store '' into its field in every item, and a missing key column would skip
     * every row.
     * @param array<mixed> $header [] = the file has no first row
     * @param list<string> $columns
     */
    public static function columnsResult(array $header, array $columns): CheckResult
    {
        if (!$header) {
            return new CheckResult(false, 'COLUMNS', 'The file has no first row with the names of the columns');
        }
        $missing = array_diff($columns, $header);
        return $missing ? new CheckResult(false, 'COLUMNS', 'Columns missing in the first row: ' . implode(', ', $missing)) : new CheckResult(true, '', '');
    }

    /**
     * $data in UTF-8: valid UTF-8 as it is (a BOM is left to the grabber), anything else read as
     * $fallback. A byte $fallback has no character for becomes U+FFFD, so the text is always valid.
     * Not ConvertCharset: it takes about 13 s for 5 MB, and a step reads the file in the check and the job.
     * @return array{0: string, 1: bool} the text, and whether it was converted
     * @throws SourceRefused SETTINGS when iconv of this server does not know $fallback
     */
    public static function toUtf8(string $data, string $fallback): array
    {
        if (mb_check_encoding($data, 'UTF-8')) {
            return [$data, false];
        }
        static $maps = [];
        if (!isset($maps[$fallback])) {
            if (@iconv($fallback, 'UTF-8', 'A') !== 'A') {
                throw new SourceRefused('SETTINGS', "The encoding $fallback is not known on this server");
            }
            $map = [];
            for ($byte = 0x80; $byte <= 0xFF; $byte++) {
                $char              = @iconv($fallback, 'UTF-8', chr($byte));
                $map[chr($byte)] = (is_string($char) && ($char !== '')) ? $char : "\u{FFFD}";
            }
            $maps[$fallback] = $map;
        }
        return [strtr($data, $maps[$fallback]), true];
    }
}
