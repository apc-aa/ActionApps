<?php

/**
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

use AA\Import\Definition;
use AA\Import\DetailPage;
use AA\Import\Run;
use AA\Import\UploadPage;
use AA\Manager;

require_once __DIR__ . "/../include/init_page.php";

$slice = (string) AA::$module_id;
$uid   = (string) AuthGetUid();

$page = UploadPage::forRequest($slice, $uid, $_GET);
switch ($page?->route() ?? 'refuse') {
    case 'refuse':
        AA_Adminpageutil::MsgPageMenu(StateUrl(self_base()) . "index.php", _m("You do not have permissions to manage the imports of this slice"), "admin");
    case 'csv':
        go_url(get_admin_url('se_csv_import.php', ['change_id' => $slice]));
}

// an upload is answered by a redirect to its run, so a reload never sends the file again
$outcome = $page->handle($_POST, $_FILES, $_SERVER);
if ($outcome !== null) {
    go_url($page->afterPost($outcome), '', false, 303);
}

// an editor of the items gets the upload only - never the list of the imports or its actions
$manages = $page->manages();
// a stored import is renamed in its detail: an old link to its form here leads there
$stored = ($manages && (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') && is_string($_GET['id'] ?? null)) ? Definition::fresh(strtolower($_GET['id'])) : null;
if (($stored !== null) && (strtolower((string) $stored->getOwnerId()) === strtolower($slice))) {
    go_url(DetailPage::urlOf($stored, ['tab' => DetailPage::TABS[0]]));
}
$listing = '';
if ($manages) {
    $manager = new Manager('dataimport' . AA::$module_id, Definition::getManagerConf());
    $manager->performActions();
    // a new import is set up in its detail, its source first
    $added = Definition::lastAdded();
    if ($added !== null) {
        go_url(DetailPage::urlFor($slice, $added), '', false, 303);
    }
    // the heading says what the rows are: saved imports to use again, not a record of what ran;
    // the form of one import (Edit, Add) is no list
    $listing = $manager->showsForm() ? $manager->getDisplayPage() : DetailPage::section('list', _m('Saved imports'), $manager->getDisplayPage(), false);
}

$apage = $manages ? new AA_Adminpageutil('sliceadmin', 'dataimports') : new AA_Adminpageutil('itemmanager', 'CSVimport');
if ($manages) {
    $apage->setSubtitle(_m("An import brings items from another source into this slice. A saved import remembers where the data come from and which fields they fill, so you start it again without setting it up. Each start is one run; the detail of an import shows all its runs and how they went."));
}
$apage->addRequire(get_aa_url('css/dataimport.css', ['v' => AA_JS_VERSION], false));

// before resultHtml(): a step of the run closes the session
$section = $page->outcomeOnceHtml();
$run_id  = $_GET['run'] ?? null;
if ($run_id === null) {
    $section .= $page->formHtml();
} else {
    $result = $page->resultHtml(is_string($run_id) ? $run_id : '', Run::clock());
    if ($result === null) {
        // a run of another slice or import gets the same answer as one that does not exist
        AA_Adminpageutil::MsgPageMenu(get_admin_url('se_dataimports.php', ['change_id' => $slice]), _m('No such run of this import.'), 'admin');
    }
    $section .= $result;
    if (($refresh = $page->refreshAfter()) !== null) {
        $apage->addRequire('<meta http-equiv="refresh" content="' . (int) $refresh . '">', 'AA_Req_Headcode');
    }
}

$apage->setTitle($manages ? _m('Imports') : $page->title());
// each section has its own form
$apage->setForm();
$apage->printAllPage($section . $listing, [], '');
