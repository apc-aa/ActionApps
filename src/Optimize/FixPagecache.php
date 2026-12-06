<?php

namespace AA\Optimize;

use AA\Cache\PageCache;
use AA\IO\DB\DB_AA;
use AA\Util\Txt;

/** Fix inconsistency in pagecache
 *  Delete non-existent keys in pagecache_str2find table
 *  and delete pagecache records without its pagecache_str2find counterpart
 */
class FixPagecache extends AbstractOptimizeById
{
    /** shown on State Check - see AbstractOptimize::CHECK_* */
    public static function types(): array
    {
        return [self::CHECK_EXTENDED];
    }

    /** Name function
     * @return string - a name
     */
    public static function name(): string
    {
        return _m("Fix inconsistency in pagecache");
    }

    /** Description function
     * @return string - a description
     */
    public static function description(): string
    {
        return _m("Delete non-existent keys in pagecache_str2find table and vice versa");
    }

    /** Find bad record and return their ids with the description
     * get ['id' => ['some'=>'', 'fields'=>'', 'to_be_shown'=>'']] - id could be number, string or compound value
     *                                                                but must describe the row to fix/delete
     */
    protected function get_bad_ids(): array
    {
        $bad_ids = [];

        // 1. pagecache_str2find records without pagecache
        $str2finds = DB_AA::select(['id' => []], "SELECT pagecache_str2find.* FROM pagecache_str2find LEFT JOIN pagecache ON pagecache_str2find.pagecache_id = pagecache.id", [['pagecache.stored', '', 'ISNULL']]);
        foreach ($str2finds as $id => $row) {
            $bad_ids["s:$id"] = ['table' => 'pagecache_str2find', ...$row];
        }

        // 2. pagecache records without pagecache_str2find
        $pagecaches = DB_AA::select(['id' => []], "SELECT pagecache.* FROM pagecache LEFT JOIN pagecache_str2find ON pagecache.id = pagecache_str2find.pagecache_id", [['pagecache_str2find.id', '', 'ISNULL']]);
        foreach ($pagecaches as $id => $row) {
            if ((int) $row['flag'] === PageCache::FLAG_INVALIDATED) {
                continue;   // the mark of an invalidation never has tags
            }
            if (isset($row['content'])) {
                $row['content'] = Txt::substr($row['content'], 0, 200) . '...';
            }
            $bad_ids["p:$id"] = ['table' => 'pagecache', ...$row];
        }

        return $bad_ids;
    }


    public function repair4ids(array $ids): false|string
    {
        $ids = $this->filter_valid_ids($ids); // security check to not repair invalid ids
        $s_ids = [];
        $p_ids = [];
        foreach ($ids as $id) {
            if (str_starts_with($id, 's:')) {
                $s_ids[] = substr($id, 2);
            } elseif (str_starts_with($id, 'p:')) {
                $p_ids[] = substr($id, 2);
            } else {
                throw new \RuntimeException("Invalid id format: $id");
            }
        }

        $s_rows = 0;
        $p_rows = 0;
        if ($s_ids) {
            $s_rows = DB_AA::delete("pagecache_str2find", [['id', $s_ids, 'i']]);
            $this->message(($s_rows === false) ? self::notRemoved('pagecache_str2find') : _m('%1 inconsistent rows in pagecache_str2find removed', [$s_rows]));
        }
        if ($p_ids) {
            $p_rows = DB_AA::delete("pagecache", [['id', $p_ids, 's']]);
            $this->message(($p_rows === false) ? self::notRemoved('pagecache') : _m('%1 inconsistent rows in pagecache removed', [$p_rows]));
        }
        // a refused DELETE is a failed repair - an empty count would read as "nothing to remove"
        return (($s_rows === false) || ($p_rows === false)) ? false : "del $s_rows + $p_rows";
    }

    private static function notRemoved(string $table): string
    {
        return _m('The inconsistent rows in %1 were not removed - the database refused the DELETE', [$table]);
    }
}
