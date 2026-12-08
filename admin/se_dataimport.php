<?php

/**
 * The detail of one import of the slice in three tabs: how it runs and ran, its source, its mapping
 * (AA\Import\DetailPage).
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
 * @version   $Id$
 * @author    Honza Malik <honza.malik@ecn.cz>
 * @license   http://opensource.org/licenses/gpl-license.php GNU Public License
 * @copyright Copyright (C) 1999, 2000 Association for Progressive Communications
 * @link      https://www.apc.org/ APC
 *
*/

use AA\Import\Definition;
use AA\Import\DetailLive;
use AA\Import\DetailPage;
use AA\Import\Run;
use AA\Import\Service;

// The script of the page asks every 5 s while a run goes on, maybe all night (AA\Import\DetailLive):
// JSON or the live sections, never the login form. It stores nothing - neither the session nor a
// request log row; only a session left in the middle of a login (uid 'form') logs one LOGIN row, as
// every AA page does then.
if ((isset($_GET['progress']) || isset($_GET['sections'])) && (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET')) {
    // stray output of the bootstrap would turn the answer into HTML: the answer is built inside the buffer
    ob_start();
    require_once __DIR__ . "/../include/config.php";
    require_once __DIR__ . "/../include/mgettext.php";
    require_once __DIR__ . "/../include/locauth.php";
    require_once __DIR__ . "/../include/util.php";
    require_once __DIR__ . "/../include/event.class.php";
    require_once __DIR__ . "/../include/slice.class.php";
    $answer = DetailLive::answer($_GET);
    ob_end_clean();
    DetailLive::emit($answer);
    exit;
}

require_once __DIR__ . "/../include/init_page.php";

// imports fill slices only - a site or alerts admin holds the feeding right too; an editor of all
// items opens an import of an uploaded file (DetailPage::mayOpen())
if (!Definition::mayImportInto(AuthGetUid(), (string) AA::$module_id) && !Definition::mayUpload(AuthGetUid(), (string) AA::$module_id)) {
    AA_Adminpageutil::MsgPageMenu(StateUrl(self_base()) . "index.php", _m("You do not have permissions to manage the imports of this slice"), "admin");
    exit;
}

// an import of another slice gets the same answer as one that does not exist
$page = DetailPage::forRequest((string) AA::$module_id, $_GET['id'] ?? null, AuthGetUid());
if ($page === null) {
    AA_Adminpageutil::MsgPageMenu(StateUrl(self_base()) . "se_dataimports.php", _m("There is no such import in this slice."), "admin");
    exit;
}

// an action is answered by a redirect to this page, so a reload never repeats it
$outcome = $page->handle($_POST, $_FILES, $_SERVER, $_GET);
if ($outcome !== null) {
    $after = $page->afterPost($outcome);
    // a check of the source, or a dry run of the uploaded file, is answered at once: its steps run
    // here, the page after the redirect shows the result; an import of the file goes to its result page
    $page->stepStarted();
    // a dry run or an import of a source the import reads itself waits for the queue: it is asked to
    // run now. A run of an uploaded file is not hurried - the queue would take it in its own rights.
    Service::hurryQueue();
    go_url($after, '', false, 303);
}

$apage = new AA_Adminpageutil(...$page->frame());
// a dry run or a check of the uploaded file goes on from this page, in the rights of who looks
$page->lookOpen();
if (($refresh = $page->refreshOn($page->tabOf($_GET['tab'] ?? null))) !== null) {
    // the script reloads it, but not over a field being filled in
    $apage->addRequire('<meta name="aa-import-reload" content="' . (int) $refresh . '"><noscript><meta http-equiv="refresh" content="' . (int) $refresh . '"></noscript>', 'AA_Req_Headcode');
}
$apage->setTitle(_m('Import: %1', [safe((string) $page->definition()->getName())]));
// each action has its own form
$apage->setForm();
$apage->addRequire(get_aa_url('css/dataimport.css', ['v' => AA_JS_VERSION], false));
// asks before End and before a change of the settings, follows a running run
$apage->addRequire(get_aa_url('javascript/dataimport.min.js', ['v' => AA_JS_VERSION], false));
// the mapping form: inputs of the chosen kind, a column put into an expression
$apage->addRequire(get_aa_url('javascript/dataimport-mapping.js', ['v' => AA_JS_VERSION], false) . ' module');
// before the head: the widgets of the settings form add the scripts they need
$body = $page->pageHtml(Run::clock(), $_GET);
$apage->printHead();

echo $page->outcomeOnceHtml();
echo $body;

$apage->printFoot();
