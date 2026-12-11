<?php

declare(strict_types=1);

namespace Tests\Unit\Security;

use AA\Security\HttpUser;
use AA\Util\LogOnce;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Legacy\Fixtures\RecordingDb;

/**
 * The user name of an HTTP login the web server did not give (REMOTE_USER), and the log row of a page
 * that used such a name - one a day per page.
 */
final class HttpUserTest extends TestCase
{
    private array $server;

    public static function setUpBeforeClass(): void
    {
        // loading locsess.php warns about the missing web request; a separate process would report it as the test's
        set_error_handler(static fn(): bool => true);
        try {
            require_once __DIR__ . '/../fixtures/util_shims.php';             // ParamImplode()
            require_once __DIR__ . '/../Legacy/fixtures/store_fixtures.php';   // RecordingDb - the log
        } finally {
            restore_error_handler();
        }
    }

    protected function setUp(): void
    {
        $this->server = $_SERVER;
        unset($_SERVER['PHP_AUTH_USER'], $_SERVER['REMOTE_USER']);
        $_SERVER['HTTP_HOST']   = 'example.org';
        $_SERVER['REQUEST_URI'] = '/cz/profil?x=1';
        RecordingDb::reset();
        LogOnce::reset();
        RecordingDb::$answer = static fn(string $sql): array => str_contains($sql, 'count(*)') ? [['cnt' => 0]] : [];
        $GLOBALS['spareDBs'] = [new RecordingDb()];
    }

    protected function tearDown(): void
    {
        $_SERVER             = $this->server;
        $GLOBALS['spareDBs'] = [];
        RecordingDb::reset();
        LogOnce::reset();
    }

    #[DataProvider('requests')]
    public function test_unconfirmedName_isTheNameTheServerDidNotGive(?string $header, ?string $server, string $expected): void
    {
        if (!is_null($header)) {
            $_SERVER['PHP_AUTH_USER'] = $header;
        }
        if (!is_null($server)) {
            $_SERVER['REMOTE_USER'] = $server;
        }
        self::assertSame($expected, HttpUser::unconfirmedName());
    }

    public static function requests(): array
    {
        return [
            'no login'                       => [null, null, ''],
            'the server checked the name'    => ['jane', 'jane', ''],
            'only the server names the user' => [null, 'jane', ''],
            'empty header'                   => ['', null, ''],
            'the server gave no name'        => ['jane', null, 'jane'],
            'the server gave another name'   => ['jane', 'joe', 'jane'],
            'names differ in case'           => ['Jane', 'jane', 'Jane'],
        ];
    }

    public function test_noteUnconfirmed_writesARowForThePage(): void
    {
        HttpUser::noteUnconfirmed();

        $rows = RecordingDb::inserts('log');
        self::assertCount(1, $rows);
        self::assertSame(HttpUser::EVENT, $rows[0]['type']);
        self::assertSame('allowed:name:example.org/cz/profil', $rows[0]['selector'], 'no name and no query in the row');
    }

    #[DataProvider('readers')]
    public function test_noteUnconfirmed_tellsWhetherTheReaderExists(bool $is_reader, string $selector): void
    {
        HttpUser::noteUnconfirmed($is_reader);

        self::assertSame([$selector], array_column(RecordingDb::inserts('log'), 'selector'));
    }

    public static function readers(): array
    {
        return [
            'a reader of that name' => [true, 'allowed:reader:example.org/cz/profil'],
            'nobody of that name'   => [false, 'allowed:unknown:example.org/cz/profil'],
        ];
    }

    /** view.php shows any view - the row must tell which one */
    #[DataProvider('views')]
    public function test_noteUnconfirmed_keepsTheViewIdOfTheQuery(mixed $vid, string $page): void
    {
        $get                    = $_GET;
        $_SERVER['REQUEST_URI'] = '/aa/view.php?vid=1&x=2';
        $_GET['vid']            = $vid;
        try {
            HttpUser::noteUnconfirmed();
        } finally {
            $_GET = $get;
        }

        self::assertSame(["allowed:name:$page"], array_column(RecordingDb::inserts('log'), 'selector'));
    }

    public static function views(): array
    {
        return [
            'a view id'    => ['32', 'example.org/aa/view.php?vid=32'],
            'not a number' => ['32{x}', 'example.org/aa/view.php'],
            'too long'     => ['12345678901', 'example.org/aa/view.php'],
            'an array'     => [['32'], 'example.org/aa/view.php'],
        ];
    }

    /** the page comes from the request - made-up addresses must not fill the log; the limit is read once a process */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_noteUnconfirmed_stopsAtTheDailyLimit(): void
    {
        RecordingDb::$answer = static fn(string $sql): array => str_contains($sql, 'count(*)') ? [['cnt' => 500]] : [];

        HttpUser::noteUnconfirmed(true);

        self::assertCount(1, array_filter(RecordingDb::$log, static fn(string $sql): bool => str_contains($sql, 'count(*)')), 'the limit was asked for');
        self::assertSame([], RecordingDb::inserts('log'));
    }
}
