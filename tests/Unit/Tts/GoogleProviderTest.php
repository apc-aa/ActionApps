<?php

declare(strict_types=1);

namespace Tests\Unit\Tts;

use AA\Credential\Secret;
use AA\Http\ClientInterface;
use AA\Http\Response;
use AA\Http\TransportException;
use AA\Tts\GoogleProvider;
use AA\Tts\ProviderFailed;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Fixtures\FakeHttp;

// the data providers build the fake clients before any setUp
require_once __DIR__ . '/../fixtures/FakeHttp.php';

/** Google Text-to-Speech over recorded answers - the network is never asked. */
final class GoogleProviderTest extends TestCase
{
    private const KEY   = 'AIzaTestKey-0123456789abcdefghijklmnop';
    private const TEXT  = 'Žluťoučký kůň úpěl ďábelské ódy.';
    private const VOICE = 'cs-CZ-Wavenet-B';

    private static function recorded(string $name, int $status = 200): Response
    {
        return new Response($status, (string) file_get_contents(__DIR__ . "/fixtures/google-$name.json"));
    }

    private static function provider(ClientInterface $http): GoogleProvider
    {
        return new GoogleProvider($http, new Secret(self::KEY));
    }

    /** the failure speak() throws for the answer */
    private static function failure(ClientInterface $http): ProviderFailed
    {
        try {
            self::provider($http)->speak(self::TEXT, self::VOICE);
        } catch (ProviderFailed $e) {
            return $e;
        }
        self::fail('speak() did not fail');
    }

    public function test_speak_sendsTextVoiceAndLanguage_keyInHeaderOnly(): void
    {
        $http = new FakeHttp([self::recorded('synthesize-ok')]);

        self::provider($http)->speak(self::TEXT, self::VOICE);

        $this->assertCount(1, $http->calls);
        $call = $http->calls[0];
        $this->assertSame('POST', $call['method']);
        $this->assertSame('https://texttospeech.googleapis.com/v1/text:synthesize', $call['url']);
        $this->assertSame(self::KEY, $call['headers']['X-goog-api-key'] ?? null);
        $this->assertSame('application/json; charset=utf-8', $call['headers']['Content-Type'] ?? null);
        $this->assertSame([
            'input'       => ['text' => self::TEXT],
            'voice'       => ['languageCode' => 'cs-CZ', 'name' => self::VOICE],
            'audioConfig' => ['audioEncoding' => 'MP3'],
        ], $http->sent());
        $this->assertStringNotContainsString(self::KEY, $call['url']);
        $this->assertStringNotContainsString(self::KEY, (string) $call['body']);
    }

    public function test_speak_languageOfAThreeLetterVoice(): void
    {
        $http = new FakeHttp([self::recorded('synthesize-ok')]);

        self::provider($http)->speak(self::TEXT, 'cmn-CN-Wavenet-A');

        $this->assertSame('cmn-CN', $http->sent()['voice']['languageCode']);
    }

    public function test_speak_returnsDecodedMp3(): void
    {
        $answer = self::recorded('synthesize-ok');

        $mp3 = self::provider(new FakeHttp([$answer]))->speak(self::TEXT, self::VOICE);

        $this->assertSame(base64_decode((string) json_decode($answer->body, true)['audioContent'], true), $mp3);
        // MPEG audio frame sync - Google sends no ID3 header
        $this->assertSame("\xFF", $mp3[0]);
        $this->assertSame(0xE0, ord($mp3[1]) & 0xE0);
    }

    public function test_speak_emptyAudio_isPermanent(): void
    {
        $e = self::failure(new FakeHttp([self::recorded('synthesize-empty-text')]));

        $this->assertTrue($e->permanent);
        $this->assertStringContainsString('empty', $e->getMessage());
    }

    public function test_speak_badVoice_isPermanent(): void
    {
        $e = self::failure(new FakeHttp([self::recorded('error-bad-voice', 400)]));

        $this->assertTrue($e->permanent);
        $this->assertStringContainsString('400', $e->getMessage());
        $this->assertStringContainsString('INVALID_ARGUMENT', $e->getMessage());
    }

    public function test_speak_tooLong_isPermanent(): void
    {
        $this->assertTrue(self::failure(new FakeHttp([self::recorded('error-too-long', 400)]))->permanent);
    }

    /** @return array<string, array{string, int, string}> */
    public static function refusedKeys(): array
    {
        return [
            'invalid key' => ['error-bad-key', 400, 'API_KEY_INVALID'],
            'no access'   => ['error-no-key', 403, 'PERMISSION_DENIED'],
            'no key'      => ['error-no-key', 401, 'PERMISSION_DENIED'],
        ];
    }

    #[DataProvider('refusedKeys')]
    public function test_speak_refusedKey_isPermanent(string $fixture, int $status, string $code): void
    {
        $e = self::failure(new FakeHttp([self::recorded($fixture, $status)]));

        $this->assertTrue($e->permanent);
        $this->assertStringContainsString((string) $status, $e->getMessage());
        $this->assertStringContainsString($code, $e->getMessage());
    }

    /** @return array<string, array{int, string}> */
    public static function passingStatuses(): array
    {
        return [
            'too many requests' => [429, '{"error":{"code":429,"message":"Quota exceeded","status":"RESOURCE_EXHAUSTED"}}'],
            'internal'          => [500, '{"error":{"code":500,"message":"Internal error","status":"INTERNAL"}}'],
            'unavailable'       => [503, '{"error":{"code":503,"message":"The service is unavailable","status":"UNAVAILABLE"}}'],
            'proxy page'        => [502, '<html><body>Bad Gateway</body></html>'],
            'gateway timeout'   => [504, ''],
        ];
    }

    #[DataProvider('passingStatuses')]
    public function test_speak_429And5xx_areTransient(int $status, string $body): void
    {
        $e = self::failure(new FakeHttp([new Response($status, $body)]));

        $this->assertFalse($e->permanent);
        $this->assertStringContainsString((string) $status, $e->getMessage());
    }

    public function test_speak_noAnswer_isTransient(): void
    {
        $e = self::failure(self::throwing('Operation timed out after 25000 milliseconds'));

        $this->assertFalse($e->permanent);
        $this->assertStringContainsString('No answer', $e->getMessage());
    }

    /** @return array<string, array{string}> */
    public static function brokenBodies(): array
    {
        return [
            'not JSON'         => ['<html>Service</html>'],
            'cut JSON'         => ['{"audioContent": "//OExAAAAA'],
            'no audio'         => ['{}'],
            'audio not string' => ['{"audioContent": 42}'],
            'not base64'       => ['{"audioContent": "@@@ not base64 @@@"}'],
            'a list'           => ['["audioContent"]'],
        ];
    }

    #[DataProvider('brokenBodies')]
    public function test_speak_brokenBody_isTransient(string $body): void
    {
        $e = self::failure(new FakeHttp([new Response(200, $body)]));

        $this->assertFalse($e->permanent);
    }

    /** @return array<string, array{ClientInterface}> */
    public static function answersQuotingKeyAndText(): array
    {
        $quote = json_encode(['error' => [
            'code'    => 400,
            'message' => 'Invalid text "' . self::TEXT . '" for key ' . self::KEY,
            'status'  => 'INVALID_ARGUMENT',
            'details' => [['@type' => 'type.googleapis.com/google.rpc.ErrorInfo', 'reason' => self::KEY . ' ' . self::TEXT]],
        ]]);
        $page = '<html>' . self::KEY . ' ' . self::TEXT . '</html>';

        return [
            'error message'  => [new FakeHttp([new Response(400, (string) $quote)])],
            'error status'   => [new FakeHttp([new Response(400, (string) json_encode(['error' => ['status' => self::TEXT . self::KEY]]))])],
            'page of 5xx'    => [new FakeHttp([new Response(500, $page)])],
            'page of 200'    => [new FakeHttp([new Response(200, $page)])],
            'no answer'      => [self::throwing('No answer for ' . self::KEY . ' ' . self::TEXT)],
            'recorded error' => [new FakeHttp([self::recorded('error-bad-key', 400)])],
        ];
    }

    #[DataProvider('answersQuotingKeyAndText')]
    public function test_failureMessage_carriesNoKeyNoText(ClientInterface $http): void
    {
        $message = self::failure($http)->getMessage();

        $this->assertStringNotContainsString(self::KEY, $message);
        $this->assertStringNotContainsString(substr(self::KEY, -8), $message);
        $this->assertStringNotContainsString('kůň', $message);
        $this->assertStringContainsString('Google Text-to-Speech', $message);
    }

    private static function throwing(string $why): ClientInterface
    {
        return new class ($why) implements ClientInterface {
            public function __construct(private string $why) {}

            public function request(string $method, #[\SensitiveParameter] string $url, #[\SensitiveParameter] ?string $body = null, #[\SensitiveParameter] array $headers = []): Response
            {
                throw new TransportException($this->why);
            }
        };
    }
}
