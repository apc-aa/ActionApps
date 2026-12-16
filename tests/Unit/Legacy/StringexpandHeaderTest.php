<?php

declare(strict_types=1);

/**
 * {header:<code>} sets a header of the page. Every call must run: a page that sets 404 and then 200
 * and then 404 again ends with 404, so the result may not come from the cache of the request.
 */

namespace Tests\Unit\Legacy;

use AA;
use PHPUnit\Framework\Attributes\RunClassInSeparateProcess;
use PHPUnit\Framework\TestCase;

#[RunClassInSeparateProcess]
final class StringexpandHeaderTest extends TestCase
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
    }

    protected function setUp(): void
    {
        AA::$headers = [];
    }

    public function test_expand_repeatedCall_runsAgain(): void
    {
        StrExp('header', ['404']);
        StrExp('header', ['200']);
        StrExp('header', ['404']);
        self::assertSame('HTTP/1.0 404 Not Found', AA::$headers['status']);
    }

    public function test_expand_printsNothing(): void
    {
        self::assertSame('', StrExp('header', ['json']));
        self::assertSame('application/json', AA::$headers['type']);
    }
}
