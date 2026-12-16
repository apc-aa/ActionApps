<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use AA_Stringexpand_Redirect;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * {redirect:url:code} sends the code to header(), which stops the page for a text, and a code that is
 * no redirect leaves the visitor on a blank page. Only expand()'s status is tested - expand() itself
 * ends the request (go_url() exits).
 */
final class StringexpandRedirectTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        // loading locsess.php warns about the missing web request
        set_error_handler(static fn(): bool => true);
        try {
            require_once __DIR__ . '/../fixtures/util_shims.php';
            require_once __DIR__ . '/fixtures/store_fixtures.php';
            require_once __DIR__ . '/../../../include/stringexpand.php';
        } finally {
            restore_error_handler();
        }
    }

    /** @return iterable<string, array{string, int}> code written, status sent */
    public static function codes(): iterable
    {
        yield 'none'      => ['', 301];
        yield 'moved'     => ['301', 301];
        yield 'found'     => ['302', 302];
        yield 'see other' => ['303', 303];
        yield 'temporary' => ['307', 307];
        yield 'permanent' => ['308', 308];
        yield 'text'      => ['abc', 301];
        yield 'ok'        => ['200', 301];
        yield 'not found' => ['404', 301];
    }

    #[DataProvider('codes')]
    public function test_statusCode_isARedirect(string $code, int $status): void
    {
        self::assertSame($status, AA_Stringexpand_Redirect::statusCode($code));
    }
}
