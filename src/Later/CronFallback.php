<?php

/**
 *
 * PHP version 8.2+
 *
 * LICENSE: This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program (LICENSE); if not, write to the Free Software
 * Foundation, Inc., 59 Temple Place, Suite 330, Boston, MA  02111-1307  USA
 *
 * @version   $Id$
 * @author    Honza Malik <honza.malik@ecn.cz>
 * @license   http://opensource.org/licenses/gpl-license.php GNU Public License
 * @copyright Copyright (C) 1999-2026 Association for Progressive Communications
 * @link      https://www.apc.org/ APC
 *
 */

namespace AA\Later;

/**
 * Self-healing scheduled-tasks fallback for installs without OS cron.
 *
 * Lock file mtime is both the "last-run" timestamp (gate) and (with flock)
 * the inter-worker mutex. cron.php / misc/toexecute.php touch the same
 * file (Toexecute::runQueue()), so configured OS cron suppresses the
 * fallback automatically.
 * The shot stamp (SHOT_FILENAME) only throttles how often requests fire the
 * runner; it never gates the run itself, so it needs no cleanup.
 * The stamp of fireNow() (NOW_FILENAME) opens the gate once, out of turn; the
 * run it asked for removes it.
 *
 * @package AA\Later
 */
class CronFallback
{
    private const DEFAULT_INTERVAL = 120;
    private const LOCK_FILENAME    = 'cron-fallback.lock';
    private const SHOT_FILENAME    = 'cron-fallback.shot';
    private const NOW_FILENAME     = 'cron-fallback.now';
    /** a task is due a second after it was queued (Toexecute::execute()); the rest covers the clocks of two web nodes a little apart */
    private const DUE_AFTER        = 1.1;
    private const CONNECT_TIMEOUT  = 0.3;

    public static function lockFile(): string
    {
        return constant('IMG_UPLOAD_PATH') . self::LOCK_FILENAME;
    }

    private static function shotFile(): string
    {
        return constant('IMG_UPLOAD_PATH') . self::SHOT_FILENAME;
    }

    private static function nowFile(): string
    {
        return constant('IMG_UPLOAD_PATH') . self::NOW_FILENAME;
    }

    public static function isDisabled(): bool
    {
        return self::constBool('DISABLE_CRON_FALLBACK');
    }

    public static function maybeTrigger(): void
    {
        if (self::isDisabled() || self::constBool('AA_NO_CRON_FALLBACK_THIS_REQUEST')) {
            return;
        }

        $lock_file = self::lockFile();
        $mtime     = @filemtime($lock_file);
        // REQUEST_TIME avoids a per-request time() syscall on this hot path -
        // request-handling drift (<1s) is negligible against the 120s gate.
        $now      = $_SERVER['REQUEST_TIME'] ?? time();
        $interval = self::interval();
        if ($mtime !== false && ($now - $mtime) < $interval) {
            return;
        }

        // Skip in CLI: there is no web server to talk back to.
        if (PHP_SAPI === 'cli') {
            return;
        }
        // A run longer than the interval (HitcounterStats took 853 s on aadb) holds
        // the lock and leaves its mtime old - without the shot stamp every request
        // would fire a runner that only loses Trylock(). A few concurrent requests
        // may still fire at once; runDeferred() coalesces them to one run.
        $shot_file = self::shotFile();
        if (!self::isShotDue($now, @filemtime($shot_file), $interval)) {
            return;
        }
        // explicit $now: the stamp is compared with REQUEST_TIME, not with the file server's clock;
        // a failed touch just means we fire every time, as before the stamp
        @touch($shot_file, $now);
        self::fireAsyncRunner();
    }

    /** Asks for a queue run now, not at the next round - for a task someone started by hand and
     *  waits for (minutes, where only page visits run the queue). It leaves a stamp and fires the
     *  runner; the stamp opens the runner's gate once (runDeferred()), so the run stays single-flight
     *  and a request to the runner alone still opens nothing. Does nothing where the fallback is
     *  switched off - there OS cron runs the queue.
     * @param int $queued_at when the task was queued (time()) - the runner waits till it is due
     */
    public static function fireNow(int $queued_at): void
    {
        if (self::isDisabled() || (PHP_SAPI === 'cli')) {
            return;
        }
        if (@touch(self::nowFile(), $queued_at)) {
            self::fireAsyncRunner();
        }
    }

    /** When the run fireNow() asked for may start: once its task is due - a runner that came before
     *  would find nothing to do. Never later than DUE_AFTER from $now, whatever clock stamped it. */
    public static function dueAt(int $queued_at, int $now): float
    {
        return min($queued_at, $now) + self::DUE_AFTER;
    }

    /** Takes the stamp of fireNow(): when its task was queued; null when nobody asked - or when the
     *  stamp cannot be removed, as it would open the gate to every request from then on.
     *  @param string $file the stamp; a parameter for the tests only */
    public static function takeAsked(string $file): ?int
    {
        clearstatcache(true, $file);
        $queued_at = @filemtime($file);
        return (($queued_at !== false) && @unlink($file)) ? $queued_at : null;
    }

    /** May a request fire the runner, given the mtime of the last shot?
     *  Fails open: a missing/unreadable stamp or one more than an interval in the
     *  future (a manual touch) fires, so the stamp can delay the fallback by one
     *  interval at most, never stop it. A few seconds ahead (clock skew between
     *  the GlusterFS nodes) counts as fresh - firing on it would fire on every
     *  request of the slower node.
     */
    public static function isShotDue(int $now, int|false $shot_mtime, int $interval): bool
    {
        if ($shot_mtime === false) {
            return true;
        }
        $age = $now - $shot_mtime;
        return ($age >= $interval) || ($age < -$interval);
    }

    /** Fire-and-forget HTTP request to the runner endpoint. Silent on any
     *  failure - cron will catch up next cycle. Same pattern as WP-Cron;
     *  AA\Http\Client blocks until the answer and so cannot be used here.
     */
    private static function fireAsyncRunner(): void
    {
        if (!defined('AA_INSTAL_URL')) {
            return;
        }
        $url   = constant('AA_INSTAL_URL') . 'misc/cron-fallback.php';
        $parts = @parse_url($url);
        if (!$parts || empty($parts['host'])) {
            return;
        }
        $is_https = (($parts['scheme'] ?? 'http') === 'https');
        $host     = $parts['host'];
        $port     = $parts['port'] ?? ($is_https ? 443 : 80);
        $path     = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        $target   = $is_https ? "ssl://$host" : $host;

        $errno = 0;
        $errstr = '';
        $fp = @fsockopen($target, $port, $errno, $errstr, self::CONNECT_TIMEOUT);
        if (!$fp) {
            return;
        }

        $request  = "GET $path HTTP/1.0\r\n";
        $request .= "Host: $host\r\n";
        $request .= "Connection: close\r\n";
        $request .= "User-Agent: APC-AA-CronFallback\r\n";
        $request .= "\r\n";

        @stream_set_timeout($fp, 1);
        @fwrite($fp, $request);
        @fclose($fp);
    }

    public static function runDeferred(): void
    {
        @ignore_user_abort(true);

        $lock_file = self::lockFile();
        try {
            // Anti-DoS: the gate is re-checked under runQueue()'s lock - covers concurrent callers in the open window.
            Toexecute::runQueue(null, static function () use ($lock_file): bool {
                $asked = self::takeAsked(self::nowFile());
                if ($asked !== null) {
                    $due = self::dueAt($asked, time());
                    if (microtime(true) < $due) {
                        @time_sleep_until($due);
                    }
                    return true;
                }
                clearstatcache(true, $lock_file);
                return (time() - (int) filemtime($lock_file)) >= self::interval();
            });
        } catch (\Throwable $e) {
            if (class_exists('AA_Log')) {
                \AA_Log::write('CRON_FALLB', 'CronFallback', $e->getMessage());   // log.type is 10 bytes, longer names get cut
            }
        }
    }

    private static function constBool(string $name): bool
    {
        return defined($name) && (bool) constant($name);
    }

    private static function interval(): int
    {
        return defined('CRON_FALLBACK_INTERVAL')
            ? (int) constant('CRON_FALLBACK_INTERVAL')
            : self::DEFAULT_INTERVAL;
    }
}
