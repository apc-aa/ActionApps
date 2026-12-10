<?php

declare(strict_types=1);

namespace Tests\Unit\Tts;

use AA\Tts\Setting;
use AA_Field;
use AA_Fields;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/** The settings of reading an item aloud come from the field's Save function "Text to speech". */
final class SettingTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../fixtures/util_shims.php';
    }

    private static function field(string $insert, string $id = 'text...........1'): AA_Field
    {
        return new AA_Field(['id' => $id, 'input_insert_func' => $insert, 'in_item_tbl' => '', 'text_stored' => 1]);
    }

    /** the Save function string as the field form stores it: a colon inside a value is written as #: */
    private static function stored(string ...$values): string
    {
        return 'tts:' . implode(':', array_map(static fn(string $v): string => str_replace(':', '#:', $v), $values));
    }

    public function test_ofField_readsAllParameters(): void
    {
        $setting = Setting::ofField(self::field(self::stored('{_#HEADLINE}. {_#ABSTRACT}', 'cs-CZ-Wavenet-B', '{_#ISPAID__}', '300', '4000000', 'cs-CZ-Standard-A')));

        $this->assertNotNull($setting);
        $this->assertSame('{_#HEADLINE}. {_#ABSTRACT}', $setting->text);
        $this->assertSame('cs-CZ-Wavenet-B', $setting->voice);
        $this->assertSame('{_#ISPAID__}', $setting->condition);
        $this->assertSame(300, $setting->delay);
        $this->assertSame(4000000, $setting->cap);
        $this->assertSame('cs-CZ-Standard-A', $setting->fallbackVoice);
    }

    public function test_ofField_colonsAndBracesInExpressions_survive(): void
    {
        $text      = '{switch({_#TYPE___}).:A:{_#FULLTEXT}:B}';
        $condition = '{ifeq:{_#CATEGORY}:news:1:0}';
        $setting   = Setting::ofField(self::field(self::stored($text, 'cs-CZ-Wavenet-B', $condition, '600', '', 'cs-CZ-Standard-A')));

        $this->assertNotNull($setting);
        $this->assertSame($text, $setting->text);
        $this->assertSame($condition, $setting->condition);
        $this->assertSame('cs-CZ-Standard-A', $setting->fallbackVoice);
    }

    public function test_ofField_defaults(): void
    {
        $setting = Setting::ofField(self::field(self::stored('{_#HEADLINE}', 'cs-CZ-Wavenet-B', '', '', '', '')));

        $this->assertNotNull($setting);
        $this->assertSame(600, $setting->delay);
        $this->assertSame(1000000, $setting->cap);
        $this->assertSame('', $setting->condition);
        $this->assertSame('', $setting->fallbackVoice);

        $short = Setting::ofField(self::field('tts:{_#HEADLINE}'));
        $this->assertNotNull($short);
        $this->assertSame(600, $short->delay);
        $this->assertSame(1000000, $short->cap);
        $this->assertSame('', $short->voice);
    }

    public function test_ofField_delayIsKeptWithinADay(): void
    {
        $this->assertSame(86400, Setting::ofField(self::field(self::stored('x', 'v', '', '999999', '', '')))?->delay);
        $this->assertSame(0, Setting::ofField(self::field(self::stored('x', 'v', '', '-5', '', '')))?->delay);
        $this->assertSame(600, Setting::ofField(self::field(self::stored('x', 'v', '', 'soon', '', '')))?->delay);
    }

    public function test_ofField_otherSaveFunction_isNull(): void
    {
        $this->assertNull(Setting::ofField(self::field('co2:{_#HEADLINE}:{_#HEADLINE}::')));
        $this->assertNull(Setting::ofField(self::field('qte')));
        $this->assertNull(Setting::ofField(self::field('')));
    }

    public function test_fieldIds_listsOnlyTtsFields(): void
    {
        $list = [
            'text...........1' => self::field(self::stored('{_#HEADLINE}', 'cs-CZ-Wavenet-B'), 'text...........1'),
            'headline........' => self::field('qte', 'headline........'),
            'number.........1' => self::field('seq', 'number.........1'),
            'text...........2' => self::field('TTS:{_#FULLTEXT}', 'text...........2'),
            'text...........3' => self::field('co2:tts:', 'text...........3'),
        ];
        $fields = new AA_Fields(str_repeat('a1', 16));
        (new ReflectionProperty(AA_Fields::class, 'fields'))->setValue($fields, $list);
        (new ReflectionProperty(AA_Fields::class, 'loaded_all'))->setValue($fields, true);

        $this->assertSame(['text...........1', 'text...........2'], Setting::fieldIds($fields));
    }
}
