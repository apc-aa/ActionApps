<?php

declare(strict_types=1);

/**
 * {audio:<chapter>:<chapter>:…} - the <aa-audio> player; the page gets its script only when there is a player.
 */

namespace Tests\Unit\Legacy;

use AA;
use AA_Stringexpand_Audio;
use AA_Stringexpander;
use PHPUnit\Framework\Attributes\RunClassInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Legacy\Fixtures\RecordingDb;

#[RunClassInSeparateProcess]
final class StringexpandAudioTest extends TestCase
{
    private const ARTICLE = 'https://example.org/upload/tts/article.mp3';

    public static function setUpBeforeClass(): void
    {
        // loading locsess.php warns about the missing web request
        set_error_handler(static fn(): bool => true);
        try {
            require_once __DIR__ . '/../fixtures/util_shims.php';
            require_once __DIR__ . '/fixtures/store_fixtures.php';   // RecordingDb - the protection of URL values reads its switch
        } finally {
            restore_error_handler();
        }
        $GLOBALS['spareDBs'] = [new RecordingDb()];
        if (!defined('DEFAULT_LANG_INCLUDE')) {   // the texts of a page which sets no charset are in the one of its language
            define('DEFAULT_LANG_INCLUDE', 'en-utf8_news_lang.php');
        }
    }

    public static function tearDownAfterClass(): void
    {
        $GLOBALS['spareDBs'] = [];
    }

    // the requires of the page live in the expander - each test starts a page of its own
    protected function setUp(): void
    {
        (new \ReflectionProperty(AA::class, 'stringexpander'))->setValue(null, new AA_Stringexpander());
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(AA::class, 'stringexpander'))->setValue(null, null);
    }

    private static function head(): string
    {
        return @AA::Stringexpander()->getRequireHead() . @AA::Stringexpander()->getRequireFoot();   // computeRequires() reads unset keys of its own arrays
    }

    /** @return array<string, mixed> the JSON the player reads */
    private static function data(string $html): array
    {
        self::assertSame(1, preg_match('~<script type="application/json">(.*?)</script>~s', $html, $m), $html);
        return json_decode($m[1], true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_expand_requiresTheScript(): void
    {
        $html = (new AA_Stringexpand_Audio([]))->expand('{"src":"/jingle.mp3"}', 'ad', '{"src":"' . self::ARTICLE . '","main":"1"}');

        self::assertStringStartsWith('<aa-audio>', $html);
        $head = self::head();
        self::assertMatchesRegularExpression('~<script[^>]*type="module"[^>]*javascript/aa-audio/aa-audio\.js~', $head);
        self::assertStringContainsString('javascript/aa-audio/aa-audio.css', $head);
    }

    public function test_expand_withoutMain_requiresNothing(): void
    {
        self::assertSame('', (new AA_Stringexpand_Audio([]))->expand('{"src":"/jingle.mp3"}', 'ad'));
        self::assertStringNotContainsString('aa-audio', self::head());
    }

    /** a view in windows-1250 gives the chapters in it; the JSON then reads the same on the page */
    public function test_expand_otherCharsetPage(): void
    {
        $encoding = AA::$encoding;
        AA::$encoding = 'windows-1250';
        try {
            $html = (new AA_Stringexpand_Audio([]))->expand("{\"src\":\"" . self::ARTICLE . "\",\"title\":\"P\xF8\xEDli\x9A \x9Elu\x9Dou\xE8k\xFD\",\"main\":\"1\"}");
        } finally {
            AA::$encoding = $encoding;
        }
        self::assertStringContainsString('"P\u0159\u00edli\u0161 ', $html);
        self::assertSame(1, preg_match('/^[\x00-\x7F]*$/', $html), 'ASCII only - right in any charset');
        self::assertSame('Příliš žluťoučký', self::data($html)['chapters'][0]['title']);
    }

    /** the form of the template: chapters by {jsonasoc}, addresses with colons, on separate lines */
    public function test_unalias_templateForm(): void
    {
        $html = AA::Un("{audio:\n  {jsonasoc:src:https#://example.org/jingle.mp3:title:Intro#: a jingle}:\n  ad:\n  {jsonasoc:src:" . str_replace(':', '#:', self::ARTICLE) . ":title:Bees:main:1}\n}");

        self::assertSame(
            [['src' => 'https://example.org/jingle.mp3', 'title' => 'Intro: a jingle'], ['ad' => true], ['src' => self::ARTICLE, 'main' => true, 'title' => 'Bees']],
            self::data($html)['chapters'],
        );
        self::assertStringContainsString('<audio controls preload="none" src="' . self::ARTICLE . '"></audio>', $html);
    }
}
