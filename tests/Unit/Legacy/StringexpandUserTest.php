<?php

declare(strict_types=1);

/**
 * {user} without a parameter prints the login name of the visitor. An anonymous visitor has none
 * (the "nobody" login leaves the name empty, only {user:id} says "nobody"), so the output is empty -
 * a template tells logged-in visitors apart by {ifset:{user}:...}.
 */

namespace Tests\Unit\Legacy;

use AA;
use AA\Cache\PageCache;
use AA\Security\HttpUser;
use AA\Util\LogOnce;
use PHPUnit\Framework\Attributes\RunClassInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Tests\Unit\Legacy\Fixtures\RecordingDb;

#[RunClassInSeparateProcess]
final class StringexpandUserTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        // loading locsess.php warns about the missing web request
        set_error_handler(static fn(): bool => true);
        try {
            require_once __DIR__ . '/../fixtures/util_shims.php';
            require_once __DIR__ . '/fixtures/store_fixtures.php';   // RecordingDb - the log row of a name the server did not check
        } finally {
            restore_error_handler();
        }
    }

    protected function setUp(): void
    {
        (new ReflectionProperty(AA::class, 'pagecache'))->setValue(null, new PageCache(600));
        unset($_SERVER['PHP_AUTH_USER'], $_SERVER['REMOTE_USER'], $GLOBALS['auth']);
        RecordingDb::reset();
        LogOnce::reset();
        RecordingDb::$answer = static fn(string $sql): array => str_contains($sql, 'count(*)') ? [['cnt' => 0]] : [];
        $GLOBALS['spareDBs'] = [new RecordingDb()];
    }

    protected function tearDown(): void
    {
        $GLOBALS['spareDBs'] = [];
        unset($GLOBALS['slice_info'], $GLOBALS['vid'], $GLOBALS['view_info']);
        RecordingDb::reset();
        LogOnce::reset();
    }

    public function test_expand_anonymousVisitor_isEmpty(): void
    {
        self::assertSame('', self::expand());
    }

    public function test_expand_nobodyLogin_isEmpty(): void
    {
        $GLOBALS['auth'] = self::login('');
        self::assertSame('', self::expand());
    }

    public function test_expand_loggedUser_givesTheLoginName(): void
    {
        $GLOBALS['auth'] = self::login('jane');
        self::assertSame('jane', self::expand());
    }

    public function test_expand_httpAuthentication_givesItsName(): void
    {
        $_SERVER['PHP_AUTH_USER'] = 'basic';
        self::assertSame('basic', self::expand());
        unset($_SERVER['PHP_AUTH_USER']);
        $_SERVER['REMOTE_USER'] = 'remote';
        self::assertSame('remote', self::expand());
    }

    /** a name the web server did not give still works, and the page is noted in the log */
    public function test_expand_nameTheServerDidNotGive_isNoted(): void
    {
        $_SERVER['HTTP_HOST']     = 'example.org';
        $_SERVER['REQUEST_URI']   = '/cz/profil?x=1';
        $_SERVER['PHP_AUTH_USER'] = 'basic';

        self::assertSame('basic', self::expand());

        $rows = RecordingDb::inserts('log');
        self::assertCount(1, $rows);
        self::assertSame(HttpUser::EVENT, $rows[0]['type']);
        self::assertSame('allowed:name:example.org/cz/profil', $rows[0]['selector']);
    }

    /** the note looks no reader up: no query more, and _#ID_COUNT of the page's last listing stays */
    public function test_expand_nameTheServerDidNotGive_asksForNoReader(): void
    {
        $_SERVER['PHP_AUTH_USER'] = 'basic';
        self::readerSlice(null);
        $GLOBALS['QueryIDsCount'] = 7;
        try {
            self::expand();
            self::assertSame(7, $GLOBALS['QueryIDsCount']);
            self::assertSame([], array_filter(RecordingDb::$log, static fn(string $sql): bool => !str_contains($sql, 'log')));
        } finally {
            unset($GLOBALS['QueryIDsCount']);
        }
    }

    public function test_expand_idOfANameTheServerDidNotGive_notesTheReader(): void
    {
        $_SERVER['HTTP_HOST']     = 'example.org';
        $_SERVER['REQUEST_URI']   = '/cz/profil';
        $_SERVER['PHP_AUTH_USER'] = 'basic';
        self::readerSlice('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
        try {
            self::assertSame('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', self::expand('id'));
        } finally {
            unset($GLOBALS['QueryIDsCount']);
        }
        self::assertSame(['allowed:reader:example.org/cz/profil'], array_column(RecordingDb::inserts('log'), 'selector'));
    }

    public function test_expand_idOfANameNoReaderHas_notesItAsUnknown(): void
    {
        $_SERVER['HTTP_HOST']     = 'example.org';
        $_SERVER['REQUEST_URI']   = '/cz/profil';
        $_SERVER['PHP_AUTH_USER'] = 'basic';
        self::readerSlice(null);
        try {
            self::assertSame('', self::expand('id'));
        } finally {
            unset($GLOBALS['QueryIDsCount']);
        }
        self::assertSame(['allowed:unknown:example.org/cz/profil'], array_column(RecordingDb::inserts('log'), 'selector'));
    }

    public function test_expand_nameTheServerGave_isNotNoted(): void
    {
        $_SERVER['PHP_AUTH_USER'] = 'basic';
        $_SERVER['REMOTE_USER']   = 'basic';

        self::assertSame('basic', self::expand());
        self::assertSame([], RecordingDb::inserts('log'));
    }

    public function test_expand_password_isNotNoted(): void
    {
        $_SERVER['PHP_AUTH_USER'] = 'basic';
        $_SERVER['PHP_AUTH_PW']   = 'secret';
        try {
            self::assertSame('secret', self::expand('password'));
        } finally {
            unset($_SERVER['PHP_AUTH_PW']);
        }
        self::assertSame([], RecordingDb::inserts('log'));
    }

    public function test_expand_anonymousVisitor_idWithoutWarnings(): void
    {
        $warnings = [];
        set_error_handler(static function (int $no, string $msg) use (&$warnings): bool {
            $warnings[] = $msg;
            return true;
        });
        try {
            // first: "global $auth" in AuthGetUid() would create the variable it checks
            self::assertSame('', StrExpand('AA_Stringexpand_User', ['']), 'the cached path of a page without a login');
            self::assertSame('', self::expand('id'));
        } finally {
            restore_error_handler();
        }
        self::assertSame([], $warnings);
    }

    public function test_expand_nobodyLogin_idIsNobody(): void
    {
        $GLOBALS['auth'] = self::login('', 'nobody');
        self::assertSame('nobody', self::expand('id'));
    }

    /** the install has one slice of readers; the search for a reader finds this one (null: nobody) */
    private static function readerSlice(?string $reader_id): void
    {
        // what the item search reads of the page it runs on - nothing here
        $GLOBALS['slice_info'] = $GLOBALS['vid'] = $GLOBALS['view_info'] = null;
        RecordingDb::$answer   = static fn(string $sql): array => match (true) {
            str_contains($sql, 'count(*)')         => [['cnt' => 0]],
            str_contains($sql, 'ReaderManagement') => [['unpackid' => '0123456789abcdef0123456789abcdef']],
            str_contains($sql, 'FROM item')        => $reader_id ? [['itemid' => pack_id($reader_id)]] : [],
            default                                => [],
        };
    }

    private static function expand(string $field = ''): string
    {
        return (new \AA_Stringexpand_User([]))->expand($field);
    }

    private static function login(string $uname, string $uid = ''): object
    {
        return new class ($uname, $uid) {
            public function __construct(private string $uname, private string $uid) {}

            public function getUname(): string
            {
                return $this->uname;
            }

            public function getUid(): string
            {
                return $this->uid;
            }
        };
    }
}
