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

// perm_core.php
// Definitions and functions used no matter which one perm_*.php backend
// is used.
//

use AA\IO\DB\DB_AA;
use AA\Optimize\CheckPasskeys;
use AA\Passkey\Store;
use AA\Security\LoginThrottle;

const MAX_GROUPS_DEEP   = 16;   // Maximum number of nested groups (user belongs to group1, group1 to group2 ...)
const MAX_ENTRIES_SHOWN = 10;   // Maximum number of shown users in search for users/groups

// permission letter definition
//---------- Slice -----------------
// author        - possibly letters 'abcdefg'
const PS_EDIT_SELF_ITEMS     = "a";   // slice | change self-written items
const PS_EDIT_SELF_USER_DATA = "b";   // slice | change data for current user self-written items
// editor        - possibly letters 'hijklmnopqrs'
const PS_ITEMS2ACT           = "h";   // slice | move item to approved bin
const PS_ITEMS2HOLD          = "i";   // slice | move item to holding bin
const PS_ITEMS2TRASH         = "j";   // slice | move item to trash bin
const PS_EDIT_ALL_ITEMS      = "k";   // slice | change all items
const PS_DELETE_ITEMS        = "l";   // slice | delete items
// administrator - possibly letters 'ABCDEFGHIJKLMNOP'
const PS_EDIT                = "A";   // slice | set slice properties
const PS_CATEGORYxxx         = "B";   // slice | change slice categories - now free (not used - you can rename it - honza 2009-11-3)
const PS_FIELDS              = "C";   // slice | edit fields defaults
const PS_BOOKMARK            = "D";   // slice | change search form settings
const PS_USERS               = "E";   // slice | manage users (change perms
//         to slice, set profile)
const PS_COMPACT             = "F";   // slice | change slice compact view
const PS_FULLTEXT            = "G";   // slice | change item fulltext view
const PS_FEEDING             = "H";   // slice | change properties
const PS_ADD_USER            = "I";   // slice | add existing user to slice
const PS_CONFIG              = "J";   // slice | configure slice (show/hide columns in admin interface)
const PS_FORMS               = "K";   // slice | edit forms

// super         - possibly letters 'QRSTUVW'
const PS_ADD                 = "Q";   // aa    | add slice
const PS_NEW_USER            = "R";   // aa    | create new user
const PS_MANAGE_ALL_SLICES   = "S";   // aa    | edit all slices (this
//         permission is usable, when
//         you want credit some rights
const PS_HISTORY             = "T";   // slice | access history log
const PS_INSTALL_APP         = "U";   // aa    | install an app package (Central aa-app, AA\Central\Package\Importer) -
//         a package is code running with the rights of this AA: part of SUPER,
//         a superadmin gives it to an account together with PS_ADD (um_uedit.php).
//         Check both on the 'aa' object (CheckPerms(uid, 'aa', AA_ID, ...)), not
//         by IfSlPerm() - that answers by the role in the module, if there is one

//---------- Polls -----------------
// author        - possibly letters 'abcdefg'
const PS_MODP_ADD_POLL       = "a";   // slice | add poll
// editor        - possibly letters 'hijklmnopqrs'
const PS_MODP_POLLS2ACT      = "h";   // slice | move poll to approved bin
const PS_MODP_POLLS2HOLD     = "i";   // slice | move poll to holding bin
const PS_MODP_POLLS2TRASH    = "j";   // slice | move poll to trash bin
const PS_MODP_EDIT_POLLS     = "k";   // slice |
const PS_MODP_DELETE_POLLS   = "l";   // slice | delete poll
// administrator - possibly letters 'ABCDEFGHIJKLMNOP'
const PS_MODP_SETTINGS       = "A";   // slice | set polls properties
const PS_MODP_EDIT_DESIGN    = "B";   // slice | change polls design
// super         - possibly letters 'QRSTUVW'

//---------- Alerts -----------------
// The other pages of the module want PS_USERS or PS_FULLTEXT, so an editor sees only the mailings with their
// recipients (addresses and CSV included);
// AA_Perm::MODULE_ROLES gives the Editor of the module no other letter.
// editor        - possibly letters 'hijklmnopqrs'
const PS_ALERTS_STATS          = "h";   // slice | see the mailings of the list, their statistics and recipients

//---------- Links -----------------
// author        - possibly letters 'abcdefg'
const PS_LINKS_INHERIT = "a";   // slice | user have also the rights to subcategories
// editor        - possibly letters 'hijklmnopqrs'
const PS_LINKS_CHECK_LINK      = "h";   // slice | check link
const PS_LINKS_HIGHLIGHT_LINK  = "i";   // slice | highlight/de-highlight link
const PS_LINKS_DELETE_LINK     = "j";   // slice | move link to trash bin
const PS_LINKS_EDIT_CATEGORY   = "k";   // slice |
const PS_LINKS_EDIT_LINKS      = "l";   // slice | edit links
const PS_LINKS_ADD_SUBCATEGORY = "m";   // slice | add subcategory to category
const PS_LINKS_DEL_SUBCATEGORY = "n";   // slice | delete subcategory from category
const PS_LINKS_ADD_LINK        = "o";   // slice | add new link
const PS_LINKS_LINK2FOLDER     = "p";
const PS_LINKS_LINK2ACT        = "q";
// administrator - possibly letters 'ABCDEFGHIJKLMNOP'
const PS_LINKS_SETTINGS        = "A";
const PS_LINKS_EDIT_DESIGN     = "B";
// super         - possibly letters 'QRSTUVW'

//---------- Site -----------------
// author        - possibly letters 'abcdefg'
// editor        - possibly letters 'hijklmnopqrs'
const PS_MODW_EDIT_CODE        = "h";         //
// administrator - possibly letters 'ABCDEFGHIJKLMNOP'
const PS_MODW_SETTINGS         = "A";         //       | set site module properties
// super         - possibly letters 'QRSTUVW'


/**
 *
 */
class AA_Perm_Resource {
    /** Array which defines permission path
     *  Each member of this array is class-id pair - like
     *  AA_Item-7fe5b5646b08af4c3b5295a0186629cc
     *  The first is always AA\Central\Actionapps class, second is of AA_Module class
     *
     *  Example:
     *    $path[0] - array( AA\Central\Actionapps, '37a4b5646b08af4c3b5295a018662e6e' )
     *    $path[1] - array( AA_Module,     '6ba4b366690bac2d3b9295607866654a' ) // slice_id
     *    $path[2] - array( AA_Item,       '7fe5b5646b08af4e3d58d5a3596629cc' ) // or 'AA_View', 'AA_Field', ...
     *    $path[3] - array( AA_Field,      '4356782eab08af4cce5295a018662563' )
     *    $path[4] - ..
     */
    var $path;

    // permstring - something like 'item-63353633636373737/slice-62525525/62524234233232/[default aa]'
    function __construct($perm_string) {
    }
}

/** May this user change a stored item? Rights in the item's own slice decide, not the module a
 *  request names. Images and attachments live in related slices the editors often have no role in,
 *  so a right in a slice whose related-item field points to the item's slice counts too. An author
 *  (PS_EDIT_SELF_ITEMS) changes only the items they posted.
 *
 * @param string        $uid       the logged-in user - CheckPerms() keeps the rights of one user only
 * @param string        $slice_id  the slice the item really lives in
 * @param string        $posted_by posted_by....... of the item
 * @param string[]|null $sources   slices pointing to $slice_id; null = look them up (RelatedSourceSlices())
 */
function IsItemEditable(string $uid, string $slice_id, string $posted_by, ?array $sources = null): bool
{
    $own = ($posted_by !== '') && ($posted_by === $uid);
    $may = static fn(string $sid): bool => CheckPerms($uid, 'slice', $sid, PS_EDIT_ALL_ITEMS) || ($own && CheckPerms($uid, 'slice', $sid, PS_EDIT_SELF_ITEMS));
    if ($may($slice_id)) {
        return true;
    }
    // the sources cost a scan of all field definitions - only when the rights here do not suffice
    foreach ($sources ?? RelatedSourceSlices($slice_id) as $sid) {
        if ($may($sid)) {
            return true;
        }
    }
    return false;
}

/** IsItemEditable() for the current user and a stored item; false for an id no item has */
function IsStoredItemEditable(string $item_id): bool
{
    $item = new ItemContent();
    $item->setByItemID(new zids($item_id, 'l'), true);   // posted_by must not come back masked by the slice's read password
    return $item->getItemID() && IsItemEditable((string) AuthGetUid(), (string) $item->getSliceID(), (string) $item->getValue('posted_by.......'));
}

/** The slice whose items a widget's own buttons edit - the rim "edit" button, the mng gallery - or ''.
 *  Only these: iso opens its popups on the related slice itself, where init_page.php already wants a
 *  role, and checkboxes or a select only choose items. Exact classes, subclasses may not edit. */
function RelatedItemEditTarget(?AA\Widget\Widget $widget): string
{
    $edits = match ($widget ? get_class($widget) : '') {
        AA\Widget\RimWidget::class => str_contains((string) $widget->getProperty('show_buttons', 'MRND'), 'E'),
        AA\Widget\MngWidget::class => true,
        default                    => false,
    };
    return $edits ? $widget->getConstSlice() : '';
}

/** Active slices whose related-item fields edit the items of $slice_id (RelatedItemEditTarget())
 *  @return string[] */
function RelatedSourceSlices(string $slice_id): array
{
    return is_long_id($slice_id) ? AA::Contentcache()->get_result('RelatedSourceSlicesFromDb', [$slice_id]) : [];
}

/** @return string[] */
function RelatedSourceSlicesFromDb(string $slice_id): array
{
    $sources = [];
    foreach (DB_AA::select([], 'SELECT LOWER(HEX(`slice_id`)) AS sid, `id` FROM `field`', [['input_show_func', '#sLiCe-' . $slice_id, 'CONTAIN']]) as $row) {
        $sid = $row['sid'];
        if (isset($sources[$sid]) || !AA_Slice::isStoredSlice($sid)) {
            continue;
        }
        if (RelatedItemEditTarget(AA_Slice::getOwnModule($sid)?->getWidget($row['id'])) === $slice_id) {
            $sources[$sid] = $sid;
        }
    }
    return array_values($sources);
}

/**  Check, if specified $perm is in $perms list
 *
 * @param $perms
 * @param $perm
 *
 * @return bool
 */
function IsPerm($perms, $perm): bool
{
    return $perms && $perm && str_contains($perms, $perm);
    // return ( !$perms || !$perm ) ? false : strstr($perms,$perm);  // older
}

/** CheckPerms function
 *  Check if user has specified permissions
 * @param $user_id
 * @param $objType
 * @param $objID
 * @param $perm
 * @return bool
 */
function CheckPerms( $user_id, $objType, $objID, $perm): bool
{
    global $permission_uid, $permission_to;
    if (!$permission_to || $permission_uid != $user_id) {
        AA::$perm->cache($user_id);
    }

    return match ($objType) {
        // '' not null: most users have no entry for the whole AA, and null ends in str_replace() (deprecated)
        "aa"    => IsPerm($permission_to["aa"][$objID] ?? '', $perm),
        "slice" => IsPerm(AA_Perm::joinSliceAndAAPerm($permission_to["slice"][$objID] ?? '', $permission_to["aa"][AA_ID] ?? ''), $perm),
        default => false,
    };
}

/** get array of slices the user have permission to
 * @param string $perm get only slices matching the perm
 * @return array|string "all"
 */
function GetUserSlices(string $perm=''): array|string
{
    global $permission_uid, $permission_to;
    $user_id = AuthGetUid();

    if (!$permission_to || $permission_uid != $user_id) {
        AA::$perm->cache($user_id);
    }
    if (IsPerm($permission_to['aa'][AA_ID] ?? '', PS_MANAGE_ALL_SLICES) ) {
        return 'all';
    }

    // all slices or filtered by provided $perm
    return !$perm ? $permission_to['slice'] : array_filter($permission_to['slice'], static function($sprms) use ($perm) { return strstr($sprms, $perm); });
}

/** IfSlPerm function
 *  shortcut for slice permission checking
 *
 * @param $perm
 * @param $slice_id
 *
 */
function IfSlPerm($perm, $slice_id=null): bool
{
    return CheckPerms( AuthGetUid(), "slice", $slice_id ?? AA::$module_id, $perm);
}

/**
 *  Checks if logged user is superadmin
 */
function IsSuperadmin(): bool {
    global $r_superuser, $permission_uid, $permission_to;
    // check all superadmin's global permissions
    if (!$permission_to || $permission_uid != AuthGetUid()) {
        AA::$perm->cache(AuthGetUid());
    }
    return (bool) ($r_superuser[AA_ID] ?? false);
}

/** IsCatPerm function
 *  Check if authenticated user has specified permissions to category
 * (used for Links module)
 *
 * Slice id for each category in Links module is not random - it is predictable:
 * <category_id>'Links'<shorted AA_ID>
 * @param $perm
 * @param $cat_path
 * @return bool true if the user has specific $perm for $category
 */
function IsCatPerm($perm, $cat_path): bool
{
    global $permission_uid, $permission_to;

    //    if (IsPerm( PS_LINKS_COMMON_PERMS, $perm )) // check perms granted to anybody
    //        return true;
    if ( !$cat_path || !$perm ) {
        return false;
    }

    if (!$permission_to || $permission_uid != AuthGetUid()) {
        AA::$perm->cache(AuthGetUid());
    }

    // check for current category permissions
    $parents  = explode(",",$cat_path);
    $myIndex  = count($parents)-1;  // index of this category

    $perm2cat = $permission_to["slice"][Links_Category2SliceID($parents[$myIndex])];
    $perm2aa  = $permission_to["aa"][AA_ID];

    if ( $perm2cat ) {              // specific perms are set
        return IsPerm(AA_Perm::joinSliceAndAAPerm($perm2cat,$perm2aa), $perm);
    }

    // check for inherited permissions

    // go from leaves to root and check, if some permisions are defined
    // if defined on some level - stop and check
    for ( $i=$myIndex-1; $i>=0; $i--) {
        $perm2cat = $permission_to["slice"][Links_Category2SliceID($parents[$i])];

        if ( $perm2cat ) {      // specific perms are set
            if ( strrchr($perm2cat, PS_LINKS_INHERIT) ) { // inherited
                return IsPerm(AA_Perm::joinSliceAndAAPerm($perm2cat,$perm2aa),$perm);
            }
            break; // first upper category with permissions found - stop travelling
        }
    }
    return IsPerm($perm2aa, $perm);
}

/** ChangeCatPermAsIn function
 *  Change category permission as in template category
 *   (used for Links module)
 * @param $category
 * @param $template
 */
function ChangeCatPermAsIn($category, $template): void
{
    // (Slice id for category in Links module is not random - it is predictable:
    // <category_id>'Links'<shorted AA_ID>
    $template_perm_id = Links_Category2SliceID($template);
    $category_perm_id = Links_Category2SliceID($category);

    // returns an array of user/group identities and their permissions
    // granted on specified object $objectID
    $newPerms = AA::$perm->getObjectsPerms($template_perm_id, 'slice');
    $oldPerms = AA::$perm->getObjectsPerms($category_perm_id, 'slice');

    // Delete all old perms
    if ( $oldPerms ) {
        foreach (array_keys($oldPerms) as $uid ) {
            AA::$perm->delPerm($uid, $category_perm_id, 'slice');
        }
    }

    // Copy template's permissions
    if ( $newPerms ) {
        foreach ($newPerms as  $uid => $perm) {
            AA::$perm->addPerm($uid, $category_perm_id, 'slice', $perm);
        }
    }
}

/** FilemanPerms function
 *  Permissions for the on-line file manager
 * (c) Jakub Adamek, Econnect, +-July 2002
 * @param $slice_id
 * @return bool
 */
function FilemanPerms($slice_id): bool
{
    global $errcheck;
    // Sets the fileman_dir var:
    global $fileman_dir;
    if (! $slice_id) {
        if ($errcheck) {
            huhl("Warning: Calling perm_core without a slice-id defined");
        }
        $perms_ok = false;
    } else {
        $slice = DB_AA::select1([], 'SELECT fileman_access, fileman_dir FROM slice', [['id', $slice_id, 'l']]);

        if (!$slice) {
            $perms_ok = false;
        } else {
            $fileman_dir = $slice["fileman_dir"];
            if (IsSuperadmin()) {
                $perms_ok = true;
            } else {
                $perms_ok = false;
                // a dot would let the directory reach above FILEMAN_BASE_DIR
                if ($fileman_dir && preg_match('/^\w+$/D', $fileman_dir)) {
                    if ($slice["fileman_access"] === "EDITOR" && IfSlPerm(PS_EDIT_ALL_ITEMS)) {
                        $perms_ok = true;
                    } elseif ($slice["fileman_access"] === "ADMINISTRATOR" && IfSlPerm(PS_FULLTEXT)) {
                        $perms_ok = true;
                    }
                }
            }
        }
    }
    return $perms_ok;
}

/** GetUserEmails function
 *  get email permissions
 * (c) Jakub Adamek, Econnect, December 2002
 *
 * @param string $type      OPTIONAL emails type, see AA_Collection::get_email_types().
 *                          If not specified, all types are included.
 * @return array (email id => description)
 */
function GetUserEmails($type = ""): array
{
    return array_column(GetUserEmailRows($type), 'description', 'id');
}

/** The emails of GetUserEmails() with the module each belongs to
 *
 * @param string $type  OPTIONAL emails type, as in GetUserEmails()
 * @return list<array{id: int|string, description: string, owner: string}>  owner = long module id, '' for none
 */
function GetUserEmailRows($type = ""): array
{
    // the letter of the Owner choice (AA_Module::getUserModules()) - an Editor of an Alerts module has not it
    $slices = GetUserSlices(PS_EDIT_SELF_ITEMS);
    $where  = [];
    if ($type) {
        $where[] = ['type', $type];
    }
    if ($slices === "all") {
    } elseif (!is_array($slices) || !count($slices)) {
        return [];
    } else {
        $where[] = ['owner_module_id', array_map('pack_id', array_keys($slices)), 'b'];
    }
    return DB_AA::select([], 'SELECT id, description, LOWER(HEX(owner_module_id)) AS owner FROM email', $where);
}

/** Grabs User name from LDAP/SQL/AA
 *  @param $user_id (uid=peterf,ou=People,ou=AA for LDAP, 24 for SQL, c7626ea.. for AA Reader )
 *  @return string name of the user ('Peter Fiala' in our example)
 *  @todo   we should probably provide really the username (like peterf) here
 */
function perm_username( $user_id ): string {
    if ( $user_id == '9999999999' ) {
        return "anonym";
    }
    $userinfo = AA::$perm->getIDsInfo($user_id);
    return empty($userinfo) ? (string)$user_id : (string)$userinfo['name'];
}

require_once __DIR__ . "/util.php";          // for getDB()
require_once __DIR__ . "/searchlib.php";     // for queryzids()
require_once __DIR__ . "/item_content.php";  // for ItemContent class


/** main AA permissions */
class AA_Perm {

    /** @var AA_Permsystem[] */
    private array $perm_systems = [];

    /** @var AA_Permsystem[] all the configured systems - restrictPermsTo() does not narrow them */
    private array $configured_systems = [];

    /** @var $perm_mode - '' | 'cron' - currently used only for toexecute task for ANONYMOUS_EDIT_CRON permission  */
    private string $perm_mode = '';

    /** AA_Perm::ROLES[role]['id'] is number stored to permission system for specified
     * role. On usege time the number is replaced by set of letters defined in
     * AA_Perm::ROLES[role]['perm']. However, it is possible to store the permission
     * letters into perm system directly (in case you want user with specific rights)
     */
    public const ROLES = [
        "AUTHOR" => [         // AUTHOR can write items and edit his items (is true for 'slice' module)
            'id'   => '1',
            'perm' => 'abcdefg'
        ],
        "EDITOR" => [         // EDITOR = AUTHOR + can edit and manage all items (is true for 'slice' module)
            'id'   => '2',
            'perm' => 'abcdefg'.                 // author
                      'hijklmnopqrs'
        ],
        "ADMINISTRATOR" => [  // ADMINISTRATOR = EDITOR + can change slice properties (is true for 'slice' module)
            'id'   => '3',
            'perm' => 'abcdefg'.                 // author
                      'hijklmnopqrs'.            // editor
                      'ABCDEFGHIJKLMNOP'
        ],
        "SUPER" => [          // SUPER = ADMINISTRATOR + can set any properties for any slice (is true for 'slice' module)
             'id'   => '4',
             'perm' => 'abcdefg'.                 // author
                       'hijklmnopqrs'.            // editor
                       'ABCDEFGHIJKLMNOP'.        // administrator
                       'QRSTUVW'
        ]
    ];               // super
    // reserve: tuvwxyzXYZ and special characters like +-/*@... (but no numbers!!!)



    // defines, which roles you can use with each module
    /** @todo move to modules itself  */
    public const PERMS_ROLES_MODULES = [
        'S'     => ["AUTHOR","EDITOR","ADMINISTRATOR"],  // S - slice
            // There is not listed SUPER, because SUPER is permission for 'aa' object
            // and not 'slice' object. 'aa' object is parent of all modules - setting
            // perm to 'aa' object is the same as setting it for all the modules
            // (specific setting of 'slice' module for the user is stronger than
            // the 'aa' seting)
        'W'     => ["ADMINISTRATOR"],                    // site module
        'A'     => ["ADMINISTRATOR"],                    // MySQL Auth module
        'J'     => ["ADMINISTRATOR"],                    // jump module
            // There is no specific roles in 'W', 'A', 'J' modules.
            // See include/constants.php for module definitions
        'Alerts'=> ["EDITOR","ADMINISTRATOR"],           // Alerts module
        'P'     => ["EDITOR","ADMINISTRATOR"],           // polls module
        'Links' => ["AUTHOR","EDITOR","ADMINISTRATOR"]
        ]; // Links module
            // AUTHOR in Links module is public - probably identified by free/freepwd
            // user. (S)he can just add links

    /** Letters of a role in one module type, where they differ from ROLES. Pages and lists check slice
     *  letters (or "any right") on a module id without asking its type, so an Editor of an Alerts module
     *  holds only the letter of its mailings page - the author and editor letters would let it in there.
     */
    public const MODULE_ROLES = [
        'Alerts' => ['EDITOR' => PS_ALERTS_STATS],
    ];

    function __construct($systems) {
        foreach ($systems as $system_name) {
            $system_name = 'AA_Permsystem_' . ucfirst($system_name);
            $this->perm_systems[$system_name] = new $system_name;
        }
        $this->configured_systems = $this->perm_systems;
    }

    /**
     * @param string[] $rm_slices Reader slices array
     */
    function restrictPermsTo(array $rm_slices): void
    {
        /** @var AA_Permsystem_Reader $ps_rm */
        $ps_rm = $this->perm_systems['AA_Permsystem_Reader'];
        // restrict to slices
        $ps_rm->restrictSlices($rm_slices);
        // use just Reader slices
        $this->perm_systems = ['AA_Permsystem_Reader' => $ps_rm];
    }


    /**
     * @param string $username
     * @param string $password
     * @param string $code2fa
     * @param bool   $template true when a template passed the credentials ({jwtencode}) - a failure then counts only
     *                         for the name (LoginThrottle::failed())
     * @return string|false
     */
    public function authenticateUsername($username, $password, $code2fa='', bool $template = false): false|string
    {
        $username = (string) $username;
        // the one gate of every password check
        if (($username === '') || !LoginThrottle::admit($username, $template)) {
            return false;
        }
        $started = hrtime(true);
        foreach ($this->perm_systems as $perm_sys) {
            if ($user_id = $perm_sys->authenticateUsername($username, $password, $code2fa)) {
                // an account with a passkey logs in only by it - the free login (?free=) takes any account, too.
                // The right password must look like a wrong one, or the guesser would learn it is right
                if ($refusal = $this->passkeyOnly((string) $user_id)) {
                    CheckPasskeys::record($refusal, $username);
                    break;
                }
                return $user_id;
            }
        }
        LoginThrottle::failed($username, $template);
        // an unknown name costs no hash, and stored hashes differ in cost - the time would tell which names exist
        LoginThrottle::pad($started);
        return false;
    }


    /**
     * usage: AA::$perm->isUsernameFree($var)
     */
    public function isUsernameFree($username): bool {
        foreach ($this->perm_systems as $perm_sys) {
            if (!$perm_sys->isUsernameFree($username)) {
                return false;
            }
        }
        return true;
    }

    /** No user of AA logs in with $login - as the login name or the e-mail, in any case, with edge
     *  spaces or not. The readers of Reader Management slices are left out. Without a user system
     *  (restrictPermsTo()) it throws: "free" would be a guess.
     *  @throws LogicException */
    public function isAdminUsernameFree(string $login): bool {
        $systems = array_diff_key($this->perm_systems, ['AA_Permsystem_Reader' => true]);
        if (!$systems) {
            throw new LogicException('No permission system of users to ask - only the readers are there');
        }
        foreach ($systems as $perm_sys) {
            if (!$perm_sys->isLoginFree($login)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param string $pattern
     * @param int    $limit
     * @return array|string - string "too much" if too many users should be listed (LDAP returns it sometimes)
     */
    public function findUsernames($pattern, int $limit=0): array|string
    {
        $users = [];
        foreach ($this->perm_systems as $perm_sys) {
            if (is_array($new_users = $perm_sys->findUsernames($pattern))) {
                // + operator preserves the numeric keys (used in SQL perm), which is crucial
                $users += $new_users;
            } elseif ($new_users === 'too much') {  // LDAP can give this answer
                return 'too much';  // probably
            }
            if ($limit && count($users) > $limit) {
                return array_slice($users, 0, $limit, true);
            }
        }
        return $users;
    }

    public function findUserByLogin($user_login): array {
        foreach ($this->perm_systems as $perm_sys) {
            if ($users = $perm_sys->findUserByLogin($user_login)) {
                return $users;
            }
        }
        return [];
    }

    public function findGroups($pattern): array {
        $groups = [];
        foreach ($this->perm_systems as $perm_sys) {
            // + operator preserves the numeric keys (used in SQL perm), which is crucial
            $groups += $perm_sys->findGroups($pattern);
        }
        return $groups;
    }

    /**
     *  @param $group_id
     *  @return false|array(uid, name, description) - info about the group
     *  usage: AA::$perm->getGroup($var)
     */
    public function getGroup($group_id): false|array
    {
        foreach ($this->perm_systems as $perm_sys) {
            if ($groupinfo = $perm_sys->getGroup($group_id)) {
                return $groupinfo;
            }
        }
        return false;
    }

    /** getIDsInfo function
     * @param $uid
     * @return false|array - containing basic information on $uid
     * or false if ID does not exist
     * array("mail => $mail", "name => $cn", "type => "User" : "Group"")
     */
    public function getIDsInfo($uid): false|array
    {
        if ( $uid && ($ps = $this->_whichUsersystem($uid))) {
            return $ps->getIDsInfo($uid);
        }
        return false;
    }

    /** The id the account's passkeys are kept under - the same however the person logs in (an LDAP login gives
     *  the DN as the name was typed). null for an account without passkeys: a group, an unknown id, a reader
     *  (no passkey login on the sites)
     *  @throws RuntimeException the backend cannot tell now - the directory did not answer */
    public function passkeyId($uid): ?string
    {
        if ($uid && ($ps = $this->_whichUsersystem($uid))) {
            return $ps->passkeyId((string) $uid);
        }
        return null;
    }

    /** the account logs in only by its passkey */
    public function hasPasskey(string $uid): bool
    {
        return $this->passkeyOnly($uid) !== null;
    }

    /** why the password does not log this account in (CheckPasskeys::PASSWORD|DIRECTORY), null: it does */
    private function passkeyOnly(string $uid): ?string
    {
        $store = new Store();
        if (!$store->available()) {
            return null;
        }
        try {
            $key = $this->passkeyId($uid);
        } catch (RuntimeException) {
            // its passkey may be kept under the DN the directory would give - refusing beats letting the password in
            return $store->hosts() ? CheckPasskeys::DIRECTORY : null;
        }
        return (($key !== null) && $store->has($key)) ? CheckPasskeys::PASSWORD : null;
    }

    /** What changes when the user's password changes, from the backend the id belongs to
     *  @return ?string null for an id no backend knows as a user, or whose backend cannot tell - and for an
     *  account with a passkey: a token was issued for the password, which no longer logs it in */
    public function credentialStamp($uid): ?string
    {
        if ($uid && ($ps = $this->_whichUsersystem($uid))) {
            return $this->hasPasskey((string) $uid) ? null : $ps->credentialStamp((string) $uid);
        }
        return null;
    }

    /** Grabs User name from LDAP/SQL/AA
     *  @param $user_id (uid=peterf,ou=People,ou=AA for LDAP, 24 for SQL, c7626ea.. for AA Reader )
     *  @return string name of the user ('Peter Fiala' in our example)
     *  @todo   we should probably provide really the username (like peterf) here
     */
    public function getUserName( $user_id ): string
    {
        if ( $user_id == '9999999999' ) {
            return "anonym";
        }
        $userinfo = $this->getIDsInfo($user_id);
        return empty($userinfo) ? $user_id : $userinfo['name'];
    }

    /** Grabs User loginname from LDAP/SQL/AA
     *  @param $user_id (uid=peterf,ou=People,ou=AA for LDAP, 24 for SQL, c7626ea.. for AA Reader )
     *  @return string login of the user ('Peter Fiala' in our example)
     */
    public function getUserLoginName( $user_id ): string
    {
        $userinfo = $this->getIDsInfo($user_id);
        return empty($userinfo) ? '' : ($userinfo['login'] ?? '');  // for groups (called on um_uedit) it is null
    }

    /** isUserEditable function
     * @param $uid
     * @return bool - true, if the User data (name, mail, ..) could be edited on AA Permission page
     */
    public function isUserEditable($uid): bool
    {
        if ( $uid && ($ps = $this->_whichUsersystem($uid))) {
            return $ps->isUserEditable();
        }
        return false;
    }

    /** isGroupWritable function
     * @param $gid
     * @return bool - true, if the Group can accept members by direst write - AddMember, .. (Reader group and ReaderSet are not writable, for example)
     */
    public function isGroupWritable($gid): bool
    {
        if ( $gid && ($ps = $this->_whichUsersystem($gid))) {
            return $ps->isGroupWritable();
        }
        return false;
    }

    /**
     * @param string $group_id
     * @return array
     */
    function getGroupMembers($group_id): array
    {
        if ( $group_id && ($ps = $this->_whichUsersystem($group_id))) {
            return $ps->getGroupMembers($group_id);
        }
        return [];
    }

    /** getMembership function
     * @param string $uid
     * @param $flags - 0: groups of all levels, else only the groups $uid is directly in
     * @return array of group_ids, where id (group or user) is a member
     */
    function getMembership($uid, $flags = 0): array
    {
        $groups = [];
        foreach ($this->perm_systems as $perm_sys) {
             $groups = array_merge($groups, $perm_sys->getMembership($uid, $flags));
        }
        return $groups;
    }

    /** getUserPerms function
     * @param $uid
     * @param $objectType
     * @param $flags
     * @return array of sliceids and their permissions (for user $userid).
     * granted on all objects of type $objectType
     * flags & 1 -> do not involve membership in groups
     */
    function getUserPerms($uid, $objectType, $flags = 0): array {
        if ( $ps = $this->_whichPermstorage()) {
            return $ps->getJoinedPerms($uid, $objectType, ($flags & 1) ? [] : $this->getMembership($uid));
        }
        return [];
    }

    /** Is $uid a superadmin of this AA, as IsSuperadmin() decides it for the logged-in user - but read
     *  from the perm storage, so it may ask about anyone: cache() would put that user's perms into the
     *  session of the request. */
    public function isSuperadminUser(string $uid): bool
    {
        return ($uid !== '') && IsPerm((string) ($this->getUserPerms($uid, 'aa')[AA_ID] ?? ''), self::ROLES['SUPER']['id']);
    }

    /** Has $uid the right $perm on slice $slice_id, as CheckPerms() decides it for the logged-in user -
     *  but read from the perm storage, for the reason isSuperadminUser() gives. cache() + CheckPerms()
     *  and getModulePerms() join the slice and AA rights too; this one resolves the roles into letters
     *  (getModulePerms() does not) and never touches the session cache (cache() does). */
    public function hasSlicePerm(string $uid, string $slice_id, string $perm): bool
    {
        if ($uid === '') {
            return false;
        }
        $stored     = (string) ($this->getUserPerms($uid, 'slice')[$slice_id] ?? '');
        $slice_perm = self::resolveRoles($stored, $this->rolesType($slice_id, $stored));
        $aa_perm    = self::resolveRoles((string) ($this->getUserPerms($uid, 'aa')[AA_ID] ?? ''));
        return IsPerm(self::joinSliceAndAAPerm($slice_perm, $aa_perm), $perm);
    }

    /**
     * @param $objectID
     * @param $objectType
     * @return array
     */
    function getObjectsPerms($objectID, $objectType): array
    {
        if ( $ps = $this->_whichPermstorage()) {
            return $ps->getObjectsPerms($objectID, $objectType);
        }
        return [];
    }

    /** Every write of users, groups, memberships and permissions goes to the one backend which stores the
     *  general perms (PERM_LIB) - the other backends only read.
     *  @throws LogicException none stores them (restrictPermsTo() leaves the readers only) */
    private function storage(): AA_Permsystem
    {
        return $this->_whichPermstorage() ?? throw new LogicException('No permission system stores users, groups and permissions');
    }

    /** The login must be free also in another case or with edge spaces - the folded login would fit both
     *  accounts and log in neither.
     *  @return false|string id of the new user; false when the login is taken (in any backend) or the write failed
     *  @throws LogicException no backend of users (restrictPermsTo() leaves the readers only) - storage() would throw too */
    public function addUser(array $user): false|string
    {
        if (!$this->isUsernameFree($user['uid']) || !$this->isAdminUsernameFree((string) $user['uid'])) {
            return false;
        }
        return $this->storage()->addUser($user);
    }

    /** @param int $flags 1 - drop the memberships too, 2 - drop the user's permissions too */
    public function delUser($user_id, int $flags = 3): bool                   { return $this->storage()->delUser($user_id, $flags); }
    public function changeUser(array $user): bool                             { return $this->storage()->changeUser($user); }
    /** @return false|string id of the new group */
    public function addGroup(array $group): false|string                      { return $this->storage()->addGroup($group); }
    /** @param int $flags 1 - drop its membership in other groups too, 2 - drop its permissions too */
    public function delGroup($group_id, int $flags = 3): bool                 { return $this->storage()->delGroup($group_id, $flags); }
    public function changeGroup(array $group): bool                           { return $this->storage()->changeGroup($group); }
    public function addGroupMember($group_id, $id): bool                      { return $this->storage()->addGroupMember($group_id, $id); }
    public function delGroupMember($group_id, $id): bool                      { return $this->storage()->delGroupMember($group_id, $id); }
    public function addPermObject($objectID, string $objectType): bool        { return $this->storage()->addPermObject($objectID, $objectType); }
    public function delPermObject($objectID, string $objectType): bool        { return $this->storage()->delPermObject($objectID, $objectType); }
    public function addPerm($id, $objectID, string $objectType, $perm): bool  { return $this->storage()->addPerm($id, $objectID, $objectType, $perm); }
    public function delPerm($id, $objectID, string $objectType): bool         { return $this->storage()->delPerm($id, $objectID, $objectType); }
    public function changePerm($id, $objectID, string $objectType, $perm): bool { return $this->storage()->changePerm($id, $objectID, $objectType, $perm); }

    /** The right to the whole AA an account's form stores (object 'aa'): the SUPER role, or the letters a
     *  superadmin gives without it - adding modules and installing apps are one right, an app is a way
     *  to add modules; '' = no right, the row is deleted. */
    public static function aaRights(bool $super, bool $add_modules): string
    {
        return $super ? self::ROLES['SUPER']['id'] : ($add_modules ? PS_ADD . PS_INSTALL_APP : '');
    }

    /** What the account form governs of the rights $uid holds: the SUPER role - also when a group gives
     *  it - else the letters of aaRights() in the user's own row of the 'aa' object. The form stores
     *  only what differs from this, so a row holding one of the letters alone is put right by a save. */
    public function aaRightsOf(string $uid): string
    {
        if ($this->isSuperadminUser($uid)) {
            return self::aaRights(true, false);
        }
        $own = (string) ($this->getObjectsPerms(AA_ID, 'aa')[$uid] ?? '');
        return implode('', array_filter([PS_ADD, PS_INSTALL_APP], static fn(string $letter): bool => IsPerm($own, $letter)));
    }

    /** The users and groups given the SUPER role (id => perm) - the only rows of the 'aa' object that are
     *  a role in every module; the others hold single rights to the whole AA (aaRights()). */
    public function superadmins(): array
    {
        return array_filter($this->getObjectsPerms(AA_ID, 'aa'), static fn($perm): bool => IsPerm((string) $perm, self::ROLES['SUPER']['id']));
    }

    /** The rights of a module just created: its object in the perm storage and the ADMINISTRATOR role of
     *  $creator - without it only a superadmin could open the module, so a superadmin gets none.
     *  '' = no role to anyone. */
    public function addCreatedModule(string $module_id, string $creator): bool
    {
        if (!$this->addPermObject($module_id, 'slice')) {
            return false;
        }
        if (($creator === '') || (($creator === (string) AuthGetUid()) ? IsSuperadmin() : $this->isSuperadminUser($creator))) {
            return true;
        }
        if (!$this->addPerm($creator, $module_id, 'slice', self::ROLES['ADMINISTRATOR']['id'])) {
            return false;
        }
        $this->invalidateCache();      // the session's cached perms do not know the new role
        return true;
    }

    /** Some configured permission system issues ids of this form. Checked against all of them, not only
     *  those restrictPermsTo() leaves: a readers-only site opens the session of an admin, too, and must
     *  not log them out. */
    public function recognizesId(string $uid): bool
    {
        return $this->_whichUsersystem($uid, $this->configured_systems) !== null;
    }

    /** $this->_whichUsersystem($uid) function
     *  returns the permission system for the user id
     * @param $uid
     * @param AA_Permsystem[]|null $systems where to look; the systems in use when null
     */
    private function _whichUsersystem($uid, ?array $systems = null): ?AA_Permsystem
    {
        foreach ($systems ?? $this->perm_systems as $perm_sys) {
            if ($perm_sys->userIdFormatMatches($uid)) {
                return $perm_sys;
            }
        }
        return null;
    }

    /** $this->_whichPermstorage() function
     */
    private function _whichPermstorage(): ?AA_Permsystem
    {
        foreach ($this->perm_systems as $perm_sys) {
            if ($perm_sys->storesGeneralPerms()) {
                return $perm_sys;
            }
        }
        return null;
    }

    /** LDAP hash schemes AA verifies => [digest algorithm, salted]; CRYPT is a crypt(3) string */
    public const LDAP_HASH_SCHEMES = [
        'SSHA'  => ['sha1', true],
        'SHA'   => ['sha1', false],
        'SMD5'  => ['md5', true],
        'MD5'   => ['md5', false],
        'CRYPT' => null,
    ];

    /** @return array{0: string, 1: string}|null [upper-case scheme, value] of a {SCHEME}value hash */
    private static function splitLdapHash(string $hash): ?array
    {
        return preg_match('/^\{([A-Za-z0-9]+)\}(.*)$/s', $hash, $m) ? [strtoupper($m[1]), $m[2]] : null;
    }

    /** true if some password can match the LDAP-style hash - a known scheme with a well-formed value */
    public static function isVerifiableLdapHash(string $hash): bool
    {
        [$scheme, $value] = self::splitLdapHash($hash) ?? ['', ''];
        if (!array_key_exists($scheme, self::LDAP_HASH_SCHEMES)) {
            return false;
        }
        $digest = self::LDAP_HASH_SCHEMES[$scheme];
        if ($digest === null) {
            // crypt() answers '*0'/'*1' for a salt this PHP cannot use (locked '!', unsupported scheme)
            return !str_starts_with((string) crypt('probe', $value), '*');
        }
        $raw = base64_decode($value, true);
        if ($raw === false) {
            return false;
        }
        $length = strlen(hash($digest[0], '', true));
        return $digest[1] ? strlen($raw) >= $length : strlen($raw) === $length;
    }

    /** Verify a password against a LDAP-style hash ({SSHA}, {SHA},
     *  {SMD5}, {MD5}, {CRYPT}). Used by comparePwds() to accept hashes
     *  migrated from the LDAP perm backend. Returns true iff the
     *  password matches. Unknown prefixes return false.
     */
    private static function verifyLdapHash(string $password, string $hash): bool
    {
        [$scheme, $value] = self::splitLdapHash($hash) ?? ['', ''];
        // a crypt() failure ('*0'/'*1') never equals the stored value, so CRYPT needs no probe here
        if ($scheme !== 'CRYPT' && !self::isVerifiableLdapHash($hash)) {
            return false;
        }
        switch ($scheme) {
            case 'SSHA':    // base64( sha1(password . salt) . salt )
                $raw = base64_decode($value, true);
                return hash_equals(substr($raw, 0, 20), sha1($password . substr($raw, 20), true));
            case 'SHA':
                return hash_equals($value, base64_encode(sha1($password, true)));
            case 'SMD5':    // base64( md5(password . salt) . salt )
                $raw = base64_decode($value, true);
                return hash_equals(substr($raw, 0, 16), md5($password . substr($raw, 16), true));
            case 'MD5':
                return hash_equals($value, base64_encode(md5($password, true)));
            case 'CRYPT':   // the value is a crypt(3) string incl. its salt
                return hash_equals($value, (string) crypt($password, $value));
        }
        return false;
    }

    /** Creates a password hash
     *
     * @param $password
     *
     * @return string
     */
    public static function cryptPwd($password): string {
        return password_hash($password, PASSWORD_DEFAULT);
        // remove whole code below for php7 - in php 7.2 the mcrypt is no longer works anyway
        //        if (function_exists('mcrypt_create_iv')) {
        //            // password_hash implementation using mcrypt
        //            return crypt( $password, '$2y$10$'. str_replace('+', '.', base64_encode(mcrypt_create_iv(22, MCRYPT_DEV_URANDOM))) .'$' );
        //        }
        //        // legacy - compatible with old AA on old php < 5.5
        //        $ret  = crypt($password, '$2y$14$'.gensalt(22));
        //        return (strlen($ret) == 60) ? $ret : crypt($password);  // len should be 60 for blowfish
    }

    /**
     * @param      $password
     * @param      $hash
     * @param bool $try_old  - allow to check sha1() hash (we use for Reader slice users imported from some external datasource)
     * @return bool
     */
    public static function comparePwds($password, $hash, $try_old=false): bool
    {
        // null (no password sent, empty users.password) must fail quietly, not raise deprecations/TypeError below
        $password = (string) $password;
        $hash     = (string) $hash;

        $ret = false;
        if (str_starts_with($hash, '{')) {
            // LDAP-style hash formats - used when SQL perm backend holds
            // hashes migrated from LDAP by AA\Optimize\LdapPermsToSql.
            // Recognized: {SSHA} {SHA} {SMD5} {MD5} {CRYPT}. Caller is
            // expected to rehash the row to bcrypt after a successful
            // match (see AA_Permsystem_Sql::authenticateUsername).
            // Tested before the length branch below - a {SMD5} hash with a
            // two-byte salt is exactly 30 characters long.
            $ret = self::verifyLdapHash($password, $hash);
        } elseif (strlen($hash) === 30) {
            // legacy only - not so secure to timing attacks... but in current AA it shouldn't be executed
            // passwords in SQL perms in AA 2.x was 30 characters long (in user table),
            // so we have to compare it with shortened hash
            $ret = ($hash === substr(crypt($password, $hash),0,30));
        } else {
            $ret = password_verify($password, $hash);
        }

        // now we have tested the "current" password hash on this system - the result is in $ret

        // we allow check for sha1 or MD5+salt hash in Reader slice (in order we can import users to Reader slice from legacy system with sha1/md5+salt passwords)
        // such hashes are then converted to standard hashes in slice using rehashPassword()
        if (!$ret && $try_old) {
            if ( str_starts_with($hash, '$1$') && substr_count($hash, '$')>2 ) {
                // we expect hash in the form $1$SALT$MD5HASH - $1$g(WWPuY$24ae086294935697f13106c809033516
                $salt = substr($hash,3,strrpos($hash, '$')-3);
                $ret = (md5($password.$salt) === substr($hash,strrpos($hash, '$')+1));
            } else {
                $ret = ($hash === sha1($password));
            }
        }
        return $ret;
    }

    /** AA::$perm->cache function
     *  Save all permissions for specified user to session variable
     * @param $user_id
     */
    function cache($user_id): void
    {
        global $permission_uid, $permission_to, $sess, $r_superuser;

        $r_superuser            = [];         // of $user_id only - the flag of the user cached before must not stay
        $permission_uid         = $user_id;
        $permission_to          = [];
        $permission_to["slice"] = $this->getUserPerms($permission_uid, "slice");
        $permission_to["aa"]    = $this->getUserPerms($permission_uid, "aa");     // aa is parent of all slices

        // Resolve all permission (convert roles into perms)
        foreach ($permission_to["slice"] as $key => $val) {
            $permission_to["slice"][$key] = self::resolveRoles((string) $val, $this->rolesType((string) $key, (string) $val));
        }

        foreach ($permission_to["aa"] as $key => $val) {
            if ( IsPerm($val, self::ROLES['SUPER']['id']) ) {
                $r_superuser[$key] = true;
            }
            $permission_to["aa"][$key] = self::resolveRoles((string) $val);
        }

        // after the values are set - register() copies the global into a session which does not have it yet
        if (is_object($sess)) {
            $sess->register('permission_uid');
            $sess->register('permission_to');
            $sess->register('r_superuser');
        }
    }

    function  invalidateCache(): void
    {
        global $permission_to;
        $permission_to = [];
    }


    /** AA_Perm::compare() function
     *  Returns "E" if both permission are equal, "G" if perms1
     *  are more powerfull than perm2, "L" if perm2 are more powerful than perm1
     * @param $perms1
     * @param $perms2
     * @return string
     */
    public static function compare($perms1, $perms2): string
    {
        $perms1 = self::resolveRoles((string) $perms1);
        $perms2 = self::resolveRoles((string) $perms2);

        if (strlen($perms1) == strspn($perms1, $perms2)) {
            // perms are equal ?
            return (strlen($perms2) == strspn($perms2, $perms1)) ? 'E' : 'L';
        }
        return 'G';
    }


    /** getModulePerms function
     *  Returns users's permissions to specified slice
     *  if $whole is true, then consider membership in groups
     * @param $user_id
     * @param $objID
     * @param $whole
     */
    function getModulePerms( $user_id, $objID, $whole=true): ?string
    {
        $slice_perms = $this->getUserPerms($user_id, "slice", ($whole ? 0 : 1));
        $aa_perms    = $this->getUserPerms($user_id, "aa",    ($whole ? 0 : 1));
        return self::joinSliceAndAAPerm($slice_perms[$objID], $aa_perms[AA_ID]);
    }

    /** AA_Perm::joinSliceAndAAPerm function
     * Resolves precedence issues between slice-specific permissions
     * and global access rights (rights to object aa).
     * Slice-specific perms take precedence except the SUPER access level
     *
     * @param  string|null  $slice_perm
     * @param  string|null  $aa_perm
     *
     * @return string|null
     */
    public static function joinSliceAndAAPerm(?string $slice_perm, ?string $aa_perm): ?string
    {
        if (self::compare($aa_perm, self::ROLES["SUPER"]['perm']) === "E") {
            return $aa_perm;
        }

        return ($slice_perm ?: $aa_perm);
    }

    /** Replaces the role digits (1-4) by the letters of the role (ROLES), so rights compare letter by letter
     *  @param string $module_type type of the module the rights are on - MODULE_ROLES; '' = the ROLES letters
     */
    public static function resolveRoles(string $perms, string $module_type = ''): string
    {
        $module_roles = self::MODULE_ROLES[$module_type] ?? [];
        foreach (self::ROLES as $role => $arr) {
            $perms = str_replace($arr['id'], $module_roles[$role] ?? $arr['perm'], $perms);
        }
        return $perms;
    }

    /** the type of module $module_id when $perms hold a role of MODULE_ROLES, else '' - no lookup */
    private function rolesType(string $module_id, string $perms): string
    {
        $ids = '';
        foreach (self::MODULE_ROLES as $roles) {
            foreach (array_keys($roles) as $role) {
                $ids .= self::ROLES[$role]['id'];
            }
        }
        return (strpbrk($perms, $ids) === false) ? '' : $this->moduleType($module_id);
    }

    /** the type of the module the rights are on */
    protected function moduleType(string $module_id): string
    {
        return AA_Module::getModuleType($module_id);
    }

    /**
     */
    public function getPermMode(): string
    {
        return $this->perm_mode;
    }

    /**
     */
    public function setPermMode(string $perm_mode): static
    {
        $this->perm_mode = $perm_mode;
        return $this;
    }
}

AA::$perm = new AA_Perm([PERM_LIB, 'Reader']);

abstract class AA_Permsystem {
    /** userIdFormatMatches - is user id in the correct format?
     *  we MUST use specific UIDs for every single Permission Type
     *  (it MUST be clear, which perm system is used just from the format of UID)
     */
    function userIdFormatMatches($uid): bool                                  { return false; }

    /** @return string|false */
    public function authenticateUsername($username, $password, $code2fa = ''): false|string { return false; }

    function isUsernameFree($username): bool                                  { return false; }

    /** no user has $login as the login name or the e-mail - case and edge spaces ignored */
    public function isLoginFree(string $login): bool                        { return false; }

    /** @return string|array - string "too much" if too many users should be listed (LDAP returns it sometimes) */
    function findUsernames($pattern): array|string { return []; }

    function findUserByLogin($user_login): array                              { return []; }

    function findGroups($pattern): array { return []; }

    /** What changes when the user's password changes - a long-lived login (AA\Util\LoginToken) dies with it.
     *  @return ?string null: not a user of this backend, or the backend cannot tell */
    public function credentialStamp(string $uid): ?string { return null; }

    /** see AA_Perm::passkeyId() - null: this backend's accounts have no passkeys
     *  @throws RuntimeException */
    public function passkeyId(string $uid): ?string { return null; }

    /** getGroup function
     * @param $group_id
     * @return false|array [uid, name, description] or false if not found
     */
    abstract function getGroup($group_id): false|array;
    abstract function getIDsInfo($uid): false|array;
    abstract function getGroupMembers($group_id): array;
    abstract function getMembership($id, $flags=0): array;

    function getObjectsPerms($objectID, $objectType): array { return []; }
    function getJoinedPerms($uid, $objectType, $groups= []): array { return []; }

    // Writes - called through AA_Perm, which picks the backend that stores the general perms (storesGeneralPerms());
    // a backend which cannot write refuses. Ids are the backend's own (a number in SQL, a DN in LDAP).

    /** Callers go through AA::$perm: AA_Perm::addUser() checks the login is free in every backend, the backend
     *  itself does not (it cannot see the others). */
    public function addUser(array $user): false|string                          { return false; }
    public function delUser($user_id, int $flags = 3): bool                    { return false; }
    public function changeUser(array $user): bool                              { return false; }
    public function addGroup(array $group): false|string                       { return false; }
    public function delGroup($group_id, int $flags = 3): bool                  { return false; }
    public function changeGroup(array $group): bool                            { return false; }
    public function addGroupMember($group_id, $id): bool                       { return false; }
    public function delGroupMember($group_id, $id): bool                       { return false; }
    public function addPermObject($objectID, string $objectType): bool         { return false; }
    public function delPermObject($objectID, string $objectType): bool         { return false; }
    public function addPerm($id, $objectID, string $objectType, $perm): bool   { return false; }
    public function delPerm($id, $objectID, string $objectType): bool          { return false; }
    public function changePerm($id, $objectID, string $objectType, $perm): bool { return false; }

    /** true, if the system is able to store permissins for groups and users (even foreign users and groups)
     *  SQL and LDAP is able to store it, Reader not. */
    function storesGeneralPerms(): bool { return false; }

    /** true, if the User data (name, mail, ..) could be edited on AA Permission page */
    function isUserEditable(): bool { return false; }

    /** true, if the Group can accept members by direst write - AddMember, .. (Readder group and ReaderSet are not writable, for example) */
    function isGroupWritable(): bool { return true; }

    /** true, if the password is in old format and needs to be updated with new hash */
    protected function needsRehashPassword($hash): bool { return false; }

    /** updates user password - should be called after successful authentication and if we needsRehashPassword() */
    protected function rehashPassword($user_id, $password)     {}

    /** Creates a password hash for given Permsystem */
    public static function generatePasswordHash($password): string { return AA_Perm::cryptPwd($password); }


    /** getUserPerms function
     * @param $uid
     * @param $objectType
     * @param $flags
     * @return array of sliceids and their permissions (for user $userid).
     * granted on all objects of type $objectType
     * flags & 1 -> do not involve membership in groups
     */
    function getUserPerms($uid, $objectType, $flags = 0): array
    {
        return $this->getJoinedPerms($uid, $objectType, ($flags & 1) ? [] : ( is_array($grps = $this->getMembership($uid)) ? $grps : []));
    }
}


class AA_Permsystem_Reader extends AA_Permsystem {

    /** restrict user search just to specific RM slice(s) */
    private $rm_slices = null;

    /** userIdFormatMatches - is user id in correct format?
     *  we MUST use specific UIDs for every single Permission Type
     *  (it MUST be clear, which perm system is used just from the format of UID)
     */
    function userIdFormatMatches($uid): bool  {
        // Reader perms - long ID (32 hexa)
        return is_long_id($uid);
    }

    /** restrict user search just to specific RM slice(s)
     * @param string[] $rmslices
     */
    function restrictSlices(array $rmslices): void
    {
        $this->rm_slices = $rmslices;
    }

    /** AuthenticateReaderUsername function
     *  Search all Reader slices for $username and check if tha password is correct
     *  Returns ID of the user (item ID of the user in Reader slice, in this case)
     * @param        $username
     * @param        $password
     * @param string $code2fa
     * @return false|string
     */
    public function authenticateUsername($username, $password, $code2fa = ''): false|string
    {
        if ( !$username ) {
            return false;
        }

        $user_id   = AA_Reader::name2Id($username, $this->rm_slices);
        $user_info = AA_Reader::getReaderItemContent($user_id);

        if ( !$user_info->isEmpty() && AA_Perm::comparePwds($password, $pwdhash = $user_info->getValue(FIELDID_PASSWORD), true) ) {
            // Maintenance now - the username / pwd is correct
            if ($this->needsRehashPassword($pwdhash)) {
                $this->rehashPassword($user_id, $password);
            }

            $secret = $this->getSecret($user_id);
            if ($secret) {
                $ga = new PHPGangsta_GoogleAuthenticator();
                if (!$ga->verifyCode($secret, $code2fa, 2)) {        // 2 = 2*30sec clock tolerance
                    return false;
                }
            }

            // user id is the id of the item in the Reader Management slice
            return $user_id;
        }
        return false;       
    }

    /** The stored password hash of the reader - only of one authenticateUsername() would find by the
     *  username, so a reader moved out of the active bin or of the allowed slices has none */
    public function credentialStamp(string $uid): ?string
    {
        $user_info = AA_Reader::getReaderItemContent($uid);
        if ($user_info->isEmpty() || (AA_Reader::name2Id($user_info->getValue(FIELDID_USERNAME), $this->rm_slices) !== $uid)) {
            return null;
        }
        return ((string) $user_info->getValue(FIELDID_PASSWORD)) ?: null;
    }

    /** Do not call this function!!!
     *  Must be called only during authenticateUsername()
     *  Be sure, the user_id is from the right slice
     * @param string $user_id
     */
    private function getSecret($user_id): string
    {
        return strlen($user_id) ? (string)DB_AA::select1('secret', 'SELECT content.text AS secret FROM content', [['field_id', FIELDID_2FA_SECRET], ['item_id', $user_id, 'l']]) : '';
    }

    /** true, if the hash is in old format and needs to be updated with new hash */
    protected function needsRehashPassword($hash): bool {
        return password_needs_rehash($hash, PASSWORD_DEFAULT);
        // return ( ($hash{0} !== '$') OR (substr($hash,0,3)==='$1$') );
    }

    /** updates user password - should be called after successful authentication and if we needsRehashPassword() */
    protected function rehashPassword($user_id, $password): void
    {
        if ($user_id && $password) {
            AA_Log::write('PWD_REHASH', AA_Log::context($user_id));
            UpdateField($user_id, FIELDID_PASSWORD, new AA_Value(ParamImplode(['AA_PASSWD',$password])), ItemContent::FLAG_JUST_STORE); // we do not need to invalidate cache - from the outside it is the same
        }
    }

    /** isUsernameFree function
     *  Looks into reader management slices whether the reader name is not yet used.
     *   This function is used in perm_ldap and perm_sql in IsUsernameFree().
     * @param $username
     * @return bool
     */
    function isUsernameFree($username): bool {
        // search not only Active bin, but also Holding bin, Pending, ...
        return !(bool) AA_Reader::name2Id($username, null, AA_BIN_ALL);
    }

    /** true, if the Group can accept members by direct write - AddMember, .. (Reader group and ReaderSet are not writable, for example) */
    function isGroupWritable(): bool {
        return false;
    }


    public function findUsernames($pattern): array
    {
        return $this->_findUserPattern('%'. quote($pattern) .'%');
    }

    public function findUserByLogin($user_login): array {
        return $this->_findUserPattern(quote($user_login));
    }

    /** findUsernames function
     *  return list of RM users which matches the pattern
     * @param $pattern - already quoted!!!
     * @return array
     */
    private function _findUserPattern($pattern): array
    {
        $db = getDB();
        $db->query("SELECT content.text AS name, content.item_id AS id
                       FROM slice
                 INNER JOIN item ON slice.id = item.slice_id
                 INNER JOIN content ON item.id=content.item_id
                      WHERE slice.type = 'ReaderManagement'
                        AND content.field_id = '".FIELDID_USERNAME."'
                        AND content.text LIKE '%". quote($pattern) ."%'");
        $users = [];
        while ($db->next_record()) {
            $users[unpack_id($db->f('id'))] = ['name' => $db->f('name')];
        }
        freeDB($db);
        return $users;
    }

    public function findGroups($pattern): array {
        $prefix = _m('Reader Slice');
        $groups = [];
        foreach (DB_AA::select([], 'SELECT module.id,module.name FROM slice,module', [
            ['slice.type', 'ReaderManagement'],
            ['slice.id', 'module.id', 'j'],
            ['module.deleted', 1, '<'],
            ['module.name', "%$pattern", 'RLIKE'],
        ]) as $row) {
            $groups[unpack_id($row['id'])] = ['name' => "$prefix: ". $row['name']];
        }

        // the sets whose own name matches go first - the listing is cut after MAX_ENTRIES_SHOWN;
        // an empty pattern found every slice, so the sets of the found slices are all of them
        $sets = (((string) $pattern === '') ? [] : AA_Object::getNameArray('AA_Set', AA_Reader::getReaderSlices(), (string) $pattern))
            + AA_Object::getNameArray('AA_Set', array_keys($groups));
        $prefix = _m('Reader Set');
        foreach ($sets as $set_id => $name) {
            $groups[$set_id] = ['name' => "$prefix: $name"];
        }
        return $groups;
    }

    /** getGroup function
     *  @param $group_id
     *  @return false|array(uid, name, description) or false if not found
     */
    function getGroup($group_id): false|array
    {
        $ret = ['uid' => $group_id];
        if ( $this->_isGroupReader($group_id) ) {
            $ret['description'] = _m('Reader Slice');
        } elseif ( $this->_isGroupReaderSet($group_id) ) {
            $ret['description'] = _m('Reader Set');
        } else {
            return false;
        }
        if ($info =  $this->getIDsInfo($group_id)) {
            $ret['name'] = $info['name'];
            return $ret;
        }
        return false;
    }

    /** getIDsInfo function
     *
     * @param $uid
     *
     * @return false|array containing basic information on $id
     * or false if ID does not exist
     * array("mail => $mail", "name => $cn", "type => "User" : "Group"")
     */
    public function getIDsInfo($uid): false|array
    {
        if ( !$uid )                          { return false;  }
        if ( $this->_isGroupReader($uid) )    { return $this->_readerGroupIDsInfo($uid); }
        if ( $this->_isGroupReaderSet($uid) ) { return $this->_readerSetIDsInfo($uid); }
        if ( $this->_isUserReader($uid) )     { return $this->_readerIDsInfo($uid);  }
        return false;
    }

    /** _isUserReader, _isGroupReader, _isGroupReaderSetfunction
     * @param $user_id
     * @return bool
     */
    private function _isUserReader($user_id): bool { return is_long_id($user_id);  }
    private function _isGroupReader($group_id): bool { return (is_long_id($group_id) && AA_Slice::getModuleProperty($group_id,'type')==='ReaderManagement'); }
    private function _isGroupReaderSet($group_id) { return is_marked_by($group_id, 1); }

    /** GetReaderIDsInfo function
     *  returns basic information on user grabed from any Reader Management slice
     *
     * @param $user_id
     *
     * @return false|array
     */
    private function _readerIDsInfo($user_id): false|array
    {
        $user_info = AA_Reader::getReaderItemContent($user_id);
        if ($user_info->isEmpty()) {
            return false;
        }
        $res              = [];
        $res['id']        = $user_id;
        $res['name']      = $user_info->getValue(FIELDID_USERNAME);
        $res['mail']      = $user_info->getValue(FIELDID_EMAIL);
        $res['mails']     = [$res['mail']];
        $res['login']     = $user_info->getValue(FIELDID_USERNAME);
        $res['sn']        = '';
        $res['givenname'] = '';
        $res['type']      = 'Reader';
        return $res;
    }

    /** GetReaderGroupIDsInfo function
     *  returns basic information on user grabed from any Reader Management slice
     * @param $rm_id
     * @return array
     */
    private function _readerGroupIDsInfo($rm_id): array
    {
        $slice       = AA_Slice::getModule($rm_id);
        $res         = [];
        $res['type'] = 'ReaderGroup';
        $res['name'] = $slice->getProperty('name');
        return $res;
    }

    /** GetReaderSetIDsInfo function
     *
     * @param $set_id
     *
     * @return false|array
     */
    private function _readerSetIDsInfo($set_id): false|array
    {
        $set  = AA_Object::load($set_id, 'AA_Set');
        if ( !$set ) {
            return false;
        }
        $res         = [];
        $res['type'] = 'ReaderSet';
        $res['name'] = $set->getName();
        return $res;
    }

    function getGroupMembers($group_id): array {
        // @todo implement it
        return [];
    }

    /** getMembership function
     *  return array of group_ids, where id (group or user) is a member (=Reader Management slice) in which is the user member
     * @param $id
     * @return array
     */
    function getMembership($id, $flags=0): array {
        if (!$id) {
            return [];
        }
        $user_info = AA_Reader::getReaderItemContent($id);

        // a reader out of the active bin cannot log in, so a session he still has must not keep the role either
        if ($user_info->isEmpty() || !$user_info->isActive()) {
            return [];
        }

        $reader_slice_id = $user_info->getSliceID();
        $ret             = [$reader_slice_id];

        $restrict_zids   = new zids($id, 'l');
        // groups could be definned also by subset of readers - defined by AA_Set
        $set_ids         = AA_Object::querySet('AA_Set', new AA_Set([$reader_slice_id]));
        foreach( $set_ids as $set_id ) {
            $set  = AA_Object::load($set_id, 'AA_Set');
            if (!($set instanceof AA_Set)) {
                continue;
            }
            $zids = QueryZids([$reader_slice_id], $set->getConds(), '', 'ACTIVE', 0, $restrict_zids);

            // reader is in this reader set
            if (!$zids->isEmpty()) {
                $ret[] = $set->getId();
            }
        }

        // we use unpacked slice id as id of group for RM slices
        return $ret;
    }
}

class AA_Reader {
    /**
     * @param $field
     * @param $value
     * @param $slices
     * @param $bin
     */
    private static function _find($field, $value, $slices, $bin ): ?string
    {
        if (!is_array($slices)) {
            $slices  = self::getReaderSlices();
        }
        $aa_set = new AA_Set($slices, new AA_Condition($field, '==', $value), null, $bin);

        // get item id of current user
        return $aa_set->query()->longids(0);
    }

    /** name2Id function
     *  Tries to find item id for the username in the Reader slices
     *  You can search all users or just the active (default)
     *  BE CAREFUL with this - MAKE SURE YOU ARE SEARCHING RIGHT SLICES ONLY
     *
     * @param               $username
     * @param null|string[] $slices
     * @param               $bin
     */
    static function name2Id($username, ?array $slices=null, $bin=null ): ?string
    {
        return self::_find(FIELDID_USERNAME, $username, $slices, $bin );
    }

    /**
     * @param $email
     * @param null|string[] $slices
     * @param int|null $bin     AA_BIN_* bits; null = the active bin
     */
    static function email2Id($email, ?array $slices=null, $bin=null): ?string
    {
        return self::_find(FIELDID_EMAIL, $email, $slices, $bin);
    }

    /** getReaderSlices function
     *  Returns array of all - not deleted - Reader slices
     * @return string[]
     */
    public static function getReaderSlices(): array {
        return DB_AA::select('', 'SELECT LOWER(HEX(module.id)) AS unpackid FROM slice, module', [['slice.id', 'module.id', 'j'], ['slice.type', 'ReaderManagement'], ['module.deleted', 1, '<']]);
    }

    /** Fills content array for current logged user or specified user
     * @param $user_id
     * @return ItemContent
     */
    public static function getReaderItemContent($user_id): ItemContent {
        return new ItemContent(is_long_id($user_id) ? $user_id : false);
    }
}


