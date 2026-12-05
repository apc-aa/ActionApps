<?php

declare(strict_types=1);

/**
 * {safetext:<text>} - the text of a value for <title>, content="" or alt="": the same result
 * for an alias which returns escaped text, for a raw value and for an HTML field.
 */

namespace Tests\Unit\Legacy;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunClassInSeparateProcess;
use PHPUnit\Framework\TestCase;

#[RunClassInSeparateProcess]
final class StringexpandSafetextTest extends TestCase
{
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

    private static function safetext(string $text): string
    {
        return (new \AA_Stringexpand_Safetext([]))->expand($text);
    }

    /** @return array<string, array{string, string}> */
    public static function values(): array
    {
        return [
            'raw value'         => ['Kniha "Válka" & \'mír\'', 'Kniha &quot;Válka&quot; &amp; &apos;mír&apos;'],
            'escaped by alias'  => ['Kniha &quot;Válka&quot; &amp; &apos;mír&apos;', 'Kniha &quot;Válka&quot; &amp; &apos;mír&apos;'],
            'numeric entities'  => ['&#39;x&#x27; &#8222;y&#8220;', '&apos;x&apos; „y“'],
            'html field'        => ['<p>Kniha <b>"Válka"</b> &amp;&nbsp;mír</p>', 'Kniha &quot;Válka&quot; &amp; mír'],
            'multi-line by f_t' => ["první<br />\ndruhý", 'první druhý'],
            'escaped tag stays' => ['a &lt;b&gt; c', 'a &lt;b&gt; c'],
            'attribute breaker' => ['x" onmouseover="alert(1)', 'x&quot; onmouseover=&quot;alert(1)'],
            'empty'             => ['', ''],
        ];
    }

    #[DataProvider('values')]
    public function test_expand_givesTextEscapedOnce(string $text, string $expected): void
    {
        $this->assertSame($expected, self::safetext($text));
    }

    #[DataProvider('values')]
    public function test_expand_twice_isTheSameAsOnce(string $text, string $expected): void
    {
        $this->assertSame($expected, self::safetext(self::safetext($text)));
    }

    #[DataProvider('values')]
    public function test_expand_neverLeavesMarkupCharacters(string $text): void
    {
        $this->assertDoesNotMatchRegularExpression('/[<>"\']/', self::safetext($text));
    }

    /** the template is expanded as a whole: the alias is escaped by f_t before {safetext} gets it */
    public function test_expand_aroundAnAlias_inATemplate(): void
    {
        $aliases = (new \AA_Aliases())->addAlias(new \AA_Alias('_#HEADLINE', 'f_t', 'headline........'));
        $item    = new \AA_Item([
            'id..............' => [['value' => md5('x'), 'flag' => 0]],
            'headline........' => [['value' => 'Kniha "Válka" & mír', 'flag' => 0]],
        ], $aliases);
        $this->assertSame(
            '<meta name="description" content="Kniha &quot;Válka&quot; &amp; mír - Web">',
            \AA::Un('<meta name="description" content="{safetext:{_#HEADLINE}} - Web">', '', $item),
        );
    }
}
