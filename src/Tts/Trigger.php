<?php

declare(strict_types=1);

namespace AA\Tts;

use AA\Later\Toexecute;
use AA\Util\FatalLogger;
use AA_Fields;
use AA_Slice;

/** A stored item queues the reading of each of its fields read aloud. Whether and what to read decides the task,
 *  when it runs - here nothing of the item is evaluated, the editor waits for this. */
final class Trigger
{
    /**
     * @param ?callable(Job, array<mixed>, string, int, int): mixed $schedule as Toexecute::laterOnce() - for tests
     * @param ?AA_Fields                                            $fields   of the slice - for tests; storeItem() has them loaded already
     */
    public static function itemStored(string $slice_id, string $item_id, ?callable $schedule = null, ?AA_Fields $fields = null): void
    {
        try {
            if ($fields === null) {
                $slice = AA_Slice::getModule($slice_id);
                if (!$slice instanceof AA_Slice) {
                    return;
                }
                $fields = $slice->getFields();
            }
            // earlier: a task waiting for the next month (the cap) or a retry must not hold back the new text
            $schedule ??= static function (Job $job, array $params, string $selector, int $priority, int $time): void {
                (new Toexecute())->laterOnce($job, $params, $selector, $priority, $time, earlier: true);
            };
            foreach (Setting::fieldIds($fields) as $field_id) {
                $field   = $fields->getField($field_id);
                $setting = ($field === null) ? null : Setting::ofField($field);
                if ($setting !== null) {
                    $schedule(new Job(), [$item_id, $field_id, 0], Job::selector($field_id, $item_id), Job::PRIORITY, time() + $setting->delay);
                }
            }
        } catch (\Throwable $e) {
            // the item is stored already - the editor must not see it fail for the audio
            FatalLogger::caught('Text to speech of item ' . $item_id, $e);
        }
    }
}
