<?php

declare(strict_types=1);

namespace Tests\Unit\Later\Fixtures;

use Tests\Unit\Central\Package\Fixtures\TableDb;

/** Items with a history in TableDb, and its answers to the two statements about them TableDb cannot read. */
final class HistoryTables
{
    /** After TableDb::reset(): the page of item ids (ORDER BY, HEX) and the question whether any item of a
     *  slice has a history (a join) are answered from the tables. */
    public static function answer(): void
    {
        TableDb::$answer = static function (string $sql): ?array {
            if (!preg_match('/slice_id`? = 0x([0-9a-f]{32})/i', $sql, $slice)) {
                return null;
            }
            $ids = [];
            foreach (TableDb::rows('item') as $row) {
                if ($row['slice_id'] === strtolower($slice[1])) {
                    $ids[] = unpack_id((string) $row['id']);
                }
            }
            sort($ids, SORT_STRING);
            if (str_contains($sql, ' AS unpackid FROM ')) {
                $after = preg_match('/> 0x([0-9a-f]{32})/i', $sql, $m) ? strtolower($m[1]) : '';
                $limit = preg_match('/ LIMIT 0,(\d+)$/', $sql, $m) ? (int) $m[1] : null;
                $ids   = array_values(array_filter($ids, static fn(string $id): bool => strcmp($id, $after) > 0));
                return array_map(static fn(string $id): array => ['unpackid' => $id], array_slice($ids, 0, $limit));
            }
            if (preg_match('/ FROM [`"]item[`"],[`"]change[`"] /', $sql)) {
                foreach (TableDb::rows('change') as $row) {
                    if (($row['type'] === 'h') && in_array($row['resource_id'], $ids, true)) {
                        return [['slice_id' => $slice[1]]];
                    }
                }
                return [];
            }
            return null;
        };
    }

    /** an id as AA makes them - not every 32 hex digits can be packed */
    public static function id(string $name): string
    {
        return string2id($name);
    }

    /** The id packed, as MySQL returns the column; TableDb compares the slice_id as hex.
     *  @param string[] $names */
    public static function items(string $slice_id, array $names): void
    {
        foreach ($names as $name) {
            TableDb::$tables['item'][] = ['id' => pack_id(self::id($name)), 'slice_id' => $slice_id, 'status_code' => 1];
        }
    }

    public static function change(string $id, string $resource_id, int $time, string $type = 'h'): void
    {
        TableDb::$tables['change'][]        = ['id' => $id, 'time' => $time, 'user' => 'u', 'type' => $type, 'resource_id' => $resource_id];
        TableDb::$tables['change_record'][] = ['id' => count(TableDb::$tables['change_record'] ?? []) + 1, 'change_id' => $id, 'selector' => 'headline........', 'priority' => 0, 'type' => 'string', 'value' => 'x'];
    }

    /** the items of $names sorted as their ids are - the order the task takes them in
     *  @param string[] $names
     *  @return list<string> */
    public static function byId(array $names): array
    {
        usort($names, static fn(string $a, string $b): int => strcmp(self::id($a), self::id($b)));
        return $names;
    }
}
