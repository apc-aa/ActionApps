<?php

declare(strict_types=1);

namespace AA\Optimize;

use AA\Cache\PageCache;
use AA\IO\DB\DB_AA;
use AA\Util\LogOnce;

/** What the page cache needs to keep a page made of old data out: a page is not stored when one of its
 *  slices was invalidated after its render began, and the time of the invalidation is written by another
 *  web server. So the clocks of the servers of one database must agree (PageCache::CLOCK_MARGIN), and
 *  the time must get written. Both fail without anything to see: an old page just stays until it expires.
 */
class CheckPagecacheInvalidation extends AbstractOptimize
{
    private const WINDOW_SECONDS = 30 * 86400;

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
        // the database server is the clock every web server of the database can be compared with;
        // UNIX_TIMESTAMP(NOW(6)) would be an hour off in the repeated hour at the end of summer time
        $db_now = DB_AA::select1('now', 'SELECT UNIX_TIMESTAMP() + MICROSECOND(NOW(6)) / 1000000 AS now');
        $here   = microtime(true);   // read right away - a later query would count as this server being ahead
        return array_values(array_filter([
            is_numeric($db_now) ? self::assessClock($here - (float) $db_now) : null,
            self::assessMarks(LogOnce::recent(PageCache::MARK_FAILED_EVENT, now() - self::WINDOW_SECONDS)),
        ]));
    }

    /** @param float $skew seconds this server is ahead of the database server; two web servers each
     *                     within half the margin are within the margin of each other */
    public static function assessClock(float $skew): Finding
    {
        if (abs($skew) <= PageCache::CLOCK_MARGIN / 2) {
            return new Finding(Finding::OK, _m('This web server has the time of the database server'));
        }
        $seconds = number_format(abs($skew), 1, '.', '');
        return new Finding(
            Finding::WARNING,
            ($skew > 0)
                ? _m('The clock of this web server is %1 s ahead of the database server', [$seconds])
                : _m('The clock of this web server is %1 s behind the database server', [$seconds]),
            advice: _m('The page cache compares times written by the web servers of this database. With clocks apart, a page rendered while its slice was changing may be stored from the old data and served until it expires. Synchronize the clocks of the servers (chrony, ntpd).'),
            key: 'clock',
        );
    }

    /** @param list<array{selector:string, days:string, first:string, last:string, params:string}> $rows LogOnce::recent() */
    public static function assessMarks(array $rows): ?Finding
    {
        if (!$rows) {
            return null;
        }
        $days = (int) max(array_column($rows, 'days'));
        return new Finding(
            Finding::WARNING,
            _m('The time of a page cache invalidation could not be written on %1 days of the last 30', [$days]),
            count: $days,
            since: (int) min(array_column($rows, 'first')),
            advice: _m('The database refused the row twice in a row, usually a lock wait on the pagecache table. A page rendered while its slice was changing may then be stored from the old data and served until it expires.'),
            key: 'marks',
            last: (int) max(array_column($rows, 'last')),
        );
    }
}
