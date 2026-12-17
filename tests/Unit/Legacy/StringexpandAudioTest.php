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
        if (!defined('IMG_UPLOAD_URL')) {
            define('IMG_UPLOAD_URL', 'https://example.org/img_upload/');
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

    /** the notes are the output of a nested command (a view in practice): its colons, quotes, entities and
     *  non-ASCII letters reach the page byte for byte, and they do not split the parameters of {audio} */
    public function test_unalias_cueListFromANestedCommand(): void
    {
        $cues = '<ol class="aa-audio-cues"><li data-at="0"><b data-part>Včely &amp; med: přehled</b> '
            . '<a href="https://example.org/a?x=1&amp;y=2">Číst článek</a></li><li data-at="95" data-end="135">Zasazeno <strong>312 000</strong></li></ol>';
        $html = AA::Un('{audio:{jsonasoc:src:' . str_replace(':', '#:', self::ARTICLE) . ':main:1}:{trim:' . str_replace(':', '#:', $cues) . '}}');

        self::assertSame([['src' => self::ARTICLE, 'main' => true]], self::data($html)['chapters'], 'a remote sound has no length before Play');
        self::assertStringEndsWith('</audio><template class="aa-audio-cues">' . $cues . '</template></aa-audio>', $html);
    }

    /** on a page in another charset the list stays in its bytes - only the JSON is converted */
    public function test_expand_otherCharsetPage_cueListUnchanged(): void
    {
        $cues = "<ol class=\"aa-audio-cues\"><li data-at=\"3\"><b data-part>P\xF8\xEDli\x9A</b></li></ol>";
        $encoding = AA::$encoding;
        AA::$encoding = 'windows-1250';
        try {
            $html = (new AA_Stringexpand_Audio([]))->expand($cues, "{\"src\":\"" . self::ARTICLE . "\",\"title\":\"\x9Elu\x9Dou\xE8k\xFD\",\"main\":\"1\"}");
        } finally {
            AA::$encoding = $encoding;
        }
        self::assertStringEndsWith('</audio><template class="aa-audio-cues">' . $cues . '</template></aa-audio>', $html);
        self::assertSame('žluťoučký', self::data($html)['chapters'][0]['title']);
    }

    /** the list may be any parameter; only the first list is written, and nothing else reaches the page raw */
    public function test_expand_cueListAnywhere_otherHtmlNotWritten(): void
    {
        $first = '<ol class="aa-audio-cues"><li data-at="1">First</li></ol>';
        $html = (new AA_Stringexpand_Audio([]))->expand(
            '{"src":"' . self::ARTICLE . '","main":"1"}',
            $first,
            '<script>alert(1)</script>',
            '<ol class="aa-audio-cues"><li data-at="2">Second</li></ol>',
        );

        self::assertStringEndsWith('</audio><template class="aa-audio-cues">' . $first . '</template></aa-audio>', $html);
        self::assertStringNotContainsString('alert', $html);
    }

    /** an MP3 uploaded to this AA tells its length, so the player shows it before Play */
    public function test_expand_uploadedMain_getsTheLengthOfItsFile(): void
    {
        $name = 'aa-audio-test-' . bin2hex(random_bytes(4)) . '.mp3';
        copy(__DIR__ . '/../Audio/fixtures/google-cbr.mp3', IMG_UPLOAD_PATH . $name);
        try {
            $html = (new AA_Stringexpand_Audio([]))->expand('{"src":"/jingle.mp3"}', '{"src":"' . IMG_UPLOAD_URL . $name . '","main":"1","duration":"999"}');
        } finally {
            unlink(IMG_UPLOAD_PATH . $name);
        }
        self::assertSame([['src' => '/jingle.mp3'], ['src' => IMG_UPLOAD_URL . $name, 'main' => true, 'duration' => 0.48]], self::data($html)['chapters']);
    }

    /** a slice that uploads to the File Manager gets its files measured as well */
    public function test_expand_mainInTheFileManager_getsTheLengthOfItsFile(): void
    {
        if (!defined('FILEMAN_BASE_DIR')) {
            define('FILEMAN_BASE_DIR', sys_get_temp_dir() . '/aa-audio-fileman-' . bin2hex(random_bytes(6)) . '/');
        }
        if (!defined('FILEMAN_BASE_URL')) {
            define('FILEMAN_BASE_URL', 'https://example.org/apc-aa-files/');
        }
        $created = !is_dir(FILEMAN_BASE_DIR) && mkdir(FILEMAN_BASE_DIR, 0o700, true);
        $name    = 'aa-audio-test-' . bin2hex(random_bytes(4)) . '.mp3';
        copy(__DIR__ . '/../Audio/fixtures/google-cbr.mp3', FILEMAN_BASE_DIR . $name);
        try {
            $html = (new AA_Stringexpand_Audio([]))->expand('{"src":"' . FILEMAN_BASE_URL . $name . '","main":"1"}');
        } finally {
            unlink(FILEMAN_BASE_DIR . $name);
            $created && rmdir(FILEMAN_BASE_DIR);
        }
        self::assertSame(0.48, self::data($html)['chapters'][0]['duration'] ?? null);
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
