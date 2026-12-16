<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use AA;
use AA_Stringexpand_Options;
use PHPUnit\Framework\TestCase;

/**
 * {options} prints <option> elements for a JSON list of values or [value, label] pairs.
 */
final class StringexpandOptionsTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        // loading locsess.php warns about the missing web request
        set_error_handler(static fn(): bool => true);
        try {
            require_once __DIR__ . '/../fixtures/util_shims.php';
            require_once __DIR__ . '/fixtures/store_fixtures.php';
        } finally {
            restore_error_handler();
        }
    }

    protected function setUp(): void
    {
        AA::$encoding = 'utf-8';
    }

    public function test_options_plainListHasNoValueAttribute(): void
    {
        $html = (new AA_Stringexpand_Options([]))->expand('["a","b"]', 'b');

        self::assertSame("\n  <option  >a</option>\n  <option   selected>b</option>", $html);
    }

    public function test_options_pairValueIsEscapedAndNotInherited(): void
    {
        $html = (new AA_Stringexpand_Options([]))->expand('[["x\" onfocus=\"y","X"],"plain"]', '');

        self::assertSame(
            "\n  <option value=\"x&quot; onfocus=&quot;y\" >X</option>\n  <option  >plain</option>",
            $html,
        );
    }

    public function test_options_pairWithPlainValueIsUnchanged(): void
    {
        $html = (new AA_Stringexpand_Options([]))->expand('[["cz","Czech"],["en","English"]]', 'en');

        self::assertSame(
            "\n  <option value=\"cz\" >Czech</option>\n  <option value=\"en\"  selected>English</option>",
            $html,
        );
    }

    public function test_options_numericPairValue(): void
    {
        $html = (new AA_Stringexpand_Options([]))->expand('[[1,"One"],[2,"Two"]]', '2');

        self::assertSame(
            "\n  <option value=\"1\" >One</option>\n  <option value=\"2\"  selected>Two</option>",
            $html,
        );
    }

    public function test_options_emptyGroupGivesNothingAndNoWarning(): void
    {
        set_error_handler(static function (int $no, string $msg): never {
            throw new \ErrorException($msg, 0, $no);
        });
        try {
            self::assertSame('', (new AA_Stringexpand_Options([]))->expand('[]', ''));
        } finally {
            restore_error_handler();
        }
    }

    public function test_options_nestedSelectedValueFromTheRequestSelectsNothing(): void
    {
        $html = (new AA_Stringexpand_Options([]))->expand('["a"]', '[[1]]');

        self::assertSame("\n  <option  >a</option>", $html);
    }
}
