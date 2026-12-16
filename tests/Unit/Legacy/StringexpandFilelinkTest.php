<?php

declare(strict_types=1);

/**
 * {filelink:<url>[:<text>[:<text_before>]]} - a link to the file with its type and size. The address and the
 * title are attributes and must keep their quotes inside them; the link text is HTML the template writes.
 */

namespace Tests\Unit\Legacy;

use AA;
use AA\Expand\HttpInclude;
use AA\Http\Response;
use AA_Stringexpand_Filelink;
use AA_Stringexpander;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunClassInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Fixtures\FakeHttp;

#[RunClassInSeparateProcess]
final class StringexpandFilelinkTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        if (!defined('IMG_UPLOAD_URL')) {   // here, in the process of this class only
            define('IMG_UPLOAD_URL', 'https://example.org/img_upload/');
        }
        // loading locsess.php warns about the missing web request
        set_error_handler(static fn(): bool => true);
        try {
            require_once __DIR__ . '/../fixtures/util_shims.php';
            require_once __DIR__ . '/../fixtures/FakeHttp.php';
        } finally {
            restore_error_handler();
        }
    }

    // the size of a file which is not uploaded here is the length of what the web answers
    protected function setUp(): void
    {
        (new \ReflectionProperty(AA::class, 'stringexpander'))->setValue(null, new AA_Stringexpander());
        HttpInclude::useHttp(new FakeHttp([new Response(200, str_repeat('x', 160768))]));
    }

    protected function tearDown(): void
    {
        HttpInclude::useHttp(null);
        (new \ReflectionProperty(AA::class, 'stringexpander'))->setValue(null, null);
    }

    private static function expand(string ...$args): string
    {
        return (new AA_Stringexpand_Filelink([]))->expand(...$args);
    }

    /** @return array{string, string} href and title as the browser reads them */
    private static function attributes(string $html): array
    {
        self::assertSame(1, preg_match('/<a href="([^"]*)" title="([^"]*)">/', $html, $m), $html);
        return array_map(static fn(string $v): string => html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8'), [$m[1], $m[2]]);
    }

    public static function plainCalls(): array
    {
        $info = '&nbsp;<span class="fileinfo">&nbsp;[pdf&nbsp;-&nbsp;157&nbsp;kB]</span>';
        return [
            'address only' => [
                ['https://example.org/files/annual-report.pdf'],
                "<a href=\"https://example.org/files/annual-report.pdf\" title=\"annual-report.pdf [pdf - 157 kB]\">annual-report.pdf</a>$info",
            ],
            'text, text before' => [
                ['https://example.org/files/annual-report.pdf', 'Annual report', 'Download: '],
                "Download: <a href=\"https://example.org/files/annual-report.pdf\" title=\"Annual report [pdf - 157 kB]\">Annual report</a>$info",
            ],
            'query' => [
                ['https://example.org/dl.php?id=5&type=pdf', 'Report'],
                '<a href="https://example.org/dl.php?id=5&amp;type=pdf" title="Report [php - 157 kB]">Report</a>&nbsp;<span class="fileinfo">&nbsp;[php&nbsp;-&nbsp;157&nbsp;kB]</span>',
            ],
        ];
    }

    #[DataProvider('plainCalls')]
    public function test_expand_plainValues_markup(array $args, string $expected): void
    {
        self::assertSame($expected, self::expand(...$args));
    }

    public function test_expand_plainValues_sameAddress(): void
    {
        self::assertSame(['https://example.org/dl.php?id=5&type=pdf', 'Report [php - 157 kB]'], self::attributes(self::expand('https://example.org/dl.php?id=5&type=pdf', 'Report')));
    }

    public static function texts(): array
    {
        return [
            'double quote' => ['say "hi"'],
            'apostrophe'   => ["Bob's"],
            'markup'       => ['<b>bold</b>'],
            'entities'     => ['Bob&apos;s &amp; &quot;co&quot;'],
        ];
    }

    #[DataProvider('texts')]
    public function test_expand_addressAndTitle_keptInTheirAttributes(string $text): void
    {
        $url  = 'https://example.org/dl.php?name=' . $text;
        $html = self::expand($url, $text);
        // entities the template wrote mean their characters, as they did when the values went there raw
        $meant = static fn(string $value): string => htmlspecialchars_decode($value, ENT_QUOTES | ENT_HTML5);
        self::assertSame([$meant($url), $meant("$text [php - 157 kB]")], self::attributes($html));
    }

    /** with no text given the file name is the text - a part of the address, not HTML */
    public function test_expand_noText_fileNameIsText(): void
    {
        $html = self::expand('https://example.org/files/a<b>&c.pdf');

        self::assertStringContainsString('>a&lt;b&gt;&amp;c.pdf</a>', $html);
        self::assertSame('a<b>&c.pdf [pdf - 157 kB]', self::attributes($html)[1]);
    }

    public function test_expand_linkText_isTheTemplateHtml(): void
    {
        self::assertStringContainsString('><b>bold</b></a>', self::expand('https://example.org/files/a.pdf', '<b>bold</b>'));
    }
}
