<?php

declare(strict_types=1);

/**
 * The branching editor shows a template as a tree and writes it back (javascript/widgets/aa-branching-core.js,
 * cases in tests/js/aa-branching-cases.json). Here the real expander says that the text it reads and the text
 * it writes give what the tree shows - and that without the {-...} or #: the editor adds, the output would differ.
 */

namespace Tests\Unit\Legacy;

use AA;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunClassInSeparateProcess;
use PHPUnit\Framework\TestCase;

#[RunClassInSeparateProcess]
final class StringexpandBranchingCasesTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../fixtures/util_shims.php';
        // {mlx_view} reads it; a page without a multilingual slice has none, the expander only warns about that
        $GLOBALS['mlxView'] = null;
    }

    /** @return array<string, mixed> */
    private static function load(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/../../js/aa-branching-cases.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, array{string, string}> */
    public static function rewritten(): array
    {
        $cases = self::load();
        $ret   = [];
        foreach ($cases['read'] as $case) {
            if (isset($case['output'])) {
                $ret['read: ' . $case['name']] = [$case['text'], $case['output']];
            }
        }
        foreach ($cases['write'] as $case) {
            if (isset($case['output'])) {
                $ret['write: ' . $case['name']] = [$case['after'], $case['output']];
            }
        }
        return $ret;
    }

    /** @return array<string, array{string, string, string}> */
    public static function bare(): array
    {
        $ret = [];
        foreach (self::load()['write'] as $case) {
            if (isset($case['bare'])) {
                $ret[$case['name']] = [$case['bare']['text'], $case['bare']['output'], $case['output']];
            }
        }
        return $ret;
    }

    #[DataProvider('rewritten')]
    public function test_unalias_expandsTheRewrittenTextAsExpected(string $text, string $output): void
    {
        self::assertSame($output, AA::Un($text));
    }

    #[DataProvider('bare')]
    public function test_unalias_expandsTheTextWithoutTheWrapOtherwise(string $text, string $output, string $wrapped): void
    {
        self::assertSame($output, AA::Un($text));
        self::assertNotSame($wrapped, $output);
    }
}
