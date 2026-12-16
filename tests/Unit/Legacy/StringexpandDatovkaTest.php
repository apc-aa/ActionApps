<?php

declare(strict_types=1);

/**
 * {datovka:...} prints ?datRes= instead of sending. The value comes from the URL, so it may only be
 * text - neither HTML nor an expression that {expand} or {foreach} around the command would run.
 * The branch ends before the command reaches Datovka.
 */

namespace Tests\Unit\Legacy;

use AA;
use AA_Stringexpand_Datovka;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class StringexpandDatovkaTest extends TestCase
{
    private array $get;

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../fixtures/util_shims.php';
    }

    protected function setUp(): void
    {
        $this->get = $_GET;
    }

    protected function tearDown(): void
    {
        $_GET = $this->get;
    }

    public function test_expand_datRes_plainTextUnchanged(): void
    {
        $_GET['datRes'] = 'Zpráva odeslána 2026-10-19';
        self::assertSame('Zpráva odeslána 2026-10-19', (new AA_Stringexpand_Datovka([]))->expand('test', 'bkfj8cu', 'test', 'https://test.org/a.pdf'));
    }

    public static function urlValues(): array
    {
        return [
            'markup and quotes'  => ['<script>alert(1)</script>"\'', '&lt;script&gt;alert(1)&lt;/script&gt;&quot;&apos;'],
            'expression'         => ['{now}', '&#123;now&#125;'],
            'quoted-brace marks' => ["\x1E|~@dnow\x1E|~@e", '|~@dnow|~@e'],
        ];
    }

    #[DataProvider('urlValues')]
    public function test_expand_datRes_onlyText(string $value, string $text): void
    {
        $_GET['datRes'] = $value;
        self::assertSame($text, (new AA_Stringexpand_Datovka([]))->expand());
    }

    // a template may run the output of the command again
    #[DataProvider('urlValues')]
    public function test_expand_datRes_staysTextInsideExpand(string $value, string $text): void
    {
        $_GET['datRes'] = $value;
        self::assertSame($text, AA::Un('{expand:{datovka}}'));
    }

    // ?datRes[]=x would otherwise end in a TypeError of the whole page
    public function test_expand_datResArray_givesNothing(): void
    {
        $_GET['datRes'] = ['<script>alert(1)</script>'];
        self::assertSame('', (new AA_Stringexpand_Datovka([]))->expand('test', 'bkfj8cu', 'test', 'https://test.org/a.pdf'));
    }

    /** @return iterable<string, array{string, ?string}> the configuration and the environment it sends to, null = nothing sent */
    public static function configurations(): iterable
    {
        yield 'real' => ['1', 'standard'];
        yield 'standard' => ['standard', 'standard'];
        yield 'test' => ['test', 'test'];
        yield 'empty' => ['', null];
        yield 'leading zero' => ['01', null];
        yield 'decimal' => ['1.0', null];
        yield 'exponent' => ['1e0', null];
        yield 'plus sign' => ['+1', null];
    }

    /** a real message starts only on one of the three words - "01" is no "1" */
    #[DataProvider('configurations')]
    #[RunInSeparateProcess]
    public function test_expand_configuration(string $conf, ?string $environment): void
    {
        require_once __DIR__ . '/fixtures/datovka_stub.php';

        (new AA_Stringexpand_Datovka([]))->expand($conf, 'bkfj8cu', 'Annotation', 'https://test.org/a.pdf', '', 'https://example.org/back');

        self::assertSame($environment, \Datovka::$started[0][0] ?? null);
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function answersOfIsds(): iterable
    {
        yield 'sent' => [['ds_id' => '491032843381001', 'ds_status' => 'OK']];
        yield 'error' => [['ds_id' => '491032843381001', 'ds_status' => 'ERR', 'ds_msg' => 'Not sent']];
        yield 'status only' => [['ds_status' => 'OK']];
        yield 'id only' => [['ds_id' => '491032843381001']];
    }

    /** ISDS comes back to the page that started the message; it must not start another login and record */
    #[DataProvider('answersOfIsds')]
    #[RunInSeparateProcess]
    public function test_expand_answerOfIsds_sendsNothing(array $get): void
    {
        require_once __DIR__ . '/fixtures/datovka_stub.php';
        $_GET = $get;

        self::assertSame('', (new AA_Stringexpand_Datovka([]))->expand('1', 'bkfj8cu', 'Annotation', 'https://test.org/a.pdf', '', 'https://example.org/back'));
        self::assertSame([], \Datovka::$started);
    }

    /** a form of the return page posts to its own address, which still carries the answer of ISDS */
    #[RunInSeparateProcess]
    public function test_expand_formPostedFromTheReturnPage_startsTheNextMessage(): void
    {
        require_once __DIR__ . '/fixtures/datovka_stub.php';
        $_GET = ['ds_id' => '491032843381001', 'ds_status' => 'OK'];
        $_SERVER['REQUEST_METHOD'] = 'POST';

        (new AA_Stringexpand_Datovka([]))->expand('1', 'bkfj8cu', 'Annotation', 'https://test.org/a.pdf', '', 'https://example.org/back');

        self::assertCount(1, \Datovka::$started);
    }

    /** the parameters may stand on lines of their own */
    #[RunInSeparateProcess]
    public function test_expand_parametersAreTrimmed(): void
    {
        require_once __DIR__ . '/fixtures/datovka_stub.php';

        AA::Un("{datovka:\n  test\n:\n  bkfj8cu\n:\n  Annotation\n:\n  https#://test.org/a.pdf\n:\n  :\n  https#://example.org/back\n}");

        self::assertSame(['test', 'bkfj8cu', 'Annotation', 'https://test.org/a.pdf', [], 'https://example.org/back'], array_slice(\Datovka::$started[0] ?? [], 0, 6));
    }
}
