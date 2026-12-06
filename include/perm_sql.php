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
 * @author    Michael de Beer, Honza Malik <honza.malik@ecn.cz>
 * @license   http://opensource.org/licenses/gpl-license.php GNU Public License
 * @copyright Copyright (C) 1999, 2000 Association for Progressive Communications
 * @link      https://www.apc.org/ APC
 *
*/

use AA\IO\DB\DB_AA;
use AA\Passkey\Store;

require_once __DIR__ . "/perm_core.php";

//php_sql - functions for working with permissions with SQL

/* INSTALL notes
   to come -- basically createa a database with these tables/fields:

users        membership     perms
  id            groupid        object_type
  type          memberid       objectid
  password                     userid
  mail                         perm
  name
  givenname
  sn

*/

//#############################################################################

class AA_Permsystem_Sql extends AA_Permsystem {

    /** @var array<string, string[]> groups (all levels) of the ids resolved in this request - see getMembership() */
    private static array $membership = [];

    /** A login compared with loginKey(): case and edge spaces do not count, as in the LDAP login people are
     *  used to, accents do - utf8mb4_bin, because uid is binary and a *_ci mail would also ignore accents */
    private const LOGIN_UID  = 'LOWER(TRIM(CONVERT(uid USING utf8mb4))) COLLATE utf8mb4_bin';
    private const LOGIN_MAIL = 'LOWER(TRIM(CONVERT(mail USING utf8mb4))) COLLATE utf8mb4_bin';

    private static function loginKey(string $login): string
    {
        return mb_strtolower(trim($login), 'UTF-8');
    }

    /** Drops the per-request membership memo - called by every function that writes the membership table */
    public static function forgetMembership(): void
    {
        self::$membership = [];
    }

    /** true, if the system is able to store permissions for groups and users (even foreign users and groups)
     *  SQL and LDAP is able to store it, Reader not. */
    function storesGeneralPerms(): bool { return true; }

    /** true, if the User data (name, mail, ..) could be edited on AA Permission page */
    function isUserEditable(): bool { return true; }

    // ----------------------------- USERS --------------------------------------

    // users and groups are really the same thing, except
    //   groups have null for the attributes  password & mail
    //   (also marked by  'type'

    /** addUser function
     * creates new person in permission system. Call it through AA::$perm - AA_Perm::addUser() checks
     * the login is free in every backend, this one does not.
     * @param array $user
     * @return false|string  id of the new user (last_insert_id)
     */
    public function addUser(array $user): false|string
    {
        // (string): a missing value is stored as '' - Metabase would leave a null column out
        return AA::Metabase()->doInsert('users', [
            'type'        => "User",
            'uid'         => (string) $user["uid"],
            'mail'        => (string) (is_array($user['mail']) ? $user['mail'][0] : $user['mail']),
            'name'        => $user["givenname"]." ".$user["sn"],
            'sn'          => (string) $user["sn"],
            'givenname'   => (string) $user["givenname"],
            'description' => '',
            'password'    => self::generatePasswordHash($user["userpassword"]),
        ]);  // last_insert_id
    }

    /** Stores a person taken over from another permission system under the id it was given there.
     *  The password is already a hash comparePwds() verifies, so it is stored as it is.
     *  'nohalt': a failed insert returns false, so the caller can roll its transaction back.
     * @param array{id: int, uid: string, mail: string, name: string, givenname: string, sn: string, password: string} $row
     * @return bool  false also for an empty password - such an account would never log in
     */
    public function importUser(array $row): bool
    {
        if ($row['password'] === '') {
            return false;
        }
        return (bool) AA::Metabase()->doInsert('users', [
            'id'          => $row['id'],
            'type'        => 'User',
            'uid'         => $row['uid'],
            'mail'        => $row['mail'],
            'name'        => $row['name'],
            'sn'          => $row['sn'],
            'givenname'   => $row['givenname'],
            'description' => '',
            'password'    => $row['password'],
        ], 'nohalt');
    }

    /** delUser function
     * @param $user_id
     * @param int $flags
     *  deletes an user in permission system
     * @return bool  false at the first statement the database refused - the rest is not sent,
     *               so a caller inside a transaction can roll it back
     */
    public function delUser($user_id, int $flags = 3): bool {
         // To keep integrity of AA we should also delete all references
         // to this group
         if ($flags & 1) {
             // cancel this group's membership in other groups
             $done = (false !== DB_AA::delete('membership', [['memberid', $user_id]]));
             self::forgetMembership();
             if (!$done) {
                 return false;
             }
         }
         if ($flags & 2) {
             // cancel direct permissions
             if (false === DB_AA::delete('perms', [['userid', $user_id]])) {
                 return false;
             }
         }
         $passkey_id = (string) $this->passkeyId((string) $user_id);   // while the account exists
         // cancel the user
         if (false === DB_AA::delete('users', [['id', $user_id]])) {
             return false;      // the account stays, and logs in as before - by its passkeys too
         }
         // a later account of the same id would log in by them
         (new Store())->deleteAll($passkey_id);
         return true;
    }

    /** changeUser function
     * @param array $user
     *  changes user entry in permission system
     * @return bool
     */
    public function changeUser(array $user): bool {
        // (string): a missing value is stored as '' - Metabase would leave a null column out
        $data = [
            'id'        => $user["uid"],   // an SQL user id is digits (userIdFormatMatches()), so the int key finds the same row
            'mail'      => (string) (is_array($user['mail']) ? $user['mail'][0] : $user['mail']),
            'name'      => $user["givenname"]." ".$user["sn"],
            'sn'        => (string) $user["sn"],
            'givenname' => (string) $user["givenname"],
        ];
        if ($user["userpassword"]) {
            $data['password'] = self::generatePasswordHash($user["userpassword"]);
        }
        AA::Metabase()->doUpdate('users', $data, null, $user["uid"]);
        return true;
    }

    // ----------------------------- GROUPS -----------------------------------

    /** addGroup function
     * creates new group in permission system
     *
     * @param  array  $group  is an array ("name", "description", ...)
     *
     * @return false|string
     */
    public function addGroup(array $group): false|string
    {
        // creates new person in permission system
        return AA::Metabase()->doInsert('users', [
            'type'        => 'Group',
            'uid'         => '',
            'mail'        => '',
            'name'        => (string) $group['name'],
            'sn'          => '',
            'givenname'   => '',
            'description' => (string) $group['description'],
            'password'    => 'crypt will never return this',
        ]); // last_insert_id
    }

    /** Stores a group taken over from another permission system under the id it was given there
     *  (same columns as addGroup()). 'nohalt': a failed insert returns false.
     * @param array{id: int, name: string, description: string} $row
     */
    public function importGroup(array $row): bool
    {
        return (bool) AA::Metabase()->doInsert('users', [
            'id'          => $row['id'],
            'type'        => 'Group',
            'uid'         => '',
            'mail'        => '',
            'name'        => $row['name'],
            'sn'          => '',
            'givenname'   => '',
            'description' => $row['description'],
            'password'    => 'crypt will never return this',
        ], 'nohalt');
    }

    /** delGroup function
     *  deletes an group in permission system
     * @param string $group_id
     * @param int $flags
     * @return bool  false at the first statement the database refused (as delUser())
     */
    public function delGroup($group_id, int $flags = 3): bool {
         // cancel other people's membership in this group
         $done = (false !== DB_AA::delete('membership', [['groupid', $group_id]]));

         // To keep integrity of AA we should also delete all references
         // to this group
         if ($done && ($flags & 1)) {
             // cancel this group's membership in other groups
             $done = (false !== DB_AA::delete('membership', [['memberid', $group_id]]));
         }
         self::forgetMembership();   // after both writes to the membership table
         if ($done && ($flags & 2)) {
             // cancel direct permissions
             $done = (false !== DB_AA::delete('perms', [['userid', $group_id]]));
         }
         // cancel the group
         return $done && (false !== DB_AA::delete('users', [['id', $group_id]]));
    }

    /** changeGroup function
     *  changes fields about group
     * @param array $group is an array ("name", "description", ...)
     * @return bool
     */
    public function changeGroup(array $group): bool {
        $varset = new CVarset([
                                    ['name'       , $group["name"]],
                                    ['description', $group["description"]]
            ]
                              );
        $varset->addkey("id", "text", $group["uid"]);
        $varset->doUpdate('users', null, $group["uid"]);
        return true;
    }

    // ----------------------------- MEMBERSHIP ---------------------------------
    /** addGroupMember function
     * @param $group_id
     * @param $id
     * @return bool  false also for an empty id - nothing was stored
     */
    public function addGroupMember($group_id, $id): bool
    {
        if (!$group_id || !$id || !$this->delGroupMember($group_id, $id)) {
            return false;
        }
        $done = (bool) AA::Metabase()->doInsert('membership', ['groupid' => $group_id, 'memberid' => $id]);
        self::forgetMembership();
        return $done;
    }

    /** delGroupMember function
     * @param $group_id
     * @param $id
     */
    public function delGroupMember($group_id, $id): bool
    {
        $done = (false !== DB_AA::delete('membership', [['groupid', $group_id], ['memberid', $id]]));
        self::forgetMembership();
        return $done;
    }

    // ----------------------------- PERMS -----------------------------------

    /** addPermObject function
     *  creates a new object
     * @param $objectID
     * @param string $objectType
     * @return bool
     */
    public function addPermObject($objectID, string $objectType): bool {
        // we don't need to do that in mysql
        return true;
    }

    /** delPermObject function
     *  deletes an ACL object in permission system
     * @param $objectID
     * @param string $objectType
     * @return bool
     */
    public function delPermObject($objectID, string $objectType): bool {
        // we don't need to do that in mysql
        return true;
    }

    /** addPerm function
     * append permission to existing object
     *
     * @param         $id
     * @param         $objectID
     * @param  string $objectType
     * @param         $perm
     *
     * @return bool
     */
    public function addPerm($id, $objectID, string $objectType, $perm): bool
    {
        if (!$this->delPerm($id, $objectID, $objectType)) {
            return false;
        }
        // (string): a null is stored as '' - Metabase would leave the column out (userid defaults to '0')
        return AA::Metabase()->doInsert('perms', ['object_type' => (string) $objectType, 'objectid' => (string) $objectID, 'userid' => (string) $id, 'perm' => (string) $perm]);
    }

    /** delPerm function
     *
     * @param         $id
     * @param         $objectID
     * @param  string $objectType
     */
    public function delPerm($id, $objectID, string $objectType): bool
    {
        return false !== DB_AA::delete('perms', [['object_type', $objectType], ['objectid', $objectID], ['userid', $id]]);
    }

    /** changePerm function
     * @param $id
     * @param $objectID
     * @param string $objectType
     * @param $perm
     */
    public function changePerm($id, $objectID, string $objectType, $perm): bool
    {
        return $this->addPerm($id, $objectID, $objectType, $perm);
    }


    /** userIdFormatMatches - is user id in correct format?
     *  we MUST use specific UIDs for every single Permission Type
     *  (it MUST be clear, which perm system is used just from the format of UID)
     */
    function userIdFormatMatches($uid): bool  {
        // SQL perms - we are using numbers
        return (ctype_digit((string) $uid) && $uid < PHP_INT_MAX);  // just to not take long id like: 31326131643531393335636265386634
    }

    /** authenticateUsername function
     * @param        $username
     * @param        $password
     * @param string $code2fa
     * @return false|string uid if user is authenticated, else false.
     */
    public function authenticateUsername($username, $password, $code2fa = ''): false|string
    {
        $key = self::loginKey((string) $username);
        if (($key === '') || ((string) $password === '')) {
            return false;
        }
        $column = strpos($key, '@') ? self::LOGIN_MAIL : self::LOGIN_UID;
        $users  = DB_AA::select([], 'SELECT id, password FROM `users`', [[$column, $key], ['type', [_m("User"), 'User']]], null, null, 10);
        // several accounts may share one e-mail - the password picks one; when it fits two, it belongs to neither
        $matches = array_values(array_filter($users, static fn($row) => AA_Perm::comparePwds($password, $row['password'])));
        if (count($matches) !== 1) {
            return false;
        }
        $user = $matches[0];
        // Opportunistic rehash: if the stored hash is a legacy LDAP
        // hash ({SSHA}/{SHA}/{SMD5}/{MD5}/{CRYPT}) carried over by
        // AA\Optimize\LdapPermsToSql, upgrade it to bcrypt now that
        // we have the plaintext in hand. Silent and transparent.
        if (str_starts_with((string) $user['password'], '{')) {
            AA::Metabase()->doUpdate('users', ['id' => $user['id'], 'password' => self::generatePasswordHash($password)]);
        }
        return (string) $user['id'];
    }

    /** The stored password hash - exactly users.password, so tokens tagged with it stay valid */
    public function credentialStamp(string $uid): ?string
    {
        // MySQL would compare a reader's hex id equal to its leading digits
        if (!$this->userIdFormatMatches($uid)) {
            return null;
        }
        $hash = DB_AA::select1('password', 'SELECT password FROM `users`', [['id', $uid, 'i'], ['type', 'User']]);
        return (is_string($hash) && ($hash !== '')) ? $hash : null;
    }

    /** isUsernameFree function
     *  Looks whether the username name is not yet used.
     * @param $username
     * @return bool
     */
    function isUsernameFree($username): bool {
        return !(DB_AA::select1('', 'SELECT uid FROM `users`', [['uid', $username]]));
    }

    /** $login in UTF-8, folded as authenticateUsername() folds it */
    public function isLoginFree(string $login): bool {
        $key = self::loginKey($login);
        foreach ([self::LOGIN_UID, self::LOGIN_MAIL] as $column) {
            if (DB_AA::select1('id', 'SELECT id FROM `users`', [[$column, $key]])) {
                return false;
            }
        }
        return true;
    }

    /** findUsernames function
     *
     * @param $pattern
     *
     * @return array|string - list of users which corresponds to mask $pattern
     */
    function findUsernames($pattern): array|string
    {
        $pattern = "%$pattern";   // RLIKE adds the trailing % - the wildcards of the user stay active
        return DB_AA::select(['id'=> ['name','mail']], "SELECT id, CONCAT(givenname, ' ', sn) AS name, mail FROM `users`", [
            [null, [[['name', $pattern, 'RLIKE']], [['mail', $pattern, 'RLIKE']], [['uid', $pattern, 'RLIKE']]], 'OR'],
            ['type', [_m("User"), 'User']],
        ]);
    }

    /** findUserByLogin function
     * @param $user_login
     * @return array
     */
    function findUserByLogin($user_login): array {
        $ret = DB_AA::select1(['id' => ['name', 'mail']], "SELECT id, CONCAT(givenname, ' ', sn) AS name, mail FROM `users`", [['uid', $user_login]]);
        return is_array($ret) ? $ret : [];
    }


    /** findGroups function
     * @param $pattern
     * @return array - list of groups which corresponds to mask $pattern
     */
    function findGroups($pattern): array {
        return DB_AA::select(['id'=> ['name']], "SELECT id, name FROM `users`", [['name', "%$pattern", 'RLIKE'], ['type', [_m("Group"), 'Group']]]);
    }

    /** getGroup function
     *  @param $user_id
     *  @return false|array [uid, name, description] or false if not found
     */
    function getGroup($group_id): false|array
    {
        return DB_AA::select1('', 'SELECT id AS uid, name, description FROM `users`', [['id', $group_id, 'i']]);
    }

    /** getIDsInfo function
     *
     * @param $uid
     *
     * @return false|array containing basic information on $id (user DN or group DN)
     * or false if ID does not exist
     * array("mail" => $mail, "name" => $cn, "type" => "User" : "Group")
     */
    function getIDsInfo($uid): false|array
    {
        if ($this->userIdFormatMatches($uid) && ($user = DB_AA::select1('', 'SELECT id, name, givenname, uid AS login, sn, mail, type FROM `users`', [['id', $uid, 'i']]))) {
            if ($user['type'] == _m("User") || $user['type'] === "User") {
                $user['type'] = 'User';
                $user['name'] = $user['givenname']." ".$user['sn'];
            } else {
                $user['type'] = 'Group';
            }
            $user['mails'] = [$user['mail']];
            return $user;
        }
        return false;
    }

    /** users.id of a user - one id whatever login (name or e-mail) was typed */
    public function passkeyId(string $uid): ?string
    {
        $info = $this->getIDsInfo($uid);
        return (is_array($info) && ($info['type'] === 'User')) ? (string) $info['id'] : null;
    }

    /** getGroupMembers function
     * @param $group_id
     * @return array
     *@todo  Make this recursive friendly?
     */
    function getGroupMembers($group_id): array {
        $ret = [];
        $ids = DB_AA::select('memberid', "SELECT memberid FROM `membership`", [['groupid', $group_id, 'i']]);
        foreach($ids as $id) {
            $ret[$id] = $this->getIDsInfo($id);
        }
        return $ret;
    }

    /** getMembership function
     * @param $id
     * @param $flags - 0: groups of all levels, else only the groups $id is directly in (as LDAP)
     * @return array of group_ids, where id (group or user) is a member
     */
    function getMembership($id, $flags = 0): array {
        // per-request memo - CheckPerms() asks for the same id over and over; only a scalar id
        // can be a key (an array id never worked, but it must not turn into a TypeError here)
        $memo_key = is_scalar($id) ? "$id|$flags" : null;
        if ($memo_key !== null && isset(self::$membership[$memo_key])) {
            return self::$membership[$memo_key];
        }

        // groups now can contain also Readers
        // if (!ctype_digit((string)$id)) { return []; }

        $all_groups  = [];
        $last_groups = [$id];

        $deep_counter = 0;

        do {
            if ($deep_counter++ > MAX_GROUPS_DEEP) {
                break;
            }
            $groupids = DB_AA::select('groupid', "SELECT groupid FROM `membership`", [['memberid', $last_groups]]);

            $last_groups = [];  //get deeper groups to last_groups and groups
            foreach ($groupids as $gid) {
                // Realize that it has already checked a group and eliminate it.

                if ( $gid && !in_array($gid, $all_groups) ) {  // eliminate also $gid == 0 - nonsense, but sometimes it is in DB
                    $last_groups[] = $gid;
                    $all_groups[]  = $gid;
                }
            }
        } while (count($last_groups) && ($flags == 0));

        // I _think_ this is a list of groupids.
        if ($memo_key !== null) {
            self::$membership[$memo_key] = $all_groups;
        }
        return $all_groups;
    }

    /** getJoinedPerms function
     * @param $uid
     * @param $objectType
     * @param $groups
     * @return array of sliceids and their permissions (for user $userid) counting all groups listed in third parameter
     * (the gorups could be also foreign - like from Reader Set, but permissions for such groups are stored here)
     */
    function getJoinedPerms($uid, $objectType, $groups= []): array {
        $groups[] = $uid;

        $db_perms = DB_AA::select([], "SELECT userid, objectid, perm FROM `perms`", [['object_type', $objectType], ['userid', $groups]]);

        $by_id      = [];
        $user_perms = [];
        foreach ($db_perms as $perm) {
            if ( $user_perms[$perm['objectid']] ?? false ) {    // perms for user defined - stronger
                continue;
            }
            if ( $perm['userid'] == $uid ) {      // user specific permissions defined
                $by_id[$perm['objectid']]      = $perm['perm'];
                $user_perms[$perm['objectid']] = true; // match the object id (to ignore
            } else {                             // group permissions
                $by_id[$perm['objectid']] = ($by_id[$perm['objectid']] ?? '') . $perm['perm']; // JOIN group permissions !!!
            }
        }
        return $by_id;
    }

    /** getObjectsPerms function
     *
     * @param $objectID
     * @param $objectType
     *
     * @return array of user/group identities and their permissions
     * granted on specified object $objectID
     *
     *  example: $arr["uid=honzam,dc=ecn,dc=apc,dc=org"] == 2
     */
    function getObjectsPerms($objectID, $objectType): array {
        return DB_AA::select(['userid'=>'perm'], "SELECT userid, perm FROM `perms`", [['object_type', $objectType], ['objectid', $objectID]]);
    }
}

