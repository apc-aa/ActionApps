<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use AA\Widget\BranchingMarkup;
use PHPUnit\Framework\TestCase;

/**
 * FrmTextarea() (include/formutil.php) - the admin's template fields ask for the code editor with
 * code: true, which also offers the conditions view; every other caller keeps the bare textarea it always had.
 */
final class FrmTextareaTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../fixtures/util_shims.php';
        require_once __DIR__ . '/../../../include/formutil.php';
        $GLOBALS['mlxFormControlExtra'] ??= '';     // set by the MLX form code on a real page
    }

    private static function render(callable $frm): string
    {
        ob_start();
        try {
            $frm();
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    public function test_frmTextarea_plain_isABareTextarea(): void
    {
        $html = self::render(static fn() => FrmTextarea('odd_row_format', 'Odd Rows', '<b>{# x}</b>', 6, 50));
        self::assertStringContainsString('<textarea id="odd_row_format" name="odd_row_format"', $html);
        self::assertStringContainsString('&lt;b&gt;{# x}&lt;/b&gt;</textarea>', $html);
        self::assertStringNotContainsString('<aa-code', $html);
    }

    public function test_frmTextarea_code_wrapsTheSameTextareaInTheCodeEditor(): void
    {
        $html = self::render(static fn() => FrmTextarea('odd_row_format', 'Odd Rows', '<b>{# x}</b>', 6, 50, code: true));
        self::assertMatchesRegularExpression('~<aa-code syntax="html" branching l10n="[^"]*"><textarea id="odd_row_format" name="odd_row_format"[^>]*>&lt;b&gt;\{# x\}&lt;/b&gt;</textarea>\s*</aa-code>~', $html);
        self::assertStringNotContainsString('type="radio"', $html, 'no HTML / plain text switch - a template is HTML');
    }

    public function test_frmTextarea_codeLanguage_isTheEditorsSyntax(): void
    {
        $html = self::render(static fn() => FrmTextarea('javascript', 'Code', 'if (a < b) {}', 4, 60, code: 'javascript'));
        self::assertStringContainsString('<aa-code syntax="javascript"><textarea id="javascript" name="javascript"', $html);
        self::assertStringContainsString('if (a &lt; b) {}</textarea>', $html);
    }

    public function test_frmTextarea_placeholder_isEscaped(): void
    {
        $html = self::render(static fn() => FrmTextarea('show_if', 'Condition', '', 2, 50, code: true, placeholder: '{qs:"id"}'));
        self::assertMatchesRegularExpression('~<textarea id="show_if" name="show_if"[^>]* placeholder="\{qs:&quot;id&quot;\}"~', $html);
        self::assertStringNotContainsString('placeholder', self::render(static fn() => FrmTextarea('odd', 'Odd', '', 2, 50)), 'none unless asked for');
    }

    public function test_frmTextarea_lead_isTheCellsStartBeforeTheField(): void
    {
        $html = self::render(static fn() => FrmTextarea('even', 'Even Rows', 'x', 4, 50, code: true, lead: '<label><input type="checkbox" name="differ"> Differ</label>'));
        self::assertMatchesRegularExpression('~<td><label><input type="checkbox" name="differ"> Differ</label><aa-code syntax="html" branching l10n="[^"]*"><textarea id="even"~', $html);
    }

    public function test_frmTextarea_template_offersTheConditionsView(): void
    {
        $html = self::render(static fn() => FrmTextarea('odd_row_format', 'Odd Rows', 'x', 6, 50, code: true));
        self::assertStringContainsString('<aa-code syntax="html"' . BranchingMarkup::attrs() . '><textarea id="odd_row_format"', $html);
    }

    public function test_frmTextarea_htmlJavascriptAndCss_doNot(): void
    {
        foreach (['html', 'javascript', 'css'] as $syntax) {
            $html = self::render(static fn() => FrmTextarea('code', 'Code', 'x', 4, 60, code: $syntax));
            self::assertStringContainsString('<aa-code syntax="' . $syntax . '"><textarea id="code"', $html, $syntax);
        }
    }

    public function test_inputfield_htmlFieldOfAnItem_doesNot(): void
    {
        $input = new \AA_Inputfield('<b>x</b>', true, 'normal', 'v66756c6c5f746578742e2e2e2e2e2e2e', 'Text');
        $input->textarea(4);
        $html = $input->get_result();
        self::assertStringContainsString('<aa-code syntax="html"><textarea id="v66756c6c5f746578742e2e2e2e2e2e2e"', $html);
    }
}
