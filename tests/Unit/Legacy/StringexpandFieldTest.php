<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use AA_Module;
use AA_Module_Site;
use AA_Stringexpand_Field;
use AA_Stringexpand_Fieldoptions;
use PHPUnit\Framework\TestCase;

/**
 * {field:<field>:<property>:<slice>} - the id of a module that is no slice (a site) has no fields; it gives
 * nothing instead of stopping the page. The site is registered in AA_Module's cache, so no database is asked.
 */
final class StringexpandFieldTest extends TestCase
{
    private const SITE = '5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e';

    public static function setUpBeforeClass(): void
    {
        // loading locsess.php warns about the missing web request
        set_error_handler(static fn(): bool => true);
        try {
            require_once __DIR__ . '/../fixtures/util_shims.php';
            require_once __DIR__ . '/fixtures/store_fixtures.php';
            require_once __DIR__ . '/../../../include/stringexpand.php';
        } finally {
            restore_error_handler();
        }
    }

    private AA_Module_Site $site;

    protected function setUp(): void
    {
        $this->site = new class (self::SITE) extends AA_Module_Site {
            public function __construct(string $id)
            {
                // no parent::__construct() - it would read the module from the database
                $this->module_id           = $id;
                AA_Module::$_modules[$id] = $this;    // what AA_Slice::getModule() returns
            }

            public function forget(): void
            {
                unset(AA_Module::$_modules[$this->module_id]);
            }
        };
    }

    protected function tearDown(): void
    {
        $this->site->forget();
    }

    public function test_expand_siteId_givesNothing(): void
    {
        self::assertSame('', (new AA_Stringexpand_Field(null))->expand('headline........', 'name', self::SITE));
    }

    public function test_fieldoptions_siteId_givesNothing(): void
    {
        self::assertSame('', (new AA_Stringexpand_Fieldoptions(null))->expand(self::SITE, 'category........'));
    }
}
