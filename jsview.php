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

// jsview.php is exactly the same as view.php, but the calling of this script
// is not through SSI (server side includes), but through javascript:
//
// Exapmle of calling view.php:
//    <!--#include virtual="/apps/aa/view.php?&vid=2&cmd[2]=c-1-Database" -->
//
// Exapmle of calling jsview.php:
//    <script src="https://www.apc.org/apps/aa/jsview.php?&vid=2&cmd[2]=c-1-Database"></script>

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
//      - fields and operators specifed
//      - unlimited number of conditions
//      - all default conditions from view definition are
//        completely redefined by the specified ones
//optionally set[]    // setings to modify view behavior (can be combined with cmd)
// set[23]=listlen-20
// set[23]=mlx-EN-FR-DE
//   - sets maximal number of viewed items in view 23 to 20
//   - there can be more settings (future) - comma separated
//optionally als[]    // user alias - see slice.php for more details
//
// please look into /view.php for more details


// ----- input variables normalization - start --------------------------------

// This code handles with "magic quotes" and "register globals" PHP (<5.4) setting
// It make us sure, taht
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
pageOpenForDebug();   // ?debug of a logged-in superadmin

// we tried to remove all global $db, so let's try to comment out following global object
// honza 2017-04-19
//AA::$debug&2 && AA::$dbg->group("/jsview.php", "Start");

if (ctype_digit((string) $time_limit)) {
    MoreTimeLimit((int) $time_limit); // set_time_limit
}

AA::$debug & 2 && AA::$dbg->group("/jsview.php", "Start");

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
}

AA::$headers['type']  = 'application/javascript';

//create keystring from values, which exactly identifies resulting content
$cache_key = get_hash($view_param, PageCache::globalKeyArray());

$nocache = (int) ($nocache ?? 0);   // a non-numeric string or an array from the request makes `&` throw a TypeError
if (AA_Stringexpand_Alerts::actsOn($_GET)) {
    $nocache |= 1;   // the key leaves these parameters out - the cached output would skip the action
}
if ($cacheentry = AA::Pagecache()->getPage($cache_key, $nocache & 1)) {  // nocache=1 or nocache=3, ... - first bit set
    $cacheentry->processPage(true, ...$_hits);
} else {
    $showview     = new AA_Showview($view_param);
    $page_content = $showview->getViewOutput();
    $cache_sids   = AA_Module::getUsedModules();

    // special for jsview - print it as javascript!!!
    // backslash quotes, remove newlines, escape </script, which will make the code broken
    $page_content = 'document.write(\'' . escape4js($page_content) . '\');';

    $cacheentry = new Cacheentry($page_content, AA::getHeaders());
    $cacheentry->processPage(false, ...$_hits);

    if (!$nocache) {
        $str2find = new CacheStr2find($cache_sids);
        AA::Pagecache()->storePage($cache_key, $cacheentry, $str2find);
    }
}

AA::$debug & 2 && AA::$dbg->groupend("/jsview.php", "Completed view");

if (AA::$debug) {
    echo AA::$dbg->duration_stat();
}

exit;
