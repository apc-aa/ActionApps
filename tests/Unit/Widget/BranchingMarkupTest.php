<?php

declare(strict_types=1);

namespace Tests\Unit\Widget;

use AA\Widget\BranchingMarkup;
use PHPUnit\Framework\TestCase;

final class BranchingMarkupTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../fixtures/util_shims.php';   // safe(), _m()
    }

    public function test_attrs_areTheBareAttributeAndEscapedJson(): void
    {
        $attrs = BranchingMarkup::attrs();

        $this->assertMatchesRegularExpression('/^ branching l10n="[^"<>]*"$/', $attrs);
        $json = html_entity_decode(substr($attrs, strlen(' branching l10n="'), -1), ENT_QUOTES | ENT_HTML5);
        $this->assertSame(BranchingMarkup::labels(), json_decode($json, true));
    }

    /** the JS reports problems by their kind and takes the text of the same key */
    public function test_labels_coverTheReportedProblems(): void
    {
        $labels = BranchingMarkup::labels();
        foreach (['extra', 'missing', 'resplit', 'resplitParam'] as $kind) {
            $this->assertStringContainsString('%1', $labels[$kind], $kind);
        }
        $this->assertStringContainsString('%2', $labels['extra']);
        $this->assertStringContainsString('%2', $labels['missing']);
    }

    public function test_labels_haveNoLongDash(): void
    {
        foreach (BranchingMarkup::labels() as $key => $text) {
            $this->assertMatchesRegularExpression('/^[a-z][A-Za-z]*$/', $key);
            $this->assertNotSame('', $text, $key);
            $this->assertDoesNotMatchRegularExpression('/[\x{2013}\x{2014}!]/u', $text, $key);
        }
    }
}
