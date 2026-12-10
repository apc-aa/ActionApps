<?php

declare(strict_types=1);

namespace AA\Tts;

use AA\Util\SafeFile;

/** Audio files of one slice in its upload directory.
 *  The address stored in an item is untrusted (import, feeding or a copy may write anything there), so a file
 *  is touched only by a name of the exact pattern of its item and field; a path never comes from the address. */
final class AudioFiles
{
    /** extension of a converted part waiting to be joined; anything but .mp3, so no page ever links it */
    private const PART = '.part';
    /** a part of 4 500 bytes of text is a few minutes of speech, about a megabyte */
    private const PART_BYTES = 32 << 20;

    private const NAME = '/\Atts-[0-9a-f]{32}-(?:[0-9a-f]{2})+-[0-9a-f]{16}\.mp3\z/';

    private readonly string $dir;
    private readonly string $url;

    public function __construct(string $dir, string $url)
    {
        $this->dir = rtrim($dir, '/');
        $this->url = rtrim($url, '/');
    }

    /** null when the upload directory of the slice cannot be created */
    public static function ofSlice(\AA_Slice $slice): ?self
    {
        $dir = \Files::destinationDir($slice);
        if ($dir === false) {
            return null;
        }
        return new self($dir, (string) ($slice->getUploadBase()['url'] ?? ''));
    }

    /** The field id is hex-encoded: replacing its dots would give 'abc_...1' and 'abc....1' one name,
     *  and delete() of one field would then take the other's file. */
    public function name(string $item_id, string $field_id, string $fingerprint): string
    {
        return 'tts-' . $item_id . '-' . bin2hex($field_id) . '-' . $fingerprint . '.mp3';
    }

    public function url(string $name): string
    {
        return $this->url . '/' . $name;
    }

    /** whether files can be stored in the directory at all */
    public function writable(): bool
    {
        return is_dir($this->dir) && is_writable($this->dir);
    }

    public function exists(string $name): bool
    {
        $path = $this->path($name);
        return $path !== null && is_file($path);
    }

    /** The audio of the parts in their order, put in place whole, so a page never gets half a file.
     *  Google's MP3 has no ID3 or Xing header and a constant bitrate, so plain concatenation plays and seeks right.
     *  @param list<string> $keys the parts, as given to storePart() */
    public function store(string $name, array $keys): bool
    {
        $path  = $this->path($name);
        $parts = array_map($this->path(...), $keys);
        if (($path === null) || !$parts || in_array(null, $parts, true)) {
            return false;
        }
        return self::replace($path, static function () use ($parts): string {
            $mp3 = '';
            foreach ($parts as $part) {
                $mp3 .= SafeFile::read($part . self::PART, self::PART_BYTES);
            }
            return $mp3;
        });
    }

    /** Deletes the file $address points to, if it is a file of this item and field (any fingerprint) directly under
     *  the slice URL. Exact string match - no URL parsing, so '../', another host, a query or %-encoding never pass.
     *  True when such a file is not there any more. */
    public function delete(string $address, string $item_id, string $field_id): bool
    {
        $name = $this->ownedName($address, $item_id, $field_id);
        $path = $name === null ? null : $this->path($name);
        if ($path === null) {
            return false;
        }
        return !is_file($path) || unlink($path);
    }

    /** Whether a converted part of an article is kept from an earlier run. $key is a name() whose fingerprint
     *  is that of the part, so dropParts() finds the parts of an item and field. */
    public function hasPart(string $key): bool
    {
        $path = $this->path($key);
        return $path !== null && is_file($path . self::PART);
    }

    /** put in place whole as well - two runs (from two AA trees) may write the same part */
    public function storePart(string $key, string $mp3): bool
    {
        $path = $this->path($key);
        return ($path !== null) && ($mp3 !== '') && self::replace($path . self::PART, static fn(): string => $mp3);
    }

    /** Removes the parts of the item's field; the audio stays. */
    public function dropParts(string $item_id, string $field_id): void
    {
        $this->removeOwn($item_id, $field_id, false);
    }

    /** Removes every file of the item's field - the audio of any text and voice, and the parts. */
    public function deleteAll(string $item_id, string $field_id): void
    {
        $this->removeOwn($item_id, $field_id, true);
    }

    /** the name in $address when it is a file of this item and field directly under the slice URL */
    private function ownedName(string $address, string $item_id, string $field_id): ?string
    {
        $base = $this->url . '/';
        if (!str_starts_with($address, $base) || $field_id === '') {
            return null;
        }
        $name = substr($address, strlen($base));
        $own = '/\Atts-' . preg_quote($item_id, '/') . '-' . bin2hex($field_id) . '-[0-9a-f]{16}\.mp3\z/';
        return preg_match($own, $name) && preg_match(self::NAME, $name) ? $name : null;
    }

    /** files named for the item and field: the parts, and with $audio the audio of any fingerprint too */
    private function removeOwn(string $item_id, string $field_id, bool $audio): void
    {
        if (!preg_match('/\A[0-9a-f]{32}\z/', $item_id) || $field_id === '') {
            return;
        }
        $own = '/\Atts-' . $item_id . '-' . bin2hex($field_id) . '-[0-9a-f]{16}\.mp3' . ($audio ? '(?:\.part)?' : '\.part') . '\z/';
        foreach (scandir($this->dir) ?: [] as $entry) {
            if (preg_match($own, $entry) && is_file($this->dir . '/' . $entry)) {
                unlink($this->dir . '/' . $entry);
            }
        }
    }

    /** the only way from a name to a path: names of any other shape get none */
    private function path(string $name): ?string
    {
        return preg_match(self::NAME, $name) ? $this->dir . '/' . $name : null;
    }

    /** SafeFile also removes a temporary file a died run left, at the next write of the same name
     *  @param \Closure(): string $content */
    private static function replace(string $path, \Closure $content): bool
    {
        try {
            SafeFile::replace($path, $content);
            return true;
        } catch (\RuntimeException) {
            return false;
        }
    }
}
