<?php

declare(strict_types=1);

namespace Tests\Unit\Optimize;

use AA\Cache\PageCache;
use AA\Optimize\CheckPagecacheInvalidation;
use AA\Optimize\Finding;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The page cache compares times written by the web servers of one database, and needs the time of an
 *  invalidation written - neither failure shows anywhere else. */
final class CheckPagecacheInvalidationTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../../include/mgettext.php';
    }

    /** @return array<string, array{float, string}>  seconds ahead of the database server, severity */
    public static function skews(): array
    {
        $half = PageCache::CLOCK_MARGIN / 2;
        return [
            'the same time'           => [0.004, Finding::OK],
            'half the margin ahead'   => [$half, Finding::OK],
            'half the margin behind'  => [-$half, Finding::OK],
            'past half the margin'    => [$half + 0.2, Finding::WARNING],
            'behind past half of it'  => [-$half - 0.2, Finding::WARNING],
            'a minute behind'         => [-60.0, Finding::WARNING],
        ];
    }

    #[DataProvider('skews')]
    public function test_assessClock(float $skew, string $severity): void
    {
        $this->assertSame($severity, CheckPagecacheInvalidation::assessClock($skew)->severity);
    }

    public function test_assessClock_tells_the_direction_and_what_to_do(): void
    {
        $ahead  = CheckPagecacheInvalidation::assessClock(5.26);
        $behind = CheckPagecacheInvalidation::assessClock(-5.26);

        $this->assertStringContainsString('5.3 s ahead', $ahead->title);
        $this->assertStringContainsString('5.3 s behind', $behind->title);
        $this->assertNotSame('', $ahead->advice);
        $this->assertSame('clock', $ahead->key);
    }

    public function test_assessMarks_nothing_logged_is_no_finding(): void
    {
        $this->assertNull(CheckPagecacheInvalidation::assessMarks([]));
    }

    public function test_assessMarks_tells_on_how_many_days_and_when(): void
    {
        $finding = CheckPagecacheInvalidation::assessMarks([
            ['selector' => 'mark', 'days' => '3', 'first' => '1800000000', 'last' => '1800200000', 'params' => 'M=aa'],
        ]);

        $this->assertSame(Finding::WARNING, $finding->severity);
        $this->assertSame(3, $finding->count);
        $this->assertSame(1800000000, $finding->since);
        $this->assertSame(1800200000, $finding->last);
        $this->assertStringContainsString('3 days', $finding->title);
    }

    public function test_is_a_cheap_cache_check(): void
    {
        $this->assertSame([CheckPagecacheInvalidation::CHECK_BASIC], CheckPagecacheInvalidation::types());
        $this->assertSame('cache', CheckPagecacheInvalidation::category());
        $this->assertSame(['test'], CheckPagecacheInvalidation::actions());
    }
}
