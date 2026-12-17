<?php

declare(strict_types=1);

namespace Tests\Unit\Optimize;

use AA\Optimize\CheckSeoLocks;
use AA\Optimize\Finding;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A lock of a SEO Name field (seo:<source>:<lock>) with an alias the slice does not have holds from the start,
 * so State Check lists it.
 */
final class CheckSeoLocksTest extends TestCase
{
    private const SLICE = '11111111111111111111111111111111';

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../fixtures/util_shims.php';   // _m(), safe()
    }

    public static function unknownProvider(): array
    {
        $known = ['_#HEADLINE', '_#SEO_LOCK'];
        return [
            'known alias'          => ['_#SEO_LOCK', $known, []],
            'unknown alias'        => ['_#SEO_LOKC', $known, ['_#SEO_LOKC']],
            'in an expression'     => ['{ifset:{_#NZADOSTI}:1:{_#SEO_LOCK}}', $known, ['_#NZADOSTI']],
            'counted once'         => ['{ifset:{_#NZADOSTI}:{_#NZADOSTI}}', $known, ['_#NZADOSTI']],
            'no alias'             => ['0', $known, []],
            'alias with #'         => ['{_#SEO#LOCK}', $known, ['_#SEO#LOCK']],
        ];
    }

    #[DataProvider('unknownProvider')]
    public function test_unknownAliases(string $lock, array $known, array $unknown): void
    {
        $this->assertSame($unknown, CheckSeoLocks::unknownAliases($lock, $known));
    }

    public function test_findingsFor_noSuchField_ok(): void
    {
        [$finding] = CheckSeoLocks::findingsFor([], static fn(string $id, bool $link): string => $id);

        $this->assertSame(Finding::OK, $finding->severity);
    }

    public function test_findingsFor_unknownAlias_listed(): void
    {
        [$finding] = CheckSeoLocks::findingsFor(
            [['slice' => self::SLICE, 'field' => 'seo.............', 'aliases' => ['_#NZADOSTI', '_#X<Y_____']]],
            static fn(string $id, bool $link): string => ($link ? 'link:' : '') . $id,
        );

        $this->assertSame(Finding::WARNING, $finding->severity);
        $this->assertSame(_m('%1 address locks use an alias the slice does not have', [1]), $finding->title);
        $this->assertSame('link:' . self::SLICE, $finding->evidence[0][_m('Slice')]);
        $this->assertSame('_#NZADOSTI, _#X&lt;Y_____', $finding->evidence[0][_m('Aliases')]);
    }
}
