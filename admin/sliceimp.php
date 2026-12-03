<?php
/**  Imports the slice definition and data, exported from toolkit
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
 * @author    Jakub Adamek, Pavel Jisl
 * @license   http://opensource.org/licenses/gpl-license.php GNU Public License
 * @copyright Copyright (C) 1999, 2000 Association for Progressive Communications
 * @link      https://www.apc.org/ APC
 *
*/

/** This script is total mess (passing parameters in and out in globals...) - use rather another type of import - Central, ... HM 2022-12 */

use AA\Central\ResponderPolicy;
use AA\IO\DB\DB_AA;
use AA\Util\FormToken;
use AA\Util\InputVars;

$require_default_lang     = true;      // do not use module specific language file
                                   // (message for init_page.php)
require_once __DIR__ . "/../include/init_page.php";
require_once __DIR__ . "/../include/itemfunc.php";
require_once __DIR__ . "/../include/varset.php";
require_once __DIR__ . "/../include/feeding.php";
require_once __DIR__ . "/../include/notify.php";
require_once __DIR__ . "/../include/mgettext.php";
require_once __DIR__ . "/../include/formutil.php";

require_once __DIR__. "/sliceimp_xml.php";          // insert xml parser

const SLICEIMP_TOKEN = 'aa-sliceimp';

try {
    $slice_def           = InputVars::stringPOST('slice_def');
    $data_conflicts_list = InputVars::stringPOST('data_conflicts_list');
    $conflicts_list      = InputVars::stringPOST('conflicts_list');
    $view_conflicts_list = InputVars::stringPOST('view_conflicts_list');

    $submit           = InputVars::stringGETPOST('submit');
    $only_data        = InputVars::boolPOST('only_data');
    $only_slice       = InputVars::boolPOST('only_slice');
    $force_this_slice = InputVars::boolPOST('force_this_slice');
    $dry_run          = InputVars::boolPOST('dry_run');
    // array ( '' => 4, )
    $cancel = InputVars::stringGETPOST('cancel');
    $token  = InputVars::stringPOST('token');

    $Msg = InputVars::messageGETPOST();
} catch (Exception $e) { AA_Adminpageutil::pageParameterError($e); }


// an import may overwrite any slice and view of the AA - not for the right to add modules alone
if (!IsSuperadmin()) {
    MsgPage(_m("You are not allowed to export / import slices"));
    exit;
}

$varset     = new Cvarset();

/**  Proves whether this ID already exists in the slices table, changes the ID to a new chosen one
 * @param array $slice
 * @return bool
 */
function prove_ID($slice): bool {
    global $resolve_conflicts, $overwrite, $new_slice_ids;

    $res = $resolve_conflicts[$slice["id"]];
    if (strlen($res) && (strlen($res) !== 16))	{
        if ((strlen($res) !== 32)) {
            echo "Warning: ". _m("Slice_ID (%1) has wrong length (%2, should be 32)", [safe($res), strlen ($res)])."<br>\n";
        }
        $res = pack_id($res);
        if (strlen($res) === 16) {
            $slice["id"] = unpack_id($res);
        }
    }
    // Find out whether a slice of the same ID already exists

        // ac je to nepochopitene, nektera ID maji 30 znaku (ale niz uz nejdu)

//    if ((strlen($slice["id"]) != 32)&&(strlen($slice["id"]) != 30)) {
//		echo "Warning: ". _m("Slice_ID (%1) has wrong length (%2, should be 32)", $slice["id"], strlen($slice["id"]));
//	}
    // back-up old ids, if you want import slice definition with new id
    $new_slice_ids[$slice["id"]] = new_id();

    $slice_id = xpack_id($slice["id"]);
    //echo "$slice_id";

    global $db;
    if (DB_AA::test('slice', [['`id`', $slice["id"], 'l']])) {
        // if we want to overwrite, delete old slice definition
        if ($GLOBALS["submit"] == _m("Overwrite")) {
            $SQL = "DELETE FROM slice WHERE id=$slice_id";	$db->query($SQL);
            $SQL = "DELETE FROM field WHERE slice_id=$slice_id";	$db->query($SQL);
            $SQL = "DELETE FROM module WHERE id=$slice_id"; $db->query($SQL);
            $overwrite = true;
        } else {
            return false;
        }
    } else {
        $overwrite = false;
    }
    return true;
}

/**
 * @param $data_id
 * @return bool
 */
 // same function as above, but for table item and content
function prove_data_ID($data_id): bool {
    global $data_resolve_conflicts, //Set from data_conflicts_list
           $data_overwrite;
    $res = $data_resolve_conflicts[$data_id];
    if ($res && strlen($res) !== 16)	{
//        if ((strlen($res) != 16)||(strlen($res) != 32)) {
//			echo "Warning: ". _m("Slice_data_ID (".$res.") has wrong length (".strlen($res).", should be 32)<br>\n");
//        }
        $res = q_pack_id($res);
    }
    if (strlen($res) === 16) {
        $data_id = unpack_id($res);
    }
    // Find out whether item with the same ID already exists
//	if ((strlen($data_id) != 32)&&(strlen($data_id) != 30)) {
//		echo "Warning: ". _m("Slice_ID (%1) has wrong length (%2, should be 32)", $slice["id"], strlen($slice["id"]));
//	}
    $packed_id   = pack_id($data_id);
    $old_data_id = addslashes($packed_id);
    global $db;
    if (DB_AA::test('item', [['id', $packed_id, 'b']])) {
        // if we want overwrite existing items, delete it
        if ($GLOBALS["submit"] == _m("Overwrite")) {
            $SQL = "DELETE FROM item WHERE id='$old_data_id'";	$db->query($SQL);
            $SQL = "DELETE FROM content WHERE item_id='$old_data_id'";	$db->query($SQL);
            $data_overwrite = true;
        } else {
              return false;
        }
    } else {
          $data_overwrite = false;
    }
    return true;
}

/** import_slice function
 * @param $slice (by link)
 * @return string slice_id
 */
// imports one slice (called by XML parser)
function import_slice(&$slice): string
{
    global $IDconflict,
           $conflicts_ID,
           $cancel,
           $imported_list,
           $overwritten_list,
           $overwrite,
           $only_slice,
           $new_slice_ids;

    if ($only_slice) { // import slice definition ?
        $IDconflict = !prove_ID($slice);
        if ($IDconflict && ($GLOBALS["submit"] != _m("Insert with new ids"))) {
            huhl('ID conflict '.$slice["id"].' '. $slice["name"]);
            $conflicts_ID[$slice["id"]] = $slice["name"];
            $cancel = 0;
            return '';
        }
        if ($GLOBALS["submit"] == _m("Insert with new ids")) {
          $slice["id"] = $new_slice_ids[$slice["id"]];
        }
        // inserting to table slice
        AA::Metabase()->doReplace('slice',$slice);
        //$sqltext = create_SQL_insert_statement ($slice, "slice", ";id;owner;")."\n";
//		exit;
        //$db->query($sqltext);
        // inserting to table module
        $module = array_intersect_key( $slice, array_flip( ['id','name','deleted','slice_url','lang_file','created_at','created_by','owner','flag'] ) ); // grab only matched columns
        $module['type'] = 'S';
        AA::Metabase()->doReplace('module',$module);
        //$sqltext = create_SQL_insert_statement ($slice, "module", ";id;owner;", ";id;name;deleted;slice_url;lang_file;created_at;created_by;owner;flag;","type=S")."\n";
        //$db->query($sqltext);
        $fields = $slice["fields"];
        foreach ($fields as $curf) {
            $curf["slice_id"] = $slice["id"];
            // inserting to table fields
            AA::Metabase()->doReplace('field',$curf);
            //$sqltext = create_SQL_insert_statement ($curf, "field", ";slice_id;")."\n";
            //$db->query($sqltext);
        }
        if ($overwrite) {
            $overwritten_list[] = $slice["name"]." (id:".$slice["id"].")";
        } else {
            $imported_list[] = $slice["name"]." (id:".$slice["id"].")";
        }
        $cancel = "OHYES";
    }
    return $slice["id"];
}

/** import_slice_data function
 * @param $slice_id
 * @param $id
 * @param $content4id
 * @param $insert
 * @param $feed
 * @return bool
 */
 // returns false on failure, but ignored
function import_slice_data($slice_id, $id, $content4id, $insert, $feed): bool {
    global $data_IDconflict,
           $data_conflicts_ID,
           $cancel,
           $data_imported_list,
           $data_overwritten_list,
           $data_import_failure,
           $data_overwrite,
           $only_data,
           $new_slice_ids;
    if ($only_data) { // import slice items ?
        $slice = AA_Slice::getModule($slice_id);
        if (!$slice || !$slice->getFields()->count()) {
            $data_import_failure[] = $id." No fields for slice_id=$slice_id";
            return false;
        }
        $cont            = $content4id[$id];
        $data_IDconflict = !prove_data_ID($id);
        if ($data_IDconflict && ($GLOBALS["submit"] != _m("Insert with new ids"))) {
            $data_conflicts_ID[$id] = $cont["headline........"][0]['value'];
            $cancel = 0;
            return false;
        }

        if ($GLOBALS["submit"] == _m("Insert with new ids")) {
          // when importing with new ids, we need create new id for item
          // and get new id of slice
        // This looks like a bug to me, won't use new id if Overwrite (mitra)
          $new_data_id  = new_id();
          $new_slice_id = $new_slice_ids[$slice_id];
          $slice_id     = $new_slice_id;
          $id           = $new_data_id;
        }

        if ( StoreItem($id, $slice_id, $cont, $insert, true, $feed)) {
            if ($data_overwrite) {
                $data_overwritten_list[] = $id." (id:".$id.")";
            } else {
                $data_imported_list[] = $id." (id:".$id.")";
            }
        } else {
            $data_import_failure[] = $id." StoreItem failed";
        }
        $cancel = "OHYES";
    }
    return true;
}

if ($cancel) {
    go_url( StateUrl(self_base() . "index.php"));
}

$IDconflict = false;
$imported_count = 0;

// data are imported only from this page's own form (both steps of it)
$may_write = !ResponderPolicy::isForeignBrowserRequest($_SERVER) && FormToken::checkPost(SLICEIMP_TOKEN, $token, $_SERVER);
if ((($slice_def != '') || !empty($_FILES['slice_def_file']['tmp_name'])) && !$may_write) {
    $Msg = MsgErr(_m('The form has expired; reload the page and try again.'));   // on the page, not a passing popup
}

// import via exported file
if ($may_write && is_uploaded_file($_FILES['slice_def_file']['tmp_name'])) {
    $slice_def_bck = $slice_def = Files::getUploadedFile('slice_def_file');
}

if ($conflicts_list) {
    $temp = explode("\n",$conflicts_list);
    foreach ($temp as $line) {
        [,$line]    = explode(":",$line);
        [$old,$new] = explode("->",$line);
        $resolve_conflicts[trim($old)] = trim($new);
    }
}

if ($view_conflicts_list) {
    $temp = explode("\n",$view_conflicts_list);
    foreach ($temp as $line) {
        [,$line]    = explode(":",$line);
        [$old,$new] = explode("->",$line);
        $view_resolve_conflicts[trim($old)] = trim($new);
    }
}

if ($data_conflicts_list) {
    $temp = explode("\n",$data_conflicts_list);
    foreach ($temp as $line) {
        [,$line]    = explode(":",$line);
        [$old,$new] = explode("->",$line);
        $data_resolve_conflicts[trim($old)] = trim($new);
    }
}

if ($may_write && ($slice_def != "")) {
    sliceimp_xml_parse($slice_def, $dry_run, $force_this_slice);
}


$apage = new AA_Adminpageutil('aaadmin','sliceimp');
$apage->setTitle(_m("Import exported data (slice structure and content)"));
$apage->setForm(['enctype'=>'multipart/form-data']);
$apage->printHead($err, $Msg);

FrmTabCaption(_m("Import exported data"));

echo "<tr><td>";

if ($cancel || $conflicts_list || $view_conflicts_list || $data_conflicts_list || $data_import_failure) {
    echo "<b>" . sprintf(_m("Count of imported slices: %d."), count($imported_list ?? []) + count($overwritten_list ?? [])) . "</p>";
    if (is_array($imported_list)) {
        echo "</p>" . _m("Added were:") . "</p>";
        foreach ($imported_list as $desc) {
            echo safe($desc) . "<br>";
        }
    }
    if (is_array($overwritten_list)) {
        echo "</p>" . _m("Overwritten were:") . "</p>";
        foreach ($overwritten_list as $desc) {
            echo safe($desc) . "<br>";
        }
    }

    echo "<br><br><b>" . sprintf(_m("Count of imported stories: %d."), count($data_imported_list ?? []) + count($data_overwritten_list ?? [])) . "</p>";
    echo $data_showme;
    if (is_array($data_imported_list)) {
        echo "</p>" . _m("Added were:") . "</p>";
        foreach ($data_imported_list as $desc) {
            echo safe($desc) . "<br>";
        }
    }
    if (is_array($data_overwritten_list)) {
        echo "</p>" . _m("Overwritten were:") . "</p>";
        foreach ($data_overwritten_list as $desc) {
            echo safe($desc) . "<br>";
        }
    }
    if (is_array($data_import_failure)) {
        echo "</p>" . _m("Failed were:") . "</p>";
        foreach ($data_import_failure as $desc) {
            echo safe($desc) . "<br>";
        }
    }

    ?>
    </p>
    <input type="submit" name="cancel" value="  OK  ">
    <?php
} else {
    echo _m("Here you can import exported data to ActionApps. You can use two types of import:") ?></p>
    </td></tr>
    <?php
    if ($IDconflict) { ?>
        <tr>
            <td>
                <b><?php echo _m("Slices with some of the IDs exist already. Change the IDs on the right side of the arrow.<br> Use only hexadecimal characters 0-9,a-f. If you do something wrong (wrong characters count, wrong characters, or if you change the ID on the arrow's left side), that ID will be considered unchanged.</p>") ?></b></p>
                <p>
<textarea name="conflicts_list" rows=<?php echo count($conflicts_ID) ?> cols="90">
<?php
foreach ($conflicts_ID as $c_id => $name) {
    echo safe($name . ":\t" . $c_id . " -> " . $c_id) . "\n";   // the textarea decodes it back for the post
}
?>
</textarea>
                </p>
            </td>
        </tr>

        <?php
    }
    if ($view_IDconflict) { ?>
        <tr>
            <td>
                <b><?php echo _m("<p>Views with some of the same IDs exist already. Please edit on the right-hand side of the arrow</p>") ?></b></p>
                <p>
<textarea name="view_conflicts_list" rows=<?php echo count($view_conflicts_ID) ?> cols="90">
<?php
foreach ($view_conflicts_ID as $c_id => $name) {
    echo safe($name . ":\t" . $c_id . " -> " . $c_id) . "\n";
}
?>
</textarea></p></td>
        </tr>
        <?php
    }
    if ($data_IDconflict) { ?>

        <tr><td>
        <b><?php echo _m("<p>Slice content with some of the IDs exist already. Change the IDs on the right side of the arrow.<br> Use only hexadecimal characters 0-9,a-f. </p>") ?></b></p>
        <p>
        <textarea name="data_conflicts_list" rows=<?php echo count($data_conflicts_ID) ?> cols="90">
<?php
foreach ($data_conflicts_ID as $c_id => $name) {
    echo safe(substr($name, 0, 27) . ":\t" . $c_id . " -> " . $c_id) . "\n";
}
?>
</textarea>
        <?php
    }
    if ($IDconflict || $data_IDconflict) { ?>
        </p>
        <?php echo _m("<p>If you choose OVERWRITE, the slices and data with unchanged ID will be overwritten and the new ones added. <br>If you choose INSERT, the slices and data with ID conflict will be ignored and the new ones added.<br>And finally, if you choose \"Insert with new ids\", slice structures get new ids and their content too.</p>") ?>
        <p>
            <?php if ($only_slice) { ?>
                <input type="hidden" name="only_slice" value="1">
            <?php }
            if ($only_data) { ?>
                <input type="hidden" name="only_data" value="1">
            <?php } ?>
            <input type="submit" name="submit" VALUE="<?php echo _m("Overwrite") ?>">
            <input type="submit" name="submit" VALUE="<?php echo _m("Insert") ?>">
            <input type="submit" name="submit" VALUE="<?php echo _m("Insert with new ids") ?>">
            <input type="submit" name="cancel" VALUE="<?php echo _m("cancel") ?>">
        </p>
        </td></tr>
        <?php
    }
    if (!$IDconflict || !$data_IDconflict) { ?>
        <tr>
            <td>
                <br>
                <?php echo _m("1) If you have exported data in file, insert its name here (eg. D:\\data\\apc_aa_slice.aaxml):") ?>
                <p>
                    <input type="file" name="slice_def_file" size="60">
                    <!--		<p><input type="submit" name="file_submit" value="<?php echo _m("Send file with slice structure and data"); ?>">  -->
            </td>
        </tr>
    <?php } ?>
    <tr><td>
    <br>
    <?php if (!$IDconflict || !$data_IDconflict) {
        echo _m("2) If you have exported data in browser's window, insert the exported text into the textarea below:");
    }
    ?>
    <p>
        <textarea name="slice_def" rows="10" cols="100"><?php
            if ($IDconflict || $data_IDconflict) {
                // Be careful here, $slice_def_bck contains structures line
                // <xxx>&lt;BR&gt;some content</xxx>
                // Which the browser will convert to <xxx><br>some content</xxx>
                // which is invalid XML. So, convert & to &amp; first, so pass through
                // htmlspecialchars, which browser will undo.
                echo safe($slice_def_bck);
            } ?></textarea>
    <p>
    <?php
    if (!$IDconflict || !$data_IDconflict) {
        if (!$GLOBALS["submit"]) {
            echo _m("Here specify, what do you want to import:");
            FrmInputChBox("only_slice", _m("Import slice definition"), $only_slice);
            FrmInputChBox("only_data", _m("Import slice items"), $only_data);
            FrmInputChBox("force_this_slice", _m("Import into this slice - whatever file says"), $force_this_slice);
            FrmInputChBox("dry_run", _m("Dry run"), $dry_run);
            FrmTabEnd([
                "submit" => ["value"     => _m("Send the slice structure and data"),
                             "accesskey" => "S",
                             "type"      => "submit",
                ],
                "cancel" => ["value" => _m("cancel"), "type" => "submit"],
            ]);
        }
    }
} //if ($cancel || $coflicts_list)?>
</td></tr>
</table>


<?php
echo FormToken::field(SLICEIMP_TOKEN);
$apage->printFoot();
