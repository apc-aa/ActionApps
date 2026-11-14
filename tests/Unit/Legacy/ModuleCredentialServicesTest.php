<?php

declare(strict_types=1);

/**
 * Which services a module type offers its own keys for - the page Keys of services lists them. A website
 * may pay for all its modules, so a Site module offers what every module type offers, each service once.
 *
 * No DB: the registry is built from the module classes.
 */

namespace {
    // slice.class.php pulls include/constants.php through the autoloader (see ModuleNameClassMismatchTest)
    foreach ([
        'AA_INSTAL_URL'   => 'http://localhost/aa/',
        'AA_INSTAL_PATH'  => '/aa/',
        'IMG_UPLOAD_PATH' => sys_get_temp_dir() . '/',
        'AA_BASE_PATH'    => dirname(__DIR__, 3) . '/',
    ] as $k => $v) {
        if (!defined($k)) {
            define($k, $v);
        }
    }
}

namespace Tests\Unit\Legacy {

    use AA\Credential\Service;
    use AA_Module_Polls;
    use AA_Module_Site;
    use AA_Slice;
    use PHPUnit\Framework\Attributes\PreserveGlobalState;
    use PHPUnit\Framework\Attributes\RunInSeparateProcess;
    use PHPUnit\Framework\TestCase;

    final class ModuleCredentialServicesTest extends TestCase
    {
        /** @param list<Service> $services @return list<string> */
        private static function vendors(array $services): array
        {
            return array_map(static fn(Service $s): string => $s->vendor, $services);
        }

        public function test_slice_offersOpenAi(): void
        {
            $services = AA_Slice::credentialServices();

            self::assertSame(['openai'], self::vendors($services));
            self::assertSame([''], array_keys($services[0]->keys), 'one key, no login');
        }

        public function test_site_offersWhatASliceOffers(): void
        {
            self::assertContains('openai', self::vendors(AA_Module_Site::credentialServices()));
        }

        /** another module type offering the same service - declared before the registry is built */
        #[RunInSeparateProcess]
        #[PreserveGlobalState(false)]
        public function test_site_listsEachVendorOnce(): void
        {
            require_once __DIR__ . '/fixtures/credential_twin_module.php';

            $vendors = self::vendors(AA_Module_Site::credentialServices());

            self::assertSame(array_unique($vendors), $vendors);
            self::assertContains('openai', $vendors);
            self::assertContains('twinonly', $vendors);
        }

        public function test_moduleWithoutServices_offersNone(): void
        {
            self::assertSame([], AA_Module_Polls::credentialServices());
        }
    }
}
