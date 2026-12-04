<?php

declare(strict_types=1);

namespace AA\Optimize;

use AA\Cache\PageCache;
use AA\IO\DB\DB_AA;

/** The page cache compares times written by different web servers: a page is not stored when one of its
 *  slices was invalidated after its render began (PageCache::CLOCK_MARGIN). Rows stamped ahead of this
 *  server's clock mean the servers of this database disagree by more than that - the comparison then
 *  lets a page made of the old data stay in the cache, with nothing to show for it.
 */
class CheckPagecacheClock extends AbstractOptimize
{
    public static function name(): string
    {
        return _m('Page cache clock');
    }

    public static function description(): string
    {
        return _m('Checks that the web servers writing the page cache of this database have the same time.');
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
        // MAX() of an indexed column - no row is read
        return [self::assess((int) DB_AA::select1('newest', 'SELECT MAX(`stored`) AS newest FROM `pagecache`'), time())];
    }

    /** @param int $newest the newest pagecache.stored, 0 for an empty cache */
    public static function assess(int $newest, int $now): Finding
    {
        $ahead = $newest - $now;
        if ($ahead <= PageCache::CLOCK_MARGIN) {
            return new Finding(Finding::OK, _m('The times in the page cache agree with the clock of this server'));
        }
        return new Finding(
            Finding::WARNING,
            _m('The page cache holds a row stamped %1 s ahead of the clock of this server', [$ahead]),
            advice: _m('Another web server writing to this database runs ahead of this one, or this one is behind. A page rendered while its slice was changing may then be stored from the old data and served until it expires. Synchronize the clocks of the servers (chrony, ntpd).'),
        );
    }
}
