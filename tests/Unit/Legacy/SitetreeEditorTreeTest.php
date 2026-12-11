<?php

declare(strict_types=1);

/**
 * The two switches of a spot - hidden with everything under it (the eye), its own code not printed (the
 * check box) - on the site (walkTree() 'cond') and in the spot tree of the site editor
 * (modules/site/index.php: walkTree() 'collapsed' with the print callbacks of sitetree).
 */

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
    use AA_Module_Site;
    use PHPUnit\Framework\TestCase;
    use sitetree;

    final class SitetreeEditorTreeTest extends TestCase
    {
        private const TEMPLATE = 'O:8:"sitetree":2:{s:4:"tree";a:1:{i:1;O:4:"spot":8:{s:2:"id";s:1:"1";s:1:"n";s:5:"start";s:1:"c";N;s:1:"v";N;s:1:"p";s:1:"1";s:2:"po";a:1:{i:0;s:1:"1";}s:2:"ch";N;s:1:"f";i:0;}}s:8:"start_id";s:1:"1";}';

        private mixed $php_self = null;
        private mixed $module_id = null;

        public static function setUpBeforeClass(): void
        {
            require_once __DIR__ . '/fixtures/store_fixtures.php';
            require_once __DIR__ . '/../../../include/util.php';
            require_once __DIR__ . '/../../../modules/site/sitetree.php';
        }

        protected function setUp(): void
        {
            $this->php_self  = $_SERVER['PHP_SELF'] ?? null;
            $this->module_id = AA::$module_id;
            $_SERVER['PHP_SELF'] = '/aa/modules/site/index.php';
            AA::$module_id = '';
        }

        protected function tearDown(): void
        {
            $_SERVER['PHP_SELF'] = $this->php_self;
            AA::$module_id = $this->module_id;
        }

        /** start, a header, a content spot branching on {x} into the options article (with a detail
         *  spot in its sequence) and category, a footer.
         *  Spot ids: 1 start, 2 header, 3 content, 4 footer, 5 article, 6 category, 7 article detail. */
        private static function site(): sitetree
        {
            $tree = unserialize(self::TEMPLATE, ['allowed_classes' => ['sitetree', 'spot']]);
            self::assertInstanceOf(sitetree::class, $tree);
            $tree->addInSequence(1, 'header');
            $tree->addInSequence(1, 'content');
            $tree->addInSequence(1, 'footer');
            $tree->set('variables', 3, null);
            $tree->set('choices', 3, null);
            $tree->addVariable(3, 'x');
            $tree->addChoice(3, 'article');
            $tree->addChoice(3, 'category');
            $tree->set('conditions', 5, null);
            $tree->set('conditions', 6, null);
            $tree->addCondition(5, 'x', 'clanek', '=');
            $tree->addCondition(6, 'x', 'rubrika', '=');
            $tree->addInSequence(5, 'article detail');
            return $tree;
        }

        /** the tree as modules/site/index.php prints it; $no_code = the spots without any code */
        private static function render(sitetree $tree, array $no_code = []): string
        {
            $state = [];
            ob_start();
            $tree->walkTree($state, 1, [
                'spot'          => function ($spot_id, $depth, $option) use ($tree, $no_code): void {
                    $tree->printSpotName_Start($spot_id, $depth, $option, in_array((int) $spot_id, $no_code, true));
                },
                'before_choice' => [$tree, 'printChoice_Start'],
                'after_choice'  => [$tree, 'printChoice_End'],
            ], 'collapsed');
            return (string) ob_get_clean();
        }

        /** the opening tag of the spot <div> */
        private static function spotDiv(string $html, int $spot_id): string
        {
            self::assertSame(1, preg_match('~<div[^>]*title="spot ID: ' . $spot_id . '">~', $html, $m), "spot $spot_id");
            return $m[0];
        }

        /** the <div> of an option with everything the tree prints inside it */
        private static function optionBlock(string $html, int $spot_id): string
        {
            $start = strrpos(substr($html, 0, strpos($html, 'title="spot ID: ' . $spot_id . '"')), "\n<div class=");
            self::assertNotFalse($start, "option $spot_id");
            $depth = 0;
            preg_match_all('~<div\b|</div>~', $html, $tags, PREG_OFFSET_CAPTURE, $start);
            foreach ($tags[0] as [$tag, $offset]) {
                $depth += ($tag === '</div>') ? -1 : 1;
                if ($depth === 0) {
                    return substr($html, $start, $offset + 6 - $start);
                }
            }
            self::fail("option $spot_id not closed");
        }

        public function test_an_enabled_tree_prints_no_greyed_spot(): void
        {
            $tree = self::site();
            $tree->setCurrentId(3);

            $html = self::render($tree);

            $this->assertStringNotContainsString('aa-spot-off', $html);
            $this->assertSame('<div class="selected" title="spot ID: 3">', self::spotDiv($html, 3));
            $this->assertSame('<div title="spot ID: 2">', self::spotDiv($html, 2));
            $this->assertStringStartsWith("\n<div class=\"choice\">", self::optionBlock($html, 5));
            $this->assertStringStartsWith("\n<div class=\"lastchoice\">", self::optionBlock($html, 6));
            $this->assertStringContainsString('title="spot ID: 7"', self::optionBlock($html, 5));
        }

        /** the spots the site prints (walkTree() 'cond'), for $state */
        private static function shown(sitetree $tree, array $state): array
        {
            $ids = [];
            $tree->walkTree($state, 1, ['spot' => function ($id) use (&$ids): void {
                $ids[] = (int) $id;
            }, 'before_choice' => null, 'after_choice' => null]);
            return $ids;
        }

        public function test_the_site_skips_a_disabled_option_with_its_branch(): void
        {
            $tree = self::site();
            $tree->setFlag(5, AA_Module_Site::FLAG_DISABLE);

            $this->assertSame([1, 2, 3, 4], self::shown($tree, ['x' => 'clanek']));
            $this->assertSame([1, 2, 3, 6, 4], self::shown($tree, ['x' => 'rubrika']));
        }

        public function test_a_disabled_option_greys_its_whole_branch(): void
        {
            $tree = self::site();
            $tree->setFlag(5, AA_Module_Site::FLAG_DISABLE);

            $html = self::render($tree);

            $this->assertStringStartsWith("\n<div class=\"choice aa-spot-off\">", self::optionBlock($html, 5));
            $this->assertStringContainsString('title="spot ID: 7"', self::optionBlock($html, 5));   // greyed with it
            $this->assertSame('<div title="spot ID: 7">', self::spotDiv($html, 7));                     // not twice
            $this->assertStringStartsWith("\n<div class=\"lastchoice\">", self::optionBlock($html, 6));
            $this->assertSame('<div title="spot ID: 3">', self::spotDiv($html, 3));
        }

        /** a disabled spot hides only its own code - the options under it still show */
        public function test_the_site_shows_the_options_of_a_disabled_spot(): void
        {
            $tree = self::site();
            $tree->setFlag(3, AA_Module_Site::FLAG_DISABLE);

            $this->assertSame([1, 2, 5, 7, 4], self::shown($tree, ['x' => 'clanek']));
        }

        /** folding a branch is a view of the editor - the site prints the same spots */
        public function test_the_site_ignores_collapsed_branches(): void
        {
            $off = AA_Module_Site::FLAG_DISABLE;
            foreach ([[], [5 => $off], [3 => $off], [3 => $off, 5 => $off], [3 => AA_Module_Site::FLAG_HIDE], [5 => AA_Module_Site::FLAG_NO_TEXT]] as $flags) {
                $open   = self::site();
                $folded = self::site();
                foreach ($flags as $id => $flag) {
                    $open->setFlag($id, $flag);
                    $folded->setFlag($id, $flag);
                }
                foreach ([1, 3, 5, 6] as $id) {
                    $folded->setFlag($id, AA_Module_Site::FLAG_COLLAPSE);
                }

                foreach (['clanek', 'rubrika', 'jine'] as $x) {
                    $this->assertSame(self::shown($open, ['x' => $x]), self::shown($folded, ['x' => $x]), json_encode($flags) . ", x=$x");
                }
            }
        }

        /** a spot which only does not print its code is not greyed - the site shows what is under it */
        public function test_a_spot_with_its_code_off_gets_a_dashed_frame_and_no_grey(): void
        {
            $tree = self::site();
            $tree->setFlag(3, AA_Module_Site::FLAG_DISABLE);

            $html = self::render($tree);

            $this->assertStringNotContainsString('aa-spot-off', $html);
            $this->assertSame(1, substr_count($html, 'aa-spot-silent'));
            $this->assertMatchesRegularExpression('~title="spot ID: 3">.*?<a [^>]*class="spot aa-spot-silent">content</a>~', $html);
        }

        public function test_a_spot_without_code_gets_the_dashed_frame_too(): void
        {
            $html = self::render(self::site(), [1, 5]);

            $this->assertSame(2, substr_count($html, 'aa-spot-silent'));
            $this->assertMatchesRegularExpression('~<a [^>]*class="spot aa-spot-silent">start</a>~', $html);
            $this->assertMatchesRegularExpression('~<a [^>]*class="spot aa-spot-silent">article</a>~', $html);
        }

        public function test_the_site_skips_a_hidden_spot_with_its_options(): void
        {
            $tree = self::site();
            $tree->setHidden(3, true);

            $this->assertSame([1, 2, 4], self::shown($tree, ['x' => 'clanek']));
            $this->assertSame([1, 2, 4], self::shown($tree, ['x' => 'rubrika']));

            $tree->setHidden(3, false);
            $this->assertSame([1, 2, 3, 5, 7, 4], self::shown($tree, ['x' => 'clanek']));
        }

        /** the start is a spot as any other: the next spots of its sequence stay */
        public function test_a_hidden_start_takes_its_options_not_the_spots_next_to_it(): void
        {
            $tree = self::site();
            $tree->setHidden(1, true);
            $this->assertSame([2, 3, 5, 7, 4], self::shown($tree, ['x' => 'clanek']));

            // a site of the start and its options only prints nothing
            $pages = unserialize(self::TEMPLATE, ['allowed_classes' => ['sitetree', 'spot']]);
            $pages->addVariable(1, 'x');
            $pages->addChoice(1, 'page');
            $pages->set('conditions', 2, null);
            $pages->addInSequence(2, 'page footer');
            $this->assertSame([1, 2, 3], self::shown($pages, ['x' => 'a']));
            $pages->setHidden(1, true);
            $this->assertSame([], self::shown($pages, ['x' => 'a']));
        }

        /** the code of the option itself is off, the rest of its sequence prints */
        public function test_the_site_skips_only_the_code_of_an_option_with_its_code_off(): void
        {
            $tree = self::site();
            $tree->setTextOff(5, true);

            $this->assertSame([1, 2, 3, 7, 4], self::shown($tree, ['x' => 'clanek']));
            $this->assertSame([1, 2, 3, 6, 4], self::shown($tree, ['x' => 'rubrika']));
        }

        /** stored trees are read as before: the one old flag hides an option and switches the code of
         *  any other spot off; the other state of each has a flag of its own */
        public function test_each_switch_uses_the_flag_of_the_kind_of_spot(): void
        {
            $tree = self::site();
            $tree->setFlag(5, AA_Module_Site::FLAG_DISABLE);
            $tree->setFlag(4, AA_Module_Site::FLAG_DISABLE);
            $this->assertSame([true, false], [$tree->isHidden(5), $tree->isTextOff(5)]);
            $this->assertSame([false, true], [$tree->isHidden(4), $tree->isTextOff(4)]);

            $tree = self::site();
            $tree->setHidden(5, true);
            $tree->setTextOff(4, true);
            $tree->setHidden(3, true);
            $tree->setTextOff(6, true);
            $this->assertSame(AA_Module_Site::FLAG_DISABLE, $tree->get('flag', 5));
            $this->assertSame(AA_Module_Site::FLAG_DISABLE, $tree->get('flag', 4));
            $this->assertSame(AA_Module_Site::FLAG_HIDE, $tree->get('flag', 3));
            $this->assertSame(AA_Module_Site::FLAG_NO_TEXT, $tree->get('flag', 6));

            $tree->setTextOff(3, true);                     // both switches of one spot
            $this->assertSame([true, true], [$tree->isHidden(3), $tree->isTextOff(3)]);
            $tree->setHidden(3, false);
            $this->assertSame([false, true], [$tree->isHidden(3), $tree->isTextOff(3)]);
        }

        public function test_a_flag_of_the_other_kind_of_spot_does_nothing(): void
        {
            $tree = self::site();
            $tree->setFlag(3, AA_Module_Site::FLAG_NO_TEXT);
            $tree->setFlag(5, AA_Module_Site::FLAG_HIDE);

            $this->assertSame([1, 2, 3, 5, 7, 4], self::shown($tree, ['x' => 'clanek']));
            $this->assertSame([false, false, false, false], [$tree->isHidden(3), $tree->isTextOff(3), $tree->isHidden(5), $tree->isTextOff(5)]);
            $this->assertStringNotContainsString('aa-spot-', self::render($tree));
        }

        /** the lists of choices say what is an option - the site walks by them; the stored parent may be stale */
        public function test_an_option_is_known_by_the_choices_not_by_its_parent(): void
        {
            $tree = self::site();
            $tree->set('parent', 5, 1);
            $tree->setFlag(5, AA_Module_Site::FLAG_DISABLE);

            $this->assertTrue($tree->inChoices(5));
            $this->assertFalse($tree->inChoices(7));
            $this->assertFalse($tree->inChoices(1));
            $this->assertTrue($tree->isHidden(5));
            $this->assertFalse($tree->isTextOff(5));
            $this->assertSame([1, 2, 3, 4], self::shown($tree, ['x' => 'clanek']));
        }

        public function test_a_hidden_spot_greys_itself_and_its_options(): void
        {
            $tree = self::site();
            $tree->setHidden(3, true);
            $tree->setCurrentId(3);

            $html = self::render($tree);

            $this->assertSame('<div class="selected aa-spot-off" title="spot ID: 3">', self::spotDiv($html, 3));
            $this->assertStringStartsWith("\n<div class=\"choice aa-spot-off\">", self::optionBlock($html, 5));
            $this->assertStringStartsWith("\n<div class=\"lastchoice aa-spot-off\">", self::optionBlock($html, 6));
            $this->assertSame('<div title="spot ID: 2">', self::spotDiv($html, 2));
            $this->assertSame('<div title="spot ID: 4">', self::spotDiv($html, 4));
            $this->assertStringNotContainsString('aa-spot-silent', $html);
        }

        /** the row of an option is the option itself - one eye, on its bar of conditions, for the whole of it */
        public function test_the_eye_of_an_option_is_on_its_conditions_every_other_spot_has_it_in_its_row(): void
        {
            $tree = self::site();
            $tree->setHidden(6, true);

            $html = self::render($tree);

            foreach ([1, 2, 3, 4, 7] as $id) {
                $this->assertMatchesRegularExpression('~title="spot ID: ' . $id . '"><a [^>]*class="eye"~', $html, "spot $id");
            }
            foreach ([5, 6] as $id) {
                $this->assertMatchesRegularExpression('~title="spot ID: ' . $id . '"><a [^>]*class="spot"~', $html, "option $id");
                $this->assertMatchesRegularExpression('~^\n<div class="[^"]*">.*?\n  <div class="conditions"><a [^>]*class="eye"~s', self::optionBlock($html, $id), "option $id");
            }
            $this->assertSame(7, substr_count($html, 'class="eye"'));
            // the shown ones offer to hide, the hidden one to show
            $this->assertSame(6, substr_count($html, 'ico-oko.svg'));
            $this->assertSame(1, substr_count($html, 'ico-disabled.svg'));
            $this->assertMatchesRegularExpression('~<a href="[^"]*spot_id=6[^"]*akce=e[^"]*" [^>]*class="eye"><img [^>]*ico-disabled\.svg~', $html);
        }

        public function test_hiding_asks_first_when_other_spots_go_with_it(): void
        {
            $tree = self::site();

            $this->assertSame([0, 0, 3, 0, 1, 0, 0], array_map($tree->countUnder(...), [1, 2, 3, 4, 5, 6, 7]));
            $this->assertSame('Hide this spot on the site with everything under it (spots: 3)?', $tree->hideQuestion(3));
            $this->assertStringContainsString('(spots: 1)', $tree->hideQuestion(5));
            $this->assertNull($tree->hideQuestion(2));

            // an action that asks has no address to open: a new tab would skip the question, a
            // javascript: address would run what the browser decodes from it
            $html = self::render($tree);
            $this->assertStringNotContainsString('javascript:', $html);
            $this->assertMatchesRegularExpression('~title="spot ID: 3"><a href="#" [^>]*class="eye" [^>]*data-url="/[^"]*akce=h[^"]*" [^>]*onclick="if \(confirm\(&apos;Hide this spot[^"]*\)\) \{ location\.href = this\.dataset\.url; \} return false;"~', $html);
            $this->assertMatchesRegularExpression('~title="spot ID: 2"><a href="/[^"]*akce=h[^"]*" +class="eye">~', $html);
            $this->assertStringContainsString('href="#"', sitetree::siteActionLink(3, 'r', 'Delete', '', 'Sure?'));
            $this->assertStringNotContainsString('href="#"', sitetree::siteActionLink(3, 'u', 'Up', ''));
        }
    }
}
