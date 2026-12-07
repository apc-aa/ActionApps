<?php

/**
 * Stand-ins for the tests of listing queries (QueryZids(), QueryZidsTop()) that run the SQL for real.
 *
 *  - SqliteListing  `item` and `content` in SQLite in memory; answers the id SELECTs RecordingDb receives (and
 *                   the item rows and content of a rendered listing)
 *  - ListingSlice   a slice in AA_Module's module cache whose settings may change between reads and which
 *                   counts how often its protected fields are asked
 *
 * Load store_fixtures.php first (RecordingDb, FakeFields and the real locsess.php).
 */

declare(strict_types=1);

namespace Tests\Unit\Legacy\Fixtures;

use AA_Field;
use AA_Fields;
use AA_Module;
use AA_Slice;
use Closure;
use Pdo\Sqlite;
use PDO;

final class SqliteListing
{
    private Sqlite $db;

    public function __construct()
    {
        $this->db = new Sqlite('sqlite::memory:');
        // INTEGER affinity: the bin condition compares the dates with quoted numbers
        $this->db->exec('CREATE TABLE item (id BLOB PRIMARY KEY, short_id INTEGER, slice_id BLOB, status_code INTEGER, publish_date INTEGER, expiry_date INTEGER, posted_by TEXT, highlight INTEGER)');
        $this->db->exec('CREATE TABLE content (item_id BLOB, field_id TEXT, number INTEGER, text TEXT, flag INTEGER)');
    }

    /**
     * An active item (published a day ago, expiring in a year unless $columns say else) with its content.
     * @param array<string, int|string>         $columns item columns to override
     * @param array<string, list<int|string>>  $content field id => values (an int goes to `number`, a string to `text`)
     */
    public function item(string $id, string $slice_id, array $columns = [], array $content = []): void
    {
        $row = $columns + ['short_id' => hexdec(substr($id, -6)), 'status_code' => 1, 'publish_date' => time() - 86400, 'expiry_date' => time() + 365 * 86400, 'posted_by' => '', 'highlight' => 0];
        $insert = $this->db->prepare('INSERT INTO item (id, slice_id, ' . implode(', ', array_keys($row)) . ') VALUES (?, ?' . str_repeat(', ?', count($row)) . ')');
        // a BLOB, not TEXT - SQLite never finds TEXT equal to the X'...' the queries compare with
        $insert->bindValue(1, hex2bin($id), PDO::PARAM_LOB);
        $insert->bindValue(2, hex2bin($slice_id), PDO::PARAM_LOB);
        $i = 3;
        foreach ($row as $value) {
            $insert->bindValue($i++, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $insert->execute();

        $value = $this->db->prepare('INSERT INTO content (item_id, field_id, number, text) VALUES (?, ?, ?, ?)');
        foreach ($content as $field_id => $values) {
            foreach ($values as $v) {
                $value->bindValue(1, hex2bin($id), PDO::PARAM_LOB);
                $value->bindValue(2, $field_id);
                $value->bindValue(3, is_int($v) ? $v : null, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_NULL);
                $value->bindValue(4, is_string($v) ? $v : null, is_string($v) ? PDO::PARAM_STR : PDO::PARAM_NULL);
                $value->execute();
            }
        }
    }

    /** RecordingDb::$answer - the rows of an id SELECT of QueryZids(); other SELECTs (the log, ...) find nothing */
    public function answer(string $sql): array
    {
        if (!str_contains($sql, ' as itemid')) {
            return [];
        }
        return $this->run($sql);
    }

    /** RecordingDb::$answer for a listing that shows its items - also the rows GetItemContent() reads */
    public function answerWithContent(string $sql): array
    {
        return preg_match('/^SELECT [\w,*]+ FROM (item|content) WHERE /', $sql) ? $this->run($sql) : $this->answer($sql);
    }

    private function run(string $sql): array
    {
        // MySQL syntax SQLite does not know
        $sql = preg_replace(['/\b0x([0-9a-f]{32})\b/i', '/\bRAND\(\)/'], ["X'\$1'", 'RANDOM()'], $sql);
        return $this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    /** the ids (hex) the SQL selects, in its order */
    public function ids(string $sql): array
    {
        return array_map(static fn(array $row): string => bin2hex((string) reset($row)), $this->answer($sql));
    }

    /** the value of an item column of the item, for comparing orders */
    public function column(string $id, string $column): int|string
    {
        $select = $this->db->prepare("SELECT $column FROM item WHERE id = ?");
        $select->bindValue(1, hex2bin($id), PDO::PARAM_LOB);
        $select->execute();
        return $select->fetchColumn();
    }
}

final class ListingSlice extends AA_Slice
{
    /** @var array<string, string|Closure(): string> slice settings; a closure is asked on every read */
    public array $settings = [];
    /** @var array<string, true> ids of the fields AA never shows */
    public array $protected = [];
    /** how many times the protected fields were asked */
    public int $protected_reads = 0;

    private FakeFields $fake_fields;

    /** @param AA_Field[] $fields */
    public function __construct(string $slice_id, array $fields)
    {
        // no parent::__construct() - it would load the fields from the database
        $this->module_id   = $slice_id;
        $this->fake_fields = new FakeFields($slice_id, $fields);
        AA_Module::$_modules[$slice_id] = $this;
    }

    public static function forget(string $slice_id): void
    {
        unset(AA_Module::$_modules[$slice_id]);
    }

    public function getId(): string
    {
        return $this->module_id;
    }

    public function deleted()
    {
        return false;
    }

    public function isValid(): bool
    {
        return true;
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

    public function aliases($additional_aliases = null, $type = ''): ?array
    {
        return $this->fake_fields->getAliases($additional_aliases, $type);
    }

    public function getProperty($prop)
    {
        $value = $this->settings[$prop] ?? null;
        return ($value instanceof Closure) ? $value() : $value;
    }

    public function protectedFieldIds(): array
    {
        ++$this->protected_reads;
        return $this->protected;
    }
}
