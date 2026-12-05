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
        if (!defined('DEFAULT_LANG_INCLUDE')) {   // the charset of a page which sets none is the one of its language
            define('DEFAULT_LANG_INCLUDE', 'en-utf8_news_lang.php');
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
            'less-than is text' => ['Ceny <100 Kč, I <3 Praha, a<b', 'Ceny &lt;100 Kč, I &lt;3 Praha, a'],
            'typed braces stay' => ['{a} b _#HEADLINE c {d}', '{a} b _#HEADLINE c {d}'],
            'typed alias stays' => ['_#HEADLINE b _#ABSTRACT', '_#HEADLINE b _#ABSTRACT'],
            'brace as entity'   => ['&#123;now&#125; a &lbrace;now&rcub;', '&#123;now&#125; a &#123;now&#125;'],
            'alias as entity'   => ['_&#35;HEADLINE &#95;#HEADLINE &lowbar;&num;HEADLINE _#HEAD&#76;INE', '_&#35;HEADLINE _&#35;HEADLINE _&#35;HEADLINE _&#35;HEADLINE'],
            'NUL marks nothing' => ["_\0&#35;HEADLINE \0&#123;now&#125;\0", '_&#35;HEADLINE &#123;now&#125;'],
            'not UTF-8'         => ["P\xF8\xEDli\xB9  \x9Elu\x9Doud\xFD &#123;now&#125;", "P\xF8\xEDli\xB9 \x9Elu\x9Doud\xFD &#123;now&#125;"],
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
        $this->assertDoesNotMatchRegularExpression('/[<>"\'\0]/', self::safetext($text));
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

    /** @return array<string, array{?string, ?string}> */
    public static function pagesInWindows1250(): array
    {
        return [
            'site module page, charset of the module'              => ['windows-1250', 'en-utf8'],
            'view.php or slice.php, charset of the bound language' => [null, 'cz'],
        ];
    }

    /** as the other commands, {safetext} writes the charset of the page: the entity must not come out as UTF-8 */
    #[DataProvider('pagesInWindows1250')]
    public function test_expand_onAPageInAnotherCharset_staysInIt(?string $encoding, ?string $lang): void
    {
        $before = [\AA::$encoding, $GLOBALS['mgettext_lang'] ?? null];
        [\AA::$encoding, $GLOBALS['mgettext_lang']] = [$encoding, $lang];
        try {
            $this->assertSame("P\xF8\xEDli\xB9 \x9A &#9786; _&#35;HEADLINE", self::safetext("<b>P\xF8\xEDli\xB9</b>&nbsp;&scaron; &#9786; _&#35;HEADLINE"));
        } finally {
            [\AA::$encoding, $GLOBALS['mgettext_lang']] = $before;
        }
    }

    /** @return array<string, array{string, string, string}> */
    public static function urlValues(): array
    {
        return [
            'alias, in an attribute' => ['_&#35;FULLTEXT', '<m c="{safetext:{q}}">', '<m c="_&#35;FULLTEXT">'],
            'alias, expanded again'  => ['_&#35;FULLTEXT', '{foreach:{safetext:{q}}:[_#1]}', '[_&#35;FULLTEXT]'],
            'alias, entity inside'   => ['_#FULL&#84;EXT', '<m c="{safetext:{q}}">', '<m c="_&#35;FULLTEXT">'],
            'alias, around a tag'    => ['_<b></b>#FULLTEXT', '<m c="{safetext:{q}}">', '<m c="_&#35;FULLTEXT">'],
            'alias, made by the one dropped behind it' => ['_#X_#ABCDE', '<m c="{safetext:{q}}">', '<m c="_&#35;X_&#35;ABCDE">'],
            'alias, around a NUL'    => ["_#FULL\0TEXT", '{foreach:{safetext:{q}}:[_#1]}', '[_&#35;FULLTEXT]'],
            'command, in an attribute' => ['&#123;now&#125;', '<m c="{safetext:{q}}">', '<m c="&#123;now&#125;">'],
            'command, expanded again'  => ['&#123;now&#125;', '{foreach:{safetext:{q}}:[_#1]}', '[&#123;now&#125;]'],
            'command, in {expand}'     => ['&#123;now&#125;', '{expand:{safetext:{q}}}', '&#123;now&#125;'],
        ];
    }

    /** a value from the URL spells template syntax as entities: decoding must not make it work */
    #[DataProvider('urlValues')]
    public function test_expand_ofAUrlValue_bringsNoTemplateCode(string $value, string $template, string $expected): void
    {
        // als[X_&#35;A] of the URL makes an alias of any name (AA_View::getAliasesFromUrl())
        $aliases = (new \AA_Aliases())->addAlias(new \AA_Alias('_#FULLTEXT', 'f_h', 'full_text.......'))
            ->addAlias(new \AA_Alias('_#X_&#35;A', 'f_h', 'full_text.......'));
        $item    = new \AA_Item([
            'id..............' => [['value' => md5('x'), 'flag' => 0]],
            'full_text.......' => [['value' => 'MARK"', 'flag' => 1]],
        ], $aliases);
        $before = $GLOBALS['als'] ?? null;
        $GLOBALS['als'] = ['q' => $value];
        try {
            $this->assertSame($expected, \AA::Un($template, '', $item));
        } finally {
            $GLOBALS['als'] = $before;
        }
    }
}
