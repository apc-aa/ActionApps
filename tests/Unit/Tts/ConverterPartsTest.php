<?php

declare(strict_types=1);

namespace Tests\Unit\Tts;

use AA\Tts\Text;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Tts\Fixtures\ConverterHarness;
use Tests\Unit\Tts\Fixtures\ScriptedProvider;

require_once __DIR__ . '/fixtures/MemoryItems.php';
require_once __DIR__ . '/fixtures/ScriptedProvider.php';
require_once __DIR__ . '/fixtures/ConverterHarness.php';

/** A long item read in parts across queue rounds, within the monthly limit of the key, and failures of the service. */
final class ConverterPartsTest extends TestCase
{
    use ConverterHarness;

    private const SHORT = 'Žluťoučký kůň úpěl ďábelské ódy.';

    protected function setUp(): void
    {
        $this->startHarness();
    }

    protected function tearDown(): void
    {
        $this->stopHarness();
    }

    /** a text of three parts, each one sentence of about 4 000 bytes */
    private static function longText(): string
    {
        $sentences = [];
        foreach (['první', 'druhá', 'třetí'] as $n) {
            $sentences[] = "Věta $n " . trim(str_repeat("slovo $n ", 300)) . '.';
        }
        return implode(' ', $sentences);
    }

    /** @return list<string> */
    private static function parts(): array
    {
        $parts = Text::parts(self::longText());
        self::assertCount(3, $parts);
        return $parts;
    }

    private static function chars(string $text): int
    {
        return mb_strlen($text, 'UTF-8');
    }

    /** @return list<string> */
    private function partFiles(): array
    {
        return array_values(array_filter($this->filesOnDisk(), static fn(string $name): bool => str_ends_with($name, '.part')));
    }

    /** @return list<array{0: string, 1: string}> */
    private static function calls(string $voice, string ...$texts): array
    {
        return array_map(static fn(string $text): array => [$text, $voice], array_values($texts));
    }

    /** @return list<int> characters of every paid call */
    private function recordedChars(): array
    {
        return array_map(static fn(string $row): int => (int) explode(' ', $row, 2)[1], $this->logOf('TTS'));
    }

    public function test_run_longText_callsProviderPerPart_joinsInOrder(): void
    {
        [$a, $b, $c] = self::parts();
        $this->put(self::longText());

        $this->converter()->run(self::ITEM, self::FIELD);

        $this->assertSame(self::calls(self::VOICE, $a, $b, $c), $this->provider->calls);
        $joined = ScriptedProvider::mp3($a, self::VOICE) . ScriptedProvider::mp3($b, self::VOICE) . ScriptedProvider::mp3($c, self::VOICE);
        $this->assertSame($joined, file_get_contents($this->dir . '/' . $this->nameOf(self::longText())));
        $this->assertSame([[self::ITEM, self::FIELD, $this->urlOf(self::longText())]], $this->writes());
        $this->assertSame([$this->nameOf(self::longText())], $this->filesOnDisk());   // the parts are gone
        $this->assertSame([], $this->requeued);
    }

    public function test_run_outOfTime_keepsDoneParts_requeues_writesNoAddress(): void
    {
        $this->put(self::longText());
        $this->roundEnd    = $this->now + 20;
        $this->callSeconds = 10;

        $this->converter()->run(self::ITEM, self::FIELD, 2);

        $this->assertCount(1, $this->provider->calls);
        $this->assertCount(1, $this->partFiles());
        $this->assertSame([], $this->writes());
        // at once, and still the same attempt - running out of the round is no failure
        $this->assertSame([[(int) $this->now, 2]], $this->requeued);
    }

    public function test_run_secondRun_asksOnlyForMissingParts(): void
    {
        [, $b, $c] = self::parts();
        $this->put(self::longText());
        $this->roundEnd    = $this->now + 20;
        $this->callSeconds = 10;
        $this->converter()->run(self::ITEM, self::FIELD);

        $this->provider->calls = [];
        $this->roundEnd        = $this->now + 100;
        $this->converter()->run(self::ITEM, self::FIELD);

        $this->assertSame(self::calls(self::VOICE, $b, $c), $this->provider->calls);
        $this->assertSame([[self::ITEM, self::FIELD, $this->urlOf(self::longText())]], $this->writes());
        $this->assertSame([], $this->partFiles());
    }

    public function test_run_littleTimeLeft_stillDoesTheFirstPart(): void
    {
        $this->put(self::longText());
        $this->roundEnd    = $this->now + 1;
        $this->callSeconds = 10;

        $this->converter()->run(self::ITEM, self::FIELD);

        $this->assertCount(1, $this->provider->calls);
        $this->assertCount(1, $this->requeued);
    }

    public function test_run_noRound_usesFixedBudget(): void
    {
        $this->put(self::longText());
        $this->callSeconds = 3;   // 20 s in all: after 3 s 17 s are left - enough for a part, after 6 s not

        $this->converter()->run(self::ITEM, self::FIELD);

        $this->assertCount(2, $this->provider->calls);
        $this->assertCount(2, $this->partFiles());
        $this->assertSame([[(int) $this->now, 0]], $this->requeued);
    }

    public function test_run_textChangedDuringRun_requeuesAfterDelay(): void
    {
        $this->put(self::SHORT, setting: self::setting(delay: 300));
        $this->provider->onCall = function (): void {
            $this->items->change(self::ITEM, self::FIELD, ['text' => 'Text uložený během převodu.']);
        };

        $this->converter()->run(self::ITEM, self::FIELD, 3);

        $this->assertSame([[self::ITEM, self::FIELD, $this->urlOf(self::SHORT)]], $this->writes());
        $this->assertSame([[(int) $this->now + 300, 0]], $this->requeued);
    }

    public function test_run_itemTrashedDuringRun_requeues(): void
    {
        $this->put(self::SHORT, setting: self::setting(delay: 300));
        $this->provider->onCall = function (): void {
            $this->items->change(self::ITEM, self::FIELD, ['convertible' => false]);
        };

        $this->converter()->run(self::ITEM, self::FIELD);

        $this->assertSame([[(int) $this->now + 300, 0]], $this->requeued);
    }

    public function test_run_textChangesByItself_noStore_isNotQueuedAgain(): void
    {
        // a text expression with {now} or {random} differs on every load - only a store queues the task
        $this->put(self::SHORT, setting: self::setting(delay: 300));
        $this->provider->onCall = function (): void {
            $this->items->change(self::ITEM, self::FIELD, ['text' => 'Jiný text v ' . $this->now], stored: false);
        };

        $this->converter()->run(self::ITEM, self::FIELD);

        $this->assertSame([[self::ITEM, self::FIELD, $this->urlOf(self::SHORT)]], $this->writes());
        $this->assertSame([], $this->requeued);
    }

    public function test_run_storedDuringRunWithTheSameText_isNotQueuedAgain(): void
    {
        $this->put(self::SHORT, setting: self::setting(delay: 300));
        $this->provider->onCall = function (): void {
            $this->items->change(self::ITEM, self::FIELD, []);
        };

        $this->converter()->run(self::ITEM, self::FIELD);

        $this->assertSame([], $this->requeued);
    }

    public function test_run_permanentFailure_storedDuringRun_requeuesAfterDelay(): void
    {
        $this->put(self::SHORT, setting: self::setting(delay: 300));
        $this->provider->answers = [ScriptedProvider::failure(true)];
        $this->provider->onCall  = function (): void {
            $this->items->change(self::ITEM, self::FIELD, ['text' => 'Opravený text.']);
        };

        $this->converter()->run(self::ITEM, self::FIELD, 4);

        $this->assertSame([[(int) $this->now + 300, 0]], $this->requeued);
    }

    public function test_run_fileFailure_storedDuringRun_requeuesAfterDelay(): void
    {
        $this->put(self::SHORT, setting: self::setting(delay: 300));
        $this->provider->answers = [''];   // AudioFiles refuses to store an empty file
        $this->provider->onCall  = function (): void {
            $this->items->change(self::ITEM, self::FIELD, ['text' => 'Opravený text.']);
        };

        $this->converter()->run(self::ITEM, self::FIELD);

        $this->assertSame([self::KEY_ID . ' file:' . self::ITEM . ':' . self::FIELD], $this->logOf('TTS_ERR'));
        $this->assertSame([[(int) $this->now + 300, 0]], $this->requeued);
    }

    public function test_run_transientFailure_storedDuringRun_requeuesOnce(): void
    {
        $this->put(self::SHORT, setting: self::setting(delay: 300));
        $this->provider->answers = [ScriptedProvider::failure(false)];
        $this->provider->onCall  = function (): void {
            $this->items->change(self::ITEM, self::FIELD, ['text' => 'Opravený text.']);
        };

        $this->converter()->run(self::ITEM, self::FIELD);

        // the retry reads the item as it is then - a second row would run, and pay, twice
        $this->assertSame([[(int) $this->now + 1800, 1]], $this->requeued);
    }

    public function test_run_overCap_readsWithFallback_fingerprintOfTheSetVoice(): void
    {
        $this->put(self::SHORT, setting: self::setting(fallback: self::FALLBACK, cap: 10));

        $this->converter()->run(self::ITEM, self::FIELD);

        $this->assertSame(self::calls(self::FALLBACK, self::SHORT), $this->provider->calls);
        $this->assertSame([[self::ITEM, self::FIELD, $this->urlOf(self::SHORT, self::VOICE)]], $this->writes());
        $this->assertSame([self::KEY_ID . ' 32:' . self::FALLBACK . ':' . self::ITEM . ':' . self::FIELD . ':1'], $this->logOf('TTS'), 'the fallback voice read it');

        // the audio of the fallback voice is the audio of the field: nothing is read again
        $this->provider->calls = [];
        $this->converter()->run(self::ITEM, self::FIELD);
        $this->assertSame([], $this->provider->calls);
    }

    public function test_run_resumedNearCap_keepsTheVoiceAndTheDoneParts(): void
    {
        [$a, $b, $c] = self::parts();
        // the cap fits the whole text, not the text and its first part once more
        $this->put(self::longText(), setting: self::setting(fallback: self::FALLBACK, cap: self::chars($a) + self::chars($b) + self::chars($c)));
        $this->roundEnd    = $this->now + 20;
        $this->callSeconds = 10;
        $this->converter()->run(self::ITEM, self::FIELD);
        $this->assertSame(self::calls(self::VOICE, $a), $this->provider->calls);

        $this->provider->calls = [];
        $this->roundEnd        = $this->now + 100;
        $this->converter()->run(self::ITEM, self::FIELD);

        $this->assertSame(self::calls(self::VOICE, $b, $c), $this->provider->calls);
        $this->assertSame($this->urlOf(self::longText()), $this->items->address(self::ITEM, self::FIELD));
    }

    public function test_run_overCapNoFallback_recordsCap_requeuesToNextMonth_noProviderCall(): void
    {
        $this->put(self::SHORT, setting: self::setting(cap: 10));

        $this->converter()->run(self::ITEM, self::FIELD, 4);

        $this->assertSame([], $this->provider->calls);
        $this->assertSame([self::KEY_ID . ' cap:' . self::ITEM . ':' . self::FIELD], $this->logOf('TTS_ERR'));
        $this->assertSame([[mktime(0, 0, 0, 1, 1, 2027), 0]], $this->requeued);
        $this->assertSame([], $this->writes());
    }

    public function test_run_permanentFailure_recordsAndEnds(): void
    {
        [$a] = self::parts();
        $this->put(self::longText());
        $this->provider->answers = [ScriptedProvider::mp3($a, self::VOICE), ScriptedProvider::failure(true)];

        $message = $this->converter()->run(self::ITEM, self::FIELD);

        $this->assertSame([self::KEY_ID . ' provider:' . self::ITEM . ':' . self::FIELD], $this->logOf('TTS_ERR'));
        $this->assertSame([], $this->requeued);
        $this->assertSame([], $this->writes());
        $this->assertCount(1, $this->partFiles());
        $this->assertStringContainsString('The voice is not known', $message);
    }

    public function test_run_transientFailure_requeuesIn30MinWithNextAttempt_partsKept(): void
    {
        [$a] = self::parts();
        $this->put(self::longText());
        $this->provider->answers = [ScriptedProvider::mp3($a, self::VOICE), ScriptedProvider::failure(false)];

        $this->converter()->run(self::ITEM, self::FIELD, 2);

        $this->assertSame([[(int) $this->now + 1800, 3]], $this->requeued);
        $this->assertSame([], $this->logOf('TTS_ERR'));
        $this->assertCount(1, $this->partFiles());
        $this->assertSame([], $this->writes());
    }

    public function test_run_tenthTransientFailure_recordsAndEnds(): void
    {
        $this->put(self::SHORT);
        $this->provider->answers = [ScriptedProvider::failure(false), ScriptedProvider::failure(false)];

        $this->converter()->run(self::ITEM, self::FIELD, 8);   // the ninth attempt
        $this->assertSame([[(int) $this->now + 1800, 9]], $this->requeued);
        $this->assertSame([], $this->logOf('TTS_ERR'));

        $this->requeued = [];
        $this->converter()->run(self::ITEM, self::FIELD, 9);   // the tenth

        $this->assertSame([], $this->requeued);
        $this->assertSame([self::KEY_ID . ' provider:' . self::ITEM . ':' . self::FIELD], $this->logOf('TTS_ERR'));
        $this->assertCount(2, $this->provider->calls);
    }

    public function test_run_recordsCharsOfEachPaidPart_onceEach(): void
    {
        [$a, $b, $c] = self::parts();
        $this->put(self::longText());
        $this->provider->answers = [ScriptedProvider::mp3($a, self::VOICE), ScriptedProvider::failure(false)];
        $this->converter()->run(self::ITEM, self::FIELD);
        // the part paid before the failure counts
        $this->assertSame([self::chars($a)], $this->recordedChars());

        $this->converter()->run(self::ITEM, self::FIELD, 1);

        $this->assertSame([self::chars($a), self::chars($b), self::chars($c)], $this->recordedChars());
        $this->assertSame($this->urlOf(self::longText()), $this->items->address(self::ITEM, self::FIELD));
    }

    public function test_run_otherError_ofTheService_isNotRetried(): void
    {
        $this->put(self::SHORT);
        $this->provider->answers = [new \TypeError('unexpected answer')];

        $message = $this->converter()->run(self::ITEM, self::FIELD);

        $this->assertSame([], $this->requeued);
        $this->assertSame([self::KEY_ID . ' provider:' . self::ITEM . ':' . self::FIELD], $this->logOf('TTS_ERR'));
        $this->assertStringNotContainsString('unexpected answer', $message);
    }
}
