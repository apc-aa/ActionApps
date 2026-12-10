<?php

declare(strict_types=1);

namespace AA\Tts;

/** Audio files of one slice in its upload directory.
 *  The address stored in an item is untrusted (import, feeding or a copy may write anything there), so a file
 *  is touched only by a name of the exact pattern of its item and field; a path never comes from the address. */
final class AudioFiles
{
    /** extension of a converted part waiting to be joined; anything but .mp3, so no page ever links it */
    private const PART = '.part';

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

    /** $address is a file of this item and field (any fingerprint) directly under the slice URL.
     *  Exact string match - no URL parsing, so '../', another host, a query or %-encoding never pass. */
    public function owns(string $address, string $item_id, string $field_id): bool
    {
        return $this->ownedName($address, $item_id, $field_id) !== null;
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

    /** written under a temporary name and renamed, so a page never gets half a file */
    public function store(string $name, string $mp3): bool
    {
        $path = $this->path($name);
        return $path !== null && $mp3 !== '' && $this->write($path, $mp3);
    }

    /** Deletes the file $address points to, if owns() it. True when such a file is not there any more. */
    public function delete(string $address, string $item_id, string $field_id): bool
    {
        $name = $this->ownedName($address, $item_id, $field_id);
        $path = $name === null ? null : $this->path($name);
        if ($path === null) {
            return false;
        }
        return !is_file($path) || unlink($path);
    }

    /** A converted part of an article, kept between queue runs. $key is a name() whose fingerprint is that
     *  of the part, so dropParts() finds the parts of an item and field. */
    public function part(string $key): ?string
    {
        $path = $this->path($key);
        if ($path === null || !is_file($path . self::PART)) {
            return null;
        }
        $mp3 = file_get_contents($path . self::PART);
        return $mp3 === false ? null : $mp3;
    }

    /** renamed into place as well - two runs (from two AA trees) may write the same part */
    public function storePart(string $key, string $mp3): bool
    {
        $path = $this->path($key);
        return $path !== null && $mp3 !== '' && $this->write($path . self::PART, $mp3);
    }

    /** Removes the parts of the item's field and temporary files left by a broken write; the .mp3 files stay. */
    public function dropParts(string $item_id, string $field_id): void
    {
        $this->removeOwn($item_id, $field_id, static fn(string $tail): bool => !str_ends_with($tail, '.mp3'));
    }

    /** Removes every file of the item's field - the audio of any text and voice, and the parts. */
    public function deleteAll(string $item_id, string $field_id): void
    {
        $this->removeOwn($item_id, $field_id, static fn(string $tail): bool => (bool) preg_match('/\A[0-9a-f]{16}\.mp3(?:' . preg_quote(self::PART, '/') . ')?\z/', $tail));
    }

    /** Parts in their order. Google's MP3 has no ID3 or Xing header and a constant bitrate,
     *  so plain concatenation plays and seeks right.
     *  @param list<string> $mp3 */
    public static function join(array $mp3): string
    {
        return implode('', $mp3);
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

    /** files named for the item and field whose rest of the name $which accepts
     *  @param \Closure(string): bool $which */
    private function removeOwn(string $item_id, string $field_id, \Closure $which): void
    {
        if (!preg_match('/\A[0-9a-f]{32}\z/', $item_id) || $field_id === '') {
            return;
        }
        $prefix = 'tts-' . $item_id . '-' . bin2hex($field_id) . '-';
        foreach (scandir($this->dir) ?: [] as $entry) {
            if (str_starts_with($entry, $prefix) && $which(substr($entry, strlen($prefix))) && is_file($this->dir . '/' . $entry)) {
                unlink($this->dir . '/' . $entry);
            }
        }
    }

    /** the only way from a name to a path: names of any other shape get none */
    private function path(string $name): ?string
    {
        return preg_match(self::NAME, $name) ? $this->dir . '/' . $name : null;
    }

    private function write(string $path, string $data): bool
    {
        $tmp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (file_put_contents($tmp, $data) === strlen($data) && rename($tmp, $path)) {
            return true;
        }
        if (is_file($tmp)) {
            unlink($tmp);
        }
        return false;
    }
}
