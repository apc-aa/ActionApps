<?php

/**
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
*/

use AA\IO\DB\DB_AA;

require_once __DIR__ . "/se_users.php";
require_once __DIR__ . "/mail.php";

// add mlx functions
require_once __DIR__ . "/mlx.php";
require_once __DIR__ . "/um_util.php";

const SLICE_FIELDS_TEXT = ["id", "name", "owner", "created_by", "created_at", "type", "fulltext_format_top", "fulltext_format", "fulltext_format_bottom", "odd_row_format", "even_row_format", "compact_top", "compact_bottom", "category_top", "category_format", "category_bottom", "slice_url", "lang_file", "fulltext_remove", "compact_remove", "notify_sh_offer", "notify_sh_accept", "notify_sh_remove", "notify_holding_item_s", "notify_holding_item_b", "notify_holding_item_edit_s", "notify_holding_item_edit_b", "notify_active_item_edit_s", "notify_active_item_edit_b", "notify_active_item_s", "notify_active_item_b", "noitem_msg", "admin_format_top", "admin_format", "admin_format_bottom", "admin_remove", "fileman_dir", "fileman_access", "javascript", "aditional", "mailman_field_lists", "auth_field_group", "reading_password"];
const SLICE_FIELDS_NUM = ["deleted", "export_to_all", "template", "even_odd_differ", "category_sort", "d_listlen", "email_sub_enable", "exclude_from_dir", "permit_anonymous_post", "permit_anonymous_edit", "permit_offline_fill",];



/** add_user_and_welcome function
 *  Assigns user privileges and sends a welcome email, if the email address is filled.
 *     Returns error description or empty string.
 * @param $welcome_id
 * @param $user_login
 * @param $slice_id
 * @param $role
 * @return string
 */
function add_user_and_welcome($welcome_id, $user_login, $slice_id, $role): string
{

    // 1. Assign user privileges
    $userinfo = AA::$perm->findUserByLogin($user_login);
    if (count($userinfo) !== 1) {
        return _m("User not found");
    }

    $editor_perms = AA::$perm->getModulePerms(AuthGetUid(), $slice_id);

    reset($userinfo);
    ChangeRole(key($userinfo), false, $slice_id, $editor_perms, $role); // in include/se_users.php

    // 2. Send a welcome email message
    $user = current($userinfo);
    if (!$user["mail"]) {
        return "";
    }

    if (($slice_name = DB_AA::select1('name', 'SELECT name FROM `slice`', [['id', $slice_id, 'l']])) === false) {
        return _m("Slice not found.");
    }
    $me = AA::$perm->getIDsInfo(AuthGetUid());

    $aliases               = [];
    $aliases["_#SLICNAME"] = GetAliasDef("f__:$slice_name", "id..............");
    $aliases["_#LOGIN___"] = GetAliasDef("f__:$user_login", "id..............");
    $aliases["_#NAME____"] = GetAliasDef("f__:" . $user["name"], "id..............");
    $aliases["_#ROLE____"] = GetAliasDef("f__:$role", "id..............");
    $aliases["_#ME_MAIL_"] = GetAliasDef("f__:" . $me["mail"], "id..............");
    $aliases["_#ME_NAME_"] = GetAliasDef("f__:" . $me["cn"], "id..............");

    $item = new AA_Item('', $aliases);
    if (AA_Mail::sendTemplate($welcome_id, [$me["mail"], $user["mail"]], $item) != 2) {
        return _m("Error mailing");
    }
    return '';   // OK
}

/**
 * @param        $slice_id
 * @param        $user_firstname
 * @param        $user_surname
 * @param        $err
 * @param bool   $add_submit
 * @param        $user_login
 * @param string $user_password1
 * @param string $user_password2
 * @param        $user_mail1
 * @param        $user_mail2
 * @param        $user_mail3
 * @param bool   $user_super
 * @param bool   $um_uedit_no_go_url
 * @param        $selected_user
 * @param string|null $posted_groups
 * @param array $sel_groups
 * @param array $perm_mod
 * @param array $new_module
 * @param array $new_module_role
 * @param bool $add
 * @param bool $update
 * @param string $owner
 * @param string $new_owner
 * @param string $new_owner_email
 * @param        $name
 * @param string $slice_url
 * @param string $slice_type
 * @param        $upload_url
 * @param int $priority
 * @param int $permit_anonymous_post
 * @param bool $permit_anonymous_edit
 * @param int $permit_offline_fill
 * @param        $lang_file
 * @param int $d_listlen
 * @param string $mlxctrl
 * @param string $fileman_access
 * @param string $fileman_dir
 * @param array $template
 * @param bool $deleted
 * @param bool $flag_allow_expired
 * @param string $auth_field_group
 * @param string $mailman_field_lists
 * @param string $reading_password
 * @param bool $flag_allow_pending
 * @param        $set_template_id
 * @param array $wiz
 * @param string $user_role
 * @return array
 */
function SliceEditProcess($slice_id, $user_firstname, $user_surname, $err, $add_submit, $user_login, $user_password1, $user_password2, $user_mail1, $user_mail2, $user_mail3, $user_super, $um_uedit_no_go_url, $selected_user, ?string $posted_groups, $sel_groups, $perm_mod, $new_module, $new_module_role, $add, $update, $owner, $new_owner, $new_owner_email, $name, $slice_url, $slice_type, $upload_url, $priority, $permit_anonymous_post, $permit_anonymous_edit, $permit_offline_fill, $lang_file, $d_listlen, $mlxctrl, $fileman_access, $fileman_dir, $template, $deleted, $flag_allow_expired, $auth_field_group, $mailman_field_lists, $reading_password, $flag_allow_pending, $set_template_id, $wiz, $user_role): array
{
    if ($slice_id) {
        // edit slice - a module of another type has its own page with its own checks (a site: its address)
        if (!AA_Slice::getOwnModule($slice_id)) {
            MsgPage(_m("Module not found."));
            exit;
        }
        if (!IfSlPerm(PS_EDIT)) {
            MsgPage(_m("You do not have permissions to edit this slice"));
            exit;
        }
    } elseif (!CheckPerms(AuthGetUid(), "aa", AA_ID, PS_ADD)) {
        // add slice
        MsgPage(_m("You do not have permissions to add slice"));
        exit;
    } elseif (!AA_Slice::mayCopyFrom((string) $set_template_id)) {
        // the form shows the settings of the source and the insert copies its fields
        MsgPage(_m("You may copy only a slice marked as a template or one you administer."));
        exit;
    }
    // adding or editing is decided once, by the module of the request the checks above went by: "add"
    // sent with a module would pass the edit check and then insert a copy of any slice
    $add    = $add && !$slice_id;
    $update = $update && $slice_id;

    // additional settings
    if ($settings_error = AA_Slice::processModuleObject($slice_id)) {
        $err['settings'] = MsgErr($settings_error . ' ' . _m('The settings and the other fields of this page were not saved.'));
    }

    if ($add || $update) {

        $superadmin = IsSuperadmin();

        do {
            if (!$owner) {  // insert new owner
                ValidateInput("new_owner", _m("New Owner"), $new_owner, $err, true, "text");
                ValidateInput("new_owner_email", _m("New Owner's E-mail"), $new_owner_email, $err, true, "email");

                if (count($err)) {
                    break;
                }

                $owner = new_id();

                // create new owner
                if (!AA::Metabase()->doInsert('slice_owner', ['id' => $owner, 'name' => $new_owner, 'email' => $new_owner_email])) {
                    $err["DB"] .= MsgErr("Can't add slice");
                    break;
                }
            }
            ValidateInput("name", _m("Title"), $name, $err, true, "text");
            ValidateInput("owner", _m("Owner"), $owner, $err, false, "id");
            ValidateInput("slice_url", _m("URL of .shtml page (often leave blank)"), $slice_url, $err, false, "url");
            ValidateInput("slice_type", _m("Slice Type"), $slice_type, $err, false, "text");
            ValidateInput("upload_url", _m("Upload URL"), $upload_url, $err, false, "url");
            ValidateInput("priority", _m("Priority (order in slice-menu)"), $priority, $err, false, "number");
            ValidateInput("permit_anonymous_post", _m("Allow anonymous posting of items"), $permit_anonymous_post, $err, false, "number");
            ValidateInput("permit_anonymous_edit", _m("Allow anonymous editing of items"), $permit_anonymous_edit, $err, false, "number");
            ValidateInput("permit_offline_fill", _m("Allow off-line item filling"), $permit_offline_fill, $err, false, "number");
            ValidateInput("lang_file", _m("Used Language File"), $lang_file, $err, true, "text");

            ValidateInput("d_listlen", _m("Listing length"), $d_listlen, $err, false, "number");
            //mimo change
            ValidateInput('mlxctrl', _m("Language Control Slice"), $mlxctrl, $err, false, "id");
            //
            ValidateInput("fileman_access", _m("File Manager Access"), $fileman_access, $err, false, "text");
            ValidateInput("fileman_dir", _m("File Manager Directory"), $fileman_dir, $err, false, "filename");
            if ($fileman_dir && !preg_match('/^\w+$/D', $fileman_dir)) {
                $err[] = _m("Wrong directory name.");
            }

            if ($fileman_dir && DB_AA::test('slice', [['fileman_dir', $fileman_dir], ['id', $slice_id, 'l<>']])) {
                $err[] = _m("This File Manager Directory is already used by another slice.");
            }

            if (count($err)) {
                break;
            }
            $template           = ($template ? 1 : 0);
            $deleted            = ($deleted ? 1 : 0);
            $flag_allow_expired = ($flag_allow_expired ? 1 : 0);

            if ($update) {
                $module_data = ['id' => $slice_id, 'name' => $name, 'owner' => $owner, 'slice_url' => $slice_url, 'priority' => $priority, 'lang_file' => $lang_file];
                if ($superadmin) {
                    $module_data['deleted'] = $deleted;
                }

                if (!AA::Metabase()->doUpdate('module', $module_data, null, $slice_id)) {
                    // not necessary - we have set the halt_on_error
                    $err["DB"] = MsgErr("Can't change slice");
                    break;
                }

                $slice_data = $module_data;
                unset($slice_data['priority']);  // is not in slice table (which is OK)

                $slice_data['d_listlen'] = $d_listlen;
                if ($superadmin) {
                    $slice_data['template'] = $template;
                }
                $slice_data['type']                  = $slice_type;
                $slice_data['permit_anonymous_post'] = $permit_anonymous_post;
                $slice_data['permit_anonymous_edit'] = $permit_anonymous_edit;
                $slice_data['permit_offline_fill']   = $permit_offline_fill;
                // only a superadmin sees these fields, so only their form may change them
                if ($superadmin) {
                    $slice_data['fileman_access'] = $fileman_access;
                    $slice_data['fileman_dir']    = $fileman_dir;
                }
                $slice_data['auth_field_group']    = $auth_field_group;
                $slice_data['mailman_field_lists'] = $mailman_field_lists;
                $slice_data['reading_password']    = $reading_password;

                $slice_flag = DB_AA::select1('flag', 'SELECT `flag` FROM `slice`', [['id', $slice_id, 'l']]);
                $slice_flag &= ~(SLICE_ALLOW_EXPIRED_CONTENT | SLICE_ALLOW_PENDING_CONTENT); // clear the bits
                $slice_flag |= $flag_allow_expired ? SLICE_ALLOW_EXPIRED_CONTENT : 0;
                $slice_flag |= $flag_allow_pending ? SLICE_ALLOW_PENDING_CONTENT : 0;
                $slice_data['flag'] = $slice_flag;

                $slice_data['mlxctrl'] = $mlxctrl; //store 16bytes packed

                if (!AA::Metabase()->doUpdate('slice', $slice_data, null, $slice_id)) {  // not necessary - we have set the halt_on_error
                    $err["DB"] = MsgErr("Can't change slice");
                    break;
                }

                $r_slice_view_url = ($slice_url == "" ? StateUrl("../slice.php") . "&slice_id=$slice_id&encap=false"
                    : stripslashes($slice_url));
            } else { // insert (add)

                $slice_id = new_id();
                $module_data = [
                    'id'         => $slice_id,
                    'created_by' => AuthGetUid(),
                    'created_at' => now(),
                    'name'       => $name,
                    'owner'      => $owner,
                    'slice_url'  => $slice_url,
                    'priority'   => $priority,
                    'deleted'    => $superadmin ? $deleted : 0,
                    'lang_file'  => $lang_file,
                    'type'       => 'S',
                ];

                if (!AA::Metabase()->doInsert('module', $module_data)) {
                    $err["DB"] .= MsgErr("Can't add slice");
                    break;
                }

                AA::$module_id = $slice_id;

                // get template data
                if (!($record = DB_AA::select1('', 'SELECT * FROM slice', [['id', $set_template_id, 'l']]))) {
                    $err["DB"] = MsgErr("Bad template id");
                    break;
                }
                // a NULL of the template is copied as '' (0 in a number column) - Metabase would leave the column NULL
                $slice_data = [];
                foreach ([...SLICE_FIELDS_TEXT, ...SLICE_FIELDS_NUM] as $column) {
                    $slice_data[$column] = $record[$column] ?? '';
                }
                $slice_flag  = $flag_allow_expired ? SLICE_ALLOW_EXPIRED_CONTENT : 0;
                $slice_flag |= $flag_allow_pending ? SLICE_ALLOW_PENDING_CONTENT : 0;

                $slice_data = array_merge($slice_data, [
                    'id'                    => $slice_id,
                    'created_by'            => AuthGetUid(),
                    'created_at'            => now(),
                    'name'                  => $name,
                    'owner'                 => $owner,
                    'slice_url'             => $slice_url,
                    'type'                  => $slice_type,
                    'deleted'               => $deleted,
                    'lang_file'             => $lang_file,
                    'd_listlen'             => $d_listlen,
                    'template'              => $superadmin ? $template : 0,   // a template is offered to everybody
                    'permit_anonymous_post' => $permit_anonymous_post,
                    'permit_anonymous_edit' => $permit_anonymous_edit,
                    'permit_offline_fill'   => $permit_offline_fill,
                    'fileman_access'        => $superadmin ? $fileman_access : '',
                    'fileman_dir'           => $superadmin ? $fileman_dir : '',
                    'auth_field_group'      => $auth_field_group,
                    'mailman_field_lists'   => $mailman_field_lists,
                    'reading_password'      => $reading_password,
                    'flag'                  => $slice_flag,
                    'mlxctrl'               => $mlxctrl,
                ]);

                // create new slice
                if (!AA::Metabase()->doInsert('slice', $slice_data)) {
                    $err["DB"] .= MsgErr("Can't add slice");
                    break;
                }

                // copy fields - a NULL of the template is copied as '' (0 in a number column)
                $fields = DB_AA::select([], 'SELECT * FROM field', [['slice_id', $set_template_id, 'l']]);
                $rows   = [];
                foreach ($fields as $field) {
                    $row = [];
                    foreach ([...AA_Fields::FIELDS_TEXT, ...AA_Fields::FIELDS_NUM] as $column) {
                        $row[$column] = $field[$column] ?? '';
                    }
                    $row['slice_id'] = $slice_id;
                    $rows[] = $row;
                }
                if ($rows && (AA::Metabase()->doInsertMulti('field', $rows) === false)) {
                    $err["DB"] .= MsgErr("Can't copy fields");
                }

                if (!AA::$perm->addCreatedModule($slice_id, (string) AuthGetUid())) {
                    $err["DB"] .= MsgErr(_m("The module was created, but your role in it was not stored."));
                }

                /* Added by Jakub on June 2002 to support Add slice Wizard */
                // Copy constants
                if ($wiz["constants"] === "copy") {
                    if (!CopyConstants($slice_id)) {
                        $err[] = _m("Error when copying constants.");
                    }
                }
                // Copy views
                if ($wiz["copyviews"] && $slice_id && $set_template_id) {
                    if (!CopyTableRows(
                        "view",
                        "slice_id=" . xpack_id($set_template_id),
                        ["slice_id" => pack_id($slice_id)],   // raw - CopyTableRows() escapes
                        ["id"],
                    )) {
                        $err[] = _m("Error when copying views.");
                    }
                }

                // Add new editor / administrator privileges from Wizard page - a superadmin's: it gives
                // a role to any login and mails any mail template
                if ($user_login && $superadmin) {
                    $myerr = add_user_and_welcome($wiz["welcome"], $user_login, $slice_id, $user_role);
                    if ($myerr != "") {
                        $err[] = _m("Internal error when changing user role.") . " ($myerr)";
                    }
                }
                /* End of Wizard stuff */

                // create new upload directory
                Files::destinationDir(AA_Slice::getModule($slice_id));
            }
            //        $slice->setSliceField('_upload_url.....', $upload_url);

        } while (false);
    }

    // also after a refused form: the settings are stored before the other fields are checked (and
    // without add/update too), and a break keeps what was written before it
    if ($slice_id && ($add || $update || !empty($_POST['aa']))) {   // no id when a new slice was refused
        AA::Pagecache()->invalidateFor($slice_id);
    }

    if (($add || $update) && !count($err)) {
        go_return_or_url(StateUrl(self_base() . "slicedit.php"), 0, 0);
    }
    return $err;
}
