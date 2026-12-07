<?php

/**
 * Stand-ins for the tests of listings (QueryZids(), QueryZidsTop(), views, itemview) - loads what they need
 * (util.php, store_fixtures.php with the real locsess.php), so a test requires only this file.
 *
 *  - SqliteListing   `item` and `content` in SQLite in memory; answers the id SELECTs RecordingDb receives (and
 *                    the item rows and content of a rendered listing)
 *  - ListingSlice    a FakeSlice whose settings may change between reads and which counts how often its
 *                    protected fields are asked
 *  - ListingSql      the id SELECTs sent so far, and SQL without the current time
 *  - CompactListing  an itemview over ids 1..n, whose items show their headline
 */

declare(strict_types=1);

namespace Tests\Unit\Legacy\Fixtures;

use AA\View\ListCount;
use AA_Alias;
use AA_Aliases;
use AA_Field;
use AA_Module;
use Closure;
use itemview;
use Pdo\Sqlite;
use PDO;
use zids;

// of include/config.php
foreach (['DEFAULT_LANG_INCLUDE' => 'en-utf8_news_lang.php', 'SCROLLER_LENGTH' => 3] as $name => $value) {
    if (!\defined($name)) {
        \define($name, $value);
    }
}
// loading locsess.php warns about the missing web request; the classes below extend what it loads
\set_error_handler(static fn(): bool => true);
try {
    require_once __DIR__ . '/../../fixtures/util_shims.php';
    require_once __DIR__ . '/store_fixtures.php';
} finally {
    \restore_error_handler();
}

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

    /** the value of an item column of the item, for comparing orders */
    public function column(string $id, string $column): int|string
    {
        $select = $this->db->prepare("SELECT $column FROM item WHERE id = ?");
        $select->bindValue(1, hex2bin($id), PDO::PARAM_LOB);
        $select->execute();
        return $select->fetchColumn();
    }
}

final class ListingSlice extends FakeSlice
{
    /** @var array<string, string|Closure(): string> slice settings; a closure is asked on every read */
    public array $settings = [];
    /** @var array<string, true> ids of the fields AA never shows */
    public array $protected = [];
    /** how many times the protected fields were asked */
    public int $protected_reads = 0;

    /** @param AA_Field[] $fields */
    public function __construct(string $slice_id, array $fields)
    {
        parent::__construct($slice_id);
        $this->setFields(new FakeFields($slice_id, $fields));
    }

    /** a field of the slice as its row in `field` would make it */
    public static function field(string $slice_id, string $id, int $text_stored, string $in_item_tbl = '', array $more = []): AA_Field
    {
        return new AA_Field($more + ['id' => $id, 'slice_id' => pack_id($slice_id), 'text_stored' => $text_stored, 'in_item_tbl' => $in_item_tbl] + array_fill_keys(AA_Field::USED_FIELDS, ''));
    }

    public static function forget(string $slice_id): void
    {
        unset(AA_Module::$_modules[$slice_id]);
    }

    /** the aliases of its fields */
    public function aliases($additional_aliases = null, $type = ''): ?array
    {
        return $this->getFields()->getAliases($additional_aliases, $type);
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

final class ListingSql
{
    /** the SELECTs of item ids sent so far */
    public static function idSelects(): array
    {
        return array_values(array_filter(RecordingDb::$log, static fn(string $sql): bool => str_contains($sql, ' as itemid')));
    }

    /** the bins condition carries the current time - two SQLs built a moment apart may straddle a step;
     *  $one_line also joins the lines the joins are written on */
    public static function timeless(string $sql, bool $one_line = false): string
    {
        $sql = (string) preg_replace("/(publish_date <= |expiry_date > )'\\d+'/", "\$1'%NOW%'", $sql);
        return $one_line ? (string) preg_replace('/\s+/', ' ', $sql) : $sql;
    }
}

final class CompactListing
{
    private const FORMAT = [
        'vid'             => 9400,
        'group_by'        => '',
        'selected_item'   => '',
        'banners'         => [],
        'compact_top'     => '[',
        'odd_row_format'  => '<_#HEADLINE>',
        'even_row_format' => '',
        'even_odd_differ' => '',
        'row_delimiter'   => '|',
        'compact_remove'  => '',
        'compact_bottom'  => ']',
        'category_top'    => '',
        'category_format' => '',
        'category_bottom' => '',
    ];

    /** the ids 1..$count, as the database would have found them */
    public static function ids(int $count): zids
    {
        return new zids($count ? array_map('strval', range(1, $count)) : [], 's');
    }

    /**
     * A compact listing of these ids from the row $from, $rows long, made while $GLOBALS['QueryIDsCount'] is $found.
     * @param array<string, mixed> $format parts of slice_info
     * @param array{0?: string, 1?: string} $slices the slices of the odd and of the even items
     */
    public static function make(zids $zids, int $from, int $rows, int|ListCount $found, AA_Aliases $aliases, array $format = [], array $slices = []): itemview
    {
        $GLOBALS['QueryIDsCount'] = $found;
        return (new itemview($format + self::FORMAT, $aliases->addAlias(new AA_Alias('_#HEADLINE', 'f_h', 'headline........')), $zids, $from, $rows))
            ->setContentFunct([static fn(zids $asked, mixed $param): array => self::content($asked, $slices), null]);
    }

    /** content of each asked item - its headline names it, so a row shows which item it is */
    private static function content(zids $zids, array $slices): array
    {
        $content = [];
        foreach ($zids->shortids() as $id) {
            $content[$id] = ['headline........' => [['value' => "h$id", 'flag' => 0]]];
            if ($slice_id = $slices[((int) $id % 2) ? 0 : 1] ?? '') {
                $content[$id]['slice_id........'] = [['value' => pack_id($slice_id), 'flag' => 0]];
            }
        }
        return $content;
    }

    /** get_output() of a compact listing, without the notices of its legacy code about unset variables */
    public static function render(itemview $listing): string
    {
        set_error_handler(static fn(int $no, string $msg, string $file): bool => str_ends_with($file, '/include/itemview.php'), E_WARNING);
        try {
            return $listing->get_output('view');
        } finally {
            restore_error_handler();
        }
    }

    /** the globals of a listing live for the whole request - what a test left there must not reach the next one */
    public static function forgetGlobals(): void
    {
        foreach (['QueryIDsCount', 'QueryIDsIndex', 'QueryIDsPageIndex', 'QueryIDsGroupIndex', 'QueryIDsItemGroupIndex'] as $global) {
            unset($GLOBALS[$global]);
        }
    }
}
