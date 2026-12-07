<?php

declare(strict_types=1);

namespace AA\IO;

use AA\Http\Client;
use AA\Http\ResponseTooLargeException;
use AA\Http\TransportException;
use AA_Slice;
use Files;
use InvalidArgumentException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The data file of the CSV import (admin/se_csv_import*.php) and of an import run fed by an
 * uploaded file. Step 1 stores the data - uploaded, pasted or downloaded - in the slice's upload
 * directory under a generated name, and only that name travels on (to step 2, or in the run),
 * which reads the file and deletes it when done. A request therefore cannot make the import read
 * or delete any other file of the server.
 */
final class ImportFile
{
    /** start of the generated name (Files::getTmpFilename(), which also cleans up week-old ones) */
    public const PREFIX = 'importdata';

    /** whole download, seconds */
    private const FETCH_SECONDS = 120;

    /** largest download - it is held in memory before it is stored */
    private const FETCH_MAX_BYTES = 50 * 1024 * 1024;

    /** a name path() accepts and nobody can guess - the directory is served by the web server */
    public static function newName(): string
    {
        return self::PREFIX . '_' . bin2hex(random_bytes(16)) . '_' . date('mdY');
    }

    /** where the import files of slice $slice lie: its upload directory; '' when there is none */
    public static function dirOf(string $slice): string
    {
        return (string) Files::destinationDir(AA_Slice::getModule(strtolower($slice)));
    }

    /**
     * Whether $file, an entry of $_FILES, is a whole upload of 1 to $maxBytes bytes - what store() takes.
     * @param array<mixed> $file
     */
    public static function accepts(array $file, int $maxBytes): bool
    {
        $size = $file['size'] ?? null;
        return (($file['error'] ?? null) === UPLOAD_ERR_OK) && is_int($size) && ($size >= 1) && ($size <= $maxBytes) && is_string($file['tmp_name'] ?? null);
    }

    /**
     * Stores an uploaded file in $dir under newName(); the name the user gave it is not kept.
     * @param array<mixed> $file an entry of $_FILES
     * @return ?string the generated name; null for a file accepts() refuses, or when it cannot be stored
     */
    public static function store(array $file, string $dir, int $maxBytes): ?string
    {
        if (!self::accepts($file, $maxBytes) || ($dir === '')) {
            return null;
        }
        $name   = self::newName();
        $upload = ['name' => $name, 'tmp_name' => $file['tmp_name'], 'type' => '', 'error' => UPLOAD_ERR_OK, 'size' => $file['size']];
        if (Files::uploadFile($upload, $dir, '', 'overwrite', $name) === false) {
            // it may fail after the move, on the permissions of the file
            self::delete($dir, $name);
            return null;
        }
        return (self::path($dir, $name) !== null) ? $name : null;
    }

    /**
     * Stores pasted text in $dir under newName(), as store() an uploaded file.
     * @return ?string the generated name; null for text of white space only or longer than $maxBytes, or when it cannot be stored
     */
    public static function storeText(string $text, string $dir, int $maxBytes): ?string
    {
        if ((trim($text) === '') || (strlen($text) > $maxBytes) || ($dir === '')) {
            return null;
        }
        return self::write($text, $dir);
    }

    /**
     * A copy of the import file $name in $dir under newName() - for a run that must not take the file
     * itself, as its end deletes its file.
     * @return ?string the name of the copy; null when there is no such file, or it cannot be copied
     */
    public static function copy(string $dir, string $name): ?string
    {
        $content = self::read($dir, $name);
        return ($content === null) ? null : self::write($content, $dir);
    }

    /** $content stored in $dir under newName(); null when it cannot be stored */
    private static function write(string $content, string $dir): ?string
    {
        $name = self::newName();
        if (Files::createFileFromString($content, $dir, $name) === false) {
            // a write that failed half way leaves the file
            self::delete($dir, $name);
            return null;
        }
        return (self::path($dir, $name) !== null) ? $name : null;
    }

    /**
     * Whether the file $name of an upload directory is an import file Files::deleteTmpFiles() deletes:
     * dated in its name before midnight a week before $now. Decided as that function decides it, so
     * what is found old is what it deletes.
     */
    public static function isWeekOld(string $name, int $now): bool
    {
        $date = substr($name, -8);
        if (!str_starts_with($name, self::PREFIX) || (strlen($name) !== strlen(self::PREFIX) + 42) || !ctype_digit($date)) {
            return false;
        }
        $limit = mktime(0, 0, 0, (int) date('m', $now), (int) date('d', $now) - 7, (int) date('Y', $now));
        return mktime(0, 0, 0, (int) substr($date, 0, 2), (int) substr($date, 2, 2), (int) substr($date, 4, 4)) < $limit;
    }

    /** the content of the import file $name in $dir; null when there is no such file or it cannot be read */
    public static function read(string $dir, string $name): ?string
    {
        // realpath() trusts its cache for a while: a link put there since would pass path()
        clearstatcache(true);
        $path   = self::path($dir, $name);
        $handle = ($path === null) ? false : @fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }
        $content = stream_get_contents($handle);
        fclose($handle);
        return is_string($content) ? $content : null;
    }

    /** deletes the import file $name in $dir; a name that is no such file deletes nothing */
    public static function delete(string $dir, string $name): void
    {
        $path = self::path($dir, $name);
        if ($path !== null) {
            Files::delFile($path);
        }
    }

    /**
     * Full path of the import file $name in $dir; null when $name is not such a file there.
     * realpath() also refuses a link of that name that leads out of the directory.
     */
    public static function path(string $dir, string $name): ?string
    {
        // realpath('') is the current directory
        if (($dir === '') || !preg_match('/^' . self::PREFIX . '_[0-9a-f]{32}_[0-9]{8}\z/', $name)) {
            return null;
        }
        $base = realpath($dir);
        $file = realpath($dir . '/' . $name);
        return (($base !== false) && ($file !== false) && (dirname($file) === $base) && is_file($file)) ? $file : null;
    }

    /**
     * Content of a CSV at an http(s) address; null when it cannot be read. Other schemes would let
     * the stream wrappers read local files (file://, php://filter), and addresses of the local and
     * private networks are refused, also after a redirect - an editor must not read the server's
     * internal services through the import.
     * @param ?HttpClientInterface $transport the connection under the guard; another one for tests only
     * @param int                  $max_bytes larger data are refused
     */
    public static function fetch(string $url, ?HttpClientInterface $transport = null, int $max_bytes = self::FETCH_MAX_BYTES): ?string
    {
        if (!preg_match('~^https?://~i', $url)) {
            return null;
        }
        try {
            $answer = Client::publicOnly(timeout: self::FETCH_SECONDS, idle: 30, redirects: 5, transport: $transport, maxBytes: $max_bytes)->request('GET', $url);
        } catch (TransportException|ResponseTooLargeException|InvalidArgumentException) {   // no connection or a refused address, too large, a malformed URL
            return null;
        }
        return $answer->ok() ? $answer->body : null;
    }
}
