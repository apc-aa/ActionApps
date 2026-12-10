<?php

declare(strict_types=1);

namespace AA\Tts;

use AA\Credential\Secret;
use AA\Http\Client;
use AA\Http\ClientInterface;
use AA\Http\TransportException;

/** Google Cloud Text-to-Speech, authorised by an API key. */
final class GoogleProvider implements Provider
{
    public const URL = 'https://texttospeech.googleapis.com/v1/text:synthesize';

    /** a part of 4 500 bytes took 10.9 s at worst - a stuck call must not eat the queue round */
    public const SECONDS = 25;

    public function __construct(
        private readonly ClientInterface $http,
        #[\SensitiveParameter]
        private readonly Secret $key,
    ) {}

    public static function withKey(#[\SensitiveParameter] Secret $key): self
    {
        // Google says nothing until the audio is ready, so silence lasts as long as the call.
        // No connection reuse: libcurl may send a POST again on a dropped kept-alive one, and every call is paid.
        return new self(new Client(timeout: self::SECONDS, idle: self::SECONDS, agent: Client::agent('text to speech'), reuse: false), $key);
    }

    /**
     * The message of a failure is built only of the HTTP status and Google's codes: Google's own text,
     * a page of a proxy or the library's message may quote the request, so none of them goes to the log.
     */
    public function speak(string $text, string $voice): string
    {
        $body = json_encode([
            'input'       => ['text' => $text],
            'voice'       => ['languageCode' => self::language($voice), 'name' => $voice],
            // the bit rate is the same for every sample rate, so none is asked for
            'audioConfig' => ['audioEncoding' => 'MP3'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        try {
            $answer = $this->http->request('POST', self::URL, $body, [
                'X-goog-api-key' => $this->key->reveal(),
                'Content-Type'   => 'application/json; charset=utf-8',
            ]);
        } catch (TransportException $e) {
            $kind = $e->kind();
            throw new ProviderFailed('No answer from Google Text-to-Speech' . ($kind === '' ? '' : " ($kind)"), false);
        }

        $json = json_decode($answer->body, true);
        if (!$answer->ok()) {
            // a refused key or request gets the same answer again; a quota, an outage or a proxy may not
            $permanent = in_array($answer->status, [400, 401, 403], true);
            throw new ProviderFailed(trim("Google Text-to-Speech answered HTTP $answer->status " . self::codes($json)), $permanent);
        }
        $audio = is_array($json) ? ($json['audioContent'] ?? null) : null;
        if ($audio === '') {
            throw new ProviderFailed('Google Text-to-Speech returned empty audio - the text has nothing to read', true);
        }
        $mp3 = is_string($audio) ? base64_decode($audio, true) : false;
        if (($mp3 === false) || ($mp3 === '')) {
            throw new ProviderFailed("Google Text-to-Speech answered HTTP $answer->status without audio", false);
        }
        return $mp3;
    }

    /** cs-CZ-Wavenet-B -> cs-CZ */
    private static function language(string $voice): string
    {
        return implode('-', array_slice(explode('-', $voice), 0, 2));
    }

    /** Google's status and the reason of the error, e.g. "INVALID_ARGUMENT API_KEY_INVALID"; only codes pass */
    private static function codes(mixed $json): string
    {
        $error = is_array($json) && is_array($json['error'] ?? null) ? $json['error'] : [];
        $codes = [$error['status'] ?? null];
        foreach ((array) ($error['details'] ?? []) as $detail) {
            $codes[] = is_array($detail) ? ($detail['reason'] ?? null) : null;
        }
        $codes = array_filter($codes, static fn(mixed $code): bool => is_string($code) && preg_match('/^[A-Z][A-Z_]{0,39}$/', $code) === 1);
        return implode(' ', array_unique($codes));
    }
}
