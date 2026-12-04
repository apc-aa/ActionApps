<?php

declare(strict_types=1);

// AuthGetUid() lives in include/locsess.php (loaded by the RecordingDb fixture), which needs the
// constants include/config.php normally provides. Safe test values, defined first.

namespace {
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
    ] as $k => $v) {
        if (!defined($k)) {
            define($k, $v);
        }
    }
}

namespace Tests\Unit\Cache {

    use AA\Cache\PageCache;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;

    /**
     * The logged-in user is part of the key every page builds on: view.php takes over a visitor's session,
     * so an output that depends on the user must not be served to the next visitor. Visitors without a
     * login keep one shared key.
     */
    final class PageCacheKeyUserTest extends TestCase
    {
        private mixed $auth   = null;
        private array $server = [];
        private array $cookie = [];

        public static function setUpBeforeClass(): void
        {
            require_once __DIR__ . '/../Legacy/fixtures/store_fixtures.php';
        }

        protected function setUp(): void
        {
            $this->auth   = $GLOBALS['auth'] ?? null;
            $this->server = $_SERVER;
            $this->cookie = $_COOKIE;
            $_SERVER['HTTP_HOST'] = 'example.org';
            $_COOKIE              = [];
        }

        protected function tearDown(): void
        {
            $GLOBALS['auth'] = $this->auth;
            $_SERVER         = $this->server;
            $_COOKIE         = $this->cookie;
        }

        /** @return array<string, array{?string, ?string}> the uid of the login (null = none), the uid in the key */
        public static function logins(): array
        {
            return [
                'no login'     => [null, null],
                'nobody'       => ['nobody', null],
                'empty uid'    => ['', null],
                'a reader'     => ['0123456789abcdef0123456789abcdef', '0123456789abcdef0123456789abcdef'],
                'an SQL user'  => ['127', '127'],
            ];
        }

        #[DataProvider('logins')]
        public function test_globalKeyArray_holds_the_logged_in_user(?string $login, ?string $in_key): void
        {
            $GLOBALS['auth'] = ($login === null) ? null : new class ($login) {
                public function __construct(private string $uid) {}

                public function getUid(): string
                {
                    return $this->uid;
                }
            };

            foreach ([true, false] as $with_cookies) {
                $this->assertSame($in_key, PageCache::globalKeyArray($with_cookies)['uid'] ?? null);
            }
        }

        public function test_two_users_get_different_keys_and_visitors_one(): void
        {
            $key = static function (?string $uid): array {
                $GLOBALS['auth'] = ($uid === null) ? null : new class ($uid) {
                    public function __construct(private string $uid) {}

                    public function getUid(): string
                    {
                        return $this->uid;
                    }
                };
                return PageCache::globalKeyArray();
            };

            $this->assertNotSame($key('1'), $key('2'));
            $this->assertSame($key(null), $key('nobody'));
        }
    }
}
