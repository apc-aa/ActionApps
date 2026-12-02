<?php

declare(strict_types=1);

namespace AA\IO;

use AA\Http\Client;
use AA\Http\ResponseTooLargeException;
use AA\Http\TransportException;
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

    /** @var ?\Closure(array<string, mixed>, string, string): (string|false) stores an upload in place of Files::uploadFile() */
    private static ?\Closure $uploadForTests = null;

    /**
     * @internal for tests only - PHP moves only a file uploaded in the request; null = Files::uploadFile()
     * @param ?\Closure(array<string, mixed>, string, string): (string|false) $upload the $_FILES entry, the directory, the name => the path or false
     */
    public static function setUploadForTests(?\Closure $upload): void
    {
        self::$uploadForTests = $upload;
    }

    /** a name path() accepts and nobody can guess - the directory is served by the web server */
    public static function newName(): string
    {
        return self::PREFIX . '_' . bin2hex(random_bytes(16)) . '_' . date('mdY');
    }

    /**
     * Stores an uploaded file in $dir under newName(); the name the user gave it is not kept.
     * @param array<mixed> $file an entry of $_FILES
     * @return ?string the generated name; null for a failed, partial, empty or larger upload, or when it cannot be stored
     */
    public static function store(array $file, string $dir, int $maxBytes): ?string
    {
        $size = $file['size'] ?? null;
        if ((($file['error'] ?? null) !== UPLOAD_ERR_OK) || !is_int($size) || ($size < 1) || ($size > $maxBytes) || !is_string($file['tmp_name'] ?? null) || ($dir === '')) {
            return null;
        }
        $name   = self::newName();
        $upload = ['name' => $name, 'tmp_name' => $file['tmp_name'], 'type' => '', 'error' => UPLOAD_ERR_OK, 'size' => $size];
        $path   = (self::$uploadForTests !== null) ? (self::$uploadForTests)($upload, $dir, $name) : Files::uploadFile($upload, $dir, '', 'overwrite', $name);
        return (($path !== false) && (self::path($dir, $name) !== null)) ? $name : null;
    }

    /** the content of the import file $name in $dir; null when there is no such file or it cannot be read */
    public static function read(string $dir, string $name): ?string
    {
        $path    = self::path($dir, $name);
        $content = ($path === null) ? false : @file_get_contents($path);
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
