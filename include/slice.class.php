<?php

/**
 * A class for manipulating slices
 *
 * PHP version 7.2+
 *
 * LICENSE: This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program (LICENSE); if not, write to the Free Software
 * Foundation, Inc., 59 Temple Place, Suite 330, Boston, MA  02111-1307  USA
 *
 * @version   $Id$
 * @author    Mitra Ardron <mitra@mitra.biz>
 * @license   http://opensource.org/licenses/gpl-license.php GNU Public License
 * @copyright Copyright (C) 1999, 2000 Association for Progressive Communications
 * @link      https://www.apc.org/ APC
*/

// A class for manipulating slices
//
// Author and Maintainer: Mitra mitra@mitra.biz
//
// It is intended - and you are welcome - to extend this to bring into
// one place the functions for working with slices.
//
// A design goal is to use lazy-evaluation wherever possible, i.e. to only
// go to the database when something is needed.

use AA\Credential\Service;
use AA\IO\DB\DB_AA;
use AA\Util\ArrTrait;
use AA\Util\ChangesMonitor;
use AA\Util\FormToken;
use AA\Util\Langs;
use AA\Util\Searchfields;
use AA\Util\SingletonTrait;
use AA\Util\Txt;
use AA\Widget\ChbWidget;
use AA\Widget\Widget;

require_once __DIR__ . "/zids.php"; // Pack and unpack ids

class AA_Moduleconfig
{
    public function __construct(
        protected string $type,
        protected string $name,
        protected string $class,
        protected string $dir,
        protected string $menu,
        protected array  $langs,
        protected bool   $use_templates,
    ) {}

    public function get($prop): string|array|bool
    {
        return match ($prop) {
            'type', 'name', 'class', 'dir', 'menu', 'langs', 'use_templates' => $this->$prop,
            'letter' => $this->type[0],
            'url'    => $this->dir . 'index.php',
            default  => '',
        };
    }
}

class AA_Moduleregistry implements IteratorAggregate, ArrayAccess, Countable
{
    use ArrTrait;
    use SingletonTrait;

    /** array of the values */
    protected array $arr = [];

    private function __construct()
    {
        $this->registerModules();
    }

    private function registerModules(): void
    {
        // Get all declared classes
        $classes = ["AA_Slice", ...array_values(AA_Components::getClassNames('AA_Module_'))];

        // call getModuleconfig() on each class
        /** @var class-string<AA_Module> $class */
        foreach ($classes as $class) {
            $conf = $class::getModuleconfig();
            $this->arr[$conf->get('type')] = $conf;
        }
    }

    /** Returns 'name', 'class', 'dir', 'url', 'menu', 'langs', 'use_templates', 'letter' for module types 'S', 'W', 'Links', ...
     * @see AA_Module::getModuleInfo() for info based on module_id)
     * */
    public static function info(string $type, string $info): string|array|bool
    {
        return static::singleton()[$type]?->get($info) ?? '';
    }

    /** Module type whose directory holds the script ('modules/site/index.php' -> 'W'), 'S' for any other page
     * @param string $script  path relative to the AA root
     */
    public static function typeOfScript(string $script): string
    {
        foreach (static::singleton() as $type => $conf) {
            // a module with the slice menu (Jump) has no admin of its own - its pages run in a slice
            if (str_starts_with($script, $conf->get('dir')) && ($conf->get('menu') !== 'include/menu.php')) {
                return $type;
            }
        }
        return 'S';
    }
}


abstract class AA_Module
{
    /** define, which class is used for module setting - like AA_Modulesettings_Slice */
    protected const SETTING_CLASS = '';
    protected const SETTING_TABLE = '';

    /** array of already constructed modules */
    protected static array $_modules     = [];  // Array unpacked module id -> AA_Module object
    /** @var array  mark as used for cache - in case we use the module, but do not need $module object itself - like in views  */
    protected static array $_used4cache   = [];

    protected string $module_id;
    protected ?array $module_setting = null;         // Array of module settings
    protected ?array $table_setting = null;          // Array of specific table settings
    protected $moduleobject_setting = false;          // module settings object

    /** it is better to call it using getModule() - $site = AA_Module_Site::getModule($module_id);
     */
    public function __construct(string $id)
    {
        $this->module_id            = $id;
    }

    abstract public static function getModuleconfig(): AA_Moduleconfig;

    /** The outside services a module of this type may have keys of its own for - the page Keys of services
     *  (admin/se_keys.php) offers them. Built at call time, so the texts are in the user's language.
     *  @return list<Service>
     */
    public static function credentialServices(): array
    {
        return [];
    }

    /** Module name as stored - RAW, not escaped. Escape at the point of use, or call
     *  getModuleNameSafe() below for HTML output. Called as:
     *   $name = AA_Module_Site::getModuleName($module_id)
     *   $name = AA_Slice::getModuleName($module_id)
     *
     * The class it is called on does not matter - the name lives in the same `module` column
     * for every module type (see the note at getModule()).
     *
     * @param  $module_id
     * @return string  the raw name; '' for an unknown or malformed id
     */
    public static function getModuleName($module_id): string
    {
        return AA_Module::getModule($module_id)?->getName() ?? '';
    }

    /** Module name escaped for HTML, optionally rendered as a link to the module's admin page.
     *  The HTML-context counterpart of getModuleName(). Called as:
     *   $name = AA_Slice::getModuleNameSafe($module_id)
     *   $name = AA_Module::getModuleNameSafe($module_id, IfSlPerm(PS_FIELDS, $module_id), 'admin/se_inputform.php', ['fid' => $fid])
     *
     * @param      $module_id
     * @param bool $link  wrap the name in a link to the module (or to $page)
     * @return string  HTML
     */
    public static function getModuleNameSafe($module_id, bool $link = false, ?string $page = null, array $params = []): string
    {
        if (!($module = AA_Module::getModule($module_id))) {
            return '';
        }
        $name = Txt::safe($module->getName());
        return $link ? a_href(static::getModuleUrl($module_id, $page, $params), $name) : $name;
    }

    /** Module switch url
     * @param $module_id
     * @return string
     */
    public static function getModuleUrl($module_id, ?string $page = null, array $params = []): string
    {
        return get_aa_url($page ?? AA_Module::getModuleInfo('url', $module_id), array_merge(['change_id' => $module_id], $params));
    }

    /** get module - called as:
     *   $site        = AA_Module_Site::getModule($module_id)
     *   $slice       = AA_Slice::getModule($module_id)
     *   $some_module = AA_Module::getModule($module_id)  // this is not recommended - we usually know which module it should be
     *
     * The class of the instance follows the module type in the database, never the class it is
     * asked through - AA_Module::$_modules caches one instance per module id for all callers.
     * So a mismatched call gives the object of the real class, which is why the native return
     * type has to be ?AA_Module and not ?static (?static ends in a TypeError); the @return below
     * describes the usual, matching call and keeps the type known to callers.
     *
     * @param  string  $module_id
     *
     * @return static|null
     */
    public static function getModule($module_id): ?AA_Module
    {
        if (!is_long_id($module_id)) {
            return null;
        }
        if (!isset(AA_Module::$_modules[$module_id])) {
            if (!($class = AA_Module::getModuleInfo('class', $module_id))) {
                return null;
            }
            AA_Module::$_modules[$module_id] =  new $class($module_id);
        }
        return AA_Module::$_modules[$module_id];
    }

    /** Module of the class it is asked through, or null - the null check getModule() looks like it does:
     *   $site = AA_Module_Site::getOwnModule($module_id)   // a slice id gives null, not an AA_Slice
     *
     * Use it wherever the id comes from a request or from old data, before calling anything the
     * class adds to AA_Module - getModule() follows the module type in the database, so a
     * mismatched id ends in "Call to undefined method" (see its note above).
     *
     * It is a class check, not a not-found check: getModuleInfo() resolves an unknown id to type 'S',
     * so AA_Slice::getOwnModule() still builds an AA_Slice for a module that does not exist.
     *
     * @param  string  $module_id
     * @return static|null
     */
    public static function getOwnModule($module_id): ?static
    {
        $module = static::getModule($module_id);
        return ($module instanceof static) ? $module : null;
    }

    /** the packed id of the module new ones of the type are copied from when none is chosen; '' = the type has none */
    public const TEMPLATE_ID = '';

    /** May the logged-in user copy a new module of this type from $template_id? A copy hands out the
     *  definition of the source (fields, views, page code), so only a module of the type (s)he
     *  administers, or one meant to be copied - isPublicTemplate(). */
    public static function mayCopyFrom(string $template_id): bool
    {
        if (!is_long_id($template_id)) {
            return false;
        }
        return (static::getOwnModule($template_id) && IfSlPerm(PS_EDIT, $template_id)) || static::isPublicTemplate($template_id);
    }

    /** What the add page offers to copy a new module of $type from (id => name), as mayCopyFrom() of the
     *  type decides: the modules the user administers and the default template of the type. */
    public static function copySources(string $type): array
    {
        $sources = self::getUserModules($type, PS_EDIT);
        $default = (string) constant(AA_Moduleregistry::info($type, 'class') . '::TEMPLATE_ID');
        if (($default !== '') && !isset($sources[unpack_id($default)]) && (($name = self::getModuleName(unpack_id($default))) !== '')) {
            $sources[unpack_id($default)] = $name;
        }
        return $sources;
    }

    /** a module anybody who may add modules may copy: the default template of the type */
    protected static function isPublicTemplate(string $template_id): bool
    {
        return (static::TEMPLATE_ID !== '') && ($template_id === unpack_id(static::TEMPLATE_ID));
    }

    /** The template[<type>] parameter of the module's modedit.php ('x' + id): a module created without a
     *  chosen template ($adding - no_slice_id of the request) is copied from the default one. */
    public static function templateParam(string $param, bool $adding): string
    {
        return (($param === '') && $adding && (static::TEMPLATE_ID !== '')) ? 'x' . unpack_id(static::TEMPLATE_ID) : $param;
    }


    /** AA_Module::getModules() function
     * @param string $type      - S | W | Alerts | J | P | Links
     * @param bool   $validonly - not deleted or all
     * @param array  $sort      - default ['priority','name']
     * @return array module id => name
     */
    public static function getModules(string $type, bool $validonly = false, array $sort = []): array
    {
        $conds = [];
        if ($type) {
            $conds[] = ['type', $type];
        }
        if ($validonly) {
            $conds[] = ['deleted', 0, 'i'];
        }
        if (!$sort) {
            $sort = ['priority','name'];
        }
        return DB_AA::select(['unpackid' => 'name'], 'SELECT LOWER(HEX(`id`)) AS unpackid, `name` FROM `module`', $conds, $sort);
    }

    /** Module the admin switches to when the request brings none the user can access (init_page.php):
     *  the first one of the page's $type, else the first slice, else the last module of any type.
     *  AA Core Fields slice is never the first choice.
     * @param array  $modules  module id => ['type' => ...], in menu order - non-empty
     * @param string $type     module type of the page - AA_Moduleregistry::typeOfScript()
     */
    public static function getFallbackModuleId(array $modules, string $type): string
    {
        foreach ([$type, 'S'] as $t) {
            foreach ($modules as $mid => $module) {
                if ($module['type'] === $t && $mid !== '41415f436f72655f4669656c64732e2e') {
                    return $mid;
                }
            }
        }
        return array_key_last($modules);
    }

    /** The page being run, relative to the AA root ('admin/se_users.php'); '' when no included file lies
     *  in AA. Not simply the first included file: under php-cgi an auto_prepend_file comes before the page.
     * @param string[] $included_files  get_included_files()
     * @param string   $aa_root         the AA root with symlinks resolved - dirname(__DIR__) in include/
     */
    public static function pageScript(array $included_files, string $aa_root): string
    {
        $root = rtrim($aa_root, '/') . '/';
        foreach ($included_files as $file) {
            $path = (string) realpath($file);
            if (str_starts_with($path, $root)) {
                return substr($path, strlen($root));
            }
        }
        return '';
    }

    /** May the current user run the admin page $script with this module selected? init_page.php
     *  asks before every page and sends a refusal to the module's own page (which must never be
     *  refused). The generic pages (admin/*, central/*) read the role letters as slice rights - a
     *  type whose letters mean something else lists here what its users may open.
     * @param string $script     page path relative to the AA root ('admin/se_users.php')
     * @param string $module_id  the selected module (unpacked)
     */
    public static function mayRunPage(string $script, string $module_id): bool
    {
        return true;
    }

    /** mayRunPage() of the type of $module_id - what init_page.php asks, and a page about another page
     *  it links to. No module, or a type AA no longer knows, runs as a slice and refuses nothing.
     */
    public static function mayRunPageOn(string $script, ?string $module_id): bool
    {
        $module = self::getModule($module_id);
        return !$module || $module::mayRunPage($script, (string) $module_id);
    }

    /** Should init_page.php answer a refused page in place rather than send it to the module's own page?
     *  Yes when it is that page - as resolved, or as the server runs it (an auto_prepend_file inside the
     *  AA tree resolves first) - or when it could not be named: the redirect would be refused in a circle.
     * @param string $script       the page as pageScript() resolved it
     * @param string $script_name  $_SERVER['SCRIPT_NAME']
     * @param string $module_url   the module's own page - getModuleInfo('url')
     */
    public static function refuseInPlace(string $script, string $script_name, string $module_url): bool
    {
        return ($script === '') || ($script === $module_url) || str_ends_with($script_name, '/' . $module_url);
    }

    /** Returns 'class', 'url', 'menu', 'letter' for module
     *
     * @param $info string  - 'class' | 'url' | 'menu' | 'letter' | 'type'
     * @param $module_id string
     *
     * @return string
     */
    public static function getModuleInfo(string $info, $module_id): string
    {
        static $_module_types = [];

        if (empty($_module_types)) {
            $_module_types = DB_AA::select(['unpackid' => 'type'], 'SELECT LOWER(HEX(`id`)) AS unpackid, `type` FROM `module`');
        }

        $type = ($_module_types[$module_id] ?? '') ?: 'S';   // unknown module id (or no type) = slice
        return ($info === 'type') ? $type : AA_Moduleregistry::info($type, $info);
    }

    /** AA_Module::getModuleType function
     * @param $module_id
     * @return string     - S | W | Alerts | J | P | Links
     */
    public static function getModuleType($module_id): string
    {
        return self::getModuleInfo('type', $module_id);
    }

    /** AA_Module::deleteModules function
     * @param array $module_ids
     * @return bool
     */
    public static function deleteModules(array $module_ids): bool
    {
        foreach ($module_ids as $module_id) {
            /** @var class-string<AA_Module> $class name - it is a string name of class */
            if (!is_long_id($module_id) || !($class = AA_Module::getModuleInfo('class', $module_id))) {
                return false;     // _m("No such module.")
            }
            if (!$class::_deleteModules([$module_id])) {
                return false;
            }

            AA_Object::deleteObjects(AA_Object::getOwnersObjects($module_id));

            // delete module from module table
            DB_AA::delete_low_priority('module', [['id', $module_id, 'l']]);
            AA::$perm->delPermObject($module_id, "slice");   // delete module from permission system
            // last: a page rendered while the rows were still there is stored with the module's tag
            AA::Pagecache()->invalidateFor($module_id);
        }
        return true;
    }

    public static function _deleteModules(array $module_ids): bool
    {
        return true;
    }

    /** getModuleProperty function
     *  static function
     * @param $module_id
     * @param $prop
     */
    public static function getModuleProperty($module_id, $prop)
    {
        return AA_Module::getModule($module_id)?->getProperty($prop);
    }

    protected function _isModuleTableProperty($prop): bool
    {
        return AA::Metabase()->isColumn('module', $prop);
    }

    protected function _getModuleTableProperty($prop)
    {
        if (is_null($this->module_setting)) {
            $this->module_setting = DB_AA::select1('', 'SELECT name, deleted, slice_url, lang_file, created_at, created_by, owner, app_id, priority, flag FROM `module`', [['id', $this->module_id, 'l']]) ?: [];
        }
        return $this->module_setting[$prop] ?? false;
    }

    protected function _isSpecificTableProperty($prop): bool
    {
        return static::SETTING_TABLE && AA::Metabase()->isColumn(static::SETTING_TABLE, $prop);
    }

    protected function _getSpecificTableProperty($prop)
    {
        if (is_null($this->table_setting)) {
            $this->table_setting = DB_AA::select1('', 'SELECT * FROM `' . static::SETTING_TABLE . '`', [['id', $this->module_id, 'l']]) ?: [];
            if ($this->table_setting) {
                unset($this->table_setting['id']);  // do not use it from here - it is packed - use $this->module_id instead
            }
        }
        return $this->table_setting[$prop] ?? false;
    }

    protected function _isModuleObjectProperty($prop): ?bool
    {
        /** @var class-string<AA_AbstractModulesettings> $class name - it is string name of class */
        $class = static::SETTING_CLASS;
        return empty($class) ? null : $class::isProperty($prop);
    }

    /** Where the module's settings object lives - derived from the class name, so a caller can
     *  look several of them up at once without loading every module.
     */
    public static function getModuleObjectId($module_id): string
    {
        return empty(static::SETTING_CLASS) ? '' : string2id(static::SETTING_CLASS . $module_id);
    }

    protected function _getModuleObjectProperty($prop)
    {
        if ($this->moduleobject_setting === false) {
            // tho object id is derived from SETTING_CLASS name and module_id
            /** @var class-string<AA_AbstractModulesettings> $class name - it is string name of class */
            $class = static::SETTING_CLASS;
            $this->moduleobject_setting = empty(static::SETTING_CLASS) ? null : $class::load(static::getModuleObjectId($this->module_id));
        }
        return $this->moduleobject_setting?->getProperty($prop);
    }

    /** saves the posted module settings form
     *  @return string|null  why the settings were not saved; null - saved or nothing posted */
    public static function processModuleObject($module_id): ?string
    {
        /** @var class-string<AA_AbstractModulesettings> $class name - it is string name of class */
        $class = static::SETTING_CLASS;
        if ($module_id && !empty($class)) {
            // make sure the slicesettings object for this slice exists
            $modulesetings_id = static::getModuleObjectId($module_id);
            if (is_null($class::load($modulesetings_id))) {
                $modulesetings = new $class();
                $modulesetings->setNew($modulesetings_id, $module_id);
                $modulesetings->save();
            }

            $form = AA_Form::factoryForm($class, $modulesetings_id, $module_id);
            if ($form->process($_POST['aa'] ?? []) === AA_Form::REFUSED) {
                return $form->getError();
            }
        }
        return null;
    }

    public static function getModuleObjectForm($module_id): string
    {
        /** @var class-string<AA_AbstractModulesettings> $class name - it is string name of class */
        $class = static::SETTING_CLASS;
        if ($module_id && !empty($class)) {
            try {
                return AA_Form::factoryForm($class, static::getModuleObjectId($module_id), $module_id)->getObjectEditHtml(true);
            } catch (Exception $e) {
                return MsgErr(_m('Error while loading module settings form:') . ' ' . $e->getMessage());
            }
        }
        return '';
    }

    /**
     * @param array $used4cache
     */
    public static function mark4cache(array $used4cache): void
    {
        self::$_used4cache = array_merge(self::$_used4cache, $used4cache);
    }

    /** get module ID   */
    public function getId(): string
    {
        return $this->module_id; // Return a 32 character id
    }

    public function getName(): string
    {
        return Txt::decoratedName((string) $this->_getModuleTableProperty('name'), $this->deleted());
    }

    /** Checks, if the module_id is OK and the slice is not deleted */
    public function isValid(): bool
    {
        return !$this->deleted() && $this->module_setting; // $this->deleted() loads also $this->module_setting and we have to test if the module even exists
    }

    /** Checks, if the module_id is OK and the slice is not deleted  */
    public function deleted()
    {
        return $this->_getModuleTableProperty('deleted');
    }

    public function getProperty($prop)
    {
        if ($this->_isSpecificTableProperty($prop)) {
            return $this->_getSpecificTableProperty($prop);
        }
        if ($this->_isModuleTableProperty($prop)) {
            return $this->_getModuleTableProperty($prop);
        }
        if ($this->_isModuleObjectProperty($prop)) {
            return $this->_getModuleObjectProperty($prop);
        }
        return null;
    }

    /**
     *  Returns lang code ('cz', 'en', 'en-utf8', 'de',...)
     */
    public function getLang(): string
    {
        return Langs::getLang($this->_getModuleTableProperty('lang_file'));
    }

    /**
     *  Returns character encoding for the slice ('windows-1250', ...)
     */
    public function getCharset(): string
    {
        return Langs::getCharset($this->getLang());   // like 'windows-1250'
    }

    public function getDefaultLang(): string
    {
        return $this->getLang();
    }

    public static function getUsedModules(): array
    {
        return array_unique(array_merge(self::$_used4cache, array_keys(AA_Module::$_modules)));
    }

    /**
     * @param  string  $module_type
     * @param  string  $perm         the permission the user must have in the module
     *
     * @return array id => name of current user's modules
     */
    public static function getUserModules($module_type = '', string $perm = PS_EDIT_SELF_ITEMS): array
    {

        $all_modules = self::getModules($module_type, true);
        $user_id     =  AuthGetUid();

        return array_filter($all_modules, static fn($mid) => CheckPerms($user_id, 'slice', $mid, $perm), ARRAY_FILTER_USE_KEY);
    }

    /**
     * @param array $module_ids
     * @param bool  $with_deleted - keep the deleted modules too; ids no longer in the module table go anyway
     * @return array - clean list of active (not deleted, unless asked) unique modules
     */
    public static function filterActive(array $module_ids, bool $with_deleted = false): array
    {
        static $modules = [];
        $modules[(int) $with_deleted] ??= array_keys(self::getModules('', !$with_deleted, ['created_at-']));
        return array_intersect($modules[(int) $with_deleted], $module_ids);    // do not change the order - this way it is always unique
    }

    /** find all sites, where the module belongs
     * @param string $module_id
     * @return array
     */
    public static function belongsToSites(string $module_id): array
    {
        // the sites not deleted, the newest first (the id settles those made in the same second: the order decides whose key is used)
        return array_values(array_unique(DB_AA::select('', 'SELECT LOWER(HEX(relation.source_id)) AS unpackid FROM relation, module', [
            ['relation.destination_id', $module_id, 'l'], ['relation.flag', REL_FLAG_MODULE_DEPEND, 'i'], ['module.id', 'relation.source_id', 'j'], ['module.deleted', 0, 'i'],
        ], ['module.created_at-', 'module.id-'])));
    }
}

class AA_Slice extends AA_Module
{
    protected $name;                   // The name of the slice
    protected $fields;                 // 2 member array( $fields, $prifields)
    protected $dynamic_fields;         // 2 member array( $fields, $prifields) == slice_fields
    protected $dynamic_setting = null; // dynamic slice setting fields stored in content table

    protected $feeding_tree = null;     // graph of feeds

    protected const SETTING_CLASS = 'AA_Modulesettings_Slice';
    protected const SETTING_TABLE = 'slice';

    /** slices marked as templates (slice.template, set by a superadmin) are for everybody - unless the
     *  copy would give its editors the items of a slice the user may not edit (relatedEditTargets()) */
    protected static function isPublicTemplate(string $template_id): bool
    {
        if (!DB_AA::test('slice', [['id', $template_id, 'l'], ['template', 1, 'i'], ['deleted', 1, '<>']])) {
            return false;
        }
        return array_all(self::relatedEditTargets($template_id), static fn(string $target): bool => IfSlPerm(PS_EDIT_ALL_ITEMS, $target));
    }

    /** The slices whose items the related-item fields of $slice_id edit (RelatedItemEditTarget()): the
     *  editors of $slice_id - and of its copy - may edit them (IsItemEditable()).
     *  @return string[] */
    public static function relatedEditTargets(string $slice_id): array
    {
        $slice   = self::getOwnModule($slice_id);
        $targets = [];
        foreach (DB_AA::select('id', 'SELECT id FROM `field`', [['slice_id', $slice_id, 'l'], ['input_show_func', '#sLiCe-', 'CONTAIN']]) as $field_id) {
            if (($target = RelatedItemEditTarget($slice?->getWidget($field_id))) !== '') {
                $targets[$target] = $target;
            }
        }
        return array_values($targets);
    }

    /** a stored, not deleted slice - unlike getOwnModule() (a class check, an unknown id still builds
     *  an AA_Slice) and AA_Module::getModuleType() (an unknown id is 'S'). The letters of the rights mean
     *  other things in other module types, so a right on an id says nothing about it being a slice.
     */
    public static function isStoredSlice(string $id): bool
    {
        if (!is_long_id($id)) {
            return false;
        }
        $type = DB_AA::select1('type', 'SELECT `type` FROM `module`', [['id', $id, 'l'], ['deleted', 0, 'i']]);
        return ($type !== false) && (((string) $type ?: 'S') === 'S');   // no type - an old slice
    }

    // computed values form slice fields
    public $show_func_used; // used show functions in the input form

    /** @var ?array<string, true> see protectedFieldIds() */
    private ?array $protected_field_ids = null;

    /**
     * @param  string  $module_id
     */
    public function __construct(string $module_id)
    {
        $this->fields         = AA_Fields::factoryFor($module_id);
        $this->dynamic_fields = AA_Fields::factoryFor($module_id, 1);
        parent::__construct($module_id);
    }

    /** all modules config function
     *  @see AA_Module::getModuleconfig()
     *  @inheritDoc
     */
    public static function getModuleconfig(): AA_Moduleconfig
    {
        return new AA_Moduleconfig('S', _m('Slice'), 'AA_Slice', 'admin/', 'include/menu.php', [], false);
    }

    /** dictation into text fields (AA\Api\Controller\SpeechController), reading items aloud (AA\Tts\Job)
     *  @inheritDoc */
    public static function credentialServices(): array
    {
        return [
            new Service('openai', 'OpenAI', _m('Dictation into text fields set to transcribe through OpenAI'), ['' => _m('API key')], _m('Create it at platform.openai.com in API keys')),
            new Service(AA\Tts\Key::SERVICE, 'Google Text-to-Speech', _m('Reading items aloud into audio files in fields with the Insert function Text to speech'), ['' => _m('API key')], _m('Create it in the Google Cloud console: enable the Cloud Text-to-Speech API for a project with billing, then in APIs & Services - Credentials create an API key and restrict it to that API')),
        ];
    }

    protected function _getSpecificTableProperty($prop)
    {
        if (is_null($this->table_setting)) {
            parent::_getSpecificTableProperty($prop);
            if ($this->table_setting['reading_password']) {
                $this->table_setting['reading_password'] =  AA_Credentials::encrypt($this->table_setting['reading_password']);
            }
        }
        return $this->table_setting[$prop] ?? false;
    }

    /** loadsettingfields function
     *  Load $this from the DB for any of $fields not already loaded
     * @param $force
     */
    public function loadsettingfields($force = false): void
    {
        if (!$force && is_object($this->dynamic_setting)) {
            return;
        }
        $content4id = [];
        foreach (DB_AA::select([], 'SELECT * FROM content', [['item_id', $this->module_id, 'l']], ['content.number']) as $row) {
            // which database field is used (from 05/15/2004 we have FLAG_TEXT_STORED set for text-field-stored values
            $db_field = (($row["text"] != "") || ($row["flag"] & FLAG_TEXT_STORED)) ? 'text' : 'number';
            $content4id[$row["field_id"]][] = [
                "value" => $row[$db_field],
                "flag"  => $row["flag"],
            ];
        }
        $this->dynamic_setting = new ItemContent($content4id);
    }

    /** getProperty function
     *
     * @param $prop
     *
     */
    public function getProperty($prop)
    {
        $ret = parent::getProperty($prop);
        // test slice table property, module table property and moduleobject property
        if (is_null($ret) && AA_Fields::isSliceField($prop)) {
            $this->loadsettingfields();
            $ret = $this->dynamic_setting->getValue($prop);
        }
        return $ret;
    }

    /** The setting "Store item history for N days" as a number: 0 - no history is stored, N - what is
     *  older than N days is deleted, null - the history is kept for good (ALL, empty, anything else).
     */
    public function historyDays(): ?int
    {
        $value = trim((string) $this->getProperty('historylog'));
        // '00' or '0 days' is no zero: a slip in the setting must not switch the history off.
        // Six digits of days are centuries - for good, and more of them would not fit a date.
        return match (true) {
            $value === '0'                                                     => 0,
            ctype_digit($value) && (strlen($value) < 6) && ((int) $value > 0) => (int) $value,
            default                                                            => null,
        };
    }

    /** Gets the slice_ID for the item_ID or '' */
    public static function getSliceIdFromItemId(string $item_id): string
    {
        return DB_AA::select1('usid', 'SELECT LOWER(HEX(`slice_id`)) as usid FROM item', [['id', $item_id, 'l']]) ?: '';
    }

    /**
     * @param string $fname field id
     * @return bool
     */
    public function isField($fname): bool
    {
        return $this->fields->isField($fname);
    }

    /** @return html link to slice
     */
    public function jumpLink(): string
    {
        return a_href(get_admin_url("index.php", ['change_id' => $this->getId()]), $this->getName());
    }

    /** type function
     *
     */
    public function type()
    {
        return $this->getProperty('type');
    }

    /** AA_Slice::getSliceTypes()
     * @return array [type => type name]
     */
    public static function getSliceTypes(): array
    {
        return [
            'News_EN_tmpl....' => _m('Items'),
            'ReaderManagement' => _m('Reader management'),
            '___CodePage' => _m('Code - Pages'),
            '___CodeView' => _m('Code - Views / Snippets'),
            '___Constant' => _m('Constant'),
            '___Translate' => _m('Translations'),
            '___Field' => _m('Field definitions'),
            // 'AA_Core_Fields..' => _m('AA Core'),   // do not return it - it should not be selected
        ];
    }

    /**
     * @return bool
     */
    public function isExpiredContentAllowed(): bool
    {
        return (($this->getProperty('flag') & SLICE_ALLOW_EXPIRED_CONTENT) == SLICE_ALLOW_EXPIRED_CONTENT) || $this->noCheckExpired();  // noCheckExpired is stronger Rule - it disables expired completely
    }

    /**
     * @return bool
     */
    public function isPendingContentAllowed(): bool
    {
        return (($this->getProperty('flag') & SLICE_ALLOW_PENDING_CONTENT) == SLICE_ALLOW_PENDING_CONTENT) || $this->noCheckPending();  // noCheckPending is stronger Rule - it disables pending completely
    }

    /** Should we use pending bin condition - based on nocheck_pending slice setting?
     */
    public function noCheckPending(): bool
    {
        $expr = (string) $this->getProperty('nocheck_pending');
        return !strlen($expr) ? false : ($expr === "1" || AA::Un($expr) === "1");
    }

    /** Should we use expired bin condition - based on nocheck_expired slice setting?
     */
    public function noCheckExpired(bool $suggestion = false): bool
    {
        $expr = (string) $this->getProperty('nocheck_expired');
        return $expr === '' ? $suggestion : ($expr === "1" || AA::Un($expr) === "1");
    }

    /** should we show Pending Bin in AA UI */
    public function noPendingBin(): bool
    {
        return (string) $this->getProperty('nocheck_pending') === '1';
    }
    /** should we show Expired Bin in AA UI */
    public function noExpiredBin(): bool
    {
        return (string) $this->getProperty('nocheck_expired') === '1';
    }

    /** this slice needs tokens for its filler forms - see {formantispam} */
    public function useFormTokens(): bool
    {
        return (string) $this->getProperty('permit_anonymous_post') === '3';
    }

    public function countItemsInBins()
    {
        $now = now('step');
        $ret = ['folder1' => 0, 'folder2' => 0, 'folder3' => 0, 'expired' => 0, 'pending' => 0];

        $ret = array_merge($ret, DB_AA::select(['fldr' => 'cnt'], "SELECT concat('folder',status_code) as fldr, count(*) as cnt FROM item", [['slice_id', $this->module_id, 'l']], null, ['status_code']));
        $ret['expired'] = $this->noExpiredBin() ? 0 : DB_AA::count('item', [
            ['slice_id', $this->module_id, 'l'],
            ['status_code', 1],
            ['expiry_date', $now, '<='],
        ]);
        $ret['pending'] = $this->noPendingBin() ? 0 : DB_AA::count('item', [
            ['slice_id', $this->module_id, 'l'],
            ['status_code', 1],
            ['publish_date', $now, '>'],
            ['expiry_date', $now, '>'],
        ]);
        $ret['app']     = $ret['folder1'] - ($this->noCheckPending() ? 0 : $ret['pending']) - ($this->noCheckExpired() ? 0 : $ret['expired']);

        return $ret;
    }

    /** AA_Slice::_deleteModules() function - called automatically form AA_Module::deleteModules()
     * @param array $module_ids
     * @return bool
     */
    public static function _deleteModules(array $module_ids): bool
    {
        if (!count($module_ids)) {
            return false;     // _m("No such module.")
        }
        // deletes from content, offline and relation tables
        AA_Items::deleteItems(new zids(DB_AA::select('id', 'SELECT id FROM `item`', [['slice_id', $module_ids, 'l']]), 'p'));

        // now performed in AA_Items::deleteItems
        // DB_AA::delete_low_priority('item',  array(array('slice_id', $module_ids, 'l')));

        DB_AA::delete_low_priority('alerts_collection', [['slice_id',        $module_ids, 'l']]);
        DB_AA::delete_low_priority('constant_slice', [['slice_id',        $module_ids, 'l']]);
        DB_AA::delete_low_priority('email', [['owner_module_id', $module_ids, 'l']]);
        DB_AA::delete_low_priority('email_notify', [['slice_id',        $module_ids, 'l']]);
        DB_AA::delete_low_priority('external_feeds', [['slice_id',        $module_ids, 'l']]);
        DB_AA::delete_low_priority('feedmap', [['from_slice_id',   $module_ids, 'l']]);
        DB_AA::delete_low_priority('feedmap', [['to_slice_id',     $module_ids, 'l']]);
        DB_AA::delete_low_priority('feedperms', [['from_id',         $module_ids, 'l']]);
        DB_AA::delete_low_priority('feedperms', [['to_id',           $module_ids, 'l']]);
        DB_AA::delete_low_priority('field', [['slice_id',        $module_ids, 'l']]);
        DB_AA::delete_low_priority('jump', [['dest_slice_id',   $module_ids, 'l']]);
        if (DB_AA::exists_table('mysql_auth_group')) {
            DB_AA::delete_low_priority('mysql_auth_group', [['slice_id',        $module_ids, 'l']]);
        }
        if (DB_AA::exists_table('mysql_auth_userinfo')) {
            DB_AA::delete_low_priority('mysql_auth_userinfo', [['slice_id',        $module_ids, 'l']]);
        }
        DB_AA::delete_low_priority('profile', [['slice_id',        $module_ids, 'l']]);
        DB_AA::delete_low_priority('rssfeeds', [['slice_id',        $module_ids, 'l']]);
        DB_AA::delete_low_priority('slice', [['id',              $module_ids, 'l']]);
        DB_AA::delete_low_priority('view', [['slice_id',        $module_ids, 'l']]);

        // consider also to delete this - see ConvertSliceEncoding.php
        // $ret[] = "UPDATE `alerts_filter` SET " . $this->constructSet($this->getTextCols('alerts_filter')) . " WHERE `vid` IN ( SELECT `id` FROM `view` WHERE " . sqlin('slice_id', $modules, true) . ")";;
        // $ret[] = "UPDATE `constant` SET " . $this->constructSet($this->getTextCols('constant')) . " WHERE `group_id` IN ( SELECT `group_id` FROM `constant_slice` WHERE " . sqlin('slice_id', $modules, true) . ")";
        // $ret[] = "UPDATE `ef_categories` SET " . $this->constructSet($this->getTextCols('ef_categories')) . " WHERE `target_category_id` IN ( SELECT `id` FROM `constant` WHERE `group_id` IN ( SELECT `group_id` FROM `constant_slice` WHERE " . sqlin('slice_id', $modules, true) . "))";

        return true;
    }

    /** getFields function
     * @param bool $dynamic_fields
     * @return AA_Fields
     */
    public function getFields($dynamic_fields = false): AA_Fields
    {
        return $dynamic_fields ? $this->dynamic_fields : $this->fields;
    }

    /** getField function
     */
    public function getField($field_id): ?AA_Field
    {
        return $this->fields->getField($field_id);
    }

    /** @return array<string, true> ids of the fields whose values AA never shows (AA_Field::isProtected()) as keys */
    public function protectedFieldIds(): array
    {
        return $this->protected_field_ids ??= AA_Field::protectedIds($this->getFields());
    }

    /**
     * protectedFieldIds() of each slice, without building the fields of the slices that have not built them:
     * one query on `field` answers for all of them. Conditions and sorts ask it across all the listed slices
     * (a router looks a path up in all the slices of a site), and building their fields took ~1 ms a slice.
     * A slice whose fields another slice defines (fieldslice) builds them - its rows in `field` are not all.
     * A single unbuilt slice builds them too.
     * @param string[] $slice_ids
     * @return array<string, array<string, true>> slice id => protected field ids as keys, in the order given
     */
    public static function protectedFieldIdsOf(array $slice_ids): array
    {
        $ret = $unbuilt = [];
        foreach ($slice_ids as $slice_id) {
            $slice_id = (string) $slice_id;
            if (!($slice = self::getOwnModule($slice_id))) {
                $ret[$slice_id] = [];
            } elseif (($slice->protected_field_ids === null) && !$slice->getFields()->isLoaded()) {
                $ret[$slice_id]     = null;    // keeps the order
                $unbuilt[$slice_id] = $slice;
            } else {
                $ret[$slice_id] = $slice->protectedFieldIds();
            }
        }
        $object_ids = [];
        foreach ($unbuilt as $slice_id => $slice) {
            if ($slice->moduleobject_setting === false) {
                $object_ids[self::getModuleObjectId($slice_id)] = $slice_id;
            } elseif (is_long_id((string) $slice->_getModuleObjectProperty('fieldslice'))) {   // settings already read
                $ret[$slice_id] = $slice->protectedFieldIds();
                unset($unbuilt[$slice_id]);
            }
        }
        if (count($unbuilt) <= 1) {
            // one slice: building its fields is no more queries than asking apart, and its output mostly needs them
            foreach ($unbuilt as $slice_id => $slice) {
                $ret[$slice_id] = $slice->protectedFieldIds();
            }
            return $ret;
        }
        foreach ($object_ids ? AA_Object::loadProperties(array_keys($object_ids), 'fieldslice') : [] as $object_id => $values) {
            // any slice id among the rows - load() reads one of them, so a doubt builds the fields
            if (array_filter($values, static fn($value): bool => is_long_id((string) $value))) {
                $slice_id       = $object_ids[$object_id];
                $ret[$slice_id] = $unbuilt[$slice_id]->protectedFieldIds();
                unset($unbuilt[$slice_id]);
            }
        }
        foreach (AA_Fields::protectedIdsOf(array_keys($unbuilt)) as $slice_id => $ids) {
            $ret[$slice_id] = $unbuilt[$slice_id]->protected_field_ids = $ids;
        }
        return $ret;
    }

    /**
     * @param $field_id
     *
     * @return Widget|null
     */
    public function getWidget($field_id): ?Widget
    {
        return $this->getField($field_id)?->getWidget();
    }

    /** @return array of two letters shortcuts for languages used in this slice for translations - array('en','cz','es')
     */
    public function getTranslations(): array
    {
        return (array) $this->getProperty('translations');
    }

    /** for translated fields - if not translated, use default language of the module */
    public function getDefaultLang(): string
    {
        return ($translations = $this->getTranslations()) ? $translations[0] : $this->getLang();
    }

    /** url for the item for preview and seo field link */
    public function getPreviewUrl(string $item_id, bool $fallback_old_sh_itm = false): string
    {
        $item = AA_Item::getItem(new zids($item_id, 'l'));
        if ($item?->getSliceId() !== $this->getId()) {
            return '';
        }

        //header("Content-Security-Policy: default-src * 'unsafe-inline' 'unsafe-eval'");
        //header("Content-Security-Policy: frame-src 'self' http://svetelnykoren.cz/");
        //header("Strict-Transport-Security: max-age=0");

        $url = '';
        if ($preview_url = $this->getProperty('_url_preview....')) {
            $url = $item->unalias($preview_url);
        } elseif (('_#FULL_URL' !== ($preview_url = $item->unalias('_#FULL_URL'))) && str_starts_with($preview_url, 'https://')) {   // not empty and FULL_URL returns full url withj protocol
            $url = $preview_url;
        } elseif ('_#SEO_URL_' !== ($preview_url = $item->unalias('_#SEO_URL_'))) {
            // Contain _#SEO_URL_ already server?
            // we are really looking for the begining of the string - pos = 0
            if (!str_starts_with($preview_url, 'http://') && !str_starts_with($preview_url, 'https://') && !str_starts_with($preview_url, '//')) {
                $preview_url = rtrim($this->getProperty('slice_url'), '/') . '/' . ltrim($preview_url, '/');
            }
            $url = $preview_url;
        } elseif ($fallback_old_sh_itm) {
            $url = get_url($this->getProperty('slice_url'), ['sh_itm' => $item_id]);
        }

        // The candidate may come from raw unaliased item field / slice property content, so only
        // return an absolute http(s) or root-relative URL - it is meant to be dropped straight into
        // an href, and safe()/htmlspecialchars does NOT neutralise a javascript:/data: scheme there.
        // `/(?!/)` rejects protocol-relative `//host` (open redirect); anything else (incl. an
        // unset/empty result) yields '' => no preview link.
        return preg_match('~^(?:https?://|/(?!/))~i', $url) ? $url : '';
    }

    /** find default field for upload to - first file...........x or img_upload.....x or img_src........x field
     */
    public function getDefaultUploadField(): string
    {
        $flds = $this->getFields();
        return (($fid = $flds->firstOfTypeFieldId('file')) || ($fid = $flds->firstOfTypeFieldId('img_upload')) || ($fid = $flds->firstOfTypeFieldId('img_src'))) ? $fid : '';
    }

    /** sql_id function - removed - use DB_AA::select1('', 'SELECT * FROM `slice`', [['id',$slobj->getId(), 'l']]); */
    // function sql_id()      { return q_pack_id($this->module_id); }

    /**
     * @return Searchfields
     */
    public function getSearchfields(): Searchfields
    {
        return $this->fields->getSearchfields();
    }

    /** get_dynamic_setting_content function
     *  Returns slice setting field content in ItemContent object
     * @param $ignore_reading_password
     * @return null|ItemContent
     */
    public function get_dynamic_setting_content($ignore_reading_password = false): ?ItemContent
    {
        if (!$ignore_reading_password) {
            if (!AA_Credentials::singleton()->checkSlice($this->module_id)) {
                if ($GLOBALS['errcheck'] || $GLOBALS['debug']) {
                    huhe(_m("Error: Missing Reading Password"));
                }
                return null;
            }
        }
        $this->loadsettingfields();
        return $this->dynamic_setting;
    }

    /** Recomputes the computed slice setting fields and stores the changed ones; the caller
     *  invalidates the page cache when it gets true. The expressions see the setting fields and
     *  the slice id as {id..............} and {slice_id........}.
     * @return bool  some setting field got a new value
     */
    public function updateComputedSettingFields(): bool
    {
        $this->loadsettingfields(true);
        $content = clone $this->dynamic_setting;   // the ids below must not stay in the setting
        $content->setItemID($this->module_id);
        $content->setSliceID($this->module_id);
        if (!$content->updateComputedFields($this->getFields(true))) {
            return false;
        }
        $this->loadsettingfields(true);
        return true;
    }

    /** the upload directory of slice $slice_id whose fileman_dir is $fileman_dir - getUploadBase() without the slice */
    public static function uploadPathOf(string $slice_id, string $fileman_dir): string
    {
        return self::isFilemanDir($fileman_dir) ? FILEMAN_BASE_DIR . $fileman_dir . '/items' : IMG_UPLOAD_PATH . $slice_id;
    }

    private static function isFilemanDir(string $fileman_dir): bool
    {
        return $fileman_dir && is_dir(FILEMAN_BASE_DIR . $fileman_dir);
    }

    /** Get the base for the file uploads
     */
    public function getUploadBase(): array
    {
        $ret = [];
        $fileman_dir = (string) $this->getProperty('fileman_dir');
        if (self::isFilemanDir($fileman_dir)) {
            $ret['path']  = self::uploadPathOf((string) $this->getId(), $fileman_dir);
            $ret['url']   = FILEMAN_BASE_URL . $fileman_dir . "/items";
            $ret['perms'] = (int) FILEMAN_MODE_DIR;
        } else {
            // files are copied to subdirectory of IMG_UPLOAD_PATH named as slice_id
            $ret['path']  = self::uploadPathOf((string) $this->getId(), $fileman_dir);
            $ret['url']   = get_if($this->getProperty('_upload_url.....'), IMG_UPLOAD_URL . $this->getId());
            $ret['perms'] = (int) IMG_UPLOAD_DIR_MODE;
        }
        return $ret;
    }

    /** Try to transform file path to file url - based on the setting of file uploads or filemanager
     * @param $filename
     * @return string
     */
    public function getUrlFromPath($filename): string
    {
        $upload = $this->getUploadBase();
        if (str_starts_with($filename, $upload['path'])) {
            return $upload['url'] . substr($filename, strlen($upload['path']));
        }
        return $filename;
    }

    /** get_format_strings function
     *  Returns array of admin format strings as used in manager class
     */
    public function get_format_strings(): array
    {
        // additional string for compact_top and compact_bottom needed
        // for historical reasons (not manager.class version of item manager)
        return [
            "compact_top"     => '<div class="aa-items-manager"><table class="mgr_table">' . $this->getProperty('admin_format_top'),
            "category_sort"   => false,
            "category_format" => "",
            "category_top"    => "",
            "category_bottom" => "",
            "even_odd_differ" => false,
            "even_row_format" => "",
            "odd_row_format"  => $this->getProperty('admin_format'),
            "compact_remove"  => $this->getProperty('admin_remove'),
            "compact_bottom"  => $this->getProperty('admin_format_bottom') . '</table></div>',
            "noitem_msg"      => $this->getProperty('admin_noitem_msg'),
            // id is packed (format string are used as itemview
            //               parameter, where $slice_info expected)
            "id"              => pack_id($this->module_id),
        ];
    }

    /** Get standard aliases definition from slice's fields
     *
     * @param bool   $additional_aliases
     * @param string $type
     *
     * @return array|null
     */
    public function aliases($additional_aliases = null, $type = ''): ?array
    {
        return $this->fields->getAliases($additional_aliases, $type);
    }

    public function aa_aliases(?AA_Aliases $additional_aliases = null): AA_Aliases
    {
        return new AA_Aliases((new AA_Aliasgenerator_Slice($this->getId()))->addAliases($additional_aliases));
    }


    /**
     * @return int
     */
    public function allowed_bin_4_user(): int
    {
        // put the item into the right bin
        $bin2fill = IfSlPerm(PS_EDIT_ALL_ITEMS, $this->module_id) ? 1 : (int) $this->getProperty("permit_anonymous_post");
        if ($bin2fill === 3) {
            $bin2fill = 1;       // 3 in permit_anonymous_post is "Active with antiSPAM token"
        }
        return ($bin2fill < 1) ? SC_NO_BIN : $bin2fill;
    }

    /** get_show_func_used function
     *  Returns array of inputform function used the in inputform
     * @param string $id         - longID of item to edit
     * @param array $shown_fields - array of field ids which we will use in the output
     *                           (inputform)(we have to count with them).
     *                           If false, then we use all the fields
     * @param bool $slice_fields
     * @return array
     */
    public function get_show_func_used($id, array $shown_fields, $slice_fields = false): array
    {
        $show_func_used = [];

        $profile = AA_Profile::getProfile(AuthGetUid(), $this->getId()); // current user settings

        // get slice fields and its priorities in inputform
        $fields      = $this->getFields($slice_fields);

        // it is needed to call IsEditable() function and GetContentFromForm()
        $oldcontent4id = $id ? new ItemContent($id) : null;

        foreach ($fields as $pri_field_id => $field) {

            //  'status_code.....' is not in condition - could be set from defaults
            if (($pri_field_id === 'edited_by.......') || ($pri_field_id === 'posted_by.......')) {
                continue;   // filed by AA - it could not be filled here
            }

            // prepare javascript function for validation of the form
            if ($shown_fields[$pri_field_id] && IsEditable($oldcontent4id ? $oldcontent4id->getFlag($pri_field_id) : 0, $field, $profile)) {

                // fill show_func_used array - used on several places
                // to distinguish, which javascripts we should include and
                // if we have to use form multipart or not
                [$show_func] = explode(":", $field->getProperty("input_show_func"), 2);
                $show_func_used[$show_func] = true;
            }
        }
        return $show_func_used;
    }

    /** Return feeding tree where items should be fed.
     *  $tree[$from, $to] = array(approved=>$appr, category=>$cat_id) means, that item from
     *  slice $from will be fed to slice $to, category $cat_id and bin depending on $appr :
     *  $appp="y" => active folder else hold bin.
     * @param ItemContent $content
     * @return array
     */
    public function getFeedTree(ItemContent $content): array
    {
        if (is_null($this->feeding_tree)) {
            $this->feeding_tree = [];

            $sl_id = $this->getId();
            $from_category_id = '';

            $flds = $this->getFields();
            // get this item category_id

            // huhl($flds->firstOfTypeFieldId(), AA_Fields::getBaseFieldId($flds->getRecordArray(), 'text'), AA_Fields::getBaseFieldId($flds->getRecordArray(), 'al'));

            if ($cat_group = $flds->getCategoryGroup()) {
                if ($cat_field = $flds->firstOfTypeFieldId()) {
                    if ($p_cat_id = DB_AA::select1('id', 'SELECT `id` FROM `constant`', [['group_id', $cat_group], ['value', $content->getValue($cat_field)]])) {
                        $from_category_id = unpack_id($p_cat_id);
                    }
                }
            }

            $slice_queue[$sl_id] = ['approved' => "y", 'category' => $from_category_id];
            foreach ($slice_queue as $sl_id => $val) {
                if ($val['approved'] === "y") {
                    $from_category_id = $val['category'];
                    if ($from_category_id) {
                        $p_from_cat_id = pack_id($from_category_id);
                    }

                    $SQL = "SELECT feeds.to_id, feeds.category_id, feeds.all_categories,
                           feeds.to_approved, feeds.to_category_id
                     FROM slice, feeds LEFT JOIN feedperms ON feedperms.from_id=feeds.from_id";

                    foreach (DB_AA::select([], $SQL, [
                        ['feeds.from_id', 'slice.id', 'j'],
                        ['feeds.from_id', $sl_id, 'l'],
                        [null, [[['slice.export_to_all', 1, 'i']], [['feedperms.to_id', 'feeds.to_id', 'j']]], 'OR'],  // check perms to feed, too
                    ]) as $row) {
                        $to_id = unpack_id($row['to_id']);
                        // condition is necessary for multi feeding to this slice
                        if (isset($slice_queue[$to_id])) {
                            continue;
                        }
                        $approved = $row['to_approved'] ? "y" : "n";
                        if (($p_from_cat_id == $row['category_id']) || $row['all_categories']) {
                            $slice_queue[$to_id] = $this->feeding_tree[$sl_id][$to_id] = ['approved' => $approved, 'category' => unpack_id($row['to_category_id'])];
                        }
                    }
                }
            }
        }
        return $this->feeding_tree;
    }
}

class AA_Module_Site extends AA_Module
{
    protected const SETTING_CLASS = 'AA_Modulesettings_Site';
    protected const SETTING_TABLE = 'site';

    /** The one switch a spot had before it got two: an option is hidden with its whole branch, any other
     *  spot only does not print its code. Stored trees keep that meaning; the other state of each kind of
     *  spot has a flag of its own (FLAG_HIDE, FLAG_NO_TEXT). Read them through sitetree::isHidden()/isTextOff(). */
    public const FLAG_DISABLE    = 1;
    private const FLAG_JUST_TEXT = 2;   // not used - planed for site speedup
    // (= flag means "don't stringexpand text)"
    public const FLAG_COLLAPSE = 4;   // (visualy) Collapsed spot
    public const FLAG_HIDE     = 8;   // a spot which is not an option: hidden with the options under it
    public const FLAG_NO_TEXT  = 16;  // an option: its own code is not printed

    /** token of the spot form of the editor (modules/site/index.php) */
    public const SPOT_TOKEN = 'aa-site-spot';

    /** the packed id of the module new sites are copied from (modules/site/modedit.php, AA\Optimize\RedefineSiteTemplates) */
    public const TEMPLATE_ID = 'SiteTemplate....';

    /** the app store settings of the site (AA_Modulesettings_Site::app()) */
    public static function getAppSettings(string $module_id): array
    {
        return AA_Modulesettings_Site::appOf(AA_Modulesettings_Site::load(static::getModuleObjectId($module_id)), $module_id);
    }

    /** the caller checks the user is a superadmin - publishing hands out the templates of the site's modules
     *  @param list<string> $modules the site and the modules it uses, approved for the store */
    public static function saveAppSettings(string $module_id, bool $publish, string $description, string $version, array $modules): void
    {
        $id       = static::getModuleObjectId($module_id);
        $settings = AA_Modulesettings_Site::ofModule(AA_Modulesettings_Site::load($id), $id, $module_id);
        $settings->setApp($publish, $description, $version, $publish ? $modules : []);
        $settings->save();
    }


    /** all modules config function
     *  @see AA_Module::getModuleconfig()
     *  @inheritDoc
     */
    public static function getModuleconfig(): AA_Moduleconfig
    {
        return new AA_Moduleconfig('W', _m('Site'), 'AA_Module_Site', 'modules/site/', 'modules/site/menu.php', ['en-utf8_site_lang.php' => 'EN Site',
            'en_site_lang.php'      => 'EN Site (old - 8bit)',
            'es-utf8_site_lang.php' => 'ES Site',
            'es_site_lang.php'      => 'ES Site (old - 8bit)',
            'cz-utf8_site_lang.php' => 'CZ Site',
            'cz_site_lang.php'      => 'CZ Site (old - 8bit)',
            'sk-utf8_site_lang.php' => 'SK Site',
        ], true);
    }

    /** A website may pay for all its modules: the services of every module type, each once.
     *  @inheritDoc */
    public static function credentialServices(): array
    {
        $services = [];
        foreach (AA_Moduleregistry::singleton() as $conf) {
            $class = $conf->get('class');
            if ($class !== self::class) {
                foreach ($class::credentialServices() as $service) {
                    $services[$service->vendor] ??= $service;
                }
            }
        }
        return array_values($services);
    }

    /** get current site id
     *  @return string|false site_id
     */
    public static function getIdFromUrl(): false|string
    {
        // some proxies send the default port in Host; no address is stored with it
        $urls = self::hostUrls((string) preg_replace('/:(80|443)\z/', '', (string) $_SERVER['HTTP_HOST']));
        return self::sitesOfUrl($urls, 1)[0] ?? self::sitesOfAlternateUrl($urls, 1)[0] ?? false;
    }

    /** The addresses a site is found by for $host: both schemes, with and without "www." and the closing slash.
     *  @return list<string> */
    public static function hostUrls(string $host): array
    {
        $host  = strtolower($host);
        $other = str_starts_with($host, 'www.') ? substr($host, 4) : "www.$host";
        return ["http://$host/", "https://$host/", "http://$host", "https://$host", "http://$other/", "https://$other/", "http://$other", "https://$other"];
    }

    /** ids of the live sites with one of $urls as their URL
     *  @return list<string> */
    private static function sitesOfUrl(array $urls, int $limit = 0): array
    {
        return DB_AA::select('unpackid', 'SELECT LOWER(HEX(id)) AS unpackid FROM `module`', [['type', 'W'], ['deleted', '0', 'i'], ['slice_url', $urls]], null, null, $limit);
    }

    /** ids of the live sites with one of $urls among their Alternate URLs - the settings of a deleted
     *  site may stay behind, and its address must not stay taken with them
     *  @return list<string> */
    private static function sitesOfAlternateUrl(array $urls, int $limit = 0): array
    {
        return DB_AA::select(
            'mid',
            'SELECT `o3`.`value` AS mid FROM `object_text` o1, `object_text` o2, `object_text` o3, `module` m',
            [['o2.object_id', 'o1.object_id', 'j'], ['o3.object_id', 'o1.object_id', 'j'], ['m.id', 'UNHEX(`o3`.`value`)', 'j'],
                ['o1.property', 'alternate_url'], ['o1.value', $urls],
                ['o2.property', 'aa_type'], ['o2.value', 'AA_Modulesettings_Site'], ['o3.property', 'aa_owner'],
                ['m.type', 'W'], ['m.deleted', '0', 'i']],
            ['o3.id'],
            null,
            $limit,
        );
    }

    /** what the site forms say about an address takenUrl() found (HTML) */
    public static function takenUrlMessage(string $url): string
    {
        return _m('Another site of this AA already answers to the address %1.', [safe($url)]);
    }

    /** The first of $urls another site of this AA already answers to (its URL or an Alternate URL), null
     *  when none: two sites with one address would answer for each other. Only the address of a whole
     *  host counts - getIdFromUrl() finds no site by an address with a path.
     *  @param array  $urls     the URL and the Alternate URLs meant for the site
     *  @param string $site_id  the site they are meant for, '' for a new one
     */
    public static function takenUrl(array $urls, string $site_id): ?string
    {
        foreach ($urls as $url) {
            $url    = trim((string) $url);
            $parts  = parse_url(strtolower($url)) ?: [];
            $host   = ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
            $lookup = self::hostUrls($host);
            if (($host !== '') && in_array(strtolower($url), $lookup, true)
                && array_diff([...self::sitesOfUrl($lookup), ...self::sitesOfAlternateUrl($lookup)], [strtolower($site_id)])) {
                return $url;
            }
        }
        return null;
    }

    /** Address of the same page on the main URL when the visit came to one of the Alternate URLs, else null.
     *  Hosts compare without "www.", as the page cache keys them - so www. of the main URL, which shares
     *  the main URL's cached pages, never redirects here. Any other host (admin host with site_id, proxy)
     *  is not redirected, nor is a POST: a 301 turns it into a GET and the form is lost.
     *  @param string       $method         REQUEST_METHOD of the request
     *  @param string       $host           HTTP_HOST of the request
     *  @param string       $uri            REQUEST_URI of the request
     *  @param string       $main_url       slice_url of the site
     *  @param list<string> $alternate_urls alternate_url of the site settings
     */
    public static function alternateRedirectUrl(string $method, string $host, string $uri, string $main_url, array $alternate_urls): ?string
    {
        if (!in_array(strtoupper($method), ['GET', 'HEAD'], true)) {
            return null;
        }
        // a stored value may lack the scheme; parse_url() finds the host only after "//"
        $bare_host = static function (string $url): string {
            $host = strtolower((string) parse_url(str_contains($url, '//') ? $url : "//$url", PHP_URL_HOST));
            return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
        };
        $main = parse_url(trim($main_url));
        if (!in_array(strtolower($main['scheme'] ?? ''), ['http', 'https'], true) || empty($main['host'])) {
            return null;
        }
        $here = $bare_host(trim($host));
        if (($here === '') || ($here === $bare_host($main['host']))) {
            return null;
        }
        if (!in_array($here, array_map(static fn($url): string => $bare_host(trim((string) $url)), $alternate_urls), true)) {
            return null;
        }
        $port = isset($main['port']) ? ':' . $main['port'] : '';
        return strtolower($main['scheme']) . '://' . $main['host'] . $port . (str_starts_with($uri, '/') ? $uri : '/');
    }


    /** for translated fields - if not translated, use default language of the module */
    public function getDefaultLang(): string
    {
        if (($translate_slice = $this->getProperty('translate_slice')) && is_array($translations = AA_Slice::getModuleProperty($translate_slice, 'translations'))) {
            return $translations[0];
        }
        return $this->getLang();
    }

    /** joins output of expanded sitespots
     * @param string      $module_id
     * @param int[]       $spot_ids - array of spots to
     * @param string|null $item - item for whit we evaluate
     * @return string
     */
    public static function spotsOutput($module_id, $spot_ids, $item = null): string
    {
        $out = '';
        $spots =  DB_AA::select(['spot_id' => []], 'SELECT spot_id, content, flag from site_spot', [['site_id', $module_id, 'l'], ['spot_id', $spot_ids, 'i']]);

        foreach ($spot_ids as $v) {
            $out .= ($spots[$v]['flag'] & self::FLAG_JUST_TEXT) ? $spots[$v]['content'] : AA::Un($spots[$v]['content'], '', $item);
        }
        return $out;
    }

    /** the site whose page getSite() renders now - responder.php and others set AA::$site_id too, but render no page */
    private static ?string $rendering_page = null;

    /** id of the site whose own page is being rendered now; null in view.php, a widget, cron */
    public static function renderingPage(): ?string
    {
        return self::$rendering_page;
    }

    public function getSite($apc_state)
    {
        if (is_null($tree = $this->getTree())) {   // new sitetree();
            exit;
        }
        $show_ids    = [];

        // it fills $show_ids array
        $tree->walkTree($apc_state, 1, function ($spot_id) use (&$show_ids) {
            $show_ids[] = $spot_id;
        });

        if (count($show_ids) < 1) {
            exit;
        }

        $outer_page = self::$rendering_page;    // a spot may render a page of another site
        self::$rendering_page = strtolower($this->module_id);
        try {
            $out = self::spotsOutput($this->module_id, $show_ids, $apc_state['item']);

            // trim remove whitespaces from start and end (mainly the start - it is better to start right with the code)
            return trim(AA::Stringexpander()->postprocess($out));
        } finally {
            self::$rendering_page = $outer_page;
        }
    }

    /** Name of the legacy control file ('example.php3' -> 'site_example.php3'), '' when unset.
     *  basename() keeps the include inside sites/ - the value is a site setting, and the path-like
     *  values ('/cz/home') belong to the router (flag 1), which never reads it as a file.
     */
    public static function stateFileName(?string $state_file): string
    {
        $state_file = trim((string) $state_file);
        // A value with a slash is a router home path ('/en/home', see getRouter()) sharing this column,
        // not a control file - reshaping it with basename() would invent a file name nobody configured.
        // '0' was falsy for the caller before this helper existed; keep it meaning "unset".
        if ($state_file === '' || $state_file === '0' || str_contains($state_file, '/') || str_contains($state_file, '\\')) {
            return '';
        }
        return 'site_' . basename($state_file);   // basename() still stops a stray '..'
    }

    /** Absolute path of a stateFileName() result - used by the dispatcher and by CheckSiteStateFiles */
    public static function stateFilePath(string $state_file_name): string
    {
        return AA_BASE_PATH . 'modules/site/sites/' . $state_file_name;
    }

    public function getTree(): ?sitetree
    {
        $tree = null;
        if ($structure = $this->getProperty('structure')) {
            $tree = unserialize($structure, ['allowed_classes' => ['sitetree','spot']]);
        } elseif ($spotrow = DB_AA::select1('', "SELECT * FROM site_spot", [
            ['site_id', $this->module_id, 'l'],
            ['spot_id', '1'],
        ])) {  // false if not found
            // get information about start spot (=start of the tree)
            $tree = new sitetree($spotrow);
        }
        return ($tree instanceof sitetree) ? $tree : null;
    }

    /**
     * @param  sitetree  $tree
     * @param  bool      $clean_unused
     */
    public function saveTree(sitetree $tree, bool $clean_unused = false): void
    {
        AA::Metabase()->doUpdate('site', ['id' => $this->module_id, 'structure' => serialize($tree)]);
        if ($clean_unused) {
            $this->cleanTree($tree);
        }
    }

    /** Delete all unused spots in the site
     *
     * @param  sitetree  $tree
     */
    private function cleanTree(sitetree $tree): void
    {
        $show_ids  = $tree->getAllSpotIds();
        $all_spots = DB_AA::select(['id' => 'spot_id'], 'SELECT id, spot_id FROM site_spot', [['site_id', $this->module_id, 'l']]);
        if ($ids2delete = array_keys(array_diff($all_spots, $show_ids))) {
            DB_AA::delete('site_spot', [['site_id', $this->module_id, 'l'], ['id',$ids2delete,'i']]);
        }
    }

    /** site editing functions */



    public function showSpot(sitetree $tree, $spot_id): void
    {
        $spot_data = DB_AA::select1('', 'SELECT id, content FROM site_spot', [
            ['site_id', $this->module_id, 'l'],
            ['spot_id', $spot_id, 'i'],
        ]);
        FrmTabCaption('Spot Settings', [], true);
        FrmStaticText(_m('Spot ID'), "[$spot_id] - " . _m('You can include this spot code in another spot by using {sitespot:%1}', [$spot_id]));

        $tree->printVariables($spot_id, $tree->get('variables', $spot_id));
        if (($vars = $tree->isOption($spot_id))) {
            $tree->printConditions($spot_id, $tree->get('conditions', $spot_id), $vars);
        }
        FrmTabEnd();

        $form_buttons = ['submit',
            "cancel" => [
                'value' => _m('Show History'),
                "url"  => ChangesMonitor::getHistoryUrl("S.$spot_data[id]"),
            ],
        ];

        echo "<br><form method='post' name=fs action=\"" . safe($_SERVER['PHP_SELF']) . "\">";
        echo $tree->getCurrentSpotId();
        echo FormToken::field(self::SPOT_TOKEN);
        echo '<input type="hidden" name="text_off" value="0">';   // an unchecked box sends nothing - this says "not checked"
        FrmTabCaption('Edit spot', $form_buttons, true);   // buttons also on top, sticky (itemedit pattern)
        FrmInputText('name', _m("Spot name"), $tree->get('name', $spot_id), 50, 50, true, false, false);
        FrmInputChBox('text_off', _m('Do&nbsp;not&nbsp;print this&nbsp;code'), $tree->isTextOff($spot_id), false, 'value="1"', 1, false, _m('Hides this text on the site. Inserting it by {sitespot:%1} still works.', [$spot_id]));
        FrmTextarea('content', '', $spot_data['content'], 50, 80, false, AA_View::getViewJumpLinks($spot_data['content']), "", true, code: true);
        FrmTabEnd($form_buttons);
        echo "</form>";
    }



    /**
     * @return AA_Router|null
     */
    public function getRouter(): ?AA_Router
    {
        if ($this->_getSpecificTableProperty('flag') == 1) {    // 1 - Use AA_Router_Seo
            // home can contain some logic like: {ifin:{server:SERVER_NAME}:czechweb.cz:/cz/home:/en/home}
            $home       = AA::Un(trim($this->_getSpecificTableProperty('state_file'))) ?: '/' . substr($this->_getModuleTableProperty('lang_file'), 0, 2) . '/';
            $rules      = ['xcat' => $this->_getModuleObjectProperty('xcat_pattern'), 'xflag' => $this->_getModuleObjectProperty('xflag_pattern')];
            return AA_Router::singleton('AA_Router_Seo', self::getRelatedModules([$this->module_id]), $home, $this->_getModuleObjectProperty('web_languages'), $rules);
        }
        return null;
    }

    /** Get all active related modules to the sites
     * @param array $sites_ids
     * @param bool  $myself       - report also ids of the searched sites
     * @param bool  $with_deleted - also the deleted modules (still in the module table)
     * @return array
     */
    public static function getRelatedModules(array $sites_ids, bool $myself = false, bool $with_deleted = false): array
    {
        // chached version
        $rels = AA::Contentcache()->get_result(['AA\IO\DB\DB_AA','select'], ['', 'SELECT LOWER(HEX(`destination_id`)) AS unpackid FROM relation', [['source_id', $sites_ids, 'l'], ['flag', REL_FLAG_MODULE_DEPEND, 'i']]]);
        if ($myself) {
            $rels = array_merge($rels, $sites_ids);
        }
        return AA_Module::filterActive($rels, $with_deleted);
    }

    /** translate view name to view id within all slices of current sitemodule
     *
     * @param  string  $vid
     * @param          $module_id
     *
     * @return int - view id or 0 if not found
     */
    public static function findViewId($vid, $module_id): int
    {
        // get translation table name -> id within all slices of curent sitemodule. Must be ordered by id, in order we return the same id even if the same view name is used
        $views = AA::Contentcache()->get_result(['AA\IO\DB\DB_AA','select'], [['field3' => 'id'], 'SELECT id, field3 FROM view', [['slice_id', self::getRelatedModules([$module_id]), 'l'], ['field3', '', 'FILLED']], 'id']);
        return (int) ($views[$vid] ?? 0);
    }

    /** AA_Module_Site::_deleteModules() function - called automatically form AA_Module::deleteModules()
     * @param array $module_ids
     * @return bool
     */
    public static function _deleteModules(array $module_ids): bool
    {
        if (!count($module_ids)) {
            return false;     // _m("No such module.")
        }

        DB_AA::delete_low_priority('site_spot', [['site_id', $module_ids, 'l']]);
        DB_AA::delete_low_priority('site', [['id', $module_ids, 'l']]);
        return true;
    }
}

class AA_Module_Alerts extends AA_Module
{
    // const SETTING_CLASS = 'AA_Modulesettings_Site';

    // !!! this will not work - id in alerts_collection is not module ID
    protected const SETTING_TABLE = 'alerts_collection';

    /** all modules config function
     *  @see AA_Module::getModuleconfig()
     *  @inheritDoc
     */
    public static function getModuleconfig(): AA_Moduleconfig
    {
        return new AA_Moduleconfig('Alerts', _m('Alerts'), 'AA_Module_Alerts', 'modules/alerts/', 'modules/alerts/menu.php', [], false);
    }

    /** AA_Module_Alerts::_deleteModules() function - called automatically form AA_Module::deleteModules()
     * @param array $module_ids
     * @return bool
     */
    public static function _deleteModules(array $module_ids): bool
    {
        if (!count($module_ids)) {
            return false;     // _m("No such module.")
        }

        if (!count($collectionids = DB_AA::select('', 'SELECT id FROM `alerts_collection`', [['module_id', $module_ids, 'l']]))) {
            DB_AA::delete_low_priority('alerts_collection', [['module_id', $module_ids, 'l']]);
            return true;
        }
        DB_AA::delete_low_priority('alerts_collection_filter', [['collectionid', $collectionids]]);
        DB_AA::delete_low_priority('alerts_collection_howoften', [['collectionid', $collectionids]]);
        DB_AA::delete_low_priority('alerts_collection', [['id', $collectionids]]);
        return true;
    }
}

class AA_Module_Links extends AA_Module
{
    public const TEMPLATE_ID = 'LinksTemplate...';

    // const SETTING_CLASS = 'AA_Modulesettings_Site';
    // const SETTING_TABLE = 'alerts_collection';

    /** all modules config function
     *  @see AA_Module::getModuleconfig()
     *  @inheritDoc
     */
    public static function getModuleconfig(): AA_Moduleconfig
    {
        return new AA_Moduleconfig('Links', _m('Links'), 'AA_Module_Links', 'modules/links/', 'modules/links/menu.php', [], true);
    }

    /** AA_Module_Links::_deleteModules() function - called automatically form AA_Module::deleteModules()
     * @param array $module_ids
     * @return bool
     */
    public static function _deleteModules(array $module_ids): bool
    {
        if (!count($module_ids)) {
            return false;     // _m("No such module.")
        }
        DB_AA::delete_low_priority('links', [['id', $module_ids, 'l']]);
        return true;
    }
}

class AA_Module_Jump extends AA_Module
{
    // const SETTING_CLASS = 'AA_Modulesettings_Site';
    // const SETTING_TABLE = 'alerts_collection';

    /** all modules config function
     *  @see AA_Module::getModuleconfig()
     *  @inheritDoc
     */
    public static function getModuleconfig(): AA_Moduleconfig
    {
        return new AA_Moduleconfig('J', _m('Jump inside AA control panel'), 'AA_Module_Jump', 'modules/jump/', 'include/menu.php', [], false);
    }

    /** AA_Module_Jump::_deleteModules() function - called automatically form AA_Module::deleteModules()
     * @param array $module_ids
     * @return bool
     */
    public static function _deleteModules(array $module_ids): bool
    {
        // @todo
        return true;
    }
}

class AA_Module_Polls extends AA_Module
{
    public const TEMPLATE_ID = 'PollsTemplate...';

    // const SETTING_CLASS = 'AA_Modulesettings_Site';
    // const SETTING_TABLE = 'alerts_collection';

    /** all modules config function
     *  @see AA_Module::getModuleconfig()
     *  @inheritDoc
     */
    public static function getModuleconfig(): AA_Moduleconfig
    {
        return new AA_Moduleconfig('P', _m('Polls for AA'), 'AA_Module_Polls', 'modules/polls/', 'modules/polls/menu.php', ["en_polls_lang.php"      => "EN Polls (old - 8bit)",
            "es-utf8_polls_lang.php" => "ES Polls",
            "es_polls_lang.php"      => "ES Polls (old - 8bit)",
            "cz-utf8_polls_lang.php" => "CZ Polls",
            "cz_polls_lang.php"      => "CZ Polls (old - 8bit)",
            "sk-utf8_polls_lang.php" => "SK Polls",
        ], true);
    }

    /** AA_Module_Polls::_deleteModules() function - called automatically form AA_Module::deleteModules()
     * @param array $module_ids
     * @return bool
     */
    public static function _deleteModules(array $module_ids): bool
    {
        if (!count($module_ids)) {
            return false;     // _m("No such module.")
        }

        if (!count($pollids = DB_AA::select('', 'SELECT id FROM `polls`', [['module_id', $module_ids, 'l']]))) {
            DB_AA::delete_low_priority('polls', [['module_id', $module_ids, 'l']]);
            return true;
        }
        DB_AA::delete_low_priority('polls_ip_lock', [['poll_id',   $pollids]]);
        DB_AA::delete_low_priority('polls_answer', [['poll_id',   $pollids]]);
        DB_AA::delete_low_priority('polls_design', [['module_id', $module_ids, 'l']]);
        DB_AA::delete_low_priority('polls', [['module_id', $module_ids, 'l']]);
        return true;
    }
}

/** Module settings */
abstract class AA_AbstractModulesettings extends AA_Object
{
    /** the settings set on a page of their own: the generic form of the settings neither shows nor changes them */
    public const OWN_PAGE_PROPERTIES = [];

    /** check, if the $prop is the property of this object */
    public static function isProperty($prop): bool
    {
        return false;
    }

    /** @return array<string, AA_Property> the settings of the generic form */
    protected static function formProperties(): array
    {
        return array_diff_key(static::getClassProperties(), array_flip(static::OWN_PAGE_PROPERTIES));
    }

    /** the generic form of the settings - without OWN_PAGE_PROPERTIES */
    public static function addFormrows(AA_Form $form): void
    {
        if (static::USES_NAME) {
            self::getPropertyObject('aa_name')?->addPropertyFormrows($form);
        }
        foreach (static::formProperties() as $property) {
            $property->addPropertyFormrows($form);
        }
    }

    /** a posted form keeps OWN_PAGE_PROPERTIES as stored, whoever posts them */
    public static function factoryFromForm($oowner, $otype = null)
    {
        $object = parent::factoryFromForm($oowner, $otype ?? static::class);
        $object->keepOwnPageOf(static::load($object->getId()));
        return $object;
    }

    /** takes OWN_PAGE_PROPERTIES of $stored; none stored - not set */
    public function keepOwnPageOf(?AA_Object $stored): void
    {
        foreach (static::OWN_PAGE_PROPERTIES as $name) {
            $this->$name = ($stored instanceof static) ? $stored->$name : '';
        }
    }

    /** @inheritDoc - the id is AA_Module::getModuleObjectId() of the owner */
    protected function ownsItsId(): bool
    {
        return $this->getId() === string2id(static::class . $this->aa_owner);
    }

    /** the settings object $id of the module to save: $stored, owned by the module again, or a new one */
    public static function ofModule(?AA_Object $stored, string $id, string $module_id): static
    {
        if ($stored instanceof static) {
            $stored->setOwnerId($module_id);
            return $stored;
        }
        $settings = new static();
        $settings->setNew($id, $module_id);
        return $settings;
    }
}

/** Slice settings */
class AA_Modulesettings_Slice extends AA_AbstractModulesettings
{
    // must be protected or public - AA_Object needs to read it
    protected $translations;
    protected $autofields;
    protected $fieldslice;
    protected $historylog;
    protected $nocheck_pending;
    protected $nocheck_expired;

    /** do not display Name property on the form by default */
    public const USES_NAME = false;

    /** check, if the $prop is the property of this object */
    public static function isProperty($prop): bool
    {
        return in_array($prop, ['spamprotect', 'translations', 'autofields', 'fieldslice', 'historylog', 'nocheck_pending', 'nocheck_expired']);
    }

    /** allows storing object in database
     *  AA_Object's method
     * @return array
     */
    public static function getClassProperties(): array
    {
        return [ //                        id             name                            type     multi  persist validator, required, help, morehelp, example
            // 'spamprotect'  => new AA_Property( 'spamprotect',     _m("Languages for translation"), 'string', true, true, new AA_Validate_Regexp(['pattern'=>'/^[a-z]{2}$/', 'maxlength'=>2]), false, _m('specify language codes in which you want translate content - small caps, two letters - like: en, es, de, ...')),
            'translations'    => new AA_Property('translations', _m("Languages for translation"), 'string', true, true, new AA_Validate_Regexp(['pattern' => '/^[a-z]{2}$/', 'maxlength' => 2]), false, _m("specify language codes in which you want to translate content - small caps, two letters - like: en, es, de, ...")),
            'autofields'      => new AA_Property('autofields', _m("Automatic field creation"), 'bool', false, true, 'bool', false, _m('If checked, slice allows storing values to text....* field, even if the appropriate text....* is not defined in the slice. The field will be created using field text............ as template.')),
            'fieldslice'      => new AA_Property('fieldslice', _m("Fields defined by another slice"), 'string', false, true, 'id', false, _m("You can use special slice for additional fields definition. There you can write slice ID, which defines the fields.<br>Could be used for data slice, which stores values for user created forms.")),
            'historylog'      => new AA_Property('historylog', _m("Store item history for N days"), 'string', false, true, '', false, _m("ALL - do not delete history log (default)<br>0 - do not store item history (nor ITEM_UPD/ITEM_NEW events in Log)<br><em>number</em> - days after which the history of items will be deleted")),
            'nocheck_pending' => new AA_Property('nocheck_pending', _m("No pending items"), 'string', false, true, '', false, _m('1 - disable pending bin completely in this slice (act publish_date field as normal one)<br>{aa-expression} - if evaluated as 1, disable pending check (for view, slice, {ids...}) (use {if:{qss:..}, {var:..}, {server:..} expression here)')),
            'nocheck_expired' => new AA_Property('nocheck_expired', _m("No expired items"), 'string', false, true, '', false, _m('1 - disable expired bin completely in this slice (act expiry_date field as normal one)<br>{aa-expression} - if evaluated as 1, disable expiry date check (for view, slice, {ids...}) (use {if:{qss:..}, {var:..}, {server:..} expression here)')),
            // do not forget to add new property to  isProperty!
        ];
    }

    /** @inheritDoc */

    protected static function getAdminUrlTemplate(): string
    {
        return get_admin_url('slicedit.php', ['module_id=_#AA_OWNER']);
    }
}

/** Slice settings */
class AA_Modulesettings_Site extends AA_AbstractModulesettings
{
    // must be protected or public - AA_Object needs to read it
    protected $translate_slice;
    protected $add_aliases;
    protected $web_languages;
    protected $xcat_pattern;
    protected $xflag_pattern;
    protected $check_xseo;
    protected $page404;
    protected $page404_code;
    protected $sitemap_alias;
    protected $perm_alias;
    protected $loginpage_code;
    protected $perm_mode;
    protected $ga_id;
    protected $alternate_url;
    protected $alternate_redirect;
    protected $app_publish;
    protected $app_description;
    protected $app_version;
    protected $app_modules;
    protected $view_nodirect;


    protected $additional_aliases;

    /** do not display Name property on the form by default */
    public const USES_NAME = false;

    /** The app store settings (AA\Central\AppStore). Publishing hands the templates of every module of the
     *  site to anyone, so only a superadmin sets them, on their own part of the site form - a form of the
     *  settings neither shows nor changes them. */
    public const APP_PROPERTIES = ['app_publish', 'app_description', 'app_version', 'app_modules'];
    public const OWN_PAGE_PROPERTIES = self::APP_PROPERTIES;
    public const APP_VERSION_PATTERN = '/^[0-9A-Za-z.+-]{0,32}\z/';
    public const APP_DESCRIPTION_MAX = 2000;

    /** An Alternate URL: a host in plain ASCII with an optional scheme, port and closing slash. The column
     *  it is stored in compares by a collation, to which other characters (accented, fullwidth, control)
     *  may equal these - such a value would be found as the address of a host it does not look like. */
    public const ALTERNATE_URL_PATTERN = '~^(https?://)?[a-z0-9.-]+(:[0-9]+)?/?\z~i';

    /** An Alternate URL which is no address of a host, or one another site answers to
     *  (AA_Module_Site::takenUrl()), is refused. */
    public function formRefusal(): ?string
    {
        // only spaces go: the database ignores them at the end too, other whitespace it may not
        $urls = array_filter(array_map(static fn($url): string => trim((string) $url, ' '), (array) $this->alternate_url), 'strlen');
        foreach ($urls as $url) {
            if (!preg_match(self::ALTERNATE_URL_PATTERN, $url)) {
                return _m('An Alternate URL is the address of a whole domain, like https://www.example.org - this one is not: %1', [safe($url)]);
            }
        }
        $taken = AA_Module_Site::takenUrl($urls, (string) $this->aa_owner);
        return ($taken === null) ? parent::formRefusal() : AA_Module_Site::takenUrlMessage($taken);
    }

    /** check, if the $prop is the property of this object */
    public static function isProperty($prop): bool
    {
        return in_array($prop, ['translate_slice', 'add_aliases', 'web_languages', 'xcat_pattern', 'xflag_pattern', 'check_xseo', 'page404', 'page404_code', 'sitemap_alias', 'perm_alias', 'loginpage_code', 'perm_mode', 'ga_id', 'alternate_url', 'alternate_redirect', 'view_nodirect', ...self::APP_PROPERTIES]);
    }

    /** allows storing object in database
     *  AA_Object's method
     * @return array
     */
    public static function getClassProperties(): array
    {
        return [ //                             id             name                                                type     multi  persist validator, required, help, morehelp, example
            'translate_slice' => new AA_Property('translate_slice', _m("Slice with translations"), 'string', false, true, ['enum', static fn() => AA_Module::getUserModules('S')], false, _m("the slice used for {tr:text...} translations (the slice needs to have just headline........ field set as 'Allow translation')")),
            'add_aliases'     => new AA_Property('add_aliases', _m("Additional aliases"), 'string', true, true, ['enum',   static fn() => AA_Module::getUserModules('W')], false, _m('Select sitemodule, where we have to look for additional {_:...} aliases')),
            'sitemap_alias'   => new AA_Property('sitemap_alias', _m("sitemap.xml alias"), 'string', false, true, '', false, _m('The sitemap.xml will be generated from all slices (in order above) where the specified alias (say _#SMAP_URL) exists. The alias should generate full url of the item in each slice. For private/hidden items it should generate empty string in order the URL is not shown.')),
            'perm_alias'      => new AA_Property('perm_alias', _m("Permission alias"), 'string', false, true, '', false, _m('You can define the alias, which will be checked for all the displayed {xid} (=pages). If the value will be word "Valid", then the page will be shown. Otherwise the loginform (see below) will be shown. Of course, you do not need to use this feature and do it older way - directly in the tree of sitemodule.')),
            'loginpage_code'  => new AA_Property('loginpage_code', _m("HTML code for \"Login page\""), 'text', false, true),
            'perm_mode'       => new AA_Property('perm_mode', _m("User login databases"), 'string', false, true, ['enum',  [1 => _m('first Reader Management slice listed in Uses slices'),2 => _m('all Reader Management slices listed in Uses slices'),3 => _m('AA + all Reader Management slices in AA (old behavior)')]], false, _m("First Reader Management slice is encouraged option - only the people from this slice are allowed to login to public pages. If not selected, \"AA + all Reader Management slices\" option is used.")),
            'ga_id'           => new AA_Property('ga_id', _m("Google analytics tracking id"), 'string', false, true, ['text', ['maxlength' => 20]], false, _m("If you are using {generate:HEAD} and {generate:FOOT} in your sitemodule code, then the Google Analytics code is generated with this tracking ID. The generated code could be changed in the future when Google changes the snippet.<br>To use user Consent bar, add {eucookies} or {eucookies:OK to use cookies?:OK:more://www.example.cz/cz/cookies-strategy::No:top} in the site.")),
            'alternate_url'   => new AA_Property('alternate_url', _m("Alternate URL"), 'string', true, true, '', false, _m("Another domain(s) for which the web should be visible, like https://www.example.org. One address of each page is more SEO friendly - see Redirect to the main URL.")),
            // '1' or '0' (ChbWidget in addFormrows()) - a string, so it is read from object_text with the other settings
            'alternate_redirect' => new AA_Property('alternate_redirect', _m("Redirect to the main URL"), 'string', false, true, '', false, _m("Checked - a visit to an Alternate URL is permanently redirected (301) to the same page on the URL of the site, so each page has one address. The URL of the site must be filled in with https:// (or http://) and must be the address the web server does not redirect away from - otherwise the redirect does nothing or loops. Browsers remember a 301, so unchecking does not undo it for visitors who already got it. Form submissions (POST) are not redirected; the www. form of the site URL is left to the web server.")),
            'web_languages'   => new AA_Property('web_languages', _m("Languages on website"), 'string', true, true, ['regexp', ['pattern' => '/^[a-z]{2}$/','maxlength' => 2]], false, _m('List all languages for which you want to use sitemodule - en, es, cz, ..<br>Please <b>do it</b>, even if you are using 1 language. <br>It is quite necessary if you want to call sitemodule newer way from Apache:<br> RewriteEngine on<br> RewriteRule ^$ /apc-aa/modules/site/site.php [L,QSA]<br> RewriteCond %{REQUEST_FILENAME} !-f<br> RewriteCond %{REQUEST_FILENAME} !-d<br> RewriteRule ^ /apc-aa/modules/site/site.php [L,QSA]<br>')),
            'xflag_pattern'   => new AA_Property('xflag_pattern', _m("Allowed {xflag} values"), 'string', false, true, ['pattern', ['maxlength' => 255]], false, _m('Regular expression the {xflag} part of the URL must match as a whole (no ^ or $ needed), otherwise the page answers 404. {xflag} are the characters right after the language and the optional page number {xpage}: /cz<b>t</b>/..., /cz2<b>p</b>-bioplyn/... It never holds a digit or "-" - those end it.<br>The pages without {xflag} must pass too - end the pattern with ? or add an empty alternative.<br><b>Empty</b> - any value without "=".<br><b>^$</b> - {xflag} is not used, only pages without it.<br>Examples:<br>[a-z]? - one letter, or nothing<br>[tp]? - "t" or "p", or nothing<br>(print|pdf)? - one of the listed words, or nothing')),
            'xcat_pattern'    => new AA_Property('xcat_pattern', _m("Allowed {xcat} values"), 'string', false, true, ['pattern', ['maxlength' => 255]], false, _m('Regular expression the {xcat} part of the URL must match as a whole (no ^ or $ needed), otherwise the page answers 404. {xcat} is everything after the first "-" in the first directory: /cz-<b>bioplyn</b>/..., /cz2t-<b>2024-05</b>/... It may hold anything but "/".<br>The pages without {xcat} must pass too - end the pattern with ? or add an empty alternative.<br><b>Empty</b> - any value without "=".<br><b>^$</b> - {xcat} is not used, only pages without it.<br>Examples:<br>[a-z0-9-]* - lowercase letters, digits and dashes, or nothing<br>([0-9]+)? - a number, or nothing<br>(bioplyn|kompost)? - one of the listed words, or nothing')),
            'check_xseo'      => new AA_Property('check_xseo', _m("Check the page path"), 'string', false, true, ['enum', ['' => _m('No'), '1' => _m('Yes')]], false, _m('Answer 404 when any part of the path ({xseo1}, {xseo2}, ...) is not a published item, so /cz/nonsense/about-us does not show the about-us page. It answers 404 also when "Page not Found" is set to "Do not care".')),
            'page404'         => new AA_Property('page404', _m("Page not Found (404)"), 'string', false, true, ['enum',   [1 => _m('Do not care'),2 => _m('Send standard 404 page, when {xid} is empty'),3 => _m('Send code below')]], false, _m('When first option "Do not care" is selected (old behavior), you should test unfilled {xid} in your sitemodule yourself')),
            'page404_code'    => new AA_Property('page404_code', _m("HTML code for \"Page not Found\" (404)"), 'text', false, true),
            // '1' or '' - AA\Security\ViewDirect
            'view_nodirect'   => new AA_Property('view_nodirect', _m("Views only inside pages"), 'string', false, true, ['enum', ['' => _m('No'), '1' => _m('Yes')]], false, _m('Yes - the views of all the slices this site uses work only inside pages and other templates ({view:...}, {view.php?...}); their own addresses (view.php?vid=..., jsview.php?vid=...) show nothing and answer 404. Check first that no page loads a view by its address (AJAX, lazy loading, an include in an .shtml page) and that no RSS or other feed is a view. A refused call is listed in State Check.')),
            // '1' or '' - a string, so loading the settings on every page still reads object_text only
            'app_publish'     => new AA_Property('app_publish', _m("Publish in the app store"), 'string', false, true, ['enum', ['' => _m('No'), '1' => _m('Yes')]], false, _m("Any AA may then install this site with the slices and Alerts it uses - their templates, fields and views, never the items. Constant groups of other slices must belong to a published site too.")),
            'app_description' => new AA_Property('app_description', _m("App description"), 'text', false, true, ['text', ['maxlength' => self::APP_DESCRIPTION_MAX]], false, _m("What the app does, for the list of the app store.")),
            'app_version'     => new AA_Property('app_version', _m("App version"), 'string', false, true, ['regexp', ['pattern' => self::APP_VERSION_PATTERN, 'maxlength' => 32]], false, _m("Like 1.2.0.")),
            // the site and the modules it used when published, comma separated (AA\Central\AppStore)
            'app_modules'     => new AA_Property('app_modules', _m("Published modules"), 'string', false, true, ['regexp', ['pattern' => '/^([0-9a-f]{32}(,[0-9a-f]{32})*)?\z/']]),
        ];
    }

    /** @inheritDoc - with the note on the page address */
    public static function addFormrows(AA_Form $form): void
    {
        foreach (static::formProperties() as $id => $property) {
            if ($id === 'web_languages') {
                $form->addRow(new AA_Formrow_Html(getFrmTabSeparator(_m('Page address (URL)')) . '<tr><td colspan="2">'
                    . _m('<code>/{xlang}{xpage}{xflag}-{xcat}/{xseo1}/{xseo2}/...?{xqs}</code><br>{xpage} is a number, {xflag} the letters after it, {xcat} everything after the first "-" - all three are optional. {xlang} may be left out when Languages on website are set.<br>Like /cz2t-bioplyn/zpravy/bioplynka: {xlang}=cz, {xpage}=2, {xflag}=t, {xcat}=bioplyn, {xseo1}=zpravy, {xseo2}=bioplynka')
                    . '</td></tr>'));
            }
            $property->addPropertyFormrows($form, ($id === 'alternate_redirect') ? new ChbWidget() : null);
        }
    }

    /** set only for a superadmin (modules/site/modedit.php)
     *  @param list<string> $modules the site and the modules it uses, approved for the store */
    public function setApp(bool $publish, string $description, string $version, array $modules): void
    {
        $modules = array_values(array_unique(array_filter(array_map('strtolower', $modules), static fn(string $id): bool => (bool) preg_match('/^[0-9a-f]{32}\z/', $id))));
        [$this->app_publish, $this->app_description, $this->app_version, $this->app_modules] = [$publish ? '1' : '', $description, $version, implode(',', $modules)];
    }

    /** @return array{publish: bool, description: string, version: string, modules: list<string>} */
    public function app(): array
    {
        return ['publish' => (string) $this->app_publish === '1', 'description' => (string) $this->app_description, 'version' => (string) $this->app_version,
            'modules' => array_values(array_filter(explode(',', (string) $this->app_modules)))];
    }

    /** why the description or version cannot be saved; null = they can */
    public static function appInputError(string $description, string $version): ?string
    {
        return (preg_match(self::APP_VERSION_PATTERN, $version) && (mb_strlen($description) <= self::APP_DESCRIPTION_MAX)) ? null
            : _m('The app version is at most 32 letters, digits and . + - (like 1.2.0), the description at most %1 characters.', [self::APP_DESCRIPTION_MAX]);
    }

    /** the app store settings of $stored when they are the site's own; else none - an object at the
     *  settings id of the site with another owner is not the site's
     *  @return array{publish: bool, description: string, version: string, modules: list<string>} */
    public static function appOf(?AA_Object $stored, string $site): array
    {
        return (($stored instanceof self) && ($stored->getOwnerId() === $site)) ? $stored->app() : ['publish' => false, 'description' => '', 'version' => '', 'modules' => []];
    }


    /** @inheritDoc */
    protected static function getAdminUrlTemplate(): string
    {
        return get_aa_url('/modules/site/modedit.php', ['module_id=_#AA_OWNER']);
    }
}
