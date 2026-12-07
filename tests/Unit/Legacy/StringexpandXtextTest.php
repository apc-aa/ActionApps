<?php

declare(strict_types=1);

/**
 * {xtext:<expression>:<default>} - an alias of the current page item as text for <title> or content="",
 * or the default text when the page has no such value.
 */

namespace Tests\Unit\Legacy;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunClassInSeparateProcess;
use PHPUnit\Framework\TestCase;

#[RunClassInSeparateProcess]
final class StringexpandXtextTest extends TestCase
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

    /** {xtext} whose page item gives $page_value for any expression */
    private static function xtext(string $page_value): \AA_Stringexpand_Xtext
    {
        return new class ($page_value) extends \AA_Stringexpand_Xtext {
            public function __construct(private string $page_value)
            {
                parent::__construct([]);
            }

            protected function pageValue(string $expression): string
            {
                return $this->page_value;
            }
        };
    }

    /** @return array<string, array{string, string, string}> */
    public static function values(): array
    {
        return [
            'value'                  => ['Kniha "Válka" & mír', 'Web', 'Kniha &quot;Válka&quot; &amp; mír'],
            'value escaped by alias' => ['Kniha &quot;Válka&quot;', 'Web', 'Kniha &quot;Válka&quot;'],
            'value with tags'        => ['<p>Kniha <b>Válka</b></p>', 'Web', 'Kniha Válka'],
            'no item, no value'      => ['', 'Jezdecká "škola"', 'Jezdecká &quot;škola&quot;'],
            'only spaces'            => ["  \n ", 'Web', 'Web'],
            'empty HTML field'       => ['<p>&nbsp;</p>', 'Web', 'Web'],
            'alias the slice lacks'  => ['_#HEAD_KEY', 'Horses, riding', 'Horses, riding'],
            'alias the slice lacks, with text' => ['Web - _#HEAD_TIT', 'Horses', 'Web - _#HEAD_TIT'],   // as {ifset}: only the alias alone is empty
            'no default'             => ['', '', ''],
            'default with tags'      => ['', '<b>Web</b> & <i>škola</i>', 'Web &amp; škola'],
        ];
    }

    #[DataProvider('values')]
    public function test_expand_givesSafeTextOfTheValueOrTheDefault(string $page_value, string $default, string $expected): void
    {
        $this->assertSame($expected, self::xtext($page_value)->expand('_#HEAD_KEY', $default));
    }

    /** the template is expanded as a whole: the default may stand on its own line, as in a spot */
    public function test_expand_inATemplate_trimsTheParameters(): void
    {
        $this->assertSame('<title>Web</title>', \AA::Un("<title>{xtext:\n    _#HEAD_TIT:\n    Web\n}</title>"));
    }

    /** outside the site module (view.php, admin) there is no page item: the default */
    public function test_expand_withoutARouter_givesTheDefault(): void
    {
        $before = $GLOBALS['apc_state'] ?? null;
        unset($GLOBALS['apc_state']);
        try {
            $this->assertSame('Web &amp; škola', (new \AA_Stringexpand_Xtext([]))->expand('_#HEAD_TIT', 'Web & škola'));
        } finally {
            if ($before !== null) {
                $GLOBALS['apc_state'] = $before;
            }
        }
    }
}
