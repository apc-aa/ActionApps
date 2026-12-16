<?php

declare(strict_types=1);

/**
 * {htmlajaxtogglecss:<text1>:<text2>:<css_rule_hide>:<url>[:<css_rule_update>]} - a link which shows and hides
 * the elements the rule matches, loading them from the address first. The link texts (HTML), the rules and
 * the address are written into the onclick handler and must reach it as written, whatever quotes,
 * backslashes or entities they hold.
 */

namespace Tests\Unit\Legacy;

use AA;
use AA_Stringexpand_Htmlajaxtogglecss;
use AA_Stringexpander;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunClassInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Legacy\Fixtures\InlineJs;

require_once __DIR__ . '/fixtures/InlineJs.php';

#[RunClassInSeparateProcess]
final class StringexpandHtmlajaxtogglecssTest extends TestCase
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
        return self::fixedId((new AA_Stringexpand_Htmlajaxtogglecss([]))->expand(...$args), 'toggle_link_');
    }

    public static function plainCalls(): array
    {
        return [
            'one rule' => [
                ['+', '-', '#id_123', '/apc-aa/view.php?vid=33&cmd[33]=x-33-123'],
                "<a class=\"togglelink\" id=\"toggle_link_ID\" href=\"#\" onclick=\"AA_HtmlAjaxToggleCss('toggle_link_ID', '+', '-', '#id_123', '/apc-aa/view.php?vid=33&amp;cmd[33]=x-33-123', '#id_123');return false;\">+</a>\n",
            ],
            'update rule' => [
                ['more', 'less', 'tr.row5', '/aaa/view.php?vid=33&cmd[33]=x-33-5', 'tr.row5 td'],
                "<a class=\"togglelink\" id=\"toggle_link_ID\" href=\"#\" onclick=\"AA_HtmlAjaxToggleCss('toggle_link_ID', 'more', 'less', 'tr.row5', '/aaa/view.php?vid=33&amp;cmd[33]=x-33-5', 'tr.row5 td');return false;\">more</a>\n",
            ],
            'address without query' => [
                ['Show', 'Hide', '.details', '/en/details.html'],
                "<a class=\"togglelink\" id=\"toggle_link_ID\" href=\"#\" onclick=\"AA_HtmlAjaxToggleCss('toggle_link_ID', 'Show', 'Hide', '.details', '/en/details.html', '.details');return false;\">Show</a>\n",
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
            ['toggle_link_ID', 'more', 'less', 'tr.row5', '/aaa/view.php?vid=33&cmd[33]=x-33-5', 'tr.row5 td'],
            self::jsStrings(self::handler(self::expand('more', 'less', 'tr.row5', '/aaa/view.php?vid=33&cmd[33]=x-33-5', 'tr.row5 td'))),
        );
    }

    public function test_expand_noRule_isEmpty(): void
    {
        self::assertSame('', (new AA_Stringexpand_Htmlajaxtogglecss([]))->expand('+', '-', '', '/x.html'));
    }

    public static function values(): array
    {
        return [
            'apostrophe'    => ["[data-x='y']"],
            'double quote'  => ['a[title="b"]'],
            'backslash'     => ['#a\\:b'],
            'end of script' => ['</script><script>alert(1)</script>'],
            'less than'     => ['a < b'],
            'entities'      => ['Bob&apos;s &amp; &quot;co&quot;'],
        ];
    }

    #[DataProvider('values')]
    public function test_expand_textsRulesAddress_reachTheHandlerAsWritten(string $value): void
    {
        $html = self::expand("$value 1", "$value 2", "$value h", "/x.php?a=$value", "$value u");
        self::assertSame(['toggle_link_ID', "$value 1", "$value 2", self::meant("$value h"), self::meant("/x.php?a=$value"), self::meant("$value u")], self::jsStrings(self::handler($html)));
    }

    public function test_expand_requiresAaJslib(): void
    {
        self::expand('more', 'less', 'tr.row5', '/aaa/view.php?vid=33');
        self::assertStringContainsString('javascript/aajslib-jquery.min.js', @AA::Stringexpander()->getRequireHead());   // computeRequires() reads unset keys of its own arrays
    }
}
