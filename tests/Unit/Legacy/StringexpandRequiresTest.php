<?php

declare(strict_types=1);

/**
 * AA_Requires::computeRequires() walks the definitions once, top to bottom, and marks the
 * dependencies of a used library only for the entries below it - a dependency defined above
 * its user is silently left out of the page.
 */

namespace Tests\Unit\Legacy;

use AA_Requires;
use PHPUnit\Framework\TestCase;

final class StringexpandRequiresTest extends TestCase
{
    /**
     * Definitions whose dependency sits above them. Each is pulled in anyway another way,
     * so the order does no harm today; a new entry belongs here only with such a reason.
     */
    private const KNOWN_EXCEPTIONS = [
        // an internal entry: only codemirror@5 above pulls it in, and that lists the same files itself
        '_codemirror_core@5' => ['_codemirror_htmlmixed@5', '_codemirror_xml@5', '_codemirror_css@5', '_codemirror_javascript@5', '_codemirror_matchbrackets@5', '_codemirror_matchtags@5', '_codemirror_xml-fold@5', '_codemirror_search@5', '_codemirror_searchcursor@5'],
    ];

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../fixtures/util_shims.php';
    }

    public function test_systemDefinitions_dependenciesDefinedBelow(): void
    {
        $position = array_flip(array_keys(AA_Requires::systemDefinitions()));
        $misplaced = [];
        foreach (AA_Requires::systemDefinitions() as $code_id => $req) {
            foreach ($req->getDependencies() as $dependency) {
                foreach (explode('|', $dependency) as $alternative) {
                    self::assertArrayHasKey($alternative, $position, "$code_id needs an undefined $alternative");
                    if ($position[$alternative] < $position[$code_id]) {
                        $misplaced[$code_id][] = $alternative;
                    }
                }
            }
        }
        self::assertSame(self::KNOWN_EXCEPTIONS, $misplaced);
    }

    public function test_getHead_isdsBringsRichtext(): void
    {
        $requires = new AA_Requires();
        $requires->addRequire('aa-isds@1');
        $head = @$requires->getHead();   // computeRequires() reads unset keys of its own arrays - a warning per definition
        self::assertStringContainsString('javascript/aa-isds.js', $head);
        self::assertStringContainsString('css/aa-isds.css', $head);
        self::assertStringContainsString('javascript/widgets/aa-richtext.js', $head);
        self::assertStringContainsString('css/aa-system.css', $head);
    }

    /** @return string head of a page asking for the given libraries */
    private static function headOf(string ...$requires): string
    {
        $page = new AA_Requires();
        foreach ($requires as $require) {
            $page->addRequire($require);
        }
        return @$page->getHead() . @$page->getFoot();   // see the @ above
    }

    public function test_getHead_jqueryIs3UnlessThePageAsksFor4(): void
    {
        $head = self::headOf('aa-jslib@3', 'select2@4');
        self::assertStringContainsString('javascript/jquery.min.js', $head);
        self::assertStringNotContainsString('cdn/npm/jquery@4', $head);
        self::assertStringContainsString('cdn/npm/select2@4.2.0/dist/js/select2.full.min.js', $head);
        self::assertStringContainsString('cdn/npm/select2@4.2.0/dist/css/select2.min.css', $head);
    }

    public function test_getHead_jquery4ReplacesJquery3(): void
    {
        $head = self::headOf('jquery@4', 'aa-jslib@3', 'select2@4', 'datatable@1');
        self::assertStringContainsString('cdn/npm/jquery@4', $head);
        self::assertStringNotContainsString('javascript/jquery.min.js', $head);
        self::assertStringContainsString('javascript/aajslib-jquery.min.js', $head);
    }

    /** The response of an AJAX widget is computed apart from the page and asks for jQuery 3. */
    public function test_getAsScript_doesNotLoadJqueryOverTheOneOfThePage(): void
    {
        $response = new AA_Requires();
        $response->addRequire('aa-jslib@3');
        $script = @$response->getAsScript();   // see the @ above
        self::assertStringContainsString("AA_LoadJs((window.jQuery&&parseInt(jQuery.fn.jquery)>=3)||'load_once',AA_IsLoaded,'/aa/javascript/jquery.min.js", $script);
        self::assertStringContainsString("AA_LoadJs('load_once',AA_IsLoaded,'/aa/javascript/aajslib-jquery.min.js", $script);
    }

    /** jQuery UI 1.14 runs on both: 3 by default, 4 where the page asks for it. */
    public function test_getHead_jqueryUiTakesTheJqueryOfThePage(): void
    {
        $head = self::headOf('aa-jslib@3', 'jquery-ui@1');
        self::assertStringContainsString('javascript/jquery.min.js', $head);
        self::assertStringContainsString('cdn/npm/jquery-ui@1.14.2/dist/jquery-ui.min.js', $head);
        self::assertStringContainsString('cdn/npm/jquery-ui@1.14.2/dist/themes/base/jquery-ui.min.css', $head);

        $head = self::headOf('jquery@4', 'aa-jslib@3', 'jquery-ui@1');
        self::assertStringContainsString('cdn/npm/jquery@4', $head);
        self::assertStringNotContainsString('javascript/jquery.min.js', $head);
        self::assertStringContainsString('cdn/npm/jquery-ui@1.14.2/dist/jquery-ui.min.js', $head);
    }

    /** select2@3 and the jquery-deserialize plugin call functions jQuery 4 removed. */
    public function test_getHead_libraryNeedingJquery3KeepsIt(): void
    {
        foreach (['select2@3', 'deserialize@2'] as $needs_jquery3) {
            $head = self::headOf('jquery@4', 'aa-jslib@3', $needs_jquery3);
            self::assertStringContainsString('javascript/jquery.min.js', $head, $needs_jquery3);
            self::assertStringNotContainsString('cdn/npm/jquery@4', $head, $needs_jquery3);
        }
    }

    /** form-saver fills the form itself: no plugin, and the jQuery the page has. */
    public function test_formSaver_needsNoPluginAndTakesTheJqueryOfThePage(): void
    {
        $page = new AA_Requires();
        $page->addRequire('form-saver@1');
        self::assertStringContainsString('javascript/jquery.min.js', @$page->getHead());   // see the @ above
        $foot = @$page->getFoot();
        self::assertStringContainsString('javascript/form-saver/form-saver.min.js', $foot);
        self::assertStringNotContainsString('deserialize', $foot);

        $head = self::headOf('jquery@4', 'form-saver@1');
        self::assertStringContainsString('cdn/npm/jquery@4', $head);
        self::assertStringNotContainsString('javascript/jquery.min.js', $head);
    }
}
