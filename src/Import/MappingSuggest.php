<?php

declare(strict_types=1);

namespace AA\Import;

use AA\IO\Saver;

/**
 * What an empty mapping could start with: for each field of the slice the column of the source that
 * is named as the field - by its id, by the name the slice gives it, or by a usual word for what the
 * field holds. A guess for the form to show, never saved by itself; the key fields are left to the user:
 * a wrong one would overwrite items. Only the column of the item id of an AA export is offered as the key
 * (idColumn()) - it names each item exactly, and an item of another slice is refused, not overwritten.
 */
final class MappingSuggest
{
    /** the letters before the dots of a field id => what a column of that content is usually called,
     *  as norm() writes it. Not the fields that decide whether an item shows - its bin, its language -
     *  and no plain "date" for the day it is published: a column "Status" or "Datum" of a shop or a
     *  calendar means something else, and would hide the items. Those are suggested by their id or name only. */
    private const WORDS = [
        'headline'     => ['title', 'titulek', 'nadpis', 'nazev', 'name', 'jmeno'],
        'abstract'     => ['summary', 'perex', 'anotace', 'popis', 'description', 'shrnuti', 'souhrn'],
        'full_text'    => ['text', 'body', 'content', 'obsah', 'clanek'],
        'publish_date' => ['published', 'pubdate', 'publikovano', 'zverejneno', 'datumzverejneni', 'datumpublikace'],
        'expiry_date'  => ['expiry', 'expires', 'expiration', 'expirace', 'platido', 'datumexpirace'],
        'category'     => ['categories', 'kategorie', 'rubrika', 'tag', 'tags', 'stitek', 'stitky'],
        'keywords'     => ['keyword', 'klicovaslova'],
        'source'       => ['zdroj'],
        'source_href'  => ['sourceurl', 'sourcelink', 'urlzdroje', 'odkaznazdroj'],
        'hl_href'      => ['url', 'link', 'odkaz', 'href', 'web'],
        'url'          => ['link', 'odkaz', 'href', 'web'],
        'created_by'   => ['author', 'autor'],
        'con_name'     => ['contact', 'kontakt'],
        'con_email'    => ['email', 'mail'],
        'con_phone'    => ['phone', 'telefon', 'tel'],
        'img_src'      => ['image', 'img', 'obrazek', 'foto', 'photo', 'picture'],
        'place'        => ['misto', 'location', 'lokalita'],
        'city'         => ['mesto', 'obec'],
        'address'      => ['adresa'],
        'organization' => ['organisation', 'organizace', 'firma', 'company'],
        'edit_note'    => ['note', 'poznamka'],
        'subtitle'     => ['podtitul', 'podnadpis'],
        'year'         => ['rok'],
    ];

    /** a date written so that it reads one way only: 2026-12-01, with a time, with a zone (RFC 3339), or 1.12.2026 with a
     *  time - not 1/12/2026, which PHP reads as the 12th of January */
    private const DATE = '/^(\d{4}-\d{2}-\d{2}([ T]\d{1,2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?)?|\d{1,2}\.\d{1,2}\.\d{4}( \d{1,2}:\d{2}(:\d{2})?)?)\z/';

    /** seconds since 1970 of a day from 1973 on - not a year, nor a date written 20261201 */
    private const TIMESTAMP = '/^\d{9,10}\z/';

    /**
     * @param array<string, array{name: string, date: bool}> $fields field id => the name the slice gives it and
     *        whether it holds a date (a timestamp), in the order of the slice
     * @param array<array-key, list<string>> $columns column of the source => its values in the sample of the dry run
     * @param list<string> $kinds the kinds of rows the form offers (MappingEditor::KINDS)
     * @return array<string, array{kind: string, col: string, expr: string}> field id => the inputs of its row;
     *         a field with no column named as it is left out, and each column fills one field only
     */
    public static function rows(array $fields, array $columns, array $kinds): array
    {
        // a list, not a map: PHP makes the key "2024" of a column so named an integer
        $free = [];
        foreach ($columns as $column => $values) {
            $free[] = ['name' => (string) $column, 'ids' => self::ids((string) $column), 'norm' => self::norm((string) $column), 'values' => $values];
        }
        // what a column may be called to fill the field, the surest first: its id, its name, its id without the dots, a usual word
        $names = [];
        foreach (array_diff_key($fields, array_flip(Saver::ID_FIELDS)) as $id => $field) {
            $id         = (string) $id;
            $names[$id] = [[$id], [self::norm($field['name'])], [self::norm(self::idWords($id))], self::WORDS[self::base($id)] ?? []];
        }
        // one way of naming over all fields before the next: a column called as a later field must not go to an earlier one by a weaker match
        $rows = [];
        foreach ([0, 1, 2, 3] as $tier) {
            foreach ($names as $id => $tiers) {
                if (isset($rows[$id])) {
                    continue;
                }
                foreach ($free as $i => $column) {
                    $called = ($tier === 0) ? $column['ids'] : [$column['norm']];
                    if (!array_intersect(array_diff($called, ['']), $tiers[$tier])) {
                        continue;
                    }
                    $row = $fields[$id]['date'] ? self::dateRow($column['name'], $column['values']) : ['kind' => 'column', 'col' => $column['name'], 'expr' => ''];
                    // a column that gives the field no row stays free for another field
                    if (($row !== null) && in_array($row['kind'], $kinds, true)) {
                        $rows[$id] = $row;
                        unset($free[$i]);
                        break;
                    }
                }
            }
        }
        // in the order of the slice
        return array_replace(array_intersect_key($names, $rows), $rows);
    }

    /**
     * The column of the item id of a file exported from AA - "Item ID (unpacked_id.....)" - whose values in the
     * sample are all item ids; null when there is none.
     * @param array<array-key, list<string>> $columns column of the source => its values in the sample of the dry run
     */
    public static function idColumn(array $columns): ?string
    {
        foreach ($columns as $column => $values) {
            $values = array_values(array_filter(array_map(trim(...), $values), static fn(string $v): bool => $v !== ''));
            if (in_array(self::ids((string) $column)[1] ?? '', ['unpacked_id.....', 'id..............'], true) && ($values !== []) && !array_filter($values, static fn(string $v): bool => preg_match('/^[0-9a-f]{32}\z/i', $v) !== 1)) {
                return (string) $column;
            }
        }
        return null;
    }

    /**
     * A date field stores a timestamp: a column of timestamps is copied, one of dates that read one way
     * only goes through {timestamp:...}; anything else - or no value to tell by - is not suggested, as a
     * copied text would store a date of 1970.
     * @param list<string> $values
     * @return ?array{kind: string, col: string, expr: string}
     */
    private static function dateRow(string $column, array $values): ?array
    {
        $values = array_values(array_filter(array_map(trim(...), $values), static fn(string $v): bool => $v !== ''));
        $all    = static fn(string $pattern): bool => ($values !== []) && !array_filter($values, static fn(string $v): bool => preg_match($pattern, $v) !== 1);
        if ($all(self::TIMESTAMP)) {
            return ['kind' => 'column', 'col' => $column, 'expr' => ''];
        }
        $index = MappingEditor::indexOf($column);
        if (($index === null) || !$all(self::DATE) || array_filter($values, static fn(string $v): bool => strtotime($v) === false)) {
            return null;
        }
        return ['kind' => 'expr', 'col' => '', 'expr' => '{timestamp:' . $index . '}'];
    }

    /** what names the column by a field id: its name, and the id an AA export writes after the name, "Headline (headline........)"
     *  @return list<string> */
    private static function ids(string $column): array
    {
        return (preg_match('/ \(([a-z0-9_.]{16})\)\z/', $column, $m) === 1) ? [$column, $m[1]] : [$column];
    }

    /** the letters of a field id before its dots: "full_text" of "full_text.......1" */
    private static function base(string $id): string
    {
        return rtrim(rtrim($id, '0123456789'), '.');
    }

    /** a field id as a column could be called: "full_text.......1" => "full_text1" */
    private static function idWords(string $id): string
    {
        return str_replace('.', '', $id);
    }

    /** lower case, no accents, letters and digits of any script only: "Datum zveřejnění" => "datumzverejneni" */
    private static function norm(string $name): string
    {
        $plain = \Normalizer::normalize(mb_strtolower($name, 'UTF-8'), \Normalizer::FORM_D);
        // false = not UTF-8: such a name matches nothing
        return ($plain === false) ? '' : (string) preg_replace(['/\p{Mn}+/u', '/[^\p{L}\p{N}]+/u'], '', $plain);
    }
}
