<?php

declare(strict_types=1);

namespace Tests\Unit\Tts;

use AA\Tts\AudioFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Audio files of one slice: names bound to an item and field, and nothing outside them is ever touched. */
final class AudioFilesTest extends TestCase
{
    private const ITEM  = '0123456789abcdef0123456789abcdef';
    private const OTHER = 'fedcba9876543210fedcba9876543210';
    private const FIELD = 'text............';
    private const FP    = '89abcdef01234567';
    private const URL   = 'https://example.org/files/up/slice1';

    private string $root;
    private string $dir;
    private AudioFiles $files;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/aa-tts-' . bin2hex(random_bytes(6));
        $this->dir  = $this->root . '/up/slice1';
        mkdir($this->dir, 0o777, true);
        $this->files = new AudioFiles($this->dir, self::URL);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
    }

    private function removeTree(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
                $this->removeTree("$path/$entry");
            }
            rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            unlink($path);
        }
    }

    /** @return list<string> */
    private function listDir(): array
    {
        return array_values(array_diff(scandir($this->dir) ?: [], ['.', '..']));
    }

    public function test_writable_directoryOrMissing(): void
    {
        $this->assertTrue($this->files->writable());
        $this->assertFalse((new AudioFiles($this->root . '/missing', self::URL))->writable());
    }

    public function test_name_isUniquePerItemAndField_andSafe(): void
    {
        $name = $this->files->name(self::ITEM, self::FIELD, self::FP);
        $this->assertSame('tts-' . self::ITEM . '-' . bin2hex(self::FIELD) . '-' . self::FP . '.mp3', $name);
        $this->assertMatchesRegularExpression('/\Atts-[0-9a-f-]+\.mp3\z/', $name);

        $a = $this->files->name(self::ITEM, 'abc_...........1', self::FP);
        $b = $this->files->name(self::ITEM, 'abc............1', self::FP);
        $this->assertNotSame($a, $b);
        $this->assertNotSame($name, $this->files->name(self::OTHER, self::FIELD, self::FP));
        $this->assertSame(self::URL . '/' . $name, $this->files->url($name));
    }

    public function test_url_trailingSlashOfBase_isNotDoubled(): void
    {
        $files = new AudioFiles($this->dir . '/', self::URL . '/');
        $this->assertSame(self::URL . '/x.mp3', $files->url('x.mp3'));
        $this->assertTrue($files->owns(self::URL . '/' . $files->name(self::ITEM, self::FIELD, self::FP), self::ITEM, self::FIELD));
    }

    public function test_owns_ownName_anyFingerprint(): void
    {
        foreach ([self::FP, '0000000000000000', 'ffffffffffffffff'] as $fp) {
            $address = $this->files->url($this->files->name(self::ITEM, self::FIELD, $fp));
            $this->assertTrue($this->files->owns($address, self::ITEM, self::FIELD), $fp);
        }
    }

    /** @return array<string, array{string}> */
    public static function foreignAddresses(): array
    {
        $tail = 'tts-' . self::ITEM . '-' . bin2hex(self::FIELD) . '-' . self::FP . '.mp3';
        return [
            'other item'         => [self::URL . '/tts-' . self::OTHER . '-' . bin2hex(self::FIELD) . '-' . self::FP . '.mp3'],
            'other field'        => [self::URL . '/tts-' . self::ITEM . '-' . bin2hex('text...........1') . '-' . self::FP . '.mp3'],
            'field prefix'       => [self::URL . '/tts-' . self::ITEM . '-' . bin2hex('text') . '-' . self::FP . '.mp3'],
            'parent dir'         => [self::URL . '/../' . $tail],
            'sub then parent'    => [self::URL . '/sub/../' . $tail],
            'subdirectory'       => [self::URL . '/sub/' . $tail],
            'lookalike dir'      => [self::URL . 'x/' . $tail],
            'foreign host'       => ['https://evil.example.com/files/up/slice1/' . $tail],
            'relative'           => ['/files/up/slice1/' . $tail],
            'query'              => [self::URL . '/' . $tail . '?x=1'],
            'fragment'           => [self::URL . '/' . $tail . '#t=1'],
            'trailing newline'   => [self::URL . '/' . $tail . "\n"],
            'encoded'            => [self::URL . '/tts-' . self::ITEM . '-' . bin2hex(self::FIELD) . '-' . self::FP . '%2Emp3'],
            'upper case item'    => [self::URL . '/tts-' . strtoupper(self::ITEM) . '-' . bin2hex(self::FIELD) . '-' . self::FP . '.mp3'],
            'short fingerprint'  => [self::URL . '/tts-' . self::ITEM . '-' . bin2hex(self::FIELD) . '-89abcdef.mp3'],
            'part, not mp3'      => [self::URL . '/' . $tail . '.part'],
            'empty'              => [''],
        ];
    }

    #[DataProvider('foreignAddresses')]
    public function test_owns_otherItemOtherFieldOtherDirOrPathTricks_isFalse(string $address): void
    {
        $this->assertFalse($this->files->owns($address, self::ITEM, self::FIELD));
    }

    public function test_owns_badItemId_isFalse(): void
    {
        $short = substr(self::ITEM, 1);
        $address = self::URL . '/tts-' . $short . '-' . bin2hex(self::FIELD) . '-' . self::FP . '.mp3';
        $this->assertFalse($this->files->owns($address, $short, self::FIELD));
    }

    public function test_delete_foreignAddress_touchesNothing(): void
    {
        $tail = $this->files->name(self::ITEM, self::FIELD, self::FP);
        $outside = $this->root . '/up/' . $tail;
        $sub = $this->dir . '/sub';
        mkdir($sub);
        $keep = [
            $outside,
            $sub . '/' . $tail,
            $this->dir . '/' . $this->files->name(self::OTHER, self::FIELD, self::FP),
            $this->dir . '/' . $this->files->name(self::ITEM, 'text...........1', self::FP),
        ];
        foreach ($keep as $path) {
            file_put_contents($path, 'keep');
        }

        foreach (self::foreignAddresses() as [$address]) {
            $this->assertFalse($this->files->delete($address, self::ITEM, self::FIELD), $address);
        }
        $this->assertFalse($this->files->delete(self::URL . '/../' . $tail, self::ITEM, self::FIELD));
        foreach ($keep as $path) {
            $this->assertFileExists($path);
        }

        $own = $this->dir . '/' . $tail;
        file_put_contents($own, 'mine');
        $this->assertTrue($this->files->delete($this->files->url($tail), self::ITEM, self::FIELD));
        $this->assertFileDoesNotExist($own);
        foreach ($keep as $path) {
            $this->assertFileExists($path);
        }
    }

    public function test_store_isAtomicAndReadable(): void
    {
        $name = $this->files->name(self::ITEM, self::FIELD, self::FP);
        $this->assertFalse($this->files->exists($name));
        $this->assertTrue($this->files->store($name, "ID\x00first"));
        $this->assertTrue($this->files->exists($name));
        $this->assertSame("ID\x00first", file_get_contents($this->dir . '/' . $name));

        $this->assertTrue($this->files->store($name, 'second'));
        $this->assertSame('second', file_get_contents($this->dir . '/' . $name));
        $this->assertSame([$name], $this->listDir(), 'no temporary file is left behind');
    }

    public function test_store_nameNotOfThePattern_isRefused(): void
    {
        foreach (['../x.mp3', 'x.mp3', 'tts-' . self::ITEM . '-' . bin2hex(self::FIELD) . '-' . self::FP . '.php', ''] as $name) {
            $this->assertFalse($this->files->store($name, 'x'), $name);
            $this->assertFalse($this->files->exists($name), $name);
        }
        $this->assertFalse($this->files->store($this->files->name(self::ITEM, self::FIELD, self::FP), ''));
        $this->assertSame([], $this->listDir());
        $this->assertFileDoesNotExist($this->root . '/up/x.mp3');
    }

    public function test_parts_storeReadDrop_onlyOwn(): void
    {
        $key1 = $this->files->name(self::ITEM, self::FIELD, '1111111111111111');
        $key2 = $this->files->name(self::ITEM, self::FIELD, '2222222222222222');
        $other_item  = $this->files->name(self::OTHER, self::FIELD, '1111111111111111');
        $other_field = $this->files->name(self::ITEM, 'text...........1', '1111111111111111');
        $final = $this->files->name(self::ITEM, self::FIELD, self::FP);

        $this->assertNull($this->files->part($key1));
        $this->assertTrue($this->files->storePart($key1, 'one'));
        $this->assertTrue($this->files->storePart($key2, 'two'));
        $this->assertTrue($this->files->storePart($other_item, 'foreign'));
        $this->assertTrue($this->files->storePart($other_field, 'foreign'));
        $this->assertTrue($this->files->store($final, 'whole'));
        $this->assertSame('one', $this->files->part($key1));
        $this->assertSame('two', $this->files->part($key2));
        $this->assertFalse($this->files->exists($key1), 'a part is not the finished audio');
        $this->assertFalse($this->files->owns($this->files->url($key1) . '.part', self::ITEM, self::FIELD));

        $this->assertNull($this->files->part('../' . $key1));
        $this->assertFalse($this->files->storePart('../x', 'x'));

        $this->files->dropParts(self::ITEM, self::FIELD);
        $this->assertNull($this->files->part($key1));
        $this->assertNull($this->files->part($key2));
        $this->assertSame('foreign', $this->files->part($other_item));
        $this->assertSame('foreign', $this->files->part($other_field));
        $this->assertTrue($this->files->exists($final));
        $this->assertSame('whole', file_get_contents($this->dir . '/' . $final));
    }

    public function test_deleteAll_removesEveryOwnFileAndPart_onlyOwn(): void
    {
        $own   = [$this->files->name(self::ITEM, self::FIELD, self::FP), $this->files->name(self::ITEM, self::FIELD, '1111111111111111')];
        $part  = $this->files->name(self::ITEM, self::FIELD, '2222222222222222');
        $other = [
            $this->files->name(self::OTHER, self::FIELD, self::FP),
            $this->files->name(self::ITEM, 'text...........1', self::FP),
            $this->files->name(self::ITEM, 'text', self::FP),
        ];
        foreach ([...$own, ...$other] as $name) {
            $this->assertTrue($this->files->store($name, 'mp3'));
        }
        $this->assertTrue($this->files->storePart($part, 'part'));
        mkdir($this->dir . '/sub');
        file_put_contents($this->dir . '/sub/' . $own[0], 'keep');
        file_put_contents($this->root . '/up/' . $own[0], 'keep');

        $this->files->deleteAll(self::ITEM, self::FIELD);
        $this->files->deleteAll('../' . substr(self::ITEM, 3), self::FIELD);

        $expected = [...$other, 'sub'];
        sort($expected);
        $listed = $this->listDir();
        sort($listed);
        $this->assertSame($expected, $listed);
        $this->assertFileExists($this->dir . '/sub/' . $own[0]);
        $this->assertFileExists($this->root . '/up/' . $own[0]);
    }

    public function test_join_keepsOrder(): void
    {
        $this->assertSame("AAA\x00BB\xFFC", AudioFiles::join(["AAA\x00", "BB\xFF", 'C']));
        $this->assertSame('', AudioFiles::join([]));
    }
}
