<?php

declare(strict_types=1);

namespace AA\Import\Source;

use AA\IO\Grabber\CSV;
use AA_Property;

/** Settings every CSV source offers, so a file reads the same wherever it comes from */
final class CsvSettings
{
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
}
