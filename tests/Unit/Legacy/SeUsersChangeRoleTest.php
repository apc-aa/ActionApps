<?php

declare(strict_types=1);

// store_fixtures loads the real locsess.php (class AA), which needs the constants include/config.php normally provides.

namespace {
    foreach ([
        'AA_INSTAL_URL'   => 'http://localhost/aa/',
        'AA_INSTAL_PATH'  => '/aa/',
        'IMG_UPLOAD_PATH' => sys_get_temp_dir() . '/',
        'AA_BASE_PATH'    => dirname(__DIR__, 3) . '/',
        'PERM_LIB'        => 'sql',
        'DB_HOST'         => 'localhost',
        'DB_NAME'         => 'aa_test',
        'DB_USER'         => 'aa',
        'DB_PASSWORD'     => '',
    ] as $k => $v) {
        if (!defined($k)) {
            define($k, $v);
        }
    }
}

namespace Tests\Unit\Legacy {

    use AA;
    use AA_Perm;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;

    /** ChangeRole() (include/se_users.php) gives a user a role in a slice. The role name comes from the
     *  request, so only the roles a slice has may pass - SUPER belongs to the whole AA, not to a slice. */
    final class SeUsersChangeRoleTest extends TestCase
    {
        private mixed $perm = null;

        public static function setUpBeforeClass(): void
        {
            // loading locsess.php warns about the missing web request
            set_error_handler(static fn(): bool => true);
            try {
                require_once __DIR__ . '/fixtures/store_fixtures.php';
                require_once __DIR__ . '/../../../include/se_users.php';
            } finally {
                restore_error_handler();
            }
        }

        protected function setUp(): void
        {
            class_exists(AA_Perm::class);              // its first load sets AA::$perm - not over the stub
            $this->perm    = AA::$perm;
            // a granted role stops at addPerm(): the cache invalidation after it would need a database
            AA::$perm = new class {
                public function getModulePerms(string $user_id, string $obj_id, bool $whole = true): string
                {
                    return '';
                }

                public function addPerm(string $user_id, string $obj_id, string $obj_type, mixed $perm): never
                {
                    throw new \LogicException("addPerm $perm");
                }
            };
        }

        protected function tearDown(): void
        {
            AA::$perm = $this->perm;
        }

        /** @return array<string, array{string}> */
        public static function foreignRoles(): array
        {
            return [
                'superadmin' => ['SUPER'],
                'unknown'    => ['OWNER'],
                'lowercase'  => ['editor'],
                'empty'      => [''],
            ];
        }

        #[DataProvider('foreignRoles')]
        public function test_role_outside_the_slice_roles_is_not_granted(string $role): void
        {
            // the editor holds letters no role has, so compare() puts it above every role and only the name decides
            $this->expectNotToPerformAssertions();
            \ChangeRole('7', false, '7e5700000000000000000000000000ab', AA_Perm::ROLES['ADMINISTRATOR']['perm'] . 'XYZ', $role);
        }

        public function test_slice_role_is_granted(): void
        {
            $this->expectExceptionMessage('addPerm ' . AA_Perm::ROLES['EDITOR']['id']);
            \ChangeRole('7', false, '7e5700000000000000000000000000ab', AA_Perm::ROLES['ADMINISTRATOR']['perm'], 'EDITOR');
        }

        /** an administrator appoints another one - the creator of a module hands it over without a superadmin */
        public function test_own_role_is_granted(): void
        {
            $this->expectExceptionMessage('addPerm ' . AA_Perm::ROLES['ADMINISTRATOR']['id']);
            \ChangeRole('7', false, '7e5700000000000000000000000000ab', AA_Perm::ROLES['ADMINISTRATOR']['perm'], 'ADMINISTRATOR');
        }

        /** @return array<string, array{string, string, string, bool}>  role of the user, of who changes it, the new role */
        public static function roleChanges(): array
        {
            return [
                'administrator appoints an administrator'       => ['', 'ADMINISTRATOR', 'ADMINISTRATOR', true],
                'administrator promotes an editor'              => ['EDITOR', 'ADMINISTRATOR', 'ADMINISTRATOR', true],
                'administrator gives a lower role'              => ['', 'ADMINISTRATOR', 'AUTHOR', true],
                'administrator does not demote an administrator' => ['ADMINISTRATOR', 'ADMINISTRATOR', 'EDITOR', false],
                'administrator does not touch a superadmin'     => ['SUPER', 'ADMINISTRATOR', 'AUTHOR', false],
                'editor gives no role above the own'            => ['', 'EDITOR', 'ADMINISTRATOR', false],
                'editor does not change an editor'              => ['EDITOR', 'EDITOR', 'AUTHOR', false],
                'superadmin changes an administrator'           => ['ADMINISTRATOR', 'SUPER', 'EDITOR', true],
            ];
        }

        #[DataProvider('roleChanges')]
        public function test_CanChangeRole_upToTheOwnRole_onlyOfUsersBelow(string $user, string $editor, string $role, bool $may): void
        {
            $perm = static fn(string $name): string => ($name === '') ? '' : AA_Perm::ROLES[$name]['perm'];

            self::assertSame($may, \CanChangeRole($perm($user), $perm($editor), $perm($role)));
            // the roles as stored - by their digit
            $id = static fn(string $name): string => ($name === '') ? '' : AA_Perm::ROLES[$name]['id'];
            self::assertSame($may, \CanChangeRole($id($user), $id($editor), $id($role)));
        }

        /** rights that only differ are not more: an editor with one right of an administrator gives no administrator role */
        public function test_CanChangeRole_theRoleLiesWithinTheOwnRights(): void
        {
            $editor_plus = AA_Perm::ROLES['EDITOR']['perm'] . PS_USERS;

            self::assertFalse(\CanChangeRole('', $editor_plus, AA_Perm::ROLES['ADMINISTRATOR']['perm']));
            self::assertTrue(\CanChangeRole('', $editor_plus, AA_Perm::ROLES['EDITOR']['perm']));
        }

        /** an account with rights to the whole AA only (to add modules) has no role in the module yet */
        public function test_CanChangeRole_anAccountWithRightsToTheWholeAaGetsARole(): void
        {
            self::assertTrue(\CanChangeRole(AA_Perm::aaRights(false, true), AA_Perm::ROLES['ADMINISTRATOR']['id'], AA_Perm::ROLES['EDITOR']['perm']));
        }
    }
}
