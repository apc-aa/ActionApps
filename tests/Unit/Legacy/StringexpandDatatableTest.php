<?php

declare(strict_types=1);

/**
 * {datatable[:<selector>[:<options>]]} - makes DataTables of the matched tables by a script in the page foot.
 * The selector is a JavaScript string there and must reach the script as written, whatever quotes or
 * backslashes it holds; the options are JavaScript the template writes, and are kept as they are.
 */

namespace Tests\Unit\Legacy;

use AA;
use AA_Stringexpand_Datatable;
use AA_Stringexpander;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunClassInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Legacy\Fixtures\InlineJs;

require_once __DIR__ . '/fixtures/InlineJs.php';

#[RunClassInSeparateProcess]
final class StringexpandDatatableTest extends TestCase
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
        self::assertSame('', (new AA_Stringexpand_Datatable([]))->expand(...$args));
        $foot = @AA::Stringexpander()->getRequireFoot();   // computeRequires() reads unset keys of its own arrays
        self::assertSame(1, preg_match("~<script> document.addEventListener\\('DOMContentLoaded', function\\(\\) \\{ (.*?) \\}\\); </script>~s", $foot, $m), $foot);
        return $m[1];
    }

    public static function plainCalls(): array
    {
        return [
            'default' => [[], "$('.datatable').DataTable();\n"],
            'id'      => [['#mytable'], "$('#mytable').DataTable();\n"],
            'options' => [['#mytable', '{ paging:false, info:false }'], "$('#mytable').DataTable({ paging:false, info:false });\n"],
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
        self::assertSame([$selector], self::jsStrings($script));
    }

    public function test_expand_options_keptAsWritten(): void
    {
        self::assertSame("$('table[data-x=\\'y\\']').DataTable({ language: { search: 'Find' } });\n", self::script("table[data-x='y']", "{ language: { search: 'Find' } }"));
    }
}
