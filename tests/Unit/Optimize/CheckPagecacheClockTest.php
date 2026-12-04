<?php

declare(strict_types=1);

namespace Tests\Unit\Optimize;

use AA\Cache\PageCache;
use AA\Optimize\CheckPagecacheClock;
use AA\Optimize\Finding;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Rows of the page cache stamped ahead of this server tell that the web servers of one database
 *  disagree on the time by more than the page cache tolerates. */
final class CheckPagecacheClockTest extends TestCase
{
    private const NOW = 1_800_000_000;

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../../include/mgettext.php';
    }

    /** @return array<string, array{int, string}> */
    public static function stamps(): array
    {
        return [
            'empty cache'              => [0, Finding::OK],
            'an old page'              => [self::NOW - 3600, Finding::OK],
            'stored this second'       => [self::NOW, Finding::OK],
            'at the tolerated margin'  => [self::NOW + PageCache::CLOCK_MARGIN, Finding::OK],
            'a second past the margin' => [self::NOW + PageCache::CLOCK_MARGIN + 1, Finding::WARNING],
            'a minute ahead'           => [self::NOW + 60, Finding::WARNING],
        ];
    }

    #[DataProvider('stamps')]
    public function test_assess(int $newest, string $severity): void
    {
        $this->assertSame($severity, CheckPagecacheClock::assess($newest, self::NOW)->severity);
    }

    public function test_assess_tells_how_far_ahead_and_what_to_do(): void
    {
        $finding = CheckPagecacheClock::assess(self::NOW + 60, self::NOW);

        $this->assertStringContainsString('60', $finding->title);
        $this->assertNotSame('', $finding->advice);
    }

    public function test_is_a_cheap_cache_check(): void
    {
        $this->assertSame([CheckPagecacheClock::CHECK_BASIC], CheckPagecacheClock::types());
        $this->assertSame('cache', CheckPagecacheClock::category());
        $this->assertSame(['test'], CheckPagecacheClock::actions());
    }
}
