<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use AA\Expand\HttpInclude;
use AA\Http\Response;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Fixtures\FakeHttp;

/**
 * What {include:...} puts on the wire.
 *
 * Templates on live installs depend on every one of these details: the server name prefixed to a
 * bare path, the visitor's cookies forwarded to a local URL (that is how an included page knows
 * who is reading it), URL_PARAMETERS substituted, and the error text handed back instead of the
 * page. Written against AA_Http first so it pinned the old behaviour, then moved onto
 * AA\Expand\HttpInclude - the one assertion that changed is the method, and it changed because
 * the old one was a bug (see the last test).
 *
 * include/stringexpand.php cannot be loaded on its own (perm_core, formutil, a session and a
 * database), so the class and the two functions are extracted from the real file and evaluated
 * without their parent, in the same way tests/Unit/Legacy/ImgCacheUrlTest.php does it.
 */
final class StringexpandIncludeTest extends TestCase
{
    private const CLS = 'AA_Test_Stringexpand_Include';

    private FakeHttp $http;

    /** LogOnce::daily() calls of the class under test: [event, selector, params] */
    private static array $logged = [];

    private static bool $fileman_created = false;

    /** requests made through AA_Session::unlocked() */
    private static int $unlocked = 0;

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../fixtures/FakeHttp.php';
        if (class_exists(self::CLS, false)) {
            return;
        }
        $source = (string) file_get_contents(__DIR__ . '/../../../include/stringexpand.php');

        eval('abstract class AA_Test_Stringexpand { public $itemview = null; }');
        // the two whose real bodies would drag the application in are renamed on the way in, so
        // they cannot clash with include/util.php if another test file loaded it first
        eval('
            function aa_test_self_server() { return "https://example.org"; }
            function aa_test_shtml_query_string() { return "a=1&b=2"; }
            function aa_test_module_property($module_id, $property) { return $GLOBALS["aa_test_fileman_dir"][$module_id] ?? ""; }
        ');
        // these keep their names - whichever definition is already loaded does the same job
        foreach ([
            'DeBackslash'    => 'return $a;',
            'aa_json_decode' => 'return json_decode($a, true);',
            'json2arr'       => 'return json_decode($a, true);',
        ] as $name => $body) {
            if (!function_exists($name)) {
                eval("function {$name}(\$a = null, \$b = null) { {$body} }");
            }
        }

        $rename = [
            // the extracted snippet has no `use` line of its own
            'HttpInclude::'           => '\AA\Expand\HttpInclude::',
            'SiteFile::'              => '\AA\Util\SiteFile::',
            'LogOnce::daily('         => '\Tests\Unit\Legacy\StringexpandIncludeTest::recordLog(',
            'AA_Session::unlocked('   => '\Tests\Unit\Legacy\StringexpandIncludeTest::unlocked(',
            'unpack_id('              => 'bin2hex(',
            'AA::$site_id'            => '($GLOBALS["aa_test_site_id"] ?? null)',
            'AA_Slice::getModuleProperty(' => 'aa_test_module_property(',
            'PageCache::'             => '\AA\Cache\PageCache::',
            'self_server()'           => 'aa_test_self_server()',
            'shtml_query_string()'    => 'aa_test_shtml_query_string()',
            'class AA_Stringexpand_Include extends AA_Stringexpand' => 'class AA_Test_Stringexpand_Include extends AA_Test_Stringexpand',
            'expandFilenameWithHttp(' => 'aa_test_expandFilenameWithHttp(',
        ];
        eval(strtr(self::extract($source, T_CLASS, 'AA_Stringexpand_Include'), $rename));
        eval(strtr(self::extract($source, T_FUNCTION, 'expandFilenameWithHttp'), $rename));
        if (!function_exists('json2asoc')) {   // another test may have loaded the real file already
            eval(self::extract($source, T_FUNCTION, 'json2asoc'));
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::$fileman_created && is_dir(FILEMAN_BASE_DIR) && rmdir(FILEMAN_BASE_DIR);
    }

    /** stands in for LogOnce::daily(), so the test sees every call and reaches no database */
    /** stands for AA_Session::unlocked(): counts the requests made with the session unlocked */
    public static function unlocked(callable $request): string
    {
        self::$unlocked++;
        return $request();
    }

    public static function recordLog(string $event, string $selector, string|array $params = ''): bool
    {
        self::$logged[] = [$event, $selector, $params];

        return true;
    }

    protected function setUp(): void
    {
        // each test is a request of its own - forget the cookies read by the previous one
        (new \ReflectionProperty(\AA\Cache\PageCache::class, 'vary_reads'))->setValue(null, []);
        $_COOKIE    = [];
        $this->http = new FakeHttp([new Response(200, 'the page')]);
        HttpInclude::useHttp($this->http);
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(\AA\Cache\PageCache::class, 'vary_reads'))->setValue(null, []);
        HttpInclude::useHttp(null);
    }

    /** Source of one class or function, from its keyword to the closing brace (comments/strings safe) */
    private static function extract(string $source, int $keyword, string $name): string
    {
        $tokens = token_get_all($source);
        $start  = null;
        $depth  = 0;
        $out    = '';
        foreach ($tokens as $i => $token) {
            if (is_null($start)) {
                if (is_array($token) && $token[0] === $keyword && ($tokens[$i + 2][1] ?? '') === $name) {
                    $start = $i;
                } else {
                    continue;
                }
            }
            $text = is_array($token) ? $token[1] : $token;
            $out .= $text;
            if ($text === '{') {
                $depth++;
            } elseif ($text === '}' && --$depth === 0) {
                return $out;
            }
        }
        self::fail("$name not found in include/stringexpand.php");
    }

    private static function expand(string $fn, string $type = '', string $headers = '', string $data = '', string $err = ''): string
    {
        $cls = self::CLS;

        return (new $cls())->expand($fn, $type, $headers, $data, $err);
    }

    /** expand() in a template of the slice $slice_id */
    private static function expandIn(string $slice_id, string $fn, string $type): string
    {
        $cls      = self::CLS;
        $expander = new $cls();
        $expander->itemview = (object) ['slice_info' => ['id' => hex2bin($slice_id)]];

        return $expander->expand($fn, $type);
    }

    /** a File Manager directory below FILEMAN_BASE_DIR, defined here unless another test did */
    private static function filemanDir(string $name): string
    {
        if (!defined('FILEMAN_BASE_DIR')) {
            define('FILEMAN_BASE_DIR', sys_get_temp_dir() . '/aa-include-fileman-' . bin2hex(random_bytes(6)) . '/');
            self::$fileman_created = true;
        }
        $dir = FILEMAN_BASE_DIR . $name;
        is_dir($dir) || mkdir($dir, 0o777, true);

        return $dir;
    }

    /** @return array{method: string, url: string, body: ?string, headers: array<string, string>} */
    private function lastCall(): array
    {
        self::assertNotEmpty($this->http->calls, 'nothing was fetched at all');

        return $this->http->calls[array_key_last($this->http->calls)];
    }

    public function test_nothingToIncludeFetchesNothing(): void
    {
        self::assertSame('', self::expand(''));
        self::assertSame([], $this->http->calls);
    }

    public function test_anExplicitVerbGoesStraightToTheTransport(): void
    {
        self::assertSame('the page', self::expand('https://example.org/x', 'PUT', '{"X-Key":"k"}', 'body', 'oops'));

        $sent = $this->lastCall();
        self::assertSame('PUT', $sent['method']);
        self::assertSame('https://example.org/x', $sent['url']);
        self::assertSame('body', $sent['body']);
        self::assertSame('k', $sent['headers']['X-Key']);
    }

    public function test_aBarePathIsAskedOfThisServer(): void
    {
        self::expand('reports/daily.shtml');
        self::assertSame('https://example.org/reports/daily.shtml', $this->lastCall()['url'], 'a slash is added where it is missing');

        self::expand('/reports/daily.shtml');
        self::assertSame('https://example.org/reports/daily.shtml', $this->lastCall()['url']);
    }

    public function test_theVisitorsCookiesGoAlongToOurOwnServerOnly(): void
    {
        $_COOKIE = ['AA_Session' => 'abc', 'lang' => 'cs'];

        self::expand('/reports/daily.shtml');
        self::assertSame('AA_Session=abc; lang=cs', $this->lastCall()['headers']['Cookie'], 'an included page has to know who is reading it');

        self::expand('https://elsewhere.example/x');
        self::assertArrayNotHasKey('Cookie', $this->lastCall()['headers'], 'a stranger never sees our session');

        self::expand('/reports/daily.shtml', 'http', '{"Cookie":"mine=1"}');
        self::assertSame('mine=1', $this->lastCall()['headers']['Cookie'], 'a cookie the template set is left alone');
    }

    public function test_onlyARequestCarryingTheVisitorsSessionRunsWithTheSessionUnlocked(): void
    {
        self::$unlocked = 0;
        $_COOKIE        = ['lang' => 'cs'];
        self::expand('/reports/daily.shtml');
        self::assertSame(0, self::$unlocked, 'no session cookie: the page asked for opens no session');

        $_COOKIE = ['AA_Session' => 'abc'];
        self::expand('https://elsewhere.example/x');
        self::expand('/reports/daily.shtml', 'http', '{"Cookie":"mine=1"}');
        self::assertSame(0, self::$unlocked, 'the session cookie does not go along');

        self::assertSame('the page', self::expand('/reports/daily.shtml'));
        self::assertSame(1, self::$unlocked, 'the page asked for would wait for the session this request holds');
    }

    public function test_anAjaxIncludeSaysSo(): void
    {
        self::expand('/reports/daily.shtml', 'ajax');

        self::assertSame('XMLHttpRequest', $this->lastCall()['headers']['X-Requested-With']);
    }

    public function test_theQueryStringOfThisPageCanBePassedOn(): void
    {
        self::expand('/reports/daily.shtml?URL_PARAMETERS');

        self::assertSame('https://example.org/reports/daily.shtml?a=1&b=2', $this->lastCall()['url']);
    }

    public function test_noAnswerLeavesTheTemplateWithNothingRatherThanFalse(): void
    {
        HttpInclude::useHttp(new FakeHttp([new Response(500, 'server on fire')]));

        self::assertSame('', self::expand('/reports/daily.shtml'), 'a template must never render the word "false"');
    }

    /**
     * The fix, and the only assertion that changed with the move. The old path handed the
     * transport an empty method, and AA_Http read an empty method plus any header as POST. A local
     * include always gets a Cookie header when the visitor has cookies, so every
     * {include:/local/path} rendered for a logged-in visitor used to be a POST nobody asked for.
     */
    public function test_aLocalIncludeIsAGetNowThatAHeaderNoLongerForcesAPost(): void
    {
        $_COOKIE = ['AA_Session' => 'abc'];

        self::expand('/reports/daily.shtml');

        self::assertSame('GET', $this->lastCall()['method']);
        self::assertArrayHasKey('Cookie', $this->lastCall()['headers'], 'the header that used to turn this into a POST is still sent');
    }

    public function test_anIncludeWithABodyIsStillAPost(): void
    {
        self::expand('/reports/daily.shtml', 'http', '', 'q=kombucha');

        self::assertSame('POST', $this->lastCall()['method']);
        self::assertSame('q=kombucha', $this->lastCall()['body']);
    }

    /** readfile and site print nothing, not even a file of the document root or of a File Manager directory, and log the slice or site of the template, not the name */
    public function test_removedTypes_readNothing(): void
    {
        $docroot = sys_get_temp_dir() . '/aa-include-readfile-' . bin2hex(random_bytes(6));
        mkdir("$docroot/parts", 0o777, true);
        file_put_contents("$docroot/parts/menu.html", '<ul></ul>');
        $dir = self::filemanDir('parts');
        file_put_contents("$dir/menu.html", '<ul></ul>');
        $saved = [$_SERVER['DOCUMENT_ROOT'] ?? null, $GLOBALS['slice_id'] ?? null, $GLOBALS['site_fileman_dir'] ?? null];
        $_SERVER['DOCUMENT_ROOT'] = $docroot;
        self::$logged = [];
        try {
            $slice = '0123456789abcdef0123456789abcdef';
            self::assertSame('', self::expandIn($slice, 'parts/menu.html', 'readfile'));
            self::assertSame('', self::expandIn($slice, 'parts/{qs:p}.html', 'readfile'));
            $GLOBALS['site_fileman_dir'] = 'parts';   // a visitor could set it by ?site_fileman_dir=
            self::assertSame('', self::expandIn($slice, 'menu.html', 'site'), 'the file is there, yet not read');
            $GLOBALS['slice_id'] = 'fedcba9876543210fedcba9876543210';   // a static view has only the slice_id of the request
            $GLOBALS['aa_test_site_id'] = '00112233445566778899aabbccddeeff';
            self::assertSame('', self::expand('menu.html', 'site'));
            self::assertSame([], $this->http->calls, 'nor fetched in its place');
            self::assertSame([
                ['FILE_DENY', "readfile:$slice", 'parts/menu.html'],
                ['FILE_DENY', "readfile:$slice", 'parts/{qs:p}.html'],
                ['FILE_DENY', "site:$slice", 'menu.html'],
                ['FILE_DENY', 'site:00112233445566778899aabbccddeeff', 'menu.html'],
            ], self::$logged, 'one selector per slice or site whatever the name, never the slice_id of the request');
        } finally {
            [$_SERVER['DOCUMENT_ROOT'], $GLOBALS['slice_id'], $GLOBALS['site_fileman_dir']] = $saved;
            unset($GLOBALS['aa_test_site_id']);
            unlink("$docroot/parts/menu.html");
            rmdir("$docroot/parts");
            rmdir($docroot);
            unlink("$dir/menu.html");
            rmdir($dir);
        }
    }

    /** fileman prints a file of the slice's File Manager directory */
    public function test_fileman_readsAFileOfTheFileManagerDirectory(): void
    {
        $dir = self::filemanDir('web');
        file_put_contents("$dir/disclaimer.html", '<p>disclaimer</p>');
        $GLOBALS['aa_test_fileman_dir'] = ['0123456789abcdef0123456789abcdef' => 'web', 'fedcba9876543210fedcba9876543210' => ''];
        $saved = $GLOBALS['slice_id'] ?? null;
        try {
            $GLOBALS['slice_id'] = '0123456789abcdef0123456789abcdef';
            self::assertSame('<p>disclaimer</p>', self::expand('disclaimer.html', 'fileman'));
            self::assertSame('', self::expand('missing.html', 'fileman'));

            // the refusals log a row: seen already, so the test reaches no database
            (new \ReflectionProperty(\AA\Util\LogOnce::class, 'seen'))->setValue(null, ['FILE_DENY' . "\0fileman:" . realpath("$dir/disclaimer.html") => true]);
            self::assertSame('', self::expand('../web/disclaimer.html', 'fileman'), 'never up out of the directory');
            $GLOBALS['slice_id'] = 'fedcba9876543210fedcba9876543210';
            self::assertSame('', self::expand('disclaimer.html', 'fileman'), 'a slice without a File Manager directory reads nothing - not the directory of all of them');
        } finally {
            \AA\Util\LogOnce::reset();
            $GLOBALS['slice_id'] = $saved;
            unset($GLOBALS['aa_test_fileman_dir']);
            unlink("$dir/disclaimer.html");
            rmdir($dir);
        }
    }
}
