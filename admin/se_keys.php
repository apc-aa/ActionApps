<?php

/**
 * Keys of outside services the module the page stands on pays with - a slice for itself, a Site
 * module for its website (AA\Credential\KeyPage). Which services: AA_Module::credentialServices().
 *
 * PHP version 8.2+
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
 * @author    Honza Malik <honza.malik@ecn.cz>
 * @license   http://opensource.org/licenses/gpl-license.php GNU Public License
 * @copyright Copyright (C) 1999-2026 Association for Progressive Communications
 * @link      https://www.apc.org/ APC
 */

use AA\Central\ResponderPolicy;
use AA\Credential\KeyPage;
use AA\Credential\Level;
use AA\Credential\Scope;
use AA\Credential\Store;
use AA\Util\FormToken;
use AA\Util\InputVars;
use AA\Util\Langs;

require_once __DIR__ . "/../include/init_page.php";
require_once __DIR__ . "/../include/formutil.php";

// the texts of the page are in the news section; a Site module binds its own, which goes on top again,
// so its menu reads as on its other pages
$own_texts = basename((string) $mgettext_domain);
mgettext_bind(Langs::currentLang(), 'news');
bind_mgettext_domain($own_texts, false, Langs::currentLang());

$post  = [];
$token = '';
try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $post  = ['key' => InputVars::arrayPOST('key'), 'forget' => InputVars::arrayPOST('forget'), 'expires' => InputVars::arrayPOST('expires')];
        $token = InputVars::stringPOST('token');
    }
} catch (Exception $e) {
    AA_Adminpageutil::pageParameterError($e);
}

$module_id = (string) AA::$module_id;
$class     = AA_Module::getModuleInfo('class', $module_id);
$services  = is_a($class, AA_Module::class, true) ? $class::credentialServices() : [];
$is_site   = (AA_Module::getModuleType($module_id) === 'W');
$uid       = (string) AuthGetUid();
$scope     = Scope::ofModule($module_id);

if (!$services || !Store::mayManage($scope, Level::Module, $uid)) {
    AA_Adminpageutil::MsgPageMenu(StateUrl(self_base()) . "index.php", _m("You do not have permissions to change the keys of services here"), "admin");
}

$page = new KeyPage($scope, $services, $uid);
[$done, $refused] = [[], []];
if ($post) {
    // a key decides whose account pays and where its token goes - no write from a link or a page of another site
    if (ResponderPolicy::isForeignBrowserRequest($_SERVER) || !FormToken::checkPost(KeyPage::TOKEN, $token, $_SERVER)) {
        $refused[] = _m('The form has expired; reload the page and try again.');
    } else {
        [$done, $refused] = $page->handle($post);
    }
}
$msg = implode('', array_map(static fn(string $t): string => MsgOk(safe($t)), $done)) . implode('', array_map(static fn(string $t): string => MsgErr(safe($t)), $refused));

$apage = new AA_Adminpageutil($is_site ? 'modadmin' : 'sliceadmin', 'keys');
$apage->setTitle(_m("Keys of services"));
$apage->printHead([], $msg);

$buttons = ['update' => ['value' => _m('Save')]];
FrmTabCaption(_m("Keys of services"), $buttons);
FrmStaticText('', $is_site ? _m('The modules of the website use these keys unless they have their own.') : _m('Without a key here the key of the website is used, else the key of the server.'));
foreach ($page->rows() as $row) {
    $service = $row['service'];
    FrmTabSeparator(safe($service->title));
    FrmStaticText(_m('Used for'), $service->used_for);
    FrmStaticText(_m('State'), $row['text']);
    foreach ($service->keys as $context => $label) {
        // never a value: an empty input keeps the stored key; the browser must not offer the AA login
        FrmStaticText(safe($label), '<input' . htmlattr(['type' => 'password', 'name' => KeyPage::inputName($service, $context), 'autocomplete' => 'new-password', 'class' => 'aa-w-full']) . '>', safe($service->help), '', false);
    }
    FrmStaticText(_m('Expiry'), '<input' . htmlattr(['type' => 'date', 'name' => "expires[$service->vendor]"]) . '>', _m('Only with a new key, if the service says until when it works'), '', false);
    if ($row['here']) {
        FrmStaticText(_m('Remove'), '<label><input' . htmlattr(['type' => 'checkbox', 'name' => "forget[$service->vendor]", 'value' => '1']) . '> ' . _m('Remove the key set here') . '</label>', '', '', false);
    }
}
if (count($scope->site_ids) > 1) {
    FrmTabSeparator('');
    FrmStaticText('', _m('The module belongs to more websites. The key of the first of them that has one is used, in this order: %1', [implode(', ', array_map(AA_Module::getModuleName(...), $scope->site_ids))]));
}
echo FormToken::field(KeyPage::TOKEN);
FrmTabEnd($buttons);

$apage->printFoot();
