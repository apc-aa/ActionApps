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

    private const KINDS = ['column', 'text', 'expr', 'multi'];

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
            'dates go through {timestamp}'     => [['2026-12-01', '2026-12-02 10:30:00'], ['kind' => 'expr', 'col' => '', 'expr' => '{timestamp:{index:datum}}']],
            'a date PHP does not read: none'   => [['1. prosince 2026'], null],
            'numbers and dates mixed: none'    => [['1764547200', '2026-12-01'], null],
            'no value to tell by: none'        => [['', ' '], null],
        ];
    }

    /** a date field stores a timestamp - a copied text would be a date of 1970
     *  @param list<string> $values  @param ?array<string, string> $row */
    #[DataProvider('dateColumns')]
    public function test_rows_dateField_byTheValuesOfTheColumn(array $values, ?array $row): void
    {
        self::assertSame(($row === null) ? [] : ['publish_date....' => $row], self::rows(['datum' => $values]));
    }

    /** a column an expression cannot name gets no expression */
    public function test_rows_dateField_columnNameWithABrace_none(): void
    {
        $fields = ['publish_date....' => ['name' => 'Date {x}', 'date' => true]];

        self::assertSame([], MappingSuggest::rows($fields, ['Date {x}' => ['2026-12-01']], self::KINDS));
    }

    /** only the kinds the form offers */
    public function test_rows_kindNotOffered_leftOut(): void
    {
        self::assertSame(['headline........' => self::column('nazev')], self::rows(['nazev' => ['A'], 'datum' => ['2026-12-01']], ['column', 'text']));
        self::assertSame([], self::rows(['nazev' => ['A']], ['text']));
    }
}
