<?php

declare(strict_types=1);

namespace Tests\Unit\Util;

use AA\Credential\Secret as SecretValue;
use AA\Util\Seal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * AA_SECRET is a constant, so each test runs in its own process - defined in the shared one, it
 * would change the keys of every test that runs after this one.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SealTest extends TestCase
{
    private const SERVER_SECRET = 'a-long-random-string-of-at-least-32-bytes';
    private const VALUE         = 'sk-example-api-key-0123456789';
    private const PURPOSE       = 'seal-test';
    private const BINDING       = "1234567890abcdef1234567890abcdef\nowner\ntoken";
    /** VALUE sealed with SERVER_SECRET, PURPOSE and BINDING */
    private const SEALED_EARLIER = 'v1:cpXBSn7iPfqxElXqjugldSduR2hh4b61bOCu4VCaKEzD3CbTbHkh1B5xmpoag2C1delQNkDq';

    private static function serverSecret(): void
    {
        define('AA_SECRET', self::SERVER_SECRET);
    }

    private static function sealed(): string
    {
        return Seal::seal(new SecretValue(self::VALUE), self::PURPOSE, self::BINDING);
    }

    public function test_seal_open_roundTrip(): void
    {
        self::serverSecret();
        $sealed = self::sealed();
        $this->assertTrue(Seal::isSealed($sealed));
        $this->assertSame(self::VALUE, Seal::open($sealed, self::PURPOSE, self::BINDING)->reveal());
    }

    /** a fresh nonce each time - equal texts would tell that two records hold the same key */
    public function test_seal_twice_givesDifferentText(): void
    {
        self::serverSecret();
        $this->assertNotSame(self::sealed(), self::sealed());
    }

    /** a change of the format or of the key derivation would lock away every value stored before */
    public function test_open_aTextSealedEarlier_stillOpens(): void
    {
        self::serverSecret();
        $this->assertSame(self::VALUE, Seal::open(self::SEALED_EARLIER, self::PURPOSE, self::BINDING)->reveal());
    }

    public function test_open_otherBinding_fails(): void
    {
        self::serverSecret();
        $sealed = self::sealed();
        $this->expectException(\UnexpectedValueException::class);
        Seal::open($sealed, self::PURPOSE, "fedcba0987654321fedcba0987654321\nowner\ntoken");
    }

    public function test_open_otherPurpose_fails(): void
    {
        self::serverSecret();
        $sealed = self::sealed();
        $this->expectException(\UnexpectedValueException::class);
        Seal::open($sealed, 'another-purpose', self::BINDING);
    }

    public function test_open_changedText_fails(): void
    {
        self::serverSecret();
        $sealed = self::sealed();
        $pos    = strlen(Seal::PREFIX) + 20;      // inside the encrypted part, where each character carries 6 full bits
        $sealed[$pos] = ($sealed[$pos] === 'A') ? 'B' : 'A';
        $this->expectException(\UnexpectedValueException::class);
        Seal::open($sealed, self::PURPOSE, self::BINDING);
    }

    /** @return array<string, array{0: string}> */
    public static function notSealed(): array
    {
        return [
            'plain text'          => [self::VALUE],
            'empty'               => [''],
            'only the prefix'     => [Seal::PREFIX],
            'prefix and nonsense' => [Seal::PREFIX . 'not-a-sealed-value'],
        ];
    }

    #[DataProvider('notSealed')]
    public function test_open_plainText_fails(string $text): void
    {
        self::serverSecret();
        $this->expectException(\UnexpectedValueException::class);
        Seal::open($text, self::PURPOSE, self::BINDING);
    }

    public function test_sealed_holdsNoClearValue(): void
    {
        self::serverSecret();
        $sealed = self::sealed();
        $this->assertStringStartsWith(Seal::PREFIX, $sealed);
        $this->assertStringNotContainsString(self::VALUE, $sealed);
        $this->assertStringNotContainsString('owner', $sealed);
    }

    /** the key derived from the database password is good for tokens of a day, not for values kept for years */
    public function test_seal_withoutServerSecret_refuses(): void
    {
        define('DB_PASSWORD', 'a-long-database-password');      // the fallback key could be derived
        define('DB_NAME', 'aadb');
        $this->expectException(\RuntimeException::class);
        self::sealed();
    }

    public function test_open_withoutServerSecret_fails(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        Seal::open(self::SEALED_EARLIER, self::PURPOSE, self::BINDING);
    }
}
