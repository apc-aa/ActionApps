<?php

declare(strict_types=1);

/**
 * {livesearch:<view_param>[:<placeholder>[:<default>]]} - a search box which lists the view for the typed text.
 * The view parameters and the default phrase reach AA__liveSearch() from the input, and must reach it as
 * written, whatever quotes, backslashes or entities they hold.
 */

namespace Tests\Unit\Legacy;

use AA;
use AA_Stringexpand_Livesearch;
use AA_Stringexpander;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunClassInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Legacy\Fixtures\InlineJs;
use Tests\Unit\Legacy\Fixtures\RecordingDb;

require_once __DIR__ . '/fixtures/InlineJs.php';

#[RunClassInSeparateProcess]
final class StringexpandLivesearchTest extends TestCase
{
    use InlineJs;

    public static function setUpBeforeClass(): void
    {
        // loading locsess.php warns about the missing web request
        set_error_handler(static fn(): bool => true);
        try {
            require_once __DIR__ . '/../fixtures/util_shims.php';
            require_once __DIR__ . '/fixtures/store_fixtures.php';   // RecordingDb - a default phrase lists the view, which is not found
        } finally {
            restore_error_handler();
        }
    }

    protected function setUp(): void
    {
        RecordingDb::reset();
        $GLOBALS['spareDBs'] = [new RecordingDb()];
        (new \ReflectionProperty(AA::class, 'stringexpander'))->setValue(null, new AA_Stringexpander());
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(AA::class, 'stringexpander'))->setValue(null, null);
        $GLOBALS['spareDBs'] = [];
        RecordingDb::reset();
    }

    private static function expand(string ...$args): string
    {
        // @ - a default phrase lists the view at once, and NormalizeArrayIndex() warns on its numeric cmd[] key
        return self::fixedId(@(new AA_Stringexpand_Livesearch([]))->expand(...$args), 'aa-ls');
    }

    /** @return array{string, string} the view parameters and the default phrase AA__liveSearch() gets on $event */
    private static function values(string $html, string $event): array
    {
        // the input holds them - inside another form the browser drops the <form> of the box
        $input = ($event === 'onsubmit') ? 'this.itemsearch' : 'this';
        self::assertStringStartsWith("AA__liveSearch('aa-lsID', $input.dataset.aaView, $input.dataset.aaDefault)", self::handler($html, $event));
        self::assertSame(1, preg_match('/<input [^>]*name=itemsearch data-aa-view="([^"]*)" data-aa-default="([^"]*)"/', $html, $m), $html);
        return array_map(static fn(string $v): string => html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8'), [$m[1], $m[2]]);
    }

    public static function plainCalls(): array
    {
        return [
            'view id, empty list' => [
                ['3650', 'search...', '-'],
                "\n            <article class=aa-widget id=aa-lsID>"
                . "\n              <header>"
                . "\n                <form action=? onsubmit=\"AA__liveSearch('aa-lsID', this.itemsearch.dataset.aaView, this.itemsearch.dataset.aaDefault); return false;\">"
                . "\n                  <input type=search class=itemsearch name=itemsearch data-aa-view=\"3650&amp;cmd[3650]=c-1-%22AA_LS_QUERY%22\" data-aa-default=\"AADoNotFindAnything\" oninput=\"AA__liveSearch('aa-lsID', this.dataset.aaView, this.dataset.aaDefault)\" placeholder=\"search...\"><i class=aa-utiltag></i>"
                . "\n                </form>"
                . "\n              </header>"
                . "\n              <section class=itemgroup onkeydown=\"AA__Keynavigate(event)\">      </section>"
                . "\n            </article>",
            ],
            'own conditions' => [
                ['3650&cmd[3650]=c-1-%22AA_LS_QUERY%22-2-publications', 'search for pubs...', '-'],
                "\n            <article class=aa-widget id=aa-lsID>"
                . "\n              <header>"
                . "\n                <form action=? onsubmit=\"AA__liveSearch('aa-lsID', this.itemsearch.dataset.aaView, this.itemsearch.dataset.aaDefault); return false;\">"
                . "\n                  <input type=search class=itemsearch name=itemsearch data-aa-view=\"3650&amp;cmd[3650]=c-1-%22AA_LS_QUERY%22-2-publications\" data-aa-default=\"AADoNotFindAnything\" oninput=\"AA__liveSearch('aa-lsID', this.dataset.aaView, this.dataset.aaDefault)\" placeholder=\"search for pubs...\"><i class=aa-utiltag></i>"
                . "\n                </form>"
                . "\n              </header>"
                . "\n              <section class=itemgroup onkeydown=\"AA__Keynavigate(event)\">      </section>"
                . "\n            </article>",
            ],
        ];
    }

    #[DataProvider('plainCalls')]
    public function test_expand_plainValues_markup(array $args, string $expected): void
    {
        self::assertSame($expected, self::expand(...$args));
    }

    /** what AA__liveSearch() got from today's plain calls */
    public static function plainValues(): array
    {
        return [
            'view id, empty list'  => [['3650', '', '-'], ['3650&cmd[3650]=c-1-%22AA_LS_QUERY%22', 'AADoNotFindAnything']],
            'own conditions'       => [['3650&cmd[3650]=c-1-%22AA_LS_QUERY%22-2-publications', '', '-'], ['3650&cmd[3650]=c-1-%22AA_LS_QUERY%22-2-publications', 'AADoNotFindAnything']],
            'default phrase'       => [['3650', '', 'water'], ['3650&cmd[3650]=c-1-%22AA_LS_QUERY%22', 'water']],
            'list from the start'  => [['3650', '', ''], ['3650&cmd[3650]=c-1-%22AA_LS_QUERY%22', '']],
        ];
    }

    #[DataProvider('plainValues')]
    public function test_expand_plainValues_sameValues(array $args, array $expected): void
    {
        $html = self::expand(...$args);
        self::assertSame($expected, self::values($html, 'onsubmit'));
        self::assertSame($expected, self::values($html, 'oninput'));
    }

    public static function texts(): array
    {
        return [
            'apostrophe'    => ["Bob's"],
            'double quote'  => ['say "hi"'],
            'backslash'     => ['C:\\temp\\'],
            'end of script' => ['</script><script>alert(1)</script>'],
            'less than'     => ['a < b'],
            'entities'      => ['Bob&apos;s &amp; &quot;co&quot;'],
        ];
    }

    #[DataProvider('texts')]
    public function test_expand_viewParameters_reachTheScriptAsWritten(string $text): void
    {
        $view = "3650&cmd[3650]=c-1-%22AA_LS_QUERY%22-2-$text";
        $html = self::expand($view, '', '-');
        self::assertSame([self::meant($view), 'AADoNotFindAnything'], self::values($html, 'onsubmit'));
        self::assertSame([self::meant($view), 'AADoNotFindAnything'], self::values($html, 'oninput'));
    }

    #[DataProvider('texts')]
    public function test_expand_defaultPhrase_reachesTheScriptAsWritten(string $text): void
    {
        $html = self::expand('3650', '', $text);
        self::assertSame(['3650&cmd[3650]=c-1-%22AA_LS_QUERY%22', $text], self::values($html, 'onsubmit'));
        self::assertSame(['3650&cmd[3650]=c-1-%22AA_LS_QUERY%22', $text], self::values($html, 'oninput'));
    }
}
