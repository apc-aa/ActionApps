<?php

//$Id$
/*
Copyright (C) 1999, 2000 Association for Progressive Communications
https://www.apc.org/

    This program is free software; you can redistribute it and/or modify
    it under the terms of the GNU General Public License as published by
    the Free Software Foundation; either version 2 of the License, or
    (at your option) any later version.

    This program is distributed in the hope that it will be useful,
    but WITHOUT ANY WARRANTY; without even the implied warranty of
    MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
    GNU General Public License for more details.

    You should have received a copy of the GNU General Public License
    along with this program (LICENSE); if not, write to the Free Software
    Foundation, Inc., 59 Temple Place, Suite 330, Boston, MA  02111-1307  USA
*/

//expected  vid      // id of view
//optionally cmd[]    // command to modify the view
// cmd[23]=v-25 means: show view id 25 in place of id 23
// cmd[23]=i-24-7464674747 means view
//   number 23 has to display item 74.. in format defined
//   in view 24
// cmd[23]=c-1-Environment means display view no 23 in place
//   of view no 23 (that's normal), but change value for
//   condition 1 to "Environment".
// cmd[23]=c-1-Environment-2-Jane means the same as above,
//   but there are redefined two conditions
// cmd[23]=d-headline........-LIKE-Profit-publish_date....-m:>-86400
//   generalized version of cmd[]-c
//      - fields and operators specified
//      - unlimited number of conditions
//      - all default conditions from view definition are
//        completely redefined by the specified ones
//optionally set[]   // settings to modify view behavior (can be combined with cmd)
// set[23]=listlen-20
// set[23]=mlx-EN-FR-DE
//   - sets maximal number of viewed items in view 23 to 20
//   - there can be more settings (future) - comma separated
//optionally als[]    // user alias - see slice.php for more details
// for more info see AA FAQ: https://actionapps.org/faq/#219

//ini_set('display_errors', 1);


// ----- input variables normalization - start --------------------------------

// This code handles with "magic quotes" and "register globals" PHP (<5.4) setting
// It make us sure, that
//  1) in $_POST,$_GET,$_COOKIE,$_REQUEST variables the values are not quoted
//  2) the variables are imported in global scope and is quoted
// We are trying to remove any dependecy on the point 2) and use only $_* superglobals
use AA\Cache\Cacheentry;
use AA\Cache\CacheStr2find;
use AA\Cache\PageCache;

function AddslashesDeep($value): array|string
{
    return is_array($value) ? array_map('AddslashesDeep', $value) : addslashes($value);
}

require_once __DIR__ . '/src/Util/InputVars.php';   // the autoloader comes later
foreach ($_REQUEST as $k => $v) {
    if (!\AA\Util\InputVars::isProtectedGlobal((string) $k)) {   // the session and permission globals
        $$k = AddslashesDeep(\AA\Util\InputVars::requestGlobal((string) $k, $v));
    }
}
// ----- input variables normalization - end ----------------------------------


require_once __DIR__ . "/./include/config.php";
require_once __DIR__ . "/include/util.php";
require_once __DIR__ . "/include/item.php";
require_once __DIR__ . "/include/view.php";
require_once __DIR__ . "/include/discussion.php";
require_once __DIR__ . "/include/searchlib.php";
require_once __DIR__ . "/include/locsess.php";    // DB_AA object definition

add_vars();

pageOpenVisitor(login: false, close: true);   // no session file and cookie for every banner, feed and robot
pageOpenForDebug();   // ?debug of a logged-in superadmin

if (ctype_digit((string) $time_limit)) {
    MoreTimeLimit((int) $time_limit); // set_time_limit
}

AA::$debug & 2 && AA::$dbg->group("/view.php", "Start");

// Need to be able to set content-type for RSS, cannot do it in the view
// because the cache won't reflect this
if ($contenttype) {
    $contenttype = strtolower(trim($contenttype));
    if ($len = strspn($contenttype, 'abcdefghijklmnopqrstuvwxyz/')) {
        AA::$headers['type'] = substr($contenttype, 0, $len);
    }
}

if ($filename) {
    header('Content-Description: File Transfer');
    if (!$contenttype) {
        header('Content-Type: application/octet-stream');
    }
    header('Content-Disposition: attachment; filename=' . basename($filename));
    header('Content-Transfer-Encoding: binary');
}

$view_param = AA_View::parseViewParameters();
// the x item is the item of this response - processPage() counts it, also when it comes from the cache;
// '_' because add_vars() of a nested {view.php?…} must not overwrite it (InputVars::isProtectedGlobal())
$_hits = $view_param['hits'];
unset($view_param['hits']);

// AA_Showview takes only the charsets of AA\Security\RequestCharset
if ($convertfrom) {
    $view_param['convertfrom'] = $convertfrom;
}
if ($convertto) {
    $view_param['convertto']   = $convertto;
} elseif (IsAjaxCall()) {
    $view_param['convertto']   = 'utf-8';
}

//create keystring from values, which exactly identifies resulting content
$cache_key = get_hash($view_param, PageCache::globalKeyArray(), $GLOBALS['apc_state']['xpage']);

$nocache = (int) ($nocache ?? 0);   // a non-numeric string or an array from the request makes `&` throw a TypeError
if (AA_Stringexpand_Alerts::actsOn($_GET)) {
    $nocache |= 1;   // the key leaves these parameters out - the cached page would skip the action
}
if ($nocache & 2) {  // nocache=2 or nocache=3, ... - second bit set
    AA_Stringexpand::switchCacheOff();
}

if ($cacheentry = AA::Pagecache()->getPage($cache_key, $nocache & 1)) {   // nocache=1 or nocache=3, ... - first bit set
    AA::$debug & 2 && AA::$dbg->log("view from cache");
    $cacheentry->processPage(true, ...$_hits);
} else {
    AA::$debug & 2 && AA::$dbg->log("view not found in cache");
    $showview     = new AA_Showview($view_param);
    $page_content = $showview->getViewOutput();
    $cache_sids   = AA_Module::getUsedModules();
    $cacheentry = new Cacheentry($page_content, AA::getHeaders());
    $cacheentry->processPage(false, ...$_hits);

    if (!$nocache and $cache_sids) {
        $str2find = new CacheStr2find($cache_sids);
        AA::Pagecache()->storePage($cache_key, $cacheentry, $str2find);
    }
}

AA::$debug & 2 && AA::$dbg->groupend("/view.php", "Completed view");

if (AA::$debug) {
    echo AA::$dbg->duration_stat();
}

exit;
