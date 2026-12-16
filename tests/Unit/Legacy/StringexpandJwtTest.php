<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use AA;
use AA\Cache\PageCache;
use AA_Perm;
use AA_Stringexpand_Jwtdecode;
use AA_Stringexpand_Jwtencode;
use Firebase\JWT\JWT;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * {jwtencode} checks a name and a password and signs a token for the user, {jwtdecode} reads the token of the
 * Authorization header. Both depend on what only this request carries, so nothing they made may be stored
 * for another request.
 */
final class StringexpandJwtTest extends TestCase
{
    private const KEY   = '0123456789abcdef0123456789abcdef';        // 32 bytes
    private const SHORT = 'only-sixteen-b..';
    private const UID   = '7';

    private ?AA_Perm $outer_perm = null;   // null: a test before put back the null it had found
    /** @var list<array{string, string}> name and password of each check */
    public static array $checks = [];

    public static function setUpBeforeClass(): void
    {
        // loading locsess.php warns about the missing web request
        set_error_handler(static fn(): bool => true);
        try {
            require_once __DIR__ . '/../fixtures/util_shims.php';
            require_once __DIR__ . '/fixtures/store_fixtures.php';
        } finally {
            restore_error_handler();
        }
        if (!defined('CACHE_TTL')) {
            define('CACHE_TTL', 600);                                 // AA::Pagecache()
        }
    }

    protected function setUp(): void
    {
        class_exists('AA_Perm');   // include/perm_core.php sets AA::$perm
        $this->outer_perm = AA::$perm;
        self::$checks     = [];
        AA::$perm = new class ([]) extends AA_Perm {
            public function authenticateUsername($username, $password, $code2fa = '', bool $template = false): false|string
            {
                StringexpandJwtTest::$checks[] = [(string) $username, (string) $password];
                return ($password === 'right') ? '7' : false;
            }
        };
        self::nostore(false);
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['Authorization']);
    }

    protected function tearDown(): void
    {
        AA::$perm = $this->outer_perm;
        self::nostore(false);
        unset($_SERVER['HTTP_AUTHORIZATION']);
    }

    private static function nostore(?bool $set = null): bool
    {
        $flag = new ReflectionProperty(PageCache::class, 'cache_nostore');
        if ($set !== null) {
            $flag->setValue(AA::Pagecache(), $set);
        }
        return $flag->getValue(AA::Pagecache());
    }

    private static function token(array $claims, string $key = self::KEY): string
    {
        return JWT::encode($claims + ['exp' => time() + 600], $key, 'HS256');
    }

    public function test_jwtencode_rightPasswordGivesATokenForTheUser(): void
    {
        $jwt = (new AA_Stringexpand_Jwtencode([]))->expand(self::KEY, 'eva', 'right', '60');

        $claims = (array) JWT::decode($jwt, new \Firebase\JWT\Key(self::KEY, 'HS256'));
        self::assertSame(self::UID, $claims['sub']);
        self::assertSame([['eva', 'right']], self::$checks);
    }

    public function test_jwtencode_thePageIsNotStored_alsoWhenThePasswordIsWrong(): void
    {
        self::assertSame('', (new AA_Stringexpand_Jwtencode([]))->expand(self::KEY, 'eva', 'wrong'));
        self::assertTrue(self::nostore());

        self::nostore(false);
        self::assertNotSame('', (new AA_Stringexpand_Jwtencode([]))->expand(self::KEY, 'eva', 'right'));
        self::assertTrue(self::nostore());
    }

    public function test_jwtencode_keyTooShortToSign_givesNothingForAnyPasswordAndChecksNone(): void
    {
        self::assertSame('', (new AA_Stringexpand_Jwtencode([]))->expand(self::SHORT, 'eva', 'right'));
        self::assertSame('', (new AA_Stringexpand_Jwtencode([]))->expand(self::SHORT, 'eva', 'wrong'));
        self::assertSame([], self::$checks);
    }

    public function test_jwtdecode_validTokenGivesTheUserAndThePageIsNotStored(): void
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . self::token(['sub' => self::UID]);

        self::assertSame(self::UID, (new AA_Stringexpand_Jwtdecode([]))->expand(self::KEY));
        self::assertTrue(self::nostore());
    }

    public function test_jwtdecode_noHeader_givesNothingAndThePageIsNotStored(): void
    {
        self::assertSame('', (new AA_Stringexpand_Jwtdecode([]))->expand(self::KEY));
        self::assertTrue(self::nostore(), 'the stored page would answer a request with a token, too');
    }

    public function test_jwtdecode_isNotReusedInsideTheRequest(): void
    {
        self::assertFalse((new AA_Stringexpand_Jwtdecode([]))->doCache());
    }

    public function test_jwtdecode_tokenOfAnotherKeyGivesNothing(): void
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . self::token(['sub' => self::UID], 'ffffffffffffffffffffffffffffffff');

        self::assertSame('', (new AA_Stringexpand_Jwtdecode([]))->expand(self::KEY));
    }

    public function test_jwtdecode_headerWithoutASpaceGivesNothingAndNoWarning(): void
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer';
        set_error_handler(static function (int $no, string $msg): never {
            throw new \ErrorException($msg, 0, $no);
        });
        try {
            self::assertSame('', (new AA_Stringexpand_Jwtdecode([]))->expand(self::KEY));
        } finally {
            restore_error_handler();
        }
    }

    public function test_jwtdecode_validityAsked_tokenWithoutItGivesNothing(): void
    {
        // not a reader id: the validity text cannot be worked out, and the token carries none
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . self::token(['sub' => self::UID]);

        self::assertSame('', (new AA_Stringexpand_Jwtdecode([]))->expand(self::KEY, '_#VALIDITY'));
    }
}
