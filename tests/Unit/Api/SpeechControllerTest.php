<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use AA\Api\Controller\SpeechController;
use AA\Api\JsonResponse;
use AA\Credential\Record;
use AA\Credential\Secret;
use AA\Widget\TxtWidget;
use AA\Widget\Widget;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Api\Fixtures\JsonResponseReader;
use Tests\Unit\Central\Package\Fixtures\TableDb;
use Tests\Unit\Credential\Fixtures\RecordDb;

require_once __DIR__ . '/Fixtures/JsonResponseReader.php';

/**
 * Fake controller that bypasses the real curl call.
 * Captures the arguments so tests can assert on them.
 */
class FakeSpeechController extends SpeechController
{
    public array $lastCallArgs = [];

    /** @var array{ok:true,text:string}|array{ok:false,status:int,message:string} */
    public array $fakeResponse = ['ok' => true, 'text' => 'dobrý den'];

    public ?string $apiKeyOverride = 'sk-test-key';

    /** as when the stored key of the slice does not open */
    public bool $keyDamaged = false;

    /** @var ?array{0: int, 1: string} status and body answered as OpenAI's, through the controller's own reading */
    public ?array $openAiReply = null;

    protected function key(string $slice_id, string $field_id): ?Secret
    {
        if ($this->keyDamaged) {
            throw new \UnexpectedValueException('The keys of OPENAI stored for module x do not open');
        }
        return ($this->apiKeyOverride === null) ? null : new Secret($this->apiKeyOverride);
    }

    protected function callOpenAi(string $tmpPath, string $filename, string $mimeType, ?string $lang, #[\SensitiveParameter] Secret $key): array
    {
        $this->lastCallArgs = compact('tmpPath', 'filename', 'mimeType', 'lang') + ['key' => $key->reveal()];
        return ($this->openAiReply === null) ? $this->fakeResponse : $this->answer($this->openAiReply[0], $this->openAiReply[1], '');
    }
}

/** The real choice of the key over records in TableDb; the field's widget given, or read from the slice. */
class KeyedSpeechController extends SpeechController
{
    public function __construct(private readonly ?Widget $widget, private readonly bool $given = true) {}

    public function keyFor(string $slice_id, string $field_id): ?string
    {
        return $this->key($slice_id, $field_id)?->reveal();
    }

    protected function fieldWidget(string $slice_id, string $field_id): ?Widget
    {
        return $this->given ? $this->widget : parent::fieldWidget($slice_id, $field_id);
    }
}

final class SpeechControllerTest extends TestCase
{
    protected function setUp(): void
    {
        // The controller gates on a same-host request (Origin/Referer host must
        // equal HTTP_HOST), NOT on a logged-in user. Set up a valid same-host
        // request so tests reach the logic under test. (FakeSpeechController
        // overrides key(), so no AA_APIKEY_OPENAI define is needed.)
        $_SERVER['HTTP_HOST']   = 'aa.example.test';
        $_SERVER['HTTP_ORIGIN'] = 'https://aa.example.test';
        $_FILES = [];
        $_POST  = [];
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_HOST'], $_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_REFERER']);
        $_FILES = [];
        $_POST  = [];
    }

    /** Reads the status code + JSON body from a JsonResponse by capturing its emit(). */
    private function readResponse(JsonResponse $response): array
    {
        return JsonResponseReader::read($response);
    }

    public function test_rejects_cross_host_request(): void
    {
        // Origin host differs from HTTP_HOST → same-host gate rejects with 401.
        $_SERVER['HTTP_ORIGIN'] = 'https://evil.example';
        $controller = new FakeSpeechController();

        $r = $this->readResponse($controller->transcribe());

        $this->assertSame(401, $r['status']);
        $this->assertSame('Unauthorized', $r['body']['error']);
    }

    public function test_rejects_when_api_key_missing(): void
    {
        $controller = new FakeSpeechController();
        $controller->apiKeyOverride = null;

        $r = $this->readResponse($controller->transcribe());

        $this->assertSame(503, $r['status']);
        $this->assertStringContainsString('not configured', $r['body']['error']);
    }

    public function test_rejects_missing_audio(): void
    {
        $controller = new FakeSpeechController();
        $r = $this->readResponse($controller->transcribe());

        $this->assertSame(400, $r['status']);
        $this->assertStringContainsString('audio', $r['body']['error']);
    }

    public function test_rejects_upload_error(): void
    {
        $_FILES['audio'] = ['error' => UPLOAD_ERR_INI_SIZE, 'size' => 0, 'tmp_name' => '', 'name' => '', 'type' => ''];
        $controller = new FakeSpeechController();
        $r = $this->readResponse($controller->transcribe());

        $this->assertSame(400, $r['status']);
    }

    public function test_rejects_oversized_upload(): void
    {
        if (!defined('AA_SPEECH_MAX_SECONDS')) {
            define('AA_SPEECH_MAX_SECONDS', 10);  // 10 s × 128 KB/s = 1.28 MB cap
        }
        $_FILES['audio'] = [
            'error'    => UPLOAD_ERR_OK,
            'size'     => 5 * 1024 * 1024,
            'tmp_name' => '/tmp/fake',
            'name'     => 'too-big.webm',
            'type'     => 'audio/webm',
        ];
        $controller = new FakeSpeechController();
        $r = $this->readResponse($controller->transcribe());

        $this->assertSame(413, $r['status']);
        $this->assertStringContainsString('max length', $r['body']['error']);
    }

    public function test_happy_path_calls_openai_and_returns_text(): void
    {
        $_FILES['audio'] = [
            'error'    => UPLOAD_ERR_OK,
            'size'     => 50 * 1024,
            'tmp_name' => '/tmp/ok.webm',
            'name'     => 'ok.webm',
            'type'     => 'audio/webm',
        ];
        $_POST['lang'] = 'cs';

        $controller = new FakeSpeechController();
        $controller->fakeResponse = ['ok' => true, 'text' => 'ahoj světe'];

        $r = $this->readResponse($controller->transcribe());

        $this->assertSame(200, $r['status']);
        $this->assertSame('ahoj světe', $r['body']['text']);
        $this->assertSame('gpt-4o-transcribe', $r['body']['model']);
        $this->assertSame('cs', $controller->lastCallArgs['lang']);
        $this->assertSame('ok.webm', $controller->lastCallArgs['filename']);
    }

    public function test_malformed_lang_is_dropped(): void
    {
        $_FILES['audio'] = [
            'error'    => UPLOAD_ERR_OK,
            'size'     => 1024,
            'tmp_name' => '/tmp/ok.webm',
            'name'     => 'ok.webm',
            'type'     => 'audio/webm',
        ];
        $_POST['lang'] = 'CZ; DROP TABLE users;';

        $controller = new FakeSpeechController();
        $this->readResponse($controller->transcribe());

        $this->assertNull($controller->lastCallArgs['lang']);
    }

    public function test_transcribe_damagedKey_is503(): void
    {
        $controller = new FakeSpeechController();
        $controller->keyDamaged = true;

        $r = $this->readResponse($controller->transcribe());

        $this->assertSame(503, $r['status']);
        $this->assertSame('Speech transcription not configured', $r['body']['error']);
    }

    /** OpenAI quotes a part of a refused key - an anonymous visitor of a form must not get it */
    public function test_transcribe_openAiRefusesTheKey_answersWithoutItsMessage(): void
    {
        $_FILES['audio'] = ['error' => UPLOAD_ERR_OK, 'size' => 1024, 'tmp_name' => '/tmp/ok.webm', 'name' => 'ok.webm', 'type' => 'audio/webm'];
        $controller = new FakeSpeechController();
        $controller->openAiReply = [401, '{"error":{"message":"Incorrect API key provided: sk-test-****-key. You can find your API key at ...","code":"invalid_api_key"}}'];

        $r = $this->readResponse($controller->transcribe());

        $this->assertSame(503, $r['status']);
        $this->assertSame('Speech transcription not configured', $r['body']['error']);
        $this->assertSame('sk-test-key', $controller->lastCallArgs['key']);
    }

    public function test_openai_failure_surfaces_502(): void
    {
        $_FILES['audio'] = [
            'error'    => UPLOAD_ERR_OK,
            'size'     => 1024,
            'tmp_name' => '/tmp/ok.webm',
            'name'     => 'ok.webm',
            'type'     => 'audio/webm',
        ];
        $controller = new FakeSpeechController();
        $controller->fakeResponse = ['ok' => false, 'status' => 502, 'message' => 'OpenAI 429 rate limit'];

        $r = $this->readResponse($controller->transcribe());

        $this->assertSame(502, $r['status']);
        $this->assertStringContainsString('rate limit', $r['body']['error']);
    }

    private const SLICE = '1234567890abcdef1234567890abcdef';
    private const SITE  = 'abcdef0123456789abcdef0123456789';
    private const FIELD = 'text...........1';

    /**
     * The key store over TableDb: the slice belongs to one website, the server has its key, and the given
     * module has a key of its own. AA_SECRET and AA_APIKEY_OPENAI are constants - the tests run in their
     * own processes.
     *
     * @param ?array<string, string> $widget the properties of the field's widget; null - no widget
     */
    private static function keyOf(?array $widget, string $owner = self::SLICE, string $slice_id = self::SLICE, bool $given = true): ?string
    {
        foreach ([
            'AA_INSTAL_URL'   => 'http://localhost/aa/',
            'AA_INSTAL_PATH'  => '/aa/',
            'IMG_UPLOAD_PATH' => sys_get_temp_dir() . '/',
            'AA_BASE_PATH'    => dirname(__DIR__, 3) . '/',
            'PERM_LIB'        => 'sql',
            'DB_HOST'         => 'localhost',
            'DB_NAME'         => 'aa_test',
            'DB_USER'         => 'aa',
            'DB_PASSWORD'     => '',
            'DB_TYPE'         => 'db_pdo:mysql',
            'AA_ID'           => '0123456789abcdef0123456789abcdef',
            'AA_SECRET'       => 'a-long-random-string-of-at-least-32-bytes',
            'AA_APIKEY_OPENAI' => 'sk-example-server-key-0001',
        ] as $k => $v) {
            if (!defined($k)) {
                define($k, $v);
            }
        }
        require_once __DIR__ . '/../Legacy/fixtures/store_fixtures.php';
        require_once __DIR__ . '/../Central/Package/fixtures/TableDb.php';
        require_once __DIR__ . '/../Credential/fixtures/RecordDb.php';
        TableDb::reset();
        TableDb::$answer = static fn(string $sql): ?array => match (true) {
            str_contains($sql, 'FROM relation')         => [['unpackid' => self::SITE]],
            str_contains($sql, '`name` FROM `module`')  => [['unpackid' => self::SLICE, 'name' => 'Example slice'], ['unpackid' => self::SITE, 'name' => 'Example site']],
            str_contains($sql, 'AS unpackid')           => [['unpackid' => self::SLICE, 'type' => 'S'], ['unpackid' => self::SITE, 'type' => 'W']],
            default                                     => RecordDb::answer($sql),
        };
        $GLOBALS['spareDBs'] = [new TableDb(), new TableDb()];
        $record = Record::make($owner, '', 'OPENAI');
        $record->setKeys(['' => "sk-example-key-of-$owner"], 'uid-1', 1_700_000_000, 0);
        $record->save();

        return (new KeyedSpeechController(($widget === null) ? null : new TxtWidget($widget), $given))->keyFor($slice_id, self::FIELD);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_key_sliceWithItsOwnKey_usesIt(): void
    {
        $this->assertSame('sk-example-key-of-' . self::SLICE, self::keyOf(['audio_enable' => '1', 'audio_mode' => 'openai']));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_key_websiteKey_isUsedWhenTheSliceHasNone(): void
    {
        $this->assertSame('sk-example-key-of-' . self::SITE, self::keyOf(['audio_enable' => '1', 'audio_mode' => 'openai'], self::SITE));
    }

    /** a request may name any slice and field - only one with dictation turned on is paid by its slice */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_key_fieldWithoutDictation_usesTheServerKey(): void
    {
        $this->assertSame('sk-example-server-key-0001', self::keyOf([]));
    }

    /** the slice pays only for a field it set to dictate through OpenAI - a field of Web Speech never sends
     *  audio to the server, so a request naming it is not the slice's dictation */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_key_fieldNotSetToOpenAi_usesTheServerKey(): void
    {
        $this->assertSame('sk-example-server-key-0001', self::keyOf(['audio_enable' => '1', 'audio_mode' => 'webspeech']));
        $this->assertSame('sk-example-server-key-0001', self::keyOf(['audio_enable' => '1']), 'auto - the default');
        $this->assertSame('sk-example-key-of-' . self::SLICE, self::keyOf(['audio_enable' => '1', 'audio_mode' => 'OpenAI']));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_key_unknownSlice_usesTheServerKey(): void
    {
        $this->assertSame('sk-example-server-key-0001', self::keyOf(null, self::SLICE, '99999999999999999999999999999999', false));
        $this->assertSame('sk-example-server-key-0001', self::keyOf(null, self::SLICE, 'not-a-slice', false));
        $this->assertSame('sk-example-server-key-0001', self::keyOf(null, self::SLICE, self::SITE, false), 'a Site module has no fields');
    }
}
