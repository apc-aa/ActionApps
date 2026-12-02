<?php

declare(strict_types=1);

namespace Tests\Unit\IO\Grabber;

use AA\IO\Grabber\CTK;
use AA\IO\Grabber\CtkNewsML;
use AA\IO\SourceFailure;
use AA\IO\SourceRefused;
use ItemContent;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The new grabber must give the source fields of exactly what the old one stored, so the editors
 * see no difference after the switch. Each test in its own process: util.php loads
 * include/locsess.php, whose getDB() collides with the stub tests/Unit/IO/DB loads when that
 * directory runs first.
 */
#[RunTestsInSeparateProcesses]
final class CtkNewsMLTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../../Import/fixtures/ctk-newsml.xml';

    private ?string $tmp = null;

    protected function setUp(): void
    {
        // ItemContent, AA_Value and new_id() for the old grabber; not in setUpBeforeClass(), which runs in the parent process too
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

    public function test_newGrabber_givesWhatTheOldOneStored(): void
    {
        $old = new CTK(self::FIXTURE);
        $old->prepare();
        $new = self::items((string) file_get_contents(self::FIXTURE));

        self::assertCount(3, $new);
        foreach ($new as $i => $item) {
            $stored = $old->getItem();
            self::assertInstanceOf(ItemContent::class, $stored, "news $i");
            self::assertSame((string) $stored->getValue('headline........'), $item->getValue('headline'), "headline of news $i");
            self::assertSame((string) $stored->getValue('place..........3'), $item->getValue('city'), "city of news $i");
            self::assertSame((string) $stored->getValue('publish_date....'), (string) $item->getValue('created'), "date of news $i");
            self::assertSame((string) $stored->getValue('full_text......1'), $item->getValue('body'), "text of news $i");
            self::assertSame($stored->getFlag('full_text......1'), $item->getFlag('body'), "text flag of news $i");
        }
        self::assertNull($old->getItem());
    }

    public function test_getItem_givesTheFieldsOfTheNews(): void
    {
        $item = self::items((string) file_get_contents(self::FIXTURE))[0];

        self::assertSame('Brněnská knihovna prodlouží otevírací dobu', $item->getValue('headline'));
        self::assertSame((string) strtotime('2026-12-01T09:30:00+01:00'), $item->getValue('created'));
        self::assertSame("<p>Knihovna bude od ledna otevřená až do osmi večer.</p>\n<p>Čtenáři si změnu vyžádali v anketě, říká ředitelka.</p>\n", $item->getValue('body'));
        self::assertSame(FLAG_HTML, $item->getFlag('body'));
        self::assertSame(0, $item->getFlag('headline'));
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
