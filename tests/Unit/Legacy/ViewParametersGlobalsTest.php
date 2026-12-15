<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use AA_Set;
use AA_View;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A view with a numeric vid nested in a page ({view.php?vid=5}, a banner, f_v) reads and clears the
 * global $cmd and $set. The page may hold anything there: set=x in the URL or a cookie is a string.
 */
final class ViewParametersGlobalsTest extends TestCase
{
    /** globals parseViewParameters() reads or add_vars() writes */
    private const GLOBALS = ['cmd', 'set', 'vid', 'als', 'x'];

    /** @var array<string, mixed> */
    private array $saved_globals = [];

    public static function setUpBeforeClass(): void
    {
        // loading locsess.php warns about the missing web request
        set_error_handler(static fn(): bool => true);
        try {
            require_once __DIR__ . '/../fixtures/util_shims.php';
            require_once __DIR__ . '/fixtures/store_fixtures.php';
            require_once __DIR__ . '/../../../include/view.php';
        } finally {
            restore_error_handler();
        }
    }

    protected function setUp(): void
    {
        foreach (self::GLOBALS as $name) {
            if (array_key_exists($name, $GLOBALS)) {
                $this->saved_globals[$name] = $GLOBALS[$name];
            }
            unset($GLOBALS[$name]);
        }
    }

    protected function tearDown(): void
    {
        foreach (self::GLOBALS as $name) {
            unset($GLOBALS[$name]);
        }
        foreach ($this->saved_globals as $name => $value) {
            $GLOBALS[$name] = $value;
        }
    }

    /** AA_View::parseViewParameters() - quiet about the parameters the test leaves out */
    private static function parse(string $query_string): array
    {
        set_error_handler(static fn(int $no): bool => in_array($no, [E_WARNING, E_NOTICE, E_DEPRECATED], true));
        try {
            return AA_View::parseViewParameters($query_string);
        } finally {
            restore_error_handler();
        }
    }

    public static function pageGlobals(): array
    {
        return [
            'none'            => [null],
            'string from URL' => ['abc'],
            'object'          => ['AA_Set'],   // created in the test: the provider runs before setUpBeforeClass() loads AA
            'other view'      => [[7 => 'random-1']],
        ];
    }

    #[DataProvider('pageGlobals')]
    public function test_parseViewParameters_nestedViewWhateverTheGlobalSet(mixed $global): void
    {
        $GLOBALS['set'] = ($global === 'AA_Set') ? new AA_Set() : $global;
        $GLOBALS['cmd'] = $global;

        $params = self::parse('vid=5&set[5]=random-2');

        self::assertSame('2', $params['random']);
        self::assertSame('random-2', $params['forcache'][0]['set'][5]);
    }

    /** view.php?vid[]=1 - the view of the URL is no view then */
    public function test_parseViewParameters_vidArrayFromUrl(): void
    {
        $GLOBALS['vid'] = ['1'];
        $GLOBALS['cmd'] = ['1' => 'x-1-1'];

        $params = self::parse('');

        self::assertNull($params['vid'] ?? null);
    }

    /** the call clears only its own view, the parameters of other views stay */
    public function test_parseViewParameters_otherViewsKeepTheirParameters(): void
    {
        $GLOBALS['set'] = [7 => 'random-1', 5 => 'random-9'];

        self::parse('vid=5&set[5]=random-2');

        self::assertSame([7 => 'random-1', 5 => 'random-2'], $GLOBALS['set']);
    }
}
