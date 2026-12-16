<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * {xpath} reads editor HTML from a field, which is rarely well-formed XML and declares no charset -
 * libxml would read it as Latin-1, so the text must come out in the charset it was written in.
 */
final class StringexpandXpathTest extends TestCase
{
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

    /** @return iterable<string, array{string, string, string, string}> */
    public static function documents(): iterable
    {
        yield 'xml'                     => ['<r><p>Žluťoučký kůň</p></r>', '//p', '', 'Žluťoučký kůň'];
        yield 'html, ascii'             => ['<p>one<br>two</p>', '//p', '', 'onetwo'];
        yield 'html without charset'    => ['<p>Žluťoučký<br>kůň</p>', '//p', '', 'Žluťoučkýkůň'];
        yield 'html with nbsp'          => ['<p>Žluť&nbsp;kůň</p>', '//p', '', "Žluť\u{a0}kůň"];
        yield 'html with own charset'   => ['<html><head><meta charset="utf-8"></head><body><p>kůň<br></p></body></html>', '//p', '', 'kůň'];
        yield 'html with own xml decl'  => ['<?xml version="1.0" encoding="utf-8"?><ul><li>Šampion<br>č</li></ul>', '//li', 'XML', '<li>Šampion<br>č</li>'];
        yield 'html, whole element'     => ['<p>kůň<br></p>', '//p', 'XML', '<p>kůň<br></p>'];
        yield 'page in windows-1250'    => ["<html><head><meta http-equiv=\"Content-Type\" content=\"text/html; charset=windows-1250\"></head><body><p>k\xF9\xF2<br></p></body></html>", '//p', '', 'kůň'];
        yield 'utf-8 page with a bom'   => ["\xEF\xBB\xBF<html><head><title>Kůň</title></head><body><p>a<br></p></body></html>", '/html/head/title', '', 'Kůň'];
        yield 'nothing added to it'     => ['<p>kůň<br></p>', '//comment() | //processing-instruction()', '', ''];
    }

    #[DataProvider('documents')]
    public function test_xpath_keepsTheTextOfTheDocument(string $document, string $query, string $attr, string $expected): void
    {
        set_error_handler(static fn(): bool => true);  // loadXML() of HTML warns before loadHTML() is tried
        try {
            $this->assertSame($expected, (new \AA_Stringexpand_Xpath(null))->expand($document, $query, $attr));
        } finally {
            restore_error_handler();
        }
    }

    /** @return iterable<string, array{string, string}> query, attribute value */
    public static function attributes(): iterable
    {
        yield 'element'           => ['//a', 'x.html'];
        yield 'attribute matched' => ['//a/@href', ''];
        yield 'text matched'      => ['//a/text()', ''];
    }

    /** only an element has attributes - a query matching an attribute or a text gives nothing for attr */
    #[DataProvider('attributes')]
    public function test_xpath_attr_readOfElementsOnly(string $query, string $expected): void
    {
        $this->assertSame($expected, (new \AA_Stringexpand_Xpath(null))->expand('<p><a href="x.html">link</a></p>', $query, 'href'));
    }

    public function test_xpath_readsTextInTheCharsetOfANonUtfPage(): void
    {
        $encoding     = \AA::$encoding;
        \AA::$encoding = 'windows-1250';
        set_error_handler(static fn(): bool => true);
        try {
            $this->assertSame('kůň', (new \AA_Stringexpand_Xpath(null))->expand("<p>k\xF9\xF2<br></p>", '//p'));
        } finally {
            restore_error_handler();
            \AA::$encoding = $encoding;
        }
    }

    /** a few hundred bytes must not grow into megabytes: the limits of libxml stay on */
    public function test_xpath_entitiesDoNotMultiplyTheDocument(): void
    {
        $entities = '<!ENTITY a0 "' . str_repeat('x', 100) . '">';
        for ($i = 1; $i <= 8; $i++) {
            $entities .= '<!ENTITY a' . $i . ' "' . str_repeat('&a' . ($i - 1) . ';', 4) . '">';   // a8 = 6.5 MB
        }
        $document = '<?xml version="1.0"?><!DOCTYPE r [' . $entities . ']><r><p>&a8;</p></r>';

        $text = @(new \AA_Stringexpand_Xpath(null))->expand($document, '//p');

        self::assertLessThan(100000, strlen($text));
    }

    public function test_xpath_htmlThatIsNoXml_raisesNoPhpWarning(): void
    {
        $raised = [];
        set_error_handler(static function (int $no, string $message) use (&$raised): bool {
            $raised[] = $message;
            return true;
        });
        try {
            $text = (new \AA_Stringexpand_Xpath(null))->expand('<p>one<br>two &nbsp; three</p>', '//p');
        } finally {
            restore_error_handler();
        }

        self::assertSame("onetwo \u{a0} three", $text);
        self::assertSame([], $raised);
    }
}
