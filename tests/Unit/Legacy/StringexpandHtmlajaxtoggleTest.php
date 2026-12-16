<?php

declare(strict_types=1);

/**
 * {htmlajaxtoggle:<text1>:<code1>:<text2>:<url>[:<position>]} - a link which switches a block to the content
 * loaded from the address. The link texts (HTML) and the address are written into the onclick handler and
 * must reach it as written, whatever quotes, backslashes or entities they hold.
 */

namespace Tests\Unit\Legacy;

use AA;
use AA_Stringexpand_Htmlajaxtoggle;
use AA_Stringexpander;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunClassInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Legacy\Fixtures\InlineJs;

require_once __DIR__ . '/fixtures/InlineJs.php';

#[RunClassInSeparateProcess]
final class StringexpandHtmlajaxtoggleTest extends TestCase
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
        return self::fixedId((new AA_Stringexpand_Htmlajaxtoggle([]))->expand(...$args), 'toggle_link_');
    }

    public static function plainCalls(): array
    {
        return [
            'top' => [
                ['more >>>', 'Econnect', 'less <<<', '/about-ecn.html', ''],
                "<a class=\"togglelink\" id=\"toggle_link_ID\" href=\"#\" onclick=\"AA_HtmlAjaxToggle('toggle_link_ID', 'more &gt;&gt;&gt;', 'toggle_1_ID', 'less \\x3C\\x3C\\x3C', 'toggle_2_ID', '/about-ecn.html');return false;\">more >>></a>\n"
                . "<div class=\"toggleclass\" id=\"toggle_1_ID\">Econnect</div>\n"
                . "<div class=\"toggleclass\" id=\"toggle_2_ID\" style=\"display:none;\"></div>\n",
            ],
            'bottom, view address' => [
                ['Show', 'Summary', 'Hide', '/aaa/view.php?vid=12&cmd[12]=x-12-abc', 'bottom'],
                "<div class=\"toggleclass\" id=\"toggle_1_ID\">Summary</div>\n"
                . "<div class=\"toggleclass\" id=\"toggle_2_ID\" style=\"display:none;\"></div>\n"
                . "<a class=\"togglelink\" id=\"toggle_link_ID\" href=\"#\" onclick=\"AA_HtmlAjaxToggle('toggle_link_ID', 'Show', 'toggle_1_ID', 'Hide', 'toggle_2_ID', '/aaa/view.php?vid=12&amp;cmd[12]=x-12-abc');return false;\">Show</a>\n",
            ],
            'plain words' => [
                ['Show', 'Summary', 'Hide', '/en/detail.html', ''],
                "<a class=\"togglelink\" id=\"toggle_link_ID\" href=\"#\" onclick=\"AA_HtmlAjaxToggle('toggle_link_ID', 'Show', 'toggle_1_ID', 'Hide', 'toggle_2_ID', '/en/detail.html');return false;\">Show</a>\n"
                . "<div class=\"toggleclass\" id=\"toggle_1_ID\">Summary</div>\n"
                . "<div class=\"toggleclass\" id=\"toggle_2_ID\" style=\"display:none;\"></div>\n",
            ],
        ];
    }

    #[DataProvider('plainCalls')]
    public function test_expand_plainValues_markup(array $args, string $expected): void
    {
        self::assertSame($expected, self::expand(...$args));
    }

    public function test_expand_plainValues_sameCall(): void
    {
        self::assertSame(
            ['toggle_link_ID', 'more >>>', 'toggle_1_ID', 'less <<<', 'toggle_2_ID', '/aaa/view.php?vid=12&cmd[12]=x-12-abc'],
            self::jsStrings(self::handler(self::expand('more >>>', 'Summary', 'less <<<', '/aaa/view.php?vid=12&cmd[12]=x-12-abc', ''))),
        );
    }

    public static function values(): array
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

    #[DataProvider('values')]
    public function test_expand_textsAndAddress_reachTheHandlerAsWritten(string $value): void
    {
        $html = self::expand("$value 1", 'A', "$value 2", "/x.php?a=$value", '');
        self::assertSame(['toggle_link_ID', "$value 1", 'toggle_1_ID', "$value 2", 'toggle_2_ID', '/x.php?a=' . self::meant($value)], self::jsStrings(self::handler($html)));
    }

    public function test_expand_sameCallTwice_ownElementIds(): void
    {
        $args = ['more', 'Summary', 'less', '/en/detail.html', ''];
        self::assertSame(1, preg_match('/id="toggle_link_(\w+)"/', \StrExp('htmlajaxtoggle', $args), $first));
        self::assertSame(1, preg_match('/id="toggle_link_(\w+)"/', \StrExp('htmlajaxtoggle', $args), $second));
        self::assertNotSame($first[1], $second[1]);
    }

    public function test_expand_requiresAaJslib(): void
    {
        self::expand('more', 'Summary', 'less', '/en/detail.html', '');
        self::assertStringContainsString('javascript/aajslib-jquery.min.js', @AA::Stringexpander()->getRequireHead());   // computeRequires() reads unset keys of its own arrays
    }
}
