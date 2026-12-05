<?php

declare(strict_types=1);

namespace AA\Import;

/**
 * What an empty mapping could start with: for each field of the slice the column of the source that
 * is named as the field - by its id, by the name the slice gives it, or by a usual word for what the
 * field holds. A guess for the form to show, never saved by itself; the key is left to the user - a
 * wrong one would overwrite items.
 */
final class MappingSuggest
{
    /** the letters before the dots of a field id => what a column of that content is usually called,
     *  as norm() writes it */
    private const WORDS = [
        'headline'     => ['title', 'titulek', 'nadpis', 'nazev', 'name', 'jmeno'],
        'abstract'     => ['summary', 'perex', 'anotace', 'popis', 'description', 'shrnuti', 'souhrn'],
        'full_text'    => ['text', 'body', 'content', 'obsah', 'clanek'],
        'publish_date' => ['date', 'datum', 'published', 'pubdate', 'publikovano', 'zverejneno', 'datumzverejneni', 'datumpublikace'],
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
        'lang_code'    => ['lang', 'language', 'jazyk'],
        'status_code'  => ['status', 'stav'],
        'edit_note'    => ['note', 'poznamka'],
        'subtitle'     => ['podtitul', 'podnadpis'],
        'year'         => ['rok'],
    ];

    private const ACCENTS = [
        'á' => 'a', 'ä' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'å' => 'a', 'č' => 'c', 'ć' => 'c', 'ç' => 'c', 'ď' => 'd',
        'é' => 'e', 'ě' => 'e', 'ë' => 'e', 'è' => 'e', 'ê' => 'e', 'í' => 'i', 'ï' => 'i', 'ì' => 'i', 'î' => 'i', 'ľ' => 'l',
        'ĺ' => 'l', 'ł' => 'l', 'ň' => 'n', 'ñ' => 'n', 'ń' => 'n', 'ó' => 'o', 'ö' => 'o', 'ô' => 'o', 'ò' => 'o', 'õ' => 'o',
        'ø' => 'o', 'ř' => 'r', 'ŕ' => 'r', 'š' => 's', 'ś' => 's', 'ß' => 'ss', 'ť' => 't', 'ú' => 'u', 'ů' => 'u', 'ü' => 'u',
        'ù' => 'u', 'û' => 'u', 'ý' => 'y', 'ÿ' => 'y', 'ž' => 'z', 'ź' => 'z', 'ż' => 'z',
    ];

    /**
     * @param array<string, array{name: string, date: bool}> $fields field id => the name the slice gives it and
     *        whether it holds a date (a timestamp), in the order of the slice
     * @param array<string, list<string>> $columns column of the source => its values in the sample of the dry run
     * @param list<string> $kinds the kinds of rows the form offers (MappingEditor::KINDS)
     * @return array<string, array{kind: string, col: string, expr: string}> field id => the inputs of its row;
     *         a field with no column named as it is left out, and each column fills one field only
     */
    public static function rows(array $fields, array $columns, array $kinds): array
    {
        $free = [];
        foreach (array_keys($columns) as $column) {
            $free[(string) $column] = self::norm((string) $column);
        }
        // the surest match first, over all fields: a column called as a later field must not go to an earlier one by a weaker rule
        $rules = [
            static fn(string $id, array $f, string $col, string $norm): bool => $col === $id,
            static fn(string $id, array $f, string $col, string $norm): bool => ($norm !== '') && ($norm === self::norm($f['name'])),
            static fn(string $id, array $f, string $col, string $norm): bool => ($norm !== '') && ($norm === self::norm(self::idWords($id))),
            static fn(string $id, array $f, string $col, string $norm): bool => in_array($norm, self::WORDS[self::base($id)] ?? [], true),
        ];
        $taken = [];
        foreach ($rules as $rule) {
            foreach ($fields as $id => $field) {
                $id = (string) $id;
                if (isset($taken[$id])) {
                    continue;
                }
                foreach ($free as $column => $norm) {
                    if ($rule($id, $field, $column, $norm)) {
                        $taken[$id] = $column;
                        unset($free[$column]);
                        break;
                    }
                }
            }
        }
        $rows = [];
        foreach (array_keys($fields) as $id) {
            $id = (string) $id;
            if (!isset($taken[$id])) {
                continue;
            }
            $row = $fields[$id]['date'] ? self::dateRow($taken[$id], $columns[$taken[$id]]) : ['kind' => 'column', 'col' => $taken[$id], 'expr' => ''];
            if (($row !== null) && in_array($row['kind'], $kinds, true)) {
                $rows[$id] = $row;
            }
        }
        return $rows;
    }

    /**
     * A date field stores a timestamp: a column of numbers is copied, one of dates PHP reads goes
     * through {timestamp:...}; anything else - or no value to tell by - is not suggested, as a copied
     * text would store a date of 1970.
     * @param list<string> $values
     * @return ?array{kind: string, col: string, expr: string}
     */
    private static function dateRow(string $column, array $values): ?array
    {
        $values = array_values(array_filter(array_map(trim(...), $values), static fn(string $v): bool => $v !== ''));
        if (!$values) {
            return null;
        }
        if (!array_filter($values, static fn(string $v): bool => !ctype_digit($v))) {
            return ['kind' => 'column', 'col' => $column, 'expr' => ''];
        }
        $index = MappingEditor::indexOf($column);
        if (($index === null) || array_filter($values, static fn(string $v): bool => ctype_digit($v) || (strtotime($v) === false))) {
            return null;
        }
        return ['kind' => 'expr', 'col' => '', 'expr' => '{timestamp:' . $index . '}'];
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

    /** lower case, no accents, letters and digits only: "Datum zveřejnění" => "datumzverejneni" */
    private static function norm(string $name): string
    {
        return (string) preg_replace('/[^a-z0-9]+/', '', strtr(mb_strtolower($name, 'UTF-8'), self::ACCENTS));
    }
}
