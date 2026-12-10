<?php

declare(strict_types=1);

namespace Tests\Unit\Tts\Fixtures;

use AA\Credential\Level;
use AA\Credential\Scope;
use AA\Credential\Secret;
use AA\Tts\AudioFiles;
use AA\Tts\Budget;
use AA\Tts\Converter;
use AA\Tts\Key;
use AA\Tts\Provider;
use AA\Tts\Setting;
use AA\Tts\Text;
use AA_Field;

/** A Converter over items in memory, a scripted service, a log in memory and audio files in a temporary directory. */
trait ConverterHarness
{
    private const SLICE    = '1234567890abcdef1234567890abcdef';
    private const ITEM     = '0123456789abcdef0123456789abcdef';
    private const OTHER    = 'fedcba9876543210fedcba9876543210';
    private const FIELD    = 'file............';
    private const URL      = 'https://example.org/files/up/slice1';
    private const VOICE    = 'cs-CZ-Wavenet-B';
    private const FALLBACK = 'cs-CZ-Standard-A';
    private const KEY_ID   = 'module:' . self::SLICE;
    private const NO_KEY   = 'none:' . self::SLICE;

    private string $root;
    private string $dir;
    private AudioFiles $files;
    private MemoryItems $items;
    private ScriptedProvider $provider;
    private bool $noFiles    = false;
    private bool $noProvider = false;
    /** ok | none | damaged */
    private string $keyState = 'ok';
    /** @var list<array{type: string, selector: string, time: int, params: string}> the log table */
    private array $log = [];
    /** the clock of the run - noon of 10 December 2026 */
    private float $now = 0.0;
    /** seconds every call of the service takes */
    private float $callSeconds = 0.0;
    /** when the queue round ends, null - the run is outside a round */
    private ?float $roundEnd = null;
    /** @var list<array{0: int, 1: int}> when and with which attempt the task queued itself again */
    private array $requeued = [];

    private function startHarness(): void
    {
        require_once __DIR__ . '/../../fixtures/util_shims.php';
        $this->root     = sys_get_temp_dir() . '/aa-tts-' . bin2hex(random_bytes(6));
        $this->dir      = $this->root . '/up/slice1';
        mkdir($this->dir, 0o777, true);
        $this->files    = new AudioFiles($this->dir, self::URL);
        $this->items    = new MemoryItems();
        $this->provider = new ScriptedProvider();
        $this->now      = (float) mktime(12, 0, 0, 12, 10, 2026);
        $this->provider->onCall = function (): void {
            $this->now += $this->callSeconds;
        };
    }

    private function converter(): Converter
    {
        return new Converter(
            $this->items,
            fn(Secret $secret): ?Provider => $this->noProvider ? null : $this->provider,
            $this->budget(),
            fn(string $slice_id): ?AudioFiles => ($this->noFiles || $slice_id !== self::SLICE) ? null : $this->files,
            fn(string $slice_id, string $field_id): ?Key => $this->key(),
            fn(): float => $this->now,
            fn(): ?float => ($this->roundEnd === null) ? null : max(0.0, $this->roundEnd - $this->now),
            function (int $time, int $attempt): void {
                $this->requeued[] = [$time, $attempt];
            },
        );
    }

    private function stopHarness(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        foreach ([$this->dir, dirname($this->dir), $this->root] as $dir) {
            if (is_dir($dir)) {
                rmdir($dir);
            }
        }
    }

    private static function setting(string $fallback = '', int $cap = 1000000, int $delay = 600): Setting
    {
        $setting = Setting::ofField(new AA_Field(['id' => self::FIELD, 'input_insert_func' => 'tts:{_#FULLTEXT}:' . self::VOICE . "::$delay:$cap:$fallback", 'in_item_tbl' => '', 'text_stored' => 1]));
        self::assertNotNull($setting);
        self::assertSame([self::VOICE, '', $delay, $cap, $fallback], [$setting->voice, $setting->condition, $setting->delay, $setting->cap, $setting->fallbackVoice]);
        return $setting;
    }

    private function put(string $text, string $address = '', bool $convertible = true, bool $passes = true, ?Setting $setting = null): void
    {
        $this->items->put(self::SLICE, self::ITEM, self::FIELD, $setting ?? self::setting(), $text, $address, $convertible, $passes);
    }

    private function key(): ?Key
    {
        if ($this->keyState === 'damaged') {
            throw new \UnexpectedValueException('The keys of google_tts stored for module ' . self::SLICE . ' do not open - enter them again');
        }
        if ($this->keyState === 'none') {
            return null;
        }
        return Key::inScope(
            Scope::ofModule(self::SLICE, static fn(string $module_id): array => [])->withField(self::FIELD),
            static fn(): Secret => new Secret('test-key'),
            static fn(): array => [Level::Module, self::SLICE, false],
        );
    }

    private function budget(): Budget
    {
        return new Budget($this->selectLog(...), $this->writeLog(...));
    }

    /**
     * @param list<array{0: string, 1: mixed, 2?: string}> $where
     * @return list<string>
     */
    private function selectLog(array $where): array
    {
        $rows = array_filter($this->log, static function (array $row) use ($where): bool {
            foreach ($where as $condition) {
                [$column, $value, $type] = array_pad($condition, 3, null);
                $ok = match ($type) {
                    null, 's' => (string) $row[$column] === (string) $value,
                    '>='      => (int) $row[$column] >= (int) $value,
                    default   => throw new \LogicException("the fake does not know the condition $type"),
                };
                if (!$ok) {
                    return false;
                }
            }
            return true;
        });
        return array_values(array_column($rows, 'params'));
    }

    /** @param list<string> $params joined as AA_Log::write() joins them */
    private function writeLog(string $event, string $selector, array $params): void
    {
        $this->log[] = ['type' => $event, 'selector' => $selector, 'time' => (int) $this->now, 'params' => ParamImplode($params)];
    }

    /** @return list<string> "selector params" of the log rows of $event */
    private function logOf(string $event): array
    {
        return array_values(array_map(static fn(array $row): string => $row['selector'] . ' ' . $row['params'], array_filter($this->log, static fn(array $row): bool => $row['type'] === $event)));
    }

    /** an audio file made earlier */
    private function putAudio(string $name): void
    {
        file_put_contents($this->dir . '/' . $name, 'mp3');
    }

    /** @return list<string> */
    private function filesOnDisk(): array
    {
        $names = array_values(array_diff(scandir($this->dir) ?: [], ['.', '..']));
        sort($names);
        return $names;
    }

    /** name of the audio file of the item's field for $text read with $voice */
    private function nameOf(string $text, string $voice = self::VOICE, string $item_id = self::ITEM): string
    {
        return $this->files->name($item_id, self::FIELD, Text::fingerprint($text, $voice));
    }

    private function urlOf(string $text, string $voice = self::VOICE, string $item_id = self::ITEM): string
    {
        return $this->files->url($this->nameOf($text, $voice, $item_id));
    }

    /** @return list<array{0: string, 1: string, 2: string}> */
    private function writes(): array
    {
        return $this->items->writes;
    }
}
