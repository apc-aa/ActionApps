<?php

declare(strict_types=1);

namespace AA\Audio;

/** Length of an MP3 file from its head only - the player shows it before the sound is loaded. */
final class Mp3
{
    /** the first frame with its Xing or VBRI header, and room to find it after junk */
    private const HEAD = 8192;

    /** kb/s by [MPEG-1 ? 1 : 2][layer][index]; MPEG-2.5 has the rates of MPEG-2 */
    private const BITRATES = [
        1 => [
            1 => [0, 32, 64, 96, 128, 160, 192, 224, 256, 288, 320, 352, 384, 416, 448],
            2 => [0, 32, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320, 384],
            3 => [0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320],
        ],
        2 => [
            1 => [0, 32, 48, 56, 64, 80, 96, 112, 128, 144, 160, 176, 192, 224, 256],
            2 => [0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160],
            3 => [0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160],
        ],
    ];

    /** Hz by the version bits of the header (0 = MPEG-2.5, 2 = MPEG-2, 3 = MPEG-1) */
    private const RATES = [0 => [11025, 12000, 8000], 2 => [22050, 24000, 16000], 3 => [44100, 48000, 32000]];

    /** seconds, or null for a file which is not a readable MP3 */
    public static function duration(string $path): ?float
    {
        $size = @filesize($path);
        $file = $size ? @fopen($path, 'rb') : false;
        if ($file === false) {
            return null;
        }
        try {
            return self::read($file, $size);
        } finally {
            fclose($file);
        }
    }

    /** @param resource $file */
    private static function read($file, int $size): ?float
    {
        $start = 0;
        $id3 = (string) fread($file, 10);
        if ((strlen($id3) === 10) && str_starts_with($id3, 'ID3')) {
            // the size is syncsafe: 7 bits a byte
            $tag = 0;
            foreach (str_split(substr($id3, 6, 4)) as $byte) {
                $tag = ($tag << 7) | (ord($byte) & 0x7F);
            }
            $start = 10 + $tag + ((ord($id3[5]) & 0x10) ? 10 : 0);
        }
        if (fseek($file, $start) !== 0) {
            return null;
        }
        $head = (string) fread($file, self::HEAD);
        for ($at = 0; ($at = strpos($head, "\xFF", $at)) !== false; ++$at) {
            $frame = self::frame($head, $at);
            if ($frame === null) {
                continue;
            }
            // a sync in junk is taken only when the next frame follows it
            $next = $at + $frame['length'];
            if (($next + 4 <= strlen($head)) && (self::frame($head, $next) === null)) {
                continue;
            }
            $samples = self::vbrSamples($head, $at, $frame);
            if ($samples !== null) {
                return $samples / $frame['rate'];
            }
            $audio = $size - $start - $at;
            if ((fseek($file, -128, SEEK_END) === 0) && (fread($file, 3) === 'TAG')) {
                $audio -= 128;
            }
            return ($audio > 0) ? $audio * 8 / ($frame['bitrate'] * 1000) : null;
        }
        return null;
    }

    /** the frame header at $at, null when there is none
     *  @return array{bitrate: int, rate: int, samples: int, length: int, version: int, mono: bool, layer: int}|null */
    private static function frame(string $head, int $at): ?array
    {
        if ($at + 4 > strlen($head)) {
            return null;
        }
        [$b1, $b2, $b3] = [ord($head[$at + 1]), ord($head[$at + 2]), ord($head[$at + 3])];
        $version = ($b1 >> 3) & 3;
        $layer   = 4 - (($b1 >> 1) & 3);
        $index   = $b2 >> 4;
        $rate_ix = ($b2 >> 2) & 3;
        if ((ord($head[$at]) !== 0xFF) || (($b1 & 0xE0) !== 0xE0) || ($version === 1) || ($layer === 4) || ($index === 0) || ($index === 15) || ($rate_ix === 3)) {
            return null;
        }
        $bitrate = self::BITRATES[$version === 3 ? 1 : 2][$layer][$index];
        $rate    = self::RATES[$version][$rate_ix];
        $samples = ($layer === 1) ? 384 : ((($layer === 3) && ($version !== 3)) ? 576 : 1152);
        $padding = ($b2 >> 1) & 1;
        $length  = ($layer === 1) ? (intdiv(12000 * $bitrate, $rate) + $padding) * 4 : intdiv($samples * 125 * $bitrate, $rate) + $padding;
        return ['bitrate' => $bitrate, 'rate' => $rate, 'samples' => $samples, 'length' => $length, 'version' => $version, 'mono' => ($b3 >> 6) === 3, 'layer' => $layer];
    }

    /** samples by the Xing/Info or VBRI header in the first frame, null without one
     *  @param array{samples: int, version: int, mono: bool, layer: int} $frame */
    private static function vbrSamples(string $head, int $at, array $frame): ?int
    {
        if ($frame['layer'] !== 3) {
            return null;
        }
        // after the header and the side information, which is shorter for MPEG-2 and mono
        $xing = $at + 4 + (($frame['version'] === 3) ? ($frame['mono'] ? 17 : 32) : ($frame['mono'] ? 9 : 17));
        $tag  = substr($head, $xing, 4);
        if ((($tag === 'Xing') || ($tag === 'Info')) && (strlen($head) >= $xing + 12)) {
            $flags = unpack('N', $head, $xing + 4)[1];
            $count = ($flags & 1) ? unpack('N', $head, $xing + 8)[1] : 0;
            if (!$count) {
                return null;
            }
            // the LAME tag after the optional fields tells the encoder delay and padding, which players leave out
            $lame = $xing + 8 + [0, 4][$flags & 1] + [0, 4][($flags >> 1) & 1] + [0, 100][($flags >> 2) & 1] + [0, 4][($flags >> 3) & 1];
            $gap  = 0;
            if ((strlen($head) >= $lame + 24) && in_array(substr($head, $lame, 4), ['LAME', 'Lavc', 'Lavf'], true)) {
                [$d0, $d1, $d2] = array_map(ord(...), str_split(substr($head, $lame + 21, 3)));
                $gap = (($d0 << 4) | ($d1 >> 4)) + ((($d1 & 0x0F) << 8) | $d2);   // 12 bits each
            }
            return max(0, $count * $frame['samples'] - $gap);
        }
        if ((substr($head, $at + 36, 4) === 'VBRI') && (strlen($head) >= $at + 54)) {
            $count = unpack('N', $head, $at + 50)[1];
            return $count ? $count * $frame['samples'] : null;
        }
        return null;
    }
}
