<?php

declare(strict_types=1);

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
        'CACHE_TTL'       => 600,
    ] as $k => $v) {
        if (!defined($k)) {
            define($k, $v);
        }
    }
}

namespace Tests\Unit\Legacy {

    use AA;
    use AA_Module;
    use AA_Module_Links;
    use AA_Module_Polls;
    use AA_Module_Site;
    use AA_Perm;
    use AA_Slice;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;
    use Tests\Unit\Legacy\Fixtures\FakeAuth;
    use Tests\Unit\Legacy\Fixtures\FakeFields;
    use Tests\Unit\Legacy\Fixtures\FakeSlice;
    use Tests\Unit\Legacy\Fixtures\RecordingDb;

    /**
     * The right to add modules given to an account that is no superadmin: the creator becomes the
     * administrator of the new module (or could not open it), and a new module is copied only from
     * a template or from a module the creator administers - a copy hands out the source's definition.
     */
    final class PermAddModulesTest extends TestCase
    {
        private const NEW   = 'b5e9a2c4d6f8b0a1c3e5f7a9b1d3e5f7';
        private const SLICE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
        private const SITE  = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
        private const OTHER = 'cccccccccccccccccccccccccccccccc';

        private mixed $perm = null;
        private mixed $dbs  = null;

        public static function setUpBeforeClass(): void
        {
            require_once __DIR__ . '/fixtures/store_fixtures.php';
            require_once __DIR__ . '/../../../include/mgettext.php';
            class_exists(AA_Perm::class);   // include/perm_core.php: the PS_* letters, IsSuperadmin(), CheckPerms()
        }

        protected function setUp(): void
        {
            $this->perm = AA::$perm ?? null;
            $this->dbs  = $GLOBALS['spareDBs'] ?? null;
            AA::$perm   = new AA_Perm(['sql']);
            RecordingDb::reset();
            $GLOBALS['spareDBs'] = [new RecordingDb()];
        }

        protected function tearDown(): void
        {
            AA::$perm = $this->perm;
            $GLOBALS['spareDBs'] = $this->dbs;
            RecordingDb::reset();
            $modules = new \ReflectionProperty(AA_Module::class, '_modules');
            $all     = $modules->getValue();
            unset($all[self::SLICE], $all[self::SITE], $all[self::OTHER]);
            $modules->setValue(null, $all);
            unset($GLOBALS['auth'], $GLOBALS['permission_uid'], $GLOBALS['permission_to'], $GLOBALS['r_superuser']);
        }

        /** AA's permission cache as AA_Perm::cache() leaves it for user 7
         *  @param array<string, string> $roles module id => role */
        private static function loggedIn(string $aa_rights, array $roles = []): void
        {
            $GLOBALS['auth']           = new FakeAuth('7');
            $GLOBALS['permission_uid'] = '7';
            $GLOBALS['permission_to']  = [
                'aa'    => [AA_ID => AA_Perm::resolveRoles($aa_rights)],
                'slice' => array_map(static fn(string $role): string => AA_Perm::ROLES[$role]['perm'], $roles),
            ];
            $GLOBALS['r_superuser']    = ($aa_rights === AA_Perm::ROLES['SUPER']['id']) ? [AA_ID => true] : [];
        }

        private static function site(string $id): void
        {
            $modules = new \ReflectionProperty(AA_Module::class, '_modules');
            $modules->setValue(null, [$id => new AA_Module_Site($id)] + $modules->getValue());
        }

        // ------------------------------------------------------------- the creator's role

        public function test_addCreatedModule_aCreatorBelowSuperadmin_becomesItsAdministrator(): void
        {
            self::loggedIn(PS_ADD);

            self::assertTrue(AA::$perm->addCreatedModule(self::NEW, '7'));

            $new = self::NEW;
            self::assertSame([
                "DELETE FROM `perms`  WHERE object_type = 'slice' AND objectid = '$new' AND userid = '7'",
                "INSERT INTO `perms` (`object_type`,`objectid`,`userid`,`perm`) VALUES ('slice','$new','7','3')",
            ], RecordingDb::$log);
            self::assertSame([], $GLOBALS['permission_to'], 'the cached perms do not know the role - read again');
        }

        public function test_addCreatedModule_aSuperadmin_getsNoRole(): void
        {
            self::loggedIn(AA_Perm::ROLES['SUPER']['id']);

            self::assertTrue(AA::$perm->addCreatedModule(self::NEW, '7'));

            self::assertSame([], RecordingDb::$log);
            self::assertNotSame([], $GLOBALS['permission_to']);
        }

        /** IsSuperadmin() answers for the logged-in user - another one (an import run from the queue) is
         *  looked up in the perm storage */
        public function test_addCreatedModule_anotherUserThanTheLoggedIn_isJudgedByTheStorage(): void
        {
            self::loggedIn(AA_Perm::ROLES['SUPER']['id']);
            RecordingDb::$answer = static fn(string $sql): array => (str_contains($sql, 'FROM `perms`') && str_contains($sql, "'28'"))
                ? [['userid' => '28', 'objectid' => AA_ID, 'perm' => AA_Perm::ROLES['SUPER']['id']]] : [];

            self::assertTrue(AA::$perm->addCreatedModule(self::NEW, '29'));
            self::assertStringContainsString("VALUES ('slice','" . self::NEW . "','29','3')", implode("\n", RecordingDb::$log));

            RecordingDb::$log = [];
            self::assertTrue(AA::$perm->addCreatedModule(self::NEW, '28'));
            self::assertStringNotContainsString('INSERT', implode("\n", RecordingDb::$log), 'a superadmin gets no role');
        }

        public function test_addCreatedModule_noCreator_writesNoRole(): void
        {
            self::loggedIn(PS_ADD);

            self::assertTrue(AA::$perm->addCreatedModule(self::NEW, ''));

            self::assertSame([], RecordingDb::$log);
        }

        public function test_addCreatedModule_aRefusedWrite_isReported(): void
        {
            self::loggedIn(PS_ADD);
            RecordingDb::$refuse_on = 'INSERT INTO `perms`';

            self::assertFalse(AA::$perm->addCreatedModule(self::NEW, '7'));
        }

        // ------------------------------------------------------------- what the account form stores

        /** @return array<string, array{bool, bool, string}> */
        public static function aaRights(): array
        {
            return [
                'nothing'                        => [false, false, ''],
                'add modules, apps included'     => [false, true, 'QU'],
                'superadmin'                     => [true, false, '4'],
                'superadmin has the right anyway' => [true, true, '4'],
            ];
        }

        #[DataProvider('aaRights')]
        public function test_aaRights_theStoredValue(bool $super, bool $add, string $stored): void
        {
            self::assertSame($stored, AA_Perm::aaRights($super, $add));
        }

        /** the letters work as stored: no role digit, so nothing of a slice role and no superadmin */
        public function test_aaRights_theLettersAlone_areNoRoleOnAnyModule(): void
        {
            self::loggedIn(AA_Perm::aaRights(false, true), [self::SLICE => 'ADMINISTRATOR']);

            self::assertTrue(CheckPerms('7', 'aa', AA_ID, PS_ADD));
            self::assertTrue(CheckPerms('7', 'aa', AA_ID, PS_INSTALL_APP));
            self::assertFalse(CheckPerms('7', 'aa', AA_ID, PS_NEW_USER));
            self::assertFalse(IsSuperadmin());
            self::assertFalse(IfSlPerm(PS_EDIT, self::OTHER), 'a module without a role');
            self::assertFalse(IfSlPerm(PS_ADD, self::SLICE), 'IfSlPerm() answers by the role in the module - ask the aa object');
        }

        /** @return array<string, array{string, list<string>}> the right the form sends => the writes to the 'aa' row */
        public static function storedRights(): array
        {
            $where = "object_type = 'aa' AND objectid = '" . AA_ID . "' AND userid = '7'";
            return [
                'the letters'        => ['QU', ["DELETE FROM `perms`  WHERE $where", "INSERT INTO `perms` (`object_type`,`objectid`,`userid`,`perm`) VALUES ('aa','" . AA_ID . "','7','QU')"]],
                'nothing ticked'     => ['', ["DELETE FROM `perms`  WHERE $where"]],
                'the form unchanged' => ['AA_NO_CHANGE', []],
            ];
        }

        /** @param list<string> $writes */
        #[DataProvider('storedRights')]
        public function test_ChangeUserData_theRightToTheWholeAa(string $aa_rights, array $writes): void
        {
            require_once AA_BASE_PATH . 'include/um_util.php';
            $err    = [];
            $record = ['uid' => '7', 'mail' => 'jana@example.org', 'givenname' => 'Jana', 'sn' => 'Nova', 'userpassword' => ''];

            ChangeUserData($err, '7', $record, $aa_rights);

            self::assertSame([], $err);
            self::assertSame($writes, array_values(array_filter(RecordingDb::$log, static fn(string $sql): bool => str_contains($sql, '`perms`') && !str_starts_with($sql, 'SELECT'))));
        }

        /** only they have a role in every module - the lists of a module's users take them from here */
        public function test_superadmins_leaveOutTheSingleRights(): void
        {
            RecordingDb::$answer = static fn(string $sql): array => [
                ['userid' => '5', 'perm' => '4'],
                ['userid' => '7', 'perm' => 'QU'],
                ['userid' => '9', 'perm' => 'Q'],
            ];

            self::assertSame(['5' => '4'], AA::$perm->superadmins());
        }

        /** the form stores the right only when it differs from this: a superadmin through a group shows
         *  as one, so ticking another right does not replace the group's role by the user's own row */
        public function test_aaRightsOf_theOwnRowAndTheSuperRoleOfAGroup(): void
        {
            // user 32: own row 'QU'; user 31: no own row, superadmin through group 40 (ids no other test of
            // the class asks about - the SQL backend remembers the groups of a user)
            RecordingDb::$answer = static fn(string $sql): array => match (true) {
                str_contains($sql, 'FROM `membership`') => str_contains($sql, "'31'") ? [['groupid' => '40']] : [],
                str_contains($sql, "objectid = '")      => [['userid' => '32', 'perm' => 'QU']],                             // getObjectsPerms()
                str_contains($sql, "'40'")              => [['userid' => '40', 'objectid' => AA_ID, 'perm' => '4']],          // getJoinedPerms() of user 31
                str_contains($sql, "'32'")              => [['userid' => '32', 'objectid' => AA_ID, 'perm' => 'QU']],
                default                                 => [],
            };

            self::assertSame('QU', AA::$perm->aaRightsOf('32'));
            self::assertSame(AA_Perm::aaRights(false, true), AA::$perm->aaRightsOf('32'));
            self::assertSame(AA_Perm::ROLES['SUPER']['id'], AA::$perm->aaRightsOf('31'));
            self::assertSame('', AA::$perm->aaRightsOf('33'));
        }

        /** a row with one letter of the pair (older data) differs from both states of the box, so a save writes it */
        public function test_aaRightsOf_oneLetterAloneIsNeitherStateOfTheForm(): void
        {
            RecordingDb::$answer = static fn(string $sql): array => str_contains($sql, "objectid = '")
                ? [['userid' => '34', 'perm' => 'Q'], ['userid' => '35', 'perm' => 'U']] : [];

            foreach (['34' => 'Q', '35' => 'U'] as $uid => $letter) {
                self::assertSame($letter, AA::$perm->aaRightsOf((string) $uid));
                self::assertNotContains($letter, [AA_Perm::aaRights(false, true), AA_Perm::aaRights(false, false)]);
            }
        }

        // ------------------------------------------------------------- what may be copied

        public function test_mayCopyFrom_aModuleTheUserAdministers(): void
        {
            new FakeSlice(self::SLICE);
            self::site(self::SITE);
            self::loggedIn(PS_ADD, [self::SLICE => 'ADMINISTRATOR', self::SITE => 'ADMINISTRATOR']);

            self::assertTrue(AA_Slice::mayCopyFrom(self::SLICE));
            self::assertTrue(AA_Module_Site::mayCopyFrom(self::SITE));
        }

        public function test_mayCopyFrom_aModuleWithALowerRoleOrNone_isRefused(): void
        {
            new FakeSlice(self::SLICE);
            new FakeSlice(self::OTHER);
            self::site(self::SITE);
            self::loggedIn(PS_ADD, [self::SLICE => 'EDITOR']);

            self::assertFalse(AA_Slice::mayCopyFrom(self::SLICE), 'an editor does not see the fields');
            self::assertFalse(AA_Slice::mayCopyFrom(self::OTHER));
            self::assertFalse(AA_Module_Site::mayCopyFrom(self::SITE));
        }

        public function test_mayCopyFrom_aModuleOfAnotherType_isRefused(): void
        {
            new FakeSlice(self::SLICE);
            self::site(self::SITE);
            self::loggedIn(PS_ADD, [self::SLICE => 'ADMINISTRATOR', self::SITE => 'ADMINISTRATOR']);

            self::assertFalse(AA_Module_Site::mayCopyFrom(self::SLICE));
            self::assertFalse(AA_Slice::mayCopyFrom(self::SITE));
        }

        public function test_mayCopyFrom_aSuperadmin_copiesAnyModule(): void
        {
            new FakeSlice(self::OTHER);
            self::loggedIn(AA_Perm::ROLES['SUPER']['id']);

            self::assertTrue(AA_Slice::mayCopyFrom(self::OTHER));
        }

        public function test_mayCopyFrom_theDefaultTemplateOfTheType_isForEverybody(): void
        {
            self::loggedIn(PS_ADD);

            self::assertTrue(AA_Module_Site::mayCopyFrom(unpack_id(AA_Module_Site::TEMPLATE_ID)));
            self::assertTrue(AA_Module_Polls::mayCopyFrom(unpack_id(AA_Module_Polls::TEMPLATE_ID)));
            self::assertFalse(AA_Module_Polls::mayCopyFrom(unpack_id(AA_Module_Site::TEMPLATE_ID)), 'of its own type only');
        }

        public function test_mayCopyFrom_aSliceMarkedAsATemplate_isForEverybody(): void
        {
            new FakeSlice(self::OTHER);
            self::loggedIn(PS_ADD);
            RecordingDb::$answer = static fn(string $sql): array => str_contains($sql, 'template') ? [['id' => 'x']] : [];

            self::assertTrue(AA_Slice::mayCopyFrom(self::OTHER));
            self::assertStringContainsString('template = 1', implode("\n", RecordingDb::$log));
            self::assertStringContainsString('deleted', implode("\n", RecordingDb::$log));
        }

        /** the editors of a slice edit the items its gallery field edits (IsItemEditable()) - a copy of
         *  the template would give them to somebody with no right in the gallery slice */
        public function test_mayCopyFrom_aTemplateEditingItemsOfASliceTheUserMayNotEdit_isRefused(): void
        {
            $template = new FakeSlice(self::OTHER);
            $template->setFields(new FakeFields(self::OTHER, [new \AA_Field(['id' => 'relation........', 'slice_id' => pack_id(self::OTHER), 'name' => 'Gallery', 'input_show_func' => 'mng:#sLiCe-' . self::SLICE])]));
            RecordingDb::$answer = static fn(string $sql): array => str_contains($sql, 'FROM `field`') ? [['id' => 'relation........']] : [['id' => 'x']];

            self::loggedIn(PS_ADD);
            self::assertSame([self::SLICE], AA_Slice::relatedEditTargets(self::OTHER));
            self::assertFalse(AA_Slice::mayCopyFrom(self::OTHER));

            self::loggedIn(PS_ADD, [self::SLICE => 'EDITOR']);
            self::assertTrue(AA_Slice::mayCopyFrom(self::OTHER), 'an editor of the gallery slice edits all its items anyway');
        }

        #[DataProvider('noIds')]
        public function test_mayCopyFrom_whatIsNoModuleId_isRefused(string $id): void
        {
            self::loggedIn(AA_Perm::ROLES['SUPER']['id']);

            self::assertFalse(AA_Slice::mayCopyFrom($id));
            self::assertSame([], RecordingDb::$log);
        }

        /** @return array<string, array{string}> */
        public static function noIds(): array
        {
            return ['empty' => [''], 'short' => ['abc'], 'sql' => ["' OR 1=1 -- aaaaaaaaaaaaaaaaaaaaa"]];
        }

        // ------------------------------------------------------------- the menu of an account below superadmin

        public function test_getSubMenuRows_aHeaderWithNoItem_isLeftOut(): void
        {
            require_once AA_BASE_PATH . 'include/menu_util.php';
            $GLOBALS['slice_id'] = self::SLICE;
            $rows                = getSubMenuRows([
                'header0'  => 'Modules',
                'sliceadd' => ['label' => 'Create new', 'exact_href' => 'sliceadd.php', 'cond' => true],
                'slicedel' => ['label' => 'Delete', 'exact_href' => 'slicedel.php', 'cond' => false],
                'header1'  => ['label' => 'Permissions'],
                'users'    => ['label' => 'Users', 'exact_href' => 'um_uedit.php', 'cond' => false],
                'header9'  => 'Misc',
            ], '');
            unset($GLOBALS['slice_id']);

            self::assertSame(1, substr_count($rows, 'aa-leftmenu-header'), $rows);
            self::assertMatchesRegularExpression('~Modules</li>\s*<li[^>]*><a[^>]*>Create new~', $rows);
            self::assertStringNotContainsString('Permissions', $rows);
            self::assertStringNotContainsString('Misc', $rows);
        }

        // ------------------------------------------------------------- the first module of a type

        /** @return array<string, array{class-string<AA_Module>, string, bool, string}> */
        public static function templateParams(): array
        {
            return [
                'a new site without a template'  => [AA_Module_Site::class, '', true, 'x' . unpack_id(AA_Module_Site::TEMPLATE_ID)],
                'a new Links without a template' => [AA_Module_Links::class, '', true, 'x' . unpack_id(AA_Module_Links::TEMPLATE_ID)],
                'a chosen template stays'        => [AA_Module_Site::class, 'x' . self::SITE, true, 'x' . self::SITE],
                'editing a module - no template' => [AA_Module_Site::class, '', false, ''],
                'a slice has no default'         => [AA_Slice::class, '', true, ''],
            ];
        }

        /** @param class-string<AA_Module> $class */
        #[DataProvider('templateParams')]
        public function test_templateParam(string $class, string $param, bool $adding, string $expected): void
        {
            self::assertSame($expected, $class::templateParam($param, $adding));
        }
    }
}
