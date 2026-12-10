<?php

declare(strict_types=1);

namespace Tests\Unit\Tts\Fixtures;

use AA\Tts\ItemAccess;
use AA\Tts\Setting;
use AA\Tts\Subject;

/** Items in memory: load() takes a snapshot, as the database read does, so a change made later shows only on the next load(). */
final class MemoryItems implements ItemAccess
{
    /** @var array<string, array{slice: string, setting: Setting, text: string, address: string, convertible: bool, passes: bool, last_edit: int}> by "item|field" */
    public array $items = [];
    /** @var list<array{0: string, 1: string, 2: string}> item, field and address of every write */
    public array $writes = [];
    public bool $failWrites = false;
    public int $loads = 0;

    /** @var \WeakMap<Subject, array{text: string, passes: bool}> */
    private \WeakMap $snapshots;

    public function __construct()
    {
        $this->snapshots = new \WeakMap();
    }

    public function put(string $slice_id, string $item_id, string $field_id, Setting $setting, string $text, string $address = '', bool $convertible = true, bool $passes = true): void
    {
        $this->items["$item_id|$field_id"] = ['slice' => $slice_id, 'setting' => $setting, 'text' => $text, 'address' => $address, 'convertible' => $convertible, 'passes' => $passes, 'last_edit' => 1];
    }

    /** A store of the item gives it a new last_edit; $stored false - only the result of an expression changed ({now})
     *  @param array<string, mixed> $changes */
    public function change(string $item_id, string $field_id, array $changes, bool $stored = true): void
    {
        $item = array_merge($this->items["$item_id|$field_id"], $changes);
        if ($stored) {
            ++$item['last_edit'];
        }
        $this->items["$item_id|$field_id"] = $item;
    }

    public function address(string $item_id, string $field_id): string
    {
        return $this->items["$item_id|$field_id"]['address'];
    }

    public function load(string $item_id, string $field_id): ?Subject
    {
        ++$this->loads;
        $item = $this->items["$item_id|$field_id"] ?? null;
        if ($item === null) {
            return null;
        }
        $subject = new Subject($item['slice'], $item_id, $field_id, $item['setting'], $item['convertible'], $item['address'], $item['last_edit']);
        $this->snapshots[$subject] = ['text' => $item['text'], 'passes' => $item['passes']];
        return $subject;
    }

    public function text(Subject $subject): string
    {
        return $this->snapshots[$subject]['text'];
    }

    public function passes(Subject $subject): bool
    {
        return $this->snapshots[$subject]['passes'];
    }

    public function write(Subject $subject, string $address): bool
    {
        if ($this->failWrites) {
            return false;
        }
        $this->writes[] = [$subject->item_id, $subject->field_id, $address];
        $this->items["{$subject->item_id}|{$subject->field_id}"]['address'] = $address;
        return true;
    }
}
