<?php
/** PHP version 7.2+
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

// expected $view_type for both - new and edit
// expected $view_id for editing specified view or $new

use AA\IO\DB\DB_AA;
use AA\Optimize\ViewListingColumns;
use AA\Search\ConditionsInput;
use AA\Search\StoredConditions;
use AA\Util\ChangesMonitor;
use AA\Util\InputVars;

require_once __DIR__ . "/../include/init_page.php";
require_once __DIR__ . "/../include/formutil.php";
require_once __DIR__ . "/../include/varset.php";
require_once __DIR__ . "/../include/item.php";     // GetAliasesFromField funct def
require_once __DIR__ . "/../include/discussion.php";  // GetDiscussionAliases funct def

try {
    // array ( '<img src="/…' => 31, )
    $aditional = InputVars::stringPOST('aditional');
    // array ( '<input type…' => 31, )
    $aditional2 = InputVars::stringPOST('aditional2');
    // array ( '<input type…' => 31, )
    $aditional3 = InputVars::stringPOST('aditional3');
    // array ( '<input type…' => 31, )
    $aditional4 = InputVars::stringPOST('aditional4');
    // array ( '' => 26, '+ěščřž…' => 3, '12378909876…' => 1, '🐵' => 1, )
    $aditional6 = InputVars::stringPOST('aditional6'); // empty
    // array ( '</table></t…' => 31, )
    $after = InputVars::stringPOST('after');
    // array ( '<table bgco…' => 31, )
    $before = InputVars::stringPOST('before');
    // array ( '<table wid…' => 31, )
    $even = InputVars::stringPOST('even');
    // array ( 'on' => 12, )
    $even_odd_differ = InputVars::boolPOST('even_odd_differ');
    // array ( 'skhjvbsahjk…' => 27, '' => 2, 'jo' => 2, )
    $field3 = InputVars::stringPOST('field3'); // alpha, empty
    // array ( 'on' => 2, )
    $flag0 = InputVars::boolPOST('flag0');
    $flag1 = InputVars::boolPOST('flag1');
    $flag2 = InputVars::boolPOST('flag2');
    $flag3 = InputVars::boolPOST('flag3');
    $flag4 = InputVars::boolPOST('flag4');
    $flag5 = InputVars::boolPOST('flag5');
    $flag6 = InputVars::boolPOST('flag6');
    $flag7 = InputVars::boolPOST('flag7');
    // array ( '<img src=/a…' => 31, )
    $img1 = InputVars::stringPOST('img1');
    // array ( '<img src=/a…' => 31, )
    $img2 = InputVars::stringPOST('img2');
    // array ( '<img src=/a…' => 31, )
    $img3 = InputVars::stringPOST('img3');
    // array ( '<img src=/a…' => 31, )
    $img4 = InputVars::stringPOST('img4');
    // array ( 23 => 12, 21 => 19, )
    $modification = InputVars::intPOST('modification');
    // array ( 'test diskuse' => 29, '🐵' => 1, 'test diskus…' => 1, )
    $name = InputVars::stringPOST('name');
    // array ( '<tr><td wid…' => 31, )
    $odd = InputVars::stringPOST('odd');
    // array ( '<script Lan…' => 31, )
    $remove_string = InputVars::stringPOST('remove_string');
    $show_if = InputVars::stringPOST('show_if');
    $show_else = InputVars::stringPOST('show_else');
    // array ( ' Změnit [^…' => 31, )
    $update = InputVars::boolPOST('update');
    // array ( 3144 => 20, 3076 => 1, )-array ( 3144 => 31, )
    $view_id = InputVars::intGETPOST('view_id'); // -
    // array ( 'discus' => 31, )
    $view_type = InputVars::stringGETPOST('view_type'); // alpha

    $filters = InputVars::arrayPOST('filters'); // ['new0' => ['description' => 'test', 'conds' => 'test'],...]

    $new_templ = InputVars::boolGET('new_templ');
    $view_view = InputVars::intGET('view_view'); // -

    $cancel = InputVars::boolPOST('cancel');

    $Msg = InputVars::messageGETPOST();
} catch (Exception $e) { AA_Adminpageutil::pageParameterError($e); }

// ----------------------------------------------------------------------------
/** get_row_count function
 *
 * @param       $s
 * @param  int  $cols
 * @param  int  $maxrows
 *
 * @return number of rows
 */
function get_row_count($s, int $cols, int $maxrows): int
{
    $retval = (int)(1 + strlen($s) / $cols);
    return ($retval > $maxrows) ?  $maxrows : $retval;
}

/**  Shows the top part of the Alerts Selection Set view
 *
 * @noinspection PhpUnused - used down
 * @see          __FILE__:365 (search "function:"))
 */
function show_digest_filters(): void
{
    global $view_id;

    // Show the radio buttons "Group by selection"
    if ($data = DB_AA::select1([], 'SELECT aditional, aditional3 FROM view', [['id', ($view_id ?: 0), 'i']])) {
        $group = $data["aditional"];
        $sort  = $data["aditional3"];
    } else {
        $group = 0;
    }

    echo "<tr><th>"._m("Group by selections")."</th>
        <td><b><input type=\"radio\" name=\"aditional\" value=\"1\" "
        .($group ? "checked" : "")."> ".
        _m("Yes. Write sort[] to the conds[] field for each Selection.")."<br>
        <input type=\"radio\" name=\"aditional\" value=\"0\" "
        .($group ? "" : "checked")."> ".
        _m("No. Use this sort[]:")."</b>
        <aa-code syntax=\"html\"><textarea name=\"aditional3\" cols=\"50\" rows=".get_row_count($sort, 50, 4).">"
        .safe($sort)."</textarea></aa-code>
        </td>
    </tr>";

    // Show the Selections
    $data = DB_AA::select([], 'SELECT * FROM alerts_filter', [['vid', ($view_id ?: 0), 'i']]);
    $rows = count($data);
    for ($irow = 0; $irow < $rows+2; $irow ++) {
        $rowid   = ($irow < $rows) ? $data[$irow]['id'] : "new$irow";
        $rowdesc = ($irow < $rows) ? $data[$irow]['description'] : '';
        $rowcond = ($irow < $rows) ? $data[$irow]['conds'] : '';
        FrmInputText("filters[$rowid][description]", _m("Alerts Selection") . " " . ($irow + 1) . " " . _m("Description"), $rowdesc, 100, 50);
        FrmTextarea("filters[$rowid][conds]", "conds[]", $rowcond, get_row_count($rowcond, 50, 4), 50, false, "", "https://apc-aa.sourceforge.net/faq/#215", code: true);
    }
    FrmStaticText("", _m("If you need more selections, use 'Update' and on next Edit two empty boxes appear."));
}

/** store_digest_filters function
 *  Stores info from the top part of the Alerts Selection Set view
 *
 * @noinspection PhpUnused - used down
 * @see __FILE__:365 (search "function:"))
 */
function store_digest_filters(): void
{
    global $view_id, $created, $filters, $err, $aditional, $aditional3;
    // aditional is a text field of other view types, so it is read as a string
    if (!AA_Views::storeDigestFilters($view_id, AA::$module_id, (int) $aditional, $aditional3, $filters, $created)) {
        $err["DB"] = MsgErr(_m("Can't change slice settings"));
    }
}

// ----------------------------------------------------------------------------
/** OrderFrm function
 * @param $name
 * @param $txt
 * @param $val
 * @param $order_fields
 * @param $easy_order=false
 */
function OrderFrm($name, $txt, $val, $order_fields, $easy_order=false, $group=false): void
{
    global $vw_data, $view_field_names;
    $name=safe($name); $txt=safe($txt);

    $order_type = $easy_order ?
        [0=>_m("Ascending"), 1 => _m("Descending")] :
        [0=>_m("Ascending"), 1 => _m("Descending"), 2 => _m("Ascending by Priority"), 3 => _m("Descending by Priority")];
    echo "<tr><td><b>$txt</b> ";
    echo "</td>\n<td>";
    FrmSelectEasy($name, $order_fields, $val);
    // direction variable name - construct from $name
    $dirvarname = substr($name,0,1).substr($name,-1)."_direction";
    FrmSelectEasy($dirvarname, $order_type, $vw_data[$dirvarname]);
    if ( $group ) {
        FrmSelectEasy("gb_header", getViewGroupFunctions(), $vw_data['gb_header']);
        if (isset($view_field_names['group_limit'])) {
            $limit_help = _m('For groups by the whole value of a field, ascending or descending. An item with more values of the field is then listed in each of its groups.');
            echo ' <label title="' . safe($limit_help) . '">' . _m('max. items in a group') . ' <input type="number" name="group_limit" min="0" max="65535" style="width:6em" value="' . safe((string) ($vw_data['group_limit'] ?: '')) . '"></label>';
        }
        if (isset($order_fields['AA_OPTGROUP_aliases'])) {
            echo "<div class=tabhlp>"._m("grouping by an alias is slow as well - the alias is computed for all the items of the listing")."</div>";
        }
    }
    //  PrintHelp($hlp);
    echo "</td></tr>\n";
}

/** The aliases of the slice's item fields as further options of the "Group by" select.
 * @return array<string, string> alias => label, after the caption of the option group; [] without aliases
 */
function GroupAliasOptions(AA_Slice $slice): array
{
    $options = [];
    foreach ($slice->getFields() as $field) {
        if (str_starts_with($field->getId(), '_')) {   // a setting of the slice, not a value of an item
            continue;
        }
        foreach ($field->getAliases()->getNames() as $alias) {
            if (AA_Alias::isAliasLike($alias)) {   // the listing takes no other name for an alias
                $options[$alias] = "$alias - " . $field->getName();
            }
        }
    }
    ksort($options);
    return $options ? (['AA_OPTGROUP_aliases' => _m('Aliases')] + $options) : [];
}

/** OrderFrm function
 * @param $name
 * @param $txt
 * @param $val
 */
function OrderAliasFrm($name, $txt, $val): void
{
    global $vw_data;
    $name=safe($name); $txt=safe($txt);

    $order_type = [0=>_m("Ascending"), 1 => _m("Descending"), 4=>_m("Ascending (numeric)"), 5 => _m("Descending (numeric)")];
    echo "<tr><td><b>$txt</b> ";
    echo "</td>\n<td><input name=\"$name\" size=\"14\" maxlength=\"10\" value=\"". safe($val) ."\">";
    $dirvarname = substr($name,0,1).substr($name,-1)."_direction";
    FrmSelectEasy($dirvarname, $order_type, $vw_data[$dirvarname]);
    echo "<div class=tabhlp>"._m("you can sort items by alias instead of fields, but it is very slow (computed for all the items)")."</div></td></tr>\n";
}


/** ConditionForm function
 * @param $name
 * @param $txt
 * @param $val
 */
function ConditionFrm($name, $txt, $val): void
{
    global $cond_fields, $lookup_op, $vw_data;
    $name=safe($name); $txt=safe($txt);
    echo "<tr><td><b>$txt</b> ";
    echo "</td>\n<td>";
    FrmSelectEasy($name, $cond_fields, $val);
    // direction variable name - construct from $name
    $opvarname = substr($name,0,5)."op";
    FrmSelectEasy($opvarname, $lookup_op, $vw_data[$opvarname]);
    // direction variable name - construct from $name

    $condvarname = substr($name,0,5)."cond";
    echo "<input type=\"text\" name=\"$condvarname\" size=\"50\" maxlength=\"254\" value=\"". safe($vw_data[$condvarname]) ."\">";

    // PrintHelp($hlp);
    echo "</td></tr>\n";
}


/** OrderFrm function
 * @param $name
 * @param $txt
 * @param $val
 */
function BitFlagFrm($name, $txt, $val): void
{
    // the $name if $flag0, $flag1, ..
    $num = (preg_match('/(\d+)$/', $name, $matches) ? (int)$matches[1] : 0);
    FrmInputChBox( $name, $txt, $val & (2**$num));
}

/** A help longer than two lines shows two of them, the rest after a click on the switch (CSS .aa-clamp). */
function ViewFormHelp(string $help): string
{
    if (mb_strlen(strip_tags($help)) < 180) {
        return $help;
    }
    return '<div class="aa-clamp"><input type="checkbox" class="aa-clamp-more" aria-label="' . safe(_m('more')) . '" title="' . safe(_m('more')) . '">' . $help . '</div>';
}

/** The code editor of a field in the rows this page puts together itself - the markup FrmTextarea() prints.
 *  @param string $placeholder never shown by the editor; CSS asks :placeholder-shown whether the field is empty
 */
function ViewCodeArea(string $name, string $value, int $rows, string $placeholder): string
{
    return '<aa-code syntax="html"><textarea id="' . safe($name) . '" name="' . safe($name) . '" rows="' . $rows . '" class="aa-w-full" placeholder="' . safe($placeholder) . '">' . safe($value) . '</textarea></aa-code>';
}

$view_id = (int) $_REQUEST['view_id'];  // sanitize
if ($view_id) {
    $view      = AA_Views::getViewNumeric($view_id);
    $view_type = $view->f('type');
}


$back_url = ( ($view_type === 'categories' || $view_type === 'links') ?
                get_aa_url('modules/links/modedit.php') :
                get_admin_url('se_views.php') );

if ($cancel) {
    go_url( $back_url );
}

// If you try to edit a view in different slice, you should jump there
if ($view_id) {
    if (unpack_id($view->f('slice_id')) != AA::$module_id) {
        go_url($view->jumpUrl());
    }
}

if (!IfSlPerm(PS_FULLTEXT)) {
    AA_Adminpageutil::MsgPageMenu(StateUrl(self_base()) . "index.php", _m("You do not have permission to change views"), "admin");
    exit;
}

$err = [];          // error array (Init - just for initializing variable
$varset      = new Cvarset();
$p_slice_id  = q_pack_id(AA::$module_id);
$slice = AA_Slice::getModule(AA::$module_id);

$VIEW_FIELDS      = getViewFields();
$view_field_names = getViewTypes()[$view_type];
// a setting an older database has no column for (ViewListingColumns) is not offered
$view_field_names = array_diff_key($view_field_names ?? [], array_flip(ViewListingColumns::absent()));   // no type: the page goes back below
$view_type_info   = getViewTypesInfo($view_type);
// "Add view ID as HTML comment" goes with the other switches, after "Show only if"
if (isset($view_field_names['flag0'], $view_field_names['flag1'])) {
    $id_comment       = ['flag0' => $view_field_names['flag0']];
    unset($view_field_names['flag0']);
    $flags_at         = array_search('flag1', array_keys($view_field_names), true);
    $view_field_names = array_slice($view_field_names, 0, $flags_at, true) + $id_comment + array_slice($view_field_names, $flags_at, null, true);
}

// One control holds all the conditions of the view; a database without view.conds has the older three rows.
// As posted: the conditions 1 - 3 of one field for their columns, the others for the text. A form printed
// before the control took the conditions 1 - 3 still posts them in fields of their own - those are kept.
$conds_control = isset($view_field_names['conds']);
$conds_form    = StoredConditions::fromForm(InputVars::arrayPOST('conds'), AA_View::condNamesTaken(($slice instanceof AA_Slice) ? $slice->aa_aliases()->getNames() : []));
$conds_posted  = ['conds' => $conds_form->toText()];
if ($conds_control && !isset($_POST['cond1field'])) {
    [$cond_columns, $conds_rest] = $conds_form->toColumns(AA_View::COND_COLUMNS, ['field' => ViewListingColumns::condsWide() ? AA_View::COND_COLUMN_LIMITS['field'] : AA_View::COND_COLUMN_FIELD_SHORT] + AA_View::COND_COLUMN_LIMITS);
    $conds_posted = ['conds' => $conds_rest->toText()];
    foreach ($cond_columns as $n => [$cond_field, $cond_op, $cond_value]) {
        $conds_posted += ["cond{$n}field" => $cond_field, "cond{$n}op" => $cond_op, "cond{$n}cond" => $cond_value];
    }
}

if ( $update ) {
    do {
        foreach ($VIEW_FIELDS as $k => $v) {
            if ( $v["validate"] && !isset($conds_posted[$k]) ) {   // the conditions are checked as they are read
                ValidateInput($k, $view_field_names[$k], $$k, $err, false, $v["validate"]);
            }
        }

        if ($conds_form->unread()) {
            $err['conds'] = MsgErr(_m('A condition was not read - its field or operator is not allowed here - so the view was not saved. The conditions are shown as they are stored.'));
            // what was posted lacks that row: the form printed from it would drop the condition with the next save
            if ($view_id) {
                // as strings: a NULL column would let the posted value through
                $conds_posted = array_map('strval', array_intersect_key(DB_AA::select1('', 'SELECT * FROM view', [['id', $view_id, 'i']]) ?: [], $conds_posted)) + $conds_posted;
            }
        }

        if (count($err)) {
            break;
        }

        $varset->add("slice_id", "unpacked", AA::$module_id);
        //$varset->add("name", "text", substr($name,0,30));
        $varset->add("type", "text", $view_type);

        $add_later= [];

        foreach ($VIEW_FIELDS as $k => $v) {
            if ( $view_field_names[$k] ) {
                $insval = $_POST[$k];
                if ($v["input"] === "bitflag") {
                    $num             = (preg_match('/^(\D+)(\d+)$/', $k, $matches) ? (int)$matches[2] : 0);
                    $fld             = $matches[1];
                    $add_later[$fld] += (int)$$k * (2**$num);
                    continue;
                }
                if ($v["type"] === "bool") {
                    $insval  = $insval  ? 1 : 0;
                }
                if ($v["type"] === "number") {
                    $insval  = (int) $insval;   // an input left empty is no number for a strict database
                }
                if ($k === 'group_limit') {
                    $insval  = max(0, min(65535, $insval));   // what the column holds
                }
                if (isset($conds_posted[$k])) {
                    $insval  = $conds_posted[$k];
                }
                if ($v["max"]) {
                    $insval  = substr($insval, 0, $v["max"]);
                }
                $varset->add($k, 'text', $insval);
            }
        }
        foreach ($add_later as $k => $v) {
            $varset->add($k, 'number', $v);
        }

        $created = !$view_id;
        if ( $view_id ) {
            $varset->addkey('id','number', $view_id);
               if ( !$varset->doUpdate('view', null, "V.$view_id") ) {  // track history
                $err["DB"] = MsgErr( _m("Can't change slice settings") );
                break;   // not necessary - we have set the halt_on_error
            }
        } elseif ( !($view_id = $varset->doInsert('view')) ) {
            $err["DB"] = MsgErr( _m("Can't insert into view.") );
            break;   // not necessary - we have set the halt_on_error
        }
        AA::Pagecache()->invalidateFor(AA::$module_id);  // invalidate old cached values

        foreach ($view_field_names as $k => $v) {
            if (str_starts_with($k, "function:")) {
                $show_fn = "store_".substr($k,strlen("function:"));
                $show_fn();
            }
        }
        // go_url( $back_url );
    } while(false);

    if ( !count($err) ) {
        $Msg = MsgOk(_m("View successfully changed"));
        // the help under the form quotes the conditions and sort of the view - as just saved, also of a new view
        $view = AA_Views::getViewNumeric($view_id);
        $view->load(true);
        // in order we reread the data from the database (see below)
        unset($update);
    }
}

if ( !$update ) {  // set variables from database
    $vw_data = [];
    if ( $view_id ) {
        // edit specified view data
        $vw_data = DB_AA::select1('', 'SELECT * FROM view', [['id', $view_id, 'i']]);
    } elseif ($new_templ && $view_view) {
        // new view from template
        $vw_data = DB_AA::select1('', 'SELECT * FROM view', [['id', $view_view, 'i']]);
        // only a view of the user's modules, as the list on se_views.php offers - another is like an unknown id
        if ($vw_data && !IsSuperadmin() && empty($g_modules[unpack_id($vw_data['slice_id'])])) {
            $vw_data = [];
        }
    } elseif ( $view_type === 'inputform') {
        // new view - inputform
        $vw_data['odd'] = (new inputform())->getForm(new ItemContent(), $slice); // get current input form template
        $vw_data['type'] = 'inputform';
    } elseif ( $view_type ) {
        // new view - get default values from view table -
        //            take first view of the same type
        $vw_data = DB_AA::select1('', 'SELECT * FROM view', [['type', $view_type]], ['id']);
        if ($vw_data) {
            // its templates - not what it selects, when it shows and what it is marked with
            $no_conds = ['conds' => ''];
            for ($n = 1; $n <= AA_View::COND_COLUMNS; $n++) {
                $no_conds += ["cond{$n}field" => '', "cond{$n}op" => '', "cond{$n}cond" => ''];
            }
            $vw_data = $no_conds + ['show_if' => '', 'show_else' => '', 'flag' => (int) $vw_data['flag'] & ~(VIEW_FLAG_WATCH | VIEW_FLAG_NOCACHE | VIEW_FLAG_NODIRECT)] + $vw_data;
        }
    } else {        // error - someone switched the slice or so
        go_url($back_url);
    }

    // split for datafield fields
    foreach ($VIEW_FIELDS as $k => $v) {
        if (!$view_field_names[$k]) {
            continue;
        }
        if ($v["input"] !== "bitflag") {
            continue;
        }
        $num         = (preg_match('/^(\D+)(\d+)$/', $k, $matches) ? (int)$matches[2] : 0);
        $fld         = $matches[1];
        $vw_data[$k] = (bool)($vw_data[$fld] & (2 ** $num));
    }

    if ( $vw_data ) {
        $view_type = $vw_data['type'];
        // fix for old view type
        if ($view_type === 'script') {
            $view_type = 'javascript';
        }
    } else {
        $vw_data = ["listlen" => 10];   // default values
    }
} else {        // updating - load data into vw_data array
    foreach ($VIEW_FIELDS as $k => $v) {
        if ( $view_field_names[$k] ) {
            $vw_data[$k] = $conds_posted[$k] ?? $$k;
        }
    }
}

// all the operators a condition may have, not a choice of them kept here
$lookup_op = AA_Operators::forSelect();

// lookup group of constatnts
$lookup_groups = GetConstants('lt_groupNames', 'name');


// lookup slice fields
$lookup_fields[''] = " ";  // default - none
if ( $view_type_info['fields'] ) {
    $field_func = $view_type_info['fields'];
    $lf = $field_func();
    $lookup_fields += (is_object($lf) ? $lf->getSearchArray() : $lf);
} else {
    // $serchbar = new AA_Searchbar();
    $lookup_fields = AA_Fields::getFields4Select(AA::$module_id, false, 'name', true, true);
}

// A condition may also ask a field of related items - once the database can keep the longer name of such a field.
// Only for views of items: the other field lists above are not fields of a slice.
$cond_fields   = $lookup_fields;
if (!$view_type_info['fields'] && $slice && isset($view_field_names['cond1field']) && ViewListingColumns::condsWide()) {   // the list reads the fields of every related slice
    $cond_fields += $slice->getSearchfields()->getRelatedArray();
}

$mainmenu = 'sliceadmin';
$submenu  = 'views';
switch ( $view_type ) {
    case 'categories':
        $mainmenu = "modadmin";
        $submenu =  $view_id ? "view$view_id" : "newcatview";
        break;
    case 'links':
        $mainmenu = "modadmin";
        $submenu =  $view_id ? "view$view_id" : "newlinkview";
        break;
}

$apage = new AA_Adminpageutil($mainmenu, $submenu);

$apage->setTitle(_m("Admin - design View"));
$apage->addRequire('aa-code@1');
if (isset($view_field_names['conds'])) {
    $apage->addRequire('aa-conditions@1');
}
$apage->printHead($err, $Msg);

$form_buttons              = ['update'];
if ($view_id) {
    $form_buttons['cancel2']   = ['value'=>_m('Show History'), "url"=> ChangesMonitor::getHistoryUrl("V.".$view_id)];
    $form_buttons['asnew'] = ['js'=> 'document.querySelector(\'input[name=&quot;view_id&quot;]\').value=\'\'; document.querySelector(\'input[name=&quot;update&quot;]\').click();', 'value'=>_m('Save as new')];
}
$form_buttons['cancel']    = ["url"=>"se_views.php"];
$form_buttons['view_id']   = ['value'=> $view_id];
$form_buttons['view_type'] = ['value'=> $view_type];


// Print View Form ----------
FrmTabCaption(_m("Defined Views"), $form_buttons);

$view_url = AA_INSTAL_URL. "view.php?vid=$view_id";
//FrmStaticText(_m("Id"), "<a href=\"$view_url\" title=\"". _m('show this view') ."\">$view_id</a>", false, '', '', false );

// the settings that belong together get a caption; a section starts at the first of its fields the type has
$section_of = [
    'order1'     => 'sort',     'order2' => 'sort', 'group_by2' => 'sort',
    'group_by1'  => 'group',
    'field1'     => 'calendar',
    'cond1field' => 'select',   'conds'  => 'select', 'listlen' => 'select',
    'show_if'    => 'show',
    'flag0'      => 'settings', 'flag1'  => 'settings',
];
$section_title = ['sort' => _m('Sort'), 'group' => _m('Grouping'), 'calendar' => _m('Calendar'), 'select' => _m('Selection'), 'show' => _m('Show only if'), 'settings' => _m('Settings')];
$section       = '';
// "Use different HTML code for even rows" right before "Even Rows": one row, the code only while it is checked
$field_keys    = array_keys($view_field_names);
$even_at       = array_search('even_odd_differ', $field_keys, true);
$even_pair     = ($even_at !== false) && (($field_keys[$even_at + 1] ?? null) === 'even');

foreach ($view_field_names as $k => $v) {
    if (isset($section_of[$k]) && ($section_of[$k] !== $section)) {
        $section = $section_of[$k];
        FrmTabSeparator(safe($section_title[$section]));
        if (($section === 'show') && is_array($v)) {   // how it works: the help of the condition
            echo '<tr><td colspan="2"><div class="tabhlp">' . ViewFormHelp($v['help']) . '</div></td></tr>';
            $v = _m('Condition');
        }
    }
    if (str_starts_with($k, "function:")) {
        $show_fn = "show_".substr($k,strlen("function:"));
        $show_fn();
    }
    // we can define default values for fields (see constants.php)
    if ( !($value = $vw_data[$k]) && $view_type_info[$k]['default'] ) {
        $value = $view_type_info[$k]['default'];
    }

    $input = $VIEW_FIELDS[$k]["input"];

    if (is_array($v)) {
        $label = $v["label"];
        $help  = $v["help"];
        if ($v["input"]) {
            $input = $v["input"];
        }
    } else {
        $label = $v;
        $help  = "";
    }

    // Create quick link to views
    if ( !$help ) {
        $help = AA_View::getViewJumpLinks($value);
    }
    $help = ViewFormHelp((string) $help);

    if ($even_pair && ($k === 'even_odd_differ')) {
        $even_label = $view_field_names['even'];
        echo '<tr class="formrow cont-even aa-view-even"><th><div>' . (is_array($even_label) ? $even_label['label'] : $even_label) . '</div></th><td>'
            . '<label><input type="checkbox" name="even_odd_differ"' . ($value ? ' checked' : '') . '> ' . $label . '</label>'
            . ViewCodeArea('even', (string) ($vw_data['even'] ?: ($view_type_info['even']['default'] ?? '')), 4, '-') . '</td></tr>';
        continue;
    }
    if ($even_pair && ($k === 'even')) {
        continue;
    }
    if (($k === 'show_if') || ($k === 'show_else')) {
        // two rows are enough; "Shown instead" only once there is a condition (CSS)
        echo '<tr class="formrow cont-' . $k . '"><th><div>' . $label . '</div></th><td>' . ViewCodeArea($k, (string) $value, 2, ($k === 'show_if') ? '{qs:id}' : '-')
            . ($help ? '<div class="tabhlp">' . $help . '</div>' : '') . '</td></tr>';
        continue;
    }

    switch( $input ) {
        case "field":   FrmInputText($k, $label, $value, 254, 50, false, $help); break;
        case "field50": FrmInputText($k, $label, $value, 50, 50, true, $help); break;   // for name
        case "vid":     FrmInputText($k, $label . " - <a href=\"$view_url\" title=\"" . _m('show this view') . "\">$view_id</a>", $value, 15, 15, false, $help, '', false, '', '[a-z][a-z_0-9]+'); break;
        case "area":    FrmTextarea($k, $label, $value, 4, 50, false, $help, '', 1, code: true); break;
        case "areabig": FrmTextarea($k, $label, $value, 15, 80, false, $help, '', 1, code: true); break;
        case "seltype": FrmInputSelect($k, $label, $view_type_info['modification'], $value, false, $help); break;
        case "selfld":  FrmInputSelect($k, $label, $lookup_fields, $value, false, $help); break;
        case "selgrp":  FrmInputSelect($k, $label, $lookup_groups, $value, false, $help); break;
        case "op":      FrmInputSelect($k, $label, $lookup_op, $value, false, $help); break;
        case "chbox":   FrmInputChBox( $k, $label, $value, false, '', 1, false, $help); break;
        case "bitflag": FrmInputChBox( $k, $label, $value, false, '', 1, false, $help); break;
                        // BitFlagFrm( $k, $label, $value); break;
        case "cond":
            if (!$conds_control) {
                ConditionFrm($k, $label, $value);
            }
            break;
        case "condlist":
            $cond_columns = [];
            for ($n = 1; $n <= AA_View::COND_COLUMNS; $n++) {
                $cond_columns[$n] = [(string) $vw_data["cond{$n}field"], (string) $vw_data["cond{$n}op"], (string) $vw_data["cond{$n}cond"]];
            }
            echo '<tr><td><b>' . safe($label) . '</b></td><td>'
                . ConditionsInput::html($k, StoredConditions::fromColumns($cond_columns, (string) $vw_data[$k]), $cond_fields, $lookup_op)
                . '<div class="tabhlp">' . $help . '</div></td></tr>';
            break;
        case "order":   OrderFrm(      $k, $label, $value, $lookup_fields, $view_type_info['order'] === 'easy'); break;
        case "orderal": OrderAliasFrm( $k, $label, $value); break;
        // an alias only for items: the other listings (constants, links, categories...) have no items to expand it for
        case "group":   OrderFrm(      $k, $label, $value, $lookup_fields + (($view_type === 'list') ? GroupAliasOptions($slice) : []), $view_type_info['order'] === 'easy', true); break;
        case "select":  FrmInputSelect($k, $label, $VIEW_FIELDS[$k]['value'], $vw_data[$k], false, $help); break;
        case "rioscrl": FrmInputRadio($k, $label, [0 => _m("No"), 1 => _m("Accept {xpage}"), 2 => _m("Use infinite scrolling")], $value, false, $help); break;  // Scroller
        case "none":    break;
    }
}

$slice = AA_Slice::getModule(AA::$module_id);
$helpbox = '';

switch( $view_type_info['aliases'] ) {
    case 'disc2mail':   $helpbox .= getAliasHelp(new AA_Aliases(new AA_Aliasgenerator_Discussion2mail()));
    case 'discus':      $helpbox .= getAliasHelp(new AA_Aliases(new AA_Aliasgenerator_Discussion()));
                        break;
    case 'field':       $helpbox .= getAliasHelp(new AA_Aliases((new AA_Aliasgenerator_Slice(AA::$module_id))->addAliases($view_type_info['aliases_additional'])), $slice->getFields());
                        break;
    case 'justids':     $helpbox .= getAliasHelp(new AA_Aliases(new AA_Aliasgenerator_Slicejustids(AA::$module_id)));
                        break;
    case 'links':       $helpbox .= getAliasHelp(new AA_Aliases(new AA_Aliasgenerator_Link()));
                        break;
    case 'categories':  $helpbox .= getAliasHelp(new AA_Aliases(new AA_Aliasgenerator_Category()));
                        break;
    case 'const':       $helpbox .= getAliasHelp(new AA_Aliases(new AA_Aliasgenerator_Constant()));
                        break;
    case 'none':        break;
}
FrmTabEnd($form_buttons);

if ($helpbox) {
    $apage->addHelpbox(_m("Use these aliases for database fields"), $helpbox);
}

$view_id2show = $view_id ?: '&lt;vid&gt;';

$view_recipe1 = '';
$view_recipe2 = '';
if ($view) {
    $set = $view->getSet();
    if ($view_conds   = $set->getCondsAsString()) {
        $view_sort    = $set->getSortAsString();
        $view_recipe1 = '&lcub;view:' . $view_id . ':-&lcub;ids:'. $view->getSliceId() . ':'. safe(str_replace(':', '#:', $view_conds)) . ($view_sort ? ':'.safe(str_replace(':', '#:', $view_sort)): '') . '&rcub;&rcub;';
        // in a query string "&" would end the parameter and "+" would be a space
        $view_conds2  = strtr((new AA_Set(null, $view->getConds()))->getCondsAsString(), ['%' => '%25', '&' => '%26', '#' => '%23', '+' => '%2B']);
        $view_recipe2 = '&lcub;view.php?vid=' . $view_id . '&cmd[' . $view_id . ']=' . safe($view_conds2) . ($view_sort ? '&set[' . $view_id . ']=sort-'.safe($view_sort): '').'&rcub;';
    }
}

$apage->addHelpbox(_m('To include view in your sitemodule webpage use'), '<pre>
       &lcub;view:'.$view_id2show.'&rcub;
       &lcub;view.php?vid='.$view_id2show.'&rcub;
       '.$view_recipe1.'
       '.$view_recipe2.'
     </pre>
     <a href="https://documentation.actionapps.org/en/Syntax#.7Bview.7D_-_Including_Views">'._m('See documentation').'</a>');
//$apage->printHelpbox();

if ($tab = AA_Log::getLogTable('VIEW', $view_id, 0, 0, IsSuperadmin())) {
    $apage->addHelpbox(_m('Last from log'), $tab);
}

$apage->printFoot();
