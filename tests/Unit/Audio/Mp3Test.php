<?php

declare(strict_types=1);

namespace Tests\Unit\Audio;

use AA\Audio\Mp3;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The length of an MP3 from its head; the expected values are ffprobe's. */
final class Mp3Test extends TestCase
{
    private const FIXTURES = __DIR__ . '/fixtures/';

    /** @var list<string> */
    private array $temp = [];

    protected function tearDown(): void
    {
        array_map('unlink', $this->temp);
        $this->temp = [];
    }

    private function file(string $bytes): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'aa-mp3-');
        file_put_contents($path, $bytes);
        return $this->temp[] = $path;
    }

    /** @return array<string, array{string, float, float}> file, seconds, one frame */
    public static function files(): array
    {
        return [
            // the head of a Google Text-to-Speech answer: MPEG-2 Layer III, 24 kHz mono, 64 kb/s, no tags, no Xing
            'Google TTS, CBR'           => ['google-cbr.mp3', 0.48, 0.024],
            // the same frames with an ID3v2 tag before them and an ID3v1 tag after them
            'ID3v2 and ID3v1'           => ['tagged-cbr.mp3', 0.48, 0.024],
            // LAME VBR, 22 kHz mono: the Xing header counts the frames, the LAME tag the encoder delay and padding
            'VBR with Xing'             => ['vbr-xing.mp3', 1.3, 0.026],
            // MPEG-1, 44.1 kHz stereo, 128 kb/s with an Info header
            'MPEG-1 stereo with Info'   => ['mpeg1-stereo-info.mp3', 0.3, 0.026],
        ];
    }

    #[DataProvider('files')]
    public function test_duration_asFfprobe(string $file, float $seconds, float $frame): void
    {
        self::assertEqualsWithDelta($seconds, Mp3::duration(self::FIXTURES . $file), $frame);
    }

    public function test_duration_cbr_isExact(): void
    {
        self::assertSame(0.48, Mp3::duration(self::FIXTURES . 'google-cbr.mp3'));
        self::assertSame(0.48, Mp3::duration(self::FIXTURES . 'tagged-cbr.mp3'), 'neither tag counts');
    }

    /** an ID3v2 tag longer than the head read at once (a cover picture) */
    public function test_duration_bigId3Tag(): void
    {
        $body = str_repeat("\0", 20000);
        $size = strlen($body);
        $syncsafe = chr(($size >> 21) & 0x7F) . chr(($size >> 14) & 0x7F) . chr(($size >> 7) & 0x7F) . chr($size & 0x7F);
        $path = $this->file("ID3\x04\x00\x00" . $syncsafe . $body . (string) file_get_contents(self::FIXTURES . 'google-cbr.mp3'));

        self::assertSame(0.48, Mp3::duration($path));
    }

    /** Fraunhofer encoders write a VBRI header 32 bytes after the frame header */
    public function test_duration_vbri(): void
    {
        $frame = "\xFF\xFB\x90\x44" . str_repeat("\0", 413);   // MPEG-1 Layer III, 128 kb/s, 44.1 kHz: 417 bytes
        $vbri  = 'VBRI' . pack('nnnNN', 1, 0, 75, 0, 100);
        $path  = $this->file(substr_replace($frame, $vbri, 36, strlen($vbri)) . str_repeat($frame, 3));

        self::assertEqualsWithDelta(100 * 1152 / 44100, Mp3::duration($path), 1e-9);
    }

    /** a sync in the junk before the audio is not a frame */
    public function test_duration_junkBeforeTheFrames(): void
    {
        $path = $this->file("junk\xFF\xF3 more" . (string) file_get_contents(self::FIXTURES . 'google-cbr.mp3'));

        self::assertEqualsWithDelta(0.48, Mp3::duration($path), 0.001);
    }

    public function test_duration_truncated_countsWhatIsThere(): void
    {
        $path = $this->file(substr((string) file_get_contents(self::FIXTURES . 'google-cbr.mp3'), 0, 1920));

        self::assertSame(0.24, Mp3::duration($path));
    }

    /** @return array<string, array{string}> */
    public static function notMp3(): array
    {
        return [
            'empty'             => [''],
            'cut in the header' => ["\xFF\xF3\x84"],
            'only an ID3 tag'   => ["ID3\x03\x00\x00\x00\x00\x00\x02\0\0"],
            'text'              => [str_repeat('Bees are back. ', 300)],
            'PNG'               => ["\x89PNG\r\n\x1A\n" . str_repeat("\0\xFF", 500)],
            'free bitrate'      => ["\xFF\xF3\x04\xC4" . str_repeat("\0", 400)],
        ];
    }

    #[DataProvider('notMp3')]
    public function test_duration_notMp3_isNull(string $bytes): void
    {
        self::assertNull(Mp3::duration($this->file($bytes)));
    }

    public function test_duration_missingFile_isNull(): void
    {
        self::assertNull(Mp3::duration(sys_get_temp_dir() . '/aa-mp3-missing-' . bin2hex(random_bytes(4)) . '.mp3'));
    }
}
