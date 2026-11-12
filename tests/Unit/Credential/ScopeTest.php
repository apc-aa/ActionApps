<?php

declare(strict_types=1);

namespace Tests\Unit\Credential;

use AA\Credential\Level;
use AA\Credential\Scope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ScopeTest extends TestCase
{
    private const MODULE     = '1234567890abcdef1234567890abcdef';
    private const SITE       = 'abcdef0123456789abcdef0123456789';
    private const OTHER_SITE = 'fedcba9876543210fedcba9876543210';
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

    /** which of the websites would pay is not known - the caller has to name it */
    public function test_ofModule_twoSites_hasNoSiteLevel(): void
    {
        $scope = Scope::ofModule(self::MODULE, self::sitesOf([self::SITE, self::OTHER_SITE]));
        $this->assertSame('', $scope->site_id);
        $this->assertSame([[Level::Module, self::MODULE, '']], $scope->levels());
    }

    public function test_ofModule_noSite_hasNoSiteLevel(): void
    {
        $scope = Scope::ofModule(self::MODULE, self::sitesOf([]));
        $this->assertSame('', $scope->site_id);
        $this->assertSame([[Level::Module, self::MODULE, '']], $scope->levels());
    }

    /** the keys of a Site module are its module level - the same record, not a second level */
    public function test_ofModuleInSite_sameIds_hasNoSiteLevel(): void
    {
        $scope = Scope::ofModuleInSite(strtoupper(self::SITE), self::SITE);
        $this->assertSame([[Level::Module, self::SITE, '']], $scope->levels());
    }

    public function test_levels_order(): void
    {
        $scope = Scope::ofModuleInSite(strtoupper(self::MODULE), strtoupper(self::SITE))->withField(self::FIELD);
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

    /** @return array<string, array{0: \Closure(): Scope}> */
    public static function badIds(): array
    {
        return [
            'short module id'         => [static fn(): Scope => Scope::ofModuleInSite('1234567890abcdef', self::SITE)],
            'module id not hex'       => [static fn(): Scope => Scope::ofModuleInSite('1234567890abcdef1234567890abcdeg', self::SITE)],
            'empty module id'         => [static fn(): Scope => Scope::ofModule('', self::sitesOf([]))],
            'site id not an id'       => [static fn(): Scope => Scope::ofModuleInSite(self::MODULE, 'site')],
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
