<?php

declare(strict_types=1);

/**
 * {rotator:<ids>:<code>[:<interval>[:<speed>[:<effect>[:<li_code>]]]]} - the frames of the items shown one after
 * another by AA_Rotator(). Speed and effect are written into its script as JavaScript strings: AA_Rotator()
 * gets them as written (it reads slow, fast or a number of milliseconds; any other speed is its default).
 */

namespace Tests\Unit\Legacy;

use AA;
use AA_Stringexpand_Rotator;
use AA_Stringexpander;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunClassInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Legacy\Fixtures\InlineJs;
use Tests\Unit\Legacy\Fixtures\RecordingDb;

require_once __DIR__ . '/fixtures/InlineJs.php';

#[RunClassInSeparateProcess]
final class StringexpandRotatorTest extends TestCase
{
    use InlineJs;

    private const SLICE = 'cafe0000000000000000000000000001';
    private const IDS   = 'a0000000000000000000000000000001-a0000000000000000000000000000002';

    public static function setUpBeforeClass(): void
    {
        // loading locsess.php warns about the missing web request
        set_error_handler(static fn(): bool => true);
        try {
            require_once __DIR__ . '/../fixtures/util_shims.php';
            require_once __DIR__ . '/fixtures/store_fixtures.php';
        } finally {
            restore_error_handler();
        }
    }

    protected function setUp(): void
    {
        RecordingDb::reset();
        // the two items and their slice exist, with no content - the frames are literal code
        RecordingDb::$answer = static function (string $sql): array {
            if (str_starts_with($sql, 'SELECT * FROM `slice`')) {
                return [['id' => pack_id(self::SLICE)] + array_fill_keys(AA::Metabase()->getColumnNames('slice'), '')];
            }
            if (!str_starts_with($sql, 'SELECT * FROM item')) {
                return [];
            }
            preg_match_all('/0x([0-9a-f]{32})/', $sql, $m);
            $empty = array_fill_keys(AA::Metabase()->getColumnNames('item'), '');
            return array_map(static fn(string $id): array => ['id' => pack_id($id), 'short_id' => (string) hexdec(substr($id, -4)), 'slice_id' => pack_id(self::SLICE), 'status_code' => '1'] + $empty, $m[1]);
        };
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
        return (new AA_Stringexpand_Rotator([]))->expand(self::IDS, '<p>frame</p>', ...$args);
    }

    /** @return list<string> the arguments speed and effect as AA_Rotator() gets them */
    private static function speedEffect(string $html): array
    {
        self::assertSame(1, preg_match('~<script>(AA_Rotator\\([^<]*\\);)</script>$~', $html, $m), $html);
        $strings = self::jsStrings($m[1]);
        self::assertCount(3, $strings, $m[1]);
        return [$strings[1], $strings[2]];
    }

    public static function plainCalls(): array
    {
        $frames = "<div class=rot-hide style=\" %s\"><p>frame</p></div>\n<div class=rot-hide style=\"display:none; %s\"><p>frame</p></div></div>";
        return [
            'defaults' => [
                [],
                '<div id="rota24a36d8ab54a175a71933d626c8144b" style="position:relative"><div class="rot-frames">' . sprintf($frames, '', '')
                . "</div><script>AA_Rotator('rota24a36d8ab54a175a71933d626c8144b', 3000, 2, '', '');</script>",
            ],
            'slow fade' => [
                ['5000', 'slow', 'fade'],
                '<div id="rota319f28a137fa995b10869d56694b28a" style="position:relative"><div class="rot-frames">' . sprintf($frames, 'position:absolute;', 'position:absolute;')
                . '<div class=rot-hight style="visibility:hidden"><p>frame</p></div>'
                . "</div><script>AA_Rotator('rota319f28a137fa995b10869d56694b28a', 5000, 2, 'slow', 'fade');</script>",
            ],
        ];
    }

    #[DataProvider('plainCalls')]
    public function test_expand_plainValues_markup(array $args, string $expected): void
    {
        self::assertSame($expected, self::expand(...$args));
    }

    public static function values(): array
    {
        return [
            'none'          => ['', ''],
            'slow'          => ['slow', ''],
            'fast, fade'    => ['fast', 'fade'],
            'milliseconds'  => ['800', 'fade'],
            'with unit'     => ['300 ms', ''],
            'fraction'      => ['0.5', ''],
            'word'          => ['medium', 'slide'],
            'apostrophe'    => ["slow'", "fade'"],
            'end of script' => ['</script><script>x()</script>', '</script>'],
            'expression'    => ["'+x()+'", "'+x()+'"],
            'backslash'     => ['fast\\', 'fade\\'],
        ];
    }

    #[DataProvider('values')]
    public function test_expand_speedAndEffect_reachTheScriptAsWritten(string $speed, string $effect): void
    {
        $html = self::expand('', $speed, $effect);
        self::assertSame([$speed, $effect], self::speedEffect($html));
        self::assertSame(1, substr_count($html, '</script>'), 'one script block');
    }
}
