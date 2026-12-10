<?php

declare(strict_types=1);

namespace AA\Tts;

use AA\Credential\Secret;
use AA\Later\LaterInterface;
use AA\Later\Toexecute;
use AA_Slice;

/**
 * The queue task reading one field of one item aloud. The object holds nothing: the item, the field and the
 * attempt travel in the params of the queue row, and the converter is built with its services when it runs.
 */
final class Job implements LaterInterface
{
    /** Below mail (90 to 105) and the tasks an editor waits for: a round of long articles must not hold them back.
     *  The attempts are counted in the params - the queue lowers the priority only of a task that throws. */
    public const PRIORITY = 50;

    /** one task per field and item: storing the item again while it waits adds none */
    public static function selector(string $field_id, string $item_id): string
    {
        return "tts-$field_id-$item_id";
    }

    /** @param array{0?: mixed, 1?: mixed, 2?: mixed} $params item id, field id, attempt */
    public function toexecutelater($params = []): string
    {
        return self::run((array) $params);
    }

    /**
     * @param array<mixed>                                                      $params   item id, field id, attempt
     * @param ?callable(string, string, int, callable(int, int): void): string  $convert  item, field, attempt, requeue - for tests
     * @param ?callable(Job, array<mixed>, string, int, int): mixed             $schedule as Toexecute::later()
     */
    public static function run(array $params, ?callable $convert = null, ?callable $schedule = null): string
    {
        $item_id  = (string) ($params[0] ?? '');
        $field_id = (string) ($params[1] ?? '');
        $attempt  = (int) ($params[2] ?? 0);
        // later(), not laterOnce(): that one sees the row of this very task and would add nothing
        $schedule ??= static fn(Job $job, array $params, string $selector, int $priority, int $time): mixed => (new Toexecute())->later($job, $params, $selector, $priority, $time);
        $requeue  = static function (int $time, int $attempt) use ($schedule, $item_id, $field_id): void {
            $schedule(new self(), [$item_id, $field_id, $attempt], self::selector($field_id, $item_id), self::PRIORITY, $time);
        };
        return ($convert ?? self::convert(...))($item_id, $field_id, $attempt, $requeue);
    }

    /** the service reading with the key */
    public static function provider(#[\SensitiveParameter] Secret $secret): Provider
    {
        return GoogleProvider::withKey($secret);
    }

    /** @param callable(int, int): void $requeue */
    private static function convert(string $item_id, string $field_id, int $attempt, callable $requeue): string
    {
        $converter = new Converter(
            new AaItemAccess(),
            self::provider(...),
            new Budget(),
            static function (string $slice_id): ?AudioFiles {
                $slice = AA_Slice::getModule($slice_id);
                return ($slice instanceof AA_Slice) ? AudioFiles::ofSlice($slice) : null;
            },
            Key::of(...),
            static fn(): float => microtime(true),
            Toexecute::timeLeft(...),
            $requeue,
        );
        return $converter->run($item_id, $field_id, $attempt);
    }
}
