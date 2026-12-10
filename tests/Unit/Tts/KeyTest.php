<?php

declare(strict_types=1);

namespace Tests\Unit\Tts;

use AA\Credential\Level;
use AA\Credential\Scope;
use AA\Credential\Secret;
use AA\Credential\Store;
use AA\Tts\Key;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Which key pays for reading a field aloud and the name its use is counted under. The records of
 * the levels are faked the way Store answers them; the keys of the server are constants, so each
 * test runs in its own process.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class KeyTest extends TestCase
{
    private const SLICE  = '1234567890abcdef1234567890abcdef';
    private const SITE   = 'abcdef0123456789abcdef0123456789';
    private const SITE_2 = 'fedcba9876543210fedcba9876543210';
    private const FIELD  = 'file............';

    /** @var array<string, string> "owner|field" => key of google_tts stored there */
    private array $records = [];
    /** @var list<string> owners whose record does not open */
    private array $damaged = [];

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../fixtures/util_shims.php';
    }

    /** @param list<string> $sites */
    private function key(array $sites): ?Key
    {
        $scope = Scope::ofModule(self::SLICE, static fn(string $module_id): array => $sites)->withField(self::FIELD);
        return Key::inScope($scope, $this->resolve(...), $this->answer(...));
    }

    /** as Store::resolveFor() */
    private function resolve(Scope $scope, string $vendor, string $context = ''): ?Secret
    {
        $this->assertSame('GOOGLE_TTS', Store::part($vendor));
        foreach ($scope->levels() as [, $owner, $field]) {
            if (in_array($owner, $this->damaged, true)) {
                throw new \UnexpectedValueException("The keys of $vendor stored for module $owner do not open - enter them again");
            }
            if (isset($this->records["$owner|$field"])) {
                return new Secret($this->records["$owner|$field"]);
            }
        }
        return Store::resolve($vendor, $context);
    }

    /**
     * as Store::answerFor()
     * @param list<string> $contexts
     * @return ?array{0: Level, 1: string, 2: bool}
     */
    private function answer(Scope $scope, string $vendor, array $contexts = ['']): ?array
    {
        foreach ($scope->levels() as [$level, $owner, $field]) {
            if (in_array($owner, $this->damaged, true)) {
                return [$level, $owner, true];
            }
            if (isset($this->records["$owner|$field"])) {
                return [$level, $owner, false];
            }
        }
        foreach ($contexts as $context) {
            if (Store::has($vendor, $context)) {
                return [Level::Install, '', false];
            }
        }
        return null;
    }

    public function test_key_fieldLevelWins_idNamesLevelAndModule(): void
    {
        define('AA_APIKEY_GOOGLE_TTS', 'server-key-0001');
        $this->records = [self::SITE . '|' => 'site-key-0002', self::SLICE . '|' => 'slice-key-0003', self::SLICE . '|' . self::FIELD => 'field-key-0004'];

        $key = $this->key([self::SITE]);
        $this->assertNotNull($key);
        $this->assertSame('field-key-0004', $key->secret->reveal());
        $this->assertSame('field:' . self::SLICE . ':' . self::FIELD, $key->id);

        unset($this->records[self::SLICE . '|' . self::FIELD]);
        $this->assertSame('module:' . self::SLICE, $this->key([self::SITE])?->id);

        unset($this->records[self::SLICE . '|']);
        $this->assertSame('site:' . self::SITE, $this->key([self::SITE])?->id);
    }

    public function test_key_serverConstantOfTheFirstSite(): void
    {
        define('AA_APIKEY_GOOGLE_TTS', 'server-key-0001');
        define('AA_APIKEY_GOOGLE_TTS_' . strtoupper(self::SITE), 'first-site-key-0005');
        define('AA_APIKEY_GOOGLE_TTS_' . strtoupper(self::SITE_2), 'second-site-key-0006');

        $key = $this->key([self::SITE, self::SITE_2]);
        $this->assertNotNull($key);
        $this->assertSame('first-site-key-0005', $key->secret->reveal());
        $this->assertSame('install:' . self::SITE, $key->id);
    }

    public function test_key_siteConstantAndCommonConstant_haveDifferentIds(): void
    {
        define('AA_APIKEY_GOOGLE_TTS', 'server-key-0001');
        define('AA_APIKEY_GOOGLE_TTS_' . strtoupper(self::SITE), 'site-key-0005');

        $own    = $this->key([self::SITE]);
        $common = $this->key([self::SITE_2]);
        $none   = $this->key([]);
        $this->assertSame('install:' . self::SITE, $own?->id);
        $this->assertSame('install:', $common?->id);
        $this->assertSame('server-key-0001', $common->secret->reveal());
        $this->assertSame('install:', $none?->id);
    }

    public function test_key_none_isNull(): void
    {
        $this->assertNull($this->key([self::SITE]));
        $this->assertNull($this->key([]));
    }

    public function test_key_damagedRecord_throws(): void
    {
        define('AA_APIKEY_GOOGLE_TTS', 'server-key-0001');
        $this->damaged = [self::SLICE];

        $this->expectException(\UnexpectedValueException::class);
        $this->key([self::SITE]);
    }
}
