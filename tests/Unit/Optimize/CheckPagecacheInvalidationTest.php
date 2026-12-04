<?php

declare(strict_types=1);

namespace Tests\Unit\Optimize;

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
        $max = (float) CheckPagecacheInvalidation::MAX_SKEW;
        return [
            'the same time'          => [0.004, Finding::OK],
            'at the bound ahead'     => [$max, Finding::OK],
            'at the bound behind'    => [-$max, Finding::OK],
            'past the bound'         => [$max + 0.2, Finding::WARNING],
            'behind past the bound'  => [-$max - 0.2, Finding::WARNING],
            'two minutes behind'     => [-120.0, Finding::WARNING],
        ];
    }

    #[DataProvider('skews')]
    public function test_assessClock(float $skew, string $severity): void
    {
        $this->assertSame($severity, CheckPagecacheInvalidation::assessClock($skew)->severity);
    }

    public function test_assessClock_tells_the_direction_and_what_to_do(): void
    {
        $ahead  = CheckPagecacheInvalidation::assessClock(25.26);
        $behind = CheckPagecacheInvalidation::assessClock(-25.26);

        $this->assertStringContainsString('25.3 s ahead', $ahead->title);
        $this->assertStringContainsString('25.3 s behind', $behind->title);
        $this->assertNotSame('', $ahead->advice);
        $this->assertSame('clock', $ahead->key);
    }

    public function test_assess_nothing_logged_is_no_finding(): void
    {
        $this->assertNull(CheckPagecacheInvalidation::assessMarks(null));
        $this->assertNull(CheckPagecacheInvalidation::assessPasses(null));
    }

    /** @return array<string, array{string, string}>  method, key of the finding */
    public static function logged(): array
    {
        return ['a mark not written' => ['assessMarks', 'marks'], 'pages stored faster than deleted' => ['assessPasses', 'passes']];
    }

    #[DataProvider('logged')]
    public function test_assess_logged_failure_tells_on_how_many_days_and_when(string $method, string $key): void
    {
        $finding = CheckPagecacheInvalidation::$method(['selector' => 'x', 'days' => '3', 'first' => '1800000000', 'last' => '1800200000', 'params' => 'M=aa']);

        $this->assertSame(Finding::WARNING, $finding->severity);
        $this->assertSame($key, $finding->key);
        $this->assertSame(3, $finding->count);
        $this->assertSame(1800000000, $finding->since);
        $this->assertSame(1800200000, $finding->last);
        $this->assertStringContainsString('3 days', $finding->title);
        $this->assertNotSame('', $finding->advice);
    }

    public function test_is_a_cheap_cache_check(): void
    {
        $this->assertSame([CheckPagecacheInvalidation::CHECK_BASIC], CheckPagecacheInvalidation::types());
        $this->assertSame('cache', CheckPagecacheInvalidation::category());
        $this->assertSame(['test'], CheckPagecacheInvalidation::actions());
    }
}
