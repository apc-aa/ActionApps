<?php

declare(strict_types=1);

namespace Tests\Unit\Audio;

use AA\Audio\Chapters;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunClassInSeparateProcess;
use PHPUnit\Framework\TestCase;

/** Parameters of {audio} become chapters, the chapters one <aa-audio> - the same for every visitor of a cached page. */
#[RunClassInSeparateProcess]
final class ChaptersTest extends TestCase
{
    private const ARTICLE = 'https://example.org/upload/tts/article.mp3';
    private const JINGLE  = '/upload/jingle.mp3';

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../fixtures/util_shims.php';
        if (!defined('DEFAULT_LANG_INCLUDE')) {   // the texts of a page which sets no charset are in the one of its language
            define('DEFAULT_LANG_INCLUDE', 'en-utf8_news_lang.php');
        }
    }

    /** @param array<string, mixed> $chapter */
    private static function json(array $chapter): string
    {
        return (string) json_encode($chapter);
    }

    /** @return array<string, mixed> the JSON the player reads */
    private static function data(string $html): array
    {
        self::assertSame(1, preg_match('~<script type="application/json">(.*?)</script>~s', $html, $m), $html);
        return json_decode($m[1], true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_parse_oneChapter(): void
    {
        $param = self::json(['src' => self::ARTICLE, 'title' => 'Bees are back', 'main' => '1', 'label' => 'Read by a synthetic voice']);
        self::assertSame(
            [['src' => self::ARTICLE, 'main' => true, 'title' => 'Bees are back', 'label' => 'Read by a synthetic voice']],
            Chapters::parse([$param]),
        );
    }

    public function test_parse_adWord(): void
    {
        self::assertSame([['ad' => true]], Chapters::parse(['ad']));
        self::assertSame([['ad' => true]], Chapters::parse([" ad\n"]));
    }

    public function test_parse_viewOutput_moreChaptersInOneParam(): void
    {
        $view = self::json(['src' => '/a.mp3', 'title' => 'Give', 'pick' => 'appeal', 'href' => '/give', 'button' => 'Give now'])
            . ",\n" . self::json(['src' => '/b.mp3', 'title' => 'Join', 'pick' => 'appeal']) . ',';   // a row format usually ends each row with the comma
        self::assertSame(
            [
                ['src' => '/a.mp3', 'title' => 'Give', 'button' => 'Give now', 'pick' => 'appeal', 'href' => '/give'],
                ['src' => '/b.mp3', 'title' => 'Join', 'pick' => 'appeal'],
            ],
            Chapters::parse([$view]),
        );
    }

    public function test_parse_jsonArrayOfChapters(): void
    {
        $array = json_encode([['src' => '/a.mp3', 'title' => 'Give'], ['src' => '/b.mp3', 'main' => 1]]);
        self::assertSame([['src' => '/a.mp3', 'title' => 'Give'], ['src' => '/b.mp3', 'main' => true]], Chapters::parse([$array]));
        self::assertSame([], Chapters::parse(['[]']), 'an empty array is no chapter');
    }

    public function test_parse_whitespaceAndNewlinesAround(): void
    {
        $chapters = Chapters::parse([
            "\n    " . self::json(['src' => self::JINGLE, 'title' => 'Intro']) . "\n    ",
            "\n    ad\n    ",
            "\n    " . self::json(['src' => self::ARTICLE, 'main' => '1']) . "\n",
        ]);
        self::assertSame([['src' => self::JINGLE, 'title' => 'Intro'], ['ad' => true], ['src' => self::ARTICLE, 'main' => true]], $chapters);
    }

    public function test_parse_emptySrc_isLeftOut(): void
    {
        self::assertSame([], Chapters::parse([self::json(['src' => '', 'title' => 'Intro']), self::json(['title' => 'No sound']), '', '  ']));
    }

    public function test_parse_notAChapter_isLeftOut(): void
    {
        $chapter = self::json(['src' => self::JINGLE]);
        self::assertSame(
            [['src' => self::JINGLE], ['src' => self::JINGLE]],
            Chapters::parse(['advert', $chapter, '{"src":', '"/x.mp3"', '[1,2]', '[[' . $chapter . ']]', '42', 'null', $chapter]),
        );
    }

    /** @return array<string, array{string}> */
    public static function refusedAddresses(): array
    {
        return [
            'javascript'           => ['javascript:alert(1)'],
            'javascript any case'  => ['JaVaScRiPt:alert(1)'],
            'data'                 => ['data:audio/mpeg;base64,AAAA'],
            'leading space'        => [' javascript:alert(1)'],
            'entity colon'         => ['javascript&#58;alert(1)'],
            'entity space'         => ['&#32;javascript:alert(1)'],
            'entity slashes'       => ['&#47;&#47;evil.example/a.mp3'],
            'relative'             => ['a.mp3'],
            'protocol relative'    => ['//evil.example/a.mp3'],
            'backslash'            => ['/\evil.example/a.mp3'],
            'ftp'                  => ['ftp://example.org/a.mp3'],
            'scheme only'          => ['https://'],
            'control character'    => ["/a.mp3\n/b"],
            'space in the host'    => ['https:// evil.example/a.mp3'],
        ];
    }

    #[DataProvider('refusedAddresses')]
    public function test_parse_javascriptAndDataAddresses_areRefused(string $address): void
    {
        self::assertSame([], Chapters::parse([self::json(['src' => $address, 'main' => '1'])]));
        self::assertSame(
            [['src' => self::JINGLE, 'title' => 'Give']],
            Chapters::parse([self::json(['src' => self::JINGLE, 'title' => 'Give', 'href' => $address, 'button' => 'Give now'])]),
            'a refused link takes its button, not the chapter',
        );
    }

    /** @return array<string, array{string, string}> */
    public static function acceptedAddresses(): array
    {
        return [
            'https'            => ['https://example.org/a.mp3', 'https://example.org/a.mp3'],
            'query'            => ['HTTP://example.org/a.mp3?x=1&y=2', 'HTTP://example.org/a.mp3?x=1&y=2'],
            'root path'        => ['/a.mp3', '/a.mp3'],
            'space in path'    => ['/img_upload/a b.mp3', '/img_upload/a b.mp3'],
            'leading tab'      => ["\thttps://example.org/a.mp3", 'https://example.org/a.mp3'],
            'own line'         => ["\n  /a.mp3\n", '/a.mp3'],
            'alias with &amp;' => ['https://example.org/a.mp3?x=1&amp;y=2', 'https://example.org/a.mp3?x=1&y=2'],
        ];
    }

    #[DataProvider('acceptedAddresses')]
    public function test_parse_acceptedAddresses(string $address, string $stored): void
    {
        self::assertSame([['src' => $stored]], Chapters::parse([self::json(['src' => $address])]));
        self::assertSame(
            [['src' => self::JINGLE, 'button' => 'Give', 'href' => $stored]],
            Chapters::parse([self::json(['src' => self::JINGLE, 'href' => $address, 'button' => 'Give'])]),
        );
    }

    public function test_parse_textsArePlain(): void
    {
        // what f_h and other aliases print
        $param = self::json([
            'src'    => self::JINGLE,
            'title'  => "Bees &amp; &quot;honey&quot;<br />\nare <b>back</b>",
            'label'  => '<p>Read</p><p>by a voice</p>',
            'button' => 'I <3 bees',
            'pick'   => '&#97;ppeal',
            'mark'   => '<i>AI</i> &amp; voice',
        ]);
        self::assertSame(
            [['src' => self::JINGLE, 'title' => 'Bees & "honey" are back', 'button' => 'I <3 bees', 'pick' => 'appeal', 'label' => 'Read by a voice', 'mark' => 'AI & voice']],
            Chapters::parse([$param]),
        );
    }

    public function test_parse_unknownKeys_areDropped(): void
    {
        $param = self::json(['src' => self::JINGLE, 'onclick' => 'alert(1)', 'style' => 'x', 'ad' => '1', 'title' => 'Intro']);
        self::assertSame([['src' => self::JINGLE, 'title' => 'Intro']], Chapters::parse([$param]));
    }

    public function test_parse_valuesOtherThanText(): void
    {
        self::assertSame(
            [['src' => self::JINGLE, 'button' => '12']],
            Chapters::parse(['{"src":"' . self::JINGLE . '","title":["x"],"label":{"a":1},"button":12,"main":"0","pick":null}']),
        );
        self::assertSame([], Chapters::parse(['{"src":123,"main":1}']), 'no address is a number');
    }

    /** the length comes from the file only */
    public function test_parse_durationOfTheTemplate_isDropped(): void
    {
        self::assertSame([['src' => self::ARTICLE, 'main' => true]], Chapters::parse([self::json(['src' => self::ARTICLE, 'main' => '1', 'duration' => '200'])]));
    }

    public function test_withDuration_onlyTheFirstMainChapterIsMeasured(): void
    {
        $asked   = [];
        $measure = static function (string $src) use (&$asked): float {
            $asked[] = $src;
            return 199.94;
        };
        $chapters = Chapters::withDuration([['src' => self::JINGLE], ['src' => self::ARTICLE, 'main' => true], ['src' => '/b.mp3', 'main' => true]], $measure);

        self::assertSame([self::ARTICLE], $asked);
        self::assertSame([['src' => self::JINGLE], ['src' => self::ARTICLE, 'main' => true, 'duration' => 199.94], ['src' => '/b.mp3', 'main' => true]], $chapters);
        self::assertSame(199.94, self::data(Chapters::html($chapters))['chapters'][1]['duration'], 'a number in the JSON');
    }

    /** @return array<string, array{float|null}> */
    public static function unknownLengths(): array
    {
        return ['not found' => [null], 'zero' => [0.0], 'negative' => [-1.0], 'infinite' => [INF], 'not a number' => [NAN]];
    }

    #[DataProvider('unknownLengths')]
    public function test_withDuration_unknownLength_noDuration(?float $seconds): void
    {
        $chapters = [['src' => self::ARTICLE, 'main' => true]];
        self::assertSame($chapters, Chapters::withDuration($chapters, static fn(): ?float => $seconds));
    }

    public function test_withDuration_withoutMain_asksNothing(): void
    {
        self::assertSame([['src' => self::JINGLE]], Chapters::withDuration([['src' => self::JINGLE]], static fn(): ?float => throw new \LogicException('asked')));
    }

    public function test_parse_image_isAnAddress(): void
    {
        self::assertSame(
            [['src' => self::ARTICLE, 'image' => '/img/bees.jpg']],
            Chapters::parse([self::json(['src' => self::ARTICLE, 'image' => '/img/bees.jpg'])]),
        );
        self::assertSame([['src' => self::ARTICLE]], Chapters::parse([self::json(['src' => self::ARTICLE, 'image' => 'javascript:alert(1)'])]));
    }

    public function test_html_noMainWithSound_isEmpty(): void
    {
        self::assertSame('', Chapters::html([]));
        self::assertSame('', Chapters::html([['src' => self::JINGLE, 'title' => 'Intro']]));
        self::assertSame('', Chapters::html(Chapters::parse([self::json(['src' => '', 'main' => '1']), self::json(['src' => self::JINGLE])])));
    }

    public function test_html_titleCanNotCloseTheScript(): void
    {
        // an escaped title is decoded to the plain text, which then must not close the script
        $title = '&lt;/script&gt;&lt;script&gt;alert(1)&lt;/script&gt;&lt;!-- \' " &amp; ' . "\u{2028}";
        $html  = Chapters::html(Chapters::parse([self::json(['src' => self::ARTICLE, 'title' => $title, 'main' => '1'])]));

        self::assertSame(1, preg_match('~<script type="application/json">(.*?)</script>~s', $html, $m));
        self::assertStringNotContainsString('<', $m[1]);
        self::assertStringNotContainsString('>', $m[1]);
        self::assertSame(1, substr_count($html, '<script'), 'only the JSON block');
        self::assertSame(1, substr_count($html, '</script>'), 'only the JSON block');
        self::assertSame('</script><script>alert(1)</script><!-- \' " & ' . "\u{2028}", self::data($html)['chapters'][0]['title']);
    }

    public function test_html_fallbackAudioIsTheMainChapter(): void
    {
        $html = Chapters::html(Chapters::parse([
            self::json(['src' => self::JINGLE, 'title' => 'Intro']),
            self::json(['src' => 'https://example.org/a.mp3?x=1&y="2"', 'title' => 'Article', 'main' => '1']),
        ]));

        self::assertStringStartsWith('<aa-audio>', $html);
        self::assertStringEndsWith('</aa-audio>', $html);
        self::assertStringContainsString('<audio controls preload="none" src="https://example.org/a.mp3?x=1&amp;y=&quot;2&quot;"></audio>', $html);
    }

    public function test_html_fallbackAudio_nonAsciiAddressIsPercentEncoded(): void
    {
        $html = Chapters::html([['src' => '/zvuk/příliš.mp3', 'main' => true]]);
        self::assertStringContainsString('src="/zvuk/p%C5%99%C3%ADli%C5%A1.mp3"', $html);
    }

    public function test_html_adKeptOnlyWithMain(): void
    {
        self::assertSame('', Chapters::html([['ad' => true]]));

        $data = self::data(Chapters::html([['ad' => true], ['src' => self::ARTICLE, 'main' => true]]));
        self::assertSame([['ad' => true], ['src' => self::ARTICLE, 'main' => true]], $data['chapters']);
    }

    public function test_html_carriesTheControlTexts(): void
    {
        $texts = self::data(Chapters::html([['src' => self::ARTICLE, 'main' => true]]))['texts'];
        self::assertSame(
            ['player', 'play', 'pause', 'skip', 'speed', 'position', 'back', 'forward', 'again', 'loading', 'error', 'ended', 'now', 'of', 'paused', 'part', 'parts'],
            array_keys($texts),
        );
        self::assertSame('Part %1 of %2', $texts['part'], 'no plural forms: the player fills in the numbers');
        self::assertSame('Parts: %1', $texts['parts']);
        self::assertSame('Play', $texts['play']);
        self::assertSame('Back %1 seconds', $texts['back'], 'the player fills in its seconds');
        self::assertSame('Forward %1 seconds', $texts['forward']);
        self::assertSame('%1 of %2', $texts['of'], 'the player fills in the positions');
    }

    /** @return array<string, array{string, bool}> */
    public static function cueLists(): array
    {
        return [
            'plain'               => ['<ol class="aa-audio-cues"><li data-at="1">x</li></ol>', true],
            'spaces and newline'  => ["\n  <ol class=\"aa-audio-cues\">\n<li data-at=\"1\">x</li></ol>", true],
            'more classes'        => ['<ol id="n" class="notes aa-audio-cues big">', true],
            'single quotes'       => ["<ol class='aa-audio-cues'>", true],
            'no quotes'           => ['<OL CLASS=aa-audio-cues>', true],
            'other class'         => ['<ol class="aa-audio-cuesx">', false],
            'data-class'          => ['<ol data-class="aa-audio-cues">', false],
            'ul'                  => ['<ul class="aa-audio-cues">', false],
            'text first'          => ['Notes <ol class="aa-audio-cues">', false],
            'a chapter'           => ['{"src":"/a.mp3","title":"<ol class=\"aa-audio-cues\">"}', false],
        ];
    }

    #[DataProvider('cueLists')]
    public function test_isCues_recognisesTheList(string $param, bool $is): void
    {
        self::assertSame($is, Chapters::isCues($param));
    }

    /** the site's HTML goes in unchanged, after the <audio>; in a <template>, as an <ol> would close a <p> around the player */
    public function test_html_writesTheCueListAsItIs(): void
    {
        $cues = '<ol class="aa-audio-cues"><li data-at="0"><b data-part>Bees &amp; honey</b> <a href="https://example.org/a?x=1&amp;y=2">Read</a></li>'
            . '<li data-at="95" data-end="135">Planted <strong>312 000</strong> of a million</li></ol>';
        $html = Chapters::html([['src' => self::ARTICLE, 'main' => true]], "\n" . $cues . "\n");

        self::assertStringEndsWith('<audio controls preload="none" src="' . self::ARTICLE . '"></audio><template class="aa-audio-cues">' . $cues . '</template></aa-audio>', $html);
    }

    public function test_html_withoutCues_noTemplate(): void
    {
        self::assertStringEndsWith('</audio></aa-audio>', Chapters::html([['src' => self::ARTICLE, 'main' => true]], " \n"));
    }

    public function test_html_isTheSameOnEveryCall(): void
    {
        $chapters = [['src' => self::ARTICLE, 'main' => true]];
        self::assertSame(Chapters::html($chapters), Chapters::html($chapters));
    }
}
