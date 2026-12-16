<?php

declare(strict_types=1);

/**
 * {eucookies:<text>:<accept>:<more>:<link>:<callback>:<disagree>:<type>} - the cookie bar and its settings in a
 * script of the page foot. The callback is the name of a function of the page, written there as code - only
 * a name (dotted path) is taken, anything else leaves the callback out.
 */

namespace Tests\Unit\Legacy;

use AA;
use AA_Stringexpand_Eucookies;
use AA_Stringexpander;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunClassInSeparateProcess;
use PHPUnit\Framework\TestCase;

#[RunClassInSeparateProcess]
final class StringexpandEucookiesTest extends TestCase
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

    // the requires of the page live in the expander - each test starts a page of its own
    protected function setUp(): void
    {
        (new \ReflectionProperty(AA::class, 'stringexpander'))->setValue(null, new AA_Stringexpander());
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(AA::class, 'stringexpander'))->setValue(null, null);
    }

    /** the page foot without the library */
    private static function foot(string ...$args): string
    {
        self::assertSame('', (new AA_Stringexpand_Eucookies([]))->expand(...$args));
        $foot = @AA::Stringexpander()->getRequireFoot();   // computeRequires() reads unset keys of its own arrays
        self::assertStringContainsString('smart-eu-cookies.min.js', $foot);
        return trim(preg_replace('~<script async src="[^"]*smart-eu-cookies\.min\.js"></script>~', '', $foot));
    }

    public static function plainCalls(): array
    {
        return [
            'callback only' => [
                ['', '', '', '', 'showMyAdds'],
                '<script> var smart_eu_config = {"options":{"callback":showMyAdds}}; </script>',
            ],
            'texts, top' => [
                ['This website uses cookies', 'OK', 'more', '//www.example.cz/cz/cookies-strategy', '', 'No', 'top'],
                '<script> var smart_eu_config = {"l18n":{"text":"This website uses cookies","accept":"OK","disagree":"No","more":"more","link":"\/\/www.example.cz\/cz\/cookies-strategy"}}; </script><style>.smart-eu-cookies {position:relative}</style>',
            ],
            'texts, dotted callback' => [
                ['Cookies', 'OK', '', '', 'myApp.consent'],
                '<script> var smart_eu_config = {"l18n":{"text":"Cookies","accept":"OK"},"options":{"callback":myApp.consent}}; </script>',
            ],
            'nothing' => [
                [],
                '',
            ],
        ];
    }

    #[DataProvider('plainCalls')]
    public function test_expand_plainValues_foot(array $args, string $expected): void
    {
        self::assertSame($expected, self::foot(...$args));
    }

    /** the settings stand in a <script>: < and > of a text are written as in {jsonstring} */
    public function test_expand_markupInAText_staysInTheSettings(): void
    {
        $foot = self::foot('Read <a href="/cookies">more</a></script>', 'OK');

        self::assertStringContainsString('"text":"Read \\u003Ca href=\\"\\/cookies\\"\\u003Emore\\u003C\\/a\\u003E\\u003C\\/script\\u003E"', $foot);
        self::assertSame(1, substr_count($foot, '</script>'));
    }

    public static function names(): array
    {
        return [
            'underscore' => ['_consent'],
            'dollar'     => ['$consent'],
            'digits'     => ['ga4Consent2'],
            'path'       => ['window.site.cookies.changed'],
        ];
    }

    #[DataProvider('names')]
    public function test_expand_functionName_isTheCallback(string $name): void
    {
        self::assertSame('<script> var smart_eu_config = {"options":{"callback":' . $name . '}}; </script>', self::foot('', '', '', '', $name));
    }

    public static function notNames(): array
    {
        return [
            'call'          => ['alert(1)'],
            'statement'     => ['x};alert(1);var y={'],
            'end of script' => ['</script><script>alert(1)</script>'],
            'quote'         => ['"x"'],
            'space'         => ['my callback'],
            'digit first'   => ['1st'],
            'empty step'    => ['a..b'],
            'dot at end'    => ['a.'],
        ];
    }

    #[DataProvider('notNames')]
    public function test_expand_notAName_leavesTheCallbackOut(string $callback): void
    {
        self::assertSame('', self::foot('', '', '', '', $callback));
        self::assertSame('<script> var smart_eu_config = {"l18n":{"text":"Cookies"}}; </script>', self::foot('Cookies', '', '', '', $callback));
    }
}
