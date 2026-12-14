<?php

declare(strict_types=1);

namespace AA\Tts;

/** A text-to-speech service. */
interface Provider
{
    /**
     * @return string the MP3 of the text read by the voice
     * @throws ProviderFailed
     */
    public function speak(string $text, string $voice): string;
}
