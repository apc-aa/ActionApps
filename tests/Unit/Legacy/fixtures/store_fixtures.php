<?php

/**
 * Stand-ins for the item-store characterization test (ItemStoreFieldsTest).
 *
 * The inserter chain (AA_Inserter → StoreToContent → Cvarset → getDB()) is exercised
 * for real; only the three seams that would touch a database are replaced:
 *  - RecordingDb    the DB_PDO handle - records every statement, keeps an in-memory
 *                   `content` table the statements are applied to, answers other
 *                   SELECTs from a scripted callback, never connects
 *  - FakeFields     AA_Fields backed by an in-memory id => AA_Field map
 *  - FakeSlice      AA_Slice registered in AA_Module's module cache, so
 *                   AA_Slice::getModule() (used by AA_Field_Writer) finds it
 *  - FakePermsystem a perm backend for the login tests, under the real AA_Perm facade
 *
 * The real include/locsess.php is loaded here on purpose (the test file defines the
 * config constants it needs first): its getDB()/freeDB() serve handles from
 * $GLOBALS['spareDBs'], which the test prefills with RecordingDb objects. Loading it
 * before anything else also keeps the getDB() stub of the transaction tests from
 * being declared in a process where the real one arrives later.
 */

declare(strict_types=1);

namespace Tests\Unit\Legacy\Fixtures;

use AA\IO\DB\DB_PDO;
use AA_Field;
use AA_Fields;
use AA_Module;
use AA_Perm;
use AA_Permsystem;
use AA_Slice;

require_once __DIR__ . '/../../../../include/locsess.php';

final class RecordingDb extends DB_PDO
{
    /** `content` columns as the in-memory table names them */
    private const COLUMN_NAMES = ['item_id' => 'item', 'field_id' => 'field'];

    /** @var string[] every statement, in order, across all handles */
    public static array $log = [];
    /** @var int[] spl_object_id of the handle that ran the statement at the same index */
    public static array $handles = [];
    /**
     * The `content` table as the statements so far would have left it - a list of
     * rows [item, field, number, text, flag], in insertion order. INSERT/DELETE on
     * `content` are applied to it and the inserters' own look-ups on it are answered
     * from it, so a store behaves exactly as against a real, initially empty table.
     */
    public static array $content = [];
    /** @var null|callable(string): array  rows for SELECTs on OTHER tables (constant, item, ...) and for SHOW statements */
    public static $answer = null;
    /** a statement starting with this string throws - simulates a failing write mid-transaction
     *  (with halting off it returns false instead) */
    public static ?string $fail_on = null;
    /** the error text of the $fail_on statement - a server message, like a lock wait timeout */
    public static ?string $fail_error = null;
    /** @var null|callable(string): ?string  the server error of a statement, null when it passes */
    public static $fail_if = null;
    /** a statement starting with this string returns false - what DB_PDO does on a handle that only reports errors */
    public static ?string $refuse_on = null;
    /** @var array<string, array> table => columns as DB_PDO::metadata() lists them (name, type) */
    public static array $metadata = [];
    /** @var null|callable(string): int  affected rows of the last statement - 1 when not set */
    public static $affected = null;

    private array $rows = [];
    private int $pos    = 0;

    public function __construct()
    {
        parent::__construct(['type' => 'db_pdo:sqlite', 'database' => ':memory:']);
    }

    public static function reset(): void
    {
        self::$log     = [];
        self::$handles = [];
        self::$content  = [];
        self::$snapshot = [];
        self::$answer   = null;
        self::$fail_on  = null;
        self::$fail_error = null;
        self::$fail_if  = null;
        self::$refuse_on = null;
        self::$metadata = [];
        self::$affected = null;
    }

    /** number of statements of one kind sent so far */
    public static function count(string $verb): int
    {
        return count(array_filter(self::$log, static fn($s) => str_starts_with($s, $verb)));
    }

    public function query($Query_String): bool
    {
        if (($error = self::failure($Query_String)) !== null) {
            throw new \RuntimeException($error);
        }
        if (self::$refuse_on !== null && str_starts_with($Query_String, self::$refuse_on)) {
            return false;
        }
        self::$log[]     = $Query_String;
        self::$handles[] = spl_object_id($this);
        $this->pos       = 0;
        $this->Record    = [];
        $this->rows      = self::applyToContent($Query_String)
            ?? ((self::$answer && preg_match('/^(SELECT|SHOW)\s/', $Query_String)) ? (self::$answer)($Query_String) : []);
        return true;
    }

    /** the simulated server error of the statement ($fail_on, $fail_if), null when it passes */
    private static function failure(string $sql): ?string
    {
        if (self::$fail_on !== null && str_starts_with($sql, self::$fail_on)) {
            return self::$fail_error ?? ('RecordingDb: simulated failure of ' . self::$fail_on);
        }
        return (self::$fail_if !== null) ? (self::$fail_if)($sql) : null;
    }

    /** query() with a failure or refusal as its text, the way DB_PDO::tryQuery() answers */
    public function tryQuery(string $sql): string
    {
        try {
            return $this->query($sql) ? '' : 'refused';
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
    }

    /** Applies a `content` statement to the table; null when the statement is about another table. */
    private static function applyToContent(string $sql): ?array
    {
        if (($inserted = self::parseInsert($sql, 'content')) !== null) {
            foreach ($inserted as $values) {
                $row = ['item' => null, 'field' => null, 'number' => null, 'text' => null, 'flag' => null];
                foreach ($values as $col => $val) {
                    $row[self::COLUMN_NAMES[$col] ?? $col] = $val;
                }
                self::$content[] = $row;
            }
            return [];
        }
        if (preg_match('/^DELETE FROM `content`\s+WHERE (.*)$/s', $sql, $m)) {
            $cond = self::conditions($m[1]);
            self::$content = array_values(array_filter(self::$content, static fn($row) => !self::matches($row, $cond)));
            return [];
        }
        if (preg_match('/^SELECT item_id FROM "content" WHERE (.*) LIMIT/s', $sql, $m)) {
            $cond = self::conditions($m[1]);
            $hits = array_filter(self::$content, static fn($row) => self::matches($row, $cond));
            return $hits ? [['item_id' => reset($hits)['item']]] : [];
        }
        return null;
    }

    /** Rows the INSERTs so far sent into $table, each [column => value as decode() gives it]. */
    public static function inserts(string $table): array
    {
        $rows = [];
        foreach (self::$log as $sql) {
            array_push($rows, ...(self::parseInsert($sql, $table) ?? []));
        }
        return $rows;
    }

    /** The rows of an INSERT into $table; null when the statement is anything else. */
    private static function parseInsert(string $sql, string $table): ?array
    {
        if (!preg_match('/^INSERT INTO `' . preg_quote($table, '/') . '` \((.*?)\) VALUES (.*)$/s', $sql, $m)) {
            return null;
        }
        $cols = explode('`,`', trim($m[1], '`'));
        preg_match_all('/\((?:[^()\']|\'(?:[^\'\\\\]|\\\\.)*\')*\)/', $m[2], $tuples);
        $rows = [];
        foreach ($tuples[0] as $tuple) {
            preg_match_all('/\'(?:[^\'\\\\]|\\\\.)*\'|NULL|DEFAULT|0x[0-9a-fA-F]+|-?\d+(?:\.\d+)?/', $tuple, $vals);
            // DEFAULT = the column left out of this row
            $rows[] = array_map(self::decode(...), array_filter(array_combine($cols, $vals[0]), static fn($v) => $v !== 'DEFAULT'));
        }
        return $rows;
    }

    /** WHERE → [column => value | value list] for the shapes the store path emits */
    private static function conditions(string $where): array
    {
        $cond = [];
        if (preg_match('/item_id\s*=\s*0x([0-9a-fA-F]+)/', $where, $m)) {
            $cond['item'] = strtolower($m[1]);
        }
        if (preg_match('/field_id\s*=\s*\'([^\']+)\'/', $where, $m)) {
            $cond['field'] = $m[1];
        } elseif (preg_match('/field_id\s+IN\s*\(([^)]*)\)/i', $where, $m)) {
            $cond['field'] = array_map(static fn($f) => trim($f, " '"), explode(',', $m[1]));
        }
        foreach (['text', 'number'] as $col) {
            if (preg_match('/\b' . $col . '\s*=\s*(\'(?:[^\'\\\\]|\\\\.)*\'|-?\d+)/', $where, $m)) {
                $cond[$col] = self::decode($m[1]);
            }
        }
        return $cond;
    }

    private static function matches(array $row, array $cond): bool
    {
        foreach ($cond as $col => $want) {
            $have = $row[$col];
            if (is_array($want) ? !in_array($have, $want, true) : (string) $have !== (string) $want) {
                return false;
            }
        }
        return true;
    }

    private static function decode(string $sql_value): int|string|null
    {
        if ($sql_value === 'NULL') {
            return null;
        }
        if (str_starts_with($sql_value, '0x')) {
            return strtolower(substr($sql_value, 2));
        }
        if ($sql_value[0] === "'") {
            return stripslashes(substr($sql_value, 1, -1));
        }
        return (int) $sql_value;
    }

    /** column list of a table - DB_PDO would ask the database (CopyTableRows() does) */
    public function metadata(string $table = ""): array|false
    {
        return self::$metadata[$table] ?? [];
    }

    /** with halting off a failing statement returns false, as DB_PDO does */
    public function query_halt(string $Query_String, string $mode): bool
    {
        if (($mode === 'no') && (self::failure($Query_String) !== null)) {
            return false;
        }
        return $this->query($Query_String);
    }

    public function next_record(): bool
    {
        if (isset($this->rows[$this->pos])) {
            $this->Record = $this->rows[$this->pos++];
            return true;
        }
        $this->Record = [];
        return false;
    }

    /** the first column of the remaining rows, as DB_PDO::fetch_first_column() returns it */
    public function fetch_first_column(): array
    {
        $column    = array_map(static fn(array $row) => reset($row), array_slice($this->rows, $this->pos));
        $this->pos = count($this->rows);
        return $column;
    }

    public function affected_rows(): int
    {
        return self::$affected ? (self::$affected)((string) end(self::$log)) : 1;
    }

    public function num_rows(): int
    {
        return count($this->rows);
    }

    public function last_insert_id(): false|string
    {
        return '1';
    }

    /** the `content` table as it was at BEGIN - what a rollback returns to */
    private static array $snapshot = [];

    public function beginTransaction(): bool
    {
        self::$log[]    = 'BEGIN';
        self::$snapshot = self::$content;
        return true;
    }

    public function commit(): bool
    {
        self::$log[] = 'COMMIT';
        return true;
    }

    public function rollback(): bool
    {
        self::$log[]   = 'ROLLBACK';
        self::$content = self::$snapshot;
        return true;
    }
}

final class FakeFields extends AA_Fields
{
    /** @var array<string, AA_Field> */
    private array $map = [];

    /** @param AA_Field[] $fields */
    public function __construct(string $slice_id, array $fields, int $collection = 0)
    {
        parent::__construct($slice_id, $collection);
        foreach ($fields as $field) {
            $this->map[$field->getId()] = $field;
        }
        $this->fields     = $this->map;   // for the methods not overridden here
        $this->loaded_all = true;         // the map is all the fields - nothing is read from the database
    }

    public function getField(string $field_id): ?AA_Field
    {
        return $this->map[$field_id] ?? null;
    }

    public function isField(string $field_id): bool
    {
        return isset($this->map[$field_id]);
    }

    public function count(): int
    {
        return count($this->map);
    }

    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->map);
    }

    public function getPriorityArray(): array
    {
        return array_keys($this->map);
    }

    public function getSafeFieldsArray(): array
    {
        return array_keys(array_filter($this->map, static fn(AA_Field $f) => $f->isSafeStored()));
    }
}

final class FakeSlice extends AA_Slice
{
    private FakeFields $fake_fields;
    /** the `module.deleted` flag - a soft-deleted slice must store like a live one */
    public bool $deleted = false;
    /** the slice type (AA_Slice::type()) - 'ReaderManagement' for a reader slice */
    public ?string $type = null;
    /** the reading password as AA_Slice keeps it - hashed (AA_Credentials::encrypt()) */
    public ?string $reading_password = null;
    /** the setting "Store item history for N days" - '0' keeps none, nor the ITEM_NEW / ITEM_UPD log rows */
    public string $historylog = '0';

    public function __construct(string $slice_id)
    {
        // no parent::__construct() - it would load the fields from the database
        $this->module_id   = $slice_id;
        $this->fake_fields = new FakeFields($slice_id, []);
        AA_Module::$_modules[$slice_id] = $this;    // what AA_Slice::getModule() returns
    }

    public function setFields(FakeFields $fields): void
    {
        $this->fake_fields = $fields;
    }

    public function getId(): string
    {
        return $this->module_id;
    }

    public function deleted()
    {
        return $this->deleted;
    }

    public function isValid(): bool
    {
        return !$this->deleted;
    }

    public function getField($field_id): ?AA_Field
    {
        return $this->fake_fields->getField($field_id);
    }

    public function isField($fname): bool
    {
        return $this->fake_fields->isField($fname);
    }

    public function getFields($dynamic_fields = false): AA_Fields
    {
        return $this->fake_fields;
    }

    /** no field aliases - the real ones are read with the fields from the database */
    public function aliases($additional_aliases = null, $type = ''): ?array
    {
        return is_array($additional_aliases) ? $additional_aliases : [];
    }

    /** where the file inserter stores uploads - the real one reads settings and config constants */
    public function getUploadBase(): array
    {
        return ['path' => sys_get_temp_dir() . '/aa-upload-' . $this->module_id, 'url' => 'https://example.org/upload/' . $this->module_id, 'perms' => 0o775];
    }

    /** slice settings storeItem() and the reading check read - history logging (off unless set), the type, the reading password, nothing else set */
    public function getProperty($prop)
    {
        return match ($prop) {
            'historylog'       => $this->historylog,
            'type'             => $this->type,
            'reading_password' => $this->reading_password,
            default            => null,
        };
    }
}

/** What AA::$perm / $GLOBALS['auth'] must answer for AA_Inserter_2fa to store a secret. */
final class FakeAuth
{
    public function __construct(private string $uid) {}

    public function getUid(): string
    {
        return $this->uid;
    }

    /** as AA_Auth::is_user() - pageOpen('nobody') without a login leaves the uid 'nobody' */
    public function is_user(): bool
    {
        return ($this->uid !== '') && ($this->uid !== 'nobody');
    }

    public function authenticateUsername($username, $password, $code2fa): string|false
    {
        return ($username === 'honza' && $password === 'pwd') ? $this->uid : false;
    }

    /** CheckPerms() primes the permission cache through this; the fake user has no permissions */
    public function cache($user_id): void
    {
        $GLOBALS['permission_uid'] = $user_id;
        $GLOBALS['permission_to']  = [];
    }
}

/** A perm backend whose authenticateUsername() is the given closure - the rest answers "nobody". */
final class FakePermsystem extends AA_Permsystem
{
    /** @param \Closure(mixed, mixed, mixed): (false|string) $authenticate */
    public function __construct(private \Closure $authenticate) {}

    /** AA_Perm (the real facade, with its login gate) over these backends */
    public static function perm(self ...$systems): AA_Perm
    {
        $perm = new AA_Perm([]);
        (new \ReflectionProperty(AA_Perm::class, 'perm_systems'))->setValue($perm, $systems);
        return $perm;
    }

    public function authenticateUsername($username, $password, $code2fa = ''): false|string
    {
        return ($this->authenticate)($username, $password, $code2fa);
    }

    public function getGroup($group_id): false|array
    {
        return false;
    }

    public function getIDsInfo($uid): false|array
    {
        return false;
    }

    public function getGroupMembers($group_id): array
    {
        return [];
    }

    public function getMembership($id, $flags = 0): array
    {
        return [];
    }
}
