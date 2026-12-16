<?php

declare(strict_types=1);

/**
 * {rss2html:<url>[:<count>[:<format>]]} prints the items of a feed through an XSLT format. The feed is
 * somebody else's text: its links go into href and src, so only http(s) and relative addresses may
 * get there. The output is a part of a page - no DOCTYPE. A count or a format that does not work
 * gives what a page can live with, never a fatal error.
 */

namespace Tests\Unit\Legacy;

use AA\Expand\HttpInclude;
use AA\Http\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunClassInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Fixtures\FakeHttp;

#[RunClassInSeparateProcess]
#[RequiresPhpExtension('xsl')]
final class StringexpandRss2htmlTest extends TestCase
{
    private const FEED = '<?xml version="1.0" encoding="utf-8"?><rss version="2.0"><channel><title>T</title><link>https://example.org/</link>'
        . '<item><title>One</title><link>javascript:alert(1)</link><enclosure url="javascript:alert(2)" type="audio/mpeg" length="1"/></item>'
        . '<item><title>Two &amp; more</title><link>https://example.org/two</link><enclosure url="https://example.org/two.mp3" type="audio/mpeg" length="1"/></item>'
        . '<item><title>Three</title><link>/rel/three</link></item>'
        . '</channel></rss>';

    /** @var list<string> PHP warnings and notices of the command */
    private array $warnings = [];

    public static function setUpBeforeClass(): void
    {
        // loading locsess.php warns about the missing web request
        set_error_handler(static fn(): bool => true);
        try {
            require_once __DIR__ . '/../fixtures/util_shims.php';
            require_once __DIR__ . '/../fixtures/FakeHttp.php';
        } finally {
            restore_error_handler();
        }
    }

    protected function setUp(): void
    {
        set_error_handler(function (int $no, string $text, string $file, int $line): bool {
            $this->warnings[] = basename($file) . ":$line $text";
            return true;
        });
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        HttpInclude::useHttp(null);
    }

    public function test_expand_listsTheItems(): void
    {
        $out = self::expand(self::FEED);
        self::assertStringContainsString('<a href="https://example.org/two">Two &amp; more</a>', $out);
        self::assertStringContainsString('<a href="/rel/three">Three</a>', $out);
        self::assertSame(3, substr_count($out, '<li>'));
        self::assertSame([], $this->warnings);
    }

    public function test_expand_isNoDocument(): void
    {
        self::assertStringNotContainsStringIgnoringCase('<!DOCTYPE', self::expand(self::FEED));
    }

    /** @return array<string, array{string}> */
    public static function scripts(): array
    {
        return [
            'javascript'           => ['javascript:alert(1)'],
            'letter case, spaces'  => [" JaVa\tScript:alert(1)"],
            'data'                 => ['data:text/html,<script>alert(1)</script>'],
            'other scheme'         => ['mailto:info@example.org'],
        ];
    }

    #[DataProvider('scripts')]
    public function test_expand_linkOfAnotherScheme_isEmpty(string $link): void
    {
        $out = self::expand(str_replace('javascript:alert(1)', htmlspecialchars($link, ENT_XML1), self::FEED));
        self::assertStringContainsString('<a href="">One</a>', $out);
    }

    public function test_expand_attributeOfAnotherScheme_isEmpty(): void
    {
        $out = self::expand(self::FEED, '', '<p><img src="{enclosure/@url}"/></p>');
        self::assertStringNotContainsString('javascript:', $out);
        self::assertStringContainsString('<img src="https://example.org/two.mp3">', $out);
    }

    /** @return array<string, array{string, int}> */
    public static function counts(): array
    {
        return [
            'none'           => ['', 3],
            'number'         => ['2', 2],
            'zero'           => ['0', 3],
            'decimal'        => ['1.5', 2],   // position() < 2.5
            'leading number' => ['1abc', 1],
            'text'           => ['abc', 3],
        ];
    }

    #[DataProvider('counts')]
    public function test_expand_count(string $count, int $items): void
    {
        self::assertSame($items, substr_count(self::expand(self::FEED, $count), '<li>'));
        self::assertSame([], $this->warnings);
    }

    public function test_expand_formatThatIsNoXml_givesNothing(): void
    {
        self::assertSame('', self::expand(self::FEED, '', '<div><a href="'));
        self::assertSame([], $this->warnings);
    }

    /** feeds that render today stay: libxml reads other encodings and an old DOCTYPE, loading nothing it names */
    public function test_expand_feedInAnotherEncodingOrWithDoctype_isShown(): void
    {
        $doctype = '<!DOCTYPE rss PUBLIC "-//Netscape Communications//DTD RSS 0.91//EN" "http://my.netscape.com/publish/formats/rss-0.91.dtd">';
        self::assertSame(3, substr_count(self::expand(str_replace('encoding="utf-8"', 'encoding="windows-1250"', self::FEED)), '<li>'));
        self::assertSame(3, substr_count(self::expand(str_replace('<rss', $doctype . '<rss', self::FEED)), '<li>'));
    }

    private static function expand(string $feed, string $count = '', string $format = ''): string
    {
        HttpInclude::useHttp(new FakeHttp([new Response(200, $feed)]));
        return (new \AA_Stringexpand_Rss2html([]))->expand('https://example.org/feed', $count, $format);
    }
}
