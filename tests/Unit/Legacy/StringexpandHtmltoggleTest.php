<?php

declare(strict_types=1);

/**
 * {htmltoggle:<text1>:<code1>:<text2>:<code2>[:<position>][:<persistent_id>]} - a link which switches two
 * blocks. The link texts (HTML) and the persistent id are written into the onclick handler, and into a
 * <script> which restores a remembered state: they must reach the script as written, whatever quotes,
 * backslashes or entities they hold.
 */

namespace Tests\Unit\Legacy;

use AA;
use AA_Stringexpand_Htmltoggle;
use AA_Stringexpander;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunClassInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Legacy\Fixtures\InlineJs;

require_once __DIR__ . '/fixtures/InlineJs.php';

#[RunClassInSeparateProcess]
final class StringexpandHtmltoggleTest extends TestCase
{
    use InlineJs;

    public static function setUpBeforeClass(): void
    {
        // loading locsess.php warns about the missing web request
        set_error_handler(static fn(): bool => true);
        try {
            require_once __DIR__ . '/../fixtures/util_shims.php';
        } finally {
            restore_error_handler();
        }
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

    private static function expand(string ...$args): string
    {
        return self::fixedId((new AA_Stringexpand_Htmltoggle([]))->expand(...$args), 'toggle_1_');
    }

    /** the <script> which restores the remembered state */
    private static function script(string $html): string
    {
        self::assertSame(1, preg_match('~<script>( if \\(localStorage.*?)</script>~s', $html, $m), $html);
        return $m[1];
    }

    public static function plainCalls(): array
    {
        return [
            'texts, blocks, bottom' => [
                ['more >>>', 'Econnect', 'less <<<', 'Econnect is ISP for NGOs...', 'bottom'],
                "<div class=\"toggleclass\" id=\"toggle_1_ID\">Econnect</div>\n"
                . "<div class=\"toggleclass\" id=\"toggle_2_ID\" style=\"display:none;\">Econnect is ISP for NGOs...</div>\n"
                . "<a class=\"togglelink\" id=\"toggle_link_ID\" href=\"#\" onclick=\"AA_HtmlToggle('toggle_link_ID', 'more &gt;&gt;&gt;', 'toggle_1_ID', 'less \\x3C\\x3C\\x3C', 'toggle_2_ID'); return false;\">more >>></a>\n",
            ],
            'persistent' => [
                ['Show', '<p>A</p>', 'Hide', '<p>B</p>', '', 'my-toggle'],
                "<a class=\"togglelink\" id=\"toggle_link_ID\" href=\"#\" onclick=\"AA_HtmlToggle('toggle_link_ID', 'Show', 'toggle_1_ID', 'Hide', 'toggle_2_ID', 'my-toggle'); return false;\">Show</a>\n"
                . "<div class=\"toggleclass\" id=\"toggle_1_ID\"><p>A</p></div>\n"
                . "<div class=\"toggleclass\" id=\"toggle_2_ID\" style=\"display:none;\"><p>B</p></div>\n"
                . "<script> if (localStorage['my-toggle'] == '2') AA_HtmlToggle('toggle_link_ID', 'Show', 'toggle_1_ID', 'Hide', 'toggle_2_ID', 'my-toggle'); </script>\n",
            ],
            'default icons, persistent' => [
                ['', '<p>A</p>', '', '<p>B</p>', '', 'faq-1'],
                "<a class=\"togglelink\" id=\"toggle_link_ID\" href=\"#\" onclick=\"AA_HtmlToggle('toggle_link_ID', '\\x3Cspan class=&quot;aa-img-plus&quot;&gt;\\x3Cimg src=&quot;/aa/images/plus.gif&quot; alt=&quot;show&quot; title=&quot;show&quot; width=&quot;15&quot; height=&quot;9&quot; &gt;\\x3C/span&gt;', 'toggle_1_ID', '\\x3Cspan class=&quot;aa-img-minus&quot;&gt;\\x3Cimg src=&quot;/aa/images/minus.gif&quot; alt=&quot;hide&quot; title=&quot;hide&quot; width=&quot;15&quot; height=&quot;9&quot; &gt;\\x3C/span&gt;', 'toggle_2_ID', 'faq-1'); return false;\"><span class=\"aa-img-plus\"><img src=\"/aa/images/plus.gif\" alt=\"show\" title=\"show\" width=\"15\" height=\"9\" ></span></a>\n"
                . "<div class=\"toggleclass\" id=\"toggle_1_ID\"><p>A</p></div>\n"
                . "<div class=\"toggleclass\" id=\"toggle_2_ID\" style=\"display:none;\"><p>B</p></div>\n"
                . "<script> if (localStorage['faq-1'] == '2') AA_HtmlToggle('toggle_link_ID', '\\x3Cspan class=\"aa-img-plus\">\\x3Cimg src=\"/aa/images/plus.gif\" alt=\"show\" title=\"show\" width=\"15\" height=\"9\" >\\x3C/span>', 'toggle_1_ID', '\\x3Cspan class=\"aa-img-minus\">\\x3Cimg src=\"/aa/images/minus.gif\" alt=\"hide\" title=\"hide\" width=\"15\" height=\"9\" >\\x3C/span>', 'toggle_2_ID', 'faq-1'); </script>\n",
            ],
            'same blocks - no link' => [
                ['Show', '<p>A</p>', 'Hide', '<p>A</p>'],
                "<div class=\"toggleclass\" id=\"toggle_1_ID\"><p>A</p></div>\n",
            ],
        ];
    }

    #[DataProvider('plainCalls')]
    public function test_expand_plainValues_markup(array $args, string $expected): void
    {
        self::assertSame($expected, self::expand(...$args));
    }

    /** the call the browser makes from the markup of today's plain calls */
    public static function plainHandlers(): array
    {
        return [
            'angle brackets' => [['more >>>', 'A', 'less <<<', 'B'], ['toggle_link_ID', 'more >>>', 'toggle_1_ID', 'less <<<', 'toggle_2_ID']],
            'persistent'     => [['Show', 'A', 'Hide', 'B', '', 'my-toggle'], ['toggle_link_ID', 'Show', 'toggle_1_ID', 'Hide', 'toggle_2_ID', 'my-toggle']],
            'line breaks'    => [["more\ninfo", 'A', "less\r\ninfo", 'B'], ['toggle_link_ID', 'more info', 'toggle_1_ID', 'less  info', 'toggle_2_ID']],
        ];
    }

    #[DataProvider('plainHandlers')]
    public function test_expand_plainValues_sameCall(array $args, array $expected): void
    {
        self::assertSame($expected, self::jsStrings(self::handler(self::expand(...$args))));
    }

    public static function texts(): array
    {
        return [
            'apostrophe'    => ["Bob's"],
            'double quote'  => ['<b class="x">say "hi"</b>'],
            'backslash'     => ['C:\\temp\\'],
            'end of script' => ['</script><script>alert(1)</script>'],
            'less than'     => ['a < b'],
            'entities'      => ['Bob&apos;s &amp; &quot;co&quot;'],
        ];
    }

    #[DataProvider('texts')]
    public function test_expand_linkTexts_reachTheHandlerAsWritten(string $text): void
    {
        $html = self::expand($text, 'A', "$text 2", 'B');
        self::assertSame(['toggle_link_ID', $text, 'toggle_1_ID', "$text 2", 'toggle_2_ID'], self::jsStrings(self::handler($html)));
    }

    #[DataProvider('texts')]
    public function test_expand_linkTexts_reachTheScriptAsWritten(string $text): void
    {
        $script = self::script(self::expand($text, 'A', "$text 2", 'B', '', 'faq-1'));
        self::assertStringNotContainsStringIgnoringCase('</script', $script);
        self::assertSame(['faq-1', '2', 'toggle_link_ID', $text, 'toggle_1_ID', "$text 2", 'toggle_2_ID', 'faq-1'], self::jsStrings($script));
    }

    #[DataProvider('texts')]
    public function test_expand_persistentId_reachesHandlerAndScriptAsWritten(string $id): void
    {
        $html   = self::expand('Show', 'A', 'Hide', 'B', '', $id);
        $script = self::script($html);
        self::assertSame(['toggle_link_ID', 'Show', 'toggle_1_ID', 'Hide', 'toggle_2_ID', $id], self::jsStrings(self::handler($html)));
        self::assertStringNotContainsStringIgnoringCase('</script', $script);
        self::assertSame([$id, '2', 'toggle_link_ID', 'Show', 'toggle_1_ID', 'Hide', 'toggle_2_ID', $id], self::jsStrings($script));
    }

    public function test_expand_defaultIcons_theScriptGetsTheLinkHtml(): void
    {
        $html = self::expand('', 'A', '', 'B', '', 'faq-1');
        self::assertSame(1, preg_match('~<a [^>]*>(.*)</a>~', $html, $m), $html);
        $strings = self::jsStrings(self::handler($html));
        self::assertSame($m[1], $strings[1]);
        self::assertSame($strings, array_slice(self::jsStrings(self::script($html)), 2, 6));
    }
}
