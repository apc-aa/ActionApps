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
 * the other bits of the flag stay, and only views of the slice of the list change.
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
        // view 410: disabled and only inside pages; view 411: nothing set
        RecordingDb::$answer = static fn(string $sql): array => str_contains($sql, 'FROM view')
            ? [['id' => '410', 'flag' => (string) (VIEW_FLAG_DISABLE | VIEW_FLAG_NODIRECT)], ['id' => '411', 'flag' => '0']]
            : [];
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
        $this->assertSame(['411' => VIEW_FLAG_DISABLE], self::written());
    }

    public function test_perform_clear_keepsTheOtherBits(): void
    {
        $this->assertFalse(self::perform(VIEW_FLAG_DISABLE, false));
        $this->assertSame(['410' => VIEW_FLAG_NODIRECT], self::written());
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
        return $action->perform((new \ReflectionClass(Manager::class))->newInstanceWithoutConstructor(), new zids(['410', '411'], 's'), null);
    }

    /** @return array<string, int> view id => the flag written to it */
    private static function written(): array
    {
        $written = [];
        foreach (RecordingDb::$log as $sql) {
            if (preg_match('/^UPDATE `view` SET .*flag`?\s*=\s*\'?(\d+)\'?.*\bid`?\s*=\s*\'?(\d+)/', $sql, $m)) {
                $written[$m[2]] = (int) $m[1];
            }
        }
        return $written;
    }
}
