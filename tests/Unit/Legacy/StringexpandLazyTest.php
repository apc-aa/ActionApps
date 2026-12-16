<?php

declare(strict_types=1);

/**
 * {lazy:<url>[:<placeholder>[:<mode>]]} - a box the page script fills from the address in data-aa-url
 * (nolazy: filled on the server). The address must reach the script as written, whatever quotes it holds;
 * the server keeps fetching the address as written.
 */

namespace Tests\Unit\Legacy;

use AA;
use AA\Expand\HttpInclude;
use AA\Http\Response;
use AA_Stringexpand_Lazy;
use AA_Stringexpander;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunClassInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Fixtures\FakeHttp;
use Tests\Unit\Legacy\Fixtures\InlineJs;

require_once __DIR__ . '/fixtures/InlineJs.php';

#[RunClassInSeparateProcess]
final class StringexpandLazyTest extends TestCase
{
    use InlineJs;

    private FakeHttp $http;

    public static function setUpBeforeClass(): void
    {
        // loading locsess.php warns about the missing web request
        set_error_handler(static fn(): bool => true);
        try {
            require_once __DIR__ . '/../fixtures/util_shims.php';
            require_once __DIR__ . '/../fixtures/FakeHttp.php';
        } finally {
            restore_error_handler();
        }
    }

    // the requires of the page live in the expander - each test starts a page of its own
    protected function setUp(): void
    {
        (new \ReflectionProperty(AA::class, 'stringexpander'))->setValue(null, new AA_Stringexpander());
        HttpInclude::useHttp($this->http = new FakeHttp([new Response(200, '<p>loaded</p>')]));
        $_SERVER['REQUEST_URI'] = '/page.html?x=1';   // the address of an include may take the parameters of the page
    }

    protected function tearDown(): void
    {
        HttpInclude::useHttp(null);
        unset($_SERVER['REQUEST_URI']);
        (new \ReflectionProperty(AA::class, 'stringexpander'))->setValue(null, null);
    }

    private static function expand(string ...$args): string
    {
        return self::fixedId((new AA_Stringexpand_Lazy([]))->expand(...$args), 'lazy_');
    }

    /** the address the page script loads */
    private static function url(string $html): string
    {
        self::assertSame(1, preg_match('/ data-aa-url="([^"]*)"/', $html, $m), $html);
        return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    public static function plainCalls(): array
    {
        $loader = '<span class="aa-defaultloader"><img src="/aa/images/loader.gif" alt="loading" title="loading" width="16" height="16" ></span>';
        return [
            'default' => [
                ['/apc-aa/view.php?vid=22'],
                "<div class=aa-lazydiv id=lazy_ID data-aa-url=\"/apc-aa/view.php?vid=22\">$loader</div>\n",
            ],
            'placeholder, view parameters' => [
                ['/aaa/view.php?vid=22&cmd[22]=x-22-5', 'Loading...'],
                "<div class=aa-lazydiv id=lazy_ID data-aa-url=\"/aaa/view.php?vid=22&amp;cmd[22]=x-22-5\">Loading...</div>\n",
            ],
            'now' => [
                ['/aaa/view.php?vid=15', '', 'now'],
                "<div class=aa-lazydiv-now id=lazy_ID data-aa-url=\"/aaa/view.php?vid=15\">$loader</div>\n",
            ],
            'nolazy' => [
                ['https://example.org/aaa/view.php?vid=15&cmd[15]=c-1-x', '', 'nolazy'],
                "<div class=aa-lazydiv-nolazy id=lazy_ID data-aa-url=\"https://example.org/aaa/view.php?vid=15&amp;cmd[15]=c-1-x\"><p>loaded</p></div>\n",
            ],
        ];
    }

    #[DataProvider('plainCalls')]
    public function test_expand_plainValues_markup(array $args, string $expected): void
    {
        self::assertSame($expected, self::expand(...$args));
    }

    public function test_expand_plainValues_sameAddress(): void
    {
        self::assertSame('/aaa/view.php?vid=22&cmd[22]=x-22-5', self::url(self::expand('/aaa/view.php?vid=22&cmd[22]=x-22-5', 'Loading...')));
    }

    public static function addresses(): array
    {
        return [
            'double quote' => ['/x.php?a="b"'],
            'apostrophe'   => ["/x.php?a='b'"],
            'markup'       => ['/x.php?a=<b>&c=1'],
            'entities'     => ['/x.php?a=1&amp;b=&quot;2&quot;'],
        ];
    }

    #[DataProvider('addresses')]
    public function test_expand_address_reachesTheScriptAsWritten(string $url): void
    {
        self::assertSame(self::meant($url), self::url(self::expand($url)));
        self::assertSame(self::meant($url), self::url(self::expand($url, '', 'now')));
    }

    #[DataProvider('addresses')]
    public function test_expand_nolazy_fetchesAndKeepsTheAddressAsWritten(string $url): void
    {
        $html = self::expand("https://example.org$url", '', 'nolazy');
        self::assertSame(self::meant("https://example.org$url"), self::url($html));
        self::assertSame("https://example.org$url", $this->http->calls[0]['url']);
    }
}
