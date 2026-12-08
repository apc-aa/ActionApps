<?php

/** expected $slice_id for edit slice, nothing for adding slice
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
 *
*/

use AA\IO\DB\DB_AA;
use AA\Util\ChangesMonitor;
use AA\Util\InputVars;
use AA\Util\Langs;
use AA\Util\Paramwizard;
use AA\Widget\Widget;

require_once __DIR__ . "/../include/init_page.php";
mgettext_bind(Langs::currentLang(), 'param_wizard');
require_once __DIR__ . "/../include/constants_param_wizard.php";
require_once __DIR__ . "/../include/formutil.php";
require_once __DIR__ . "/../include/varset.php";

try {
    // array ( 'PUB_DATE' => 1, 'USERNAME' => 5, 'EMAIL___' => 1, 'HEADLINE' => 5, '' => 20, 'NENENENE' => 6, 'MOUCHAAA' => 1, 'UNDEFINE' => 4, )
    $alias1 = InputVars::stringSlashedPOST('alias1'); // empty
    // array ( 'j. n. Y' => 1, '<a href="_#…' => 5, '!:<a href="…' => 1, '' => 31, 'Kvakoš 765…' => 5, )
    $alias1_func = InputVars::stringSlashedPOST('alias1_func'); // empty
    // array ( 'f_d' => 1, 'f_t' => 7, 'f_c' => 1, 'f_h' => 8, '' => 21, 'f_w' => 5, )
    $alias1_func_f = InputVars::stringSlashedPOST('alias1_func_f'); // empty
    // array ( 'alias pro D…' => 1, 'Username' => 5, 'Email' => 1, '- Nadpis' => 2, 'alias for I…' => 3, '' => 22, 'Kvakoš 765…' => 4, 'alias for S…' => 1, 'alias undef…' => 4, )
    $alias1_help = InputVars::stringSlashedPOST('alias1_help'); // empty
    // array ( '' => 34, 'EN_TRANS' => 2, 'HEADLINK' => 3, 'MAMHLADA' => 1, 'LKNCJAKL' => 2, 'SRC_URL#' => 1, )
    $alias2 = InputVars::stringSlashedPOST('alias2'); // empty
    // array ( '' => 36, '{index:head…' => 2, '<a href="_#…' => 3, 'Kvakoš 765…' => 1, 'source_href…' => 1, )
    $alias2_func = InputVars::stringSlashedPOST('alias2_func'); // empty
    // array ( 'f_a' => 6, 'f_0' => 1, 'f__' => 2, 'f_t' => 3, '' => 29, 'f_k' => 1, 'f_l' => 1, )
    $alias2_func_f = InputVars::stringSlashedPOST('alias2_func_f'); // empty
    // array ( '' => 38, 'item title,…' => 3, 'Kvakoš 765…' => 1, 'alias for S…' => 1, )
    $alias2_help = InputVars::stringSlashedPOST('alias2_help'); // empty
    // array ( '' => 40, 'SEO_URL_' => 3, )
    $alias3 = InputVars::stringSlashedPOST('alias3'); // empty
    // array ( '' => 40, 'https://eko…' => 3, )
    $alias3_func = InputVars::stringSlashedPOST('alias3_func'); // empty
    // array ( 'f_a' => 6, 'f_0' => 1, 'f_t' => 5, '' => 31, )
    $alias3_func_f = InputVars::stringSlashedPOST('alias3_func_f'); // empty
    // array ( '' => 43, )
    $alias3_help = InputVars::stringSlashedPOST('alias3_help'); // empty
    // array ( 0 => 37, 3 => 6, )
    $feed = InputVars::intPOST('feed');
    // array ( 'publish_dat…' => 3, 'headline...…' => 13, 'con_email..…' => 3, 'time.......…' => 1, 'seo........…' => 33, 'relation...…' => 4, 'source.....…' => 1, 'category...…' => 4, )-array ( 'publish_dat…' => 1, 'headline...…' => 10, 'con_email..…' => 1, 'seo........…' => 26, 'source.....…' => 1, 'category...…' => 4, )
    $fid = InputVars::stringSlashedGETPOST('fid'); // -
    // array ( 'on' => 10, )
    $html_default = InputVars::boolPOST('html_default'); // alpha
    // array ( 'on' => 10, )
    $html_show = InputVars::boolPOST('html_show'); // alpha
    // array ( '' => 36, 'Kvakoš 765…' => 7, )
    $input_before = InputVars::stringSlashedPOST('input_before'); // empty
    // array ( '' => 23, 'Kvakoš 765…' => 20, )
    $input_default = InputVars::stringSlashedPOST('input_default'); // empty
    // array ( 'now' => 1, 'txt' => 21, 'log' => 21, )
    $input_default_f = InputVars::stringSlashedPOST('input_default_f'); // alpha
    // array ( 'Datum uve' => 1, 'Reader\'s Us…' => 5, 'Reader\'s e-…' => 1, '' => 20, 'Headline of…' => 3, 'Kvakoš 765…' => 8, 'Source of t…' => 1, 'Category' => 4, )
    $input_help = InputVars::stringSlashedPOST('input_help'); // empty
    // array ( 'qte' => 31, 'num' => 1, 'co2' => 11, )
    $input_insert_func_f = InputVars::stringSlashedPOST('input_insert_func_f'); // alnum
    // array ( '' => 31, 'Kvakoš 765…' => 12, )
    $input_insert_func_p = InputVars::stringSlashedPOST('input_insert_func_p'); // empty
    // array ( '' => 36, 'Kvakoš 765…' => 7, )
    $input_morehlp = InputVars::stringSlashedPOST('input_morehlp'); // empty
    // array ( 0 => 41, '#sLiCe-4429…' => 1, 'v486f77206f…' => 1, )
    $input_show_func_c = InputVars::stringSlashedPOST('input_show_func_c');
    // array ( 'dte' => 1, 'fld' => 35, 'sel' => 1, 'txt' => 2, 'mch' => 3, 'mse' => 1, )
    $input_show_func_f = InputVars::stringSlashedPOST('input_show_func_f'); // alpha
    // array ( '1:10:1:2' => 1, '' => 12, 'Džusík s …' => 2, 'Kvakoš 765…' => 24, '::::::{"1"#…' => 3, ':::::::{"1"…' => 1, )
    $input_show_func_p = InputVars::stringSlashedPOST('input_show_func_p'); // empty
    // array ( 'date' => 1, 'unique' => 5, 'e-unique' => 3, 'text' => 17, 'bool' => 1, 'pwd' => 16, )
    $input_validate_f = InputVars::stringSlashedPOST('input_validate_f');
    // array ( '' => 21, ':' => 1, 'con_email..…' => 1, 'headline...…' => 2, 'Kvakoš 765…' => 18, )
    $input_validate_p = InputVars::stringSlashedPOST('input_validate_p'); // empty
    $show_in_search   = InputVars::boolPOST('show_in_search');
    // array ( 'Přihlásit' => 4, )
    $submit = InputVars::boolPOST('submit');
    // array ( 1 => 27, 0 => 15, )
    $text_stored = InputVars::boolPOST('text_stored');
    // array ( 'on' => 15, )
    $translation = InputVars::boolPOST('translation'); // alpha

    $return_url = InputVars::stringGETPOST('return_url');
    $upd_edit = InputVars::boolPOST('upd_edit');
    // array ( 1 => 42, ' Změnit [^…' => 1, )
    $update = InputVars::boolPOST('update');
    $cancel = InputVars::boolPOST('cancel');

    $Msg = InputVars::messageGETPOST();
} catch (Exception $e) {
    AA_Adminpageutil::pageParameterError($e);
}

$slice_fields = AA_Fields::isSliceField($fid);

if ($upd_edit) {
    $back_admin_url = get_admin_url('se_inputform.php', ['fid' => $fid]);
} else {
    $back_admin_url = get_admin_url('se_fields.php', ($slice_fields ? ['slice_fields' => 1] : []));
}

if ($cancel) {
    go_url($back_admin_url);
}

if (!IfSlPerm(PS_FIELDS)) {
    AA_Adminpageutil::MsgPageMenu(get_admin_url("index.php"), _m("You do not have permissions to change fields settings"), "admin");
    exit;
}

$err = [];          // error array (Init - just for initializing variable
$field_data = [];

/** QVaidateInput function
 *
 * @param $variableName
 * @param $inputName
 * @param $variable
 * @param $err  (by link)
 * @param $needed
 * @param $type
 */
function QValidateInput($variableName, $inputName, $variable, &$err, $needed, $type): void
{
    if ($variable !== null) {
        ValidateInput($variableName, $inputName, $variable, $err, $needed, $type);
    }
}

/** Qvarsetadd function
 * @param $varname
 * @param $type   'quoted' - the value is addslashes()-ed (stringSlashedPOST), 'number'
 * @param $value
 */
function Qvarsetadd($varname, $type, $value): void
{
    global $field_data;
    if ($value !== null) {
        $field_data[$varname] = ($type === 'quoted') ? stripslashes($value) : $value;
    }
}

/** get_params function
 * Finds the first ":" and fills the part before ":" into $fnc, after ":" into $params.
 *   (c) Jakub, 28.1.2003
 * @param $src
 * @param $fnc (by link)
 * @param $params (by link)
 */
function get_params($src, &$fnc, &$params): void
{
    if (str_contains($src, ":")) {
        $params = substr($src, strpos($src, ":") + 1);
        $fnc = substr($src, 0, strpos($src, ":"));
    } else {
        $params = "";
        $fnc = $src;
    }
}

if ($update) {
    do {
        QValidateInput("input_before", _m("Before HTML code"), $input_before, $err, false, "text");
        QValidateInput("input_help", _m("Help for this field"), $input_help, $err, false, "text");
        QValidateInput("input_morehlp", _m("More help"), $input_morehlp, $err, false, "text");
        QValidateInput("input_default", _m("Default"), $input_default, $err, false, "text");
        QValidateInput("input_show_func", _m("Input show function"), $input_show_func_f, $err, false, "text");

        $alias_err = _m("Alias must be always _# + 8 UPPERCASE letters, e.g. _#<b>SOMTHING</b>.");
        for ($iAlias = 1; $iAlias <= 3; $iAlias++) {
            $alias_var = "alias" . $iAlias;
            $alias_name = $_POST[$alias_var] ? (($_POST[$alias_var . '_disable'] == 1) ? 'X#' : '_#') . $_POST[$alias_var] : '';

            QValidateInput("alias" . $iAlias, _m("Alias") . " " . $iAlias, $alias_name, $err, false, "alias");
            $alias_var = "alias" . $iAlias . "_help";
            QValidateInput("alias" . $iAlias . "_help", $alias_err . $iAlias, $$alias_var, $err, false, "text");
            $alias_var = "alias" . $iAlias . "_func";
            QValidateInput("alias" . $iAlias . "_func", _m("Function") . $iAlias, $$alias_var, $err, false, "text");

            Qvarsetadd("alias" . $iAlias, "quoted", $alias_name);
            Qvarsetadd("alias" . $iAlias . "_help", "quoted", $GLOBALS["alias" . $iAlias . "_help"]);
            Qvarsetadd("alias" . $iAlias . "_func", "quoted", $GLOBALS["alias" . $iAlias . "_func_f"] . ":" . $GLOBALS["alias" . $iAlias . "_func"]);
        }



        if (count($err)) {
            break;
        }
        Qvarsetadd("input_before", "quoted", $input_before);
        Qvarsetadd("input_help", "quoted", $input_help);
        Qvarsetadd("input_morehlp", "quoted", $input_morehlp);
        Qvarsetadd("input_default", "quoted", "$input_default_f:$input_default");
        // mark as multiple
        // Mark field as multiple is not necessary - we can remove this
        // property in the future. Honza, 2006-10-17
        // On the other hand we use it for marking the field as translatable
        // Honza, 2014-03-24

        /** @var class-string<Widget> $widget_class */
        $widget_class = Widget::constructClassName($input_show_func_f);
        Qvarsetadd("multiple", "quoted", ($translation ? 2 : 0) + ($widget_class::multiple() ? 1 : 0));

        // setting input show function

        // the constants are packed in order it could be easily passed
        // to another script
        $input_show_func_c_real = ($input_show_func_c[0] === 'v') ? pack_id(substr($input_show_func_c, 1)) : stripslashes($input_show_func_c);
        $isf_parameters = $widget_class::getClassProperties();
        $isf            = stripslashes($input_show_func_f);
        if (isset($isf_parameters['const'])) {
            $isf .= ':' . $input_show_func_c_real;
            // if we use relation between slices, then the validation should be 'id'
            // and insert function should be ids (which is most important mainly
            // for "Related Item Window" - because without it, the IDS are prefixed by x, y or z)
            if (str_starts_with($input_show_func_c_real, '#sLiCe-')) {
                // allowed insert functions are ids, and both computed functions
                if (!in_array($input_insert_func_f, ['ids','com','co2'])) {
                    $input_insert_func_f = 'ids';
                    $input_insert_func_p = '';
                }
                $input_validate_f    = 'id';
                $input_validate_p    = '';

            }
        }
        $isf     .= ':' . stripslashes($input_show_func_p);

        // editors of this slice may edit the items a related-item field edits (IsItemEditable()), so a
        // field that starts editing another slice needs an admin who may edit all items there; a field
        // only pointing there does not count - adding the edit button later has to pass here
        $edit_target = RelatedItemEditTarget(AA_Object::factory($widget_class, Widget::parseClassProperties($isf)));
        if (($edit_target !== '') && ($edit_target !== RelatedItemEditTarget(AA_Slice::getOwnModule(AA::$module_id)?->getWidget($fid))) && !IfSlPerm(PS_EDIT_ALL_ITEMS, $edit_target)) {
            $err['const'] = MsgErr(_m("You can relate only to a slice where you may edit all items"));
            break;
        }

        // unslashed parts: a packed v<hex> group name holds raw bytes, so the whole string must not be stripslashes()-ed
        Qvarsetadd("input_show_func", "text", $isf);
        Qvarsetadd("input_validate", "quoted", "$input_validate_f:$input_validate_p");
        Qvarsetadd("feed", "quoted", (string) $feed);

        // setting input insert function
        $iif = "$input_insert_func_f:$input_insert_func_p";
        Qvarsetadd("input_insert_func", "quoted", $iif);
        Qvarsetadd("html_default", "number", ($html_default ? 1 : 0));
        Qvarsetadd("html_show", "number", ($html_show ? 1 : 0));
        Qvarsetadd("text_stored", "number", $text_stored);
        Qvarsetadd("search_pri", "number", $show_in_search ? 100 : 0);   // standard value is 100, zero means no search (no other meaning of this field, I think. HM 2025-04-02)

        AA::Metabase()->doUpdate('field', ['id' => $fid, 'slice_id' => AA::$module_id] + $field_data, null, "F" . AA_Fields::createShortId($fid) . '@' . pack_id(AA::$module_id));
        AA::Pagecache()->invalidateFor(AA::$module_id);  // invalidate old cached values

        if (!count($err)) {
            go_url(get_url($return_url ? expand_return_url(1) : $back_admin_url, ['Msg' => _m("Fields update successful")]));  // back to field page
        }
    } while (0);           //in order we can use "break;" statement
}

// lookup constants
$constants['AA_OPTGROUP 1'] = _m('Constant Group');
$constants[] = "";   // add blank constant as the first option

// we encode the value so it could be passed to another script easily
// (javascript escape is not good solution - it is incompatible with php
// urldecode()
foreach (GetConstants('lt_groupNames', 'name') as $val => $name) {
    $constants[varname4form($val)] = $name;
}

$constants['AA_OPTGROUP 2'] = _m('Slices');

// add slices to constant array (good for related stories, link to authors ...)
// slices only - an Alerts module has no items to offer
foreach ($g_modules as $k => $v) {
    if ($v['type'] === 'S') {
        $constants["#sLiCe-" . $k] =  $v['name'];
    }
}

// load field
if (!($fld = AA_Field::factoryFromDb($fid, AA::$module_id))) {
    MsgPage(_m("No field found"), $back_admin_url);
}

if (!$update) {      // load defaults
    $input_before  = $fld['input_before'];
    $input_help    = $fld['input_help'];
    $input_morehlp = $fld['input_morehlp'];

    for ($iAlias = 1; $iAlias <= 3; $iAlias++) {
        $GLOBALS["alias" . $iAlias]            = substr($fld["alias" . $iAlias], 2);
        $GLOBALS["alias" . $iAlias . "_disable"] = (str_starts_with($fld["alias" . $iAlias], 'X#'));
        $GLOBALS["alias" . $iAlias . "_help"]    = $fld["alias" . $iAlias . "_help"];
        get_params($fld["alias" . $iAlias . "_func"], $GLOBALS["alias" . $iAlias . "_func_f"], $GLOBALS["alias" . $iAlias . "_func"]);
    }

    get_params($fld["input_default"], $input_default_f, $input_default);
    get_params($fld["input_insert_func"], $input_insert_func_f, $input_insert_func_p);
    get_params($fld["input_validate"], $input_validate_f, $input_validate_p);

    // switching type of show
    get_params($fld["input_show_func"], $input_show_func_f, $input_show_func_p);

    // which parameters uses this widget?
    /** @var class-string<Widget> $widget_class */
    $widget_class   = Widget::constructClassName($input_show_func_f);
    $isf_parameters = $widget_class::getClassProperties();

    if (isset($isf_parameters['const'])) {
        get_params($input_show_func_p, $input_show_func_c_real, $input_show_func_p);
        $input_show_func_c = (str_starts_with($input_show_func_c_real, '#sLiCe-')) ? $input_show_func_c_real : varname4form($input_show_func_c_real);
    }

    $html_default   = $fld["html_default"];
    $html_show      = $fld["html_show"];
    $feed           = $fld["feed"];
    $text_stored    = $fld["text_stored"];
    $translation    = $fld["multiple"] & 2;
    $show_in_search = $fld["search_pri"] != 0;
}


$headcode = '
<script>
  function CallConstantEdit(as_new) {
    var conid = document.f.input_show_func_c.value
    if ( conid.substring(0,7) == \'#sLiCe-\' ) {
      if (as_new) {
        alert(\'' . _m("You selected slice and not constant group. It is impossible to create slice from here.") . '\');
        return;
      }
      window.location = GetUrl("' . get_admin_url("index.php") . '", ["change_id=" + conid.substring(7) ]);  
      return;
    }
    if ( conid != "" ) {
      let url = "' . get_admin_url('se_constant.php', ['return_url' => 'se_inputform.php', 'fid' => $fid]) . '";
      url += ( (as_new != 1) ? "&group_id=" : "&as_new=") + encodeURIComponent(conid);
      window.location=url;
    }
  }
  
  function ResetAlias(number) {
      document.querySelector("input[name=alias"+number+"]").value = "";
      document.querySelector("select[name=alias"+number+"_func_f]").value = "";
      document.querySelector("textarea[name=alias"+number+"_func]").value = "";
      document.querySelector("textarea[name=alias"+number+"_help]").value = "";
  }
</script>';

$apage = new AA_Adminpageutil('sliceadmin', ($slice_fields ? 'slice_fields' : 'fields'));
$apage->setTitle(_m("Admin - configure Fields"));
$apage->setSubtitle(_m("WARNING: Do not change this setting if you are not sure what you're doing!"));
$apage->addRequire('aa-code@1');
$apage->addRequire('aa-params@1');
// cached by the browser; not deferred - <aa-params> reads it when the module runs
$apage->addRequire(getFrmJavascriptCached(Paramwizard::script(['INPUT_TYPES', 'DEFAULT_VALUE_TYPES', 'VALIDATE_TYPES', 'INSERT_TYPES', 'FIELD_FUNCTIONS']), 'aa-params', ''), 'AA_Req_Headcode');
$apage->addRequire('aa-jslib');   // just for AA_Message() copy to clipboard
$apage->addRequire(get_aa_url('javascript/js_lib.min.js', ['v' => AA_JS_VERSION], false));


$apage->addRequire($headcode, 'AA_Req_Headcode');
$apage->printHead($err, $Msg);

$form_buttons = [
    "update"   => ["type" => "hidden","value" => "1"],
    "fid"      => ["type" => "hidden", "value" => $fid],
    "update",
    "upd_edit" => ["type" => "submit", "value" => _m("Update & Edit")],
    "cancel2"  => ['value' => _m('Show History'), "url" => ChangesMonitor::getHistoryUrl("F" . AA_Fields::createShortId($fid) . '@' . pack_id(AA::$module_id))],
    "cancel"   => ["url" => "se_fields.php" . ($slice_fields ? '?slice_fields=1' : '')],
];

FrmTabCaption(_m("Field properties") . ': ' . safe($fld['name'] . ' (' . $fld['id'] . ')'), $form_buttons, true);

$isc_arr = AA_Components::getClassArray('AA\\Widget\\Widget');

$tab_separator = "\n<tr class='aa-tab-line'><td colspan=2></td></tr>\n";

echo "
     <tr>
      <th>" . _m("Input type") . "</th>
      <td>";
FrmSelectEasy("input_show_func_f", $isc_arr, $input_show_func_f);
echo "<div class=tabhlp>" . _m("Input field type in Add / Edit item.") . "</div>";
echo '<aa-params' . htmlattr(['list' => 'INPUT_TYPES', 'type-name' => 'input_show_func_f', 'store-key' => AA::$module_id . '/' . $fid]) . '>';
echo "\n<div class='flex aa-input-const'>\n<strong>" . _m("Constants") . "</strong>\n<div>";
FrmSelectEasy("input_show_func_c", $constants, $input_show_func_c);

$constants_menu = explode('|', str_replace(" ", "&nbsp;", _m("Edit|Use as new|New")));

echo " <div class=tabhlp>" . _m("Choose a Constant Group or a Slice.") . "</div>
            </div>
             <div>
              <a class='btn btn-s' href='javascript:CallConstantEdit(0)'>&larr;&nbsp;" . $constants_menu[0] . "</a>
              <a class='btn btn-s' href='javascript:CallConstantEdit(1)'>&larr;&nbsp;" . $constants_menu[1] . "</a>
              <a class='btn btn-s' href='" . get_admin_url('se_constant.php', ['return_url' => 'se_inputform.php', 'fid' => $fid]) . "'>" . $constants_menu[2] . "</a>
             </div>
            </div>";

echo '<div class="aa-params-raw"><label for="input_show_func_p"><strong>' . _m("Parameters") . '</strong></label>';
echo "<textarea name=input_show_func_p id=input_show_func_p rows=4 cols=50 wrap=\"virtual\">" . safe($input_show_func_p) . "</textarea></div></aa-params>
      </td>
      </tr>";

FrmInputChBox("translation", _m("Allow translation"), $translation, false, '', 1, false, _m("Only Text Area and Text Field widgets allow translation. Languages should be set on Slice Setting page."));

echo "<tr><th>" . _m("Default") . "</th>
      <td>";
// txt and qte is the same, so it is better to use the only one
if ($input_default_f === 'qte') {
    $input_default_f = 'txt';
}
FrmSelectEasy("input_default_f", AA_Components::getClassArray('AA_Generator_'), $input_default_f);
echo "<div class=tabhlp>" . _m("How to generate the default value") . "</div>";
echo '<aa-params' . htmlattr(['list' => 'DEFAULT_VALUE_TYPES', 'type-name' => 'input_default_f', 'store-key' => AA::$module_id . '/' . $fid]) . '>';
echo '<div class="aa-params-raw"><label for="input_default"><strong>' . _m("Parameters") . '</strong></label>';
echo "<input type=\"text\" name=input_default id=input_default class=aa-w-full value=\"" . safe($input_default) . "\"></div></aa-params>
      </td>
     </tr>";
echo "
     <tr>
         <th>" . _m("Validate") . "</th>
         <td>";
FrmSelectEasy("input_validate_f", getSelectBoxFromParamWizard($VALIDATE_TYPES), $input_validate_f);

echo '<aa-params' . htmlattr(['list' => 'VALIDATE_TYPES', 'type-name' => 'input_validate_f', 'store-key' => AA::$module_id . '/' . $fid]) . '>';
echo '<div class="aa-params-raw"><label for="input_validate_p"><strong>' . _m("Parameters") . '</strong></label>';
echo "<input type=text name=input_validate_p id=input_validate_p class=aa-w-full value=\"" . safe($input_validate_p) . "\"></div></aa-params>
         </td>
      </td>
     </tr>";
echo "
     <tr>
         <th>" . _m("Stored as") . "</th>
         <td>";
if ($fld['in_item_tbl']) {
    echo _m('Stored in <em>item</em> table - it is not possible to change store method');
} else {
    $text_rows    = DB_AA::count(['content','item'], [['content.item_id', 'item.id', 'j'], ['item.slice_id', AA::$module_id, 'l'], ['content.field_id', $fld['id']], ['content.flag', 64, 'set']]);
    $numeric_rows = DB_AA::count(['content','item'], [['content.item_id', 'item.id', 'j'], ['item.slice_id', AA::$module_id, 'l'], ['content.field_id', $fld['id']], ['content.flag', 64, 'unset']]);
    FrmSelectEasy("text_stored", ['1' => _m('Text'), '0' => _m('Number')], $text_stored);
    echo "<div class=tabhlp>" . _m('Text') . ": $text_rows, " . _m('Number') . ": $numeric_rows</div>";
}
echo "
         </td>
      </td>
     </tr>";
echo "
     <tr>
         <th>" . _m("Insert") . "</th>
         <td>";
FrmSelectEasy("input_insert_func_f", AA_Components::getClassArray('AA_Inserter_'), $input_insert_func_f);
echo "<div class=tabhlp>" . _m("Defines how value is stored in database.") . "</div>";
echo '<aa-params' . htmlattr(['list' => 'INSERT_TYPES', 'type-name' => 'input_insert_func_f', 'store-key' => AA::$module_id . '/' . $fid]) . '>';
echo '<div class="aa-params-raw"><label for="input_insert_func_p"><strong>' . _m("Parameters") . '</strong></label>';
echo "<textarea name=input_insert_func_p id=input_insert_func_p rows=3 cols=50 wrap=virtual>" . safe($input_insert_func_p) . "</textarea></div></aa-params>
         </td>
     </tr>";
echo $tab_separator;

FrmInputChBox("html_show", _m("Show 'HTML' / 'plain text' option"), $html_show);
FrmInputChBox("html_default", _m("'HTML' as default"), $html_default, false, '', 1, false, _m('HTML option means, that the field is printed as filled using {field...........} alias. Plain text means the newlines are converted to &lt;br&gt; etc. HTML is good option for any nontextual data, at least.'));
FrmTextarea("input_help", _m("Help for this field"), $input_help, 2, 50, false, _m("Shown help for this field"), code: true);
FrmInputText("input_morehlp", _m("More help"), $input_morehlp, 254, '', false, _m("Text shown after user click on '?' in input form"));
FrmTextarea("input_before", _m("Before HTML code"), $input_before, 4, 50, false, _m("Code shown in input form before this field"), code: true);
echo $tab_separator;
FrmInputChBox("show_in_search", _m("Searchable in AA Item Manager"), $show_in_search, false, '', 1, false, _m('The field is shown in Search box in Item Manager.'));
FrmStaticText(_m("Feeding mode"), getFrmSelectEasy("feed", inputFeedModes(), $feed), _m("Should the content of this field be copied to another slice if it is fed?"), "", false);

echo getFrmTabInnerSeparator(_m("ALIASES used in views to print field content (%1)", [$fld['id']]));


$myarray = $FIELD_FUNCTIONS['items'];
foreach ($myarray as $key => $val) {
    $func_types[$key] = $key . " - " . $val['name'];
}
//asort($func_types);

for ($iAlias = 1; $iAlias <= 3; ++$iAlias) {
    $alias_name    = "alias$iAlias";
    $alias_func_f  = $alias_name . "_func_f";
    $alias_func    = $alias_name . "_func";
    $alias_help    = $alias_name . "_help";
    $alias_disable = $alias_name . "_disable";
    $alias_value   = $$alias_name;
    $alias_id_att  = strlen($alias_value) ? "id=\"alias$alias_value\"" : '';
    $alias_hlp     = '<aa-params' . htmlattr(['list' => 'FIELD_FUNCTIONS', 'type-name' => $alias_func_f, 'view' => 'help']) . '></aa-params>';
    $disbled_chb   = getFrmChBoxEasy($alias_disable, $$alias_disable, '', 1);
    $aname_row     = "<div class=\"flex f-baseline\">";
    $aname_row    .=  "<div>_#<input name=\"$alias_name\" $alias_id_att type=text size=16 maxlength=8 value=\"$alias_value\" pattern=\"[A-Z0-9_#]{8}\" placeholder=\"" . _m("8 CHARS") . "\" title=\"" . _m("8 UPPERCASE letters or _") . "\"></div>";
    $aname_row    .=  "<label class=\"sz-xs pr-1 pl-1\">$disbled_chb" . _m('Disabled') . "</label>";
    $aname_row    .=  "<button type=button onclick=\"navigator.clipboard.writeText('_#'+document.querySelector('input[name=$alias_name]').value).then(() => { AA_Message('Copied to clipboard','info'); });\" title=\"" . _m('Copy to clipboard') . "\">&#10697;</button>";
    $aname_row    .=  "<input type=button value=\"" . _m('Reset') . "\" onclick=\"ResetAlias($iAlias)\">";
    $aname_row    .= "</div>";

    FrmStaticText(_m("Alias") . " $iAlias", $aname_row, '', "", false);
    FrmInputSelect($alias_func_f, _m("Function"), $func_types, $$alias_func_f, false, $alias_hlp);
    FrmTextarea($alias_func, _m("Parameters"), $$alias_func, 8, 60, false, AA_View::getViewJumpLinks('view.php?' . $$alias_func), code: true); // added for f_v parameters
    FrmTextarea($alias_help, _m("Description"), $$alias_help, 2, 0, code: 'html');
    if ($iAlias !== 3) {
        echo "\n    \n<tr class='aa-tab-line'><td colspan=2></td></tr>\n";
    }
}

FrmTabEnd($form_buttons);

$apage->printFoot();
