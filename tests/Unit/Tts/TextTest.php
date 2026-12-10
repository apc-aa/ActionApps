<?php

declare(strict_types=1);

namespace Tests\Unit\Tts;

use AA\Tts\Text;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The text a voice reads: no addresses or ornaments, sentences ended, cut into parts the service accepts. */
final class TextTest extends TestCase
{
    public function test_plain_linkKeepsTextDropsAddress(): void
    {
        $this->assertSame('Read the report on our web.', Text::plain('<p>Read <a href="https://example.org/report?a=1&amp;b=2">the report</a> on our web.</p>'));
    }

    /** @return array<string, array{string, string}> */
    public static function bareUrls(): array
    {
        return [
            'in a sentence'       => ['More on https://example.org/a/b?c=d today.', 'More on today.'],
            'ends the sentence'   => ['More on https://example.org/page.', 'More on.'],
            'in brackets'         => ['The report (https://example.org/r) is out.', 'The report is out.'],
            'whole paragraph'     => ['<p>Text.</p><p>http://example.org/</p>', 'Text.'],
            'linked by its URL'   => ['<p>See <a href="https://example.org">https://example.org</a></p>', 'See.'],
        ];
    }

    #[DataProvider('bareUrls')]
    public function test_plain_bareUrlIsDropped(string $html, string $expected): void
    {
        $this->assertSame($expected, Text::plain($html));
    }

    public function test_plain_hrImagesAndRulesVanish(): void
    {
        $html = '<p>First.</p><hr><img src="a.jpg" alt="Photo"><p>-----------</p><p>* * *</p><p>=====</p>'
              . '<p>Second...</p><p>Wow!!!</p>';
        $this->assertSame('First. Second... Wow!!!', Text::plain($html));
    }

    public function test_plain_scriptAndStyleVanish(): void
    {
        $html = '<style>p { color: red; }</style><p>Text.</p><script>var a = "<p>no</p>";</script><p>More.</p><script>unclosed';
        $this->assertSame('Text. More.', Text::plain($html));
    }

    /** @return array<string, array{string, string}> */
    public static function blocks(): array
    {
        return [
            'heading and paragraph' => ['<h2>Heading</h2><p>Body text</p>', 'Heading. Body text.'],
            'list items'            => ['<ul><li>one<li>two</li><li>three!</li></ul>', 'one. two. three!'],
            'line break'            => ['line one<br>line two<br />', 'line one. line two.'],
            'punctuation kept'      => ['<p>Question?</p><p>Note:</p><p>„Quoted.“</p><p>(Aside.)</p>', 'Question? Note: „Quoted.“ (Aside.)'],
            'empty blocks'          => ['<p>&nbsp;</p><p>Text</p><br><br><p> </p>', 'Text.'],
            'inline stays one word' => ['<p><b>N</b>ame and <i>more</i></p>', 'Name and more.'],
            'plain text'            => ["No markup\nat all", 'No markup at all.'],
        ];
    }

    #[DataProvider('blocks')]
    public function test_plain_blockWithoutPunctuationGetsStop(string $html, string $expected): void
    {
        $this->assertSame($expected, Text::plain($html));
    }

    public function test_plain_entitiesAndWhitespace(): void
    {
        $html = "<p>Tom&nbsp;&amp;&#160;Jerry  &mdash;\t&quot;friends&quot;\r\n &#269;esky&hellip; a &lt; b, c &gt; d.</p>";
        $this->assertSame('Tom & Jerry — "friends" česky… a < b, c > d.', Text::plain($html));
    }

    public function test_plain_lessThanWithoutTag_keepsTheRest(): void
    {
        $this->assertSame('Price <100 and more.', Text::plain('<p>Price <100 and more.</p>'));
    }

    public function test_plain_windows1250_comesOutUtf8(): void
    {
        $html = (string) iconv('UTF-8', 'windows-1250', '<p>Příliš žluťoučký kůň – „úpěl“</p>');
        $this->assertSame('Příliš žluťoučký kůň – „úpěl“.', Text::plain($html, 'windows-1250'));
    }

    public function test_plain_invalidUtf8_keepsTheValidText(): void
    {
        $this->assertSame('Žena a muž.', Text::plain("<p>Žena a\xFF muž</p>"));
    }

    public function test_parts_shortText_isOnePart(): void
    {
        $this->assertSame(['Short text. Two sentences.'], Text::parts('Short text. Two sentences.'));
        $this->assertSame([], Text::parts(''));
        $this->assertSame([], Text::parts('   '));
    }

    public function test_parts_splitAtSentenceEnd_eachWithinLimit(): void
    {
        $this->assertSame(['Aaaa bb. Cc dd!', 'Eeee? Ff.'], Text::parts('Aaaa bb. Cc dd! Eeee? Ff.', 15));
        // the sentence end exactly at the limit
        $this->assertSame(['One two three.', 'Four.'], Text::parts('One two three. Four.', 14));
        $this->assertSame(['„Quoted.“', 'Next one.'], Text::parts('„Quoted.“ Next one.', 15));

        $sentence = 'Žluťoučký kůň úpěl ďábelské ódy. ';
        $text     = rtrim(str_repeat($sentence, 400));
        $parts    = Text::parts($text);
        $this->assertGreaterThan(1, count($parts));
        foreach ($parts as $part) {
            $this->assertLessThanOrEqual(4500, strlen($part));
            $this->assertStringEndsWith('ódy.', $part);
        }
    }

    public function test_parts_longSentence_splitsAtCommaThenSpace(): void
    {
        $this->assertSame(['First clause,', 'second clause,', 'third one.'], Text::parts('First clause, second clause, third one.', 16));
        $this->assertSame(['Short.', 'One long', 'sentence', 'without', 'commas.'], Text::parts('Short. One long sentence without commas.', 13));
    }

    public function test_parts_neverInsideMultibyteChar(): void
    {
        $word  = str_repeat('ř', 20);    // 40 bytes, no space to cut at
        $parts = Text::parts($word, 7);
        foreach ($parts as $part) {
            $this->assertTrue(mb_check_encoding($part, 'UTF-8'));
            $this->assertLessThanOrEqual(7, strlen($part));
            $this->assertNotSame('', $part);
        }
        $this->assertSame($word, implode('', $parts));

        // a cut at a space never splits the character before it either
        foreach (Text::parts('čččč řřřř žžžž', 9) as $part) {
            $this->assertTrue(mb_check_encoding($part, 'UTF-8'));
        }
    }

    /** @return array<string, array{string, int}> */
    public static function texts(): array
    {
        return [
            'sentences'      => ['Aaaa bb. Cc dd! Eeee? Ff.', 15],
            'commas'         => ['First clause, second clause, third one.', 16],
            'spaces'         => ['Short. One long sentence without commas.', 13],
            'czech'          => ['Příliš žluťoučký kůň úpěl, ďábelské ódy. Další věta je tady.', 20],
            'within limit'   => ['Just one.', 4500],
        ];
    }

    #[DataProvider('texts')]
    public function test_parts_joinedGiveTheText(string $text, int $max): void
    {
        $parts = Text::parts($text, $max);
        $this->assertSame($text, implode(' ', $parts));
        foreach ($parts as $part) {
            $this->assertLessThanOrEqual($max, strlen($part));
        }
    }

    public function test_fingerprint_changesWithTextAndVoice(): void
    {
        $base = Text::fingerprint('Text.', 'cs-CZ-Wavenet-B');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $base);
        $this->assertSame($base, Text::fingerprint('Text.', 'cs-CZ-Wavenet-B'));
        $this->assertNotSame($base, Text::fingerprint('Text!', 'cs-CZ-Wavenet-B'));
        $this->assertNotSame($base, Text::fingerprint('Text.', 'cs-CZ-Standard-A'));
        $this->assertNotSame(Text::fingerprint('ab', 'c'), Text::fingerprint('a', 'bc'));
    }
}
