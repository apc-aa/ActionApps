<?php

declare(strict_types=1);

namespace Tests\Unit\Widget;

use AA\Widget\CodWidget;
use AA\Widget\TxtWidget;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * CodWidget renders a textarea wrapped in <aa-code>, which turns it into a
 * CodeMirror 6 editor client-side. The wrapper only enhances: the textarea has
 * to survive, because form submission and the jQuery-based live/ajax
 * serialization both read it.
 */
final class CodWidgetTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        if (!defined('AA_INSTAL_URL')) {
            define('AA_INSTAL_URL', 'http://localhost/');
        }
    }

    public function test_requireLibs_asks_for_aa_code(): void
    {
        self::assertContains('aa-code@1', $this->callRequireLibs());
    }

    public function test_requireLibs_no_longer_asks_for_codemirror5(): void
    {
        self::assertNotContains('codemirror@5', $this->callRequireLibs());
    }

    /** The element upgrades itself via customElements.define(), including in
     *  AJAX-rendered forms, so CodWidget needs no per-instance init code at all.
     *  Asserted structurally: invoking the old method with no rendered textarea
     *  returned "" anyway, so that would have proved nothing. */
    public function test_requireRun_is_not_overridden(): void
    {
        $method = new ReflectionMethod(CodWidget::class, 'requireRun');

        self::assertSame(
            TxtWidget::class,
            $method->getDeclaringClass()->getName(),
            'CodWidget should not carry its own requireRun - <aa-code> upgrades itself',
        );
    }

    public function test_cod_printsTheBranchingAttribute(): void
    {
        $html = $this->oneInput($this->widget(true), false);

        self::assertStringContainsString('<aa-code syntax="html" branching l10n="', $html);
        self::assertStringContainsString('<textarea id="aa-x" name="aa[x]"', $html);
    }

    /** the catalog the conditions view needs answers only a logged-in user, so a public form gets no switch */
    public function test_cod_notLoggedIn_hasNoBranchingAttribute(): void
    {
        $html = $this->oneInput($this->widget(false), false);

        self::assertStringContainsString('<aa-code syntax="html"><textarea', $html);
        self::assertStringNotContainsString('branching', $html);
    }

    /** the real check reads the session's $auth, as the catalog API does */
    #[\PHPUnit\Framework\Attributes\DataProvider('authProvider')]
    public function test_cod_followsTheSessionAuth(?bool $is_user, bool $branching): void
    {
        $saved = $GLOBALS['auth'] ?? null;
        $GLOBALS['auth'] = ($is_user === null) ? null : new class ($is_user) {
            public function __construct(private bool $is_user) {}

            public function is_user(): bool
            {
                return $this->is_user;
            }
        };
        try {
            $html = $this->oneInput(new CodWidget(), false);
        } finally {
            $GLOBALS['auth'] = $saved;
        }

        self::assertSame($branching, str_contains($html, ' branching '));
    }

    public static function authProvider(): array
    {
        return [
            'logged in'  => [true, true],
            'anonymous'  => [false, false],
            'no session' => [null, false],
        ];
    }

    /** the HTML editor goes through <aa-richtext>, whose source view offers no conditions */
    public function test_cod_withEditor_hasNoBranchingAttribute(): void
    {
        $html = $this->oneInput($this->widget(true)->withEditor(), true);

        self::assertStringContainsString('<aa-richtext mode="code"', $html);
        self::assertStringNotContainsString('branching', $html);
    }

    private function widget(bool $logged_in): CodWidget
    {
        return new class ($logged_in) extends CodWidget {
            public function __construct(private bool $logged_in)
            {
                parent::__construct();
            }

            protected function isLoggedIn(): bool
            {
                return $this->logged_in;
            }
        };
    }

    private function oneInput(CodWidget $widget, bool $editor): string
    {
        require_once __DIR__ . '/../fixtures/util_shims.php';   // safe(), htmlattr(), _m()
        $view = TxtWidget::view(false, true, 0, false, $editor);

        return (new ReflectionMethod($widget, 'getOneInput'))->invoke($widget, 'aa[x]', 0, '{if1:a:b}', [], '', false, [], $view, []);
    }

    /** @return string[] */
    private function callRequireLibs(): array
    {
        $widget = new CodWidget();
        $method = new ReflectionMethod($widget, 'requireLibs');

        return $method->invoke($widget, $this->propertyStub(), null);
    }

    /** requireLibs only reads these two off the property. */
    private function propertyStub(): object
    {
        return new class {
            public function getTranslations(): array
            {
                return [];
            }

            public function getContentTypeSwitches(): bool
            {
                return false;
            }

            public function getContentTypeDefault(): int
            {
                return 0;
            }
        };
    }
}
