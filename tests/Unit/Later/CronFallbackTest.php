<?php

declare(strict_types=1);

namespace Tests\Unit\Later;

use AA\Later\CronFallback;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The shot stamp only throttles how often a request fires the runner - it must
 * never be able to stop the fallback for good (a stamp nobody deletes, a clock
 * skewed between the GlusterFS nodes, a file PHP cannot read).
 */
final class CronFallbackTest extends TestCase
{
    public static function shotStamps(): array
    {
        return [
            'no stamp yet'                 => [false, true],
            'fired just now'               => [1000, false],
            'fired one second ago'         => [999, false],
            'fired interval - 1 ago'       => [881, false],
            'fired exactly interval ago'   => [880, true],
            'stamp left for years'         => [1, true],
            'another node 5 s ahead'       => [1005, false],
            'future by exactly interval'   => [1120, false],
            'future by more than interval' => [1121, true],
            'stamp touched to 2030'        => [1_900_000_000, true],
        ];
    }

    /** the runner waits till the task it was fired for is due, and never long */
    public function test_dueAt_aSecondAfterTheTaskWasQueued(): void
    {
        $this->assertEqualsWithDelta(1001.1, CronFallback::dueAt(1000, 1000), 0.001, 'queued this second');
        $this->assertEqualsWithDelta(991.1, CronFallback::dueAt(990, 1000), 0.001, 'queued long ago: due already');
        $this->assertEqualsWithDelta(1001.1, CronFallback::dueAt(5000, 1000), 0.001, 'a stamp of a clock ahead does not hold the runner');
    }

    /** the stamp of fireNow() opens the gate once: taken, it is gone */
    public function test_takeAsked_takesTheStampOnce(): void
    {
        $file = sys_get_temp_dir() . '/aa-cron-fallback-test-' . bin2hex(random_bytes(6));
        $this->assertNull(CronFallback::takeAsked($file), 'nobody asked');

        touch($file, 1000);
        $this->assertSame(1000, CronFallback::takeAsked($file));
        $this->assertFileDoesNotExist($file);
        $this->assertNull(CronFallback::takeAsked($file), 'once');
    }

    /** a stamp nobody can remove must not open the gate to every request */
    public function test_takeAsked_stampThatCannotBeRemoved_isIgnored(): void
    {
        if (function_exists('posix_geteuid') && (posix_geteuid() === 0)) {
            $this->markTestSkipped('root removes a file from a read-only directory');
        }
        $dir  = sys_get_temp_dir() . '/aa-cron-fallback-test-' . bin2hex(random_bytes(6));
        $file = $dir . '/stamp';
        mkdir($dir);
        touch($file, 1000);
        chmod($dir, 0o555);
        try {
            $this->assertNull(@CronFallback::takeAsked($file));
            $this->assertFileExists($file);
        } finally {
            chmod($dir, 0o755);
            unlink($file);
            rmdir($dir);
        }
    }

    #[DataProvider('shotStamps')]
    public function test_isShotDue_never_blocks_for_good(int|false $stamp, bool $due): void
    {
        $this->assertSame($due, CronFallback::isShotDue(1000, $stamp, 120));
    }
}
