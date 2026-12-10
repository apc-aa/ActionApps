<?php

declare(strict_types=1);

namespace Tests\Unit\Tts;

use AA\Tts\AaItemAccess;
use AA_Field;
use AA_Module;
use AA_Slice;
use ItemContent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// AA_Slice below needs the constants of the configuration
require_once __DIR__ . '/../fixtures/util_shims.php';

/** A slice registered where AA_Slice::getModule() looks; it reads nothing from a database. */
final class TtsSlice extends AA_Slice
{
    /** @param array<string, mixed> $props */
    public function __construct(string $slice_id, private AA_Field $field, private array $props = [], private string $charset = 'utf-8')
    {
        $this->module_id = $slice_id;
        AA_Module::$_modules[$slice_id] = $this;
    }

    public function getField($field_id): ?AA_Field
    {
        return ($field_id === $this->field->getId()) ? $this->field : null;
    }

    public function getProperty($prop)
    {
        return $this->props[$prop] ?? null;
    }

    public function getCharset(): string
    {
        return $this->charset;
    }

    public static function forget(string $slice_id): void
    {
        unset(AA_Module::$_modules[$slice_id]);
    }
}

/**
 * How the conversion reads an item and writes the address back. Without a database only the decisions and
 * what goes to storeItem() can be seen; that storeItem() with these flags queues no task, feeds nothing and
 * keeps last_edit is checked on a live install.
 */
final class AaItemAccessTest extends TestCase
{
    private const SLICE = '3333333333333333aaaaaaaaaaaaaaaa';
    private const ITEM  = '0123456789abcdef0123456789abcdef';
    private const FIELD = 'file............';
    private const DAY   = 86400;

    /** @var array<string, ItemContent> the items "in the database" */
    private array $db = [];
    private int $reads = 0;
    /** @var list<array{0: ItemContent, 1: string, 2: array<int, bool>}> */
    private array $stores = [];
    /** @var array<string, string> expression => its result */
    private array $results = [];

    protected function tearDown(): void
    {
        TtsSlice::forget(self::SLICE);
    }

    private function access(): AaItemAccess
    {
        return new AaItemAccess(
            function (string $item_id): ?ItemContent {
                ++$this->reads;
                // a copy, as a new read from the database gives
                return isset($this->db[$item_id]) ? new ItemContent($this->db[$item_id]->getContent()) : null;
            },
            function (ItemContent $content, string $mode, array $flags): bool {
                $this->stores[] = [$content, $mode, $flags];
                return true;
            },
            fn(ItemContent $content, string $expression): string => $this->results[$expression] ?? throw new \LogicException("unexpected expression $expression"),
        );
    }

    /** @param array<string, mixed> $props */
    private function slice(array $props = [], string $charset = 'utf-8', string $insert = 'tts:{_#FULLTEXT}:cs-CZ-Wavenet-B:{_#ISPAID__}'): void
    {
        new TtsSlice(self::SLICE, new AA_Field(['id' => self::FIELD, 'input_insert_func' => $insert, 'in_item_tbl' => '', 'text_stored' => 1, 'html_default' => 0]), $props, $charset);
    }

    private function item(int $status = 1, int $publish = -self::DAY, int $expiry = self::DAY, string $address = ''): void
    {
        $content = new ItemContent();
        $content->setItemID(self::ITEM);
        $content->setSliceID(self::SLICE);
        $content->setValue('status_code.....', $status);
        $content->setValue('publish_date....', time() + $publish);
        $content->setValue('expiry_date.....', time() + $expiry);
        $content->setValue(self::FIELD, $address);
        $content->setValue('last_edit.......', 1_765_000_000);
        $this->db[self::ITEM] = $content;
    }

    public function test_load_readsFresh_notFromTheItemCache(): void
    {
        $this->slice();
        $this->item(address: 'https://example.org/a.mp3');
        $access = $this->access();

        $this->assertSame('https://example.org/a.mp3', $access->load(self::ITEM, self::FIELD)?->address);
        $this->assertSame(1_765_000_000, $access->load(self::ITEM, self::FIELD)?->last_edit);
        $this->item(address: 'https://example.org/b.mp3');   // stored meanwhile
        $this->assertSame('https://example.org/b.mp3', $access->load(self::ITEM, self::FIELD)?->address);
        $this->assertSame(3, $this->reads);
    }

    public function test_load_itemGoneOrFieldNotReadAloud_isNull(): void
    {
        $this->slice();
        $this->assertNull($this->access()->load(self::ITEM, self::FIELD));

        $this->item();
        $this->assertNull($this->access()->load(self::ITEM, 'text............'));

        TtsSlice::forget(self::SLICE);
        $this->slice(insert: 'qte');
        $this->assertNull($this->access()->load(self::ITEM, self::FIELD));
    }

    public function test_load_readsTheSubject(): void
    {
        $this->slice();
        $this->item(address: 'https://example.org/a.mp3');

        $subject = $this->access()->load(self::ITEM, self::FIELD);

        $this->assertNotNull($subject);
        $this->assertSame([self::SLICE, self::ITEM, self::FIELD, true, 'https://example.org/a.mp3'], [$subject->slice_id, $subject->item_id, $subject->field_id, $subject->convertible, $subject->address]);
        $this->assertSame('cs-CZ-Wavenet-B', $subject->setting->voice);
    }

    public function test_write_usesUpdateWithOnlyThisField_noFeedNoEventKeepsLastEdit(): void
    {
        $this->slice();
        $this->item(address: 'https://example.org/old.mp3');
        $access  = $this->access();
        $subject = $access->load(self::ITEM, self::FIELD);
        $this->assertNotNull($subject);

        $this->assertTrue($access->write($subject, 'https://example.org/new.mp3'));

        $this->assertCount(1, $this->stores);
        [$content, $mode, $flags] = $this->stores[0];
        $this->assertSame('update', $mode);
        $switches = ItemContent::storeSwitches($mode, $flags);
        $this->assertTrue($switches['invalidatecache']);
        $this->assertFalse($switches['feed']);
        $this->assertFalse($switches['throw_events']);
        $this->assertTrue($switches['keep_last_edit']);
        $this->assertFalse($switches['silent']);
        $this->assertSame(self::ITEM, $content->getItemID());
        $this->assertSame(self::SLICE, $content->getSliceID());
        $this->assertSame([self::FIELD], array_values(array_diff(array_keys($content->getContent()), ['id..............', 'unpacked_id.....', 'slice_id........'])));
        $this->assertSame('https://example.org/new.mp3', $content->getValue(self::FIELD));
    }

    public function test_load_readingPasswordSlice_isNotConvertible(): void
    {
        $this->slice(['reading_password' => 'hashed-password']);
        $this->item();
        $access  = $this->access();
        $subject = $access->load(self::ITEM, self::FIELD);

        $this->assertNotNull($subject);
        $this->assertFalse($subject->convertible);
        // the text of such an item is never expanded
        $this->assertSame('', $access->text($subject));
        $this->assertFalse($access->passes($subject));
    }

    /** @return array<string, array{int, int, int, bool}> */
    public static function bins(): array
    {
        return [
            'active'  => [1, -self::DAY, self::DAY, true],
            'pending' => [1, self::DAY, 2 * self::DAY, true],
            'expired' => [1, -2 * self::DAY, -self::DAY, false],
            'holding' => [2, -self::DAY, self::DAY, false],
            'trash'   => [3, -self::DAY, self::DAY, false],
        ];
    }

    #[DataProvider('bins')]
    public function test_load_trashExpiredHolding_areNotConvertible_pendingIs(int $status, int $publish, int $expiry, bool $convertible): void
    {
        $this->slice();
        $this->item($status, $publish, $expiry);

        $this->assertSame($convertible, $this->access()->load(self::ITEM, self::FIELD)?->convertible);
    }

    public function test_text_otherCharsetSlice_comesOutUtf8(): void
    {
        $this->slice([], 'windows-1250');
        $this->item();
        $this->results['{_#FULLTEXT}'] = (string) iconv('UTF-8', 'windows-1250', '<p>Žluťoučký kůň</p><p>úpěl ódy</p>');
        $access  = $this->access();
        $subject = $access->load(self::ITEM, self::FIELD);
        $this->assertNotNull($subject);

        $this->assertSame('Žluťoučký kůň. úpěl ódy.', $access->text($subject));
    }

    /** @return array<string, array{string, bool}> */
    public static function conditions(): array
    {
        return ['text' => ['1', true], 'word' => ['paid', true], 'zero' => ['0', false], 'empty' => ['', false], 'blank' => ["  \n", false]];
    }

    #[DataProvider('conditions')]
    public function test_passes_emptyResultOrZero_doesNot(string $result, bool $passes): void
    {
        $this->slice();
        $this->item();
        $this->results['{_#ISPAID__}'] = $result;
        $access  = $this->access();
        $subject = $access->load(self::ITEM, self::FIELD);
        $this->assertNotNull($subject);

        $this->assertSame($passes, $access->passes($subject));
    }

    public function test_passes_noCondition_passes(): void
    {
        $this->slice(insert: 'tts:{_#FULLTEXT}:cs-CZ-Wavenet-B');
        $this->item();
        $access  = $this->access();
        $subject = $access->load(self::ITEM, self::FIELD);
        $this->assertNotNull($subject);

        $this->assertTrue($access->passes($subject));   // the expander is not even asked
    }
}
