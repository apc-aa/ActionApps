<?php

declare(strict_types=1);

namespace Tests\Unit\Credential\Fixtures;

use AA\Credential\Record;
use Tests\Unit\Central\Package\Fixtures\TableDb;

/**
 * Answers for TableDb of what the key store reads beyond its parser: the one-statement load of an object
 * and the self-join that looks for records stored under a former id of their module. TableDb::$answer =
 * RecordDb::answer(...);
 */
final class RecordDb
{
    /** @return ?list<array<string, mixed>> null - TableDb reads its tables */
    public static function answer(string $sql): ?array
    {
        return str_contains($sql, ' AS o1 ') ? self::records($sql) : TableDb::objectLoad($sql);
    }

    /**
     * The stored records of the service the statement names, with their owner and field - as the join over
     * object_text finds them by the service and the owners (every 32-hex id in the statement).
     *
     * @return list<array{object_id: string, vendor: string, owner: string, field: string}>
     */
    private static function records(string $sql): array
    {
        if (!preg_match("/o1`?\\.`?value`? = '([^']*)'/", $sql, $vendor)) {
            throw new \RuntimeException("RecordDb: no service in $sql");
        }
        preg_match_all('/[0-9a-f]{32}/', $sql, $owners);
        $objects = [];
        foreach (TableDb::rows('object_text') as $row) {
            $objects[(string) $row['object_id']][(string) $row['property']] = (string) $row['value'];
        }
        $out = [];
        foreach ($objects as $id => $p) {
            if ((($p['aa_type'] ?? '') === Record::class) && (($p['vendor'] ?? '') === $vendor[1]) && in_array($p['aa_owner'] ?? '', $owners[0], true)) {
                $out[] = ['object_id' => (string) $id, 'vendor' => $p['vendor'], 'owner' => $p['aa_owner'], 'field' => $p['field'] ?? ''];
            }
        }
        return $out;
    }
}
