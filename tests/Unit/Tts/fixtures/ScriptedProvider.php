<?php

declare(strict_types=1);

namespace Tests\Unit\Tts\Fixtures;

use AA\Tts\Provider;
use AA\Tts\ProviderFailed;

/** A service answering from a script; without one each call gives "<voice|text>" as its MP3. */
final class ScriptedProvider implements Provider
{
    /** @var list<array{0: string, 1: string}> text and voice of every call */
    public array $calls = [];
    /** @var list<string|\Throwable> answers of the next calls, in order */
    public array $answers = [];
    /** @var null|callable(string, string): void runs on every call - moves a clock, changes an item */
    public $onCall = null;

    public static function mp3(string $text, string $voice): string
    {
        return "<$voice|$text>";
    }

    public function speak(string $text, string $voice): string
    {
        $this->calls[] = [$text, $voice];
        if ($this->onCall !== null) {
            ($this->onCall)($text, $voice);
        }
        $answer = array_shift($this->answers) ?? self::mp3($text, $voice);
        if ($answer instanceof \Throwable) {
            throw $answer;
        }
        return $answer;
    }

    public static function failure(bool $permanent): ProviderFailed
    {
        return new ProviderFailed($permanent ? 'The voice is not known' : 'The service is busy', $permanent);
    }
}
