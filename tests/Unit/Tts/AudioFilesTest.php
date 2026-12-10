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
        $name = $files->name(self::ITEM, self::FIELD, self::FP);
        file_put_contents($this->dir . '/' . $name, 'mp3');
        $this->assertTrue($files->delete(self::URL . '/' . $name, self::ITEM, self::FIELD));
        $this->assertSame([], $this->listDir());
    }

    public function test_delete_ownName_anyFingerprint(): void
    {
        foreach ([self::FP, '0000000000000000', 'ffffffffffffffff'] as $fp) {
            $name = $this->files->name(self::ITEM, self::FIELD, $fp);
            file_put_contents($this->dir . '/' . $name, 'mp3');
            $this->assertTrue($this->files->delete($this->files->url($name), self::ITEM, self::FIELD), $fp);
            $this->assertFileDoesNotExist($this->dir . '/' . $name);
        }
        // nothing there: done as well
        $this->assertTrue($this->files->delete($this->files->url($this->files->name(self::ITEM, self::FIELD, self::FP)), self::ITEM, self::FIELD));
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
    public function test_delete_otherItemOtherFieldOtherDirOrPathTricks_deletesNothing(string $address): void
    {
        // the own file is there: a trick that reached it would delete it
        $own = $this->dir . '/' . $this->files->name(self::ITEM, self::FIELD, self::FP);
        file_put_contents($own, 'mine');

        $this->assertFalse($this->files->delete($address, self::ITEM, self::FIELD));
        $this->assertFileExists($own);
    }

    public function test_delete_badItemId_isRefused(): void
    {
        $short = substr(self::ITEM, 1);
        $name  = 'tts-' . $short . '-' . bin2hex(self::FIELD) . '-' . self::FP . '.mp3';
        file_put_contents($this->dir . '/' . $name, 'keep');
        $this->assertFalse($this->files->delete(self::URL . '/' . $name, $short, self::FIELD));
        $this->assertFileExists($this->dir . '/' . $name);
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

    public function test_store_joinsThePartsInOrder_isAtomic(): void
    {
        $name = $this->files->name(self::ITEM, self::FIELD, self::FP);
        $keys = [$this->files->name(self::ITEM, self::FIELD, '1111111111111111'), $this->files->name(self::ITEM, self::FIELD, '2222222222222222')];
        $this->assertTrue($this->files->storePart($keys[0], "ID\x00first"));
        $this->assertTrue($this->files->storePart($keys[1], "BB\xFF"));
        $this->assertFalse($this->files->exists($name));

        $this->assertTrue($this->files->store($name, $keys));
        $this->assertTrue($this->files->exists($name));
        $this->assertSame("ID\x00firstBB\xFF", file_get_contents($this->dir . '/' . $name));

        $this->assertTrue($this->files->store($name, [$keys[1]]));
        $this->assertSame("BB\xFF", file_get_contents($this->dir . '/' . $name));
        $listed   = $this->listDir();
        $expected = [$name, $keys[0] . '.part', $keys[1] . '.part'];
        sort($listed);
        sort($expected);
        $this->assertSame($expected, $listed, 'no temporary file is left behind');
    }

    public function test_store_missingPartOrNameNotOfThePattern_isRefused(): void
    {
        $key = $this->files->name(self::ITEM, self::FIELD, '1111111111111111');
        $this->assertTrue($this->files->storePart($key, 'x'));
        foreach (['../x.mp3', 'x.mp3', 'tts-' . self::ITEM . '-' . bin2hex(self::FIELD) . '-' . self::FP . '.php', ''] as $name) {
            $this->assertFalse($this->files->store($name, [$key]), $name);
            $this->assertFalse($this->files->exists($name), $name);
        }
        $name = $this->files->name(self::ITEM, self::FIELD, self::FP);
        $this->assertFalse($this->files->store($name, []), 'no parts');
        $this->assertFalse($this->files->store($name, [$key, '../' . $key]), 'a key not of the pattern');
        $this->assertFalse($this->files->store($name, [$key, $this->files->name(self::ITEM, self::FIELD, '2222222222222222')]), 'a part is missing');
        $this->assertFalse($this->files->storePart($this->files->name(self::ITEM, self::FIELD, '3333333333333333'), ''), 'an empty part');
        $this->assertSame([$key . '.part'], $this->listDir());
        $this->assertFileDoesNotExist($this->root . '/up/x.mp3');
    }

    public function test_parts_storeAndDrop_onlyOwn(): void
    {
        $key1 = $this->files->name(self::ITEM, self::FIELD, '1111111111111111');
        $key2 = $this->files->name(self::ITEM, self::FIELD, '2222222222222222');
        $other_item  = $this->files->name(self::OTHER, self::FIELD, '1111111111111111');
        $other_field = $this->files->name(self::ITEM, 'text...........1', '1111111111111111');
        $final = $this->files->name(self::ITEM, self::FIELD, self::FP);

        $this->assertFalse($this->files->hasPart($key1));
        $this->assertTrue($this->files->storePart($key1, 'one'));
        $this->assertTrue($this->files->storePart($key2, 'two'));
        $this->assertTrue($this->files->storePart($other_item, 'foreign'));
        $this->assertTrue($this->files->storePart($other_field, 'foreign'));
        $this->assertTrue($this->files->store($final, [$key1, $key2]));
        $this->assertTrue($this->files->hasPart($key1));
        $this->assertFalse($this->files->exists($key1), 'a part is not the finished audio');
        $this->assertFalse($this->files->delete($this->files->url($key1) . '.part', self::ITEM, self::FIELD));

        $this->assertFalse($this->files->hasPart('../' . $key1));
        $this->assertFalse($this->files->storePart('../x', 'x'));

        $this->files->dropParts(self::ITEM, self::FIELD);
        $this->assertFalse($this->files->hasPart($key1));
        $this->assertFalse($this->files->hasPart($key2));
        $this->assertTrue($this->files->hasPart($other_item));
        $this->assertTrue($this->files->hasPart($other_field));
        $this->assertSame('onetwo', file_get_contents($this->dir . '/' . $final));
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
            file_put_contents($this->dir . '/' . $name, 'mp3');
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
}
