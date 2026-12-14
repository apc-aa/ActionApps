<?php

/**
 *
 * PHP version 7.2+
 *
 * LICENSE: This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program (LICENSE); if not, write to the Free Software
 * Foundation, Inc., 59 Temple Place, Suite 330, Boston, MA  02111-1307  USA
 *
 * @version   $Id$
 * @author    Honza Malik <honza.malik@ecn.cz>
 * @license   http://opensource.org/licenses/gpl-license.php GNU Public License
 * @copyright Copyright (C) 1999, 2000 Association for Progressive Communications
 * @link      https://www.apc.org/ APC
 */

use AA\IO\DB\DB_AA;
use AA\Security\ViewSlices;
use AA\Search\QueryExpression;
use AA\Util\Langs;
use AA\Util\Url;
use AA\View\ListCount;
use AA\View\ListTop;

require_once __DIR__ . "/zids.php";

//define('AA_REGEXP_MAIL', '[a-z0-9!#$%&1*+/=?^_`{|}~-]+(?:.[a-z0-9!#$%&1*+/=?^_`{|}~-]+)*@(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?.)+(?:[A-Z]{2}|com|org|net|edu|gov|mil|biz|info|mobi|name|aero|asia|jobs|museum)');
const AA_REGEXP_MAIL = '(?:[a-z0-9!#$%&\'*+/=?^_`{|}~-]+(?:\.[a-z0-9!#$%&\'*+/=?^_`{|}~-]+)*|"(?:[\x01-\x08\x0b\x0c\x0e-\x1f\x21\x23-\x5b\x5d-\x7f]|\\[\x01-\x09\x0b\x0c\x0e-\x7f])*")@(?:(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]*[a-z0-9])?|\[(?:(?:(2(5[0-5]|[0-4][0-9])|1[0-9][0-9]|[1-9]?[0-9]))\.){3}(?:(2(5[0-5]|[0-4][0-9])|1[0-9][0-9]|[1-9]?[0-9])|[a-z0-9-]*[a-z0-9]:(?:[\x01-\x08\x0b\x0c\x0e-\x1f\x21-\x5a\x53-\x7f]|\\[\x01-\x09\x0b\x0c\x0e-\x7f])+)\])';

class AA_Operators
{
    /// Static ///
    /** getEnum function
     *
     */
    public static function getEnum(): array
    {
        return [
            'enum',
            [
                'LIKE'      => _m('contains'),
                'CONTAIN'   => _m('contains'),      // CONTAIN and BEGIN are like LIKE and RLIKE, but:

                'BEGIN'     => _m('begins with'),   //    - do not stripslashes
                //    - *, ? and also _, %, ' and " treats as normal characters
                //    - do not allow OR, AND, NOT
                'RLIKE'     => _m('begins with'),
                'LLIKE'     => _m('LLIKE'),
                'XLIKE'     => _m('XLIKE'),
                'BETWEEN'   => _m('BETWEEN'),
                'BITSET'    => _m('bit is set'),    //  d-highlight.......-BITSET-128
                'ISNULL'    => _m('not set'),
                'NOTNULL'   => _m('is set'),
                'ISMAIL'    => _m('is e-mail'),
                'NOTMAIL'   => _m('not e-mail'),
                'REGEXP'    => _m('match (RegExp)'),
                'NOTREGEXP' => _m('not match (RegExp)'),
                '=='        => '==',                // exact match - no SQL parsing
                '='         => '=',
                '<'         => '<',
                '>'         => '>',
                '<>'        => '<>',
                '!='        => '<>',
                '<='        => '<=',
                '>='        => '>=',
                '&'         => '&',
                '|'         => '|',
                'd:<'       => 'd:<',
                'd:>'       => 'd:>',
                'd:<='      => 'd:<=',
                'd:>='      => 'd:>=',
                'd:='       => 'd:=',
                'd:!='      => 'd:!=',
                'd:<>'      => 'd:<>',
                'e:<'       => 'e:<',
                'e:>'       => 'e:>',
                'e:<='      => 'e:<=',
                'e:>='      => 'e:>=',
                'e:='       => 'e:=',
                'e:!='      => 'e:!=',
                'e:<>'      => 'e:<>',
                'm:<'       => 'm:<',
                'm:>'       => 'm:>',
                'm:<='      => 'm:<=',
                'm:>='      => 'm:>=',
                'm:='       => 'm:=',
                'm:!='      => 'm:!=',
                'm:<>'      => 'm:<>',
                '-:<'       => '-:<',
                '-:>'       => '-:>',
                '-:<='      => '-:<=',
                '-:>='      => '-:>=',
                '-:='       => '-:=',
                '-:!='      => '-:!=',
                '-:<>'      => '-:<>',
            ],
        ];
    }

    /** The operators a select does not offer: the second names ("!=" is "<>", "-:" is "m:"), the comparison
     *  of a date with "now" to the second, which matches nothing in practice, and "|", true for every value. */
    public const NOT_OFFERED = ['!=', 'd:!=', 'e:!=', 'm:!=', '-:<', '-:>', '-:<=', '-:>=', '-:=', '-:!=', '-:<>', 'm:=', 'm:<>', '|'];

    /** "&" under a name a URL can carry - there "&" divides the parameters: cmd[]=d-highlight.......-BITANY-9 */
    public const ANY_BIT = 'BITANY';

    /**
     * The operators for the select of a condition kept in settings (view form), in option groups.
     * The date operators are named in words: getFrmSelectEasy() strips tags from a label, so "<=" or "<>" would
     * go with the text after it, and a sign like "≤" is not in the charsets of the older language files.
     * @return array<string, string> operator => label; a key starting with AA_OPTGROUP is the caption of a group
     */
    public static function forSelect(): array
    {
        $name   = self::getEnum()[1];
        $named  = static fn(string $operator, ?string $label = null): string => ($label ?? $name[$operator]) . " ($operator)";
        $select = [
            '<'       => '<',
            '<='      => '<=',
            '='       => '=',
            '=='      => $named('==', _m('exact match')),
            '<>'      => '<>',
            '>'       => '>',
            '>='      => '>=',
            'ISNULL'  => $named('ISNULL'),
            'NOTNULL' => $named('NOTNULL'),
            'AA_OPTGROUP text' => _m('Text'),
            'LIKE'      => $named('LIKE'),
            'RLIKE'     => $named('RLIKE'),
            'LLIKE'     => $named('LLIKE', _m('ends with')),
            'XLIKE'     => 'XLIKE',
            'CONTAIN'   => $named('CONTAIN', _m('contains, as written')),
            'BEGIN'     => $named('BEGIN', _m('begins with, as written')),
            'REGEXP'    => $named('REGEXP'),
            'NOTREGEXP' => $named('NOTREGEXP'),
            'ISMAIL'    => $named('ISMAIL'),
            'NOTMAIL'   => $named('NOTMAIL'),
            'AA_OPTGROUP number' => _m('Number'),
            'BETWEEN' => $named('BETWEEN', _m('between two numbers: 1,5')),
            'BITSET'  => $named('BITSET', _m('all the bits are set')),
            '&'       => $named('&', _m('any of the bits is set')),
            'AA_OPTGROUP date' => _m('Date'),
        ];
        $dates = [
            'd' => _m('date as 12/31/2001 or -1 week'),
            'e' => _m('date as 24. 12. 2001'),
            'm' => _m('now - x [in seconds]'),
        ];
        foreach ($dates as $function => $label) {
            foreach (['<' => _m('before'), '<=' => _m('not after'), '=' => _m('is'), '<>' => _m('is not'), '>' => _m('after'), '>=' => _m('not before')] as $operator => $word) {
                $select["$function:$operator"] = "$word - $label";
            }
        }
        return array_diff_key($select, array_flip(self::NOT_OFFERED));
    }

    /** Returns standard operator for database OR AA_Condition conditions
     *
     * @param  string|null  $operator
     *
     * @return string
     */
    public static function normalize(?string $operator): string
    {
        return str_replace(['eq', 'ne', '&lt;', 'lt', 'le', '&gt;', 'gt', 'ge', '&amp;', self::ANY_BIT], ['==', '<>', '<', '<', '<=', '>', '>', '>=', '&', '&'], $operator ?? '');
    }

    /** getJsDefinition function
     *
     */
    public static function getJsDefinition(): string
    {
        return '
            var operator_names  = new Array();
            var operator_values = new Array();
            // text
            operator_names[0]  = new Array(" ' . _m('contains') . ' "," ' . _m('begins with') . ' ", " ' . _m('is') . ' ", " ' . _m('is not') . ' ", " ' . _m('not set') . ' ", " ' . _m('is set') . ' ", " ' . _m('match (RegExp)') . ' ", " ' . _m('not match (RegExp)') . ' ", " ' . _m('is e-mail') . ' ", " ' . _m('not e-mail') . ' ");
            operator_values[0] = new Array(       "LIKE"         ,       "RLIKE"           ,        "=",                "<>",               "ISNULL",              "NOTNULL",              "REGEXP",                    "NOTREGEXP",                       "ISMAIL",               "NOTMAIL");
            // numeric
            operator_names[1]  = new Array(" = "," < "," > ", " <> ", " ' . _m('not set') . ' ", " ' . _m('is set') . ' ");
            operator_values[1] = new Array( "=" , "<" , ">" ,  "<>",          "ISNULL",             "NOTNULL");
            // date
            operator_names[2]  = new Array(" < (m/d/y)"," > (m/d/y)", " ' . _m('not set') . ' ", " ' . _m('is set') . ' ", " = (timestamp) "," < (timestamp) "," > (timestamp) ", " <> (timestamp) ");
            operator_values[2] = new Array("d:<","d:>",         "ISNULL",             "NOTNULL"    ,  "=" ,              "<" ,            ">" ,         "<>" );
            // constants
            operator_names[3]  = new Array(" ' . _m('contains') . ' "," ' . _m('begins with') . ' ", " ' . _m('is') . ' "," ' . _m('is not') . ' ",  " ' . _m('not set') . ' ", " ' . _m('is set') . ' ", " ' . _m('match (RegExp)') . ' ", " ' . _m('not match (RegExp)') . ' ", " ' . _m("select ...") . ' ");
            operator_values[3] = new Array(       "LIKE"         ,       "RLIKE"           ,        "="      ,         "<>",                 "ISNULL"     ,        "NOTNULL",                "REGEXP",                    "NOTREGEXP",                    "select");
            // numconstants
            operator_names[4]  = new Array(" = "," < "," > ", " <> ", " ' . _m('not set') . ' ", " ' . _m('is set') . ' ", " ' . _m("select ...") . ' ");
            operator_values[4] = new Array( "=" , "<" , ">" ,  "<>",          "ISNULL",             "NOTNULL",            "select");
            ';
    }
}

class AA_Condition extends AA_Object
{
    protected array $fields;    // (array)  // private is not accepted - statestore can't access it
    protected string $operator;
    protected string $value;

    // don't check whether these fields exist (in the conds[] array used by searchform):
    public const CONDS_NOT_FIELD_NAMES = [
        'operator'           => true,
        'value'              => true,
        'discussion'         => true,
        'valuejoin'          => true,
        'all_fields'         => true,
        'all_fields_numeric' => true,
    ];

    /// Static ///

    /** getClassProperties function of AA_Serializable
     *  Used parameter format (in fields.input_show_func table)
     * @return array
     */
    public static function getClassProperties(): array
    {
        return [                              //  id            name         type      multi  persistent validator, required, help,                                         morehelp, example
            /** Array of compared fields */
            'fields'   => new AA_Property('fields', _m("Fields"), 'text', true, true, 'field'),
            /** Condition operator like 'CONTAIN', 'BEGIN', '=', '<>', '<', '>' ... */
            'operator' => new AA_Property('operator', _m("Operator"), 'text', false, true, AA_Operators::getEnum()),
            /** Compared value */
            'value'    => new AA_Property('value', _m("Value"), 'text', false, true, 'text'),
        ];
    }

    /** AA_Condition function
     *   The parameters are optional, because we are storing AA_Condition
     *  to the session (with AA_Search_Row) and phplib session management uses
     *  constructors with none parameters
     * @param $fields
     * @param $operator
     * @param $value
     */
    public function __construct($fields = null, $operator = null, $value = null)
    {
        $this->fields   = (array) $fields;
        $this->operator = AA_Operators::normalize($operator);
        $this->value    = (string) $value;
    }

    /** getFields function
     *  Access function to condition field
     */
    public function getFields(): array
    {
        return $this->fields;
    }

    /** getOperator function
     * Access function to condition operator
     */
    public function getOperator(): string
    {
        return $this->operator;
    }

    /** getValue function
     *  Access function to condition value
     */
    public function getValue(): string
    {
        return $this->value;
    }

    /** getArray function
     * @return array - clasic $conds array - array('operator'  => ..,
     *                                      'value'     => ..,
     *                                      <field_1>   => 1
     *                                      [,<field_n> => 1])
     *  Mainly for backward compatibility with old - array approach
     */
    public function getArray(): array
    {
        $ret = ['value' => $this->value, 'operator' => $this->operator];
        foreach ($this->fields as $cond_field) {
            $ret[$cond_field] = 1;
        }
        return $ret;
    }

    /** getAsString function
     * @param $condition_number
     * @return string conditions in short form  headline........-RLIKE-Action...
     */
    public function getAsString($condition_number = 0): string
    {
        return implode(',', $this->fields) . '-' . $this->operator . '-' . self::escapeValue((string) $this->value); // StrExp('conds', [$this->value, '1']);  - does not work for B OR C, ...
    }

    /** The value as it goes into a d- condition string, read back by AA_Set::addFromCommand()
     *  Dashes are doubled; a leading dash gets a space before it, since "-==---x" would split into the operator "==-"
     *  (the reader removes the space).
     */
    public static function escapeValue(string $value): string
    {
        $val = str_replace('-', '--', $value);
        return str_starts_with($val, '-') ? " $val" : $val;
    }

    /** getAsLongString function
     * @param $condition_number
     * @return string conditions in long form  conds[0][operator]=BEGIN&conds[0][headline........]=1&conds[0][value]=Action...
     */
    public function getAsLongString($condition_number = 0): string
    {
        $ret = [];
        foreach ($this->fields as $cond_field) {
            $ret[] = "conds[$condition_number][$cond_field]=1";
        }
        $ret[] = "conds[$condition_number][operator]=" . $this->operator;
        $ret[] = "conds[$condition_number][value]=" . $this->value;
        return implode('&', $ret);
    }


    /** create whole phrase from the text
     *  Puts the expression in the quotes, so it becomes phrase
     *  Example:   I say: "Hola..."    ->    "I say: \"Hola\"..."
     */
    public static function makePhrase($text): string
    {
        return '"' . str_replace('"', '\"', $text) . '"';
    }

    /** matches function
     * @param $itemcontent
     * @return bool
     */
    public function matches($itemcontent): bool
    {
        return $this->matchesValues(static fn(string $field): array => array_column($itemcontent->getValues($field), 'value'));
    }

    /**
     * Postfilter deciding as the SQL of the condition (AA_Dbcondition) decides in the database: the condition
     * holds for one of its fields, a field when one of its values matches; "<>" when none equals, and also
     * an item without the value, as ISNULL does (both join LEFT). Strings compare as the _ci collations of
     * the database: case and trailing spaces do not count. Accents do count - the collations of the AA databases
     * differ in them. A number field stores no '', its empty value is 0.
     * Checked for =, ==, <>, BEGIN, CONTAIN, LIKE, RLIKE, LLIKE, XLIKE, ISNULL and NOTNULL; other operators compare
     * each value alone. matches() knows no field types - a number field compares as text there.
     * @param callable(string): array $valuesOf field id => its values
     * @param list<string> $numeric ids of the fields stored as numbers
     */
    public function matchesValues(callable $valuesOf, array $numeric = []): bool
    {
        $expression = $this->expression();
        foreach ($this->fields as $field) {
            $is_num = in_array($field, $numeric, true);
            $values = array_map(static fn($v): string => (($v = (string) $v) === '' && $is_num) ? '0' : $v, $valuesOf($field));
            if ($this->fieldMatches($values, $is_num, $expression)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The value of an operator SQL reads as an expression, as AA_Dbcondition passes it to the parser; null for other
     * operators. false = a syntax error, which makes SQL take every item.
     */
    private function expression(): QueryExpression|false|null
    {
        $value = match ($this->operator) {
            '=', 'XLIKE'              => ($this->operator === 'XLIKE') ? $this->value : stripslashes($this->value),
            'LIKE', 'RLIKE', 'LLIKE'  => str_replace(['*', '?'], ['%', '_'], trim(stripslashes($this->value))),
            default                   => null,
        };
        return ($value === null) ? null : (QueryExpression::tryParse($value) ?? false);
    }

    /** @param list<string> $values */
    private function fieldMatches(array $values, bool $numeric, QueryExpression|false|null $expression): bool
    {
        if ($expression !== null) {
            if ($expression === false) {
                return true;
            }
            $operator = $this->operator;
            foreach ($values as $v) {
                if ($expression->matches(static fn(string $word): bool => ($operator === '=') ? self::sameValue($v, $word, $numeric) : QueryExpression::likeMatches($v, $word, $operator))) {
                    return true;
                }
            }
            return false;
        }
        switch ($this->operator) {
            case 'ISNULL':
                return !$values || array_filter($values, static fn(string $v): bool => self::isEmptyValue($v, $numeric)) !== [];
            case 'NOTNULL':
                return (bool) array_filter($values, static fn(string $v): bool => !self::isEmptyValue($v, $numeric));
            case '!=':
            case '<>':
                $value = $this->comparedValues()[0];
                return !array_filter($values, static fn(string $v): bool => self::sameValue($v, $value, $numeric));
        }
        foreach ($values as $v) {
            if ($this->compare($v, $numeric)) {
                return true;
            }
        }
        return false;
    }

    /** one value against an operator that compares each value alone (the others: fieldMatches()) */
    private function compare(string $field_value, bool $numeric): bool
    {
        switch ($this->operator) {
            case 'CONTAIN':
                return str_contains(mb_strtolower($field_value), mb_strtolower($this->value));
            case 'BEGIN':
                return str_starts_with(mb_strtolower($field_value), mb_strtolower($this->value));
            case 'REGEXP':
                return preg_match('/' . str_replace('/', '\/', $this->value) . '/', $field_value);
            case 'NOTREGEXP':
                return !preg_match('/' . str_replace('/', '\/', $this->value) . '/', $field_value);
            case 'ISMAIL':
                return preg_match('/' . str_replace('/', '\/', AA_REGEXP_MAIL) . '/', $field_value);
            case 'NOTMAIL':
                return !preg_match('/' . str_replace('/', '\/', AA_REGEXP_MAIL) . '/', $field_value);
            case 'BETWEEN':
                $arr = explode(",", $this->value);
                return ((int) $field_value >= (int) $arr[0] && (int) $field_value <= (int) $arr[1]);
            case '==':                                           // exact match - no SQL parsing
                return self::sameValue($field_value, $this->value, $numeric);
            case '<=':
                return $field_value <= $this->value;
            case '<':
                return $field_value < $this->value;
            case '>=':
                return $field_value >= $this->value;
            case '>':
                return $field_value > $this->value;
            case 'BITSET':
                return ((int) $field_value & (int) $this->value) === (int) $this->value;
            case '&':
                return (bool) ((int) $field_value & (int) $this->value);
            case '|':
                return (bool) ((int) $field_value | (int) $this->value);
                //          case '<=>':  //MySQL know this operator, but we do not use it in AA
        }
        return false;
    }

    /**
     * The values the condition compares with, as its SQL reads them: the alternatives of "=", the value of "<>"
     * without its quotes, the value of BEGIN, CONTAIN and "=="; null when "=" is more than alternatives joined by OR.
     * @return ?list<string>
     */
    public function comparedValues(): ?array
    {
        switch ($this->operator) {
            case '=':
                return QueryExpression::tryParse(stripslashes($this->value))?->alternatives();
            case '!=':
            case '<>':
                $value = stripslashes($this->value);
                return [(str_starts_with($value, '"') || str_starts_with($value, "'")) ? substr($value, 1, -1) : $value];
        }
        return [$this->value];
    }

    /** as the _ci collations compare: case and trailing spaces do not count; a number field compares numbers */
    private static function sameValue(string $a, string $b, bool $numeric): bool
    {
        return $numeric ? ((float) $a == (float) $b) : (mb_strtolower(rtrim($a, ' ')) === mb_strtolower(rtrim($b, ' ')));
    }

    private static function isEmptyValue(string $value, bool $numeric): bool
    {
        return $numeric ? ((float) $value == 0) : (rtrim($value, ' ') === '');
    }
}


/** Stores one sorting order
 *  The order is stored in the array like array('category........' => d)
 *  It is also possible to specify "group limit" (maximum number of items
 *  of each group. In such case the array looks like:
 *     array( 'limit' => 4, 'category........' => d )
 */
class AA_Sortorder extends AA_Object
{
    protected string $field = '';
    protected bool   $desc  = false;    // 0|1  - direction ASCENDING, DESC
    protected $limit;   // number or '' - no limit

    /// Static ///

    /** getClassProperties function of AA_Serializable
     *  Used parameter format (in fields.input_show_func table)
     * @return array
     */
    public static function getClassProperties(): array
    {
        return [                   //  id            name         type      multi  persistent validator, required, help,                                         morehelp, example
            'field' => new AA_Property('field', _m("Field"), 'text', false, true, 'field'),
            'desc'  => new AA_Property('desc', _m("Descending"), 'text', false, true, 'bool'),
            'limit' => new AA_Property('limit', _m("Limit"), 'text', false, true, 'int'),
        ];
    }

    /** AA_Sortorder function  */
    public function __construct($sort = [])
    {
        $this->clear();
        foreach ($sort as $key => $val) {
            if ($key === 'limit') {
                $this->limit = $val;
            } else {
                $this->field = (string) $key;
                $this->desc  = ($val === 'd');
            }
        }
    }

    /** clear function */
    public function clear(): void
    {
        $this->field = '';
        $this->desc  = false;
        $this->limit = '';   // '' is not 0
    }

    /** getArray function
     * @return array - classic $sort array - array('field'  => a|d [,limit => <group_no>])
     *
     *  Mainly for backward compatibility with old - array approach
     */
    public function getArray(): array
    {
        if (!$this->field) {
            return [];
        }
        $ret = [$this->field => ($this->desc ? 'd' : 'a')];
        if (ctype_digit((string) $this->limit)) {
            $ret['limit'] = (int) $this->limit;
        }
        return $ret;
    }

    public function getField(): string
    {
        return $this->field;
    }

    public function getDesc(): string
    {
        return $this->desc ? '-' : '';
    }

    public function getLimit()
    {
        return $this->limit;
    }

    public function getAsString(): string
    {
        return ($f = $this->getField()) ? $this->getLimit() . $f . $this->getDesc() : '';
    }
}

class AA_Set extends AA_Object
{
    /** @var string[] slice_ids (unpacked_ids) */
    protected $slices;

    /** @var AA_Condition[] */
    protected $conds;

    /** @var AA_Sortorder[] objects */
    protected $sort;

    /** @var AA_Sortorder[] objects */
    protected $postsort;

    /** bitfield representing the bins - like Holding Bin, Approved, Trash, ...
     *  AA_BIN_ACTIVE | AA_BIN_EXPIRED | AA_BIN_PENDING | AA_BIN_HOLDING | AA_BIN_TRASH
     */
    protected $bins;


    /** AA_Set function
     * @param $slices array or one slice id, where to search
     * @param $conds  array or conds url string
     * @param $sort   array|string or sort  url string in various formats:
     *                1)   sort = headline........-
     *                1b)  sort = category.......1+publish_date....-headline........
     *                2)   sort[0] = headline........-
     *                3)   sort[0][headline........]=d
     *                4)   sort[0][headline........]=d&sort[1][publish_date....]=a
     *                or with group limits (limited number of items displayed in each group)
     *                1)   sort = 5headline........-
     *                2)   sort[0] = 5headline........-
     *                3)   sort[0][headline........]=d&sort[0][limit]=5
     */
    public function __construct($slices = null, $conds = null, $sort = null, $bins = AA_BIN_ACTIVE)
    {
        $this->clear();
        if (!is_null($conds)) {
            if (is_object($conds)) {
                $this->addCondition($conds);
            } elseif (is_array($conds)) {
                $this->addCondsFromArray($conds, 'LIKE');
            } else {
                $this->addCondsFromString($conds);
            }
        }
        if (!is_null($sort)) {
            if (is_object($sort)) {
                $this->addSortorder($sort);
            } elseif (is_array($sort)) {
                $this->addSortFromArray($sort);
            } else {
                $this->addSortFromString($sort);
            }
        }
        $this->setModules($slices);
        $this->bins = (int) ($bins ?? AA_BIN_ACTIVE); // default is AA_BIN_ACTIVE
    }

    /** @inheritDoc */
    protected static function getAdminUrlTemplate(): string
    {
        return get_admin_url('se_sets.php', ['module_id=_#AA_OWNER']);
    }

    /** New main function to get item ids from database based on conditions...
     *  Should replace QueryZids() in future
     *
     * @param  zids|null  $restrict_zids
     * @param  int        $limit
     *
     * @return zids
     */
    public function query(?zids $restrict_zids = null, int $limit = 0): zids
    {
        if (!$this->postsort) {
            return QueryZids($this->getModules(), $this->getConds(), $this->getSort(), $this->getBins(), 0, $restrict_zids, 'LIKE', $limit);
        }
        // no limit...
        $unsorted_zids = QueryZids($this->getModules(), $this->getConds(), $this->getSort(), $this->getBins(), 0, $restrict_zids, 'LIKE');
        $sorted_ids =  explode_ids(StrExp('order', [implode('-', $unsorted_zids->longids()), $this->postsort[0]['alias'], $this->postsort[0]['order'] ]));
        if (!$limit) {
            return new zids($sorted_ids, 'l');
        }
        return new zids(array_slice($sorted_ids, 0, $limit), 'l');
    }

    /** removes the alias (_#...) sort orders - they expand the alias for each item */
    public function dropPostsort(): static
    {
        $this->postsort = [];
        return $this;
    }

    /** clear function
     *
     */
    public function clear(): static
    {
        $this->conds    = [];
        $this->sort     = [];
        $this->postsort = [];
        $this->slices   = [];
        $this->bins     = AA_BIN_ACTIVE;
        return $this;
    }

    /** set the bins - like Holding Bin, Approved, Trash, ...
     * @param $bins int bitfield
     *              AA_BIN_ACTIVE | AA_BIN_EXPIRED | AA_BIN_PENDING | AA_BIN_HOLDING | AA_BIN_TRASH
     */
    public function setBins($bins): static
    {
        $this->bins = $bins;
        return $this;
    }

    /** set the slices/modules
     * @param $slices array of slice ids
     */
    public function setModules($slices): static
    {
        if (is_array($slices)) {
            $this->slices = $slices;
        } elseif (is_string($slices)) {
            $this->slices = explode_ids($slices);
        } else {
            $this->slices = [];
        }
        return $this;
    }

    /** addCondition function
     * @param AA_Condition $condition
     */
    public function addCondition($condition): static
    {
        if ($condition) {
            $this->conds[] = $condition;
        }
        return $this;
    }

    /** addSortorder function
     * @param $sortorder
     */
    public function addSortorder($sortorder): static
    {
        if ($sortorder) {
            $this->sort[] = $sortorder;
        }
        return $this;
    }

    /** addCondsFromString function
     *  Creates conditions from d-<fields>-<operator>-<value>-<fields>-<op....
     *  string ie:   d-headline........,category.......1-BEGIN-Bio
     * @param $string
     * @param $defaultCondsOperator
     */
    public function addCondsFromString($string, $defaultCondsOperator = 'RLIKE'): void
    {
        if (str_starts_with(inner_trim($string), 'd-')) {
            $this->_parseViewConds($string);
        }
        $this->_parseCondsString($string, $defaultCondsOperator);
    }

    /** _parseCondsString function
     *  Returns $conds[] array, which is created from conds[] 'url' string
     *  like conds[0][category........]=first&conds[1][switch.........1]=1
     * @param $conds_string
     * @param $defaultCondsOperator
     */
    public function _parseCondsString($conds_string, $defaultCondsOperator): void
    {
        if (empty($conds_string)) {
            return;
        }
        $aa_query_arr = Url::parseQuery((string) $conds_string);
        // we also need PHP to think a['key'] is the same as a[key], that's why we
        // call NormalizeArrayIndex()
        $aa_query_arr = NormalizeArrayIndex($aa_query_arr);
        $this->addCondsFromArray($aa_query_arr['conds'] ?? null, $defaultCondsOperator);
    }

    /** addCondsFromArray function
     * @param $conds
     * @param $defaultCondsOperator
     */
    public function addCondsFromArray($conds, $defaultCondsOperator = 'RLIKE'): void
    {
        if (!is_array($conds)) {
            return;
        }

        // joined two older functions:
        //    ParseMultiSelectConds($conds);
        //    ParseEasyConds($conds, $defaultCondsOperator);

        // First take care about 'valuejoin'

        // Parses the conds from a multiple select box: e.g.
        //  conds[1][value][0] = 'apple'
        //  conds[1][value][1] = 'cherry'
        //  conds[1][valuejoin] = 'AND'
        //      => creates two conds: conds[7] and conds[8] for example,
        //         fill conds[7][value] = 'apple', conds[8][value] = 'cherry'
        //
        //  with conds[1][valuejoin] = 'OR'
        //      => only changes conds[1][value] to '"apple" OR "cherry"'
        //  (c) Jakub, May 2002
        foreach ($conds as $icond => $cond) {
            if (is_array($cond['value'])) {
                // make phrases from all the all the values
                $cond['value'] = array_map(['AA_Condition', 'makePhrase'], $cond['value']);
                if ($cond['valuejoin'] === 'AND') {
                    foreach ($cond['value'] as $val) {
                        $newcond = $cond;
                        unset($newcond['valuejoin']);
                        $conds[] = $newcond;
                    }
                    unset($conds[$icond]);
                } else {    // default is using valuejoin as OR
                    // the phrases are already in quotes
                    unset($conds[$icond]['valuejoin']);
                    $conds[$icond]['value'] = implode(' OR ', $cond['value']);
                }
            }
        }

        // the 'valuejoin is now removed - transformed into miltiple conditions

        // Now we convert the easy conds to extended syntax

        /**
         * Transforms simplified version of conditions to the extended syntax
         * for example conds[0][headline........]='Hi' transforms into
         * conds[0][headline........]=1,conds[0]['value']='Hi',conds[0][operator]=LIKE
         *
         * It also replaces all united field conds
         *    like conds[0][headline........,abstract........]='Hi'
         * with its equivalents:
         *     conds[0][headline........]=1,conds[0][abstract........]=1,
         *     conds[0]['value']='Hi',conds[0][operator]=LIKE
         * (number of united field conds is unlimited and you can use it in simplified
         *  condition syntax as well as in extended condition syntax)
         *
         * @param array $conds                input/output - transformed conditions
         * @param array $defaultCondsOperator - could be scalar (default), but also
         *                                    array: field_id => array('operator'=>'LIKE')
         */
        // Check the syntax and remove conds with wrong syntax (like conds[xx]=yy)
        // and replace easy conds with extended syntax conds
        foreach ($conds as $k => $cond) {
            if (!is_array($cond)) {
                unset($conds[$k]);
                continue;             // bad condition - ignore
            }
            if (!isset($cond['value']) && (count($cond) === 1)) {
                $conds[$k]['value'] = reset($cond);
            }
            if (!isset($cond['operator'])) {
                if (is_array($defaultCondsOperator) || $defaultCondsOperator instanceof ArrayAccess) {
                    if (is_array($defaultCondsOperator[key($cond)])) {
                        $conds[$k]['operator'] = get_if($defaultCondsOperator[key($cond)]['operator'], 'LIKE');
                    } else {
                        $conds[$k]['operator'] = 'LIKE';
                    }
                } else {
                    $conds[$k]['operator'] = $defaultCondsOperator;
                }
            }
            if (!($cond['operator'] === 'ISNULL') and !($cond['operator'] === 'NOTNULL') and !($cond['operator'] === 'ISMAIL') and !($cond['operator'] === 'NOTMAIL')) {
                // The value could be empty for ISNULL, NOTNULL, ISMAIL or NOTMAIL operators
                if (!isset($conds[$k]['value']) or ($conds[$k]['value'] == "")) {
                    // For other operators we should remove all conditions without value
                    unset($conds[$k]);
                }
            }
        }

        // and now replace all united conds (like conds[0][headline........,abstract........]=1)
        // with its equivalents
        foreach ($conds as $k => $cond) {
            foreach ($cond as $field => $val) {
                if (str_contains($field, ',')) {
                    unset($conds[$k][$field]);
                    foreach (explode(',', $field) as $separate_field) {
                        $conds[$k][$separate_field] = $val;
                    }
                }
            }
        }

        // Finally create the conds array
        foreach ($conds as $k => $cond) {
            $operator = $cond['operator'];
            $value    = $cond['value'];
            unset($cond['operator']);
            unset($cond['value']);
            $field_arr     = array_keys($cond);
            $this->conds[] = new AA_Condition($field_arr, $operator, $value);
        }
    }

    /** addSortFromString function accept various type of sort string:
     *           1)   headline........-
     *           2)   category.......1,publish_date....-,headline........
     *           3)   category.......1+publish_date....-headline........    (this one is useful for view's set[]=sort-category.......1+publish_date....-)
     *           4)   sort[0]=headline........-
     *           5)   sort[0][headline........]=d
     *           6)   sort[0][headline........]=d&sort[1][publish_date....]=a
     *        or with group limits (limited number of items displayed in each group)
     *           1)   5headline........-
     *           2)   sort[0]=5headline........-
     *           3)   sort[0][headline........]=d&sort[0][limit]=5
     *
     *  The "group limit" means that we want maximum 4 items of each category.
     *
     * @param $sort
     */
    public function addSortFromString($sort): void
    {
        if (str_starts_with(ltrim($sort), 'sort[')) {
            $ret = Url::parseQuery($sort);
            $this->addSortFromArray($ret['sort']);
        } else {
            $this->addSortFromBasicString($sort);
        }
    }

    /** addSortFromBasicString function
     *  Transforms 'publish_date....-' like sort definition (used in profiles, ...)
     *  to $arr['publish_date....'] = 'd' as used in sort[] array
     *  It is also possible to specify "group limit" by the number at the begin
     *  of the string (like 4category........-), which means that we want maximum
     *  4 items of each category. In such case we returned something like:
     *  array( 'limit' => 4, 'category........' => d )
     * @param $sort_string
     */
    public function addSortFromBasicString($sort_string): void
    {
        if ($sort_string) {
            $sorts = array_filter(explode(',', str_replace(['-', '+', ' '], ['-,', '+,', '+,',], $sort_string))); // ' ' comes from url category.......1+publish_date.... where + is translated to ' '
            foreach ($sorts as $sort) {
                $retone = [];
                // is defined group limit?
                if (($limit_len = strspn($sort, '0123456789')) > 0) {
                    $retone['limit'] = (int) substr($sort, 0, $limit_len);
                    $sort            = substr($sort, $limit_len);        // rest of the string
                }
                switch (substr($sort, -1)) {    // last character
                    case '-':
                        $retone[substr($sort, 0, -1)] = 'd';
                        break;
                    case '+':
                        $retone[substr($sort, 0, -1)] = 'a';
                        break;
                    default:
                        $retone[$sort] = 'a';
                }

                if (str_starts_with($sort, '_#')) { // found on position 0 - we want to sort by alias here
                    // post sort - alias based sort
                    $this->postsort[] = ['alias' => $sort, 'order' => (current($retone) === 'd' ? 'rlocale' : 'locale')];
                } else {
                    $this->sort[] = new AA_Sortorder($retone);
                }
            }
        }
    }

    /** addSortFromArray function
     *  $sort - sort definition in various formats:
     *     1)   sort = headline........-
     *     2)   sort[0] = headline........-
     *     3)   sort[0][headline........]=d
     *  or with group limits (limited number of items displayed in each group)
     *     1)   sort = 5headline........-
     *     2)   sort[0] = 5headline........-
     *     3)   sort[0][headline........]=d&sort[0][limit]=5
     */
    public function addSortFromArray($sort): void
    {
        if ($sort && is_array($sort)) {
            ksort($sort, SORT_NUMERIC); // it is not sorted and the order is important
            foreach ($sort as $k => $srt) {
                if ($srt) {
                    if (is_array($srt)) {
                        $tmp = [];
                        if (key($srt) === 'limit') {
                            next($srt);
                        }
                        $tmp[key($srt)] = (strtolower(current($srt)) === "d" ? 'd' : 'a');
                        if (!empty($srt['limit'])) {
                            $tmp['limit'] = $srt['limit'];
                        }
                        $this->sort[] = new AA_Sortorder($tmp);
                    } else {
                        $this->addSortFromBasicString($srt);
                    }
                }
            }
        }
    }

    /** _parseViewConds function
     *  Creates conditions from d-<fields>-<operator>-<value>-<fields>-<op....
     * @param string $string - like:   d-headline........,category.......1-BEGIN-Bio
     * @return bool
     */
    public function _parseViewConds($string): bool
    {
        $commands = new AA_View_Commands($string);
        $command  = $commands->get('d');
        if (!$command) {
            return false;
        }
        return $this->addFromCommand($command);
    }

    /** addFromCommand function
     * @param $command
     * @return bool
     */
    public function addFromCommand($command): bool
    {
        if ($command->getCommand() !== 'd') {
            return false;
        }
        $i              = 0;
        $command_params = $command->getParameterArray();
        while ($command_params[$i] ?? false) {
            $fld = inner_trim($command_params[$i]);
            $op  = trim($command_params[$i + 1] ?? '');
            $val = $command_params[$i + 2] ?? '';

            if (self::check($fld, $val)) {
                $field_arr = explode(',', $fld);

                // d- conds in {item:....:d-..} could be url encoded (as produced by {conds:...})
                // so if the first and last characetr is encoded quotes, let's decode it
                if (str_starts_with($val, '%22') && str_ends_with($val, '%22')) {
                    $val = rawurldecode($val);
                }
                // the space getAsString() puts before a value starting with "-" (no "---" in the string)
                if (str_starts_with($val, ' -')) {
                    $val = substr($val, 1);
                }

                // well stripsplashes is bad - we never want the slashed text
                // here, but we do not know, if the command is not from url
                // so we will rather stripslash the string in most cases
                // However - a) if the string starts with ", then it is never
                // slashed, for sure
                // However - b) if the string do not match addsleshed string
                //   - like x\y, "hi", ... then it is never slashed, for sure
                // @todo remove stripslashes for AA3.0 - Honza
                // if ( substr($val,0,1) !='"' ) {   // this one is already in following condition
                if (addslashes(stripslashes($val)) == $val) {
                    $val = stripslashes($val);
                }
                $this->conds[] = new AA_Condition($field_arr, $op, $val);
            }
            $i += 3;
        }
        return true;
    }

    /** @return AA_Condition[] */
    public function getConditions(): array
    {
        return $this->conds;
    }

    /** The conditions query() leaves out, fully or in part, so it finds more items than asked: a field the
     *  first slice lacks, an empty value, a value or operator the search cannot parse... Asks for no item.
     *  @return list<string> the conditions as getAsString() writes them */
    public function droppedConditions(): array
    {
        $own   = array_values($this->conds);   // getConds() numbers them from 0
        $conds = $this->getConds();
        ParseEasyConds($conds);   // leaves out a condition without a value
        $dropped = array_keys(array_diff_key($own, $conds));
        $fields  = $conds ? AA_Slice::getOwnModule((string) reset($this->slices))?->getFields() : null;
        if ($fields) {
            $dropped = array_merge($dropped, (new QueryZidsHelper($fields, $conds, null, null, $this->slices))->dropped());
        }
        sort($dropped);
        return array_map(fn(int|string $k): string => $own[$k]->getAsString(), $dropped);
    }

    /** getConds function
     *  @retrun array $conds[] array - mainly for backward compatibility
     */
    public function getConds(): array
    {
        $ret = [];
        foreach ($this->conds as $condition) {
            $ret[] = $condition->getArray();
        }
        return $ret;
    }

    /** getSort function
     * @returns $sort[] array - mainly for backward compatibility
     */
    public function getSort(): array
    {
        $ret = [];
        foreach ($this->sort as $sortorder) {
            $ret[] = $sortorder->getArray();
        }
        return $ret;
    }

    /**
     * @return string
     */
    public function getSortAsString(): string
    {
        $ret = [];
        foreach ($this->sort as $sortorder) {
            $ret[] = $sortorder->getAsString();
        }
        return implode(',', array_filter($ret));
    }


    /** getModules function
     *  retruns $modules array - mainly for backward compatibility
     */
    public function getModules(): array
    {
        return (array) $this->slices;  // when loaded by AA_Object, it is not allways array
    }

    /** @return int bins bitfield - AA_BIN_ACTIVE | AA_BIN_EXPIRED | AA_BIN_PENDING | AA_BIN_HOLDING | AA_BIN_TRASH */
    public function getBins(): int
    {
        return $this->bins;
    }

    /** @return int bins as used in database status_code */
    public function getBinsNumber(): int
    {
        return ($this->bins & AA_BIN_TRASH) ? 3 : (($this->bins & AA_BIN_HOLDING) ? 2 : 1);
    }

    /** @return string representing the condition (for {ids} or {view}, ...)
     */
    public function getCondsAsString(): string
    {
        $ret   = '';
        $delim = 'd-';
        foreach ($this->conds as $k => $condition) {
            $ret   .= $delim . $condition->getAsString($k);
            $delim = '-';
        }
        return $ret;
    }

    /**
     *  Checks if the condition is in right format - is valid
     * @param $field
     * @param $value
     * @return bool
     */
    public static function check($field, $value): bool
    {
        return ($field && ($value !== 'AAnoCONDITION'));
    }

    /** matches function
     *  Postfilter - checks if the item matches the conditions
     *  In this case we already have an item loaded from database
     *  (which is new). We are trying to have the same syntax as classical
     *  $conds[] applayed to database selection.
     * @param $itemcontent
     * @return bool
     * @todo allow to compare not only fields, but also aliases
     */
    public function matches($itemcontent): bool
    {
        foreach ($this->conds as $condition) {
            if (!$condition->matches($itemcontent)) {
                // we must met all the conditions criteria
                return false;
            }
        }
        return true;
    }

    /// Static ///

    /** getClassProperties function of AA_Serializable
     *  Used parameter format (in fields.input_show_func table)
     * @return array
     */
    public static function getClassProperties(): array
    {
        return [ //  id            name         type          multi  persistent validator, required, help,                                         morehelp, example
            /** Array of AA_Condition */
            'conds'  => new AA_Property('conds', _m("Conditions"), 'AA_Condition', true, true),
            /** array of AA_Sortorder */
            'sort'   => new AA_Property('sort', _m("Sort"), 'AA_Sortorder', true, true),
            /** array of slice_ids */
            'slices' => new AA_Property('slices', _m("Slices"), 'text', true, true),
            //     'alias'  => new AA_Property( 'alias',   _m("Alias"),         'string', false, true, '', true,  _m('Alias will be called as {_:&lt;Alias_name&gt;[:&lt;Possible parameters - colon separated&gt;]}'),'', 'Message_box'),
        ];
    }

    // static function factoryFromForm($oowner, $otype=null)        ... could be redefined here, but we use the standard one from AA_Object
    // static function getForm($oid=null, $owner=null, $otype=null) ... could be redefined here, but we use the standard one from AA_Object
}

/** getSortFromUrl function
 *  Returns sort[] array used by QueryZids functions
 *  $sort - sort definition in various formats:
 *     1)   sort = headline........-
 *     2)   sort[0] = headline........-
 *     3)   sort[0][headline........]=d
 *  or with group limits (limited number of items displayed in each group)
 *     1)   sort = 5headline........-
 *     2)   sort[0] = 5headline........-
 *     3)   sort[0][headline........]=d&sort[0][limit]=5
 */
function getSortFromUrl($sort): array
{
    return (new AA_Set(null, null, $sort))->getSort();
}


class AA_Dbcondition
{
    private string $table;
    private string $field;
    private string $operator;
    private string $querystring;
    private string $type;       // text|number   - store type - used for check for c0.number = 'honza'  (which would equals to TRUE in MySQL)

    /** @var bool - some conditions are different, when is done for joined (content) table - the case with multivalues and "<>" operator */
    private bool $joined = false;
    private string $condition = '';
    private string $jointype = '';
    private string $joincond = '';
    private bool $matches_missing = false;

    public function __construct(string $table, $field, $operator, $querystring, string $type = 'text', bool $joined = false)
    {

        $this->field = ($table ? "$table." : '') . trim((string) $field);

        $this->operator    = self::normalizeOperator($operator);
        $this->querystring = $querystring;
        $this->type        = $type;
        $this->joined      = $joined;

        $arr             = $this->_calculate();
        $this->jointype  = $arr[0];
        $this->joincond  = $arr[1];
        $this->matches_missing = $arr[3] ?? false;

        //  could be id or expression like 49d94e8e3379dc951eac78c2cd0f9f65 OR 78d89ac8dd0de0967a6f50ee5408ccdd OR ae076560dd8674b169e7d493d23ca8f2
        //  an escaped apostrophe inside a literal never starts one
        $this->condition = ($table === 'item' && AA_Metabase::isPacked('item', $field)) ? preg_replace("/(?<!\\\\)'([0-9a-f]{32})'/i", "0x\\1", $arr[2]) : $arr[2];
        $this->table = $table;
    }

    /** the operator as the condition reads it */
    public static function normalizeOperator($operator): string
    {
        // we allow modifiers without ':' - like d>, e>=, ... (which bring administrators the possibility to not deal with escaping ':' in some cases)
        // we are also trying to fix administrators mistakes, when they convert > to &gt; so &gt;, ... are valid operator, now
        $operator = str_replace(['#:', ':', '&gt;', '&lt;', '&amp;'], ['', '', '>', '<','&'], trim((string) $operator)); // #: - fix mistaken escaping of d#:>...
        if ((strlen($operator) < 4) || ($operator === AA_Operators::ANY_BIT)) {
            $operator = AA_Operators::normalize($operator);  // d-highlight.......-lt-5  - lt, gt, le, ge, ne are allowed as well
        }
        return $operator;
    }

    /** the operator asks only whether the field is filled, never for its value */
    public static function asksFilled($operator): bool
    {
        return in_array(self::normalizeOperator($operator), ['ISNULL', 'NOTNULL'], true);
    }

    public function getWhereExp(): string
    {
        return $this->condition;
    }

    public function getJoinType(): string
    {
        return $this->jointype;
    }

    public function getJoinCond(): string
    {
        return $this->joincond;
    }

    /** true when the condition holds also for an item without the value (the NULL row of a LEFT JOIN) */
    public function matchesMissing(): bool
    {
        return $this->matches_missing;
    }

    /**
     * @return string[]
     */
    public function _calculate(): array
    {
        AA::$debug & 64 && AA::$dbg->log('AA_Dbcondition', $this->field, $this->operator, $this->querystring, $this->type);

        $field       = $this->field;
        $qfield = DB_AA::quoteIdentifier($field);
        $operator    = $this->operator;
        $querystring = $this->querystring;


        // check for illegal characters in filed_id
        if (strlen($field) !== strspn($field, "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789.-_")) {
            return ['NONE', '', '1=0'];
        }

        // search operator for functions (some operators can be in function:operator
        // format - the function is called to $querystring (good for date transform ...)
        if (in_array($operator[0], ['d', 'e', 'm', '-'])) {
            $func        = $operator[0];
            $operator    = substr($operator, 1);
            $querystring = trim($querystring, '"');

            switch ($func) {
                case 'd': // english style datum (like '12/31/2001' or '10 September 2000')
                    $querystring = strtotime($querystring);
                    break;
                case 'e': // european datum style (like 24. 12. 2001)
                    if (!preg_match("/^ *(\d{1,2}) *\. *(\d{1,2}) *\. *(\d{4}) *$/", $querystring, $part)
                        && !preg_match("/^ *(\d{1,2}) *\. *(\d{1,2}) *\. *(\d{2}) *$/", $querystring, $part)
                        && !preg_match("/^ *(\d{1,2}) *\. *(\d{1,2}) *$/", $querystring, $part)) {
                        $querystring = time();
                        break;
                    }
                    if ($operator === "<=" || $operator === ">") {
                        // end of day used for some operators
                        $querystring = mktime(23, 59, 59, $part[2], $part[1], $part[3]);
                    } else {
                        $querystring = mktime(0, 0, 0, $part[2], $part[1], $part[3]);
                    }
                    break;
                case 'm':
                case '-':
                    $querystring = time() - (int) $querystring;
                    break;
            }
        }

        // check for c0.number = 'honza'  (which would equals to TRUE in MySQL) and we do not want to.
        if (($this->type === 'number')) {
            $querystring = trim($querystring);
            switch ($operator) {
                case 'BETWEEN':
                    if (strlen($querystring) !== strspn($querystring, "0123456789+-.,")) {
                        return ['NONE', '', '1=0'];
                    }
                    break;
                case '==':
                    if (!IsSigInt($querystring)) {
                        return ['NONE', '', '1=0'];
                    }
                    break;
                default:
                    if (strlen($querystring) !== strspn($querystring, "0123456789+-.()[]orandtORANDT '\"")) {   // OR AND NOT
                        return ['NONE', '', '1=0'];
                    }
            }
        }

        // new operators - no SQL parsing, no stripslashes
        switch ($operator) {
            case '==':
                return ['INNER', '', "($qfield = '" . quote($querystring) . "')",];  // exact match (we added this because SQL Syntax parser in AA have problems with packed ids)
            case 'BEGIN':
                return ['INNER', '', "($qfield LIKE '" . addcslashes(quote($querystring), "_%") . "%')"];
            case 'CONTAIN':
                return ['INNER', '', "($qfield LIKE '%" . addcslashes(quote($querystring), "_%") . "%')"];
            case 'BITSET':
                return ['INNER', '', "($qfield & " . (int) $querystring . " = " . (int) $querystring . ")"];
            case 'XLIKE':
                return self::expressionSql($field, $operator, $querystring);
        }

        // query string could be slashed - sometimes :-(
        // However - if the string starts with ", then it is never
        // slashed, for sure
        // @todo remove stripslashes for AA3.0 - Honza
        //    if ( substr($querystring,0,1) != '"') {
        //        $querystring = stripslashes( $querystring );
        //    }

        $querystring = stripslashes($querystring);
        // $querystring = (string)$querystring;   // to be able to do string operations
        $cleanstr    = quote(($querystring[0] === '"' || $querystring[0] === "'") ? substr($querystring, 1, -1) : $querystring);

        switch ($operator) {
            case 'LIKE':
            case 'RLIKE':
            case 'LLIKE':
                //case 'XLIKE':
                // @todo - I do not like this part of code, which means, that you
                // can use '%' as well as '*'
                // I think we should escape all the % and _ and allow it only for
                // say XLIKE
                $querystring = str_replace(['*', '?'], ['%', '_'], trim($querystring));
                // continue!
                // no break
            case '=':
                // it is not possible to use wildcard characters with '='
                return self::expressionSql($field, $operator, $querystring);
            case 'BETWEEN':
                // unquoted in SQL and public via conds[]: two numbers, or nothing (anything else never worked)
                $arr = array_map('trim', explode(',', $querystring));
                if ((count($arr) !== 2) || !is_numeric($arr[0]) || !is_numeric($arr[1])) {
                    return ['NONE', '', '1=0'];
                }
                return ['INNER', '', "(($qfield >= $arr[0]) AND ($qfield <= $arr[1]))"];
            case 'ISNULL':
                return ['LEFT', '', "(($qfield IS NULL) OR ($qfield=''))", true];
            case 'NOTNULL':
                return ['INNER', '', "(($qfield IS NOT NULL) AND ($qfield<>''))"];
            case 'ISMAIL':
                return ['INNER', '', "($qfield REGEXP '" . quote(AA_REGEXP_MAIL) . "')"];
            case 'REGEXP':
                return ['INNER', '', "($qfield REGEXP '" . quote($querystring) . "')"];
            case 'NOTMAIL':
                return ['LEFT', '', "($qfield NOT REGEXP '" . quote(AA_REGEXP_MAIL) . "')"];
            case 'NOTREGEXP':
                return ['LEFT', '', "($qfield NOT REGEXP '" . quote($querystring) . "')"];
                //      case '<=>':  //MySQL know this operator, but we do not use it in AA
                //      MariDB doc: NULL values cannot be used with most comparison operators. For example, =, >, >=, <=, <, or != cannot be used, as any comparison with a NULL always returns a NULL value, never true (1) or false (0).
                //        - so we can use INNER join

            case '<>':       // for work with multivalues we look for non existatnt join by value
            case '!=':
                return $this->joined ? ['LEFT', "($qfield = '$cleanstr')", "($qfield IS NULL)", true] : ['LEFT', "", "($qfield <> '$cleanstr')"];

            case '<=':
            case '<':
            case '>=':
            case '>':
            case '&':
            case '|':
                if (IsSigInt($cleanstr)) {
                    // it allows comparing also text stored fields - like d-number..........-lt-22 when number.......... is stored as text
                    return ['LEFT', '', "($qfield $operator $cleanstr)"];
                }
                return ['LEFT', '', "($qfield $operator '$cleanstr')"];
        }
        return ['ALL', '', "1=1"];
    }

    /** the words of the value compared by the operator; a syntax error takes every item */
    private static function expressionSql(string $field, string $operator, string $querystring): array
    {
        try {
            return ['INNER', '', '(' . QueryExpression::parse($querystring)->toSql($field, $operator) . ')'];
        } catch (InvalidArgumentException $e) {
            AA::$debug && AA::$dbg->warn('Query syntax error: ' . $e->getMessage() . ',' . $field . ',' . $querystring);
            return ['ALL', '', '1=1'];
        }
    }
}

// -------------------------------------------------------------------------------------------

/** ProoveFieldNames function - just for debugging
 * show debug info about non-existing fields in all given slices
 * @param $slices
 * @param $conds
 */
function ProoveFieldNames($slices, $conds): void
{

    if (!is_array($slices) || !is_array($conds)) {
        return;
    }

    foreach ($slices as $slice_id) {
        if (!($slice = AA_Slice::getModule($slice_id))) {
            warn("Slice <b>$slice_id</b> do not exist");
            continue;
        }
        foreach ($conds as $cond) {
            if (!(isset($cond) && is_array($cond))) {
                continue;
            }
            foreach (array_keys($cond) as $key) {
                // @todo - we do not check the headline........@relation.......1 kind of fields
                if (!isset(AA_Condition::CONDS_NOT_FIELD_NAMES[$key]) && !strpos($key, '@') && !$slice->isField($key)) {
                    warn("Field <b>$key</b> does not exist in slice <b>$slice_id</b>.");
                }
            }
        }
    }
}

// -------------------------------------------------------------------------------------------

/*
*/
/** parses the conds from a multiple select box: e.g.
 *     conds[1][value][0] = 'apple'
 *     conds[1][value][1] = 'cherry'
 *     conds[1][valuejoin] = 'AND'
 *       => creates two conds: conds[7] and conds[8] for example,
 *     fill conds[7][value] = 'apple', conds[8][value] = 'cherry'
 *     with conds[1][valuejoin] = 'OR' only changes conds[1][value] to '"apple" OR "cherry"'
 * @param $conds
 * @author (c) Jakub, May 2002
 */
function ParseMultiSelectConds(&$conds): void
{
    if (!is_array($conds)) {
        return;
    }
    foreach ($conds as $icond => $cond) {
        if (is_array($cond['value'])) {
            // make phrases from all the all the values
            $cond['value'] = array_map(['AA_Condition', 'makePhrase'], $cond['value']);
            if ($cond['valuejoin'] === 'AND') {
                foreach ($cond['value'] as $val) {
                    $newcond = $cond;
                    unset($newcond['valuejoin']);
                    $conds[] = $newcond;
                }
                unset($conds[$icond]);
            } else {    // default is using valuejoin as OR
                // the phrases are already in quotes
                unset($conds[$icond]['valuejoin']);
                $conds[$icond]['value'] = implode(' OR ', $cond['value']);
            }
        }
    }
}

/** ParseEasyConds function
 * Transforms simplified version of conditions to the extended syntax
 * for example conds[0][headline........]='Hi' transforms into
 * conds[0][headline........]=1,conds[0]['value']='Hi',conds[0][operator]=LIKE
 *
 * It also replaces all united field conds
 *    like conds[0][headline........,abstract........]='Hi'
 * with its equivalents:
 *     conds[0][headline........]=1,conds[0][abstract........]=1,
 *     conds[0]['value']='Hi',conds[0][operator]=LIKE
 * (number of united field conds is unlimited and you can use it in simplified
 *  condition syntax as well as in extended condition syntax)
 *
 * @param array $conds                input/output - transformed conditions
 * @param array $defaultCondsOperator - could be scalar (default), but also
 *                                    array: field_id => array('operator'=>'LIKE') or object Searchfields
 */
function ParseEasyConds(&$conds, $defaultCondsOperator = "LIKE"): void
{
    if (is_array($conds)) {
        // In first step we remove conds with wrong syntax (like conds[xx]=yy)
        // and replace easy conds with extended syntax conds
        foreach ($conds as $k => $cond) {
            if (!is_array($cond)) {
                unset($conds[$k]);
                continue;             // bad condition - ignore
            }
            if (!isset($cond['value']) && (count($cond) === 1)) {
                $conds[$k]['value'] = reset($cond);
            }
            if (!isset($cond['operator'])) {
                if (is_array($defaultCondsOperator) || $defaultCondsOperator instanceof ArrayAccess) {
                    if (is_array($defaultCondsOperator[key($cond)])) {
                        $conds[$k]['operator'] = get_if($defaultCondsOperator[key($cond)]['operator'], 'LIKE');
                    } else {
                        $conds[$k]['operator'] = 'LIKE';
                    }
                } else {
                    $conds[$k]['operator'] = $defaultCondsOperator;
                }
            }
            if (!($cond['operator'] === 'ISNULL') and !($cond['operator'] === 'NOTNULL') and !($cond['operator'] === 'ISMAIL') and !($cond['operator'] === 'NOTMAIL')) {
                // The value could be empty for ISNULL, NOTNULL, ISMAIL or NOTMAIL operators
                if (!isset($conds[$k]['value']) or ($conds[$k]['value'] == "")) {
                    // For other operators we should remove all conditions without value
                    unset($conds[$k]);
                }
            }
        }
        // and now replace all united conds (like conds[0][headline........,abstract........]=1)
        // with its equivalents
        foreach ($conds as $k => $cond) {
            foreach ($cond as $field => $val) {
                if (str_contains($field, ',')) {
                    unset($conds[$k][$field]);
                    $fields = explode(',', $field);
                    foreach ($fields as $separate_field) {
                        $conds[$k][$separate_field] = $val;
                    }
                }
            }
        }
    }
}

/** String2Conds function
 *  Returns $conds[] array, which is created from conds[] 'url' string
 *  like conds[0][category........]=first&conds[1][switch.........1]=1
 * @param string $conds_string
 * @return array
 */
function String2Conds($conds_string): array
{
    return (new AA_Set(null, $conds_string))->getConds();
}

/** String2Sort function
 *  Returns $sort[] array, which is created from sort[] 'url' string
 *  like sort[0][headline........]=a&sort[2][publish_date....]=d
 * @param string $sort_string
 * @return array
 */
function String2Sort($sort_string): array
{
    return (new AA_Set(null, null, $sort_string))->getSort();
}

/** Creates array of SQL conditions based on $conds and fields $add
 * @param          $fields_arr
 * @param          $conds
 * @param          $defaultCondsOperator
 * @param array    $join_tables             - if some table is needed to join,
 *                                          this function adds it to the array
 * @param string   $additional_field_cond   - additional condition function
 * @param          $add_param
 * @return string
 */
function MakeSQLConditions($fields_arr, $conds, $defaultCondsOperator, &$join_tables, $additional_field_cond = '', $add_param = false): string
{

    ParseMultiSelectConds($conds);

    // and now replace all_fields conds (like conds[0][all_fields]  --> conds[0][even,odd,before]=1) which is then parsed in ParseEasyConds()
    foreach ($conds as $k => $cond) {
        foreach ($cond as $field => $val) {
            if ($field === 'all_fields') {
                unset($conds[$k][$field]);
                foreach ($fields_arr as $fld2add => $foo) {
                    $conds[$k][$fld2add] = $val;
                }
            }
        }
    }

    ParseEasyConds($conds, $defaultCondsOperator);

    AA::$debug & 2 && AA::$dbg->log("<br>Conds after ParseEasyConds():", $conds, "<br>--");

    if (isset($conds) && is_array($conds)) {
        foreach ($conds as $cond) {
            if (isset($cond) && is_array($cond)) {
                $onecond = [];                    // clear
                foreach ($cond as $fid => $v) {
                    $finfo = $fields_arr[$fid] ?? null;     // also 'operator' and 'value' of the condition
                    if (isset($finfo) and is_array($finfo)) {
                        if ($additional_field_cond) {
                            if (!$additional_field_cond($finfo, $v, $add_param)) {
                                continue;
                            }
                        }
                        // for Links it contain whole definition of the ink - like "links_cat_cat.state"
                        if (str_contains($finfo['field'], '.')) {   // not common case
                            [$dbtab, $dbfld] = explode('.', $finfo['field'], 2);
                        } else {
                            $dbtab = $finfo['table'] ?? '';
                            $dbfld = $finfo['field'];
                        }
                        $onecond[] = (new AA_Dbcondition($dbtab, $dbfld, $cond['operator'], $cond['value']))->getWhereExp();
                        if ($finfo['table'] ?? '') {
                            $join_tables[$finfo['table']] = true;
                        }
                    }
                }  // between conditions inside one cond is OR
                if (count($onecond) === 1) {
                    $ret[] = $onecond[0];
                } elseif (count($onecond) > 1) {
                    $ret[] = '( ' . implode(' OR ', $onecond) . ')';
                }
            }
        }
    }
    return (isset($ret) && is_array($ret)) ? ' AND ( ' . implode(' AND ', $ret) . ') ' : '';
}

/** MakeSQLOrderBy function
 *  Creates array of SQL ORDER BY expressions based on $sort and fields array
 * @param          $fields_arr
 * @param array    $sort
 * @param array    $join_tables              - if some table is needed to join,
 *                                           this function adds it to the array
 * @param string   $additional_field_cond    - additional condition function
 * @param          $add_param
 * @return string
 */
function MakeSQLOrderBy($fields_arr, $sort, &$join_tables, $additional_field_cond = '', $add_param = false): string
{
    if (isset($sort) && is_array($sort)) {
        foreach ($sort as $srt) {
            if (isset($srt) && is_array($srt)) {
                // random order
                // This operatin is quite slow in MySQL, so if you need just
                // one random item (for banner, ...), you should rather use
                // set[]=random-1 parameter for view.php


                // This code is not tested, but should work, so if you need it, just enable it and you will see
                // I wrote it for item randomization, but then I find out that this function is not used for normal items in the slice
                // Honza 2008-09-01
                // if (key($srt) === 'random') {
                //     $ret[] = 'RAND()';
                //     continue;
                // }
                $finfo = $fields_arr[key($srt)];
                if ($finfo and is_array($finfo)) {
                    if ($additional_field_cond) {
                        if (!$additional_field_cond($finfo, current($srt), $add_param)) {
                            continue;
                        }
                    }
                    $ret[] = $finfo['field'] . ((stripos(current($srt), 'd') !== false) ? " DESC" : "");
                    if ($finfo['table']) {
                        $join_tables[$finfo['table']] = true;
                    }
                }
            }
        }
    }
    return (isset($ret) && is_array($ret)) ? ' ORDER BY ' . implode(' , ', $ret) : '';
}

/** GetZidsFromSQL function - get zids from database
 *
 *  The ids are taken from the FIRST selected column, so $SQL must select the id
 *  column first - all callers do, and the queries which add columns (the sort
 *  columns of AA_Object::querySet() and of QueryIDs()) append them after the id.
 *
 * @param string  $SQL                     - SQL query, id column selected first
 * @param        $zid_type
 * @param  bool   $empty_result_condition  - have we return empty set?
 * @param array   $group_limit             - array('field' => <grouping_column>,
 *                                         'limit' => <number>)
 *                                         Limits the number of returned ids from each
 *                                         group. Group is defined by 'field'. Used
 *                                         for displaying only first <number> of items
 *                                         from each group. Also good, if you want to
 *                                         list just the group names which is used in
 *                                         selected items (then set the number to 1)
 *
 * @return zids from SQL query;
 */
function GetZidsFromSQL($SQL, $zid_type = 's', bool $empty_result_condition = false, array $group_limit = []): zids
{
    global $QueryIDsCount;
    $db = getDB();

    $arr           = [];       // result ids array
    $extended_attr = [];       // extended attributes stored in zids for grouping on multivalue fields
    if (!$empty_result_condition) {
        $db->query($SQL);
        AA::$debug & 2 && AA::$dbg->log("GetZidsFromSQL: SQL", $SQL);

        if (empty($group_limit)) {
            $arr = $db->fetch_first_column();
        } else {
            // we have to remove the ids above the limit for group, and also we have to add extended attributes
            // to zids, because of group_by
            $group_by = [];
            $groups   = [];                 // array where we count the number of items in each group
            $glimit   = $group_limit['limit'];  // shortcut - just for possible speedup
            $gfield   = $group_limit['field'];  // shortcut - just for possible speedup
            while ($db->next_record()) {

                AA::$debug & 2 && AA::$dbg->log("result", $db->record());

                if (++$groups[$db->f($gfield)] <= $glimit) {
                    $arr[]      = $db->first_col();
                    $group_by[] = $db->f('s0');
                }
            }
            $extended_attr = ['group_by' => $group_by];
        }
    }

    $zids = new zids($arr, $zid_type, $extended_attr);

    $QueryIDsCount = count($arr);

    //now sorted by field() SQL command - no more needed, Honza 2012-11-14
    //if ( is_object($sort_zids) ) {
    //    $zids->sort_and_restrict_as_in($sort_zids);
    //}

    freeDB($db);
    return $zids;
}


/** modern version of QueryZids - used in AA_Manager */
function QueryZidsSet(AA_Set $set): zids
{
    return $set->query();
}

// -------------------------------------------------------------------------------------------

/** QueryZids function
 *  Finds item IDs for items to be shown in a slice / view
 *
 * @param  array      $slices     array of slices in which to look for items
 *                                could be false. if you specify restrict_zids
 * @param  array|""   $conds      search conditions (see FAQ)
 * @param  array|""   $sort       sort fields (see FAQ)
 * @param  string     $type
 *                                sets status, pub_date and expiry_date according to specified type:
 *                                ACTIVE | EXPIRED | PENDING | HOLDING | TRASH | ALL.
 *                                If you want to specify it in conds, set to ALL.
 *
 * @param  int        $neverAllItems
 *                                if no conds[] apply (all are wrong formatted or empty),
 *                                should the function generate an empty set?
 *                                Otherwise, all items from given slices are returned.
 *
 * @param  zids|null  $restrict_zids
 *                                ids are packed but not quoted in $restrict_ids or short.
 *                                Use it if you want to choose only from a set of items
 *                                (used by E-mail Alerts and related item view
 *                                (for sorting and eliminating of expired items)).
 *
 * @param  string     $defaultCondsOperator
 *                                replaces the default "LIKE" for conditions with no operator set
 * @param  int        $limit
 *
 * @return zids - A zids object with a list of the ids that match the query.
 *
 * @global  bool      $debugfields   (in) useful mainly for multiple slices mode -- views info about field_ids
 *                                used in conds[] but not existing in some of the slices
 * @global  int       $QueryIDsCount (out) is set to the count of IDs returned
 *
 *   Parameter format example:
 *   <pre>
 *   conds[0][fulltext........] = 1;   // returns id of items where word 'Prague'
 *   conds[0][abstract........] = 1;   // is in fulltext, absract or keywords
 *   conds[0][keywords........] = 1;
 *   conds[0][operator] = "=";
 *   conds[0][value] = "Prague";
 *   conds[1][source..........] = 1;   // and source field of that item is
 *   conds[1][operator] = "=";         // 'Econnect'
 *   conds[1][value] = "Econnect";
 *   sort[0][category........]='a';    // order items by category ascending
 *   sort[1][publish_date....]='d';    // and publish_date descending (secondary)
 *   sort[0][category........]='1';    // order items by category priority - ascending
 *   sort[0][category........]='9';    // order items by category priority - descending
 *   sort[0]=random;                   // order items in random order (it is quite database intensive,
 *                                     // so if you want to display just one random item, use set[]=random-1
 *                                     // view parameter instead)
 *   </pre>
 * @deprecated - use $aa_set->query() instead
 */
function QueryZids($slices, $conds = "", $sort = "", $type = "ACTIVE", $neverAllItems = 0, ?zids $restrict_zids = null, $defaultCondsOperator = "LIKE", int $limit = 0): zids
{

    // select * from item, content as c1, content as c2 where item.id=c1.item_id AND item.id=c2.item_id AND       c1.field_id IN ('fulltext........', 'abstract..........') AND c2.field_id = 'keywords........' AND c1.text like '%eufonie%' AND c2.text like '%eufonie%' AND item.highlight = '1';

    if (!is_array($slices)) {
        $slices = empty($slices) ? [] : (array) $slices;
    }

    AA::$debug & 2 && AA::$dbg->log("QueryZids - start:<br>Conds=", $conds, "<br>Sort=", $sort, "<br>Slices=", implode('-', $slices));

    if ($restrict_zids?->isEmpty()) {
        return new zids(); // restrict_zids defined but empty - no result
    }

    if (!($prepared = QueryZidsPrepare($slices, $conds, $sort, $restrict_zids, $defaultCondsOperator))) {
        return new zids();
    }
    [$query_helper, $slices, $slice] = $prepared;

    $SQL = $query_helper->constructSQL($restrict_zids, $type, $limit, $slices, $slice);

    return ($SQL !== '') ? $query_helper->getZids($SQL, (bool) $neverAllItems) : new zids();
}

/** The conditions and the order of a QueryZids() call resolved into its QueryZidsHelper
 *
 * @return array{0: QueryZidsHelper, 1: array, 2: ?AA_Slice}|null  the helper, the listed slices and the first
 *         of them (null when neither conds nor sort need it); null when there is no slice for the fields
 */
function QueryZidsPrepare(array $slices, $conds, $sort, ?zids $restrict_zids, $defaultCondsOperator): ?array
{
    AA::$debug & 64 && ProoveFieldNames($slices, $conds);

    ParseMultiSelectConds($conds);
    ParseEasyConds($conds, $defaultCondsOperator);
    $fields = $slice = null;

    // we need fields just in case we use sort or conds. Not necessary for
    // restrict_zids queries, where we often do not have slice id
    if ((is_array($conds) and count($conds)) or (is_array($sort) and count($sort))) {
        if (empty($slices) and ($sid = $restrict_zids?->getFirstSlice())) {
            $slices[] = $sid;
        }

        // get the fields for the first slice (used as template - we expect that all slices in the query has the same structure)
        if (!empty($slices) && ($slice = AA_Slice::getOwnModule(reset($slices)))) {
            // @todo convert whole $slices to AA_Slice
            // access the fields through slice - it is better for caching of values
            $fields = $slice->getFields();
        } else {
            return null;
        }
    }

    AA::$debug & 2 && AA::$dbg->log("QueryZids: Conds=", $conds, "Sort=", $sort, "Slices=", implode('-', $slices));

    return [new QueryZidsHelper($fields, $conds, $sort, $restrict_zids, $slices), $slices, $slice];
}

/** The ids of the listing QueryZids($slices, $conds, $sort, $type) gives, reading only its first $n rows when the
 *  rest is not needed - ms instead of tenths of a second for a big slice. Items equal in the order may come in
 *  another order, as SQL leaves it undefined.
 *
 *  The whole list, as QueryZids() reads it, when the top does not pay ($why says why, '' = the top was read): a
 *  join left in the query (a condition through a relation, an order by a field of `content`) keeps DISTINCT, so
 *  the database reads and sorts all the items before the LIMIT anyway; a group limit is counted over the whole
 *  result.
 *
 *  With at most $n rows the list is whole and its count known ($QueryIDsCount as QueryZids() sets it). Otherwise
 *  the count is the rows of the whole query, run when first asked; till then $QueryIDsCount holds that ListCount.
 *  So the count comes from a later moment of the request - an item stored meanwhile may be counted in.
 */
function QueryZidsTop(array $slices, $conds, $sort, $type, int $n, string &$why = ''): ListTop
{
    if (!($prepared = QueryZidsPrepare($slices, $conds, $sort, null, 'LIKE'))) {
        $why = 'no slice';
        return new ListTop(new zids(), ListCount::known(0));   // no query, $QueryIDsCount untouched as in QueryZids()
    }
    [$query_helper, $slices, $slice] = $prepared;

    $why     = ($n < 1) ? "$n rows" : $query_helper->topRefused();
    $top_sql = ($why === '') ? $query_helper->constructSQL(null, $type, $n + 1, $slices, $slice) : '';
    if ($top_sql === '') {
        $why  = $why ?: 'no slice';
        $SQL  = $query_helper->constructSQL(null, $type, 0, $slices, $slice);
        $zids = ($SQL !== '') ? $query_helper->getZids($SQL, false) : new zids();
        return new ListTop($zids, ListCount::known($zids->count()));
    }

    $zids = GetZidsFromSQL($top_sql, 'p');
    if ($zids->count() <= $n) {
        return new ListTop($zids, ListCount::known($zids->count()));
    }
    // the same helper - the same bins condition, so both SQLs select the same items
    $whole_sql = $query_helper->constructSQL(null, $type, 0, $slices, $slice);
    // the rows of the whole SQL counted by the database: no ids sent over, and the ORDER BY of a derived table
    // without LIMIT is skipped; the SQL ends with a -- comment, so it stands on its own line
    $count_sql = "SELECT COUNT(*) AS cnt FROM (\n$whole_sql\n) AS listing";
    $count     = ListCount::later(static function () use ($count_sql): int {
        AA::$debug & 2 && AA::$dbg->log("QueryZidsTop: count SQL", $count_sql);
        // not GetZidsFromSQL() - it would set $QueryIDsCount, which may hold the count of a later listing by now
        return (int) DB_AA::select1('cnt', $count_sql);
    });
    $GLOBALS['QueryIDsCount'] = $count;
    return new ListTop($zids->slice(0, $n), $count);
}

class QueryZidsHelper
{
    private array $select_tabs = [];

    // for conditions
    private array $select_conds = [];
    private array $sortable = [];
    private bool  $ignore_expiry_date = false;
    /** @var array<int|string, string> bins => the bins part of WHERE */
    private array $bin_conditions = [];

    // for sort
    private string $select_distinct = '';
    private string $select_order = '';
    private array  $select_limit_field = [];
    /** @var array<string, array{0: string, 1: bool}> content alias => [join condition, condition holds for an item without the value] - its select_tabs and select_conds have the alias as the key */
    private array  $semijoins = [];

    private string $delim = '';

    // for all
    private int   $tbl_count = 0;

    private ?AA_Fields $fields;

    /** @var string[] the listed slices - the first one describes the fields */
    private array $slices;

    /** @var array<int|string, true> keys of the conds left out of the search, fully or in part */
    private array $dropped = [];


    public function __construct(?AA_Fields $fields, $conds, $sort, ?zids $restrict_zids, array $slices)
    {
        $this->fields = $fields;
        $this->slices = $slices;

        if (is_array($conds)) {
            $this->prepareConds($conds);
        }
        $this->prepareSort($sort, $restrict_zids);
    }

    /** @return list<int|string> keys of the conds the search leaves out, fully or in part - it finds more than asked */
    public function dropped(): array
    {
        return array_keys($this->dropped);
    }

    /**
     * @param  array  $conds
     *
     * @return void
     */
    private function prepareConds(array $conds): void
    {
        $this->ignore_expiry_date = false;

        foreach ($conds as $k => $cond) {
            $applied     = count($this->select_conds);
            // fill arrays according to this condition
            $field_count = 0;
            $cond_flds   = '';
            $fid_langs   = [];
            // whether a password or 2FA secret is set may be asked - the value never
            $asks_filled = AA_Dbcondition::asksFilled($cond['operator'] ?? '');
            foreach ($cond as $fid => $v) {
                // search in all content table fields (new in AA v2.8)
                $lowerfid = strtolower($fid);
                if ($lowerfid === 'all_fields_numeric') {
                    $cond_flds = 'all_fields';
                    $store     = 'number';
                    continue;
                }
                if (str_starts_with($lowerfid, 'all_fields|')) {
                    [$fid, $fid_langs] = AA_Field::parseWithLang($lowerfid);
                    $cond_flds = 'all_fields';
                    $store     = 'text';
                    continue;
                }
                if ($lowerfid === 'all_fields') {
                    $cond_flds = 'all_fields';
                    $store     = 'text';
                    continue;
                }

                if (isset(AA_Condition::CONDS_NOT_FIELD_NAMES[$fid])) {
                    continue;      // it is not field_id parameters - skip it for now
                }

                // Remote fields

                // @todo
                // It is possible to write conditions also using fields from
                // remote slice (which is related to this one)
                // Syntax is:
                // 1) the current slice is pointing to another one
                //    <remote_field_id>@<local_relation_field_id>
                //      headline........@relation.......1
                //        - search in headline field of all related items (relation.......1 field pointed to related items)
                // 2) the remote slice is pointing to current one
                //    <remote_field_id>@<remote_slice_id>/<remote_relation_field_id>
                //      headline........@7735375488a65e7735375488a65eab2a/relation.......1
                //      headline........@7735375488a65e7735375488a65eab2a+/relation.......1
                //        - search in headline field of all related items
                //          (relation.......1 field of the remote slice 7735375488a65e7735375488a65eab2a pointed to current item)
                //        - the + after <remote_slice_id> - 7735375488a65e7735375488a65eab2a+ means we want also non ACTIVE items take in the account

                if (str_contains($fid, '@')) {
                    if (!str_contains($fid, '/')) {
                        // first case - the current slice is pointing to another one
                        // Syntax is:
                        //   <remote_field_id>@<local_relation_field_id>
                        //   headline........@relation.......1
                        //   - search in headline field of all related items
                        //     (relation.......1 field pointed to related items)
                        [$cf, $rel_fld] = explode('@', $fid);

                        $field = $this->fields->getField($rel_fld);
                        if (!is_object($field)) {
                            AA::$debug && AA::$dbg->warn("Skipping '$fid' in conds[]: '$rel_fld' is not field.");
                            $this->dropped[$k] = true;
                            continue;            // bad field_id or not defined condition - skip
                        }
                        [$rel_f_type, $rel_f_slice] = $field->getRelation();
                        if ($rel_f_type !== 'relation') {
                            AA::$debug && AA::$dbg->warn("Skipping '$fid' in conds[]: '$rel_fld' is not relation field.");
                            $this->dropped[$k] = true;
                            continue;            // bad field_id or not defined condition - skip
                        }
                        // the values come only from items of the declared slice, as the stored ids may point anywhere;
                        // without that slice, or its password, the condition matches nothing - left out, it would list more
                        $rel_slice = AA_Slice::getOwnModule($rel_f_slice);
                        if (!is_object($rel_slice)) {
                            AA::$debug && AA::$dbg->warn("Nothing matches '$fid' in conds[]: '$rel_fld' does not point to a slice.");
                            $this->select_conds[] = '1=0';
                            continue;
                        }
                        if (!ViewSlices::conditionMayRead($rel_f_slice)) {
                            $this->select_conds[] = '1=0';
                            continue;
                        }
                        $all_fields = ($cf === 'all_fields');   // any field of the related items
                        $cond_field = $all_fields ? null : $rel_slice->getField($cf);
                        if (!$all_fields && !is_object($cond_field)) {
                            AA::$debug && AA::$dbg->warn("Skipping '$fid' in conds[]: '$fid' is not field.");
                            $this->dropped[$k] = true;
                            continue;            // bad field_id or not defined condition - skip
                        }
                        if (!$asks_filled && isset($rel_slice->protectedFieldIds()[$cf])) {
                            ViewSlices::protectedFieldRefused($rel_f_slice, $cf);
                            $this->select_conds[] = '1=0';
                            continue;
                        }

                        $rel_fld = "'$rel_fld'";
                        $tbl     = 'c' . $this->tbl_count++;
                        $tbl2    = 'c' . $this->tbl_count++;
                        $packed  = xpack_id($rel_f_slice);
                        if ($cond_field?->storageTable() === 'item') {   // field is stored in table 'item'
                            // Long ID in conds should be specified as unpacked, but in db it is packed
                            $this->select_tabs[] = "LEFT JOIN content as $tbl  ON ($tbl.item_id=item.id AND ($tbl.field_id=$rel_fld OR $tbl.field_id is NULL))
                                              LEFT JOIN item as $tbl2 ON ($tbl2.id=UNHEX($tbl.text) AND $tbl2.slice_id=$packed)";
                        } else {
                            $one_field = $all_fields ? ' AND ' . self::unprotectedSql($tbl2, [$rel_f_slice]) : " AND ($tbl2.field_id='$cf' OR $tbl2.field_id is NULL)";
                            // EXISTS, not a JOIN of item: with the JOIN MariaDB reorders the plan to millions of rows (NSZM)
                            $rtbl = 'r' . substr($tbl2, 1);
                            $this->select_tabs[] = "LEFT JOIN content as $tbl  ON ($tbl.item_id=item.id AND ($tbl.field_id=$rel_fld OR $tbl.field_id is NULL))
                                              LEFT JOIN content as $tbl2 ON ($tbl2.item_id=UNHEX($tbl.text)$one_field
                                                                     AND EXISTS (SELECT 1 FROM item AS $rtbl WHERE $rtbl.id=$tbl2.item_id AND $rtbl.slice_id=$packed))";
                        }
                        $cur_cond = $this->whereOf($k, new AA_Dbcondition($tbl2, $cond_field?->storageColumn() ?? 'text', $cond['operator'], $cond['value']));
                        $this->select_conds[] = $cur_cond;
                        $this->sortable[$cf]  = $tbl;  // @todo - test if it works
                        $cond_flds      = '';
                        continue;
                    }
                    // second case - the remote slice is pointing to current one
                    // Syntax is:
                    //   <remote_field_id>@<remote_slice_id>/<remote_relation_field_id>
                    //   headline........@7735375488a65e7735375488a65eab2a/relation.......1
                    //   headline........@7735375488a65e7735375488a65eab2a+/relation.......1
                    //   - search in headline field of all related items
                    //     (relation.......1 field of the remote slice 7735375488a65e7735375488a65eab2a pointed to current item)
                    //   - the + after <remote_slice_id> - 7735375488a65e7735375488a65eab2a+ means we want also non-ACTIVE items take in the account
                    [$cond_fld_id, $rel_combi] = explode('@', $fid);
                    [$rel_slice_id, $rel_fld_id] = explode('/', $rel_combi);
                    $rel_bins = AA_BIN_ACTIVE;
                    if (str_ends_with($rel_slice_id, '+')) {
                        $rel_bins     = AA_BIN_ALL;
                        $rel_slice_id = trim($rel_slice_id, '+');
                    }
                    // without the slice, or its password, the condition matches nothing, as in the first case;
                    // checked before the fields, so a refusal does not tell which fields the slice has
                    $rel_slice = AA_Slice::getOwnModule($rel_slice_id);
                    if (!is_object($rel_slice)) {
                        AA::$debug && AA::$dbg->warn("Nothing matches $fid in conds[]: $rel_slice_id is not slice.");
                        $this->select_conds[] = '1=0';
                        continue;
                    }
                    if (!ViewSlices::conditionMayRead($rel_slice_id)) {
                        $this->select_conds[] = '1=0';
                        continue;
                    }
                    $cond_field = $rel_slice->getField($cond_fld_id);
                    if (!is_object($cond_field)) {
                        AA::$debug && AA::$dbg->warn("Skipping $fid in conds[]: $cond_fld_id is not field of $rel_slice_id.");
                        $this->dropped[$k] = true;
                        continue;            // bad field_id or not defined condition - skip
                    }
                    $rel_field = $rel_slice->getField($rel_fld_id);
                    if (!is_object($rel_field)) {
                        AA::$debug && AA::$dbg->warn("Skipping $fid in conds[]: $rel_fld_id is not field of $rel_slice_id.");
                        $this->dropped[$k] = true;
                        continue;            // bad field_id or not defined condition - skip
                    }
                    // the relation field is compared with the id of the listed item, so it may be no protected one either
                    $protected_ids = $rel_slice->protectedFieldIds();
                    $protected     = (!$asks_filled && isset($protected_ids[$cond_fld_id])) ? $cond_fld_id : (isset($protected_ids[$rel_fld_id]) ? $rel_fld_id : '');
                    if ($protected !== '') {
                        ViewSlices::protectedFieldRefused($rel_slice_id, $protected);
                        $this->select_conds[] = '1=0';
                        continue;
                    }
                    $cond_flds = "'$cond_fld_id'";
                    $rel_fld   = "'$rel_fld_id'";
                    $tbl       = 'c' . $this->tbl_count++;
                    $tbl2      = 'c' . $this->tbl_count++;
                    // the relation field id alone matches items of any slice - only the named slice and its bins count,
                    // already for the relation row, as the sort orders by it
                    $rtbl          = 'r' . substr($tbl2, 1);
                    $rel_bins_cond = ($rel_bins != AA_BIN_ALL) ? " AND " . CreateBinCondition($rel_bins, $rtbl) : '';
                    $rel_join      = "LEFT JOIN content as $tbl  ON ($tbl.field_id=$rel_fld AND HEX(item.id)=$tbl.text
                                                     AND EXISTS (SELECT 1 FROM item AS $rtbl WHERE $rtbl.id=$tbl.item_id AND $rtbl.slice_id=" . xpack_id($rel_slice_id) . "$rel_bins_cond))";
                    if ($cond_field->storageTable() === 'item') {   // field is stored in table 'item'
                        // Long ID in conds should be specified as unpacked, but in db it is packed
                        $this->select_tabs[] = "$rel_join LEFT JOIN item as $tbl2 ON ($tbl2.id=$tbl.item_id)";
                    } else {
                        $this->select_tabs[] = "$rel_join LEFT JOIN content as $tbl2 ON ($tbl2.item_id=$tbl.item_id AND ($tbl2.field_id=$cond_flds OR $tbl2.field_id is NULL))";
                    }
                    $cur_cond = $this->whereOf($k, new AA_Dbcondition($tbl2, $cond_field->storageColumn(), $cond['operator'], $cond['value']));
                    //                        if (in_array($cond_flds, ['id..............', 'slice_id........'])) {
                    //                            $cur_cond = preg_replace("/'([0-9a-f]{32})'/i", "0x\\1", $cur_cond);
                    //                        }
                    $this->select_conds[]                             = $cur_cond;
                    $this->sortable[str_replace("'", "", $cond_flds)] = $tbl;
                    // @todo - test if it works
                    $cond_flds = '';
                    continue;
                }

                $fid_langs = [];
                if (str_contains($fid, '|')) {
                    [$fid, $fid_langs] = AA_Field::parseWithLang($fid);
                }

                $field = $this->fields->getField($fid);

                if (is_null($field) || $v == "") {
                    AA::$debug && AA::$dbg->warn("Skipping '$fid' in conds[]: not known.");
                    $this->dropped[$k] = true;
                    continue;            // bad field_id or not defined condition - skip
                }
                if (!$asks_filled && ($protected_in = $this->protectedIn($field)) !== '') {
                    // the whole condition, as with any other field it would still tell about this one
                    ViewSlices::protectedFieldRefused($protected_in, $fid);
                    $this->select_conds[] = '1=0';
                    $cond_flds = '';
                    break;
                }

                if ($field->storageTable() === 'item') {   // field is stored in table 'item'
                    // Long ID in conds should be specified as unpacked, but in db it is packed
                    $cur_cond = $this->whereOf($k, new AA_Dbcondition('item', $field->storageColumn(), $cond['operator'], $cond['value']));  // 'text' is maybe not correct, but it worked this way so far - no need to change - HM - 2024-05-17
                    if ($fid === 'expiry_date.....') {
                        $this->ignore_expiry_date = true;
                    }
                    $this->select_conds[] = $cur_cond;
                } else {
                    $cond_flds .= (($field_count++ > 0) ? ',' : "") . "'$fid'";
                    // will not work with one condition for text and number fields
                    $store = $field->storageColumn();
                }
            }

            if ($cond_flds !== '') {
                $this->addTableCondition($store, $cond['operator'], $cond['value'], $cond_flds, $fid_langs);
            }
            // a name that is no field, or a value the search cannot use, adds nothing
            if (count($this->select_conds) === $applied) {
                $this->dropped[$k] = true;
            }
        }
    }

    /** the SQL of the condition; one that would take every item (a value it cannot parse) is noted as dropped */
    private function whereOf(int|string $k, AA_Dbcondition $condition): string
    {
        if ($condition->getJoinType() === 'ALL') {
            $this->dropped[$k] = true;
        }
        return $condition->getWhereExp();
    }

    /** Adds condition to select_tabs, select_conds and updates sortable and tbl_count
     *
     * @param  string  $store  storageColumn
     * @param          $operator
     * @param          $value
     * @param  string  $cond_flds
     * @param  array   $languages
     *
     * @return void
     */
    private function addTableCondition(string $store, $operator, $value, string $cond_flds, array $languages): void
    {
        $dbcond      = new AA_Dbcondition('c' . $this->tbl_count, $store, $operator, $value, $store, true);
        $dbcjointype = $dbcond->getJoinType();
        if ($dbcjointype === 'ALL') {
            // nothing;
        } elseif ($dbcjointype === 'NONE') {
            $this->select_conds[] = '1=0';
        } else {
            // INNER / LEFT
            $tbl = 'c' . $this->tbl_count++;

            $selprefix = ($dbcjointype === 'INNER') ? 'INNER' : 'LEFT';

            $selcondadd = ($dbcjointype === 'INNER') ? '' : "OR $tbl.field_id is NULL";

            $langcond = !$languages ? '' : ' ' . Langs::getSql4Langs($languages, $tbl);

            // fill arrays to be able to construct select command
            $this->select_conds[$tbl] = $dbcond->getWhereExp();

            if ($addjoincond = $dbcond->getJoinCond()) {
                $addjoincond = " AND $addjoincond";
            }

            if (str_contains($cond_flds, 'all_fields')) {  // we are searching all fields in content table
                $on = "$tbl.item_id=item.id AND " . self::unprotectedSql($tbl, $this->slices) . " $addjoincond$langcond";
            } elseif (str_contains($cond_flds, ',')) {     // $field_count > 1
                $on = "$tbl.item_id=item.id$langcond AND ($tbl.field_id IN ($cond_flds) $selcondadd)$addjoincond";
            } else {
                $on = "$tbl.item_id=item.id$langcond AND ($tbl.field_id=$cond_flds $selcondadd)$addjoincond";
                // mark this field as sortable (store without apostrofs)
                $this->sortable[str_replace("'", "", $cond_flds)] = $tbl;
            }
            $this->select_tabs[$tbl] = "$selprefix JOIN content as $tbl ON ($on)";
            $this->semijoins[$tbl]   = [$on, $dbcjointype === 'LEFT' && $dbcond->matchesMissing()];
        }
    }

    /** The listed slice in which the field is protected (AA_Field::isProtected()), '' - in none. All the
     *  slices are asked: the first one describes the fields, but the values come from all of them. A field
     *  of the item table is no password. */
    private function protectedIn(AA_Field $field): string
    {
        if ($field->storageTable() === 'item') {
            return '';
        }
        foreach (AA_Slice::protectedFieldIdsOf($this->slices) as $slice_id => $protected) {
            if (isset($protected[$field->getId()])) {
                return (string) $slice_id;
            }
        }
        return '';
    }

    /** SQL leaving out of a content join what GetItemContent() never gives: the protected fields of the
     *  slices, and any field of a protected type, also one the slice does not define
     *  @param string[] $slice_ids */
    private static function unprotectedSql(string $tbl, array $slice_ids): string
    {
        $protected = [];
        foreach (AA_Slice::protectedFieldIdsOf($slice_ids) as $ids) {
            $protected += $ids;
        }
        $protected = array_values(array_filter(array_map('strval', array_keys($protected)), static fn(string $id): bool => !AA_Field::isProtectedType(AA_Fields::getFieldType($id))));
        sort($protected);   // the same SQL for the same fields
        $where = [["$tbl.field_id", AA_Field::PROTECTED_TYPES, 'NOT BEGIN']];
        if ($protected) {
            $where[] = ["$tbl.field_id", $protected, 's<>'];
        }
        return substr(DB_AA::makeWhere($where), strlen('WHERE '));
    }

    /** select_tabs, select_conds and DISTINCT; with a LIMIT, content joined only for a condition
     *  is a subquery instead
     *  A joined multi-value field repeats the item, so the query needs DISTINCT, and DISTINCT makes
     *  MySQL build the whole result before it applies LIMIT - 0.1-0.7 s on a slice of 100 000 items
     *  (ekolist.cz). A subquery cannot repeat the item, so MySQL reads the items in the order and
     *  stops at the LIMIT (10-20 ms). The rows stay the same; items tied in the ORDER BY may come in
     *  another order, as SQL leaves it undefined.
     * @return array{0: string[], 1: string[], 2: string}
     */
    private function semijoined(int $limit): array
    {
        $tabs  = $this->select_tabs;
        $conds = $this->select_conds;
        if ($limit <= 0) {     // without LIMIT EXISTS is not faster (measured on 48 000 items)
            return [$tabs, $conds, 'DISTINCT '];
        }
        foreach ($this->semijoins as $tbl => [$on, $matches_missing]) {
            // "no value, or one that matches" is a scalar subquery, looked up by index item by item:
            // EXISTS ... OR NOT EXISTS ... MariaDB turns into IN subqueries materialized over the whole
            // field (ekolist.cz: 334 ms against 21 ms). No row gives NULL = no value = a match; IS TRUE
            // makes a row whose condition is NULL a value that does not match, as EXISTS had it.
            // A condition on the value stays EXISTS, so the optimizer can start from the few items
            // with a rare value (10 ms, as a scalar subquery 356 ms).
            $conds[$tbl] = $matches_missing
                ? "(COALESCE((SELECT MAX(($conds[$tbl]) IS TRUE) FROM content AS $tbl WHERE $on), 1) = 1)"
                : "EXISTS (SELECT 1 FROM content AS $tbl WHERE $on AND $conds[$tbl])";
            unset($tabs[$tbl]);
        }
        return [$tabs, $conds, $tabs ? 'DISTINCT ' : ''];
    }


    /**
     * @param  array      $sort
     * @param  zids|null  $restrict_zids
     *
     */
    private function prepareSort($sort, ?zids $restrict_zids): void
    {

        if (!is_array($sort) || count($sort) < 1) {
            $this->select_order = $restrict_zids ? '' : 'item.publish_date DESC';   // default item order
        } else {
            foreach ($sort as $sort_no => $srt) {
                if (key($srt) === 'limit') {
                    next($srt);       // skip the 'limit' record in the array
                }

                $fid = trim(key($srt));
                if (!$fid) {
                    continue;
                }

                // random sorting by following url parameters:
                //    sort[0]=random
                //    sort[0]=category........&sort[1]=random
                //    /apc-aa/view.php?vid=13&cmd[13]=c-1-1&set[13]=sort-random
                // This operation is quite slow in MySQL, so if you need just
                // one random item (for banner, ...), you should rather use
                // set[]=random-1 parameter for view.php
                if ($fid === 'random') {
                    $this->select_order .= $this->delim . ' RAND()';
                    $this->delim        = ',';

                    // break! - we do not want to create expressions like
                    //    ORDER BY RAND(),item.publish_date DESC
                    // bacause it makes no sense
                    // (on the other hand the following expressions are perfectly OK:
                    //    ORDER BY s0, RAND()
                    break;
                }

                $field = $this->fields->getField($fid);
                if (is_null($field)) { // bad field_id - skip
                    AA::$debug && AA::$dbg->warn("Skipping sort[x][$fid], don't know '$fid'.");
                    continue;
                }
                if (($protected_in = $this->protectedIn($field)) !== '') {   // the order would tell the values
                    ViewSlices::protectedFieldRefused($protected_in, $fid);
                    continue;
                }

                if ($field->storageTable() === 'item') {   // field is stored in table 'item'
                    $fieldId      = 'item.' . $field->storageColumn();
                    $this->select_order .= $this->delim . $fieldId;
                    if (stripos(current($srt), 'd') !== false) {
                        $this->select_order .= ' DESC';
                    }
                } else {
                    if (empty($this->sortable[$fid])) {     // this field is not joined, yet
                        $tbl = 'c' . $this->tbl_count++;
                        // fill arrays to be able to construct select command
                        $this->select_tabs[] = "LEFT JOIN content as $tbl
                                      ON ($tbl.item_id=item.id
                                      AND ($tbl.field_id='$fid' OR $tbl.field_id is NULL))";
                        // mark this field as sortable (store without apostrofs)
                        $this->sortable[$fid] = $tbl;
                    }
                    // the order needs the joined value, so a condition join must stay a join
                    unset($this->semijoins[$this->sortable[$fid]]);

                    // join constant table if we want to sort by priority
                    $direction = current($srt);
                    if (str_contains($direction, '1') || str_contains($direction, '9')) { // sort by priority
                        if (!($constgroup = $field->getConstantGroup())) {
                            // no constant group defined - can't assign priority
                            continue;
                        }

                        $tbl = 'o' . $this->tbl_count++;
                        // fill arrays to be able to construct select command
                        $this->select_tabs[] = "LEFT JOIN constant as $tbl
                                      ON ($tbl.value=" . $this->sortable[$fid] . ".text
                                      AND ($tbl.group_id='$constgroup'
                                      OR $tbl.group_id is NULL))";
                        // mark this field as sortable (store without apostrofs)

                        // fill arrays according to this sort specification
                        $fieldId      = $tbl . ".pri";
                        $this->select_order .= $this->delim . $fieldId;
                        if (str_contains($direction, '9')) {
                            $this->select_order .= " DESC";
                        }
                    } else {                                                   // sort by value
                        $store = $field->storageColumn();
                        // fill arrays according to this sort specification
                        $fieldId      = $this->sortable[$fid] . ".$store";
                        $this->select_order .= $this->delim . $fieldId;
                        if (stripos(current($srt), 'd') !== false) {
                            $this->select_order .= " DESC";
                        }
                    }
                }
                $this->delim = ',';
                if ($srt['limit']) {
                    // select_distinct added in order we can group by multiple value fields
                    // (items are shown more times)
                    $this->select_distinct    .= ", $fieldId as s$sort_no";
                    $this->select_limit_field = ['field' => "s$sort_no", 'limit' => $srt['limit']];
                }
            }
        }

        // sort in order of zids as last sort order
        // good for preservation of sortorder (now works also with grouping in views)
        if (!is_null($restrict_zids)) {
            if ($restrict_zids->use_short_ids()) {
                $ord_field = 'short_id';
                $ord_ids   = implode(",", $restrict_zids->shortids());
            } else {
                $ord_field = 'id';
                $ord_ids   = implode(",", array_map('xpack_id', $restrict_zids->longids()));
            }
            if ($ord_ids) { // not false, null, empty array
                $this->select_order .= "$this->delim field(item.$ord_field,$ord_ids)";
            }
        }
    }

    public function constructSQL(?zids $restrict_zids, $type, $limit, $slices, $slice): string
    {
        [$select_tabs, $select_conds, $distinct] = $this->semijoined($limit);

        AA::$debug & 2 && AA::$dbg->log("QueryZids:slice_id=", implode('-', $slices), "  select_tabs=", $select_tabs, "  select_conds=", $select_conds, "  select_order=", $this->select_order);

        // construct query --------------------------
        $SQL = "SELECT {$distinct}item.id as itemid $this->select_distinct FROM item ";
        if ($select_tabs) {
            $SQL .= ' ' . implode(' ', $select_tabs);
        }

        $SQL .= ' WHERE ';                                         // slice ----------

        if (!empty($slices)) {
            $slices_SQL = implode(",", array_map("xpack_id", $slices));
            $SQL        .= 'item.slice_id' . ((count($slices) === 1) ? " = $slices_SQL AND "
                    : " IN ($slices_SQL) AND ");
        }

        if (!is_null($restrict_zids)) {
            $SQL .= " " . $restrict_zids->sqlin() . " AND ";
        } elseif (!$slices_SQL) {
            // slice(s) or $restrict_zids MUST be specified (in order we can get answer in limited time)
            return '';
        }

        if (!$slice && $slices) {
            $slice = AA_Slice::getOwnModule(reset($slices));
        }

        $SQL .= $this->binCondition($type, $slice);

        if ($select_conds) {     // conditions -----
            $SQL .= " AND (" . implode(") AND (", $select_conds) . ") ";
        }

        if ($this->select_order) {                                // order ----------
            $SQL .= " ORDER BY $this->select_order";
            //        if (defined("DB_COLLATION") AND (strpos($this->select_order, '.text') !== false)) {
            //            $SQL .= " COLLATE ". DB_COLLATION;
            //        }
        }

        if ($limit > 0) {
            $SQL .= ' LIMIT ' . $limit;
        }

        // add comment to the SQL command (for debug purposes)
        $SQL .= $this->getSQLcomment($slices);

        // @todo - replace LEFT JOIN with INNER JOIN for conditions where possible (for speedup)
        // if ($_GET['dd']>70) {
        //     $SQL = str_replace('LEFT JOIN', 'INNER JOIN', $SQL);
        // }
        return $SQL;
    }

    /** Why the first rows would cost as much as the whole list, '' when they do not: a join left beside the
     *  subqueries (semijoined()) keeps DISTINCT, and a group limit needs all the rows. */
    public function topRefused(): string
    {
        return match (true) {
            (bool) $this->select_limit_field                           => 'a group limit in the query',
            (bool) array_diff_key($this->select_tabs, $this->semijoins) => 'a join in the query',
            default                                                    => '',
        };
    }

    /** The bins part of WHERE, built once for all the SQLs of the helper: it holds the time rounded up to a step,
     *  and the slice's nocheck settings may be expressions - two SQLs of one listing must select the same items. */
    private function binCondition($type, ?AA_Slice $slice): string
    {
        if (!isset($this->bin_conditions[$type])) {
            /** @todo deal with no slice id for restrict_zids without conds */
            $this->ignore_expiry_date = ($slice && $slice->noCheckExpired($this->ignore_expiry_date));
            $ignore_publish_date      = ($slice && $slice->noCheckPending());

            // not this way - HM 2023:
            // // $ignore_expiry_date  = $ignore_expiry_date  AND $slice AND $slice->isExpiredContentAllowed();  // expiry date is not so strict (we historically used it before allowing pending items - for archives, old events, ...)
            // $ignore_publish_date = $ignore_publish_date AND $slice AND $slice->isPendingContentAllowed();

            $this->bin_conditions[$type] = CreateBinCondition($type, 'item', $this->ignore_expiry_date, $ignore_publish_date);
        }
        return $this->bin_conditions[$type];
    }

    /** add comment to the SQL command (for debug purposes)
     * @param $slices
     *
     * @return string
     */
    public function getSQLcomment($slices): string
    {
        $SQL_comment = " -- AA slice: " . implode('-', $slices);
        if ($GLOBALS['slice_info']) {
            $SQL_comment .= ", slice_name: " . $GLOBALS['slice_info']['name'];
        }
        if ($GLOBALS['vid']) {
            $SQL_comment .= ", vid: " . $GLOBALS['vid'];
        }
        if ($GLOBALS['view_info']) {
            $SQL_comment .= ", view_name: " . $GLOBALS['view_info']['name'];
        }
        return str_replace(["\n", "\r"], ' ', $SQL_comment);
    }

    /**
     * @param  string           $SQL
     * @param  bool       $neverAllItems
     *
     * @return zids
     */
    public function getZids(string $SQL, bool $neverAllItems): zids
    {
        AA::$debug & 2 && AA::$dbg->log("QueryZids: SQL: $SQL");

        // if neverAllItems is set, return empty set if no conds[] are used
        $ret = GetZidsFromSQL($SQL, 'p', empty($this->select_conds) && $neverAllItems, $this->select_limit_field);

        AA::$debug & 2 && AA::$dbg->log("QueryZids: result:", $ret);
        return $ret;
    }
}

/** QueryConstantZIDs function
 *  Finds constant ZIDs for constants to be shown in a slice / view
 *
 * @param  string  $group_id  constant group to search in
 * @param  array   $conds     search conditions {see QueryZids, FAQ}
 * @param  null    $sort      sort fields       {see QueryZids, FAQ}
 * @param  null    $restrict_zids
 *                            Use it if you want to choose only from a set of constants
 * @param  string  $defaultCondsOperator
 *                            replaces the default "RLIKE" for conditions with no operator set
 * @param  int     $limit     limit the number of results
 *
 * @global int    $QueryIDsCount (out) is set to the count of IDs returned
 * @return zids object with a list of the ids that match the query.
 *
 *   Parameter format example - {see QueryZids, FAQ}
 *   Fields definition - {see include/constants.php}
 */
function QueryConstantZIDs($group_id, $conds, $sort = null, $restrict_zids = null, $defaultCondsOperator = "RLIKE", int $limit = 0): zids
{
    if (!trim($group_id)) {
        return new zids();
    }

    // set default sortorder for constants if sortorder is not set
    if (!is_array($sort) || count($sort) < 1) {
        $sort[] = ['const_priority' => 'a'];
        $sort[] = ['const_name' => 'a'];
    }
    // for backward compatibily rename value to const_value ... (used in old views)
    if (key($sort[0]) === 'value') {
        $sort[0] = ['const_value' => $sort[0]['value']];
    }
    if (key($sort[0]) === 'name') {
        $sort[0] = ['const_name' => $sort[0]['name']];
    }
    if (key($sort[0]) === 'pri') {
        $sort[0] = ['const_priority' => $sort[0]['pri']];
    }
    // for older database structure, where conds is just 16 characters long
    if (key($sort[0]) === 'const_descriptio') {
        $sort[0] = ['const_description' => $sort[0]['const_descriptio']];
    }

    AA::$debug & 2 && AA::$dbg->log("<br>Conds:", $conds, "<br>--<br>Sort:", $sort, "<br>--");

    // parse conditions and sort order ----------------------------------
    $where_sql    = MakeSQLConditions(GetConstantFields(), $conds, $defaultCondsOperator, $foo);
    $order_by_sql = MakeSQLOrderBy(GetConstantFields(), $sort, $foo);

    // construct query --------------------------
    $SQL = 'SELECT DISTINCT constant.short_id FROM constant ' . DB_AA::makeWhere([['group_id', (string) $group_id]]) . ' ';
    $SQL .= $where_sql . $order_by_sql;

    if (is_object($restrict_zids)) {
        if ($restrict_zids->isEmpty()) {
            return new zids(); // restrict_zids defined but empty - no result
        }
        $SQL .= ' AND ' . $restrict_zids->sqlin();
    }

    if ($limit > 0) {
        $SQL .= ' LIMIT ' . $limit;
    }

    // get result --------------------------
    // constants are a lookup table - cache the ids, not the zids object: callers
    // mutate what they get (itemview::get_output() rebuilds it for random weight)
    $ids = AA::Contentcache()->get_result('GetConstantZidsFromDb', [$SQL]);
    $GLOBALS['QueryIDsCount'] = count($ids);   // normally set by GetZidsFromSQL(), which we skip on a cache hit
    return new zids($ids, 's');
}

/** Reads the ids for QueryConstantZIDs() - separate function, so the result can be cached */
function GetConstantZidsFromDb(string $SQL): array
{
    return GetZidsFromSQL($SQL, 's')->shortids();
}

// -------------------------------------------------------------------------------------------

/** QueryDiscIDs function
 * Purpose:  Finds discussion items IDs to be shown by the aa/discussion.php script
 * @param $slice_id
 * @param $conds
 * @param $sort
 * @param $slices
 * @return array|void
 */

function QueryDiscIDs($slice_id, $conds, $sort, $slices)
{
    // parameter format example:
    // conds[0][discussion][subject] = 1;   // discussion fields are preceded by [discussion]
    // sort[0][category........]='a';    // order items by category ascending

    if (!$slice_id && !$slices) {
        return;
    }

    $fields = [
        "date",
        "subject",
        "author",
        "e_mail",
        "body",
        "state",
        "flag",
        "url_address",
        "url_description",
        "remote_addr",
        "free1",
        "free2",
    ];

    AA::$debug & 2 && AA::$dbg->log("QueryDiscIDs - start:<br>Conds=", $conds, "<br>Sort=", $sort, "<br>Slices=", implode('-', $slices));

    // parse conditions ----------------------------------
    if (is_array($conds)) {
        $tbl_count = 0;
        foreach ($conds as $cond) {
            if (!is_array($cond) || !$cond['discussion'] || !$cond['operator'] || $cond['value'] == "") {
                continue;             // bad condition - ignore
            }

            // fill arrays according to this condition
            foreach ($cond as $fid => $vv) {
                if ($fid === 'discussion') {
                    unset($select_cond);
                    foreach ($vv as $fid2 => $foo) {
                        if (in_array($fid2, $fields) && $cond['value'] > "") {
                            $select_cond[] = (new AA_Dbcondition('discussion', $fid2, $cond['operator'], $cond['value']))->getWhereExp();
                        }
                    }
                    if (is_array($select_cond)) {
                        $select_conds[] = implode(" OR ", $select_cond);
                    }
                }
            }
        }
    }
    /*
      // parse sort order ----------------------------
      if ( !(isset($sort) AND is_array($sort)))
        $select_order = 'item.publish_date DESC';   // default item order
      else {
        foreach ( as $sort) {
        $delim='';
        foreach ($sort as  $srt) {
        $fid = key($srt);
          if ( !$fields[$fid] )  // bad field_id - skip
              continue;

          if ( $fields[$fid]['in_item_tbl'] ) {   // field is stored in table 'item'
            $select_order .= $delim . 'item.' . $fields[$fid]['in_item_tbl'];
            if ( stristr(current( $srt ), 'd'))
              $select_order .= " DESC";
            $delim=',';
          } else {
            if ( !$sortable[ $fid ] ) {           // this field is not joined, yet
              $tbl = 'c'.$tbl_count++;
              // fill arrays to be able construce select command
              $select_tabs[] = "LEFT JOIN content as $tbl
                                       ON ($tbl.item_id=item.id
                                       AND ($tbl.field_id='$fid' OR $tbl.field_id is NULL))";
                            // mark this field as sortable (store without apostrofs)
              $sortable[$fid] = $tbl;
            }

            $store = ($fields[$fid]['text_stored'] ? "text" : "number");
            // fill arrays according to this sort specification
            $select_order .= $delim .$sortable[$fid]. ".$store";
            if ( stristr(current( $srt ), 'd'))
              $select_order .= " DESC";
            $delim=',';
          }
        }
      }
    */

    // construct query --------------------------
    $SQL = "SELECT discussion.id as id
            FROM discussion INNER JOIN item ON item.id = discussion.item_id
            WHERE ";

    if (is_array($slices) && count($slices)) {
        $slices_SQL = implode(",", array_map("xpack_id", $slices));
        $SQL        .= ' item.slice_id' . ((count($slices) === 1) ? " = $slices_SQL AND "
                : " IN ($slices_SQL) AND ");
    } elseif ($slice_id) {
        $SQL .= " item.slice_id=" . xpack_id($slice_id);
    }

    if (isset($select_conds) && is_array($select_conds)) {    // conditions -----
        $SQL .= " AND (" . implode(") AND (", $select_conds) . ") ";
    }

    if (isset($select_order)) {                               // order ----------
        $SQL .= " ORDER BY $select_order";
    }

    // get result --------------------------
    return array_map('unpack_id', DB_AA::select('id', $SQL));
}
