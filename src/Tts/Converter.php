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
    /** @var callable(Secret): ?Provider */
    private $providers;
    /** @var callable(string): ?AudioFiles */
    private $files;
    /** @var callable(string, string): ?Key */
    private $keys;

    /**
     * @param callable(Secret): ?Provider     $providers the service reading with the key; null - no service
     * @param callable(string): ?AudioFiles   $files     audio files of the slice; null - its upload directory is not there
     * @param callable(string, string): ?Key  $keys      as Key::of(): slice, field
     */
    public function __construct(
        private readonly ItemAccess $items,
        callable $providers,
        private readonly Budget $budget,
        callable $files,
        callable $keys,
    ) {
        $this->providers = $providers;
        $this->files     = $files;
        $this->keys      = $keys;
    }

    /** @return string what happened, for the log of the queue - never the text or the key */
    public function run(string $item_id, string $field_id, int $attempt = 0): string
    {
        $subject = $this->items->load($item_id, $field_id);
        if ($subject === null) {
            return 'Nothing to do: the item or its field is gone, or the field is not read aloud any more';
        }
        $files = ($this->files)($subject->slice_id);
        if (!$subject->convertible) {
            // nobody else may hear an item hidden from the web: its file goes too
            return $this->empty($subject, $files, true, 'the item is not public');
        }
        if (!$this->items->passes($subject)) {
            // the file stays: when the condition holds again, the audio is there without paying
            return $this->empty($subject, $files, false, 'the condition of the field is not met');
        }
        $text = $this->items->text($subject);
        if ($text === '') {
            return $this->empty($subject, $files, false, 'the text is empty');
        }
        if ($files === null) {
            return $this->failed($this->noKey($subject), $subject, Budget::FAILED_FILE, 'The upload directory of the slice can not be created');
        }
        // the fingerprint of the voice set, not of the one used - the fallback voice would convert it again and again
        $name = $files->name($item_id, $field_id, Text::fingerprint($text, $subject->setting->voice));
        $url  = $files->url($name);
        if ($subject->address === $url) {
            return 'The audio is up to date';
        }
        if ($files->exists($name)) {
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

        $voice = $subject->setting->voice;
        try {
            $mp3 = $provider->speak($text, $voice);
        } catch (ProviderFailed $e) {
            return $this->failed($key->id, $subject, Budget::FAILED_PROVIDER, 'The service did not read the text: ' . $e->getMessage());
        } catch (\Throwable $e) {
            // retried by the queue it would be paid for again and again
            return $this->failed($key->id, $subject, Budget::FAILED_PROVIDER, 'The service failed: ' . $e::class);
        }
        $this->budget->record($key->id, self::chars($text), $voice, $item_id, $field_id);
        if (!$files->store($name, $mp3)) {
            return $this->failed($key->id, $subject, Budget::FAILED_FILE, "The audio file $name can not be stored");
        }
        return $this->publish($subject, $files, $url, 'new', $key->id);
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

    private function empty(Subject $subject, ?AudioFiles $files, bool $delete, string $why): string
    {
        if ($subject->address === '') {
            // a write would invalidate the cache of the slice for nothing
            return "Nothing to do: $why";
        }
        if (!$this->items->write($subject, '')) {
            return $this->failed($this->noKey($subject), $subject, Budget::FAILED_STORE, "The field can not be emptied ($why)");
        }
        if ($delete) {
            $files?->delete($subject->address, $subject->item_id, $subject->field_id);
        }
        return "The field is emptied: $why";
    }

    /** writes the address, then deletes the previous file of the field - delete() leaves a foreign one alone */
    private function publish(Subject $subject, AudioFiles $files, string $url, string $which, string $key_id): string
    {
        if (!$this->items->write($subject, $url)) {
            return $this->failed($key_id ?: $this->noKey($subject), $subject, Budget::FAILED_STORE, 'The address of the audio can not be stored in the field');
        }
        if ($subject->address !== '') {
            $files->delete($subject->address, $subject->item_id, $subject->field_id);
        }
        return "The address of the $which audio is stored in the field";
    }
}
