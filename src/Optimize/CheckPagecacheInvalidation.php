<?php

declare(strict_types=1);

namespace AA\Optimize;

use AA\Cache\PageCache;
use AA\IO\DB\DB_AA;
use AA\Util\LogOnce;

/** What the page cache needs to keep a page made of old data out. A page is not stored when one of its
 *  slices was invalidated after its render began, so the time of the invalidation must get written (by
 *  the database server's clock - the web servers' clocks need not agree for that), and the delete of
 *  the slice's pages must not be outrun by new ones. The nightly cleanup of pages changed by a date
 *  (PagecacheDateSweep) compares times written by the web servers, so their clocks must roughly agree.
 *  All of it fails without anything to see: an old page just stays until it expires.
 */
class CheckPagecacheInvalidation extends AbstractOptimize
{
    private const WINDOW_SECONDS = 30 * 86400;

    /** Seconds a web server may differ from the database server: two such servers are 20 s apart, which
     *  leaves a render 40 s of PagecacheDateSweep::SETTLE. */
    public const MAX_SKEW = 10;

    public static function name(): string
    {
        return _m('Page cache invalidation');
    }

    public static function description(): string
    {
        return _m('Checks that this web server has the time of the database server and that the times of page cache invalidations get written.');
    }

    public static function types(): array
    {
        return [self::CHECK_BASIC];
    }

    public static function category(): string
    {
        return 'cache';
    }

    public static function actions(): array
    {
        return ['test'];
    }

    public function findings(): array
    {
        // the database server is the clock every web server of the database can be compared with
        $db_now = DB_AA::select1('now', 'SELECT ' . PageCache::DB_NOW . ' AS now');
        $here   = microtime(true);   // read right away - a later query would count as this server being ahead
        $log    = array_column(LogOnce::recent(PageCache::MARK_FAILED_EVENT, now() - self::WINDOW_SECONDS), null, 'selector');
        return array_values(array_filter([
            is_numeric($db_now) ? self::assessClock($here - (float) $db_now) : null,
            self::assessMarks($log['mark'] ?? null),
            self::assessPasses($log['passes'] ?? null),
        ]));
    }

    /** @param float $skew seconds this server is ahead of the database server */
    public static function assessClock(float $skew): Finding
    {
        if (abs($skew) <= self::MAX_SKEW) {
            return new Finding(Finding::OK, _m('This web server has the time of the database server'));
        }
        $seconds = number_format(abs($skew), 1, '.', '');
        return new Finding(
            Finding::WARNING,
            ($skew > 0)
                ? _m('The clock of this web server is %1 s ahead of the database server', [$seconds])
                : _m('The clock of this web server is %1 s behind the database server', [$seconds]),
            advice: _m('Cached pages carry the time of the web server that stored them. With clocks apart, the nightly cleanup of pages changed by a publish or expiry date may leave an old page until it expires, and pages live shorter or longer than set. Synchronize the clocks of the servers (chrony, ntpd).'),
            key: 'clock',
        );
    }

    /** @param ?array{selector:string, days:string, first:string, last:string, params:string} $row LogOnce::recent() */
    public static function assessMarks(?array $row): ?Finding
    {
        if (!$row) {
            return null;
        }
        return new Finding(
            Finding::WARNING,
            _m('The time of a page cache invalidation could not be written on %1 days of the last 30', [(int) $row['days']]),
            count: (int) $row['days'],
            since: (int) $row['first'],
            advice: _m('The database refused the row twice in a row, usually a lock wait on the pagecache table. A page rendered while its slice was changing may then be stored from the old data and served until it expires.'),
            key: 'marks',
            last: (int) $row['last'],
        );
    }

    /** @param ?array{selector:string, days:string, first:string, last:string, params:string} $row LogOnce::recent() */
    public static function assessPasses(?array $row): ?Finding
    {
        if (!$row) {
            return null;
        }
        return new Finding(
            Finding::WARNING,
            _m('An invalidation of the page cache was outrun by newly stored pages on %1 days of the last 30', [(int) $row['days']]),
            count: (int) $row['days'],
            since: (int) $row['first'],
            advice: _m('While the pages of a slice were being deleted, new ones were stored, three times in a row. One of them may be made of an old part and stay until it expires. Deleting takes too long - look at the size of the pagecache table and at the load of the database.'),
            key: 'passes',
            last: (int) $row['last'],
        );
    }
}
