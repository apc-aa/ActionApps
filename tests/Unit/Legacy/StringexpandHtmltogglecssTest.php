<?php

declare(strict_types=1);

/**
 * {htmltogglecss:<text1>:<text2>:<css_rule>[:<is_on>]} - a link which shows and hides the elements the rule
 * matches. The link texts (HTML) and the rule are written into the onclick handler and must reach it as
 * written, whatever quotes, backslashes or entities they hold.
 */

namespace Tests\Unit\Legacy;

use AA;
use AA_Stringexpand_Htmltogglecss;
use AA_Stringexpander;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunClassInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Legacy\Fixtures\InlineJs;

require_once __DIR__ . '/fixtures/InlineJs.php';

#[RunClassInSeparateProcess]
final class StringexpandHtmltogglecssTest extends TestCase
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
        return self::fixedId((new AA_Stringexpand_Htmltogglecss([]))->expand(...$args), 'toggle_link_');
    }

    public static function plainCalls(): array
    {
        return [
            'id' => [
                ['+', '-', '#id82422'],
                "<a class=\"togglelink\" id=\"toggle_link_ID\" href=\"#\" onclick=\"AA_HtmlToggleCss('toggle_link_ID', '+', '-', '#id82422');return false;\">+</a>\n",
            ],
            'descendant rule, on' => [
                ['Details', 'Less', '#my-page div.details', '1'],
                "<a class=\"togglelink is-on\" id=\"toggle_link_ID\" href=\"#\" onclick=\"AA_HtmlToggleCss('toggle_link_ID', 'Details', 'Less', '#my-page div.details');return false;\">Less</a>\n",
            ],
            'child rule' => [
                ['more >>', '<< less', '#menu > li.sub'],
                "<a class=\"togglelink\" id=\"toggle_link_ID\" href=\"#\" onclick=\"AA_HtmlToggleCss('toggle_link_ID', 'more &gt;&gt;', '\\x3C\\x3C less', '#menu &gt; li.sub');return false;\">more >></a>\n",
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
        self::assertSame(['toggle_link_ID', 'more >>', '<< less', '#menu > li.sub'], self::jsStrings(self::handler(self::expand('more >>', '<< less', '#menu > li.sub'))));
    }

    public function test_expand_noRule_isEmpty(): void
    {
        self::assertSame('', (new AA_Stringexpand_Htmltogglecss([]))->expand('+', '-', ''));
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
    public function test_expand_textsAndRule_reachTheHandlerAsWritten(string $value): void
    {
        $html = self::expand("$value 1", "$value 2", $value);
        self::assertSame(['toggle_link_ID', "$value 1", "$value 2", self::meant($value)], self::jsStrings(self::handler($html)));
    }
}
