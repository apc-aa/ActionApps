<?php

/**
 * Class ItemContent.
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
 * @package   UserInput
 * @version   $Id$
 * @author    Jakub Adamek, Econnect
 * @license   http://opensource.org/licenses/gpl-license.php GNU Public License
 * @copyright Copyright (c) 2002-3 Association for Progressive Communications
 * @link      https://www.apc.org/ APC
 *
*/

use AA\IO\DB\DB_AA;
use AA\Later\ComputedfieldsUpdater;
use AA\Util\ArrTrait;
use AA\Util\Langs;
use AA\Util\ChangeProposal;
use AA\Util\ChangesMonitor;
use AA\Util\LastErrTrait;

require_once __DIR__ . "/locsess.php";    // DB_AA object definition
require_once __DIR__ . "/feeding.php";
require_once __DIR__ . "/itemfunc.php";

/**
 * AA_Value - Holds information about one value - could be multiple,
 *            could contain flags...
 *          - the values are always plain (= no quoting, no htmlspecialchars...)
 */
class AA_Value implements IteratorAggregate, ArrayAccess, Countable
{
    use ArrTrait;

    /** you can use MAX_INDEX numerical values for multivalues - bigger indexes are used for language translations */
    public const MAX_INDEX = 1000000;

    /** array of the values */
    protected array $arr = [];

    /** holds the flag - common for all the values */
    private int $flag;

    /** AA_Value function
     * @param $value
     * @param null|int $flag  FLAG_HTML | FLAG_FEED | FLAG_FREEZE | FLAG_OFFLINE | FLAG_UPDATE | FLAG_TEXT_STORED
     * for multilingual you can use: new AA_Value([AA\Util\AA_Langs::getLangName2Num($translations[0]) => $text], $html_flag));
     */
    public function __construct($value = null, $flag = null)
    {
        $this->clear()->addValue($value);
        $first = is_array($value) ? reset($value) : null;   // a translation-only value has no index 0
        $this->setFlag(!is_null($flag) ? $flag : (is_array($first) ? ($first['flag'] ?? 0) : 0));
    }

    /** For creating value from any value
     *  Called as
     *     AA_Value::factory($val);
     * @param $val
     * @return AA_Value
     */
    public static function factory($val): AA_Value
    {
        if (is_object($val)) {
            if (strtolower(get_class($val)) === 'aa_value') {
                return $val;
            }
            // we use serialized values for objects.
            // The idea is, that it is in fact the same as with timestamp for date - it is just inner value,
            // which is hardly ever shown to user as is. The same with objects here.
            return new AA_Value(serialize($val));   // maybe we can set some flag for serialized values
        }
        return new AA_Value($val);
    }

    /** Static for creating value from string of JSON (for Arrays)
     *  Called as
     *     AA_Value::factoryFromJson($val);
     */
    public static function factoryFromJson(?string $json): AA_Value
    {
        $aav = new AA_Value();
        if (is_null($json) || $json === '') {
            return $aav;
        }
        if ($json[0] === '[' && !is_null($arr = json_decode($json, true))) {
            $aav->setValues(array_values($arr));
        } else {
            $aav->setValues($json);
        }
        return $aav;
    }

    /** for creating value from array[][value]
     *  Called as
     *     AA_Value::factoryFromContent($arr);
     */
    public static function factoryFromContent($arr): AA_Value
    {
        $aav = new AA_Value();
        // preserves keys - necessary for translated values
        foreach ($arr as $key => $val) {
            $aav->arr[(int) $key] = $val['value'];
        }
        $first = reset($arr);
        return $aav->setFlag($first['flag'] ?? 0);
    }


    /** Returns the value for a field. If it is a multi-value field, this is the first value.
     *
     * @param  int  $i
     *
     */
    public function getValue($i = 0)
    {
        return $this->arr[$i] ?? null;
    }

    /**
     *  @returns array - the simple array of values
     */
    public function getValues(): array
    {
        return $this->arr;
    }

    /** Returns the value for a field. If it is a multi-value field, this is the first value. */
    public function getFlag(): int
    {
        return $this->flag;
    }

    /** get 1 - HTML | 0 - plain ...  */
    public function getFormatter(): int
    {
        return $this->flag & AA_Formatters::STANDARD_FORMATTERS;
    }

    /** converts plain text values to HTML */
    public function reformatToHtml(): static
    {
        if (!($this->flag & AA_Formatters::RAW)) {
            $this->flag |= AA_Formatters::RAW;
            array_walk($this->arr, static fn(&$v) => $v = StrExp('text2html', [$v]));
        }
        return $this;
    }

    /** @return true, if the value do not contain any data */
    public function isEmpty(): bool
    {
        return count($this->arr) < 1;
    }

    /** Add Value
     *  $ic->setAaValue('headline........', new AA_Value([AA\Util\AA_Langs::getLangName2Num($translations[0]) => $text], $html_flag));
     */
    public function addValue($value): static
    {
        if (is_array($value)) {
            // normal array(val1, val2, ...) used or used AA array used
            // in AA_ItemContent - [0]['value'] = ..
            //                         ['flag']  = ..
            //                     [1]['value'] = ..
            foreach ($value as $key => $val) {
                // find undefined key - we need this way it for multilingual fields
                $key = (int) $key;
                while (array_key_exists($key, $this->arr)) {
                    $key++;
                }
                $this->arr[$key] = is_array($val) ? $val['value'] : (is_object($val) ? serialize($val) : $val);
                // @todo check, if $val->getSomething is callable
            }
        } elseif (!is_null($value)) {
            $this->arr[] = $value;
        }
        return $this->removeDuplicates();
    }

    /** Add one string value possibly with language
     *  If the value is set, it is added as multivalue
     */
    public function addStringValue(string $val, string $lang = ''): static
    {
        if ($val !== '') {
            $index = Langs::getLangName2Num($lang);
            while (isset($this->arr[$index])) {
                $index++;
            }
            $this->arr[$index] = $val;
        }
        return $this;
    }

    /** Set $value - value is normal (numeric) array or string value */
    public function setValues($value): static
    {
        $this->arr = is_array($value) ? $value : (is_null($value) ? [] : [$value]);
        return $this;
    }

    /** Set the flag (for all the values the flag is common at this time) */
    public function setFlag($flag): static
    {
        $this->flag = (int) $flag;
        return $this;
    }


    public function containValue(string $txt): bool
    {
        return in_array($txt, $this->arr);
    }

    /** Remove Value */
    public function removeValues(array $remove): static
    {
        $this->arr = array_diff($this->arr, $remove);
        return $this;
    }

    /** clear function  */
    public function clear(): static
    {
        $this->arr  = [];
        $this->flag = 0;
        return $this;
    }

    /** Replaces the strings in all values
     * @param string|array $search
     * @param string|array $replace
     * @return AA_Value
     */
    public function replaceInValues($search, $replace): static
    {
        array_walk($this->arr, static function (&$v) use ($search, $replace) {
            $v = str_replace($search, $replace, $v);
        });
        return $this;
    }

    /** Makes sure the value contains all the translations.
     *  It also converts untranslated values to default language (then user switched to translated field, for example)
     * @param string[] $translations
     * @return AA_Value
     */
    public function fixTranslations(array $translations): static
    {
        if ($translations) {
            $maxindex = 0;
            foreach ($this->arr as $k => $v) {
                if (strlen($v)) { // do not add index for all empty values
                    $maxindex = max($maxindex, $k % self::MAX_INDEX);
                }
            }

            $first = true;
            $newval = [];
            foreach ($translations as $lang) {
                $lang_id = Langs::getLangName2Num($lang);  // converts two letter lang code into number used for translation fields (cz -> 78000000, en -> 118000000, ...)
                for ($i = 0; $i <= $maxindex; $i++) {
                    $value = $this->arr[$lang_id + $i] ?? '';
                    if (!strlen($value) && $first && isset($this->arr[$i])) {
                        // if the translation is not set try to use standard value (possibly filled before we set the translations for the field)
                        $value = $this->arr[$i];
                    }
                    $newval[$lang_id + $i] = $value;
                }
                $first = false;
            }
            $this->arr = $newval;
        }
        return $this;
    }

    /** Remove duplicate values from the array */
    public function removeDuplicates(): static
    {
        reset($this->arr);
        if (key($this->arr) < self::MAX_INDEX) {  // do not remove for multilingual
            $this->arr = array_values(array_unique($this->arr));
        }
        return $this;
    }

    /** getArray function
     * @return array - clasic $content value array - [0]['value'] = ..
     *                                                   ['flag']  = ..
     *                                                [1]['value'] = ..
     *          the values are not quoted, ...
     *  Mainly for backward compatibility with old - array approach
     */
    public function getArray(): array
    {
        $ret = [];
        foreach ($this->arr as $k => $v) {
            $ret[(int) $k] = ['value' => $v, 'flag' => $this->flag];
        }
        return $ret;
    }

    // ArrayAccess, Countable and IteratorAggregate interface implementation is in ArrTrait --------------------------
}

/** Class holds any data (AA_Values)
 *  Universal data structure interface - it could hold item data as well as
 *  data from the form
 */
class AA_Content implements Iterator, ArrayAccess, Countable
{
    protected $content      = [];
    protected $id_field     = 'aa_id';
    protected $owner_field  = 'aa_owner';

    /** unalias the text using content of this AA_Content/ItemContent and possibly aliases of the slice */
    public function unalias($text): string
    {
        // we count with the fact, that if $this is ItemContent, then alias {headline} is not considered as field,
        // but for AA_Content it could be (if headline is the key in content arr)
        $item = GetItemFromContent($this);
        return is_null($item) ? '' : $item->unalias($text);
    }

    /**
     * @param $field_id
     * @return bool
     */
    public function isSet($field_id): bool
    {
        return is_array($this->content[$field_id] ?? null);
    }

    /**
     * for stringexpand - in ItemContent it return all possible fields, not only the set
     * @param $field_id
     * @return bool
     */
    public function isField($field_id): bool
    {
        return $this->isSet($field_id);
    }

    /** setAaValue function
     *  Special function - fills field from AA_Value object
     * @param $field_id string
     * @param $value AA_Value
     */
    public function setAaValue($field_id, $value): static
    {
        if (is_object($value)) {
            // we expect AA_Value object here
            $this->content[$field_id] = $value->getArray();
        }
        return $this;
    }

    /** set object id based on id_field setting for this content */
    public function setId($id): static
    {
        return $this->setAaValue($this->id_field, new AA_Value($id));
    }

    /** set object id based on id_field setting for this content */
    public function setOwnerId($id): static
    {
        return $this->setAaValue($this->owner_field, new AA_Value($id));
    }

    /** setFromCSVArray function
     *  Set the content with CSV data
     * @param $csvRec     []
     * @param $fieldNames []
     */
    public function setFromCSVArray($csvRec, $fieldNames): static
    {
        $i = 0;
        foreach ($fieldNames as $k => $foo) {
            $this->content[$k][0]['value'] = $csvRec[$i++];
        }
        return $this;
    }

    /** set object id based on id_field setting for this content */
    public function addValue($field_id, $value): static
    {
        $this->content[$field_id][] = ['value' => $value, 'flag' => 0];
        return $this;
    }

    /** setFromArray function
     * @param array $content4id
     * @return AA_Content
     */
    public function setFromArray(array $content4id): static
    {
        $this->content = $content4id;
        return $this;
    }

    /**
     * @param string $id_field
     * @return AA_Content
     */
    public function setIdField(string $id_field): static
    {
        $this->id_field = $id_field;
        return $this;
    }

    /** get object id based on id_field setting for this content */
    public function getId(): false|string
    {
        return $this->getValue($this->id_field);
    }

    /** get owner id based on id_field setting for this content */
    public function getOwnerId(): false|string
    {
        return $this->getValue($this->owner_field);
    }

    /**  */
    public function getName(): false|string
    {
        return $this->getValue('aa_name');
    }

    /** returns the identification of the content type
     *  (created for InfWidget in order we can use GetItemFromContent)
     * @return string
     */
    public function getType(): string
    {
        return $this->getValue('aa_type') ?: 'item';
    }

    /** get list of fields */
    public function getFields(): array
    {
        return array_keys($this->content);
    }

    /** getAaValue function
     *  Returns the AA_Value object for a field
     * @param $field_id
     * @return AA_Value
     */
    public function getAaValue($field_id): AA_Value
    {
        return isset($this->content[$field_id]) ? AA_Value::factoryFromContent($this->content[$field_id]) : new AA_Value();
    }

    /** is the field marked as Multilingual_
     * @param string $field_id ISD of the field
     * @return bool
     */
    public function isMultilingual($field_id): bool
    {
        return is_array($a = $this->content[$field_id]) && (key($a) >= AA_Value::MAX_INDEX);
    }

    /** count internal index for n-th value taking into account the multilingual fields
     * @param string $field_id
     * @param int $idx
     */
    protected function getIndex($field_id, $idx = 0): int|false
    {
        if (!is_array($a = $this->content[$field_id] ?? null)) {
            return false;
        }
        if (isset($a[$idx])) {
            return $idx;
        }
        // the same test as in isMultilingual($field_id) above;
        if ($idx < AA_Value::MAX_INDEX && key($a) >= AA_Value::MAX_INDEX) {
            if (array_key_exists($index = AA::$langnum[0] + $idx, $a)) {      // old - slower strlen($a[$index = AA::$langnum[0]+$idx]['value'])
                return $index;
            }
            if (array_key_exists($index = $this->_getDefaultLangNum() + $idx, $a)) { // strlen($a[$index = $this->_getDefaultLangNum()+$idx]['value'])) {
                return $index;
            }
        }
        return false;
        //return ( is_array($a = $this->content[$field_id]) ? $a[$idx]['value'] : false );
    }

    /** getValue function
     *  Returns the value for a field. If it is a multi-value
     *   field, this is the first value.
     * @param string $field_id
     * @param int    $idx
     * @return string | false
     */
    public function getValue($field_id, $idx = 0)
    {
        return (($index = $this->getIndex($field_id, $idx)) === false) ? false : $this->content[$field_id][$index]['value'];
    }

    /** setValue function
     * @param string $field_id
     * @param string $val
     * @param int    $idx
     */
    public function setValue($field_id, $val, $idx = 0): static
    {
        $this->content[$field_id][$idx]['value'] = $val;
        return $this;
    }

    private function _getDefaultLangNum()
    {
        static $def_lang_num = '';
        if ($def_lang_num) {
            return $def_lang_num;
        }
        $def_lang = '';
        if (AA::$site_id) {
            $def_lang = AA_Module_Site::getModule(AA::$site_id)->getDefaultLang();
        } else {
            $def_lang = AA_Module::getModule($this->getOwnerId())->getDefaultLang() ?: strtolower(substr(DEFAULT_LANG_INCLUDE, 0, 2));      // actual language - two letter shortcut cz / es / en
        }
        return ($def_lang_num = Langs::getLangName2Num($def_lang)); // array of preferred languages in priority order.
    }

    public function getFlag($field_id): int
    {
        return is_array($this->content[$field_id]) ? (int) reset($this->content[$field_id])['flag'] : 0;
    }

    /** getValues - low level - function
     *  use just for low level manipulations
     * @param string $field_id
     * @return array
     * @deprecated
     */
    public function getValues($field_id): array
    {
        return is_array($a = $this->content[$field_id]) ? $a : [] ;
    }

    /** getValuesArray function
     * @param $field_id
     * @return array
     */
    public function getValuesArray($field_id): array
    {
        return empty($this->content[$field_id]) ? [] : array_column($this->content[$field_id], 'value');
    }

    /** use mainly for reporting
     * @return array
     */
    public function getAllAsArray(): array
    {
        $ret = [];
        foreach ($this->content as $fid => $val) {
            $ret[$fid] = array_column($val, 'value');
        }
        return $ret;
    }

    /** use mainly for table data save
     * @return array
     */
    public function getAllAsScalar(?string $delimiter = null): array
    {
        $ret = [];
        if (is_null($delimiter)) {
            foreach ($this->content as $fid => $val) {
                $ret[$fid] = array_column($val, 'value')[0];
            }
        } else {
            foreach ($this->content as $fid => $val) {
                $ret[$fid] = implode($delimiter, array_column($val, 'value'));
            }
        }
        return $ret;
    }

    /** computes difference between two AA_Contents
     * @param AA_Content $object2compare
     * @param array      $ignore
     * @return ChangeProposal[]
     */
    public function diff($object2compare, array $ignore = []): array
    {
        $changes = [];
        $item_id = $this->getId();
        foreach ($this->content as $fid => $a) {
            if (in_array($fid, $ignore)) {
                continue;
            }
            $b = $object2compare->getValuesArray($fid);
            if ($this->getValuesArray($fid) !== $b) {
                $changes[] = new ChangeProposal($item_id, $fid, $b);
            }
        }
        // search for values not present in current object
        $b_fields = $object2compare->getFields();
        foreach ($b_fields as $fid) {
            if (empty($this->content[$fid]) && !in_array($fid, $ignore)) {
                $changes[] = new ChangeProposal($item_id, $fid, $object2compare->getValuesArray($fid));
            }
        }
        return $changes;
    }

    /** @return array - Abstract Data Structure of current object
     *  @deprecated - for backward compatibility (used in AA_Object getContent)
     */
    public function getContent(): array
    {
        return $this->content;
    }

    /** Special function for specific usage in storeItem with update_filled
     *  Removes all fields, which do not have value
     */
    public function removeEmptyFields(): void
    {
        $this->content = array_filter($this->content, fn($fid) => array_filter(array_map('trim', $this->getValuesArray($fid)), 'strlen'), ARRAY_FILTER_USE_KEY);
    }

    /** Just helper function for storing data from database to AA_Content
     *  Counterpart of deprecated StoreTable2Content()
     * @param $SQL
     * @param $prefix
     * @param $id_field
     * @param array|null $where - conditions as for DB_AA::select()
     * @return AA_Content[]
     */
    public static function StoreTable2AaContent($SQL, $prefix, $id_field, ?array $where = null): array
    {
        $ret = [];
        $content = [];
        StoreTable2Content($content, $SQL, $prefix, $id_field, $where);
        foreach ($content as $id => $arr) {
            $ret[$id] = (new AA_Content())->setFromArray($arr)->setIdField($id_field);
        }
        return $ret;
    }

    /** Show the item in one row of table  */
    /*function __toString(): string {
        $tab = [];
        foreach ($this->content as $fid => $v) {
            $val = array_column($v,'value');
            $tab[$fid] = (count($val) > 1) ? json_encode($val) : reset($val);
        }
        return GetHtmlTable([$tab],'key');
    }
    */

    /** showAsRowInTable function
     *  Show the item in one row in a table according to the order specified
     *  by slice fields $slf
     * @param $slf
     * @param $tr_att
     */
    public function showAsRowInTable($slf, $tr_att = ""): void
    {
        echo "<tr " . $tr_att . " >";
        foreach ($slf as $k => $foo) {
            if (!($v = $this->content[$k])) {
                echo "<td></td>";
            } else {
                echo "<td>";
                unset($s);
                foreach ($v as $v2) {
                    $v2['value'] = stripslashes($v2['value']);
                    $s[]         = $v2['html'] ? $v2['value'] : safe($v2['value']);
                }
                if (count($s) === 1) {
                    echo $s[0];
                } else {
                    echo "[ " . implode(", ", $s) . " ]";
                }
                echo "</td>";
            }
        }
        echo "</tr>";
    }

    /** Iterator interface */
    public function rewind(): void
    {
        reset($this->content);
    }
    public function current(): AA_Value
    {
        return $this->getAaValue(key($this->content));
    }
    public function key(): mixed
    {
        return key($this->content);
    }
    public function next(): void
    {
        next($this->content);
    }
    public function valid(): bool
    {
        return (current($this->content) !== false);
    }

    /** Countable interface - Returns number of values  */
    public function count(): int
    {
        return count($this->content);
    }

    /** ArrayAccess interface */
    public function offsetSet($offset, $value): void
    {
        $this->setAaValue($offset, $value);
    }
    public function offsetExists($offset): bool
    {
        return is_array($this->content[$offset]);
    }
    public function offsetUnset($offset): void
    {
        unset($this->content[$offset]);
    }
    public function offsetGet($offset): ?AA_Value
    {
        return is_array($this->content[$offset]) ? $this->getAaValue($offset) : null;
    }
}

const ITEMCONTENT_ERROR_BAD_PARAM   = 200;
const ITEMCONTENT_ERROR_DUPLICATE   = 201;
const ITEMCONTENT_ERROR_NO_ID       = 202;
const ITEMCONTENT_ERROR_NO_SLICE_ID = 203;
const ITEMCONTENT_ERROR_NO_PERM     = 204;
const ITEMCONTENT_ERROR_INVALID     = 205;

/**
 *  ItemContent class is an abstract data structure, used mostly for storing
 *  an item. The item can contain many fields, and each field contains 1..n
 *  value including the value attribute (now attribute may be only html flag).
 */

/** Stores all info about an item. Uses both info from the <em>item</em> and
 *   <em>content</em> tables.
 *
 *   Gives convenient access to the things previously stored in the
 *   array $content4id.
 */
class ItemContent extends AA_Content
{
    use LastErrTrait;

    public const FLAG_JUST_STORE = [false, false, false, false];

    /** ItemContent function
     *  Constructor which takes content for ID or item_id (unpacked).
     * @param $content4id  array|string|AA_Content - array, object or item id
     */
    public function __construct($content4id = "")
    {
        if ($content4id) {
            if (is_array($content4id)) {
                $this->setFromArray($content4id);
            } elseif (is_object($content4id) && in_array(get_class_name($content4id), ['AA_Content','AA_Item','ItemContent'])) {
                $this->content = $content4id->getContent();
            } else {
                $this->setByItemID($content4id);  // zids or string id
            }
        }
    }

    /**
     *  Returns true, if the passed field id looks like field id
     * @param $field_id
     * @todo - look directly into module, if the field is really field in specific slice/module
     * @todo - this function is not compatible to AA_Content->isField() - one of them should be renamed
     * @return bool
     */
    public function isField($field_id): bool
    {
        static $f_def;
        if (!isset($f_def)) {
            $f_def = array_flip(array_merge(GetLinkFields()->getFieldidsArray(), array_keys(GetCategoryFields()), array_keys(GetConstantFields())));
        }

        return AA_Field::isValidFieldId($field_id) || array_key_exists($field_id, $f_def);
    }

    /** setByItemID function
     * Set by item ID (zid or unpacked or short)
     * @param string|zids $item_id
     * @param bool        $ignore_reading_password
     * @param string[]    $fields2get only these fields (and the ids) - all when empty
     * @return bool
     */
    public function setByItemID($item_id, bool $ignore_reading_password = false, array $fields2get = []): bool
    {
        if (!$item_id) {
            return false;
        }
        $zid           = is_object($item_id) ? $item_id : new zids($item_id);
        $content       = GetItemContent($zid, false, $ignore_reading_password, $fields2get);
        $this->content = $content ? reset($content) : [];
        return true;
    }

    /** setFieldsFromForm function
     *  Functions tries to fill all the fields from the form. It do not add any
     *  item specific fields (like status_code), so it could be used also for
     *  dynamic "slice setting fields"
     *
     * @param  AA_Content|null  $oldcontent4id
     * @param  bool             $insert
     * @param  AA_Fields        $fields
     * @param  AA_Profile       $profile
     *
     * @return bool
     * @throws Exception
     */
    public function setFieldsFromForm(?AA_Content $oldcontent4id, bool $insert, AA_Fields $fields, AA_Profile $profile): bool
    {

        // check, if any data was send to the server (GET is not possible there, I think)
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            return false;
        }

        $aacontent4id = null; // modern input format - introduced with [rim]
        if ($_POST['aa'] || $_FILES['aa']) {
            $grabber = new AA\IO\Grabber\Form();
            $aacontent4id = $insert ? $grabber->getFirstItem() : ($oldcontent4id ? $grabber->getItemWithId($oldcontent4id->getId()) : null);
        }

        foreach ($fields as $pri_field_id => $field) {
            // to content array add just displayed fields (see ShowForm())
            if (!IsEditable($oldcontent4id ? $oldcontent4id->getFlag($pri_field_id) : 0, $field, $profile) && !$insert) {
                continue;
            }
            // the caller decides which item it stores and where - it checked the rights to that one; a posted
            // id would overwrite another item, also from a slice that only shows its id field
            if (in_array($pri_field_id, ['id..............', 'slice_id........'], true)) {
                continue;
            }

            if ($aacontent4id && $aacontent4id->isSet($pri_field_id)) {
                $this->content[$pri_field_id] = $aacontent4id->getValues($pri_field_id);
                continue;
            }
            // "if" makes no sense - the value is always returned
            if ($field_value = $field->readValueFromOldtypeForm($oldcontent4id, $insert)) {
                $this->content[$pri_field_id] = $field_value->getArray();
            }
        }
        return true;
    }

    /** Function tries to fill all the fields from the form. It do not add any
     *  item specific fields (like status_code), so it could be used also for
     *  dynamic "slice setting fields"
     *
     * @param  AA_Fields   $fields
     * @param  AA_Profile  $profile
     */
    protected function setFieldsFromProfile(AA_Fields $fields, AA_Profile $profile): void
    {
        foreach ($fields as $pri_field_id => $field) {
            // set default in case of insert & no value
            if (!$this->content[$pri_field_id]) {
                $default_val = $field->getDefault();
                if (! $default_val->isEmpty()) {
                    $this->content[$pri_field_id] = $default_val->getArray();
                }
            }
            // fill from profile - it is stronger, than default values
            if ($profile_value = $profile->getFormFieldValue($pri_field_id)) {
                $this->content[$pri_field_id] = $profile_value->getArray();
            }
        }
    }

    /** setFromForm function
     *  Fills content4id - values in content4id are NOT quoted (addslashes)
     *  (new version of previous GetContentFromForm() function)
     *
     * @param  AA_Slice          $slice
     * @param  string            $id  - item/slice id or empty if item insert
     * @param  AA_Content|null  $oldcontent4id
     * @param  bool              $insert
     * @param  bool              $slice_fields
     *
     * @return bool
     * @throws Exception
     */
    public function setFromForm($slice, $id, ?AA_Content $oldcontent4id = null, bool $insert = true, $slice_fields = false): bool
    {

        $fields  = $slice->getFields($slice_fields);
        $profile = AA_Profile::getProfile(AuthGetUid(), $slice->getId()); // current user settings

        if (!$this->setFieldsFromForm($oldcontent4id, $insert, $fields, $profile)) {
            return false;
        }

        // if there are predefined values in user profile, fill it.
        // Fill it only if $insert (new item). Otherwise, left there filled value
        if ($insert) {
            // apply Profile To Content
            $this->setFieldsFromProfile($fields, $profile);
        }

        // the status_code must be set in order we can use email_notify()
        // in StoreItem() function.
        if (!$insert && !$this->getStatusCode()) {
            $this->setValue('status_code.....', max(1, $oldcontent4id ? $oldcontent4id->getValue('status_code.....') : 1));
        }

        if (!$insert && $oldcontent4id) {
            $this->setValue('flags...........', $oldcontent4id->getValue('flags...........'));
        }

        // id of an item (for update)
        if (!$this->getItemID()) {
            $this->setItemID($id);    // grabbed from globals (sent by form (for update))
        }                             // it is posted as 'id' and not as standard 'v'.unpack_id('id..............')
        // from historical reasons. We probably change it in next versions - TODO
        $this->setSliceID($slice->getId());
        return true;
    }

    /** isEmpty function
     *
     */
    public function isEmpty(): bool
    {
        return !$this->content;
    }

    /** Without $bin returns true if the item is visible - not expired/trashed/pending/...
     *  You can specify bin AA_BIN_ACTIVE or AA_BIN_PENDING or AA_BIN_EXPIRED or AA_BIN_HOLDING
     *  or AA_BIN_TRASH or AA_BIN_ALL or its bitwise combination.
     *  getBin() is the single classifier - keep the answer here derived from it, never a second predicate.
     */
    public function isActive($bin = AA_BIN_ACTIVE): bool
    {
        return (bool) ($bin & $this->getBin());
    }

    /** Bin the item sits in: AA_BIN_ACTIVE | AA_BIN_EXPIRED | AA_BIN_PENDING | AA_BIN_HOLDING | AA_BIN_TRASH,
     *  or 0 for a status_code the bins do not cover (0 is the column default, so an item written without
     *  a status is in no bin at all - it must never show on the web).
     */
    public function getBin(): int
    {
        if (($status = $this->getStatusCode()) !== 1) {
            return match ($status) { 2 => AA_BIN_HOLDING, 3 => AA_BIN_TRASH, default => 0 };
        }
        $now     = now('step');
        $expired = $this->getExpiryDate()  <= $now;
        $pending = $this->getPublishDate() > $now;
        if (!$expired && !$pending) {
            return AA_BIN_ACTIVE;       // the common case - no slice lookup needed
        }
        // a slice may switch either check off; unknown slice = nothing switched off
        $slice = AA_Slice::getModule($this->getSliceID());
        if ($expired && !$slice?->isExpiredContentAllowed()) {
            return AA_BIN_EXPIRED;      // expired wins over pending, as in CreateBinCondition()
        }
        return ($pending && !$slice?->isPendingContentAllowed()) ? AA_BIN_PENDING : AA_BIN_ACTIVE;
    }

    /** matches function
     * @param $conditions
     */
    public function matches($conditions)
    {
        return $conditions->matches($this);
    }

    /** @return array of field ids
     */
    public function getFields(): array
    {
        return array_keys($this->content);
    }

    /** getItemID function
     * @return string longID
     */
    public function getItemID(): string
    {
        return strlen($id = $this->getValue('unpacked_id.....')) ? (string) $id : unpack_id($this->getValue('id..............'));
    }

    /** redefined AA_Content's function */
    public function getId(): string
    {
        return $this->getItemID();
    }

    /** redefined AA_Content's function */
    public function getOwnerId(): string
    {
        return $this->getSliceID();
    }

    /** getSliceID function
     */
    public function getSliceID(): string
    {
        return strlen($id = $this->getValue('u_slice_id......')) ? (string) $id : unpack_id($this->getValue('slice_id........'));
    }

    /** getStatusCode function
     */
    public function getStatusCode(): int
    {
        return (int) $this->getValue("status_code.....");
    }

    /** getPublishDate function
     */
    public function getPublishDate(): int
    {
        return (int) $this->getValue("publish_date....");
    }

    /** getExpiryDate function
     */
    public function getExpiryDate(): int
    {
        return (int) $this->getValue("expiry_date.....");
    }

    /** setItemID function
     * @param $value
     * @return bool
     */
    public function setItemID($value): bool
    {
        if (!is_long_id($value)) {
            $this->setValue('id..............', pack_id(0));
            $this->setValue('unpacked_id.....', 0);
            return false;
        }
        // we want to switch the default to unpacked_id, but id is still necessary (for field copy in complete4Insert...)
        $this->setValue('id..............', pack_id($value));
        $this->setValue('unpacked_id.....', $value);
        return true;
    }

    /** setSliceID function
     * @param $value
     */
    public function setSliceID($value): void
    {
        $this->setValue("slice_id........", pack_id($value));
    }

    /*------------------------ */

    /**
     * @param string $type  present|visible|all   validate just PRESENT fields in ItemContent (for update), The fields VISIBLE (displayed on inputform), ALL fields in the slice
     * @param string[] $ignore  fields not to check - e.g. hidden in the form by a display condition
     * @return array of non valid fields like: ['text............'=>[410,'Not filled']]
     */
    public function validateReport($type = 'present', array $ignore = []): array
    {
        $fields     = AA_Slice::getModule($this->getSliceID())->getFields();
        $ret        = [];

        foreach ($fields as $field_id => $field) {
            if (($type === 'visible' && !$field->getProperty('input_show')) || in_array($field_id, $ignore, true)) {
                continue;
            }
            if (($type === 'present' && !$this->isSet($field_id))) {
                continue;
            }
            $property    = $field->getAaProperty();
            if ($validreport = $property->validateDetailed($this)) {
                // if the inserter generates the content itself, it is not necessary to have it filled
                if ($validreport[0] === VALIDATE_ERROR_NOT_FILLED) {
                    if (AA_Inserter::factoryByField($field)->isContentSelfGenerated()) {
                        continue;
                    }
                    // item table fields like publish date should be OK if not displayed on standard inputform
                    if ($field->storageTable() === 'item' && !$field->getProperty('input_show')) {
                        continue;
                    }
                    if (str_starts_with($field->getProperty('input_show_func'), 'fil')) {
                        // special setting for file upload - there we solve the problem
                        // of required fileupload field, but which is empty at this moment
                        $varname = 'v' . unpack_id($field_id) . 'x';
                        // @todo check is_uploaded_file(). Use Files:: for it. Could be array() of files.
                        if (isset($_FILES[$varname]) && $_FILES[$varname]['tmp_name']) {  // old form of file upload
                            continue;
                        }
                    }
                }
                $ret[$field_id] = $validreport;
            }
        }
        return $ret;
    }

    /** The bin of a new item: the stricter of the one asked for (posted, a default) and the one the user may
     *  insert to. SC_NO_BIN - the user may not insert at all - is final, whatever number is asked for.
     */
    public static function statusForInsert(int $asked, int $allowed): int
    {
        return ($allowed === SC_NO_BIN) ? SC_NO_BIN : max(SC_ACTIVE, $asked, $allowed);
    }

    /** validates and fills content with default and hidden fields in order it could be stored into database
     *
     * @param  string  $validate  LOG | STRICT | QUIET
     *
     * @return bool
     */
    public function complete4Insert(string $validate = 'LOG'): bool
    {
        $slice_id = $this->getSliceID();
        $slice = AA_Slice::getModule($slice_id);
        if (!$slice) {
            self::lastErr(ITEMCONTENT_ERROR_NO_SLICE_ID, _m("No Slice Id specified"));  // set error code
            return false;
        }

        $invalid = $this->validateReport('all');
        if ($invalid) {
            switch ($validate) {
                case 'STRICT':
                    self::lastErr(ITEMCONTENT_ERROR_INVALID, implode("\n", array_map(static fn($fld, $err) => "[$fld] " . $err[0] . ": " . $err[1], array_keys($invalid), $invalid)));
                    return false;
                case 'LOG':
                    foreach ($invalid as $fld => $msg) {
                        AA_Log::write('M_FLDI_VLD', new AA_Logentry_Mf(['module' => $slice_id, 'field' => $fld]), new AA_Logentry_Mfv(['msg' => $msg[0] . ' - ' . $msg[1], 'uri' => document_uri(), 'referer' => $_SERVER['HTTP_REFERER'] ?? '']));
                    }
                    // drop to next case 'QUIET'
                    // no break
                case 'QUIET':
                    // nothing - continue
            }
        }

        // start from scratch with new content
        $new_content = new ItemContent();
        $fields      = $slice->getFields();
        $profile     = AA_Profile::getProfile(AuthGetUid(), $slice->getId()); // current user settings

        foreach ($fields as $field_id => $field) {
            $property = $field->getAaProperty();
            $new_content->setAaValue($field_id, $property->completeProperty4Insert($this, $profile));
        }

        // normalize - set id and well as unpacked_id
        $new_content->setItemID($this->getItemID());

        $status = self::statusForInsert($new_content->getStatusCode(), $slice->allowed_bin_4_user());
        $new_content->setValue('status_code.....', $status);

        if ($new_content->getPublishDate() <= 0) {
            $new_content->setValue('publish_date....', now());
        }
        if ($new_content->getExpiryDate() <= 0) {
            $new_content->setValue('expiry_date.....', now() + (60 * 60 * 24 * 365 * 10));
        }
        $new_content->setSliceID($slice->getId());
        $this->content = $new_content->getContent();
        if ($status === SC_NO_BIN) {
            self::lastErr(ITEMCONTENT_ERROR_NO_PERM, _m("No Permission to insert Item for user %1", [AuthGetUid()]));  // set error code
            return false;
        }
        return true;
    }

    /** validates and fills content with default and hidden fields in order it could be stored into database */
    public function validate4Update(): bool
    {

        $slice = AA_Slice::getModule($this->getSliceID());
        if (!$slice) {
            self::lastErr(ITEMCONTENT_ERROR_NO_SLICE_ID, _m("No Slice Id specified"));  // set error code
            return false;
        }
        if (!is_long_id($this->getItemID())) {
            self::lastErr(ITEMCONTENT_ERROR_NO_SLICE_ID, _m("Bad Item Id"));  // set error code
            return false;
        }

        // start from scratch with new content
        //$new_content = new ItemContent;
        //$fields      = $slice->getFields();
        //$profile     = AA_Profile::getProfile(AuthGetUid(), $slice->getId()); // current user settings
        //
        //foreach ($fields as $field_id => $field) {
        //    $property = $field->getAaProperty();
        //    $new_content->setAaValue($field_id, $property->complete4Insert($this->getAaValue($field_id), $profile));
        //}
        //
        //// normalize - set id and well as unpacked_id
        //$new_content->setItemID($this->getItemID());
        //
        //$status = max(1, $new_content->getStatusCode(), $slice->allowed_bin_4_user());
        //$new_content->setValue('status_code.....', $status);
        //
        //if ( $new_content->getPublishDate() <= 0 ) {
        //    $new_content->setValue('publish_date....', now());
        //}
        //if ( $new_content->getExpiryDate() <= 0 ) {
        //    $new_content->setValue('expiry_date.....', now()+(60*60*24*365*10));
        //}
        //$new_content->setSliceID($slice->getId());
        //$this->content = $new_content->getContent();
        //if ($status == SC_NO_BIN) {
        //    ItemContent::lastErr(ITEMCONTENT_ERROR_NO_PERM, _m("No Permission to insert Item for user %1", array(AuthGetUid())));  // set error code
        //    return false;
        //}
        return true;
    }


    /** What storeItem() does besides writing the item, from its mode and flags (see there).
     *  silent - mode update_silent: no computed fields, last_edit and edited_by kept, and the other
     *  switches off unless the flags say otherwise.
     *  @return array{silent: bool, invalidatecache: mixed, feed: mixed, throw_events: mixed, allow_last_edit: bool, keep_last_edit: bool, given_post_date: bool}
     */
    public static function storeSwitches(string $mode, array $flags): array
    {
        $silent = ($mode === 'update_silent');
        return [
            'silent'          => $silent,
            'invalidatecache' => $flags[0] ?? !$silent,
            'feed'            => $flags[1] ?? !$silent,
            'throw_events'    => $flags[2] ?? !$silent,
            'allow_last_edit' => (($flags[3] ?? false) && $silent),
            'keep_last_edit'  => (bool) ($flags[4] ?? false),
            'given_post_date' => (bool) ($flags[5] ?? false),
        ];
    }

    /** storeItem function
     *  Basic function for changing contents of items.
     *   Use always this function, not direct SQL queries.
     *   Updates the tables @c item and @c content.
     *   $GLOBALS[err][field_id] should be set on error in function
     *   It looks like it will return true even if inset_fnc_xxx fails
     *
     * @param string $mode how to deal with the stored item.
     *      update        - the fields defined in $this object are cleared and
     *                      then overwriten by values from $this object
     *                      - other fields of the item are untouched (except
     *                      the last_edit, edited_by and also all computed
     *                      fields).
     *                      The id of the item must be set before calling this
     *                      function ($this->setItemID($id))
     *      update_filled - the same as update, but the text fields with value = ""
     *                      is not updated (old value is not overwritten in this case)
     *      update_silent - the same as update, but no additional operations are
     *                      performed (the computed fields are not computed,
     *                      last_edit and edited_by is not changed, events are
     *                      not issued
     *      update/insert - updates the item if it exists. If not, the item
     *                      is inserted
     *      add           - do not clear the current content - the values are
     *                      added in paralel to curent values (stored
     *                      as multivalues for all fields stored in content
     *                      table). The id of the item must be set before
     *                      calling this function ($this->setItemID($id))
     *      overwrite     - the whole item is cleared and then filed by the
     *                      content of $this object
     *      insert_as_new - the item is stored as new item - new id is always
     *                      generated ($this->getItemID() is not taken into
     *                      account)
     *      insert_new    - if the id is not defined or the id is duplicated then
     *                      the item is stored with new id (as new item)
     *      insert        - the same as insert_as_new, but "this id" is
     *                      accepted - if the id is defined, it is stored
     *                      under specified id, otherwise the new id is
     *                      generated. The id MUST be new - the id must not be
     *                      in the database
     *      insert_if_new - the item is stored only if the item with this id
     *                      ($this->getItemID()) is not in the database.
     *                      Otherwise, it is skipped (not stored)
     * @param array  $flags additional item processing flags.:
     *                  $flags[0] - invalidatecache - should we invalidate the cache for the slice?    - default true (if not mode=update_silent)
     *                  $flags[1] - feed            - process feeding (as in the slice setting)?       - default true (if not mode=update_silent)
     *                  $flags[2] - throw_events    - issue update/insert event?                       - default true (if not mode=update_silent)
     *                  $flags[3] - allow_last_edit - allow rewrite last_edit field from $this content - default false (works for true in mode=update_silent)
     *                  $flags[4] - keep_last_edit  - do not change last_edit and edited_by in modes update and add; the computed fields are computed - default false
     *                  $flags[5] - given_post_date - post_date of the insert function "now" stores the time it is given, the time of the store only without one - default false
     * @param string $context special parameter used for thumbnails - ''|feed
     * @return string|false - item id or false on error
     */
    public function storeItem($mode, $flags = [], string $context = ''): string|false
    {

        if (! ($slice_id     = $this->getSliceID())) {
            return false;
        }
        if (! ($slice        = AA_Slice::getModule($slice_id))) {
            return false;
        }
        if (! count($fields  = $slice->getFields())) {
            return false;
        }

        AA::$debug & 32 && AA::$dbg->tracestart('storeItem', "$mode - S:$slice_id");

        ['silent' => $silent, 'invalidatecache' => $invalidatecache, 'feed' => $feed, 'throw_events' => $throw_events, 'allow_last_edit' => $allow_last_edit, 'keep_last_edit' => $keep_last_edit, 'given_post_date' => $given_post_date] = self::storeSwitches((string) $mode, is_array($flags) ? $flags : []);   // a caller elsewhere may pass no array, as storeItem() is untyped

        $function_params = ['mode' => $mode, 'flags' => implode('-', (array) $flags), 'context' => $context];  // just for AA_Log

        if ($mode === 'update_filled') {
            $this->removeEmptyFields();
            // and from this point no difference from normal 'update'
        }

        if (!in_array($mode, ['insert', 'insert_new', 'insert_if_new', 'insert_as_new', 'overwrite', 'add', 'update_silent', 'update/insert'])) {
            $mode = 'update';
        }

        switch ($mode) {
            case 'update_silent':
                $mode   = 'update';
                $id     = $this->getItemID();
                break;
            case 'update/insert': // not tested, yet...
                if (!$this->getItemID() || !itemIsDuplicate($this->getItemID())) {
                    $mode = 'insert';
                    $id   = $this->getItemID() ?: new_id();
                } else {
                    $mode   = 'update';
                    $id     = $this->getItemID();
                }
                break;
            case 'insert_as_new': $id = new_id();
                $mode = 'insert';
                break;
            case 'insert_new':    // if item is duplicate or id is not defined, store it as new item
                $id = (!$this->getItemID() || itemIsDuplicate($this->getItemID())) ? new_id() : $this->getItemID();
                $mode = 'insert';
                break;
            case 'insert':        $id = get_if($this->getItemID(), new_id());
                break;

                /** @noinspection PhpMissingBreakStatementInspection */
            case 'insert_if_new': if (!$this->getItemID()) {
                self::lastErr(ITEMCONTENT_ERROR_NO_ID, _m("No Id specified (%1 - %2)", [$this->getItemID(), $this->getValue('headline........')]));  // set error code
                AA::$debug & 32 && AA::$dbg->traceend('storeItem', self::lastErrMsg());
                return false;
            }
                if (itemIsDuplicate($this->getItemID())) {
                    self::lastErr(ITEMCONTENT_ERROR_DUPLICATE, _m("Duplicated ID - skipped (%1 - %2)", [$this->getItemID(), $this->getValue('headline........')]));  // set error code
                    if ($GLOBALS['errcheck']) {
                        huhl(self::lastErrMsg());
                    }
                    if ($GLOBALS['debugfeed'] >= 4) {
                        print("\n<br>skipping duplicate: " . $this->getValue('headline........'));
                    }
                    AA::$debug & 32 && AA::$dbg->traceend('storeItem', 'skipping duplicate' . self::lastErrMsg());
                    return false;
                }
                $mode = 'insert';
                // no break!
            case 'overwrite':
            case 'add':
            default:              $id   = $this->getItemID();
                break;
        }

        $allow_edit              = [];
        $allow_edit['last_edit'] = $allow_last_edit;

        if (!$id) {
            self::lastErr(ITEMCONTENT_ERROR_BAD_PARAM, _m("StoreItem for slice %1 - failed parameter check for id = '%2'", [$slice->getName(), $id]));  // set error code
            if ($GLOBALS['errcheck']) {
                huhl(self::lastErrMsg());
            }
            AA::$debug & 32 && AA::$dbg->traceend('storeItem', self::lastErrMsg());
            return false;
        }

        // do not store item, if status_code==SC_NO_BIN
        if ($this->getStatusCode() == SC_NO_BIN) {
            self::lastErr(ITEMCONTENT_ERROR_NO_ID, _m("No Status code"));
            AA::$debug & 32 && AA::$dbg->traceend('storeItem', self::lastErrMsg());
            return false;
        }

        $event = aaevent::singleton();

        // remove old content first (just in content table - item is updated)
        if (in_array($mode, ['update', 'overwrite', 'add'])) {
            // the stored state, also in a slice with a reading password the request has not given
            $oldItemContent = new ItemContent();
            $oldItemContent->setByItemID($id, true);
            if ($throw_events) {
                $event->comes('ITEM_BEFORE_UPDATE', $slice_id, 'S', $this, $oldItemContent);
            }
        } else {
            $oldItemContent = new ItemContent();
            if ($throw_events) {
                $event->comes('ITEM_BEFORE_INSERT', $slice_id, 'S', $this);
            }
        }

        $seq_fields = AA_Inserter_Seq::fieldIds($fields);
        $seq_number = $seq_fields ? AA_Inserter_Seq::prepare($this, $id, $mode, $seq_fields, $context) : [];
        $outer_tx   = DB_AA::inTransaction();

        // one transaction for the whole write - the old rows, the new rows and the item
        // row land together (3-5 commits become one; every commit is two fsyncs here)
        DB_AA::transaction(function () use ($mode, $id, $slice_id, $fields, $context, $oldItemContent, $silent, $allow_edit, $keep_last_edit, $given_post_date, $seq_number, $outer_tx) {
            if ($seq_number) {
                // first - the slice lock must precede every read and the item row
                AA_Inserter_Seq::assignNumbers($this, $seq_number, $slice_id, $outer_tx);
            }
            switch ($mode) {
                case 'overwrite':
                    // delete content for all the fields but not the safe fields
                    $delete_conds = [['item_id', $id, 'l']];
                    if (count($safe_fields = $fields->getSafeFieldsArray())) {
                        $delete_conds[] = ['field_id', $safe_fields, 's<>'];
                    }
                    DB_AA::delete('content', $delete_conds);
                    break;
                case 'update':
                    (new AA_Field_Cleaner($fields))->clean_updated_fields($this, $id);
                    break;
                case 'insert':
                    // reset hit counter fields for new items
                    $hitfields = array_filter($fields->getPriorityArray(), static function ($fid): bool {
                        return (str_starts_with($fid, 'hit_'));
                    });
                    foreach ($hitfields as $fid) {
                        $this->setValue($fid, 0);
                    }

                    // we store the skeleton item to the item table to get short_id in order we can use _#SITEM_ID in computed fields (filename change aliases)
                    // Most of the fields will be rewritten later (see below)
                    AA::Metabase()->doInsert('item', ['id' => $id,'slice_id' => $slice_id, 'status_code' => $this->getStatusCode(), 'externally_fed' => '']);
                    $this->setValue('short_id........', DB_AA::select1('short_id', "SELECT short_id FROM `item`", [['id', $id, 'l']]));
                    break;
            }
            // else 'add' do not clear the current content - the values are added
            // in parallel to current values (stored as multivalues for all fields
            // stored in content table)

            // and NOW - store the fields and prepare item_varset
            $item_varset = $this->_store_fields($id, $fields, $context, $given_post_date);

            // Alerts module uses moved2active as the time when an item was moved to the active bin
            if ($mode === 'insert' || ($item_varset->get('status_code') != $oldItemContent->getStatusCode() && $item_varset->get('status_code') >= 1)) {
                $item_varset->add("moved2active", "number", $item_varset->get('status_code') > 1 ? 0 : time());
            }

            /** update item table */
            // we can't redefine id or short_id for the field, so if it is set, unset it
            $item_varset->remove("short_id");
            $item_varset->addkey('id', 'unpacked', $id);
            $item_varset->add("slice_id", "unpacked", $slice_id);
            // update item table
            switch ($mode) {
                case 'update':
                case 'add':
                    if ($silent) {
                        if ($allow_edit['last_edit'] && $this->getValue('last_edit')) {
                            $item_varset->add("last_edit", "date", (int) $this->getValue('last_edit'));
                        }
                    } elseif (!$keep_last_edit) {
                        $item_varset->add("last_edit", "quoted", AA_Generator::factoryByString('now')->generate()->getValue());
                        $item_varset->add("edited_by", "quoted", AA_Generator::factoryByString('uid')->generate()->getValue());
                    }
                    $item_varset->doUpdate('item');
                    break;
                case 'overwrite':
                    if ($item_varset->get('status_code') < 1) {
                        $item_varset->set('status_code', 1);
                    }
                    $item_varset->set('display_count', (int) $this->getValue('display_count...'));
                    $item_varset->add("last_edit", "quoted", AA_Generator::factoryByString('now')->generate()->getValue());
                    $item_varset->add("edited_by", "quoted", AA_Generator::factoryByString('uid')->generate()->getValue());
                    $item_varset->set('externally_fed', (int) $this->getValue('externally_fed..'));
                    $item_varset->doReplace('item');
                    break;
                case 'insert':
                    // check, if all data in item table are correct
                    if ($item_varset->get('status_code') < 1) {
                        $item_varset->set('status_code', 1);
                    }
                    if ($item_varset->get('publish_date') < 1) {
                        $item_varset->set('publish_date', AA_Generator::factoryByString('now')->generate()->getValue());
                    }
                    if ($item_varset->get('expiry_date') < 1) {
                        $item_varset->set('expiry_date', AA_Generator::factoryByString('never')->generate()->getValue());
                    }
                    $item_varset->set('display_count', (int) $this->getValue('display_count...'));
                    if (!$given_post_date || ((int) ($item_varset->getArray()['post_date'] ?? 0) < 1)) {
                        $item_varset->add('post_date', "quoted", AA_Generator::factoryByString('now')->generate()->getValue());
                    }
                    $item_varset->add('posted_by', "quoted", AA_Generator::factoryByString('uid')->generate()->getValue());
                    $item_varset->set('externally_fed', (int) $this->getValue('externally_fed..'));
                    $item_varset->doUpdate('item');  // already inserted above
            }
        });
        // get the content back from database
        $itemContent = new ItemContent();
        $itemContent->setByItemID($id, true);     // ignore reading password

        $history = $slice->historyDays() !== 0;
        try {
            // look for computed fields and update it (based on the stored item)
            if (!$silent && $itemContent->updateComputedFields($fields, $mode, [], $oldItemContent)) {
                // if computed fields are updated, reread the content
                $itemContent->setByItemID($id, true);
                // ignore reading password
            }
            // ignore last_edit change (there was quite a lot of such changes, where the only change was in this field (in import....))
            if ($mode !== 'insert' && $history && count($diff = $itemContent->diff($oldItemContent, ['last_edit.......']))) {
                ChangesMonitor::singleton()->addHistory($diff);
            }
        } finally {
            // after the computed fields and the history ({changed:}) - a page rendered before they were
            // written would keep the old values; the stored item is invalidated even when one of them throws
            if ($invalidatecache) {
                AA::Pagecache()->invalidateFor($slice_id);
            }
        }

        $zid = new zids($id, 'l');

        // invalidate from inner cache
        // AA_Items::invalidateItem(new zids($id, 'l'));

        // maybe we can delete this condition - we just know we need to invalidate old contents for recomputing items in ITEM_NEW task
        if ($throw_events) {
            //AA_Items::invalidate();      // this deletes also cached items in Saver, which you do not want - that's why it is commented out
            AA::Contentcache()->clear_soft();  // do not delete {define:..} used by {var:..} - sometimes used by {newitem}
        }
        // renew the cached copy of the just-saved item. This is the system re-caching after a write
        // (e.g. Planned tasks), so ignore the slice reading password rather than pulling it from the
        // slice - mirrors the setByItemID($id, true) calls above.
        AA_Items::getItem($zid, null, true, true);   // renew + ignore reading password

        if ($feed) {
            FeedItem($itemContent);
        }

        // slice setting historylog applied to history as well as to log for item new/update
        if ($history) {
            AA_Log::write(($mode === 'insert') ? 'ITEM_NEW' : 'ITEM_UPD', AA_Log::context($id), new AA_Logentry_Iu($function_params));
        }
        // events are after ChangeMonitor - sometimes we use {changed:} in the events
        if ($throw_events) {
            if ($mode === 'insert') {
                AA_Plannedtask::executeForEvent($slice_id, 'ITEM_NEW', $id);
                $event->comes('ITEM_NEW', $slice_id, 'S', $itemContent);  // new form event
            } else {
                AA_Plannedtask::executeForEvent($slice_id, 'ITEM_UPDATED', $id);
                $event->comes('ITEM_UPDATED', $slice_id, 'S', $itemContent, $oldItemContent); // new form event
            }
        }

        AA::$debug & 32 && AA::$dbg->traceend('storeItem', $id);
        return $id;
    } // end of storeItem()

    /** Recomputes the computed fields (seo, com, co2) and stores those whose value differs from the
     *  stored one - an unchanged field is not written, so the caller need not invalidate any cache.
     *  The content must be the stored one (read from the database), it is compared with it.
     * @param AA_Fields|null $fields  the slice fields by default; the slice setting fields
     *                                (AA_Slice::getFields(true)) for the slice setting content
     * @param string         $mode
     * @param array          $restrict_fields
     * @param ItemContent|null $before  the item before this store - a seo: field with a lock follows the changes
     *                                  of its source only when it is known (not on a plain recompute)
     * @return bool  some field got a new value
     */
    public function updateComputedFields(?AA_Fields $fields = null, string $mode = 'update', array $restrict_fields = [], ?ItemContent $before = null): bool
    {

        if (!($id = $this->getItemID()) || $this->isEmpty()) {  // the recomputed item is already deleted, probably
            return false;
        }

        // could be called also from outside to recompute fields
        if (! ($slice = AA_Slice::getModule($this->getSliceID()))) {
            return false;
        }

        $field_writer = new AA_Field_Writer($this->getSliceID());

        $update       = ($mode === 'update' || $mode === 'overwrite' || $mode === 'add');
        $changed      = false;
        $aliases      = null;   // prepared for the first computed field
        $item         = null;

        if (!$fields) {
            $fields = $slice->getFields();
        }

        foreach ($fields as $fid => $field) {

            if (count($restrict_fields) && !in_array($fid, $restrict_fields)) {
                // we can restrict the recomputed fields in {recompute}
                // so - skip not recomputed fields
                continue;
            }

            // input insert function parameters of field
            $fnc = ParseFnc($field->getProperty("input_insert_func"));

            if (!$fnc) {
                continue;
            }

            $expand_delimiter   = '';
            $new_computed_value = null;
            // computed field?
            switch ($fnc["fnc"]) {
                case 'seo':
                    [$source, $lock] = AA_Inserter_Seo::definition($fnc["param"]);
                    $stored          = (string) $this->getValue($fid);
                    $charset         = (string) $slice->getCharset();

                    // seo field is not filled or we "Insert as new" and the seo is already used (probably we forgot to delete the value)
                    $fill = !strlen($stored) || (($mode === 'insert') && strlen(str_replace([$id, '-'], ['',''], StrExpand('AA_Stringexpand_Seo2ids', ['all', $stored], ['item' => GetItemFromContent($this)]))));
                    // nothing to fill and no lock to follow; a recompute (no item before) or an address the store
                    // itself changed is kept too - an insert has no item before
                    if (!$fill && (($lock === null) || ($stored !== (string) $before?->getValue($fid)))) {
                        continue 2;
                    }
                    $aliases ??= self::computingAliases($this->getSliceID(), $fields);
                    $item    ??= new AA_Item($this->getContent(), $aliases);
                    // only the item before the store shares the cache - a new item need not clear it
                    $name      = trim($fill ? $item->unalias($source) : self::unaliasFresh($item, $source));
                    if (!$fill) {
                        // the source and the lock as they were before this store - a store renaming the item
                        // and locking it at once still renames; the lock last, it may query the database
                        $before_item = new AA_Item($before->getContent(), $aliases);
                        $old_base    = AA_Stringexpand_Seoname::base(trim(self::unaliasFresh($before_item, $source)), $charset);
                        if (!AA_Inserter_Seo::follows($stored, $old_base, AA_Stringexpand_Seoname::base($name, $charset)) || AA_Inserter_Seo::locked(self::unaliasFresh($before_item, $lock))) {
                            continue 2;
                        }
                    }
                    // the source is expanded here, not in {seoname:{expand:...}}, which expanded the name once more
                    // as a template; the item itself does not count as holding its address; no name, no address
                    $new_computed_value = array_filter([(new AA_Stringexpand_Seoname(['item' => $item]))->expand($name, 'all', $charset, $id)], 'strlen');
                    break;
                case 'com':
                    $expand_string = $fnc["param"];
                    unset($expand_insert,$expand_update,$expand_delimiter, $recompute);
                    break;
                case 'co2':
                    [$expand_insert,$expand_update,$expand_delimiter,$recompute] = ParamExplode($fnc["param"]);
                    $expand_string = $update ? $expand_update : $expand_insert;
                    break;
                default:
                    continue 2;  // next field
            }

            if ($new_computed_value === null) {
                if (strlen($expand_string) <= 0) {
                    continue;
                }
                $aliases ??= self::computingAliases($this->getSliceID(), $fields);
                $item    ??= new AA_Item($this->getContent(), $aliases);
                // compute new value for this computed field
                $new_computed_value = $item->unalias($expand_string);
            }
            $aa_val = new AA_Value(strlen($expand_delimiter) ? array_filter(explode($expand_delimiter, $new_computed_value), 'strlen') : $new_computed_value, $field->getProperty('html_default') > 0 ? FLAG_HTML : 0);

            // set this value also to $item in order we can count with it
            // in the next computed field
            $item->setAaValue($fid, $aa_val);

            // a periodic recompute mostly gets the stored value again - writing it would only invalidate caches
            $column = $field->getProperty('in_item_tbl');
            if ($column ? AA_Field_Writer::itemColumnSame($column, $aa_val, $this->getAaValue($fid)) : AA_Field_Writer::storesSame((bool) $field->getProperty('text_stored'), $aa_val, $this->getAaValue($fid))) {
                continue;
            }
            $changed = true;

            // delete content just for this computed field
            // $this->_clean_updated_fields($id, $fields);
            if ($fid) {
                DB_AA::delete('content', [['item_id', $id, 'l'], ['field_id', $fid]]);
            }

            AA_Inserter::factoryByString('qte')->setField($field)->executeMulti($field_writer, $id, $aa_val);
            $field_writer->flush();   // per field: the next computed field's expression may read this one back
        }

        $item_varset = $field_writer->getItemVarset();

        if (!$item_varset->isEmpty()) {
            $item_varset->addkey('id', 'unpacked', $id);
            $item_varset->doUpdate('item');
        }

        return $changed;
    }

    /** The text expanded for this one state of the item - commands like {expand} cache their output by the item
     *  id, which the item before the store shares, so no output of one state may serve the other (nor the fields
     *  computed after this one).
     */
    private static function unaliasFresh(AA_Item $item, string $text): string
    {
        AA::Contentcache()->clear_soft();
        $ret = $item->unalias($text);
        AA::Contentcache()->clear_soft();
        return $ret;
    }

    /** the aliases the computed fields are computed with - the slice ones and those of the setting fields */
    public static function computingAliases(string $slice_id, AA_Fields $fields): AA_Aliases
    {
        $aliases = new AA_Aliases(new AA_Aliasgenerator_Slice($slice_id));
        if ($fields->isSettingCollection()) {
            foreach ($fields as $setting_field) {        // the slice aliases know no setting field
                $aliases->add($setting_field->getAliases());
            }
        }
        return $aliases;
    }

    /** storeSliceFields function
     *  Stores the fields into content table for dynamic "slice setting fields"
     * @param $slice_id
     * @param AA_Fields $fields
     */
    public function storeSliceFields($slice_id, $fields): void
    {
        $slice = AA_Slice::getOwnModule($slice_id);
        $slice?->loadsettingfields(true);
        $before = $slice?->get_dynamic_setting_content(true)->getContent();

        // delete content of all fields, which are in new content array
        // (this means - all not redefined fields are unchanged)
        (new AA_Field_Cleaner($fields))->clean_updated_fields($this, $slice_id);

        // we use slice_id as item id here
        $this->_store_fields($slice_id, $fields);

        if ($slice) {
            $slice->updateComputedSettingFields();   // the form sent the old value of a computed field
            if ($before !== $slice->get_dynamic_setting_content(true)->getContent()) {
                ComputedfieldsUpdater::planItems($slice_id);
            }
        }
        AA::Pagecache()->invalidateFor($slice_id);
    }

    /** _store_fields function
     *  private function - goes through content and runs all insert functions
     *  on each field in content array. The content is stored in the database
     *  or in returned item_varset
     * @param string    $id       - item id
     * @param AA_Fields $aa_fields
     * @param string    $context  - special parameter used for thumbnails - ''|feed
     * @param bool      $given_post_date - see storeItem() $flags[5]
     * @return Cvarset
     */
    public function _store_fields($id, $aa_fields, string $context = '', bool $given_post_date = false): Cvarset
    {
        $field_writer = new AA_Field_Writer($this->getSliceID(), $context, $given_post_date);

        foreach ($this as $fid => $cont) {                         // $cont is AA_Value or null if empty
            if (!$cont || !($fld = $aa_fields->getField($fid))) {
                continue;
            }

            $inserter = AA_Inserter::factoryByField($fld);
            $inserter->executeMulti($field_writer, $id, $cont);
        }
        $field_writer->flush();   // the queued content rows - one DELETE + one INSERT instead of one per value
        return $field_writer->getItemVarset();
    }

    /** transform function
     * Transform $itemContent according to the transformation actions $trans_actions and slice fields $slice_fields
     * @param AA_Content $itemContent
     * @param Actions    $trans_actions
     * @param AA_Fields  $slice_fields
     * @return string|null     err or empty string
     */
    public function transform(AA_Content $itemContent, Actions $trans_actions, AA_Fields $slice_fields): ?string
    {
        return $trans_actions->transform($itemContent, $slice_fields, $this);
    }

}

/** itemIsDuplicate function
 *  Figure out if item already imported into this slice
 * Id's are unpacked
 * Note that this could be replaced by feeding.php:IsItemFed which is more complex and would use orig id
 * @param $item_id
 * @return bool
 */
function itemIsDuplicate($item_id): bool
{
    return DB_AA::test('item', [['id', $item_id, 'l']]);
}

/** field_content is AA_Value object
 *  $field_content could be AA_Value or scalar or array()
 * @param string $item_id long item id
 * @param string $field_id field id
 * @param string|AA_Value $field_content
 * @param array $flags   =  // invalidate cache, feed, throw events, allow edit last_edit
 * @return int
 */
function UpdateField($item_id, $field_id, $field_content, $flags = []): int
{
    if (!$flags) {
        $flags = [true, false, true, false];   // invalidate cache, not feed, throw events, not allow edit last_edit
    }
    $content4id = new ItemContent();
    $content4id->setByItemID($item_id, true);     // ignore password
    // if we do not ignore it, then whole item is destroyed for slices with slice_pwd

    if (!($field_content instanceof AA_Value)) {
        $field_content = new AA_Value($field_content, $content4id->getFlag($field_id));
    }

    $sli_id     = $content4id->getSliceID();
    unset($content4id);

    $newcontent4id = new ItemContent();
    $newcontent4id->setAaValue($field_id, $field_content);
    $newcontent4id->setItemID($item_id);
    $newcontent4id->setSliceID($sli_id);

    if ($newcontent4id->storeItem('update', $flags)) {    // invalidatecache, not feed, throw_events, not allow edit last_edit
        return 1; // updated_items
    }
    return 0; // updated_items
}


class AA_Field_Cleaner
{
    public function __construct(private AA_Fields $fields) {}

    /**
     * @param  ItemContent  $content  - new content array
     * @param  string       $id       itemID or sliceID (for slice fields))
     */
    public function clean_updated_fields(ItemContent $content, $id): void
    {
        if (!$id) {
            return;
        }
        $fields_to_delete  = [];
        $this->fields2delete($fields_to_delete, $content);  // fills $fields_to_delete array
        if ($fields_to_delete) {
            // delete content just for displayed fields
            $translated = [];
            foreach ($fields_to_delete as $lang => $field_arr) {
                if ($lang == 0) {
                    DB_AA::delete('content', [['item_id', $id, 'l'], ['field_id', array_unique($field_arr)]]);
                } else {
                    DB_AA::delete('content', [['item_id', $id, 'l'], ['field_id', array_unique($field_arr)], ['number', $lang * AA_Value::MAX_INDEX, '>='], ['number', ($lang + 1) * AA_Value::MAX_INDEX, '<']]);
                    $translated = array_merge($translated, $field_arr);
                }
            }
            // a translated field keeps no untranslated value - once for all its languages
            if ($translated) {
                $translated = array_values(array_unique($translated));
                DB_AA::delete('content', [['item_id', $id, 'l'], ['field_id', $translated], ['number', 0, '>='], ['number', AA_Value::MAX_INDEX, '<']]);
                DB_AA::delete('content', [['item_id', $id, 'l'], ['field_id', $translated], ['number', '', 'ISNULL']]);
            }
        }
    }

    /** find all fields and indexes to delete
     */
    private function fields2delete(array &$in, iterable $content): void
    {
        // static $calls = 0;
        // if ($calls++ > 100) {
        //     warn("AA_FieldCleaner::fields2delete - too many recursive calls");
        //     return;
        // }

        //$more_fields = [];
        foreach ($content as $fid => $cont) {
            $fld = $this->fields->getField($fid);
            if ($fld) {
                //$more_fields += $fld->getInsertOtherFields();
                if (!$fld->getProperty('in_item_tbl') && !$fld->isSafeStored()) {   // do not delete 'secret....* ',  'password....', ... fields (the content should be rewritten in Inserter, if all conditions matches)
                    // deal with translations. if only translated values are present, then delete just the specific translation
                    // however - if also basic 0-1000000 indexes are present, clear all the field content
                    $keys = ($cont instanceof AA_Value) ? array_keys($cont->getValues()) : (is_array($cont) ? array_keys($cont) : []);
                    foreach ($keys ?: [0] as $k) {   // no value clears the whole field (delete file...)
                        $in[$ind = intdiv((int) $k, AA_Value::MAX_INDEX)][] = $fid;
                        if ($ind == 0) {
                            continue 2;
                        }
                    }
                }
            }
        }
        // delete also the fields introduces by otherfield of thumbnail feature - abandoned:
        // not used approach - we delete such fields in executeMulti() in Inserter (it is hard to say, if the field use new values or stores the old values and thumbs are not necessary)
        // if ($more_fields) {
        //     // convert $more_fields to array of field_id => [] to be +/- compatible with $content
        //     $this->fields2delete($in, array_fill_keys($more_fields, []));
        // }
    }
}
