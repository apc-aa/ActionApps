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
 *
 */

namespace AA\IO;

use AA;
use AA\IO\Grabber\AbstractGrabber;
use AA\Later\BatchBudget;
use AA\Security\ViewSlices;
use AA\Util\ReportTrait;
use AA_Condition;
use AA_Content;
use AA_Field;
use AA_Item;
use AA_Module;
use AA_Perm;
use AA_Set;
use AA_Slice;
use AA_Transformation;
use AA_Transformation_CopyField;
use AA_Transformation_Replace;
use AA_Transformation_Setflag;
use AA_Value;
use Exception;
use ItemContent;
use UnexpectedValueException;
use zids;

/** Saver class - Used for filling items into AA
 * @param AbstractGrabber grabber          - provides source for item data
 * @param $transformations - defines, how the source item should be transformed
 *                            into destination item
 */
class Saver implements AA\Later\LaterInterface
{
    use ReportTrait {
        report as protected traitreport;
    }

    /** @var AbstractGrabber the object which delivers the data */
    protected $grabber;

    /** describes, what to do with data before storing
     *  @var AA_Transformation[]
     */
    protected $transformations;

    /** id of destination slice */
    protected $slice_id;

    /** store-policy - how to store - by_grabber | update | update_silent | update/insert | add | overwrite | insert_as_new | insert_new | insert | insert_if_new */
    protected string $store_mode;

    /** id-policy    - how to construct id - old | new | combined | none | row | item | ["<field_id.......1>",...] */
    protected string $id_mode;

    /** how to deal with errors LOG | STRICT */
    protected string $error_mode;

    /** [{aa-expression},..] - expression to validate the inserted item - if set, all rows must begin with '1' or contain just white characters for storing the item
     */
    private array $validate = [];

    /** [{aa-expression},..] - expression to compute - if set, all rows are evaluated (unaliased) - could be used with $fire=false to test inserted data  */
    private array $compute = [];

    /** key for compute array - probably like {id}, ...   */
    private ?string $compute_key = null;

    /** [key=>[aa-expression-result,..],..] - computed expressions (with computed keys) for all items */
    private array $compute_results = [];

    /** array of newly inserted ids (after run()) - the long ones */
    private array $_new_ids = [];

    /** array of ids of rewritten items (after run()) - the long ones */
    private array $_updated_ids = [];

    /** array of slice ids with rewritten items (after run()) - the long ones */
    private array $_updated_slices = [];

    /** the last run() took items until the grabber had no more */
    private bool $reached_end = false;

    /** an import run: see setImportMode() */
    private bool $import_mode = false;

    /** bins the key looks for a stored item in: see setKeyBins(); null = the active bin */
    private ?int $key_bins = null;

    /** @var array<string, string|list<string>> job parameters the validation sees as fields */
    private array $context = [];

    /** @var ?\Closure(string): string masks secrets in the data errors() and samples() show */
    private ?\Closure $redact = null;

    /** @var array{new: int, updated: int, same: int, skipped: int, errors: int} */
    private array $counts = self::NO_COUNTS;

    /** @var list<array{code: string, msg: string}> the first ERRORS_KEPT item errors */
    private array $errors = [];

    /** @var list<array<string, list<string>>> the first SAMPLES_KEPT items of an import dry run */
    private array $samples = [];

    /** @var list<array{source: array<string, string>, names: list<string>, result: ?array<string, list<string>>, why: string}>
     *  the first SAMPLES_KEPT items of an import dry run: see pairs() */
    private array $pairs = [];

    /** the item run() works on has a pair: the last of $pairs */
    private bool $paired = false;

    /** @var array<string, true> hashes of the keys an import met since clear_ids() */
    private array $keys_seen = [];

    /** items of an import whose key an item before them had */
    private int $collisions = 0;

    /** items of an import skipped since clear_ids() as their key came out empty */
    private int $empty_keys = 0;

    /** @var list<array<string, string>> the first EMPTY_KEYS_KEPT of them: the source values of their key */
    private array $empty_key_samples = [];

    /** an item of an import since clear_ids() had its key */
    private bool $keyed = false;

    /** @var array<string, list<string>> key field => the source fields its transformation reads */
    private array $key_reads = [];

    /** what the ids of the id mode ID_ROW come from: see setRowSeed() */
    private ?string $row_seed = null;
    private int $row_base = 0;

    /** the source field the id mode ID_ITEM reads the id of the item from: see setIdColumn() */
    private string $id_column = '';

    /** @var array<string, true> the item ids ID_ITEM met so far - in one step of an import, not across its steps */
    private array $item_ids = [];

    /** how an item the key finds is stored: see setUpdateMode() */
    private string $update_mode = 'update';

    /** stores without feeding and events: see setSilent() */
    private bool $silent = false;

    /** the context of ItemContent::storeItem() the log rows of the stores carry: see setStoreMark() */
    private string $store_mark = '';

    /** a preview shows the password fields: see setPasswords() */
    private bool $passwords = false;

    /** @var array<string, array<string, true>> slice id => AA_Field::passwordIds() of it */
    private array $password_ids = [];

    /** @var array<string, list<string>> slice id => its fields kept in the item table: see keepUnfilled() */
    private array $item_table_ids = [];

    /** the user of an import may set the date of posting: see setGivenPostDate() */
    private bool $given_post_date = false;

    /** @var array<string, true> source fields a preview masks: see setPasswordColumns() */
    private array $password_columns = [];

    /** id mode of a dry run of an import whose mapping has no key yet: every item is skipped */
    public const ID_NONE = 'none';

    /** id mode of an import without a key: every item is a new one, its id given by its place (setRowSeed()) */
    public const ID_ROW = 'row';

    /** id mode of an import keyed by the id of the item, in a column of the source (setIdColumn()) */
    public const ID_ITEM = 'item';

    /** how an item the key finds is stored (setUpdateMode()): as the store mode says, without the empty
     *  values, with the values added beside the stored ones, or the whole item anew */
    public const UPDATE_MODES = ['update', 'update_filled', 'add', 'overwrite'];

    /** storeItem() flags of setSilent(): no cache invalidation, feeding or events; the date of the last edit kept */
    private const SILENT_FLAGS = [false, false, false, false, true];

    private const NO_COUNTS = ['new' => 0, 'updated' => 0, 'same' => 0, 'skipped' => 0, 'errors' => 0];

    /** a preview shows a source field of such a name, not its value - a mapping may read a token to build
     *  the key; the name alone is no secret, and the pattern also catches session_date - but not the words that
     *  only begin like one: Author (of an AA export), authority, authentic(ity), credit, secretary */
    private const SECRET_NAME = '/pass|pwd|heslo|token|secret(?!ar)|auth(?!or(?!i[sz]))(?!entic(?!at))|cred(?!it)|cookie|session|jwt|bearer|(api|private|access).?key/i';

    private const POST_DATE = 'post_date.......';

    /** the author of an item as the item editor fills it - kept by an overwrite, as the posted_by of the item table */
    private const AUTHOR_FIELDS = ['created_by......', 'e_posted_by.....'];

    /** set by setItemID() and setSliceID(), never by the mapping */
    public const ID_FIELDS = ['id..............', 'unpacked_id.....', 'short_id........', 'slice_id........', 'u_slice_id......'];

    /** errors() and samples() keep this many - the rest is only counted */
    public const ERRORS_KEPT  = 20;
    public const SAMPLES_KEPT = 5;
    /** a sample shows at most this many fields, values per field, and characters per value */
    public const SAMPLE_FIELDS = 50;
    public const SAMPLE_VALUES = 10;
    public const SAMPLE_CHARS  = 200;
    /** a key value in an error message is cut to this many characters */
    public const KEY_CHARS = 40;
    /** emptyKeySamples() keeps this many, each with at most this many source fields */
    public const EMPTY_KEYS_KEPT  = 20;
    public const EMPTY_KEY_FIELDS = 5;
    /** a pair keeps the names of at most this many source fields */
    public const PAIR_NAMES = 500;

    /** the messages of errors() - never the validation output or the text of an exception, which
     *  may carry a key or a URL with one */
    private const ERROR_MESSAGES = [
        'EMPTY_KEY' => 'key field %s is empty',
        'VALIDATE'  => 'the item failed the validation',
        'COMPLETE'  => 'the item could not be completed for insert',
        'STORE'     => 'the item was not stored (failed, or a skipped duplicate)',
        'BAD_ID'    => 'the item id "%s" is not an id an item may have',
        'FOREIGN'   => 'the item %s belongs to another slice',
        'DUPLICATE_ID' => 'the item id "%s" is in an earlier row of the source too',
        'PASSWORD'  => 'the value of the password %s is not a password but the form AA passes one in inside (AA_PASSWD:...)',
    ];

    /** what AA_Inserter_Pwd takes as a password typed in a form or as its hash, not as the password itself */
    private const PASSWORD_FORMS = ['AA_PASSWD', 'AA_PASSWD_CRYPTED'];

    // protected $_messages = [];


    /** AA\IO\Saver function
     *
     * @param AbstractGrabber  $grabber
     * @param AA_Transformation[]             $transformations
     * @param string                          $slice_id
     * @param  string                         $store_mode  @see  Saver::$store_mode
     * @param  string                         $id_mode
     * @param  string                         $error_mode
     */
    public function __construct(AbstractGrabber $grabber, $transformations = null, $slice_id = null, string $store_mode = '', string $id_mode = '', string $error_mode = '')
    {
        $this->grabber         = $grabber;
        $this->transformations = is_array($transformations) ? $transformations : [];
        $this->slice_id        = $slice_id;
        $this->store_mode      = $store_mode ?: 'overwrite';
        $this->id_mode         = $id_mode ?: 'old';
        $this->error_mode      = $error_mode ?: 'LOG';
    }

    /** resets item / slice counters */
    public function clear_ids(): void
    {
        $this->_new_ids = [];
        $this->_updated_ids = [];
        $this->_updated_slices = [];
        $this->counts  = self::NO_COUNTS;
        $this->errors  = [];
        $this->samples = [];
        $this->pairs   = [];
        $this->keys_seen  = [];
        $this->collisions = 0;
        $this->empty_keys        = 0;
        $this->empty_key_samples = [];
        $this->keyed             = false;
    }

    /** An import run: an exception from prepare() is thrown, not swallowed - the import tells a
     *  transport failure from the rest; a dry run prints no report, item errors go to errors() only
     *  and samples() keeps examples; new and updated are told apart by the key lookup; an item the
     *  key finds whose mapped fields hold the values stored is not stored again (same); a store
     *  does not invalidate the page cache of the slice - the import does it once for its step; the date of posting
     *  the data give is stored only as setGivenPostDate() says. */
    public function setImportMode(bool $on = true): static
    {
        $this->import_mode = $on;
        return $this;
    }

    /** An import stores the date of posting its data give (storeItem() $flags[5]) - it backdates items, so only for
     *  whoever manages the feeding of the slice. Without it, or for a value that is no time, the field is left out:
     *  an item found keeps its date, a new one gets the time of the store - in a dry run as in the run. */
    public function setGivenPostDate(bool $on = true): static
    {
        $this->given_post_date = $on;
        return $this;
    }

    /** The id of the n-th item (from 0) run() takes in the id mode ID_ROW is string2id("$seed:" . ($base + n)).
     *  The same seed and base give the same ids, so a step run again - over a source that has not changed -
     *  finds the items it stored before and does not store them twice; $base is the place of the first item
     *  in the source, so the next step goes on with ids of its own. */
    public function setRowSeed(string $seed, int $base): static
    {
        $this->row_seed = $seed;
        $this->row_base = $base;
        return $this;
    }

    /** The source field (a column of a file) the id mode ID_ITEM reads the id of the item from - not a field
     *  of the slice, so the mapping does not carry it. */
    public function setIdColumn(string $column): static
    {
        $this->id_column = $column;
        return $this;
    }

    /** How an item the key finds is stored - one of UPDATE_MODES; '' = "update": in the store mode, as ever.
     *  "update_filled" leaves out the empty values, "add" adds the values the item does not have yet,
     *  "overwrite" clears the fields the item does not get - except the passwords and secrets, and the fields
     *  of the item table (its bin, dates, counts, author), which stay as they are unless the item gets them.
     *  The date and the author of the last edit change, as with any store. */
    public function setUpdateMode(string $mode): static
    {
        if (($mode !== '') && !in_array($mode, self::UPDATE_MODES, true)) {
            throw new \InvalidArgumentException("Unknown update mode: $mode");
        }
        $this->update_mode = ($mode === '') ? 'update' : $mode;
        return $this;
    }

    /** Stores without feeding the items on and without the events of a stored item (mails to the editors and
     *  readers, planned tasks, Mailman); the date and the author of the last edit stay. The computed fields
     *  are computed. For an import: it invalidates the page cache and keeps the readers' logins itself. */
    public function setSilent(bool $on = true): static
    {
        $this->silent = $on;
        return $this;
    }

    /** The user may map the passwords of readers (Mapping::forJob()): a preview shows the password fields of the
     *  slice and a source field named as one - their values masked, as the values of every source field copied
     *  into a password always are. Without it they are left out. */
    public function setPasswords(bool $on = true): static
    {
        $this->passwords = $on;
        return $this;
    }

    /** Source fields a preview shows masked: the columns the mapping copies into a password
     *  (Mapping::passwordColumns()) - also for a check of the source, which reads it without the mapping.
     *  @param list<string> $names */
    public function setPasswordColumns(array $names): static
    {
        $this->password_columns = array_fill_keys($names, true);
        return $this;
    }

    /** Marks each store with $mark - "kind:<32 hex id>", e.g. the import run - passed to storeItem() as its
     *  context, which ends in the ITEM_NEW / ITEM_UPD log row of the item; the store itself is the same.
     *  @throws \InvalidArgumentException another shape - the contexts storeItem() acts on ('feed') have none */
    public function setStoreMark(string $mark): static
    {
        if (preg_match('/^[a-z]+:[0-9a-f]{32}\z/', $mark) !== 1) {
            throw new \InvalidArgumentException('A store mark is kind:<32 hex id>');
        }
        $this->store_mark = $mark;
        return $this;
    }

    /** Bins (AA_BIN_* mask) the key of an incoming item looks for a stored item in - by default
     *  the active one only, so an item waiting in holding or expired would be inserted again. */
    public function setKeyBins(int $bins): static
    {
        if (($bins < 1) || ($bins > AA_BIN_ALL)) {
            throw new \InvalidArgumentException("Bins out of range: $bins");
        }
        $this->key_bins = $bins;
        return $this;
    }

    /** Job parameters (name => value or values) the validation expressions read as fields of the
     *  item - {index:name}. They are not stored with it. A parameter named as a field of the target
     *  slice is left out: the validation must check the value that is stored. */
    public function setContext(array $params): static
    {
        $this->context = $params;
        return $this;
    }

    /** Masks the secrets of the source (AA\Import\Context::redact()) in the values errors() and
     *  samples() show - before they are cut, when the whole secret is still there to be found. */
    public function setRedact(\Closure $redact): static
    {
        $this->redact = $redact;
        return $this;
    }

    /** The messages carry key values - data of the source: escape them (safe(), textContent in JS),
     *  never pass them through {…} or unalias.
     *  @return list<array{code: string, msg: string}> the first $max item errors since clear_ids() */
    public function errors(int $max = 20): array
    {
        return array_slice($this->errors, 0, max(0, $max));
    }

    /** Data of the source: escape it (safe(), textContent in JS), never pass it through {…} or unalias.
     *  @return list<array<string, list<string>>> the first $max items an import dry run would store
     *          (field => values), shortened; password fields left out */
    public function samples(int $max = 5): array
    {
        return array_slice($this->samples, 0, max(0, $max));
    }

    /** What the first items of an import dry run came from and what the mapping made of them - also
     *  of an item the import would skip or leave unchanged, so a dry run after the import still shows
     *  some. why: '' = it would be stored, SAME, SKIPPED, EMPTY_KEY, NO_KEY (the id mode ID_NONE) or the code of its error. The result
     *  is taken right after the transformations, as samples() shows an item; null = there is none.
     *  The source fields are left out and masked as in emptyKeySamples(), their values shortened; the
     *  names stay as the source has them, a name masking or shortening would change is left out; the
     *  job parameters are not shown. names: the names of the source fields but the job parameters, also
     *  of those source leaves out - to tell a column the source has from a typo, never to be shown.
     *  Data of the source: escape it, never pass it through {…} or unalias.
     *  @return list<array{source: array<string, string>, names: list<string>, result: ?array<string, list<string>>, why: string}> */
    public function pairs(int $max = 5): array
    {
        return array_slice($this->pairs, 0, max(0, $max));
    }

    /** skipped = the key lookup found an item the store mode does not update, or found none and it
     *  does not insert - or there is no key to look by (ID_NONE); same = an import found the item with the values it has (see setImportMode())
     *  @return array{new: int, updated: int, same: int, skipped: int, errors: int} items since clear_ids(), dry runs included */
    public function counts(): array
    {
        return $this->counts;
    }

    /** Items of an import since clear_ids() skipped as their key came out empty, counted in counts()
     *  as skipped too - a code of a territory the slice does not know is no error of the data, and an
     *  error would keep the stream from its version. Whether no item of a whole job had its key (a
     *  broken mapping) only the caller can tell: a job may span several Savers - see keyed(). */
    public function emptyKeys(): int
    {
        return $this->empty_keys;
    }

    /** Data of the source: escape it (safe(), textContent in JS), never pass it through {…} or unalias.
     *  @return list<array<string, string>> for the first $max emptyKeys(): the source fields the key
     *          is computed from => value, masked and shortened */
    public function emptyKeySamples(int $max = 20): array
    {
        return array_slice($this->empty_key_samples, 0, max(0, $max));
    }

    /** an item of an import since clear_ids() had every key field filled */
    public function keyed(): bool
    {
        return $this->keyed;
    }

    /** Items of an import since clear_ids() whose key fields hold the values of an item before
     *  them, so both may end in one item. A lower bound: values compare exactly (the key lookup in the
     *  slice may not), only items of this Saver are compared, and an earlier item counts even when it
     *  was skipped or failed. An item with an empty key field has no key. */
    public function collisions(): int
    {
        return $this->collisions;
    }

    /** run function
     * Now import all items to the slice
     *
     * The budget and the limit are checked before prepare() and before each item, so an item
     * taken is always processed to the end; reachedEnd() tells whether the grabber ran out.
     * The grabber's finish() follows every regular end, early stops included - not an exception
     * from the loop, a failed prepare() or a budget spent before prepare(). finish() does not
     * mean all was read: AARSS stores its newest-item mark there, so do not stop it early.
     *
     * @param  bool         $fire
     * @param ?BatchBudget  $budget its time; no further item is taken once spent() - null = no limit
     * @param  int          $limit  at most this many items taken from the grabber (stored or not); 0 = all
     *
     * @return int[] count of [changed,error] items
     */
    public function run(bool $fire = true, ?BatchBudget $budget = null, int $limit = 0): array
    {
        // the validation needs the slice of each item; the caller gets its own back
        $slice_id = AA::$slice_id;
        try {
            return $this->runItems($fire, $budget, $limit);
        } finally {
            AA::$slice_id = $slice_id;
        }
    }

    /** run() without restoring AA::$slice_id */
    private function runItems(bool $fire, ?BatchBudget $budget, int $limit): array
    {
        $this->reached_end = false;
        if ($budget?->spent()) {
            return [0, 0];
        }
        try {
            $this->grabber->prepare();    // maybe some initialization in grabber
        } catch (Exception $e) {
            if ($this->import_mode) {
                throw $e;
            }
            $this->message("grabber->prepare() Error: " . $e->getMessage());
            return [0,1];
        }

        // the old dry-run report; an import keeps errors() and samples() instead
        $report = !$fire && !$this->import_mode;

        // returns grabber prepared item of just parsed source structure, which have to be converted to item by transformations?
        $directfill = $this->grabber->isDirectfill();

        $ok_count = 0;
        $err_count = 0;
        $taken = 0;

        while (!$this->outOfBudget($budget, $limit, $taken)) {
            if (!($source_content4id = $this->grabber->getItem())) {
                $this->reached_end = true;
                break;
            }
            $taken++;
            $key_found = null;
            $key_desc  = '';
            // before the transformations: a direct-fill item is the source and they change it
            $this->paired  = false;
            $pair_source   = ($this->import_mode && !$fire && (count($this->pairs) < self::SAMPLES_KEPT)) ? $this->pairSource($source_content4id) : null;
            $pair_names    = ($pair_source === null) ? [] : $this->pairNames($source_content4id);
            if ($report) {
                $this->message("AA\IO\Saver->run(): grabbed item: ", 2);
                $this->message($source_content4id);
            }

            // check, if grabber returns already prepared item
            $content4id = $directfill ? $source_content4id : new ItemContent();
            if (!($content4id instanceof ItemContent)) {
                // storing needs ItemContent - a direct-fill grabber must hand it over
                throw new UnexpectedValueException('Grabber ' . $this->grabber::class . ' returned ' . $content4id::class . ' instead of ItemContent');
            }

            // if we want some Transformations, do them here
            $mapped   = [];
            $in_place = false;
            foreach ($this->transformations as $field_id => $transformation) {
                $field_content = $transformation->transform($field_id, $source_content4id);
                if (!($field_content instanceof AA_Value)) {
                    // true = done in the item itself (Recompute); false/null = no change or a missing parameter
                    $in_place = $in_place || ($field_content === true);
                    continue;
                }
                $field_content->removeDuplicates();
                $content4id->setAaValue($field_id, $field_content);
                $mapped[] = (string) $field_id;
            }

            if ($this->import_mode) {
                $this->dropUngivenPostDate($content4id, $mapped);
            }

            if ($pair_source !== null) {
                // the slice is set to the item only below; without it a protected field would show
                $this->pairs[] = ['source' => $pair_source, 'names' => $pair_names, 'result' => $this->sample($content4id, is_string($this->slice_id) ? $this->slice_id : null), 'why' => ''];
                $this->paired  = true;
            }

            $refused = $this->import_mode ? $this->checkPasswords($content4id, $mapped) : '';
            if ($refused !== '') {
                $err_count++;
                $this->itemError('PASSWORD', $taken, '', 'AA\IO\Saver->run(): a password in the form AA passes it in inside', $refused);
                continue;
            }

            // now the $content4id should be filled in both cases - directfill and indirect

            $id_mode = ($this->id_mode === 'by_grabber') ? $this->grabber->getIdMode() : $this->id_mode;
            $store_mode = ($this->store_mode === 'by_grabber') ? $this->grabber->getStoreMode() : $this->store_mode;

            if ($report) {
                $this->message("AA\IO\Saver->run(): id_mode: $id_mode, store_mode: $store_mode, transformed item: ", 2);
                $this->message($content4id, 2);
            }

            switch ($id_mode) {
                // Create new item id (always the same for item-slice pair)
                case 'combined':
                    $new_item_id = string2id($content4id->getItemID() . $this->slice_id);
                    break;

                    // Use id from source
                case 'old':
                    $new_item_id = $content4id->getItemID();
                    break;

                    // Generate completely new id
                    //default         :
                    //case 'new'      : $new_item_id = new_id();                 break;


                case '':
                case 'new':
                    $new_item_id = new_id();
                    break;

                    // nothing tells which item it is: it only shows what the source gives (pairs())
                case self::ID_NONE:
                    $this->tally('skipped', 'NO_KEY');
                    continue 2;

                case self::ID_ROW:
                    $new_item_id = $this->rowId($taken);
                    break;

                    // the id is exact: the item is found in any bin, the bins of the key do not apply - one in
                    // the Trash is updated and stays there (it could not be inserted again under its id anyway)
                case self::ID_ITEM:
                    $new_item_id = $this->itemIdOf($source_content4id);
                    // lower-cased by itemIdOf(), as AA stores ids
                    if (!is_long_id($new_item_id)) {
                        $err_count++;
                        $this->itemError('BAD_ID', $taken, '', 'AA\IO\Saver->run(): not an item id', $new_item_id);
                        continue 2;
                    }
                    // the second row would overwrite the first, or insert the item twice
                    if (isset($this->item_ids[$new_item_id])) {
                        $err_count++;
                        $this->itemError('DUPLICATE_ID', $taken, '', 'AA\IO\Saver->run(): the item id once more', $new_item_id);
                        continue 2;
                    }
                    $this->item_ids[$new_item_id] = true;
                    $slice = $this->itemSlice($new_item_id);
                    if (($slice !== null) && strcasecmp($slice, (string) $this->slice_id)) {
                        // storing would move the item of another slice here
                        $err_count++;
                        $this->itemError('FOREIGN', $taken, '', 'AA\IO\Saver->run(): an item of another slice', $new_item_id);
                        continue 2;
                    }
                    $key_found = ($slice !== null);
                    if (!str_contains($store_mode, $key_found ? 'update' : 'insert')) {
                        $this->tally('skipped', 'SKIPPED');
                        continue 2;
                    }
                    if (!$key_found && !is_packable_id($new_item_id)) {
                        $err_count++;
                        $this->itemError('BAD_ID', $taken, '', 'AA\IO\Saver->run(): an item id new_id() never gives', $new_item_id);
                        continue 2;
                    }
                    break;

                    // ["relation.......1","year............"]
                default:
                    // should be allowed just to slice admins (for security reasons)
                    if (($id_mode[0] === '[') && is_array($flds = json_decode($id_mode))) {
                        // this allows you to update item based on the key fields.
                        // if $id_mode is ["relation.......1","year............"], then saver searches the slice for the item matching the two fields.
                        // If found, then the item is updated
                        // If not found, the item is created, but only with fields if $content4id (not whole insert)
                        // update and insert_if_new restrict previous just for updates or inserts

                        $set = new AA_Set([$this->slice_id], null, null, $this->key_bins);
                        $key_desc = $this->import_mode ? $this->describeKey($content4id, $flds) : '';
                        foreach ($flds as $fld) {
                            $condval = $content4id->getValue($fld);
                            if (trim($condval) === '') {
                                if ($this->import_mode) {
                                    $this->skipEmptyKey($source_content4id, $fld);
                                    continue 3;
                                }
                                $err_count++;
                                $this->itemError('EMPTY_KEY', $taken, $key_desc, "AA\IO\Saver->run(): key condition empty for $fld", $fld);
                                continue 3; // another item
                            }

                            $set->addCondition(new AA_Condition($fld, '==', $content4id->getValue($fld)));
                        }
                        if ($this->import_mode) {
                            $this->noteKey($content4id, $flds);
                            $this->keyed = true;
                        }
                        $zids = $this->findByKey($set);
                        $key_found = !$zids->isEmpty();
                        if ($report) {
                            $this->message("AA\IO\Saver->run(): update/insert - condition:", 2);
                            $this->message($set, 2);
                            $this->message($zids, 2);
                        }
                        if (!$zids->isEmpty()) {
                            if (!str_contains($store_mode, 'update')) {
                                $this->tally('skipped', 'SKIPPED');
                                continue 2; // another item
                            }
                            $new_item_id = $zids->longids(0);
                        } else {
                            if (!str_contains($store_mode, 'insert')) {
                                $this->tally('skipped', 'SKIPPED');
                                continue 2; // another item
                            }
                            $new_item_id = new_id();
                        }
                        break;
                    }
                    $new_item_id = new_id();
            }

            // an item found is stored as the update mode says; a new one as ever
            $updating = ($key_found === true) && ($this->update_mode !== 'update');
            if ($updating) {
                $store_mode = $this->update_mode;
            }

            $old_item_id = $content4id->getItemID();

            // set the item to be received from remote node
            $content4id->setItemID($new_item_id);

            // @todo - move to translations
            if (!is_null($this->slice_id)) {
                // for AA\IO\AbstractGrabber\AbstractGrabber\Form we have the slice_id already filled
                $content4id->setSliceID($this->slice_id);
            }

            AA::$slice_id = $content4id->getSliceID();   // pass validator the current slice of added item for slice unique

            $item = ($this->compute || $this->validate) ? new AA_Item($content4id) : null;

            if ($this->validate && ($err_arr = $this->test_validate($this->context ? $this->withContext($content4id) : $item))) {
                $err_count++;
                $this->itemError('VALIDATE', $taken, $key_desc, "AA\IO\Saver->run(): validate failed: " . implode("\n", $err_arr));
                continue;
            }

            if ($store_mode === 'overwrite' || str_starts_with($store_mode, 'insert')) {
                // before complete4Insert() puts the defaults of an insert into the empty ones
                $filled = $updating ? $this->filledFields($content4id, $mapped) : [];
                if (!$content4id->complete4Insert($this->error_mode)) {
                    $err_count++;
                    $this->itemError('COMPLETE', $taken, $key_desc, "AA\IO\Saver->run(): complete4Insert failed: " . ItemContent::lastErrMsg());
                    continue;
                }
                if ($updating) {
                    $this->keepUnfilled($content4id, $mapped, $filled);
                    // storeItem('overwrite') would delete the passwords and rewrite the bin and counts: the
                    // completed fields are updated, the others stay as stored
                    $store_mode = 'update';
                }
            } elseif (!$content4id->validate4Update()) {
                // @todo do validation for updates
                $err_count++;
                $this->itemError('COMPLETE', $taken, $key_desc, "AA\IO\Saver->run(): validate4Update failed: " . ItemContent::lastErrMsg());
                continue;
            }

            // the password a reader has already is no change - storing it would only hash it anew (overwrite
            // stores the row as it is). Never in a dry run: its outcome would tell a guess from the password.
            $kept = $fire && $this->import_mode && $key_found && ($this->update_mode !== 'overwrite') && $this->dropSamePasswords($content4id, $mapped);

            // a repeated import reads mostly what is stored; storeItem() would rewrite it all the same.
            // A direct-fill item or one changed in place has no known set of fields - it is stored. An
            // import has neither today (Run refuses direct fill, Mapping offers no recompute): a safeguard.
            if ($this->import_mode && $key_found && !$directfill && !$in_place && !($updating && ($this->update_mode === 'overwrite')) && (($kept && ($mapped === [])) || $this->unchanged($content4id, $mapped, $store_mode))) {
                $this->tally('same', 'SAME');
                continue;
            }

            // outside an import, as ever: new only for 'insert'
            $is_new = ($this->import_mode && ($key_found !== null)) ? !$key_found : ($store_mode === 'insert');

            if ($this->compute) {
                is_null($this->compute_key)
                    ? $this->compute_results[] = $this->compute_arr($this->compute, $item)
                    : $this->compute_results[trim(AA::Un($this->compute_key, '', $item))] = $this->compute_arr($this->compute, $item);
            }

            $this->_updated_slices[$content4id->getOwnerId()] = true;

            if ($fire) {
                // stored by a step that died before it could count it: counted now, not stored twice
                $again = ($id_mode === self::ID_ROW) && $this->isStored($new_item_id);
                // id_mode - overwrite or insert_if_new
                // (the $new_item_id should not be changed by storeItem)
                $flags = $this->silent ? self::SILENT_FLAGS : ($this->import_mode ? [false] : []);     // invalidatecache, feed
                if ($this->import_mode) {
                    // the date of posting the data give is stored, not the time of the import (dropUngivenPostDate())
                    $flags = array_replace(array_pad($flags, 5, null), [5 => $this->given_post_date]);
                }
                if (!$again && !($new_item_id = $this->store($content4id, $store_mode, $flags, $this->store_mark))) {
                    // AA\IO\Saver->run(): storeItem failed or skiped duplicate:
                    $err_count++;
                    $this->itemError('STORE', $taken, $key_desc, 'AA\IO\Saver->run(): storeItem failed or skipped duplicate: ' . ItemContent::lastErrMsg());
                } else {
                    if ($this->silent && !$again) {
                        // storeItem() without events keeps what the request cached: the next item would read the
                        // state before this one - in its validation, its mapping and its computed fields
                        AA::Contentcache()->clear_soft();
                    }
                    // @todo better check of new ids
                    if ($is_new) {
                        $this->_new_ids[] = $new_item_id;
                    } else {
                        $this->_updated_ids[] = $new_item_id;
                    }
                    $this->counts[$is_new ? 'new' : 'updated']++;
                    $ok_count++;

                    // Update relation table to show where came from
                    if (!$again && $old_item_id && $new_item_id != $old_item_id) {
                        AddRelationFeed($new_item_id, $old_item_id, REL_FLAG_SOURCE);
                    }
                }
            } else {
                $ok_count++;
                $this->counts[$is_new ? 'new' : 'updated']++;
                if ($report) {
                    $this->message("AA\IO\Saver->run(): would be stored ID / content: " . ItemContent::lastErrMsg(), 2);
                    $this->message($new_item_id, 2);
                    $this->message($content4id);
                } elseif (count($this->samples) < self::SAMPLES_KEPT) {
                    $this->samples[] = $this->sample($content4id);
                }
            }
        } // while grabber->getItem()
        $this->grabber->finish();    // maybe some finalization in grabber

        // lastErrMsg() may hold values of the source
        $this->message("AA\IO\Saver->run(): finish - $ok_count OK, $err_count Err." . ($this->import_mode ? '' : ItemContent::lastErrMsg()));

        if ($report) {
            print($this->report());
        }
        return [$ok_count, $err_count];
    }

    /** true when the last run() took items until the grabber had none left. False after a stop at
     *  the budget or limit - even one hit at the last item, the grabber is not asked again - and
     *  after a failed prepare(). */
    public function reachedEnd(): bool
    {
        return $this->reached_end;
    }

    /** Records an item error: structured for errors(), outside an import as the report message.
     *  @param int    $item     the item's number in the run
     *  @param string $key_desc the key values of the item (describeKey())
     *  @param string ...$args  for the code's message - names from the definition */
    private function itemError(string $code, int $item, string $key_desc, string $report_message, string ...$args): void
    {
        $this->tally('errors', $code);
        if (count($this->errors) < self::ERRORS_KEPT) {
            $msg            = vsprintf(self::ERROR_MESSAGES[$code], array_map(fn(string $a): string => $this->clip($a, self::KEY_CHARS), $args));
            $this->errors[] = ['code' => $code, 'msg' => "Item $item" . ($key_desc === '' ? '' : " ($key_desc)") . ": $msg"];
        }
        if (!$this->import_mode) {
            $this->message(['err' => $report_message]);
        }
    }

    /** an item of an import skipped for its empty key, with what the key came from */
    private function skipEmptyKey(AA_Content $source, string $field): void
    {
        $this->tally('skipped', 'EMPTY_KEY');
        $this->empty_keys++;
        if (count($this->empty_key_samples) < self::EMPTY_KEYS_KEPT) {
            $this->empty_key_samples[] = $this->keySource($source, $field);
        }
    }

    /** counts the item run() works on under $count, and says $why in its pair (see pairs()) */
    private function tally(string $count, string $why): void
    {
        $this->counts[$count]++;
        if ($this->paired) {
            $this->pairs[array_key_last($this->pairs)]['why'] = $why;
        }
    }

    /** @return array<string, string> the source fields of a pair, named as the source names them => their
     *          first value, masked and shortened */
    private function pairSource(AA_Content $source): array
    {
        $slice  = is_string($this->slice_id) ? AA_Slice::getModule($this->slice_id) : null;
        $fields = [];
        foreach ($source->getContent() as $name => $values) {
            $name = (string) $name;
            // a name shown changed would make a wrong {index:…} of it - one clip() alters is left out
            if (!is_array($values) || $this->unshown($name, $slice) || ($this->clip($name, 255) !== $name)) {
                continue;
            }
            $fields[$name] = $this->shownValue($name, $source, self::SAMPLE_CHARS);
            if (count($fields) >= self::SAMPLE_FIELDS) {
                break;
            }
        }
        return $fields;
    }

    /** @return list<string> the names of the source fields but the job parameters, at most PAIR_NAMES; a name
     *          clip() would change is left out, as in pairSource() */
    private function pairNames(AA_Content $source): array
    {
        $names = [];
        foreach (array_keys($source->getContent()) as $name) {
            $name = (string) $name;
            if (!isset($this->context[$name]) && ($this->clip($name, 255) === $name)) {
                $names[] = $name;
                if (count($names) >= self::PAIR_NAMES) {
                    break;
                }
            }
        }
        return $names;
    }

    /** a source field no preview shows: a job parameter or a field hidden() */
    private function unshown(string $name, ?AA_Module $slice): bool
    {
        return isset($this->context[$name]) || $this->hidden($name, $slice);
    }

    /** the first value of source field $name for a preview: masked and cut, *** for a name like a secret's
     *  and for a password (an empty one stays empty - it may be the cause of an empty key) */
    private function shownValue(string $name, AA_Content $source, int $chars): string
    {
        $value = (string) $source->getValue($name);
        if ((preg_match(self::SECRET_NAME, $name) || $this->isPasswordSource($name)) && (trim($value) !== '')) {
            return '***';
        }
        return $this->clip($value, $chars);
    }

    /** a source field copied into a password field of the target slice, or named as one */
    private function isPasswordSource(string $name): bool
    {
        return isset($this->password_columns[$name]) || isset($this->targetPasswordIds()[$name]);
    }

    /** @return array<string, true> AA_Field::passwordIds() of the slice the items go to */
    private function targetPasswordIds(): array
    {
        return $this->passwordIdsOf(is_string($this->slice_id) ? AA_Slice::getModule($this->slice_id) : null);
    }

    /** @return array<string, true> AA_Field::passwordIds() of $slice */
    private function passwordIdsOf(?AA_Module $slice): array
    {
        if (!($slice instanceof AA_Slice)) {
            return [];
        }
        return $this->password_ids[(string) $slice->getId()] ??= AA_Field::passwordIds($slice->getFields());
    }

    /**
     * The password fields $mapped fills, as AA_Inserter_Pwd::execute() reads them. A value in the form a form
     * or a login passes a password in inside is the field returned: "AA_PASSWD_CRYPTED:x" would store x as the
     * hash - the data must give the password itself. That is passed on as the form passes a new one, so the
     * inserter hashes it whole - a colon in it too - and fills the copy of the password. One without a value
     * is left out: an empty value would be hashed as the password, the stored one stays.
     * @param list<string> $mapped the fields the transformations set; a password left out is left out here too
     * @return string the field refused, '' = none
     */
    private function checkPasswords(ItemContent $content, array &$mapped): string
    {
        $ids = $this->targetPasswordIds();
        foreach (array_intersect($mapped, array_keys($ids)) as $field_id) {
            $values = array_map('strval', $content->getValuesArray($field_id));
            foreach ($values as $value) {
                if (in_array(ParamExplode($value)[0], self::PASSWORD_FORMS, true)) {
                    return $field_id;
                }
            }
            if (trim(implode('', $values)) === '') {
                unset($content[$field_id]);
                $mapped = array_values(array_diff($mapped, [$field_id]));
                continue;
            }
            $content->setAaValue($field_id, new AA_Value(array_map(static fn(string $v): string => ParamImplode(['AA_PASSWD', $v]), $values), $content->getAaValue($field_id)->getFlag()));
        }
        return '';
    }

    /**
     * The fields of the source item the transformation of key field $field reads, those the job
     * does not give: which of them gave the empty key cannot be told without evaluating the
     * expression piece by piece. A name that looks like a secret's shows *** for its value - the
     * expression may read a token to build the key.
     * @return array<string, string> field => its first value, masked and shortened
     */
    private function keySource(AA_Content $source, string $field): array
    {
        $this->key_reads[$field] ??= $this->keyReads($field);
        $content = $source->getContent();
        $slice   = is_string($this->slice_id) ? AA_Slice::getModule($this->slice_id) : null;
        $sample  = [];
        foreach ($this->key_reads[$field] as $name) {
            if (!array_key_exists($name, $content) || $this->unshown($name, $slice)) {
                continue;
            }
            // a blank key field beside the fields the expression names would only repeat that the key is empty
            if (($name === $field) && (count($this->key_reads[$field]) > 1) && (trim((string) $source->getValue($name)) === '')) {
                continue;
            }
            $sample[$this->clip($name, 32)] = $this->shownValue($name, $source, self::SAMPLE_CHARS);
            if (count($sample) >= self::EMPTY_KEY_FIELDS) {
                break;
            }
        }
        return $sample;
    }

    /**
     * The source fields the transformation of key field $field names the way AA reads a field of
     * the item: field2copy of copyfield, {index:name} or {index:name:…} (a colon in the name as #:) and {name} in its other
     * texts (a name may hold spaces); the key field itself always, except for copyfield.
     * @return list<string>
     */
    private function keyReads(string $field): array
    {
        $t13n = $this->transformations[$field] ?? null;
        if ($t13n === null) {
            return [$field];
        }
        if ($t13n instanceof AA_Transformation_CopyField) {
            return [(string) $t13n->field2copy];
        }
        if (($t13n instanceof AA_Transformation_Replace) || ($t13n instanceof AA_Transformation_Setflag)) {
            // they change the value the field already has
            return [$field];
        }
        // first the field itself: translate, regexpreplace or addvalue start from the value it has
        $names = [$field];
        foreach (get_object_vars($t13n) as $text) {
            // a colon in a name of {index:…} is written #:
            if (is_string($text) && preg_match_all('/\{(?:index:((?:#:|[^:{}])+)[:}]|([^:{}]+)\})/u', $text, $m)) {
                $names = [...$names, ...array_filter([...str_replace('#:', ':', $m[1]), ...$m[2]], static fn(string $name): bool => $name !== '')];
            }
        }
        return array_values(array_unique($names));
    }

    /** counts a key met before; a hash, so a long job keeps no source data */
    private function noteKey(ItemContent $content, array $fields): void
    {
        $hash = sha1(serialize(array_map(static fn($fld): string => (string) $content->getValue($fld), $fields)), true);
        $this->collisions += isset($this->keys_seen[$hash]) ? 1 : 0;
        $this->keys_seen[$hash] = true;
    }

    /** "field=value, ..." of the key fields, each value shortened */
    private function describeKey(ItemContent $content, array $fields): string
    {
        return implode(', ', array_map(
            fn($fld): string => $this->clip((string) $fld, self::KEY_CHARS) . '=' . $this->clip((string) $content->getValue($fld), self::KEY_CHARS),
            $fields,
        ));
    }

    /** data of the source as shorten() gives it, its secrets masked first */
    private function clip(string $text, int $chars): string
    {
        return self::shorten($this->redact ? ($this->redact)($text) : $text, $chars);
    }

    /** valid UTF-8 without control characters, at most $chars characters */
    private static function shorten(string $text, int $chars): string
    {
        return mb_substr((string) preg_replace('/\p{Cc}/u', ' ', mb_scrub($text, 'UTF-8')), 0, $chars);
    }

    /** the item the validation sees: a copy with the job parameters, so they are never stored */
    private function withContext(ItemContent $content): AA_Item
    {
        $slice = AA_Slice::getModule($content->getSliceID());
        $copy  = clone $content;
        foreach ($this->context as $name => $value) {
            if ($slice?->getField((string) $name) === null) {
                // the flag given, AA_Value does not look into the value (an empty array has no [0])
                $copy->setAaValue($name, new AA_Value($value, 0));
            }
        }
        return new AA_Item($copy);
    }

    /** @param ?string $slice_id the slice whose protected fields are left out; null = the item's
     *  @return array<string, list<string>> the item's fields, shortened for a preview */
    private function sample(ItemContent $content, ?string $slice_id = null): array
    {
        $slice  = AA_Slice::getModule($slice_id ?? $content->getSliceID());
        $sample = [];
        foreach ($content->getContent() as $field_id => $values) {
            $field_id = (string) $field_id;
            if (!is_array($values) || $this->hidden($field_id, $slice)) {
                continue;
            }
            $password = isset($this->passwordIdsOf($slice)[$field_id]);
            $sample[self::shorten($field_id, 32)] = array_map(
                function ($v) use ($password): string {
                    $text = (string) (is_array($v) ? ($v['value'] ?? '') : $v);
                    return $password ? ((trim($text) === '') ? '' : '***') : $this->clip($text, self::SAMPLE_CHARS);
                },
                array_slice(array_values($values), 0, self::SAMPLE_VALUES),
            );
            if (count($sample) >= self::SAMPLE_FIELDS) {
                break;
            }
        }
        return $sample;
    }

    /** Packed ids are binary (their unpacked twins are there); protected fields are no preview - the
     *  list covers a password the slice has no field for -, but a password field to the user who may map
     *  one (setPasswords()): shown masked. */
    private function hidden(string $field_id, ?AA_Module $slice): bool
    {
        if ($this->passwords && isset($this->passwordIdsOf($slice)[$field_id])) {
            return false;
        }
        return in_array($field_id, ['id..............', 'slice_id........', 'password........'], true)
            || (($slice instanceof AA_Slice) && ($slice->getField($field_id)?->isProtected() ?? false));
    }

    private function outOfBudget(?BatchBudget $budget, int $limit, int $taken): bool
    {
        return (($limit > 0) && ($taken >= $limit)) || ($budget?->spent() ?? false);
    }

    /** Whether storing $content in $mode would leave its stored item as it is. "update_filled" compares only
     *  the fields with a value; "add" leaves out of $content the values the item has already - storeItem()
     *  would store them twice - and is unchanged when none is left.
     *  @param list<string> $fields the fields the transformations set */
    private function unchanged(ItemContent $content, array $fields, string $mode): bool
    {
        if ($mode === 'add') {
            return !$this->onlyNewValues($content, $fields);
        }
        if ($mode === 'update_filled') {
            $filled = $this->filledFields($content, $fields);
            // nothing to write: storeItem() would only change the date of the edit
            return ($filled === []) ? ($fields !== []) : $this->sameAsStored($content, $filled);
        }
        return $this->sameAsStored($content, $fields);
    }

    /**
     * Leaves out of $content and $mapped each password of a reader (AA_Field::passwordIds()) the stored item holds
     * the hash of - the same password, as a login verifies it. The hash never equals the password itself.
     * @param list<string> $mapped the fields the transformations set
     * @return bool one was left out
     */
    private function dropSamePasswords(ItemContent $content, array &$mapped): bool
    {
        $ids = array_values(array_intersect($mapped, array_keys($this->passwordIdsOf(AA_Slice::getModule($content->getSliceID())))));
        if ($ids === []) {
            return false;
        }
        $stored  = $this->storedContent($content->getItemID(), $ids);
        $dropped = false;
        foreach ($ids as $field_id) {
            $hash   = (string) ($stored->getValuesArray($field_id)[0] ?? '');
            $values = $content->getValuesArray($field_id);
            // checkPasswords() passed it on as a form passes a new password
            $parts  = (count($values) === 1) ? ParamExplode((string) $values[0]) : [];
            if (($hash !== '') && (($parts[0] ?? '') === 'AA_PASSWD') && AA_Perm::comparePwds((string) ($parts[1] ?? ''), $hash)) {
                unset($content[$field_id]);
                $mapped  = array_values(array_diff($mapped, [$field_id]));
                $dropped = true;
            }
        }
        return $dropped;
    }

    /** Leaves in $content only the values of $fields its stored item does not have - an empty one adds nothing; a
     *  field left with none is removed.
     *  @param list<string> $fields  @return bool a value is left */
    private function onlyNewValues(ItemContent $content, array $fields): bool
    {
        $fields    = array_values(array_diff($fields, self::ID_FIELDS));
        $stored    = $fields ? $this->storedContent($content->getItemID(), $fields) : null;
        $passwords = $this->passwordIdsOf(AA_Slice::getModule($content->getSliceID()));
        $left      = false;
        foreach ($fields as $field_id) {
            $had   = array_map('strval', $stored?->getValuesArray($field_id) ?? []);
            if (isset($passwords[$field_id]) && ($had !== [])) {
                // a reader has one password: the stored hash never equals the password, it would be added beside it
                unset($content[$field_id]);
                continue;
            }
            $value = $content->getAaValue($field_id);
            $new   = array_values(array_filter($value->getValues(), static fn($v): bool => (trim((string) $v) !== '') && !in_array((string) $v, $had, true)));
            if ($new === []) {
                unset($content[$field_id]);
                continue;
            }
            $content->setAaValue($field_id, new AA_Value($new, $value->getFlag()));
            $left = true;
        }
        return $left;
    }

    /** An item overwritten keeps what the import does not fill and the user would not mean to clear: the
     *  fields of the item table (bin, dates, counts, author), the author's name and e-mail (AUTHOR_FIELDS) and
     *  the passwords and secrets, as stored - they are left out of $content, which storeItem('update') then
     *  writes. A field of the item table or of the author gets only a value the import has: an empty cell
     *  would publish an item from Holding.
     *  @param list<string> $mapped the fields the transformations set
     *  @param list<string> $filled those of them with a value (filledFields()) */
    private function keepUnfilled(ItemContent $content, array $mapped, array $filled): void
    {
        $slice = AA_Slice::getModule($content->getSliceID());
        if (!($slice instanceof AA_Slice)) {
            return;
        }
        $item_table = $this->item_table_ids[(string) $slice->getId()] ??= array_values(array_map(
            static fn(AA_Field $f): string => (string) $f->getId(),
            array_filter(iterator_to_array($slice->getFields()), static fn(AA_Field $f): bool => $f->storageTable() === 'item'),
        ));
        $keep = [...array_diff(array_keys($slice->protectedFieldIds()), $mapped), ...array_diff([...$item_table, ...self::AUTHOR_FIELDS], $filled)];
        foreach (array_diff($keep, self::ID_FIELDS) as $field_id) {
            unset($content[$field_id]);
        }
    }

    /** Leaves the date of posting out of $content and $mapped unless the user may set it and it is a time - a
     *  positive number, as the field stores it: the item found keeps its date, a new one gets that of the store.
     *  @param list<string> $mapped the fields the transformations set */
    private function dropUngivenPostDate(ItemContent $content, array &$mapped): void
    {
        if (!in_array(self::POST_DATE, $mapped, true)) {
            return;
        }
        $value = trim((string) $content->getValue(self::POST_DATE));
        if ($this->given_post_date && is_numeric($value) && ((int) $value > 0)) {
            return;
        }
        unset($content[self::POST_DATE]);
        $mapped = array_values(array_diff($mapped, [self::POST_DATE]));
    }

    /** @param list<string> $fields  @return list<string> those of $fields $content has a value in - as removeEmptyFields() tells it */
    private function filledFields(ItemContent $content, array $fields): array
    {
        return array_values(array_filter($fields, static fn(string $f): bool => implode('', array_map(trim(...), array_map('strval', $content->getValuesArray($f)))) !== ''));
    }

    /** The mapped fields of $content hold, value by value as text, what its stored item holds, and the
     *  HTML flag of a value kept in the text column - GetItemContent() marks a number or an item table
     *  field as HTML whatever was stored. Another form of the same value ("9.40" for "9.4", 9.4 in a
     *  number column, which keeps 9) counts as a change: it only costs a store.
     *  @param list<string> $fields the fields the transformations set */
    private function sameAsStored(ItemContent $content, array $fields): bool
    {
        $fields = array_values(array_diff($fields, self::ID_FIELDS));
        if (!$fields) {
            return false;
        }
        $stored = $this->storedContent($content->getItemID(), $fields);
        $texts  = static fn(array $values): array => array_map(static fn($v): string => (string) $v, $values);
        foreach ($fields as $field_id) {
            if ($texts($content->getValuesArray($field_id)) !== $texts($stored->getValuesArray($field_id))) {
                return false;
            }
            $kept = $stored->getAaValue($field_id)->getFlag();
            if (($kept & FLAG_TEXT_STORED) && (($content->getAaValue($field_id)->getFlag() ^ $kept) & FLAG_HTML)) {
                return false;
            }
        }
        return true;
    }

    /** $fields of the stored item $id. The reading password of the slice is ignored: the item is only
     *  compared, never shown, and a value it hid would look changed.
     *  @param list<string> $fields */
    protected function storedContent(string $id, array $fields): AA_Content
    {
        $content = new ItemContent();
        $content->setByItemID($id, true, $fields);
        return $content;
    }

    /** The item the key fields of an incoming item point to - at most one
     *  @param AA_Set $set the destination slice with one == condition per key field
     */
    protected function findByKey(AA_Set $set): zids
    {
        return $set->query(null, 1);
    }

    /** the id of the $taken-th item of run() (from 1) in the id mode ID_ROW */
    private function rowId(int $taken): string
    {
        if ($this->row_seed === null) {
            // a random id would store the items of a step run again twice
            throw new \LogicException('Saver: the id mode row needs setRowSeed()');
        }
        return string2id($this->row_seed . ':' . ($this->row_base + $taken - 1));
    }

    /** the id of the item in the id column of a source item - Excel or a hand may change its case or pad it */
    private function itemIdOf(AA_Content $source): string
    {
        if ($this->id_column === '') {
            throw new \LogicException('Saver: the id mode item needs setIdColumn()');
        }
        return strtolower(trim((string) $source->getValue($this->id_column)));
    }

    /** the slice of the stored item $id, in any bin; null = there is no such item */
    protected function itemSlice(string $id): ?string
    {
        $slices = ViewSlices::itemSlicesFromDb('l', [$id]);
        return $slices ? (string) reset($slices) : null;
    }

    /** whether an item of id $id is stored - in any slice: an id of ID_ROW belongs to its run alone */
    protected function isStored(string $id): bool
    {
        return itemIsDuplicate($id);
    }

    /** Stores the item
     *  @param array $flags passed to ItemContent::storeItem()
     *  @param string $context passed to ItemContent::storeItem() - setStoreMark()
     *  @return string|false the id of the stored item, false when nothing was stored
     */
    protected function store(ItemContent $content, string $mode, array $flags = [], string $context = ''): string|false
    {
        return $content->storeItem($mode, $flags, $context);
    }

    /** Checks if the item is valid based on custom validate string
     * @param  AA_Item|null  $item
     * @return array array of error strings (empty array [] on success
     */
    protected function test_validate(?AA_Item $item): array
    {
        $err_array    = [];
        $unaliased = $this->compute_arr($this->validate, $item);
        foreach ($unaliased as $validate_str) {
            $array        = preg_split("/\R/", $validate_str);
            foreach ($array as $row) {
                $row = trim($row);
                // not a truthy test: a bare "0" would pass, and {ifeq:…:1:0} with it
                if ($row !== '' && $row[0] !== '1') {
                    $err_array[] = $row;
                }
            }
        }
        return $err_array;
    }

    /** unalias all the strings in the array - used in validate and compute */
    private function compute_arr(array $arr, ?AA_Item $item): array
    {
        return array_map(static fn($exp) => trim(AA::Un($exp, '', $item)), $arr);
    }

    /** Returns array of long new saved ids */
    public function newIds(): array
    {
        return $this->_new_ids;
    }

    /** Returns array of long updated ids */
    public function updatedIds(): array
    {
        return $this->_updated_ids;
    }

    public function changedIds(): array
    {
        return array_merge($this->_new_ids, $this->_updated_ids);
    }

    public function changedModules(): array
    {
        return array_keys($this->_updated_slices);
    }

    /** special function called from AA\Later\Toexecute class - used for queued tasks (ran form cron)
     *  You can use $toexecute->later($saver, array(), 'feed_external') instead
     *  of calling $saver->run() - the saving will be planed for future
     *  @param array $params - numeric array of additional parameters for the execution passed in time of call
     *  @return string - message about execution to be logged
     *  @see \AA\Later\LaterInterface
     */
    public function toexecutelater($params = []): string
    {
        $ret = $this->run();
        return "OK: $ret[0], Err: $ret[1]";
    }

    /** overrides the report from the trait - we are adding the Grabber report as well
     * @param int    $verbosity
     * @param string $type
     * @return string - messages in table
     */
    public function report(int $verbosity = 1, string $type = 'html'): string
    {
        return $this->traitreport($verbosity, $type) . $this->grabber->report($verbosity, $type);
    }

    /** loads all the data based on grabber setting and return it */
    public function getSources(): array
    {
        return $this->grabber->getSources();
    }

    /**
     * @param string $validate
     * {aa-expression} - expression to validate the inserted item - every non-empty row of the output must
     * begin with '1' for storing the item; anything else, "0" included, is an error of the item
     */
    public function addValidate(string $validate): static
    {
        $this->validate[] = $validate;
        return $this;
    }

    /**
     * @param  array        $texts
     * @param  string|null  $key
     *
     * @return Saver
     */
    public function setCompute(array $texts, ?string $key = null): static
    {
        $this->compute     = $texts;
        $this->compute_key = $key;
        return $this;
    }

    /** Returns result of computes */
    public function getComputeResults(): array
    {
        return $this->compute_results;
    }
}
