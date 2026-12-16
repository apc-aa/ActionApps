<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * escape4jsattr() and safeattr() (include/util.php): a value the template wrote for an HTML attribute.
 * Before they came the value went there raw, so the browser read &amp; in it as "&" - that stays;
 * what they add is that no character of the value ends the attribute or the JS string.
 */
final class EscapeForAttributeTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../fixtures/util_shims.php';
    }

    /** what the browser makes of the attribute value */
    private static function decoded(string $attribute): string
    {
        return html_entity_decode($attribute, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    public static function values(): array
    {
        return [
            // written => what it means
            'plain'             => ['/view.php?vid=3', '/view.php?vid=3'],
            'raw ampersand'     => ['/view.php?vid=3&cmd[3]=x-3-7', '/view.php?vid=3&cmd[3]=x-3-7'],
            'written as entity' => ['/view.php?vid=3&amp;cmd[3]=x-3-7', '/view.php?vid=3&cmd[3]=x-3-7'],
            'child selector'    => ['#menu &gt; li', '#menu > li'],
            'raw selector'      => ['#menu > li', '#menu > li'],
            'quotes as entity'  => ['a[title=&quot;x&quot;]', 'a[title="x"]'],
            'raw quotes'        => ['a[title="x"][rel=\'y\']', 'a[title="x"][rel=\'y\']'],
            'backslash'         => ['a\\b', 'a\\b'],
            'end of script'     => ['</script>', '</script>'],
            'accents'           => ['Žluťoučký kůň', 'Žluťoučký kůň'],
        ];
    }

    #[DataProvider('values')]
    public function test_safeattr_theBrowserReadsWhatTheValueMeans(string $written, string $meant): void
    {
        $attribute = safeattr($written);
        self::assertSame($meant, self::decoded($attribute));
        self::assertSame(0, preg_match('/["\'<>]/', $attribute), $attribute);
    }

    #[DataProvider('values')]
    public function test_escape4jsattr_theScriptGetsWhatTheValueMeans(string $written, string $meant): void
    {
        $attribute = escape4jsattr($written);
        self::assertSame(0, preg_match('/["\'<>]/', $attribute), $attribute);
        // the browser decodes the attribute, then reads the JS string between the single quotes
        $js = self::decoded($attribute);
        self::assertSame(0, preg_match("/(?<!\\\\)(?:\\\\\\\\)*'/", $js), $js);
        self::assertStringNotContainsString('<', $js);
        self::assertSame($meant, stripcslashes($js));
    }

    public function test_safeattr_keepsEveryEntityTheTemplateWrote(): void
    {
        self::assertSame('Tom &amp; Jerry&nbsp;&#8211; &raquo;', safeattr('Tom &amp; Jerry&nbsp;&#8211; &raquo;'));
    }

    public function test_escape4jsattr_quoteWrittenAsNumericEntity_staysInsideTheString(): void
    {
        $js = self::decoded(escape4jsattr('a&#39;b&#x27;c'));
        self::assertSame(0, preg_match("/(?<!\\\\)(?:\\\\\\\\)*'/", $js), $js);
    }
}
