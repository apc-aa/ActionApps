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
 * GNU General Public License for more details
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
 *
*/

use AA\Util\Seal;
use AA\Widget\ChbWidget;
use AA\Widget\CodWidget;
use AA\Widget\FldWidget;
use AA\Widget\HidWidget;
use AA\Widget\InfWidget;
use AA\Widget\MchWidget;
use AA\Widget\MflWidget;
use AA\Widget\MseWidget;
use AA\Widget\SecWidget;
use AA\Widget\SelWidget;
use AA\Widget\Widget;

/** AA_Property class defines one variable in AA. It is describes the datatype,
 *  (numeric, date, string), constraints (range of values, length, if it is
 *  required, ...), name, and some description of the variable. It do not hold
 *  the information, how the value is presented to the user and how it could
 *  be entered. It also do not contain the value of the variable.
 *  For displaying the AA_Property we choose some AA\Widget\Widget and pass
 *  the AA_Value there.
 *  Used also for definition of components's parameters
 *  (like AA_Transofrmations, ...)
 *
 *  This approach AA_Property/AA\Widget\Widget/AA_Value replaces the old one - all
 *  in one AA_Inputfield approach. It should be used not only for AA Fields,
 *  but also for parameters of functions/widgets...
 */
class AA_Property extends AA_Storable
{
    /** Id of property - like: new_flag */
    public string $id = '';

    /** Property name - like: _m('Mark as') */
    public string $name = '';

    /** Property type - text | int | bool | float | readonly | secret | <class_name>
     *  If the type is <class_name>, then it should support getAaValue() method.
     *  secret - kept sealed, see AA_Object::setSecret()
     */
    public string $type = '';

    /** Contain one or multiple values (numbered array) - bool (default is false)  */
    public $multi;

    /** should be stored, when we are storing the state of the object */
    public $persistent;

    /** validate - standard validators are
     *  text | bool | int | float | email | alpha | long_id | short_id | alias | filename | login | password | unique | e_unique | url | all | enum
     */
    protected $_validator;
    /** enum values still to be computed - the Closure given as ['enum', Closure]; called on first use
     *  (getConstants(), getValidator()), never when the property list is merely built */
    protected ?Closure $_const_provider = null;

    /** boolean - is it required? - like: true */
    public $required;

    /** AA_Value - default value for the field. If value for store not matching the validation, the default is used*/
    private ?AA_Value $default;

    /** Help text for the property */
    public string $input_help = '';

    /** Url, where user can get more information about the property */
    public string $input_morehlp = '';

    /** Value example */
    public string $example = '';

    /** show_content_type_switch is used instead of $html_show or $html_rb_show.
     *  It is more generalized, so we can use more formatters in the future (not
     *  only HTML / Plain text, but also Wiki, Texy or whatever.
     *  The value is flagged 0 - do not show, FLAG_HTML | FLAG_PLAIN (1+2=3)
     *  means HTML / Plain text switch. There is an idea to use constant like
     *  CONTENT_SWITCH_STANDARD = FLAG_HTML | FLAG_PLAIN | .... = 1+2+4+8+16+...
     *  = 65535, so first 16 formaters will be standard (displayed after we add
     *  it to AA) and the rest (above 16) will be used for special purposes.
     *  However, it is just an idea right now (we still have just HTML and
     *  plain text)
     */
    public int $show_content_type_switch;

    /** Default value for content type switch
    *   (FLAG_HTML at this moment)
    */
    public int $content_type_switch_default;

    /** @todo some kind of perms - who can edit/change, ... - not defined, yet */
    public $perm;

    /** array of constants used for selections (selectbox, radio, ...) */
    public $const_arr = [];

    /** @var string[] of two letters shortcuts for languages used in this slice for translations - array('en','cz','es') */
    protected array $translations = [];


    /**
     * examples of properties:
     * new AA_Property( 'translate_slice', _m("Slice with translations"),      'string', false, true, ['enum', static fn() => AA_Module::getUserModules('S')], false, _m("the slice used for {tr:text...} translations (the slice needs to have just headline........ field set as 'Allow translation')")),
     * new AA_Property( 'web_languages',   _m("Languages on website"),         'string', true,  true, ['regexp', ['pattern'=>'/^[a-z]{2}$/','maxlength'=>2]], false, _m('List all languages for which you want to use sitemodule - en, es, cz, ..<br>It is quite necessary if you want to call sitemodule newer way from Apache:<br> RewriteEngine on<br> RewriteRule ^$ /apc-aa/modules/site/site.php [L,QSA]<br> RewriteCond %{REQUEST_FILENAME} !-f<br> RewriteCond %{REQUEST_FILENAME} !-d<br> RewriteRule ^ /apc-aa/modules/site/site.php [L,QSA]<br>')),
     * new AA_Property( 'page404',         _m("Page not Found (404)"),         'string', false, true, ['enum',   ['1'=>_m('Do not care'),'2'=>_m('Send standard 404 page, when {xid} is empty'),'3'=>_m('Send code below')]], false, _m('When first option "Do not care" is selected (old behavior), you should test unfilled {xid} in your sitemodule yourself')),
     * new AA_Property( 'ga_id',           _m("Google analytics tracking id"), 'string', false, true, ['text', ['maxlength'=>20]],  false, _m('If you are using {generate:HEAD} and {generate:FOOT} in yor sitemodule code, then the Google Analytics code is generated with this tracking ID. The generated code could be changed in the future when Google changes the snippet.<br>To use user Consent bar, add {eucookies} or {eucookies:OK to use cookies?:OK:more://www.example.cz/cz/cookies-strategy::No:top} in the site.'))
     *
     * @param string $id
     * @param $name
     * @param string $type string|text | int | bool | float | readonly | <class_name>
     * @param bool $multi
     * @param bool $persistent
     * @param mixed $validator <object> | text | bool | int | float | email | alpha | long_id | short_id | alias | filename | login | password | unique | e_unique | url | all | enum |
     *                         ['text', ['maxlength'=>20]]  |  ['enum', ['1'=>_m('Yes'),'2'=>_m('No')]]  |  ['regexp', ['pattern'=>'/^[a-z]{2}$/','maxlength'=>2]]
     * @param bool $required
     * @param string $input_help
     * @param string $input_morehlp
     * @param string $example
     * @param $show_content_type_switch
     * @param $content_type_switch_default
     */
    public function __construct($id = '', $name = '', $type = 'text', $multi = false, $persistent = true, $validator = null, $required = false, $input_help = '', $input_morehlp = '', $example = '', $show_content_type_switch = 0, $content_type_switch_default = FLAG_HTML, $perm = null, $default = null, $translations = null)  // default values are needed for AA_Storable's construction
    {
        $this->id                          = (string) $id;
        $this->name                        = (string) $name;
        $this->type                        = (string) $type;
        $this->multi                       = $multi;
        $this->persistent                  = $persistent;
        $this->_validator                  = is_object($validator) ? $validator : ($validator ?: $type);   // we do not create AA_Validator object here, because then it makes infinite loop - AA_Property contains validator...
        $this->required                    = $required;
        $this->input_help                  = (string) $input_help;
        $this->input_morehlp               = (string) $input_morehlp;
        $this->example                     = (string) $example;
        $this->show_content_type_switch    = (int) $show_content_type_switch;
        $this->content_type_switch_default = (int) $content_type_switch_default;
        $this->perm                        = $perm;
        if (is_array($validator) && $validator[0] === 'enum') {
            if ($validator[1] instanceof Closure) {
                $this->_const_provider = $validator[1];   // lazy enum - computed on first use, see _resolveConstants()
            } else {
                $this->const_arr = $validator[1];
            }
        }
        $this->default                     = $default;
        $this->translations                = is_array($translations) ? $translations : [];
    }

    /** getClassProperties function of AA_Serializable
     * Used parameter format (in fields.input_show_func table)
     * @return array
     */
    public static function getClassProperties(): array
    {
        return [
            //                                                 id                            name                                 type    multi  persist validator, required, help, morehelp, example
            'id'                          => new AA_Property('id', _m('id'), 'string', false),
            'name'                        => new AA_Property('name', _m('name'), 'string', false),
            'type'                        => new AA_Property('type', _m('type'), 'string', false),
            'multi'                       => new AA_Property('multi', _m('multi'), 'bool', false),
            'persistent'                  => new AA_Property('persistent', _m('persistent'), 'bool', false),
            'validator'                   => new AA_Property('validator', _m('validator'), 'string', false),
            'required'                    => new AA_Property('required', _m('required'), 'bool', false),
            'input_help'                  => new AA_Property('input_help', _m('input_help'), 'string', false),
            'input_morehlp'               => new AA_Property('input_morehlp', _m('input_morehlp'), 'string', false),
            'example'                     => new AA_Property('example', _m('example'), 'string', false),
            'show_content_type_switch'    => new AA_Property('show_content_type_switch', _m('show_content_type_switch'), 'int', false), // bitfield
            'content_type_switch_default' => new AA_Property('content_type_switch_default', _m('content_type_switch_default'), 'int', false), // int or maybe bitfield in future
            'perm'                        => new AA_Property('perm', _m('perm'), 'string', false),
            'const_arr'                   => new AA_Property('const_arr', _m('const_arr'), 'string', true),
            'default'                     => new AA_Property('default', _m('default'), 'AA_Value', true),
        ];
    }


    /** getters */
    public function getId(): string
    {
        return $this->id;
    }
    public function getName()
    {
        return $this->name;
    }
    public function getType(): string
    {
        return $this->type;
    }
    public function getHelp(): string
    {
        return $this->input_help;
    }
    public function getMorehelp(): string
    {
        return $this->input_morehlp;
    }
    public function getExample(): string
    {
        return $this->example;
    }
    public function getConstants()
    {
        $this->_resolveConstants();
        return $this->const_arr;
    }

    /** A Closure cannot be serialized - resolve the lazy enum first and leave the provider out */
    public function __serialize(): array
    {
        $this->_resolveConstants();
        $vars = get_object_vars($this);
        unset($vars['_const_provider']);
        return $vars;
    }

    public function __unserialize(array $data): void
    {
        foreach ($data as $name => $value) {
            $this->$name = $value;
        }
    }

    /** Computes a lazy enum (['enum', Closure]) on first use and turns the validator
     *  spec into the plain ['enum', values] form the validator factory understands. */
    private function _resolveConstants(): void
    {
        if (!$this->_const_provider) {
            return;
        }
        $this->const_arr = (array) ($this->_const_provider)();
        if (is_array($this->_validator) && ($this->_validator[1] ?? null) === $this->_const_provider) {
            $this->_validator = ['enum', $this->const_arr];
        }
        $this->_const_provider = null;
    }

    /** @return string[] */
    public function getTranslations(): array
    {
        return $this->translations;
    }

    public function getContentTypeSwitches(): int
    {
        return $this->show_content_type_switch;
    }
    public function getContentTypeDefault(): int
    {
        return $this->content_type_switch_default;
    }

    public function getValidator(): AA_Validate
    {
        $this->_resolveConstants();
        if (!is_object($this->_validator)) {
            if (is_null($this->_validator = AA_Validate::factoryCached($this->_validator))) {
                $this->_validator = AA_Validate::factoryCached('all');
            }
        }
        return $this->_validator;
    }

    /** setters */
    public function setHelp($val): static
    {
        $this->input_help = (string) $val;
        return $this;
    }
    public function setExample($val): static
    {
        $this->example =    (string) $val;
        return $this;
    }
    public function setName($val): static
    {
        $this->name = (string) $val;
        return $this;
    }
    public function setType($val): static
    {
        $this->type = (string) $val;
        return $this;
    }

    public function setValidator($validator): void
    {
        $this->_validator = $validator;
    }   // we do not create AA_Validator object here, because then it makes infinite loop - AA_Property contains validator...        $val; return $this; }

    /** Set the default value used when no value is supplied (e.g. on the Add form). */
    public function setDefault($val): static
    {
        $this->default = ($val instanceof AA_Value) ? $val : new AA_Value($val);
        return $this;
    }

    public function getDefault(): ?AA_Value
    {
        return $this->default;
    }

    /** set the Values array and also the validator */
    public function setConstants($arr): void
    {
        $this->_const_provider = null;   // an explicit enum replaces a lazy one
        $this->const_arr = (array) $arr;
        $this->_validator = new AA_Validate_Enum(['possible_values' => $this->const_arr]);   // the values are the keys
    }

    /** called before StoreItem to fill the field with correct data
     *
     * @param AA_Content  $context_content  // we pass here whole AA_Content in order we know the context - Item_id (for Unique, ...)
     * @param AA_Profile  $profile
     *
     * @return AA_Value|null
     */
    public function completeProperty4Insert(AA_Content $context_content, AA_Profile $profile): ?AA_Value
    {
        $fid           = $this->getId();
        $profile_value = $profile->getProperty('hide&fill', $fid) ?: $profile->getProperty('fill', $fid);
        if ($profile_value !== false) {
            $new_value = $profile->parseContentProperty($profile_value);
        } else {
            $new_value = $context_content->getAaValue($fid);
        }
        //      if ($profile->getProperty('hide',$fid) || !$this->validate($new_value) || $new_value->isEmpty()) {
        //      if ($profile->getProperty('hide',$fid) || !$this->validate($new_value->getValues()) ) {  // HM 2016-10-14

        // not valid values we replace with default here. However, it should already be validated, so we should not reach this
        if ($profile->getProperty('hide', $fid)) {
            return $this->default;
        }
        if (!$this->isValid($context_content)) {
            return $this->default;
        }
        if ($new_value->isEmpty()) {
            return $this->default;
        }

        return $new_value;
    }

    /** Converts AA_Value to real property value (scalar, Array, ...)
     *  @param $aa_value AA_Value
     */
    public function toValue($aa_value)
    {
        $validator = $this->getValidator();
        if ($this->isMulti()) {
            $val = $aa_value->getValues();
            foreach ($val as &$value) {
                // the validators take a string; a crafted POST may send an array
                if (is_array($value) || is_object($value)) {
                    $value = '';
                }
                $validator->validate($value);
            }
        } else {
            $val = $aa_value->getValue();
            if (is_array($val) || is_object($val)) {
                $val = '';
            }
            $validator->validate($val);
        }
        return $val;
    }

    /** Adds form row(s) for this property to $form.
     *  Uses $widget when given, otherwise falls back to defaultWidget()
     *  (which derives the widget from multiple/constants/bool/... ).
     * @param AA_Form     $form
     * @param Widget|null $widget  explicit input widget overriding defaultWidget()
     * @throws Exception
     */
    public function addPropertyFormrows(AA_Form $form, ?Widget $widget = null): void
    {
        if ($this->isObject()) {  // not string, int, bool...
            if (is_callable([$this->type, 'addFormrows'])) {
                call_user_func_array([$this->type, 'addFormrows'], [$form]);
                return;
            }
            throw new \RuntimeException('Can\'t generate widget for ' . $this->type . ' object property');
        }

        $form->addRow(new AA_Formrow_Full($this, $widget ?? $this->defaultWidget()));
    }

    public function defaultWidget(): Widget
    {
        $values = $this->getConstants();
        $widget = '';
        if ($this->type === 'readonly') {
            $widget = new InfWidget();
        } elseif ($this->type === 'hidden') {
            $widget = new HidWidget();
        } elseif ($this->isSecret()) {
            $widget = new SecWidget();
        } elseif ($this->isMulti()) {
            if (empty($values)) {
                if ($this->type === 'text') {
                    $widget = new MflWidget(['rows' => 2, 'row_count' => 1]);
                } else {
                    $widget = new MflWidget(['row_count' => 1]);
                }
            } elseif (count($values) < 5) {
                $widget = new MchWidget(['const_arr' => $values]);
            } else {
                $widget = new MseWidget(['const_arr' => $values]);
            }
        } elseif (!empty($values)) {
            $widget = new SelWidget(['const_arr' => $values]);
        } elseif ($this->type === 'bool') {
            $widget = new ChbWidget();
        } elseif ($this->type === 'text') {
            $widget = new CodWidget();
        } else {
            $widget = new FldWidget();
        }
        return $widget;
    }

    /**
     * @param AA_Content $context_content
     * @return bool
     */
    public function isValid(AA_Content $context_content): bool
    {
        return !$this->validateDetailed($context_content);
    }

    /**
     * @param AA_Content $context_content
     * @return array  - empty array means OK - valid
     */
    public function validateDetailed(AA_Content $context_content): array
    {
        $aa_val    = $context_content->getAaValue($this->getId());

        $valid     = true;
        $validator = $this->getValidator();
        $empty     = true;
        foreach ($aa_val as $v) {
            if ($validator->varempty($v)) {
                continue;
            }
            $empty = false;

            if ($validator instanceof \AA_Validate_Url && str_starts_with($v, 'AA_UPLOAD:')) {   // we are uploading - url will change later   @todo - mark the notvalidated content like AA_UPLOAD in widgets
                continue;
            }

            if (!($valid = $validator->validate($v, $context_content, $this->getId()))) {
                break;
            }
        }
        if ($empty && $this->isRequired()) {
            return [VALIDATE_ERROR_NOT_FILLED, _m("Not filled (%1)", [$this->getId()])];
        }
        if ($valid) {
            return [];
        }
        /** @var class-string<AA_Validate> $class_name */
        $class_name = get_class($validator);
        return [$class_name::lastErr(), $class_name::lastErrMsg()];  // [int, string]
    }

    /** convert to right value type, shorten, if needed, ...
     * @param $value mixed - tha value to be sanitized
     * @return mixed - based on validator
     */
    public function sanitizeValue($value): mixed
    {
        $validator = $this->getValidator();
        // test if value is iterable
        if ($this->isMulti()) {
            if (!is_iterable($value)) {
                $value = (array) $value;
            }
            foreach ($value as &$v) {
                $v = $validator->sanitize($v);
            }
            if ($this->getType() === 'text') {                    // remove empty values
                $value = array_filter($value, 'strlen');
            }
        } else {
            $value = $validator->sanitize($value);
        }
        return $value;
    }

    /** isObject function */
    public function isObject(): bool
    {
        return !in_array($this->type, ['text', 'string', 'int', 'bool', 'float', 'readonly', 'hidden', 'secret']);
    }

    /** a value kept sealed - AA_Object::setSecret(), secret() */
    public function isSecret(): bool
    {
        return $this->type === 'secret';
    }

    /** The value of a secret property as it may be stored: none, or sealed - AA_Object seals it on save
     *  @throws \LogicException  more values, a required secret (an empty input keeps the stored one, so
     *                           no form could require it), or a value in clear: it must never reach the database */
    public function storedSecret(mixed $value): string
    {
        if ($this->isMulti() || $this->required) {
            throw new \LogicException("The secret property $this->id holds one value and is not required");
        }
        if (($value === null) || ($value === '')) {
            return '';
        }
        if (!is_string($value) || !Seal::isSealed($value)) {
            throw new \LogicException("The secret property $this->id holds no sealed value - set it by AA_Object::setSecret()");
        }
        return $value;
    }

    /** @return string - table, where the property would be stored */
    public static function storageType($type): string  // AA_Object needs to access the method
    {
        switch ($type) {
            case 'string':
            case 'secret':
            case 'text':   return 'object_text';
            case 'int':
            case 'bool':   return 'object_integer';
            case 'float':  return 'object_float';
        }
        // object_text for serialized object data ...
        return 'object_text';
    }

    /** isMulti function */
    public function isMulti(): bool
    {
        return $this->multi;
    }

    /** isRequired function */
    public function isRequired(): bool
    {
        return $this->required && !in_array(trim($this->id, '.'), ['short_id','status_code','post_date','last_edit','display_count','disc_count','disc_app','moved2active']);
    }

    /** isPersistent function */
    public function isPersistent(): bool
    {
        return $this->persistent;
    }

    /** save property to the database
     *
     * @param $value
     * @param $priority
     *
     * @throws Exception
     */
    public function save($value, $object_id, $owner_id = ''): bool
    {
        $ret = true;
        if ($this->isMulti()) {
            if (is_array($value)) {
                // all keys are numeric
                foreach ($value as $k => $v) {
                    $ret &= $this->_saveSingle($v, $object_id, $k, $owner_id);
                }
                //            } elseif (!empty($value)) {
                //                throw new Exception('Property marked as multi but do not contain array value');
                //            not necessary - we must call validate before object saving,
                //            so this kind of thing is already spotted
            }
        } else {
            $ret = $this->_saveSingle($value, $object_id, 0, $owner_id);
        }
        return $ret;
    }

    /** _saveRow function
     * @param $property_id
     * @param $value
     * @param $type
     * @param $priority
     * @return bool
     * @throws Exception
     */
    private function _saveSingle($value, $object_id, $priority, $owner_id): bool
    {
        //      not necessary - we must call validate before object saving,
        //      so this kind of thig is already spotted
        //      if ( is_array($value) ) {
        //          throw new Exception('Property marked as scalar (not multi) but contain array value');
        //      }

        // Property type - text | int | bool | float | <class_name>
        if (!$this->isObject()) {
            self::_saveRow($this->id, $this->isSecret() ? $this->storedSecret($value) : $value, $this->type, $object_id, $priority);
            return true;
        }

        if (empty($value)) {
            return true;
        }

        if ($value instanceof \AA_Object) {
            //  this property is object - so save it (the id of the object is returned)
            $value->setOwnerId($owner_id);
            $sub_object_id = $value->save();
            // if not saved, then it returns null
            if (!$sub_object_id) {
                return false;
            }
            self::_saveRow($this->id, $sub_object_id, 'text', $object_id, $priority);
            return true;
        }

        if ($value instanceof \AA_Storable) {
            self::_saveRow($this->id, serialize($value->getState()), $this->type, $object_id, $priority);
            return true;
        }
        throw new \RuntimeException('object is not AA_Storable - ', $this->id);
    }

    /** _saveRow function
     * @param $property_id
     * @param $value
     * @param $type
     * @param $priority
     */
    private static function _saveRow($property_id, $value, $type, $object_id, $priority = 0): void
    {
        // (string): a null is stored as ''/0, an array as 'Array'/0 - Metabase would leave a null column out and cast an array to 1
        AA::Metabase()->doInsert(self::storageType($type), ['object_id' => (string) $object_id, 'priority' => $priority, 'property' => (string) $property_id, 'value' => (string) $value]);
    }
}

/** Base class for formatters (like HTML/Plain text/wiki/Texy/...)
*   Currently we use just HTML and Plain text
*/
class AA_Formatters
{
    public const RAW = 1;   // former HTML - see constants.php - FLAG_HTML

    public const TEXT2HTML = 0;   // default

    /** bit-field representing, which formatters we want to show. 65535
     *   means "all standard formatters", which means all 16 standard formatters.
     *   We use just two, at this moment - HTML (=1) and PLAIN (=2)
     *   (we will continue on bit basis, so next formatter would be xxx (=4))
     */
    public const STANDARD_FORMATTERS = 1;   // default  0 | 1 -  TEXT2HTML | RAW | ... (will be increased up to 65535 after adding 128 - TEXY, ....)

    /** @returns string id of formatter */
    public static function getType(int $formatter): string
    {
        return ($formatter === 1) ? 'html' : 'plain';
    }

    /**
     * @return array[]
     */
    protected static function getFormatters(): array
    {
        static $formatters = null;
        if (is_null($formatters)) {
            $formatters = [
                1 => ['RAW', _m("HTML")],
                0 => ['TEXT2HTML', _m("Plain text")],
            ];
        }
        return $formatters;
    }

    /** html_radio function
     * Prints html/plan_text radiobutton
     * @param string      $varname - name of widget variable
     * @param AA_Property $aa_property
     * @param AA_Value    $value
     * @return string
     */
    public static function getFormattersRadio($basevarname, $aa_property, $value): string
    {
        if (!($contenttypes = $aa_property->getContentTypeSwitches())) {
            return self::getHiddenFormatters($basevarname, $aa_property, $value);
        }
        $formatters = self::getFormatters();
        $flag_frmtr = self::getCurrentFormatter($value, $aa_property);

        $ret  = '<div class=aa-formatters>';
        foreach ($formatters as $bit => $formdef) {
            if ($bit === 0 || $contenttypes & $bit) {
                $ret .= ' <label><input type=radio name="' . $basevarname . '[flag]" value="' . $bit . '"' . (($flag_frmtr == $bit) ? ' checked' : '') . '>' . $formdef[1] . '</label>';
            }
        }
        $ret .= '</div>';

        //$htmlareaedit= "<a href=\"javascript:openHTMLAreaFullscreen('".$varname."');\">"._m("Edit in Editor")."</a>"; // used for HTMLArea

        //// conversions menu
        // if ($convertor = ($convert ? $this->get_convertors() : false) ) {
        //     $this->echovar($convertor,   'conv');
        // }

        return $ret;
    }

    /**
     * Prints hidden formatter flag, if necessary
     * @param string      $varname - name of widget variable
     * @param AA_Property $aa_property
     * @param AA_Value    $value
     * @return string
     */
    public static function getHiddenFormatters($basevarname, $aa_property, $value, ?int $set_to = null): string
    {
        $flag_frmtr  = $set_to ?? self::getCurrentFormatter($value, $aa_property);
        return $flag_frmtr ? '<input type=hidden name="' . $basevarname . '[flag]" value="' . $flag_frmtr . '">' : '';
    }

    /** returns current formatter flag to set on widget
     * @param AA_Value    $value
     * @param AA_Property $aa_property
     * @return int
     */
    public static function getCurrentFormatter($value, $aa_property): int
    {
        return $value->isEmpty() ? $aa_property->getContentTypeDefault() : ($value->getFlag() & self::STANDARD_FORMATTERS);
    }

}

//class AA_Formatter {
//
//}
//
//class AA_Formatter_Raw extends AA_Formatter {
//    const BIT_VALUE = 1;
//
//}
