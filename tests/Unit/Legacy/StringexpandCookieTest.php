<?php

declare(strict_types=1);

/**
 * {cookie:<name>} prints the value of one cookie. A browser may send a cookie named like
 * "name[key]", which PHP hands over as an array - there is no text to print, so the output is
 * empty instead of an error that stops the page.
 */

namespace Tests\Unit\Legacy;

use AA\Cache\PageCache;
use PHPUnit\Framework\Attributes\RunClassInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

#[RunClassInSeparateProcess]
final class StringexpandCookieTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        // loading locsess.php warns about the missing web request
        set_error_handler(static fn(): bool => true);
        try {
            require_once __DIR__ . '/../fixtures/util_shims.php';
        } finally {
            restore_error_handler();
        }
        if (!defined('CACHE_TTL')) {
            define('CACHE_TTL', 600);   // AA::Pagecache() - the list of all cookies switches its storing off
        }
    }

    protected function setUp(): void
    {
        // values read stay for the request - each test is a new one
        (new ReflectionProperty(PageCache::class, 'vary_reads'))->setValue(null, []);
        $_COOKIE = [];
    }

    public function test_expand_givesTheValue(): void
    {
        $_COOKIE['lang'] = 'cz';
        self::assertSame('cz', self::expand('lang'));
    }

    public function test_expand_missingCookie_isEmpty(): void
    {
        self::assertSame('', self::expand('lang'));
    }

    public function test_expand_cookieSentAsArray_isEmpty(): void
    {
        $_COOKIE['auth_email'] = ['x' => '1'];
        self::assertSame('', self::expand('auth_email'));
    }

    public function test_expand_noName_givesAllCookiesAsJson(): void
    {
        $_COOKIE = ['lang' => 'cz', 'seen' => '1'];
        self::assertSame(['lang' => 'cz', 'seen' => '1'], json_decode(self::expand(''), true));
    }

    // the JSON is mostly written into the page: markup of a value comes out escaped
    public function test_expand_noName_markupOfAValueIsEscaped(): void
    {
        $_COOKIE = ['x' => '</script><b title="a\'b">&amp;'];
        $json    = self::expand('');
        self::assertSame('{"x":"\u003C\/script\u003E\u003Cb title=\u0022a\u0027b\u0022\u003E\u0026amp;"}', $json);
        self::assertSame($_COOKIE, json_decode($json, true));
    }

    // the list is for the page - the session cookie is meant for the server only
    public function test_expand_noName_leavesTheSessionOut(): void
    {
        $_COOKIE = ['AA_Session' => '0123456789abcdef', 'lang' => 'cz'];
        self::assertSame(['lang' => 'cz'], json_decode(self::expand(''), true));
    }

    private static function expand(string $name): string
    {
        return (new \AA_Stringexpand_Cookie([]))->expand($name);
    }
}
