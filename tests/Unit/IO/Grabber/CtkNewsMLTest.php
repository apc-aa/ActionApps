<?php

declare(strict_types=1);

namespace Tests\Unit\IO\Grabber;

use AA\IO\Grabber\CtkNewsML;
use AA\IO\SourceFailure;
use AA\IO\SourceRefused;
use ItemContent;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The values are pinned whole: the news slice and its editors rely on exactly this shape of the
 * source fields. Each test in its own process: util.php loads include/locsess.php, whose getDB()
 * collides with the stub tests/Unit/IO/DB loads when that directory runs first.
 */
#[RunTestsInSeparateProcesses]
final class CtkNewsMLTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../../Import/fixtures/ctk-newsml.xml';

    private ?string $tmp = null;

    protected function setUp(): void
    {
        // ItemContent and AA_Value; not in setUpBeforeClass(), which runs in the parent process too
        foreach ([
            'AA_INSTAL_URL'   => 'http://localhost/aa/',
            'AA_INSTAL_PATH'  => '/aa/',
            'IMG_UPLOAD_PATH' => sys_get_temp_dir() . '/',
            'AA_BASE_PATH'    => dirname(__DIR__, 4) . '/',
            'PERM_LIB'        => 'sql',
            'DB_HOST'         => 'localhost',
            'DB_NAME'         => 'aa_test',
            'DB_USER'         => 'aa',
            'DB_PASSWORD'     => '',
        ] as $name => $value) {
            if (!defined($name)) {
                define($name, $value);
            }
        }
        // the warnings are locsess.php missing the web request and config of a real install
        set_error_handler(static fn() => true, E_WARNING | E_DEPRECATED);
        try {
            require_once dirname(__DIR__, 4) . '/include/util.php';
        } finally {
            restore_error_handler();
        }
    }

    protected function tearDown(): void
    {
        if (($this->tmp !== null) && is_file($this->tmp)) {
            unlink($this->tmp);
        }
    }

    public function test_getItem_givesTheFieldsOfEveryNews(): void
    {
        $expected = [
            ['Brněnská knihovna prodlouží otevírací dobu', 'BRNO', '2026-12-01T09:30:00+01:00', "<p>Knihovna bude od ledna otevřená až do osmi večer.</p>\n<p>Čtenáři si změnu vyžádali v anketě, říká ředitelka.</p>\n"],
            ['Vláda projedná rozpočet na příští rok', '', '2026-12-01T10:15:00+01:00', "<p>Jednání začne ve středu ráno.</p>\n"],
            ['Ústecký zoopark ukáže mláďata žirafy', 'ÚSTÍ NAD LABEM', '2026-12-01T12:00:00+01:00', "<p>Návštěvníci uvidí mláďata od soboty.</p>\n<p>Více na <a href=\"https://www.example.org/zoo\">stránkách zoo</a> v sekci novinky.</p>\n"],
        ];
        $items = self::items((string) file_get_contents(self::FIXTURE));

        self::assertCount(count($expected), $items);
        foreach ($expected as $i => [$headline, $city, $created, $body]) {
            self::assertSame($headline, $items[$i]->getValue('headline'), "headline of news $i");
            self::assertSame($city, $items[$i]->getValue('city'), "city of news $i");
            self::assertSame((string) strtotime($created), $items[$i]->getValue('created'), "date of news $i");
            self::assertSame($body, $items[$i]->getValue('body'), "text of news $i");
            self::assertSame(FLAG_HTML, $items[$i]->getFlag('body'), "text flag of news $i");
            self::assertSame(0, $items[$i]->getFlag('headline'), "headline flag of news $i");
        }
    }

    public function test_getItem_cityIsUppercased(): void
    {
        $items = self::items((string) file_get_contents(self::FIXTURE));

        self::assertSame('BRNO', $items[0]->getValue('city'));
        self::assertSame('ÚSTÍ NAD LABEM', $items[2]->getValue('city'));
    }

    public function test_getItem_itemWithoutACity_hasAnEmptyCity(): void
    {
        // a Location without City, and a news without any DescriptiveMetadata
        $items = self::items((string) file_get_contents(self::FIXTURE));
        $bare  = self::items('<NewsML><NewsItem><NewsComponent><NewsLines><Headline>Bez místa</Headline></NewsLines></NewsComponent></NewsItem></NewsML>');

        self::assertSame('', $items[1]->getValue('city'));
        self::assertSame('', $bare[0]->getValue('city'));
        self::assertSame('Bez místa', $bare[0]->getValue('headline'));
        self::assertSame('', $bare[0]->getValue('body'));
        self::assertSame('', $bare[0]->getValue('created'));
    }

    public function test_getItem_bodyDropsTheTwoCtkStrings(): void
    {
        $body = self::items((string) file_get_contents(self::FIXTURE))[2]->getValue('body');

        self::assertStringNotContainsString('linkTagNoBg', $body);
        self::assertStringNotContainsString('icon-ico-arrow-up', $body);
        self::assertStringContainsString('<p>Více na <a href="https://www.example.org/zoo">stránkách zoo</a> v sekci novinky.</p>', $body);
    }

    public function test_prepare_notXml_isRefused(): void
    {
        self::assertRefused(new CtkNewsML('', 'Headline;City'));
        self::assertRefused(new CtkNewsML('', '<NewsML><NewsItem>'));
    }

    /** no input at all is a fault of the caller, not a wrong file */
    public function test_prepare_nothingToRead_isASourceFault(): void
    {
        self::assertRefused(new CtkNewsML(), 'SOURCE');
    }

    public function test_prepare_noNewsItem_isRefused(): void
    {
        self::assertRefused(new CtkNewsML('', '<NewsML><Other/></NewsML>'));
    }

    /** the editor learns what exactly is wrong: where the XML breaks, or that it has no news */
    public function test_prepare_saysWhatIsWrongWithTheFile(): void
    {
        self::assertSame('xml_2:8', self::refusal(new CtkNewsML('', "<NewsML>\n<a></b></NewsML>"))->detail);
        self::assertSame('xml_1:27', self::refusal(new CtkNewsML('', '<a xmlns="rel/uri"><b></c></a>'))->detail, 'the error, not the warning before it');
        self::assertSame(SourceFailure::NO_ITEMS, self::refusal(new CtkNewsML('', '<NewsML><Other/></NewsML>'))->detail);
    }

    private static function refusal(CtkNewsML $grabber): SourceRefused
    {
        try {
            $grabber->prepare();
        } catch (SourceRefused $e) {
            return $e;
        }
        self::fail('SourceRefused expected');
    }

    public function test_prepare_externalEntity_isNotExpanded(): void
    {
        $this->tmp = (string) tempnam(sys_get_temp_dir(), 'ctk');
        file_put_contents($this->tmp, 'SECRET-MARKER');
        $xml = '<?xml version="1.0"?><!DOCTYPE NewsML [<!ENTITY x SYSTEM "file://' . $this->tmp . '">]>'
            . '<NewsML><NewsItem><NewsComponent><NewsLines><Headline>A&x;B</Headline></NewsLines></NewsComponent>'
            . '<ContentItem><DataContent><body><p>C&x;D</p></body></DataContent></ContentItem></NewsItem></NewsML>';

        try {
            $items = self::items($xml);
        } catch (SourceRefused) {
            // refusing the file is as good as not reading the other one
            $this->addToAssertionCount(1);
            return;
        }
        self::assertStringNotContainsString('SECRET-MARKER', $items[0]->getValue('headline'));
        self::assertStringNotContainsString('SECRET-MARKER', $items[0]->getValue('body'));
    }

    /** @return list<ItemContent> */
    private static function items(string $xml): array
    {
        $grabber = new CtkNewsML('', $xml);
        $grabber->prepare();
        $items = [];
        while ($item = $grabber->getItem()) {
            self::assertInstanceOf(ItemContent::class, $item);
            $items[] = $item;
        }
        return $items;
    }

    private static function assertRefused(CtkNewsML $grabber, string $code = 'FILE'): void
    {
        try {
            $grabber->prepare();
            self::fail('SourceRefused expected');
        } catch (SourceRefused $e) {
            self::assertSame($code, $e->reason);
        }
    }
}
