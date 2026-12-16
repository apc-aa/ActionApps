<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use AA;
use AA_Stringexpand_Debug;
use PHPUnit\Framework\TestCase;

/**
 * {debug:<text>} - a level that is no number prints the count of database connections; it must not stop the page.
 */
final class StringexpandDebugTest extends TestCase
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

    public function test_expand_textLevel_printsTheDatabaseInstances(): void
    {
        $debug = AA::$debug;
        try {
            self::assertMatchesRegularExpression('/^\nDatabase instances: \d+$/', (new AA_Stringexpand_Debug(null))->expand('text'));
            self::assertSame($debug, AA::$debug, 'the debug level stays');
        } finally {
            AA::$debug = $debug;
        }
    }
}
