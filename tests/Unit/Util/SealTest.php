<?php

declare(strict_types=1);

namespace Tests\Unit\Util;

use AA\Credential\Secret as SecretValue;
use AA\Util\Crypt;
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
    private const FORMER_SECRET = 'the-secret-of-before-the-change-0123456789';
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

    /** as seal() left it while $secret was the AA_SECRET of the server */
    private static function sealedWith(string $secret): string
    {
        return Seal::PREFIX . Crypt::encryptAesGcm(self::VALUE, hash_hkdf('sha256', $secret, 32, 'aa:' . self::PURPOSE), self::BINDING);
    }

    /** AA_SECRET was changed and the former one kept as AA_SECRET_OLD: what was sealed before still opens */
    public function test_open_sealedWithTheFormerSecret_opensWithAaSecretOld(): void
    {
        self::serverSecret();
        define('AA_SECRET_OLD', self::FORMER_SECRET);
        $old = self::sealedWith(self::FORMER_SECRET);

        $this->assertSame(self::VALUE, Seal::open($old, self::PURPOSE, self::BINDING)->reveal());
        $this->assertTrue(Seal::needsFormer($old, self::PURPOSE, self::BINDING));
        $this->assertFalse(Seal::needsFormer(self::sealed(), self::PURPOSE, self::BINDING), 'sealed with the current one');
        $this->assertFalse(Seal::needsFormer(self::sealedWith('a-third-secret-nobody-has-any-more-0123'), self::PURPOSE, self::BINDING), 'opens with neither');
        $this->assertFalse(Seal::needsFormer($old, self::PURPOSE, 'another binding'), 'the former secret opens it only at its place');
        $this->assertFalse(Seal::needsFormer('plain text', self::PURPOSE, self::BINDING));
    }

    /** a new value is never sealed with the former secret */
    public function test_seal_withAaSecretOld_usesTheCurrentSecret(): void
    {
        self::serverSecret();
        define('AA_SECRET_OLD', self::FORMER_SECRET);
        $this->assertFalse(Seal::needsFormer(self::sealed(), self::PURPOSE, self::BINDING));
    }

    public function test_open_sealedWithTheFormerSecret_withoutAaSecretOld_fails(): void
    {
        self::serverSecret();
        $old = self::sealedWith(self::FORMER_SECRET);
        $this->assertFalse(Seal::needsFormer($old, self::PURPOSE, self::BINDING));
        $this->expectException(\UnexpectedValueException::class);
        Seal::open($old, self::PURPOSE, self::BINDING);
    }

    /** the former secret opens nothing by itself - a config that lost AA_SECRET must not look fine */
    public function test_open_withAaSecretOldOnly_fails(): void
    {
        define('AA_SECRET_OLD', self::FORMER_SECRET);
        $this->expectException(\UnexpectedValueException::class);
        Seal::open(self::sealedWith(self::FORMER_SECRET), self::PURPOSE, self::BINDING);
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
