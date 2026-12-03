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
 * @package   Include
 * @version   $Id$
 * @author    Honza Malik <honza.malik@ecn.cz>
 * @license   http://opensource.org/licenses/gpl-license.php GNU Public License
 * @copyright Copyright (C) 1999, 2000 Association for Progressive Communications
 * @link      https://www.apc.org/ APC
 *
*/

// expected $slice_id for edit slice
// optionally $Msg to show under <h1>Headline</h1>
// (typically: Category update successful)

/** May the current user (rights $editor_perm) give the role $role_perm to a user who now holds $user_perm?
 *  Only to a user with less than the own rights, and no more than the own role: an administrator appoints
 *  another administrator, but does not change or revoke the role of one.
 * @param $user_perm
 * @param $editor_perm
 * @param $role_perm
 */
function CanChangeRole($user_perm, $editor_perm, $role_perm): bool
{
    // the role must lie within the own rights - AA_Perm::compare() calls "greater" also rights that only
    // differ, which is right for the user (rights to the whole AA are no role here), not for what is given
    $role = AA_Perm::resolveRoles((string) $role_perm);
    return (AA_Perm::compare($editor_perm, $user_perm) === "G") && (strspn($role, AA_Perm::resolveRoles((string) $editor_perm)) === strlen($role));
}

/** ChangeRole function
 *
 */
function ChangeRole($UsrAdd, $UsrDel, $slice_id, $editor_perms, $role): void
{
    if ($UsrAdd) {
        // the role name comes from the request; SUPER is a right to the whole AA, not to a slice
        if (!in_array($role, AA_Perm::PERMS_ROLES_MODULES['S'], true)) {
            return;
        }
        if (CanChangeRole(AA::$perm->getModulePerms($UsrAdd, $slice_id, false), $editor_perms, AA_Perm::ROLES[$role]['perm'])) {
            AA::$perm->addPerm($UsrAdd, $slice_id, "slice", AA_Perm::ROLES[$role]['id']);
            AA::$perm->invalidateCache();
            AA::Pagecache()->invalidateFor($slice_id);  // invalidate old cached values
        }
    } elseif ($UsrDel) {
        if (CanChangeRole(AA::$perm->getModulePerms($UsrDel, $slice_id, false), $editor_perms, AA_Perm::ROLES["AUTHOR"]['perm'])) { // smallest permission
            AA::$perm->delPerm($UsrDel, $slice_id, "slice");
            AA::$perm->invalidateCache();
        }

        $profile = AA_Profile::getProfile($UsrDel, $slice_id);  // user settings
        $profile->delUserProfile();
        AA::Pagecache()->invalidateFor($slice_id);  // invalidate old cached values
    }
}

/** UserTypeLabel - returns type string with slice name for Reader/ReaderGroup
 *  $usrinfo is false when the id no longer exists (orphan perms/profile row of a deleted user) */
function UserTypeLabel(array|false $usrinfo, string $usr_id): string
{
    if ($usrinfo === false) {
        return '<i>' . _m('deleted user') . '</i>';
    }
    if (($usrinfo['type'] ?? '') === 'Reader') {
        $item  = new ItemContent($usr_id);
        $slice = AA_Slice::getModule($item->getSliceID());
        return $slice ? _m('Reader') . '<div class=tabhlp>' . safe($slice->getProperty('name')) . '</div>' : _m('Reader');
    }
    if (($usrinfo['type'] ?? '') === 'ReaderGroup') {
        return _m('ReaderGroup') . ' - ' . safe($usrinfo['name']);
    }
    return _mdelayed($usrinfo['type'] ?? '');
}

// variable $editor_perms should be set
// variable $slice_id should be set
/** PrintAddableUser function
 * @param $usr
 * @param $usr_id
 * @param $editor_perms
 * @param $new_usr=true
 */
function PrintAddableUser($usr, $usr_id, $editor_perms, $new_usr = true): void
{
    // $usr_id is DN in LDAP
    $username = perm_username($usr_id);
    $usrinfo  = AA::$perm->getIDsInfo($usr_id);

    echo "<tr><td>" . safe($usr['name']) . "</td>\n";
    echo "<td>" . safe($username) . "</td>\n";
    echo "<td>" . (safe($usr['mail'] ?? '') ?: "&nbsp;") . "</td>\n";
    echo "<td>" . UserTypeLabel($usrinfo, $usr_id) . "</td>\n";

    // the rule ChangeRole() goes by - a user new to the module holds nothing
    echo IfRoleButton($new_usr && CanChangeRole('', $editor_perms, AA_Perm::ROLES["AUTHOR"]['perm']), get_url('', ['UsrAdd' => $usr_id, 'role' => 'AUTHOR'], true), _m("Author"));
    echo IfRoleButton($new_usr && CanChangeRole('', $editor_perms, AA_Perm::ROLES["EDITOR"]['perm']), get_url('', ['UsrAdd' => $usr_id, 'role' => 'EDITOR'], true), _m("Editor"));
    echo IfRoleButton($new_usr && CanChangeRole('', $editor_perms, AA_Perm::ROLES["ADMINISTRATOR"]['perm']), get_url('', ['UsrAdd' => $usr_id, 'role' => 'ADMINISTRATOR'], true), _m("Administrator"));
    echo "</tr>\n";
}

/**
 * @param string $usr
 * @param string $grp
 * @param bool   $GrpSrch
 * @param bool   $UsrSrch
 * @param        $editor_perms
 * @return void
 */
function AddUserForm(string $usr, string $grp, bool $GrpSrch, bool $UsrSrch, $editor_perms): void
{
    $form_buttons = [
        "back" => [
            "type"  => "submit",
            "name"  => "back",
            "value" => _m("Back"),
        ],
    ];

    echo '<form method="post" action="' . StateUrl() . '">';
    echo getFrmTabCaption(_m("Search user or group"), [], ['data-aa-class' => 'clasic']);
    echo '
    <tr>
        <th width="30%">' . _m("Users") . '</th>
        <td width="40%"><input type="text" name="usr" value="' . safe($usr) . '"></td>
        <td width="30%"><input type="submit" name="UsrSrch" value="' . _m("Search") . '"></td>
    </tr>
    <tr>
        <th>' . _m("Groups") . '</th>
        <td><input type="text" name="grp" value="' . safe($grp) . '"></td>
        <td><input type="submit" name="GrpSrch" value="' . _m("Search") . '"></td>
    </tr>';
    if ($GrpSrch || $UsrSrch) {
        $addable = $GrpSrch ? AA::$perm->findGroups($grp) : AA::$perm->findUsernames($usr);

        FrmTabSeparator(_m("Assign new permissions"));
        $slice_users = AA::$perm->getObjectsPerms(AA::$module_id, "slice");
        $aa_users    = AA::$perm->superadmins();   // higher than slice

        // add aa users too
        foreach (array_keys($aa_users) as $usr_id) {
            if (!$slice_users[$usr_id]) {
                $slice_users[$usr_id] = $aa_users[$usr_id];
            }
        }

        $l_counter = 1;
        if (!is_array($addable)) {
            if ($addable === "too much") {
                echo "<tr><td>" . _m("Too many users or groups found.") . " " . _m("Try to be more specific.") . "</td>\n";
            } else {
                echo "<tr><td>" . _m("No user (group) found") . "</td>\n";
            }
        } else {
            echo "<tr><th>" . _m("Name") . "</th><th>" . _m("Username") . "</th><th>" . _m("Email") . "</th><th>" . _m("Type") . "</th><th>" . _m("Author") . "</th><th>" . _m("Editor") . "</th><th>" . _m("Administrator") . "</th></tr>\n";
            foreach ($addable as $usr_id => $user) {
                PrintAddableUser($user, $usr_id, $editor_perms, !($slice_users[$usr_id] ?? false));   // role buttons only for new users
                if ($l_counter++ >= MAX_ENTRIES_SHOWN - 1) {
                    break;
                }
            }
            if ($l_counter >= MAX_ENTRIES_SHOWN) {
                echo "<tr><td colspan='7'>" . _m("More users found. Refine your search.") . "</td></tr>\n";
            }
        }

    }
    FrmTabEnd($form_buttons);
}
