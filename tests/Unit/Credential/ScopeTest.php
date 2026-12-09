<?php

declare(strict_types=1);

namespace Tests\Unit\Credential;

use AA\Credential\Level;
use AA\Credential\Scope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Central\Package\Fixtures\TableDb;

final class ScopeTest extends TestCase
{
    private const MODULE     = '1234567890abcdef1234567890abcdef';
    private const SITE       = 'abcdef0123456789abcdef0123456789';
    private const OTHER_SITE = 'fedcba9876543210fedcba9876543210';
    private const THIRD_SITE = '0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f';
    private const FIELD      = 'text...........1';

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../fixtures/util_shims.php';   // what include/field.class.php needs to load
    }

    /** @param list<string> $sites */
    private static function sitesOf(array $sites): \Closure
    {
        return static fn(string $module_id): array => $sites;
    }

    public function test_ofModule_oneSite_hasThreeLevelsWithField(): void
    {
        $scope = Scope::ofModule(self::MODULE, self::sitesOf([self::SITE]))->withField(self::FIELD);
        $this->assertSame([
            [Level::Field, self::MODULE, self::FIELD],
            [Level::Module, self::MODULE, ''],
            [Level::Site, self::SITE, ''],
        ], $scope->levels());
    }

    /** no website is known to the task: every website of the module, as the lookup gives them - the oldest first */
    public function test_ofModule_twoSites_hasALevelOfEach(): void
    {
        $scope = Scope::ofModule(self::MODULE, self::sitesOf([self::SITE, strtoupper(self::OTHER_SITE), self::SITE]))->withField(self::FIELD);
        $this->assertSame([self::SITE, self::OTHER_SITE], $scope->site_ids, 'each once, ids in lower case');
        $this->assertSame([
            [Level::Field, self::MODULE, self::FIELD],
            [Level::Module, self::MODULE, ''],
            [Level::Site, self::SITE, ''],
            [Level::Site, self::OTHER_SITE, ''],
        ], $scope->levels());
    }

    public function test_ofModule_noSite_hasNoSiteLevel(): void
    {
        $scope = Scope::ofModule(self::MODULE, self::sitesOf([]));
        $this->assertSame([], $scope->site_ids);
        $this->assertSame([[Level::Module, self::MODULE, '']], $scope->levels());
    }

    /** the page of a website: its key first, then of the module's other websites the website names */
    public function test_ofModuleInSite_addsOnlyTheNamedWebsitesOfTheModule(): void
    {
        $sites  = self::sitesOf([self::THIRD_SITE, self::OTHER_SITE, self::SITE]);
        $named  = static fn(array $ids): \Closure => static fn(string $site_id): array => ($site_id === self::SITE) ? $ids : [];

        $this->assertSame([self::SITE], Scope::ofModuleInSite(self::MODULE, self::SITE, $sites, $named([]))->site_ids, 'the website names none');
        $this->assertSame([self::SITE, self::OTHER_SITE], Scope::ofModuleInSite(self::MODULE, self::SITE, $sites, $named([strtoupper(self::OTHER_SITE), '', 'no id']))->site_ids);
        $this->assertSame([self::SITE, self::THIRD_SITE, self::OTHER_SITE], Scope::ofModuleInSite(self::MODULE, self::SITE, $sites, $named([self::OTHER_SITE, self::THIRD_SITE]))->site_ids, 'in the order of the module\'s websites');
        $this->assertSame([self::SITE], Scope::ofModuleInSite(self::MODULE, self::SITE, self::sitesOf([self::SITE]), $named([self::OTHER_SITE]))->site_ids, 'a named website the module does not belong to');
        $this->assertSame([self::OTHER_SITE], Scope::ofModuleInSite(self::MODULE, self::OTHER_SITE, $sites, $named([self::THIRD_SITE]))->site_ids, 'what another website names does not count');
    }

    /** the keys of a Site module are its module level - the same record, not a second level */
    /** A Site module is a website of its own, also when another site uses it - its keys are its module
     *  level, so the lookup of its websites is not asked. The module types are read once per process. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_ofModule_siteModule_hasNoSiteLevel(): void
    {
        foreach (['DB_HOST' => 'localhost', 'DB_NAME' => 'aa_test', 'DB_USER' => 'aa', 'DB_PASSWORD' => '', 'AA_ID' => '0123456789abcdef0123456789abcdef', 'DB_TYPE' => 'db_pdo:mysql'] as $k => $v) {
            if (!defined($k)) {
                define($k, $v);
            }
        }
        require_once __DIR__ . '/../Legacy/fixtures/store_fixtures.php';
        require_once __DIR__ . '/../Central/Package/fixtures/TableDb.php';
        TableDb::reset();
        TableDb::$answer     = static fn(string $sql): ?array => str_contains($sql, 'AS unpackid') ? [['unpackid' => self::SITE, 'type' => 'W']] : null;
        $GLOBALS['spareDBs'] = [new TableDb()];

        $scope = Scope::ofModule(self::SITE);

        $this->assertSame([[Level::Module, self::SITE, '']], $scope->levels());
        $this->assertCount(1, TableDb::$log, 'the module types, not the sites the module belongs to');
    }

    public function test_ofModuleInSite_sameIds_hasNoSiteLevel(): void
    {
        $scope = Scope::ofModuleInSite(strtoupper(self::SITE), self::SITE, self::sitesOf([]), self::sitesOf([]));
        $this->assertSame([[Level::Module, self::SITE, '']], $scope->levels());
    }

    public function test_levels_order(): void
    {
        $scope = Scope::ofModuleInSite(strtoupper(self::MODULE), strtoupper(self::SITE), self::sitesOf([]), self::sitesOf([]))->withField(self::FIELD);
        $this->assertSame([Level::Field, Level::Module, Level::Site], array_column($scope->levels(), 0));
        $this->assertSame([self::MODULE, self::MODULE, self::SITE], array_column($scope->levels(), 1), 'ids in lower case');
        $this->assertSame(self::MODULE, $scope->owner(Level::Field));
        $this->assertSame(self::MODULE, $scope->owner(Level::Module));
        $this->assertSame(self::SITE, $scope->owner(Level::Site));
    }

    public function test_owner_ofALevelTheScopeLacks_isNull(): void
    {
        $scope = Scope::ofModule(self::MODULE, self::sitesOf([]));
        $this->assertNull($scope->owner(Level::Field));
        $this->assertNull($scope->owner(Level::Site));
        $this->assertNull($scope->owner(Level::Install), 'its keys are in config.php, no module holds them');
        $this->assertSame(self::MODULE, $scope->owner(Level::Module));
    }

    /** more websites: any of them may answer, but which one a key would be stored for is not said */
    public function test_owner_ofTheSiteLevel_withMoreWebsites_isNull(): void
    {
        $scope = Scope::ofModule(self::MODULE, self::sitesOf([self::SITE, self::OTHER_SITE]));
        $this->assertNull($scope->owner(Level::Site));
        $this->assertSame(self::MODULE, $scope->owner(Level::Module));
    }

    /** @return array<string, array{0: \Closure(): Scope}> */
    public static function badIds(): array
    {
        return [
            'short module id'         => [static fn(): Scope => Scope::ofModuleInSite('1234567890abcdef', self::SITE, self::sitesOf([]), self::sitesOf([]))],
            'module id not hex'       => [static fn(): Scope => Scope::ofModuleInSite('1234567890abcdef1234567890abcdeg', self::SITE, self::sitesOf([]), self::sitesOf([]))],
            'empty module id'         => [static fn(): Scope => Scope::ofModule('', self::sitesOf([]))],
            'site id not an id'       => [static fn(): Scope => Scope::ofModuleInSite(self::MODULE, 'site', self::sitesOf([]), self::sitesOf([]))],
            'no site id'              => [static fn(): Scope => Scope::ofModuleInSite(self::MODULE, '', self::sitesOf([]), self::sitesOf([]))],
            'site id from the lookup' => [static fn(): Scope => Scope::ofModule(self::MODULE, self::sitesOf(['site']))],
            'field id of a bad shape' => [static fn(): Scope => Scope::ofModule(self::MODULE, self::sitesOf([]))->withField('text.1')],
            'empty field id'          => [static fn(): Scope => Scope::ofModule(self::MODULE, self::sitesOf([]))->withField('')],
        ];
    }

    /** @param \Closure(): Scope $build */
    #[DataProvider('badIds')]
    public function test_badId_isRefused(\Closure $build): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $build();
    }
}
