<?php

declare(strict_types=1);

/**
 * The spot tree of the site editor (modules/site/index.php): walkTree() in 'collapsed' mode with the
 * print callbacks of sitetree - what the tree shows of the spots the site itself skips.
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

        /** the tree as modules/site/index.php prints it */
        private static function render(sitetree $tree): string
        {
            $state = [];
            ob_start();
            $tree->walkTree($state, 1, [
                'spot'          => [$tree, 'printSpotName_Start'],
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
            foreach ([[], [5], [3], [3, 5]] as $disabled) {
                $open   = self::site();
                $folded = self::site();
                foreach ($disabled as $id) {
                    $open->setFlag($id, AA_Module_Site::FLAG_DISABLE);
                    $folded->setFlag($id, AA_Module_Site::FLAG_DISABLE);
                }
                foreach ([1, 3, 5, 6] as $id) {
                    $folded->setFlag($id, AA_Module_Site::FLAG_COLLAPSE);
                }

                foreach (['clanek', 'rubrika', 'jine'] as $x) {
                    $this->assertSame(self::shown($open, ['x' => $x]), self::shown($folded, ['x' => $x]), 'disabled ' . implode(',', $disabled) . ", x=$x");
                }
            }
        }

        public function test_a_disabled_spot_greys_only_itself(): void
        {
            $tree = self::site();
            $tree->setFlag(3, AA_Module_Site::FLAG_DISABLE);
            $tree->setFlag(4, AA_Module_Site::FLAG_DISABLE);
            $tree->setCurrentId(4);

            $html = self::render($tree);

            $this->assertSame('<div class="aa-spot-off" title="spot ID: 3">', self::spotDiv($html, 3));
            $this->assertSame('<div class="selected aa-spot-off" title="spot ID: 4">', self::spotDiv($html, 4));
            $this->assertStringStartsWith("\n<div class=\"choice\">", self::optionBlock($html, 5));
            $this->assertStringStartsWith("\n<div class=\"lastchoice\">", self::optionBlock($html, 6));
        }
    }
}
