<?php

declare(strict_types=1);

namespace Tests\Unit\Import;

use AA\Import\MappingSuggest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The rows an empty mapping is offered to start with: a column for each field named as it. */
final class MappingSuggestTest extends TestCase
{
    private const FIELDS = [
        'headline........' => ['name' => 'Headline', 'date' => false],
        'abstract........' => ['name' => 'Abstract', 'date' => false],
        'full_text.......' => ['name' => 'Fulltext', 'date' => false],
        'category........' => ['name' => 'Category', 'date' => false],
        'publish_date....' => ['name' => 'Publish date', 'date' => true],
        'edit_note.......' => ['name' => 'Editor`s note', 'date' => false],
        'text...........1' => ['name' => 'Cena s DPH', 'date' => false],
    ];

    private const KINDS = ['column', 'text', 'expr'];

    private static function column(string $name): array
    {
        return ['kind' => 'column', 'col' => $name, 'expr' => ''];
    }

    /** @param array<string, list<string>> $columns */
    private static function rows(array $columns, array $kinds = self::KINDS): array
    {
        return MappingSuggest::rows(self::FIELDS, $columns, $kinds);
    }

    public function test_rows_englishHeader_byUsualWords(): void
    {
        $rows = self::rows(['code' => ['IMPT-001'], 'name' => ['Test'], 'note' => ['Note 1']]);

        self::assertSame(['headline........' => self::column('name'), 'edit_note.......' => self::column('note')], $rows, 'no field is called as "code"');
    }

    public function test_rows_czechHeader_byUsualWords(): void
    {
        $rows = self::rows(['nazev' => ['A'], 'popis' => ['B'], 'stitky' => ['x, y']]);

        self::assertSame(['headline........' => self::column('nazev'), 'abstract........' => self::column('popis'), 'category........' => self::column('stitky')], $rows);
    }

    /** an export of the slice names the columns by the field ids: the surest match, whatever else the name could mean */
    public function test_rows_columnCalledAsTheFieldId(): void
    {
        $rows = self::rows(['headline........' => ['A'], 'text...........1' => ['12'], 'full_text.......' => ['B']]);

        self::assertSame(['headline........', 'full_text.......', 'text...........1'], array_keys($rows), 'in the order of the slice');
        self::assertSame(self::column('text...........1'), $rows['text...........1']);
    }

    /** the column of the item id of an AA export - named by its field id and holding ids - is the key it offers */
    public function test_idColumn_aaExportItemId(): void
    {
        $id = 'e078a8e4e3dc7451cbca560148de11a9';
        self::assertSame('Item ID (unpacked_id.....)', MappingSuggest::idColumn(['Headline (headline........)' => ['A'], 'Item ID (unpacked_id.....)' => [$id, strtoupper($id)]]));
        self::assertSame('Id (id..............)', MappingSuggest::idColumn(['Id (id..............)' => [$id]]));
        self::assertNull(MappingSuggest::idColumn(['Item ID (unpacked_id.....)' => [$id, '48745']]), 'not ids');
        self::assertNull(MappingSuggest::idColumn(['Item ID (unpacked_id.....)' => []]), 'no value to tell by');
        self::assertNull(MappingSuggest::idColumn(['Item ID' => [$id], 'Short ID (short_id........)' => ['48745']]), 'not named by the id field');
    }

    /** an AA export names a column "Name (field id)": the id in the brackets is as sure as a column named by it */
    public function test_rows_aaExportHeader_matchesTheFieldId(): void
    {
        $rows = self::rows(['Titulek (headline........)' => ['A'], 'Cena (text...........1)' => ['12'], 'Datum zveřejnění (publish_date....)' => ['1764547200']]);

        self::assertSame(['headline........', 'publish_date....', 'text...........1'], array_keys($rows));
        self::assertSame(self::column('Titulek (headline........)'), $rows['headline........']);
        self::assertSame(self::column('Datum zveřejnění (publish_date....)'), $rows['publish_date....'], 'timestamps of the export are copied');
    }

    /** an exported alias holds what the template printed, not what the field stores */
    public function test_rows_aaExportHeaderOfAnAlias_matchesNothing(): void
    {
        self::assertSame([], self::rows(['Publish date ({date:j.n.Y:publish_date....})' => ['1.12.2026'], 'Headline (_#HEADLINE)' => ['A']]));
    }

    /** the item id is the key - the user picks it, a guess could overwrite items */
    public function test_rows_itemIdColumn_isNotSuggested(): void
    {
        $fields = ['unpacked_id.....' => ['name' => 'Item ID', 'date' => false], 'id..............' => ['name' => 'Id', 'date' => false]] + self::FIELDS;

        self::assertSame([], MappingSuggest::rows($fields, ['Item ID (unpacked_id.....)' => ['0123456789abcdef0123456789abcdef'], 'id..............' => ['x'], 'Item ID' => ['y']], self::KINDS));
    }

    /** the name the slice gives the field beats a usual word; accents, case and punctuation do not matter */
    public function test_rows_nameOfTheFieldFirst_accentsAndCaseIgnored(): void
    {
        $rows = self::rows(['CENA S DPH' => ['12'], 'Název' => ['A'], 'Fulltext' => ['B'], 'text' => ['C']]);

        self::assertSame(self::column('CENA S DPH'), $rows['text...........1']);
        self::assertSame(self::column('Název'), $rows['headline........']);
        self::assertSame(self::column('Fulltext'), $rows['full_text.......'], 'by its name - the column "text" stays free');
        self::assertCount(3, $rows);
    }

    /** each column fills one field: the first field of the slice a word fits */
    public function test_rows_columnUsedOnce(): void
    {
        $fields = ['headline........' => ['name' => 'Title', 'date' => false], 'headline.......1' => ['name' => 'Title', 'date' => false]];

        self::assertSame(['headline........' => self::column('Title')], MappingSuggest::rows($fields, ['Title' => ['A']], self::KINDS));
    }

    /** names that only look alike are no match - "name" and "note" differ by two letters */
    public function test_rows_noFuzzyMatch(): void
    {
        self::assertSame([], self::rows(['hedline' => ['A'], 'abstrakt' => ['B'], '' => ['C']]));
    }

    /** @return array<string, array{list<string>, ?array<string, string>}> */
    public static function dateColumns(): array
    {
        return [
            'timestamps are copied'            => [['1764547200', ''], self::column('datum')],
            'dates go through {timestamp}'     => [['2026-12-01', '2026-12-02 10:30:00', '2026-12-02T10:30:00+01:00', '1.12.2026', '1.12.2026 8:05'], ['kind' => 'expr', 'col' => '', 'expr' => '{timestamp:{index:datum}}']],
            'a date PHP does not read: none'   => [['1. prosince 2026'], null],
            'a date that reads two ways: none' => [['1/12/2026'], null],
            'a word PHP takes for a date: none' => [['now'], null],
            'a date of digits is no timestamp' => [['20261201'], null],
            'a year is no timestamp'           => [['2026'], null],
            'milliseconds are no timestamp'    => [['1764547200000'], null],
            'numbers and dates mixed: none'    => [['1764547200', '2026-12-01'], null],
            'no value to tell by: none'        => [['', ' '], null],
        ];
    }

    /** a date field stores a timestamp - a copied text would be a date of 1970
     *  @param list<string> $values  @param ?array<string, string> $row */
    #[DataProvider('dateColumns')]
    public function test_rows_dateField_byTheValuesOfTheColumn(array $values, ?array $row): void
    {
        $fields = ['publish_date....' => ['name' => 'Datum', 'date' => true]];

        self::assertSame(($row === null) ? [] : ['publish_date....' => $row], MappingSuggest::rows($fields, ['datum' => $values], self::KINDS));
    }

    /** a column an expression cannot name gets no expression */
    public function test_rows_dateField_columnNameWithABrace_none(): void
    {
        $fields = ['publish_date....' => ['name' => 'Date {x}', 'date' => true]];

        self::assertSame([], MappingSuggest::rows($fields, ['Date {x}' => ['2026-12-01']], self::KINDS));
    }

    /** a column of a shop or a calendar called "Status" or "Datum" must not decide the bin or the day an item shows */
    public function test_rows_fieldsThatDecideWhetherAnItemShows_onlyByIdOrName(): void
    {
        $fields = [
            'status_code.....' => ['name' => 'Status', 'date' => false],
            'publish_date....' => ['name' => 'Publish date', 'date' => true],
            'lang_code.......' => ['name' => 'Language code', 'date' => false],
        ];

        self::assertSame([], MappingSuggest::rows($fields, ['stav' => ['skladem'], 'Datum' => ['2026-12-24'], 'lang' => ['cz'], 'date' => ['2026-12-24']], self::KINDS));
        self::assertSame(['status_code.....', 'publish_date....'], array_keys(MappingSuggest::rows($fields, ['publish_date....' => ['1764547200'], 'Status' => ['1']], self::KINDS)), 'named as the field: the user meant it');
    }

    /** PHP makes the key of a column called "2024" an integer */
    public function test_rows_columnNamedByANumber(): void
    {
        $fields = ['year............' => ['name' => '2024', 'date' => false], 'publish_date....' => ['name' => '0', 'date' => true]];

        self::assertSame(['year............' => self::column('2024')], MappingSuggest::rows($fields, [0 => ['x'], 2024 => ['12']], self::KINDS));
    }

    /** names in another script are compared by their letters, not by the digits left of them */
    public function test_rows_nonLatinNames(): void
    {
        $fields = ['text...........1' => ['name' => 'Цена 1', 'date' => false]];

        self::assertSame([], MappingSuggest::rows($fields, ['Дата 1' => ['x']], self::KINDS));
        self::assertSame(['text...........1' => self::column('ЦЕНА 1')], MappingSuggest::rows($fields, ['ЦЕНА 1' => ['x']], self::KINDS));
    }

    /** a column that gives a date field no row stays free for a field it fits */
    public function test_rows_columnUnfitForADate_goesToAnotherField(): void
    {
        $fields = ['publish_date....' => ['name' => 'Datum', 'date' => true], 'text...........1' => ['name' => 'datum', 'date' => false]];

        self::assertSame(['text...........1' => self::column('Datum')], MappingSuggest::rows($fields, ['Datum' => ['1. prosince 2026']], self::KINDS));
    }

    /** only the kinds the form offers */
    public function test_rows_kindNotOffered_leftOut(): void
    {
        self::assertSame(['headline........' => self::column('nazev')], self::rows(['nazev' => ['A'], 'Publish date' => ['2026-12-01']], ['column', 'text']));
        self::assertSame([], self::rows(['nazev' => ['A']], ['text']));
    }
}
