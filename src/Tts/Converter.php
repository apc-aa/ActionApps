<?php

declare(strict_types=1);

namespace AA\Tts;

use AA\Credential\Secret;

/**
 * One queue task: the field of an item gets the address of an audio file of the item's text, or is emptied.
 * Nothing it does depends on who stored the item - the task decides everything from the item as it is now.
 */
final class Converter
{
    /** a part is read for up to 11 s; a run does not start one it may not finish within the round */
    public const PART_SECONDS = 15;
    /** time of a run outside a queue round */
    public const NO_ROUND_SECONDS = 20;
    /** a busy or failing service is asked again after this, at most ATTEMPTS times in all */
    public const RETRY_SECONDS = 1800;
    public const ATTEMPTS      = 10;

    /** @var callable(Secret): ?Provider */
    private $providers;
    /** @var callable(string): ?AudioFiles */
    private $files;
    /** @var callable(string, string): ?Key */
    private $keys;
    /** @var callable(): float */
    private $clock;
    /** @var callable(): ?float */
    private $timeLeft;
    /** @var callable(int, int): void */
    private $requeue;
    /** this run has queued the task again already */
    private bool $requeued = false;

    /**
     * @param callable(Secret): ?Provider     $providers the service reading with the key; null - no service
     * @param callable(string): ?AudioFiles   $files     audio files of the slice; null - its upload directory is not there
     * @param callable(string, string): ?Key  $keys      as Key::of(): slice, field
     * @param callable(): float               $clock     seconds, as microtime(true)
     * @param callable(): ?float              $timeLeft  as Toexecute::timeLeft(): seconds left in the queue round, null - no round
     * @param callable(int, int): void        $requeue   queues this task again: when, attempt
     */
    public function __construct(
        private readonly ItemAccess $items,
        callable $providers,
        private readonly Budget $budget,
        callable $files,
        callable $keys,
        callable $clock,
        callable $timeLeft,
        callable $requeue,
    ) {
        $this->providers = $providers;
        $this->files     = $files;
        $this->keys      = $keys;
        $this->clock     = $clock;
        $this->timeLeft  = $timeLeft;
        $this->requeue   = $requeue;
    }

    /** @return string what happened, for the log of the queue - never the text or the key */
    public function run(string $item_id, string $field_id, int $attempt = 0): string
    {
        $subject = $this->items->load($item_id, $field_id);
        if ($subject === null) {
            return 'Nothing to do: the item or its field is gone, or the field is not read aloud any more';
        }
        $this->requeued = false;
        $message = $this->decide($subject, $attempt);
        if (!$this->requeued) {
            $this->requeueWhenStored($subject);
        }
        return $message;
    }

    /** @phpstan-impure it may queue the task again */
    private function decide(Subject $subject, int $attempt): string
    {
        [$item_id, $field_id] = [$subject->item_id, $subject->field_id];
        $files = ($this->files)($subject->slice_id);
        if (!$subject->convertible) {
            // nobody else may hear an item hidden from the web: every file of its field goes, whatever the field holds
            $files?->deleteAll($item_id, $field_id);
            return $this->empty($subject, 'the item is not public');
        }
        if (!$this->items->passes($subject)) {
            // the file stays: when the condition holds again, the audio is there without paying
            return $this->empty($subject, 'the condition of the field is not met');
        }
        $text = $this->items->text($subject);
        if ($text === '') {
            return $this->empty($subject, 'the text is empty');
        }
        if ($files === null) {
            return $this->failed($this->noKey($subject), $subject, Budget::FAILED_FILE, 'The upload directory of the slice can not be created');
        }
        // the fingerprint of the voice set, not of the one used - the fallback voice would convert it again and again
        $name   = $files->name($item_id, $field_id, Text::fingerprint($text, $subject->setting->voice));
        $url    = $files->url($name);
        $exists = $files->exists($name);
        if ($exists && ($subject->address === $url)) {
            return 'The audio is up to date';
        }
        if ($exists) {
            // the address was overwritten (an import), the audio is paid already
            return $this->publish($subject, $files, $url, 'existing', '');
        }

        try {
            $key = ($this->keys)($subject->slice_id, $field_id);
        } catch (\UnexpectedValueException) {
            return $this->failed($this->noKey($subject), $subject, Budget::FAILED_KEY, 'The stored key of the field does not open');
        }
        if ($key === null) {
            return $this->failed($this->noKey($subject), $subject, Budget::FAILED_KEY, 'No key for the field');
        }
        $provider = ($this->providers)($key->secret);
        if ($provider === null) {
            return $this->failed($key->id, $subject, Budget::FAILED_PROVIDER, 'No text to speech service');
        }

        return $this->convert($subject, $files, $key, $provider, $name, $url, $text, $attempt);
    }

    /** Reads the text part by part; the parts done are kept, so a run cut by the round or a failure goes on later. */
    private function convert(Subject $subject, AudioFiles $files, Key $key, Provider $provider, string $name, string $url, string $text, int $attempt): string
    {
        $start = ($this->clock)();
        $parts = Text::parts($text);
        $set   = $subject->setting->voice;
        // the parts done by the set voice are in used() already - counted again, the cap would switch to the fallback
        // halfway and the paid parts would be lost
        $missing = 0;
        foreach ($parts as $part) {
            if ($files->part($this->partKey($files, $subject, $part, $set)) === null) {
                $missing += self::chars($part);
            }
        }
        $voice = ($missing === 0) ? $set : Budget::voice($subject->setting, $this->budget->used($key->id, (int) $start), $missing);
        if ($voice === null) {
            $this->queueAgain(Budget::nextMonth((int) $start), 0);
            return $this->failed($key->id, $subject, Budget::FAILED_CAP, 'The monthly limit of characters of the key is reached and the field has no fallback voice - waits for the next month');
        }

        $mp3s  = [];
        $calls = 0;
        foreach ($parts as $i => $part) {
            $part_key = $this->partKey($files, $subject, $part, $voice);
            $mp3      = $files->part($part_key);
            if ($mp3 === null) {
                // the first call always: a task given only the rest of a full round would never move on
                if (($calls > 0) && ($this->secondsLeft($start) < self::PART_SECONDS)) {
                    $this->queueAgain((int) ($this->clock)(), $attempt);
                    return sprintf('Out of time after %d of %d parts - goes on in the next round', $i, count($parts));
                }
                try {
                    $mp3 = $provider->speak($part, $voice);
                } catch (ProviderFailed $e) {
                    return $this->providerFailed($key, $subject, $e->permanent, $e->getMessage(), $attempt);
                } catch (\Throwable $e) {
                    // thrown out, the task would be retried by the queue and paid for again and again
                    return $this->providerFailed($key, $subject, true, 'The service failed: ' . $e::class, $attempt);
                }
                ++$calls;
                // at once: a part paid before a failure counts too, and parallel tasks see it sooner
                $this->budget->record($key->id, self::chars($part), $voice, $subject->item_id, $subject->field_id, $voice !== $set);
                if (!$files->storePart($part_key, $mp3)) {
                    return $this->failed($key->id, $subject, Budget::FAILED_FILE, "A part of the audio file $name can not be stored");
                }
            }
            $mp3s[] = $mp3;
        }
        if (!$files->store($name, AudioFiles::join($mp3s))) {
            return $this->failed($key->id, $subject, Budget::FAILED_FILE, "The audio file $name can not be stored");
        }
        $files->dropParts($subject->item_id, $subject->field_id);
        return $this->publish($subject, $files, $url, 'new', $key->id);
    }

    /** A store during the run queued nothing (the queue still held this task), so the task looks itself.
     *  Only a store counts: an expression whose result changes by itself ({now}) would queue it for ever. */
    private function requeueWhenStored(Subject $subject): void
    {
        $now = $this->items->load($subject->item_id, $subject->field_id);
        if (($now === null) || ($now->last_edit === $subject->last_edit) || ($this->wanted($now) === $now->address)) {
            return;
        }
        $this->queueAgain((int) ($this->clock)() + $now->setting->delay, 0);
    }

    /** the address the field should hold, '' - empty, null - an audio whose address is unknown (no upload directory) */
    private function wanted(Subject $subject): ?string
    {
        if (!$subject->convertible || !$this->items->passes($subject) || (($text = $this->items->text($subject)) === '')) {
            return '';
        }
        $files = ($this->files)($subject->slice_id);
        return ($files === null) ? null : $files->url($files->name($subject->item_id, $subject->field_id, Text::fingerprint($text, $subject->setting->voice)));
    }

    private function queueAgain(int $time, int $attempt): void
    {
        $this->requeued = true;
        ($this->requeue)($time, $attempt);
    }

    /** a permanent failure is never asked again, a passing one at most ATTEMPTS times; the parts done stay */
    private function providerFailed(Key $key, Subject $subject, bool $permanent, string $why, int $attempt): string
    {
        if ($permanent || ($attempt + 1 >= self::ATTEMPTS)) {
            return $this->failed($key->id, $subject, Budget::FAILED_PROVIDER, "The service did not read the text: $why");
        }
        $this->queueAgain((int) ($this->clock)() + self::RETRY_SECONDS, $attempt + 1);
        return sprintf('The service did not read the text: %s - attempt %d of %d, again in %d minutes', $why, $attempt + 1, self::ATTEMPTS, self::RETRY_SECONDS / 60);
    }

    /** seconds left for this run: of the queue round, or of a fixed time outside one */
    private function secondsLeft(float $start): float
    {
        return ($this->timeLeft)() ?? (self::NO_ROUND_SECONDS - (($this->clock)() - $start));
    }

    /** a part of another voice is never mixed in */
    private function partKey(AudioFiles $files, Subject $subject, string $part, string $voice): string
    {
        return $files->name($subject->item_id, $subject->field_id, Text::fingerprint($part, $voice));
    }

    /** the service counts characters, not bytes */
    private static function chars(string $text): int
    {
        return mb_strlen($text, 'UTF-8');
    }

    /** Selector of a failure that has no key: never a selector of a real key, and it names the slice */
    private function noKey(Subject $subject): string
    {
        return 'none:' . $subject->slice_id;
    }

    private function failed(string $key_id, Subject $subject, string $kind, string $message): string
    {
        $this->budget->failure($key_id, $subject->item_id, $subject->field_id, $kind);
        return $message;
    }

    private function empty(Subject $subject, string $why): string
    {
        if ($subject->address === '') {
            // a write would invalidate the cache of the slice for nothing
            return "Nothing to do: $why";
        }
        if (!$this->items->write($subject, '')) {
            return $this->failed($this->noKey($subject), $subject, Budget::FAILED_STORE, "The field can not be emptied ($why)");
        }
        return "The field is emptied: $why";
    }

    /** writes the address, then deletes the previous file of the field - delete() leaves a foreign one alone */
    private function publish(Subject $subject, AudioFiles $files, string $url, string $which, string $key_id): string
    {
        if ($subject->address === $url) {
            // the file was gone; deleting the "previous" one would delete the new one
            return "The $which audio is stored for the address the field holds";
        }
        if (!$this->items->write($subject, $url)) {
            return $this->failed($key_id ?: $this->noKey($subject), $subject, Budget::FAILED_STORE, 'The address of the audio can not be stored in the field');
        }
        if ($subject->address !== '') {
            $files->delete($subject->address, $subject->item_id, $subject->field_id);
        }
        return "The address of the $which audio is stored in the field";
    }
}
