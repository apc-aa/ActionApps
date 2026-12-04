<?php

declare(strict_types=1);

namespace Tests\Unit\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The settings pages of a slice and of a site store the settings object before the other fields are
 *  validated, and a break inside the save loop keeps what was written before it. The cached pages are
 *  therefore dropped after the loop, whatever its outcome. The pages need a session, so the tests read
 *  their source. */
final class SettingsSaveInvalidationTest extends TestCase
{
    /** @return array<string, array{string, string, string, string}>  file, end of the loop, the invalidation, the redirect after a save */
    public static function pages(): array
    {
        return [
            'site'  => ['modules/site/modedit.php', '} while(false);', 'AA::Pagecache()->invalidateFor($saved_id);', 'go_return_or_url(self_base() . "modedit.php"'],
            'slice' => ['include/slicedit.php', '} while (false);', 'AA::Pagecache()->invalidateFor($slice_id);', 'go_return_or_url(StateUrl(self_base() . "slicedit.php")'],
        ];
    }

    #[DataProvider('pages')]
    public function test_cache_is_invalidated_after_the_loop_and_before_the_redirect(string $file, string $loop_end, string $invalidation, string $redirect): void
    {
        $src = self::source($file);
        $this->assertSame(1, substr_count($src, $loop_end), "$file: one save loop");
        $this->assertSame(1, substr_count($src, 'invalidateFor('), "$file: one invalidation");

        $end = strpos($src, $loop_end);
        $inv = strpos($src, $invalidation);
        $go  = strpos($src, $redirect);
        $this->assertNotFalse($inv, "$file: $invalidation");
        $this->assertNotFalse($go, "$file: $redirect");
        $this->assertGreaterThan($end, $inv, "$file: a break would skip the invalidation");
        $this->assertGreaterThan($inv, $go, "$file: the redirect ends the request");
    }

    /** The posted list of modules may be refused or not saved - the cached view.php outputs are those of
     *  the modules the site has stored. A site that was not written (a refused new one) has nothing cached. */
    public function test_site_drops_the_view_outputs_of_its_stored_modules(): void
    {
        $src = self::source('modules/site/modedit.php');
        $this->assertStringContainsString('ViewDirect::siteSaved($saved_id, AA_Module_Site::getRelatedModules([$saved_id], false, true));', $src);
        $this->assertDoesNotMatchRegularExpression('~siteSaved\([^;]*\$uses_modules~', $src);
        $this->assertStringContainsString("\$saved_id = \$is_add ? '' : (string) \$module_id;", $src);
        $this->assertMatchesRegularExpression('~if \(\$saved_id !== \'\'\) \{\s+AA::Pagecache\(\)->invalidateFor\(\$saved_id\);~', $src);
    }

    /** the settings object of a slice is saved also by a form sent without add/update */
    public function test_slice_invalidates_after_settings_saved_without_update(): void
    {
        $src = self::source('include/slicedit.php');
        // four spaces: the level of the function body, outside the add/update block
        $this->assertMatchesRegularExpression('~\n    if \(\$slice_id && \(\$add \|\| \$update \|\| !empty\(\$_POST\[\'aa\'\]\)\)\) \{[^\n]*\n        AA::Pagecache\(\)->invalidateFor\(\$slice_id\);~', $src);
    }

    private static function source(string $file): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/' . $file);
    }
}
