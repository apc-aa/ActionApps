<?php

declare(strict_types=1);

namespace Tests\Unit\Tts;

use AA\Credential\Secret;
use AA\Tts\GoogleProvider;
use AA\Tts\Job;
use PHPUnit\Framework\TestCase;

/** The queue row of reading one field of one item aloud. */
final class JobTest extends TestCase
{
    private const ITEM  = '0123456789abcdef0123456789abcdef';
    private const FIELD = 'text...........1';

    public function test_selector_namesFieldAndItem(): void
    {
        $this->assertSame('tts-' . self::FIELD . '-' . self::ITEM, Job::selector(self::FIELD, self::ITEM));
    }

    public function test_job_survivesSerialization_andCarriesNoIds(): void
    {
        $serialized = serialize(new Job());

        $this->assertSame('O:' . strlen(Job::class) . ':"' . Job::class . '":0:{}', $serialized);
        $this->assertInstanceOf(Job::class, unserialize($serialized));
    }

    public function test_job_passesItemFieldAndAttemptToConverter(): void
    {
        $calls   = [];
        $convert = static function (string $item_id, string $field_id, int $attempt, callable $requeue) use (&$calls): string {
            $calls[] = [$item_id, $field_id, $attempt];
            return 'done';
        };

        $message = Job::run([self::ITEM, self::FIELD, 3], $convert, static fn() => null);

        $this->assertSame('done', $message);
        $this->assertSame([[self::ITEM, self::FIELD, 3]], $calls);
    }

    public function test_job_requeue_usesLaterWithTheSameSelector(): void
    {
        $later   = [];
        $convert = static function (string $item_id, string $field_id, int $attempt, callable $requeue): string {
            $requeue(1_800_000_000, $attempt + 1);
            return 'again later';
        };
        $schedule = static function (object $job, array $params, string $selector, int $priority, int $time) use (&$later): void {
            $later[] = [$job, $params, $selector, $priority, $time];
        };

        Job::run([self::ITEM, self::FIELD, 2], $convert, $schedule);

        $this->assertCount(1, $later);
        [$job, $params, $selector, $priority, $time] = $later[0];
        $this->assertInstanceOf(Job::class, $job);
        $this->assertSame([self::ITEM, self::FIELD, 3], $params);
        $this->assertSame(Job::selector(self::FIELD, self::ITEM), $selector);
        $this->assertSame(Job::PRIORITY, $priority);
        $this->assertSame(1_800_000_000, $time);
    }

    public function test_priority_belowMail_aboveZero(): void
    {
        // the queue runs the higher priority first; 0 retires a task; mail is queued at 90 to 105
        $this->assertGreaterThan(0, Job::PRIORITY);
        $this->assertLessThan(90, Job::PRIORITY);
    }

    public function test_job_buildsTheGoogleProvider(): void
    {
        $this->assertInstanceOf(GoogleProvider::class, Job::provider(new Secret('a key')));
    }
}
