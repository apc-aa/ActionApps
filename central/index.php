<?php  //slice_id expected
/**
 *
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

// @todo only_action option which prints on the output the result of the action
// Then it could be used as AJAX call for this action!

use AA\Central\Actionapps;
use AA\Central\ResponderPolicy;
use AA\IO\DB\DB_AA;
use AA\Manager;
use AA\Manageraction\Central_DeleteTrash;
use AA\Manageraction\Central_GetToken;
use AA\Manageraction\Central_Linkcheck;
use AA\Manageraction\Central_MoveItem;
use AA\Manageraction\Central_OptimizeRun;
use AA\Manageraction\Central_Tab;
use AA\Manageraction\Manageractions;
use AA\Optimize\CentralTokenColumn;
use AA\Optimize\Finding;
use AA\Optimize\StateCheckModel;

use AA\Util\FormToken;
use AA\Util\InputVars;

require_once __DIR__ . "/../include/init_page.php";
require_once __DIR__ . "/../include/varset.php";
require_once __DIR__ . "/../include/formutil.php";
require_once __DIR__ . "/../include/item.php";
require_once __DIR__."/../central/include/actionapps.class.php";

const CENTRAL_AUTH_TOKEN = 'central-authenticate';

try {
    
    $Msg = InputVars::messageGETPOST();
} catch (Exception $e) { AA_Adminpageutil::pageParameterError($e); }
$err = '';


/**
 * @return int[]
 */
function CountItemsInBins(): array
{
    return DB_AA::select(['folder'=>'cnt'], "SELECT CONCAT('folder', status_code) as folder, count(*) as cnt  FROM central_conf GROUP BY status_code");
}

if ( !IsSuperadmin() ) {
    MsgPage(_m("You do not have permission to manage ActionApps installations"));
}

// Handle JWT authentication request for a remote AA
$auth_aa_id = InputVars::stringPOST('authenticate_aa');
if ($auth_aa_id && (ResponderPolicy::isForeignBrowserRequest($_SERVER) || !FormToken::check(CENTRAL_AUTH_TOKEN, InputVars::stringPOST('token')))) {
    // a forged form would store the attacker's token for the AA
    $err = _m('The authentication was not performed - start it from the ActionApps Central page');
} elseif ($auth_aa_id) {
    $auth_username = InputVars::stringPOST('auth_username');
    $auth_password = InputVars::stringPOST('auth_password');
    if ($auth_username && $auth_password) {
        $aa      = Actionapps::getActionapps($auth_aa_id);
        $failure = $aa->authenticate($auth_username, $auth_password);
        unset($auth_password, $_POST['auth_password']);   // used once, kept nowhere
        if ($failure === null) {
            $Msg = _m("Successfully authenticated to %1", [safe($aa->getName())]);
        } else {
            // the text comes from the remote AA
            $err = _m("Authentication failed for %1: %2", [safe($aa->getName()), safe($failure)]);
        }
    }
}

// we do not manage more "modules" here, so unique id is OK
$module_id = '43656e7472616c2d41412d61646d696e';

$actions   = new Manageractions;
$actions->addAction(new Central_MoveItem('Activate', 1));
$actions->addAction(new Central_MoveItem('Folder2',  2));
$actions->addAction(new Central_MoveItem('Folder3',  3));
$actions->addAction(new Central_GetToken('GetToken'));
$actions->addAction(new Central_OptimizeRun('Optimize'));
$actions->addAction(new Central_Linkcheck('AA\Util\Linkcheck'));
$actions->addAction(new Central_DeleteTrash('DeleteTrashAction',true));

$switches  = new Manageractions;

// no problem to write tabs as one action, but we use 3
$switches->addAction(new Central_Tab('Tab1', 'app'));
$switches->addAction(new Central_Tab('Tab2', 'hold'));
$switches->addAction(new Central_Tab('Tab3', 'trash'));
$switches->addAction(new Central_DeleteTrash('DeleteTrash',false));

$managed = AA::Metabase()->getManagerConf('central_conf', $actions, $switches);
// $manager_settings['itemview']['query_funct'] = 'Central_QueryZids' (now AA\Central\Actionapps::queryIds());
$managed->setTitle(_m('ActionApps Central'));
//         'get_content_funct'    => 'Central_GetAaContent' (now AA\Central\Actionapps::loadContent())

$managed->addColumn('admin_link', _m('Admin Link'), '<a href="_#AA_HTTP_/_#AA_BASE_/admin">Admin</a>');

// Auth column: status badge + collapsible Authenticate form. The list shows in AA_ADMIN_PWD (alias
// AA_ADMI2, escaped) Actionapps::credentialBadge() (listContent()), never the stored value.
$auth_format = ''
    . '<div class="aa-auth-cell">'
    .   '<div><span class="aa-auth aa-auth-{auth_state}">_#AA_ADMI2</span></div>'
    .   '<details>'
    .     '<summary>'._m('Authenticate').'</summary>'
    .     '<div>'
    .       '<label>'._m('Username').': <input type="text" class="aa-auth-user" size="15" autocomplete="username"></label> '
    .       '<label>'._m('Password').': <input type="password" class="aa-auth-pass" size="15" autocomplete="current-password"></label> '
    .       '<button type="button" onclick="aaCentralAuth(this, \'_#ID______\')">'._m('Get Token').'</button>'
    .     '</div>'
    .   '</details>'
    . '</div>';
$managed->addColumn('auth', _m('Auth'), $auth_format);

// the row id only - installapp.php takes the address from the row, never from the link
$managed->addColumn('install', _m('Apps'), '<a href="installapp.php?aa=_#ID______">' . QuoteColons(_m('Install an app from this AA...')) . '</a>');

$managed->setColumns2show(['ORG_NAME','AA_HTTP_DOMAIN','AA_BASE_DIR', 'admin_link', 'auth', 'install']);

// Edit form: keep ORG_NAME and the URL fields visible at top, hide the rest under "Optional".
$managed->setPriorityFields(['ORG_NAME', 'AA_HTTP_DOMAIN', 'AA_BASE_DIR']);
// status_code: 1 = active, 2 = hold, 3 = trash — render as a select, default 1 on Add.
$managed->setWidgetSetting('status_code', ['enum' => ['1' => '1', '2' => '2', '3' => '3'], 'default' => '1']);
$settings = $managed->getSettings();
$settings['itemview']['get_content_funct'] = [[Actionapps::class, 'listContent'], ['table' => 'central_conf']];
$managed->setSettings($settings);
$manager = new Manager('central', $managed);

$manager->performActions();

// need for menu
$r_state['bin_cnt'] = CountItemsInBins();

$apage = new AA_Adminpageutil('central',$manager->getBin());
$apage->setHeadTitle($managed->msg_title);
$apage->setForm();

// installapp.php takes only approved rows - no dead link in the hold and trash bins
if (!in_array($manager->getBin(), ['app', 'appb', 'appc'], true)) {
    $managed->setColumns2show(['ORG_NAME','AA_HTTP_DOMAIN','AA_BASE_DIR', 'admin_link', 'auth']);
}
$html = $manager->getDisplayPage();

// a too short column cuts every token Get Token stores - the Repair of State Check widens it
foreach ((new CentralTokenColumn())->findings() as $finding) {
    if ($finding->severity === Finding::ERROR) {
        $html = MsgErr(
            safe($finding->title) . '. ' . safe($finding->advice)
            . '<form method="post" action="' . safe(get_admin_url('aa_statecheck.php')) . '">' . FormToken::field(StateCheckModel::FORM_TOKEN)
            . '<button class="aa-button-run" type="submit" name="repair" value="' . (new ReflectionClass(CentralTokenColumn::class))->getShortName() . '">' . _m('Repair') . '</button></form>'
        ) . $html;
    }
}

// JS helper for the per-row Authenticate button: builds & POSTs a hidden form.
// Required because the manager already wraps rows in <form>, and HTML5 disallows nested forms.
$script = <<<'HTML'
<script>
function aaCentralAuth(btn, aaId) {
    var box  = btn.closest('details');
    var user = box.querySelector('.aa-auth-user').value;
    var pass = box.querySelector('.aa-auth-pass').value;
    var f = document.createElement('form');
    f.method = 'POST';
    f.style.display = 'none';
    function add(name, value) {
        var i = document.createElement('input');
        i.name = name; i.value = value;
        f.appendChild(i);
    }
    add('token',           '__TOKEN__');
    add('authenticate_aa', aaId);
    add('auth_username',   user);
    add('auth_password',   pass);
    document.body.appendChild(f);
    f.submit();
}
// Enter in the login fields asks for the token, in the settings of a bulk action runs it - the list
// form itself ignores Enter
document.addEventListener('keydown', function (e) {
    if (e.key !== 'Enter') {
        return;
    }
    if (e.target.matches('.aa-auth-cell input')) {
        e.preventDefault();
        e.target.closest('details').querySelector('button').click();
    } else if (e.target.matches('#markedactionparams input')) {
        e.preventDefault();
        MarkedActionGo();
    }
});
// Authenticate opens the login with the cursor in the name; toggle does not bubble - caught on the way down
document.addEventListener('toggle', function (e) {
    if (e.target.open && e.target.matches('.aa-auth-cell details')) {
        e.target.querySelector('.aa-auth-user').focus();
    }
}, true);
</script>
HTML;
$html .= str_replace('__TOKEN__', FormToken::get(CENTRAL_AUTH_TOKEN), $script);   // hex - safe in the JS string

// this allows to automatically load codemirror in the head (printHead is called after $form->getObjectEditHtml)
$apage->printAllPage($html, $err, $Msg);

