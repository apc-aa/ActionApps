<?php

declare(strict_types=1);

/**
 * {tableexport:<selector>} - adds an export button to the matched tables by a script in the page foot. The
 * selector is a JavaScript string there and must reach the script as written, whatever quotes or backslashes
 * it holds.
 */

namespace Tests\Unit\Legacy;

use AA;
use AA_Stringexpand_Tableexport;
use AA_Stringexpander;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunClassInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Legacy\Fixtures\InlineJs;

require_once __DIR__ . '/fixtures/InlineJs.php';

#[RunClassInSeparateProcess]
final class StringexpandTableexportTest extends TestCase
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

    /** the code the page foot runs once loaded */
    private static function script(string ...$args): string
    {
        self::assertSame('', (new AA_Stringexpand_Tableexport([]))->expand(...$args));
        $foot = @AA::Stringexpander()->getRequireFoot();   // computeRequires() reads unset keys of its own arrays
        self::assertSame(1, preg_match("~<script> document.addEventListener\\('DOMContentLoaded', function\\(\\) \\{ (.*?) \\}\\); </script>~s", $foot, $m), $foot);
        return $m[1];
    }

    public static function plainCalls(): array
    {
        $dates = "TableExport.prototype.typeConfig.date.assert = function(value){return false;}; \n";
        return [
            'class' => [['.xlsexportable'], $dates . "TableExport(document.querySelectorAll('.xlsexportable'),{ formats: ['xlsx'], position: 'bottom'}); \n"],
            'id'    => [['#report table'], $dates . "TableExport(document.querySelectorAll('#report table'),{ formats: ['xlsx'], position: 'bottom'}); \n"],
        ];
    }

    #[DataProvider('plainCalls')]
    public function test_expand_plainValues_script(array $args, string $expected): void
    {
        self::assertSame($expected, self::script(...$args));
    }

    public static function selectors(): array
    {
        return [
            'apostrophe'    => ["table[data-x='y']"],
            'double quote'  => ['table[title="b"]'],
            'backslash'     => ['#a\\:b'],
            'end of script' => ['</script><script>alert(1)</script>'],
            'less than'     => ['a < b'],
            'entities'      => ['Bob&apos;s &amp; &quot;co&quot;'],
        ];
    }

    #[DataProvider('selectors')]
    public function test_expand_selector_reachesTheScriptAsWritten(string $selector): void
    {
        $script = self::script($selector);
        self::assertStringNotContainsStringIgnoringCase('</script', $script);
        self::assertSame([$selector, 'xlsx', 'bottom'], self::jsStrings($script));
    }

    public function test_expand_noSelector_addsNothing(): void
    {
        self::assertSame('', (new AA_Stringexpand_Tableexport([]))->expand(''));
        self::assertStringNotContainsString('TableExport', @AA::Stringexpander()->getRequireFoot());
    }
}
