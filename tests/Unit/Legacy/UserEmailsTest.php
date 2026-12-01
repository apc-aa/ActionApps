<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use PHPUnit\Framework\TestCase;
use Tests\Unit\Legacy\Fixtures\RecordingDb;

// GetUserEmails() lives in include/perm_core.php, which the legacy boot loads
require_once __DIR__ . '/fixtures/object_form_fixtures.php';

/**
 * The e-mails a user may pick in the admin selects: those owned by the modules the user manages,
 * all of them for a user who manages every slice.
 */
final class UserEmailsTest extends TestCase
{
    private const MODULE = '7a7a7a7a7a7a7a7a7a7a7a7a7a7a7a7a';
    private const OTHER  = '8b8b8b8b8b8b8b8b8b8b8b8b8b8b8b8b';
    private const ROWS   = [
        ['id' => '12', 'description' => 'Own', 'owner' => self::MODULE],
        ['id' => '7', 'description' => 'Foreign', 'owner' => self::OTHER],
    ];

    private array $saved = [];

    protected function setUp(): void
    {
        foreach (['permission_uid', 'permission_to', 'r_superuser', 'auth', 'spareDBs'] as $key) {
            $this->saved[$key] = $GLOBALS[$key] ?? null;
        }
        $GLOBALS['auth'] = new class {
            public function getUid(): string
            {
                return 'uid-1';
            }
        };
        $GLOBALS['permission_uid'] = 'uid-1';
        RecordingDb::reset();
        RecordingDb::$answer   = static fn(string $sql): array => self::ROWS;
        $GLOBALS['spareDBs'] = [new RecordingDb()];
    }

    protected function tearDown(): void
    {
        RecordingDb::reset();
        foreach ($this->saved as $key => $value) {
            $GLOBALS[$key] = $value;
        }
    }

    /** the perms of the user: in the whole AA and module => letters */
    private static function perms(string $aa, array $slices): void
    {
        $GLOBALS['permission_to'] = ['aa' => [AA_ID => $aa], 'slice' => $slices];
    }

    public function test_GetUserEmails_ofTheModulesTheUserManages(): void
    {
        self::perms('', [self::MODULE => PS_EDIT_SELF_ITEMS, self::OTHER => PS_ALERTS_STATS]);

        self::assertSame([12 => 'Own', 7 => 'Foreign'], GetUserEmails('user template'), 'id => description, in the order of the database');
        self::assertCount(1, RecordingDb::$log);
        self::assertMatchesRegularExpression("/FROM email WHERE type = 'user template' AND owner_module_id = 0x" . self::MODULE . '$/', RecordingDb::$log[0]);
    }

    public function test_GetUserEmails_everyTypeWhenNoneIsAsked(): void
    {
        self::perms('', [self::MODULE => PS_EDIT_SELF_ITEMS, self::OTHER => PS_EDIT_SELF_ITEMS]);

        GetUserEmails();
        self::assertMatchesRegularExpression('/FROM email WHERE owner_module_id IN \(0x' . self::MODULE . ',0x' . self::OTHER . '\)$/', RecordingDb::$log[0]);
    }

    public function test_GetUserEmails_managerOfAllSlicesGetsAll(): void
    {
        self::perms(PS_MANAGE_ALL_SLICES, []);

        self::assertSame([12 => 'Own', 7 => 'Foreign'], GetUserEmails('user template'));
        self::assertMatchesRegularExpression("/FROM email WHERE type = 'user template'$/", RecordingDb::$log[0]);
    }

    public function test_GetUserEmails_noModuleNoQuery(): void
    {
        self::perms('', [self::MODULE => PS_ALERTS_STATS]);

        self::assertSame([], GetUserEmails('user template'));
        self::assertSame([], RecordingDb::$log);
    }
}
