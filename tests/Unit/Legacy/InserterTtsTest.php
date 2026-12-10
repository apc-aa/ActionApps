<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use AA_Components;
use AA_Inserter;
use AA_Inserter_Tts;
use AA_Property;
use PHPUnit\Framework\TestCase;

/** The Insert function "Text to speech" is offered in the field settings and describes its parameters. */
final class InserterTtsTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../fixtures/util_shims.php';
    }

    public function test_inserter_isOfferedWithSixParameters(): void
    {
        $this->assertTrue(class_exists(AA_Inserter_Tts::class));
        $this->assertArrayHasKey('tts', AA_Components::getClassArray('AA_Inserter_'));
        $this->assertNotSame('', trim(AA_Inserter_Tts::description()));

        $props = AA_Inserter_Tts::getClassProperties();
        $this->assertSame(['text', 'voice', 'condition', 'delay', 'cap', 'fallback_voice'], array_keys($props));
        foreach ($props as $id => $prop) {
            $this->assertInstanceOf(AA_Property::class, $prop);
            $this->assertSame($id, $prop->getId());
            $this->assertNotSame('', trim((string) $prop->getName()), "name of $id");
            $this->assertNotSame('', trim((string) $prop->getHelp()), "help of $id");
        }
        $this->assertSame('cs-CZ-Wavenet-B', $props['voice']->getExample());
    }

    public function test_inserter_contentIsSelfGenerated(): void
    {
        $inserter = AA_Inserter::factoryByString('tts:{_#HEADLINE}:cs-CZ-Wavenet-B');

        $this->assertInstanceOf(AA_Inserter_Tts::class, $inserter);
        $this->assertTrue($inserter->isContentSelfGenerated());
    }
}
