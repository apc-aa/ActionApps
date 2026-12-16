<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use AA_Stringexpand_Replace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * {replace:pattern:replacement:text} - a pattern PCRE cannot compile (a typo in a template) leaves the text
 * as it is instead of stopping the page.
 */
final class StringexpandReplaceTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        // loading locsess.php warns about the missing web request
        set_error_handler(static fn(): bool => true);
        try {
            require_once __DIR__ . '/../fixtures/util_shims.php';
            require_once __DIR__ . '/fixtures/store_fixtures.php';
            require_once __DIR__ . '/../../../include/stringexpand.php';
        } finally {
            restore_error_handler();
        }
    }

    /** @return iterable<string, array{list<string>, string}> parameters, result */
    public static function replacements(): iterable
    {
        yield 'comment out'         => [['<!-- .* -->', '', 'a<!-- x -->b'], 'ab'];
        yield 'group reference'     => [['(\d+)-(\d+)', '$2-$1', '1-2'], '2-1'];
        yield 'backtick in pattern' => [['`', "'", 'a`b'], "a'b"];
        yield 'no match'            => [['x', 'y', 'abc'], 'abc'];
        yield 'open group'          => [['a(', 'x', 'abc'], 'abc'];
        yield 'bare non-capturing'  => [['(?:', 'x', 'abc'], 'abc'];
        yield 'ending backslash'    => [['a\\', 'x', 'abc'], 'abc'];
    }

    /** @param list<string> $params */
    #[DataProvider('replacements')]
    public function test_expand_replacesOrLeavesTheText(array $params, string $expected): void
    {
        set_error_handler(static fn(): bool => true);  // PCRE warns about a pattern it cannot compile
        try {
            self::assertSame($expected, (new AA_Stringexpand_Replace(null))->expand(...$params));
        } finally {
            restore_error_handler();
        }
    }
}
