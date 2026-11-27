<?php

declare(strict_types=1);

namespace Tests\Unit\Manageraction;

use AA;
use AA\Manager;
use AA\Manageraction\View_Flag;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Legacy\Fixtures\RecordingDb;
use zids;

/**
 * The switches of the list of views: each direction sets its state - a view already so is not written,
 * only the one bit changes, in one statement, and only views of the slice of the list. An input form
 * is never kept inside pages - its form has no such setting.
 */
final class ViewFlagTest extends TestCase
{
    private const MODULE = 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1';

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../Legacy/fixtures/object_form_fixtures.php';
    }

    protected function setUp(): void
    {
        RecordingDb::reset();
        $GLOBALS['spareDBs'] = [new RecordingDb()];
        AA::$module_id = self::MODULE;
        self::perms(PS_FULLTEXT);
        // view 410: disabled and only inside pages; 411: nothing set; 412: an input form; 413: no flag (NULL); conditions as the database
        RecordingDb::$answer = static function (string $sql): array {
            if (!str_contains($sql, 'FROM view')) {
                return [];
            }
            $rows = [
                ['id' => '410', 'flag' => (string) (VIEW_FLAG_DISABLE | VIEW_FLAG_NODIRECT), 'type' => 'list'],
                ['id' => '411', 'flag' => '0', 'type' => 'list'],
                ['id' => '412', 'flag' => '0', 'type' => 'inputform'],
                ['id' => '413', 'flag' => null, 'type' => 'list'],
            ];
            preg_match('/flag\W*&\W*(\d+)\W*=\W*(\d+)/', $sql, $m);
            $null = str_contains($sql, 'flag IS NULL');
            return array_values(array_filter($rows, static fn(array $r): bool => ($r['flag'] === null) ? $null : (((int) $r['flag'] & (int) $m[1]) === (int) $m[2])));
        };
    }

    protected function tearDown(): void
    {
        $GLOBALS['spareDBs'] = [];
        RecordingDb::reset();
        unset($GLOBALS['permission_uid'], $GLOBALS['permission_to']);
        AA::$module_id = null;
    }

    public function test_perform_set_writesOnlyTheViewsWithoutTheBit(): void
    {
        $this->assertFalse(self::perform(VIEW_FLAG_DISABLE, true));
        $this->assertSame([[VIEW_FLAG_DISABLE, '411,412,413']], self::written());
    }

    public function test_perform_clear_writesOnlyTheViewsWithTheBit(): void
    {
        $this->assertFalse(self::perform(VIEW_FLAG_DISABLE, false));
        $this->assertSame([[VIEW_FLAG_DISABLE, '410']], self::written());
    }

    public function test_perform_insidePages_leavesInputFormsOut(): void
    {
        $this->assertFalse(self::perform(VIEW_FLAG_NODIRECT, true));
        $this->assertSame([[VIEW_FLAG_NODIRECT, '411,413']], self::written());
    }

    public function test_perform_allSoAlready_writesNothing(): void
    {
        RecordingDb::$answer = static fn(string $sql): array => [];
        $this->assertFalse(self::perform(VIEW_FLAG_DISABLE, true));
        $this->assertSame([], self::written());
    }

    public function test_perform_readsOnlyTheViewsOfTheSlice(): void
    {
        self::perform(VIEW_FLAG_NODIRECT, true);
        $selects = array_values(array_filter(RecordingDb::$log, static fn(string $sql): bool => str_contains($sql, 'FROM view')));
        $this->assertCount(1, $selects);
        $this->assertStringContainsString('slice_id = 0x' . self::MODULE, $selects[0]);
    }

    public function test_perform_withoutTheRight_writesNothing(): void
    {
        self::perms('');
        $this->assertIsString(self::perform(VIEW_FLAG_DISABLE, true));
        $this->assertSame([], self::written());
    }

    public function test_getName_namesEachDirection(): void
    {
        $names = array_map(static fn(array $a): string => (new View_Flag('x', self::MODULE, ...$a))->getName(), [[VIEW_FLAG_DISABLE, true], [VIEW_FLAG_DISABLE, false], [VIEW_FLAG_NODIRECT, true], [VIEW_FLAG_NODIRECT, false]]);
        $this->assertSame(4, count(array_unique(array_filter($names))));
    }

    private static function perms(string $letters): void
    {
        $GLOBALS['permission_uid'] = AuthGetUid();
        $GLOBALS['permission_to']  = ['aa' => [AA_ID => ''], 'slice' => [self::MODULE => $letters]];
    }

    private static function perform(int $flag, bool $on): string|false
    {
        $action = new View_Flag('x', self::MODULE, $flag, $on);
        return $action->perform((new \ReflectionClass(Manager::class))->newInstanceWithoutConstructor(), new zids(['410', '411', '412', '413'], 's'), null);
    }

    /** @return list<array{int, string}> each UPDATE of view: the bit it flips and the ids, which must be of the slice and keep the bit condition */
    private static function written(): array
    {
        $written = [];
        foreach (RecordingDb::$log as $sql) {
            if (str_starts_with($sql, 'UPDATE view')) {
                self::assertMatchesRegularExpression('/^UPDATE view SET flag = IFNULL\(flag, 0\) \^ (\d+) .*slice_id = 0x' . self::MODULE . '.*\(flag & \1\) = /', $sql);
                preg_match('/\) \^ (\d+).*\bid\W+(?:IN\W*\(([\d,]+)\)|=\W*(\d+))/', $sql, $m);
                $written[] = [(int) $m[1], ($m[2] ?? '') ?: ($m[3] ?? '')];
            }
        }
        return $written;
    }
}
