<?php

declare(strict_types=1);

namespace AA\Tts;

use AA_Field;
use AA_Slice;
use AA_Value;
use ItemContent;

/** Items of AA: read by GetItemContent(), written by storeItem(), expressions expanded as in a computed field. */
final class AaItemAccess implements ItemAccess
{
    /** storeItem() flags: invalidate the cache; no feeding, no event - the event would queue this task again;
     *  the editors' last_edit stays */
    public const STORE_FLAGS = [true, false, false, false, true];

    /** @var \WeakMap<Subject, array{content: ItemContent, field: AA_Field, charset: string}> */
    private \WeakMap $loaded;
    /** @var callable(string): ?ItemContent */
    private $read;
    /** @var callable(ItemContent, string, array<int, bool>): bool */
    private $store;
    /** @var callable(ItemContent, string): string */
    private $expand;

    /**
     * @param ?callable(string): ?ItemContent                         $read   the item by its long id, null - none; for tests without a database
     * @param ?callable(ItemContent, string, array<int, bool>): bool  $store  as ItemContent::storeItem(): content, mode, flags
     * @param ?callable(ItemContent, string): string                  $expand the expression over the item
     */
    public function __construct(?callable $read = null, ?callable $store = null, ?callable $expand = null)
    {
        $this->loaded = new \WeakMap();
        $this->read   = $read ?? self::readFromDb(...);
        $this->store  = $store ?? static fn(ItemContent $content, string $mode, array $flags): bool => $content->storeItem($mode, $flags) !== false;
        // the slice aliases over the stored content, as a computed field has them; no logged-in user needed
        $this->expand = $expand ?? static fn(ItemContent $content, string $expression): string => (string) GetItemFromContent($content)?->unalias($expression);
    }

    public function load(string $item_id, string $field_id): ?Subject
    {
        $content = ($this->read)($item_id);
        if (($content === null) || $content->isEmpty()) {
            return null;
        }
        $slice_id = $content->getSliceID();
        $slice    = AA_Slice::getModule($slice_id);
        if (!$slice instanceof AA_Slice) {
            return null;
        }
        $field   = $slice->getField($field_id);
        $setting = ($field === null) ? null : Setting::ofField($field);
        if (($field === null) || ($setting === null)) {
            return null;
        }
        // a reading password guards the text; the audio file would be public
        $public      = ((string) $slice->getProperty('reading_password')) === '';
        $convertible = $public && $content->isActive(AA_BIN_ACT_PEND);
        $subject     = new Subject($slice_id, $item_id, $field_id, $setting, $convertible, (string) $content->getValue($field_id), (int) $content->getValue('last_edit.......'));
        $this->loaded[$subject] = ['content' => $content, 'field' => $field, 'charset' => $slice->getCharset()];
        return $subject;
    }

    public function text(Subject $subject): string
    {
        if (!$subject->convertible) {
            return '';
        }
        ['content' => $content, 'charset' => $charset] = $this->loadedOf($subject);
        return Text::plain(($this->expand)($content, $subject->setting->text), $charset);
    }

    public function passes(Subject $subject): bool
    {
        if (!$subject->convertible) {
            return false;
        }
        if (trim($subject->setting->condition) === '') {
            return true;
        }
        $result = trim(($this->expand)($this->loadedOf($subject)['content'], $subject->setting->condition));
        return ($result !== '') && ($result !== '0');
    }

    public function write(Subject $subject, string $address): bool
    {
        $field   = $this->loadedOf($subject)['field'];
        $content = new ItemContent();
        // only this field: the update mode clears and writes just the fields the content holds
        $content->setItemID($subject->item_id);
        $content->setSliceID($subject->slice_id);
        $content->setAaValue($subject->field_id, new AA_Value($address, ($field->getProperty('html_default') > 0) ? FLAG_HTML : 0));
        return ($this->store)($content, 'update', self::STORE_FLAGS);
    }

    /** @return array{content: ItemContent, field: AA_Field, charset: string} */
    private function loadedOf(Subject $subject): array
    {
        return $this->loaded[$subject] ?? throw new \LogicException('The subject was not loaded by this access');
    }

    /** GetItemContent(), not AA_Items: its cache would hide a store made during a long queue round.
     *  The reading password is checked by load() itself - the content would be the error text otherwise. */
    private static function readFromDb(string $item_id): ItemContent
    {
        $content = new ItemContent();
        $content->setByItemID($item_id, true);
        return $content;
    }
}
