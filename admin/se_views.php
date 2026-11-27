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

// expected $view_id for editing specified view

use AA\IO\DB\DB_AA;
use AA\Manager;
use AA\Manageraction\Manageractions;
use AA\Security\ViewDirect;
use AA\Util\FormToken;
use AA\Util\InputVars;

require_once __DIR__ . "/../include/init_page.php";
require_once __DIR__ . "/../include/formutil.php";
require_once __DIR__ . "/../include/varset.php";
require_once __DIR__ . "/../include/item.php";     // GetAliasesFromField funct def

require_once __DIR__ . "/../include/actions.php";

try {
    $del = InputVars::boolGET('del');
    $vid = InputVars::intGet('vid');
    $cancel = InputVars::boolPOST('cancel');
    $nodirect = InputVars::stringPOST('view_nodirect');   // '1' or '0' from the form of the slice setting
    $token    = InputVars::stringPOST('token');

    $Msg = InputVars::messageGETPOST();
} catch (Exception $e) { AA_Adminpageutil::pageParameterError($e); }

if ($cancel) {
    go_url( StateUrl(self_base() . "index.php"));
}

if (!IfSlPerm(PS_FULLTEXT)) {
    AA_Adminpageutil::MsgPageMenu(StateUrl(self_base()) . "index.php", _m("You do not have permission to change views"), "admin");
    exit;
}

$err = [];          // error array (Init - just for initializing variable
$varset      = new Cvarset();

// @todo - use standard Delete action
if ( $del ) {
    // only a view of this slice - doDelete() would match the key alone
    $deleted = DB_AA::delete('view', [['id', $vid, 'i'], ['slice_id', AA::$module_id, 'l']]);
    if ($deleted === false) {
        $err["DB"] = MsgErr("Can't delete view");
        exit;
    }
    if ($deleted) {
        AA::Pagecache()->invalidateFor(AA::$module_id);  // invalidate old cached values
        $Msg = MsgOk(_m("View successfully deleted"));
    } else {    // a reload of the link, or a view of another slice
        $Msg = MsgErr(_m('The view was not found in this slice.'));
    }
}

const SE_VIEWS_NODIRECT_TOKEN = 'se_views_nodirect';
if (in_array($nodirect, ['0', '1'], true)) {
    if (FormToken::checkPost(SE_VIEWS_NODIRECT_TOKEN, $token, $_SERVER)) {
        AA_Slice::saveViewNodirect(AA::$module_id, $nodirect === '1');
        $Msg = MsgOk(($nodirect === '1') ? _m('The views of this slice now work only inside pages.') : _m('The views of this slice are shown by their own addresses again.'));
    } else {
        $Msg = MsgErr(_m('The form has expired; reload the page and try again.'));
    }
}

// returns javascript row for view selection
function GetViewJSArray( $sid, $id, $name, $i ): string {
    $id=safe($id);
    return "\n vs[$i]=\"x$sid\"; vv[$i]=\"$id\"; vn[$i]=\"".safe($name)."\";";
}

$headcode = <<<'EOT'
<script>
     function SelectViewSlice() {
       var i,j;
       var xsid=document.fvtype.view_slice.value;
         // clear selectbox
       for ( i=(document.fvtype.view_view.options.length-1); i>=0; i--){
         document.fvtype.view_view.options[i] = null
       }
         // fill selectbox from the right slice
       j=0;
       for ( i=0; i<vs.length ; i++) {
         if ( vs[i] == xsid ) {
           document.fvtype.view_view.options[j++] = new Option(vn[i], vv[i])
         }
       }
     }
</script>
EOT;

$apage = new AA_Adminpageutil('sliceadmin','views');
$apage->setTitle(_m("Admin - design View"));
$apage->setSubtitle(_m(""));
$apage->setForm();
//$apage->setForm(array('action'=>'se_view.php', 'name'=>'fvtype'));
//$apage->addRequire('codemirror@5');
$apage->addRequire('aa-jslib');   // just for MarkedActionSelect() in manager.min.js
$apage->addRequire(get_aa_url('javascript/manager.min.js', ['v'=>AA_JS_VERSION] ));
//$apage->addRequire(get_aa_url('/javascript/js_lib.min.js', ['v'=>AA_JS_VERSION], false ));
$apage->addRequire($headcode, 'AA_Req_Headcode');


$actions   = new Manageractions;
$actions->addAction(new  AA\Manageraction\View_Move2slice(   'Move2slice', AA::$module_id));
// the switches in the rows run these, and so can marked views
$actions->addAction(new AA\Manageraction\View_Flag('ViewDisable', AA::$module_id, VIEW_FLAG_DISABLE, true));
$actions->addAction(new AA\Manageraction\View_Flag('ViewEnable', AA::$module_id, VIEW_FLAG_DISABLE, false));
$actions->addAction(new AA\Manageraction\View_Flag('ViewNodirect', AA::$module_id, VIEW_FLAG_NODIRECT, true));
$actions->addAction(new AA\Manageraction\View_Flag('ViewDirect', AA::$module_id, VIEW_FLAG_NODIRECT, false));

//$switches  = new AA\Manageractions;  // we do not need switches here

$VIEW_TYPES = getViewTypes();

$view_types_ifeq = array_reduce( array_keys($VIEW_TYPES), static fn($str, $key) => "$str:$key:".str_replace(':','#:', $VIEW_TYPES[$key]['name']));

// the states of a view worth seeing in the list, after its name; disabled and only inside pages have their switches
$view_state  = static fn(string $text): string => ' <small>(' . str_replace(':', '#:', safe($text)) . ')</small>';
$view_states = '{ifset:{_#SHOW_IF_}:' . $view_state(_m('conditional')) . '}'
    . '{ifbit:{_#FLAG____}:' . VIEW_FLAG_NOCACHE . ':' . $view_state(_m('not cached')) . '}'
    . '{ifbit:{_#FLAG____}:' . VIEW_FLAG_WATCH . ':' . $view_state(_m('not used since marked')) . '}';

// a checkbox which sets the flag at once - the View_Flag action of its new state, by POST (javascript/manager.js)
$view_switch = static fn(int $flag, string $on, string $off, string $label): string => '<td class="aa-view-switch"><input type="checkbox" ' . htmlattr([
        'data-aa-akce-on'  => $on,
        'data-aa-akce-off' => $off,
        'data-aa-chb'      => '_#ID______',
        'data-aa-url'      => get_url('', ['module_id=' . AA::$module_id], true),
        'data-aa-token'    => FormToken::get(Manager::FORM_TOKEN),
        'aria-label'       => $label,
        'title'            => $label,
    ]) . '{ifbit:{_#FLAG____}:' . $flag . ': checked}></td>';

$managed = AA::Metabase()->getManagerConf('view', $actions);
$managed->setModule(AA::$module_id);   // its forms and actions change only the views of this slice
$managed->setColumns([]); // reset columns - use format strings bellow
$managed->setAction('add',false);
$managed->setNoitem('');
$managed->settings['itemview']['format']['compact_top'] = '
                                          <table class="aa-table aa-w-no-full">
                                            <thead><tr>
                                              <th width="30" scope="col">&nbsp;</th>
                                              <th colspan="2" scope="col">vid=</th>
                                              <th scope="col">'._m('Name').'</th>
                                              <th scope="col">'._m('Type').'</th>
                                              <th scope="col">'._m('Disabled').'</th>
                                              <th scope="col">'._m('Only inside pages').'</th>
                                              <th scope="col">'._m('Actions').'</th>
                                            </tr>
                                            </thead>
                                            <tbody>';
$managed->settings['itemview']['format']['odd_row_format'] = '
                                      <tr{ifbit:{_#FLAG____}:' . VIEW_FLAG_DISABLE . ': class="aa-view-off"}><td width="30"><input name="chb[x_#ID______]" value="" type="checkbox"></td>
                                        <td><a href="se_view.php?module_id=_#SLICE_ID&view_id=_#ID______">_#ID______</a></td>
                                        <td>{ifset:{_#FIELD3__}:<a href="se_view.php?module_id=_#SLICE_ID&view_id=_#ID______">_#1</a>}</td>
                                        <td>_#NAME____' . $view_states . '</td>
                                        <td>{ifeq:{_#TYPE____}' . $view_types_ifeq.'}</td>
                                        ' . $view_switch(VIEW_FLAG_DISABLE, 'ViewDisable', 'ViewEnable', _m('Disabled view')) . '
                                        ' . $view_switch(VIEW_FLAG_NODIRECT, 'ViewNodirect', 'ViewDirect', _m('Only inside pages')) . '
                                        <td>
                                          <a href="se_view.php?module_id=_#SLICE_ID&view_id=_#ID______" class="aa-button-edit">' . _m('Edit') .'</a>
                                          <a href="'.AA_INSTAL_URL.'view.php?vid=_#ID______" class="aa-button-show" title="'. _m("show this view") .'">'. _m('Show') .'</a>
                                          <a href="se_view.php?module_id=_#SLICE_ID&view_view=_#ID______&new_templ=1&view_type=_#TYPE____" class="aa-button-new" title="'._m('Create new view from this one').'">' . _m('New') .'</a>
                                          <a href="javascript:;" class="aa-button-delete" onclick="if (confirm(\''._m("Are you sure you want to delete selected view?").'\')) {window.location=\'./se_views.php?module_id=_#SLICE_ID&vid=_#ID______&del=1\';}">'. _m("Delete") . '</a>
                                        </td>
                                    </tr>';                      // <td>_#OBJECT__</td><td>_#EXECUTE_</td>
$managed->settings['itemview']['format']['compact_bottom'] = '</tbody></table>';

//$managed->settings['show'] = MGR_ALL & ~MGR_SB_BOOKMARKS & ~MGR_SB_SEARCHROWS & ~MGR_SB_ORDERROWS;    // MGR_ACTIONS | MGR_SB_SEARCHROWS | MGR_SB_ORDERROWS | MGR_SB_BOOKMARKS | MGR_SB_ALLTEXT | MGR_SB_ALLNUM
//$managed->settings['show'] = MGR_ALL & ~(MGR_SB_BOOKMARKS | MGR_SB_ALLTEXT | MGR_SB_ALLNUM);    // MGR_ACTIONS | MGR_SB_SEARCHROWS | MGR_SB_ORDERROWS | MGR_SB_BOOKMARKS | MGR_SB_ALLTEXT | MGR_SB_ALLNUM
$managed->settings['show'] = MGR_ALL & ~(MGR_SB_BOOKMARKS | MGR_SB_ALLNUM);    // MGR_ACTIONS | MGR_SB_SEARCHROWS | MGR_SB_ORDERROWS | MGR_SB_BOOKMARKS | MGR_SB_ALLTEXT | MGR_SB_ALLNUM
$managed->settings['searchbar']['default_sort'] =  [0 => ['id' => 'd']];
$managed->settings['actions'] =  $actions;
$managed->setAction('add',false);  // views are add by special form below

$manager = new Manager('views', $managed);
// "all rows" of the actions are the views of this slice, as listed
$manager->setRestrictionConds([
    new AA_Condition('slice_id', '==', pack_id(AA::$module_id)),
]);

// before any output: it answers the settings of an action alone
$manager->performActions();
$apage->printHead($err, $Msg);

$aa_set  = $manager->getSet();

$zids    = AA::Metabase()->queryZids(['table'=>'view'], $aa_set);

//$manager->displayPage($zids, 'aaadmin', 'views');
echo $manager->getManagerCode($zids);

// whether view.php shows the views of this slice: the setting of the slice, and the sites that decide it for their slices
$slice_nodirect = ViewDirect::sliceForbids(AA::$module_id);
$site_names     = array_map(static fn(string $site): string => safe((string) AA_Module::getModuleName($site)), ViewDirect::sitesForbidding(AA::$module_id));
echo '<form method="post" action="' . safe(StateUrl(self_base() . 'se_views.php')) . '">' . FormToken::field(SE_VIEWS_NODIRECT_TOKEN)
    . '<table class="aa-table aa-table-simple aa-w-no-full"><thead><tr><th>' . _m('Views only inside pages') . '</th></tr></thead><tbody><tr><td>'
    . ($slice_nodirect
        ? _m('The views of this slice work only inside pages and other templates ({view:...}, {view.php?...}). Their own addresses (view.php?vid=..., jsview.php?vid=...) show nothing.')
        : _m('Every view of this slice is also shown by its own address (view.php?vid=..., jsview.php?vid=...), unless the view is set otherwise.'))
    . ($site_names ? '<br><b>' . _m('The site %1 uses this slice and lets views work only inside pages, so the addresses show nothing whatever is set here.', [implode(', ', $site_names)]) . '</b>' : '')
    . '<div class="tabhlp">' . _m('Before you switch it on, check that no page loads a view of this slice by its address (AJAX, lazy loading, an include in an .shtml page) and that no RSS or other feed is one of the views. A refused call is listed in State Check.') . '</div>'
    . '<button type="submit" name="view_nodirect" value="' . ($slice_nodirect ? '0' : '1') . '" class="aa-button-edit">' . ($slice_nodirect ? _m('Show views by their addresses again') : _m('Let views work only inside pages')) . '</button>'
    . '</td></tr></tbody></table></form>';


// -- get all views --

$views = DB_AA::select([], 'SELECT LOWER(HEX(`slice_id`)) as uslice_id, id, name, type, field3 FROM view', [], ['id-']);
$i   = 0;
foreach ( $views as $vw ) {
    if ($g_modules[$vw['uslice_id']]) {     // if user has any permission for the view's slice
        $view_array .= GetViewJSArray( $vw['uslice_id'], $vw['id'], ($vw['field3'] ? $vw['field3'].' - ' : '').$vw['id'].' - '.$vw['name'], $i++ );
        $sliceWview[$vw['uslice_id']] = 1;  // mark the slices, where is a view
    }
}

echo '<form action="se_view.php" name="fvtype">';
echo StateHidden();

echo '<table class="aa-table aa-table-simple aa-w-no-full">
        <thead><tr><th colspan="3">'._m("Create new view").'</th></tr></thead>
        <tbody
      <tr>
        <td>'._m("by&nbsp;type:").'</td>
        <td><select name="view_type">';

foreach ( $VIEW_TYPES as $k => $v) {
    echo "<option value=\"$k\"> ". safe($v["name"]) ." </option>";
}
echo "</select></td>
        <td><input type=\"submit\" name=\"new\" class=\"aa-button-new\" value=\"". _m("New") ."\"></td>
     </tr>";

// row for new view created from template
echo "<tr>
        <td>"._m("by&nbsp;template:")."</td>
        <td>
         <select name=\"view_slice\" OnChange=\"SelectViewSlice()\">";
// slice selection
foreach ( $g_modules as $k => $v) {
    if ( $v['type'] !== 'S' || !$sliceWview[$k] ) {
        continue;                      // we can feed just between slices ('S')
    }
    $selected = ( (string)AA::$module_id === (string)$k ) ? "selected" : "";
    echo "<option value=\"x$k\" $selected>". safe($v['name']) ."</option>\n";
}
echo "   </select>&nbsp;<select name=\"view_view\">
          <option> &nbsp; &nbsp; &nbsp; &nbsp; &nbsp; &nbsp; &nbsp; &nbsp; &nbsp; </option>
         </select>
         </td>
        <td><input type=\"submit\" name=\"new_templ\" class=\"aa-button-new\" value=\"". _m("New") ."\" title=\"". _m('Create new view from this one')."\"></td>
     </tr>";

echo "</tbody></table></form>";

echo getFrmJavascriptCached("
  var vs, vv, vn;
  vs=new Array();
  vn=new Array();
  vv=new Array();
  $view_array
  SelectViewSlice();", 'view_list');


$apage->printFoot();
