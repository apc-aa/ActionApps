<?php

/**
 * File contains a definition of Pagecache class - used for caching information
 * for item add/edit and other form utility functions
 *
 * Should be included to other scripts (as /admin/itemedit.php)
 *
 * PHP version 7.2+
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
 * @copyright Copyright (C) 1999, 2000 Association for Progressive Communications
 * @link      https://www.apc.org/ APC
 *
 */

namespace AA\Cache;

use AA;
use AA\IO\DB\DB_AA;
use AA\Later\PagecachePurge;
use AA\Later\Toexecute;
use AA\Optimize\CheckCkeditorUse;
use AA\Optimize\CheckServerRefusals;
use AA\Util\DebugAccess;
use AA\Util\InputVars;
use AA\Util\LogOnce;
use AA\Util\Url;
use Cvarset;
use Mobile_Detect;

/** AA\Cache\PageCache class used for caching information into database
 *  uses table:
 *    CREATE TABLE pagecache (
 *      id varchar(32) NOT NULL,   (md5 crypted keystring used as database primary key (for quicker database searching)
 *      str2find text NOT NULL,    (string used to find record on manual invalidate cache record - could be keystring)
 *      content mediumtext,        (cached information)
 *      stored bigint,             (timestamp of information storing)
 *      flag int,                  (FLAG_VARY = the row holds the names of what a render read, see storeVaried();
 *                                  FLAG_INVALIDATED = no page: the time a tag was last invalidated, without tags)
 *     PRIMARY KEY (id), KEY (stored)
 *   );
 */

class PageCache
{
    private int $cacheTime     = 600; // number of seconds to store cached information

    private bool $cache_nostore = false; // if true, the cache is not stored (used for {user:xxxx} alias)

    /** the page shows a value of the visitor's own - storeOutput() and the page stores keep it out,
     *  smaller results (field definitions, dictionaries) are still stored */
    private bool $page_nostore = false;

    /** Request values this request's render read and the site key does not hold: name => value
     *  at the first read. One set for the whole request - an expansion memoized earlier in it is
     *  not read again. */
    private static array $vary_reads = [];

    /** pagecache.flag: the row holds the names of what a varied page read, not content */
    private const FLAG_VARY = 1;

    /** pagecache.flag: the row is the mark of a tag's last invalidation, not a page - the content is
     *  its time by the database server's clock (DB_NOW). It has no tags of its own and goes with the
     *  purge like a page. An older AA on the same database takes it for a page without tags
     *  (FixPagecache deletes it). */
    public const FLAG_INVALIDATED = 2;

    /** log.type, once a day (LogOnce), State Check shows it: selector 'mark' - the mark of an invalidation
     *  could not be written; 'passes' - an invalidation gave up looking for pages stored during its delete */
    public const MARK_FAILED_EVENT = 'PCACHE_ERR';

    /** SQL: the database server's clock in seconds with fractions. Marks are written and read by it
     *  alone, so the clocks of the web servers need not agree - a web server only measures how long its
     *  own render has run. UNIX_TIMESTAMP(NOW(6)) would be wrong in the repeated hour of a time change. */
    public const DB_NOW = 'UNIX_TIMESTAMP() + MICROSECOND(NOW(6)) / 1000000';

    /** Seconds a mark refuses the pages of renders begun after it. An invalidation relies on a mark up
     *  to MARK_TRUSTED old; the rest is for the request's clock (it is the web server's, see store()). */
    public const MARK_MARGIN = 0.25;

    /** Seconds an invalidation relies on a mark: a delete that ends within them needs no second look */
    private const MARK_TRUSTED = 0.2;

    /** Seconds within which this object writes the mark of a tag once: an import storing hundreds of
     *  items a second would write the same row again and again. */
    private const MARK_STEP = 0.1;

    /** invalidateTags(): how many times it deletes the pages stored while it was deleting */
    private const MAX_PASSES = 3;

    /** @var array<string, float> tag => clock() just before this object marked its invalidation */
    private array $marked = [];

    /** $vary_reads names other than a cookie's; cookie() refuses names starting with NUL */
    private const ALL_COOKIES = "\0all";
    private const FORWARDED   = "\0forwarded";
    private const PARAM       = "\0param:";
    private const SERVER      = "\0server:";

    /** Prefix of the row ids of varied pages. An older AA on the same database (staging, a rollout
     *  over two servers) uses its own: it would take a name of a URL parameter for a cookie, store
     *  its render under the variant of the visitor without the parameter, and a ksort()ed NUL name
     *  makes it fail. */
    private const VARY = 'vary2';

    /** $_SERVER values the key holds already or a vhost never changes - read as they are */
    private const SERVER_KEYED = [
        'REQUEST_METHOD' => 1, 'REDIRECT_URL' => 1, 'DOCUMENT_ROOT' => 1, 'CONTEXT_DOCUMENT_ROOT' => 1,
        'SERVER_SOFTWARE' => 1, 'SERVER_ADDR' => 1, 'SERVER_ADMIN' => 1, 'GATEWAY_INTERFACE' => 1,
        'SCRIPT_NAME' => 1, 'SCRIPT_FILENAME' => 1, 'PHP_SELF' => 1,
    ];

    /** $_SERVER values with a few values per site - the page is cached once per value read */
    private const SERVER_VARY = [
        'HTTP_HOST' => 1, 'SERVER_NAME' => 1, 'SERVER_PORT' => 1, 'HTTPS' => 1, 'REQUEST_SCHEME' => 1,
        'REQUEST_URI' => 1, 'QUERY_STRING' => 1, 'HTTP_X_REQUESTED_WITH' => 1,
    ];

    /** Further $_SERVER values a template may read - each may be the visitor's own (address, browser,
     *  referer, time of the request), so the page is not stored. Any other name is refused: $_SERVER
     *  also holds the session cookie, credentials (HTTP_AUTHORIZATION, PHP_AUTH_PW, their REDIRECT_
     *  copies), headers such as the debug key and the environment of the vhost, and a template is
     *  written by the admin of one site of many. */
    private const SERVER_PER_VISITOR = [
        'REMOTE_ADDR' => 1, 'REMOTE_PORT' => 1, 'REMOTE_HOST' => 1,
        'REQUEST_TIME' => 1, 'REQUEST_TIME_FLOAT' => 1, 'SERVER_PROTOCOL' => 1, 'SERVER_SIGNATURE' => 1,
        'PATH_INFO' => 1, 'ORIG_PATH_INFO' => 1, 'PATH_TRANSLATED' => 1, 'DOCUMENT_URI' => 1,
        'SCRIPT_URL' => 1, 'SCRIPT_URI' => 1, 'UNIQUE_ID' => 1, 'CONTENT_TYPE' => 1, 'CONTENT_LENGTH' => 1,
        'REDIRECT_STATUS' => 1, 'REDIRECT_QUERY_STRING' => 1, 'REDIRECT_SCRIPT_URL' => 1, 'REDIRECT_SCRIPT_URI' => 1,
        'REDIRECT_HTTPS' => 1, 'REDIRECT_REQUEST_METHOD' => 1,
        'HTTP_USER_AGENT' => 1, 'HTTP_REFERER' => 1, 'HTTP_ACCEPT' => 1, 'HTTP_ACCEPT_LANGUAGE' => 1,
        'HTTP_ACCEPT_ENCODING' => 1, 'HTTP_ACCEPT_CHARSET' => 1, 'HTTP_CONNECTION' => 1, 'HTTP_CACHE_CONTROL' => 1,
        'HTTP_PRAGMA' => 1, 'HTTP_DNT' => 1, 'HTTP_SEC_GPC' => 1, 'HTTP_ORIGIN' => 1, 'HTTP_UPGRADE_INSECURE_REQUESTS' => 1,
        'HTTP_SEC_FETCH_DEST' => 1, 'HTTP_SEC_FETCH_MODE' => 1, 'HTTP_SEC_FETCH_SITE' => 1, 'HTTP_SEC_FETCH_USER' => 1,
        'HTTP_SEC_CH_UA' => 1, 'HTTP_SEC_CH_UA_MOBILE' => 1, 'HTTP_SEC_CH_UA_PLATFORM' => 1, 'HTTP_SAVE_DATA' => 1,
        'HTTP_PURPOSE' => 1, 'HTTP_SEC_PURPOSE' => 1, 'HTTP_X_PURPOSE' => 1, 'HTTP_X_MOZ' => 1,
        'HTTP_IF_MODIFIED_SINCE' => 1, 'HTTP_IF_NONE_MATCH' => 1, 'HTTP_CONTENT_TYPE' => 1, 'HTTP_CONTENT_LENGTH' => 1,
        'HTTP_VIA' => 1, 'HTTP_FORWARDED' => 1, 'HTTP_X_FORWARDED_FOR' => 1, 'HTTP_X_FORWARDED_HOST' => 1,
        'HTTP_X_FORWARDED_PROTO' => 1, 'HTTP_X_FORWARDED_SERVER' => 1, 'HTTP_X_FORWARDED_PORT' => 1,
        'HTTP_X_REAL_IP' => 1, 'HTTP_CLIENT_IP' => 1, 'HTTP_CF_CONNECTING_IP' => 1, 'HTTP_CF_IPCOUNTRY' => 1,
        'GEOIP_COUNTRY_CODE' => 1, 'GEOIP_COUNTRY_NAME' => 1,
    ];

    /** Google's ad cookies, which the `_` prefix rule of keyCookies() misses */
    private const TRACKING_COOKIES = ['IDE' => 1, 'NID' => 1, '1P_JAR' => 1, 'DSID' => 1];

    /** AA\Cache\PageCache function
     *  AA\Cache\PageCache class constructor
     * @param $ct
     */
    public function __construct($ct = 600)
    {
        $this->cacheTime = (int) $ct;
    }

    /** Seconds a stored page is served (CACHE_TTL) - the rule getById() applies */
    public function getCacheTime(): int
    {
        return $this->cacheTime;
    }

    /**
     * Returns $params with all tracker keys removed. Hot-path optimized:
     * empty input short-circuits; if no tracker key is present, returns
     * the input array unchanged (no allocation, no copy).
     */
    public static function filterIgnoredParams(array $params): array
    {
        if (!$params) {
            return $params;
        }
        foreach ($params as $k => $v) {
            if (is_string($k) && Url::isTrackingParam($k)) {
                $out = [];
                foreach ($params as $k2 => $v2) {
                    if (!is_string($k2) || !Url::isTrackingParam($k2)) {
                        $out[$k2] = $v2;
                    }
                }
                return $out;
            }
        }
        return $params;
    }

    /**
     * Returns $qs (a raw URL query string without leading '?') with tracker
     * params removed. Returns the input unchanged when no tracker is found.
     * Tracker names are pure ASCII, so we skip urldecode of the key.
     *
     * When trackers ARE stripped, any empty pairs created by the strip
     * (e.g. the dangling '&' from "utm_source=a&vid=1&") are dropped too so
     * "utm_source=a&vid=1&" and "vid=1" do not produce different keys.
     */
    public static function normalizeQueryString(string $qs): string
    {
        if ($qs === '') {
            return $qs;
        }
        // Fast path: single-pair query (most slice URLs look like ?vid=12).
        // Skips the explode() allocation entirely.
        if (!str_contains($qs, '&')) {
            $eq   = strpos($qs, '=');
            $name = ($eq === false) ? $qs : substr($qs, 0, $eq);
            return Url::isTrackingParam($name) ? '' : $qs;
        }

        $kept    = [];
        $changed = false;
        foreach (explode('&', $qs) as $pair) {
            $eq   = strpos($pair, '=');
            $name = ($eq === false) ? $pair : substr($pair, 0, $eq);
            if (Url::isTrackingParam($name)) {
                $changed = true;
            } else {
                $kept[] = $pair;
            }
        }
        if (!$changed) {
            return $qs;                                         // identity — preserves no-op fast path
        }
        // We're rebuilding anyway — also drop empty pairs that the strip
        // (or `&&` / trailing `&` in the original) leaves behind, so the
        // resulting string is canonical. Inline foreach beats array_filter+
        // closure (closure call overhead).
        $clean = [];
        foreach ($kept as $p) {
            if ($p !== '') {
                $clean[] = $p;
            }
        }
        return implode('&', $clean);
    }

    /**
     * Returns a request URI ("/path?query") with tracker params stripped
     * from the query portion. A bare trailing '?' (or one whose query
     * becomes empty after stripping) is dropped so "/x?" and "/x" map to
     * the same cache key. Returns the input unchanged when no tracker is
     * found and the query is non-empty.
     */
    public static function normalizeRequestUri(string $uri): string
    {
        $qpos = strpos($uri, '?');
        if ($qpos === false) {
            return $uri;
        }
        $qs = substr($uri, $qpos + 1);
        if ($qs === '') {
            return substr($uri, 0, $qpos);                     // bare "?" — drop it
        }
        $normalized = self::normalizeQueryString($qs);
        if ($normalized === $qs) {
            return $uri;
        }
        return $normalized === ''
            ? substr($uri, 0, $qpos)
            : substr($uri, 0, $qpos + 1) . $normalized;
    }

    /** static getKeystring function
     *  Return string to use in keystr for cache if could do a stringexpand
     *  Returns part of keystring
     *
     * @param bool $with_cookies false for keys of getVaried()/storeVaried(), which add only
     *                           the cookies the render read
     */
    public static function globalKeyArray(bool $with_cookies = true): array
    {
        // valid just for one domain (there are sites, where content is based also on domain - enviro.example.org, culture.example.org, ... )
        $ks = ['host' => (str_starts_with($host = $_SERVER['HTTP_HOST'], 'www.')) ? substr($host, 4) : $host];
        if (isset($GLOBALS['apc_state'])) {
            $ks['apc_state'] = $GLOBALS['apc_state'];
        }
        if (isset($GLOBALS['als'])) {
            $ks['als'] = $GLOBALS['als'];
        }
        if (isset($GLOBALS['slice_pwd'])) {
            $ks['slice_pwd'] = $GLOBALS['slice_pwd'];
        }
        // what a logged-in user is shown must not reach anybody else; "nobody" is a visitor as any other.
        // No AuthGetUid() = include/locsess.php not loaded, so no login
        $uid = function_exists('AuthGetUid') ? \AuthGetUid() : '';
        if (($uid !== '') && ($uid !== 'nobody')) {
            $ks['uid'] = $uid;
        }

        if ($with_cookies) {
            foreach (self::keyCookies($_COOKIE) as $name => $value) {
                $ks["C$name"] = $value;
            }
        }

        // for JSON request the parameters are in body, but is not parsed into $_POST variable
        if (($_SERVER['CONTENT_TYPE'] ?? '') === 'application/json') {
            $ks["php-input"] = file_get_contents('php://input');
        }

        // for the websites using {detect} in the site
        $detect = new Mobile_Detect();
        $ks['detect'] = $detect->isMobile() . ',' . $detect->isTablet();

        return $ks;
    }

    /** The cookies that may change a page (name => value) */
    private static function keyCookies(array $cookies): array
    {
        $ks = [];
        // Skip:
        //   - cookies starting with `_` (Google urchin, GA, FB pixel, HubSpot __h*, …)
        //   - the AA session cookie (must not segment public cache)
        //   - tracker cookies without underscore prefix (DoubleClick IDE/NID/1P_JAR/DSID,
        //     and the URL trackers some tags keep as cookies - li_fat_id, utm_*)
        foreach ($cookies as $key => $val) {
            // Empty-string keys are possible from malformed Cookie headers
            // ("Cookie: =v"); guard $key[0] from emitting an offset warning.
            $key = (string) $key;
            if ($key === '' || $key[0] === '_' || $key === 'AA_Session' || isset(self::TRACKING_COOKIES[$key]) || Url::isTrackingParam($key)) {
                continue;
            }
            $ks[$key] = $val;
        }
        return $ks;
    }

    /** The one way rendering code reads a cookie. Cookies are not part of the site page-cache
     *  key; each one read here becomes part of it, with the value it had (see storeVaried()).
     *  A render reading the session id is not stored at all.
     *
     * @return array|string|null null = the browser did not send it
     */
    public static function cookie(string $name): array|string|null
    {
        if (str_starts_with($name, "\0")) {
            return null;
        }
        $value = self::read($name);
        if (($name === 'AA_Session') && (($value ?? '') !== '')) {
            // view.php and slice.php keys leave the session out - the render would reach the next visitor
            AA::Pagecache()->switchCacheNostore();
        }
        return $value;
    }

    /** All cookies - the page then varies on every one */
    public static function cookies(): array
    {
        return self::read(self::ALL_COOKIES);
    }

    /** Cookies a local {include} passes on: those that may change a page and the session, whose
     *  user is in the site key ($auth4cache). Analytics cookies stay home - a page varying on
     *  them would be cached per visitor. */
    public static function forwardedCookies(): array
    {
        $cookies = self::read(self::FORWARDED);
        if (isset($_COOKIE['AA_Session'])) {
            $cookies['AA_Session'] = $_COOKIE['AA_Session'];
            ksort($cookies, SORT_STRING);
        }
        return $cookies;
    }

    /** The one way rendering code reads a URL parameter the site key leaves out (utm_source, ...,
     *  see Url::isTrackingParam()): the page is then cached once per its value - or not at all for
     *  an id of one click (gclid, ...). Other parameters are in the key already.
     */
    public static function param(string $name): mixed
    {
        if (!Url::isTrackingParam($name)) {
            return InputVars::request($name);
        }
        if (Url::isClickId($name)) {
            AA::Pagecache()->switchPageNostore();
            return InputVars::request($name);
        }
        return self::read(self::PARAM . $name);
    }

    /** The one way rendering code reads $_SERVER. The site key holds only parts of it (the host
     *  without www., the URI without tracking parameters), so the page is cached once per value
     *  read here (SERVER_VARY); any value possibly of the visitor's own keeps it out of the cache.
     *  A name outside the three lists gives null and a log row (CheckServerRefusals).
     */
    public static function server(string $name): mixed
    {
        if (isset(self::SERVER_KEYED[$name])) {
            return $_SERVER[$name] ?? null;
        }
        if (self::isPerVisitorServer($name)) {
            AA::Pagecache()->switchPageNostore();
            return $_SERVER[$name] ?? null;
        }
        if (!isset(self::SERVER_VARY[$name])) {
            self::refuseServer($name);
            return null;
        }
        $value = self::read(self::SERVER . $name);
        if ((($name === 'REQUEST_URI') || ($name === 'QUERY_STRING')) && self::hasClickId((string) $value)) {
            AA::Pagecache()->switchPageNostore();   // a variant per click
        }
        return $value;
    }

    /** Whether a page reading $_SERVER[$name] is left out of the cache - the value may be the visitor's own */
    public static function isPerVisitorServer(string $name): bool
    {
        return isset(self::SERVER_PER_VISITOR[$name]);
    }

    /** Once a day per name, with the page, so the template can be found. Only a value the server
     *  has is logged - a misspelt name gave '' before as well, and the rows stay bounded. */
    private static function refuseServer(string $name): void
    {
        if (array_key_exists($name, $_SERVER)) {
            LogOnce::daily(CheckServerRefusals::EVENT, $name, CheckCkeditorUse::page($_SERVER));
        }
    }

    /** Whether the URI or query string $uri carries an id of one click */
    private static function hasClickId(string $uri): bool
    {
        $query = (($pos = strpos($uri, '?')) === false) ? $uri : substr($uri, $pos + 1);
        foreach (explode('&', $query) as $pair) {
            if (Url::isClickId(rawurldecode(explode('=', $pair, 2)[0]))) {
                return true;
            }
        }
        return false;
    }

    private static function read(string $name): mixed
    {
        if (!array_key_exists($name, self::$vary_reads)) {
            $value = match (true) {
                $name === self::ALL_COOKIES          => $_COOKIE,
                $name === self::FORWARDED            => self::keyCookies($_COOKIE),
                str_starts_with($name, self::PARAM)  => InputVars::request(substr($name, strlen(self::PARAM))),
                str_starts_with($name, self::SERVER) => $_SERVER[substr($name, strlen(self::SERVER))] ?? null,
                default                              => $_COOKIE[$name] ?? null,
            };
            if (($name === self::ALL_COOKIES) || ($name === self::FORWARDED)) {
                ksort($value, SORT_STRING);   // any order in the header, one variant
            }
            self::$vary_reads[$name] = $value;
        }
        return self::$vary_reads[$name];
    }

    /** $_REQUEST without cookies, for a render cached without them - a value read from there
     *  would be served to everyone. PHP on the ECN servers puts cookies into $_REQUEST, even
     *  over a URL parameter of the same name (request_order GPC).
     *
     * @param ?string $order sources in the order PHP merges them, request_order when null
     */
    public static function requestWithoutCookies(?string $order = null): array
    {
        $request = [];
        foreach (str_split($order ?? self::requestOrder()) as $source) {
            if ($source === 'G') {
                $request = array_replace_recursive($request, $_GET);
            } elseif ($source === 'P') {
                $request = array_replace_recursive($request, $_POST);
            }
        }
        return $request;
    }

    /** Sources of $_REQUEST in the order PHP merges them, e.g. "GPC" */
    private static function requestOrder(): string
    {
        return strtoupper((string) (ini_get('request_order') ?: ini_get('variables_order')));
    }

    /** Row id of the content stored for these read values (name => value) */
    public static function variantKey(string $key, array $values): string
    {
        ksort($values, SORT_STRING);
        return get_hash(self::VARY, $key, $values);
    }

    /** get function
     *  Returns cached information or false
     *
     * @param          $key
     * @param  string  $action
     *
     * @return false|string
     */
    public function get($key, string $action = 'get'): false|string
    {
        $row = $this->getRow($key, $action);
        return $row ? $row['content'] : false;
    }

    /** get() returning the whole row - content, stored, flag */
    protected function getRow($key, string $action = 'get'): ?array
    {
        AA::$debug & 2 && AA::$dbg->log("Pagecache->get(key):$key", 'Pagecache action:' . $action);

        if (ENABLE_PAGE_CACHE) {
            if ($action === 'invalidate') {
                $this->invalidateById($key);
                AA::$debug & 2 && AA::$dbg->log("Pagecache: return false - invalidating");
                return null;
            }

            if ($action === '1') {  // nocache=1
                AA::$debug & 2 && AA::$dbg->log("Pagecache: return false - nocache");
                return null;
            }
            return $this->rowById($key);
        }
        return null;
    }

    /** Content storeVaried() stored under $key for this request's cookies and other values, or false.
     *  Its rows never use $key itself: an older AA reading the same database would take the
     *  names row for a page.
     */
    public function getVaried(string $key, string $action = 'get'): false|string
    {
        $row = $this->getRow($base = get_hash(self::VARY, $key), $action);
        if ($row && ((int) $row['flag'] & self::FLAG_VARY)) {
            $names  = unserialize((string) $row['content'], ['allowed_classes' => false]);
            $values = [];
            foreach (is_array($names) ? $names : [] as $name) {
                $name = (string) $name;
                // the page served or rendered now depends on them; server() also refuses a variant per click
                $values[$name] = str_starts_with($name, self::SERVER) ? self::server(substr($name, strlen(self::SERVER))) : self::read($name);
            }
            $row = $this->getRow(self::variantKey($key, $values), $action);
        }
        return $row ? $row['content'] : false;
    }

    /** Stores $content rendered under $key. When the render read cookies or other values the
     *  key does not hold (cookie(), param(), server()), the content goes under a row id extended
     *  by their values and the names go to a row of their own - visitors differing only in other
     *  cookies (consent, ads) share the page.
     *  The names row is written with every variant: it must not expire or be swept before
     *  them. Names found at the lookup are among the ones read (getVaried()), so no variant
     *  stored so far becomes unreachable.
     */
    public function storeVaried(string $key, string $content, CacheStr2find $str2find, bool $force = false): bool
    {
        if ($this->page_nostore) {
            return false;
        }
        $base = get_hash(self::VARY, $key);
        if (!self::$vary_reads) {
            return $this->store($base, $content, $str2find, $force);
        }
        $names = array_keys(self::$vary_reads);
        sort($names, SORT_STRING);
        return $this->store(self::variantKey($key, self::$vary_reads), $content, $str2find, $force)
            && $this->store($base, serialize($names), $str2find, $force, self::FLAG_VARY);
    }

    /** cacheDb function
     *  Calls $function with $params and returns its return value. The result
     *  value is then stored into pagecache (database), so next call
     *  of the $function (also from another script) with the same parameters
     *  is returned from cache - function is not performed.
     *  Use this feature mainly for repeating, time-consuming functions!
     *  You could use also object methods - then the $function parameter should
     *  be array (see http://php.net/manual/en/function.call-user-func.php)
     * @param $function
     * @param $params
     * @param $str2find
     * @param $action
     */
    public function cacheDb($function, $params, $str2find, $action = 'get'): mixed
    {
        $action = (string) $action;
        $key = get_hash($function, $params);
        if ($res = $this->get($key, $action)) {
            return unserialize($res);  // it is serialized for storing in the database
        }
        $res = call_user_func_array($function, (array) $params);
        if (!ctype_digit($action)) {  // nocache is not
            $this->store($key, serialize($res), $str2find);
        }
        return $res;
    }

    /** cacheMemDb function
     *  Look in memory (contentcache) for the result. If not found, use database
     *  (pagecache). The result is stored into memory as well as to the database
     * @param $function
     * @param $params
     * @param $str2find
     * @param $action
     */
    public function cacheMemDb($function, $params, $str2find, $action = 'get'): mixed
    {
        $key = get_hash($function, $params);
        if ($res = AA::Contentcache()->get($key)) {
            return $res;
        }
        $res = $this->cacheDb($function, $params, $str2find, $action);
        AA::Contentcache()->set($key, $res);
        return $res;
    }

    /** cacheMem function
     *  Wrapper for contentcache->get_result
     * @param $function
     * @param $params
     */
    public function cacheMem($function, $params): mixed
    {
        return AA::Contentcache()->get_result($function, $params);
    }

    /** getById function
     *  Get cache content by ID (not keystring)
     * @param $keyid
     * @return string|false
     */
    public function getById($keyid): false|string
    {
        $row = $this->rowById($keyid);
        return $row ? $row['content'] : false;
    }

    private function rowById($keyid): ?array
    {
        if (DB_AA::inTransaction()) {
            return null;   // its invalidations wait for the commit - the row may be made of what the transaction changed
        }
        $arr = DB_AA::select1('', 'SELECT `stored`, `content`, `flag` FROM `pagecache`', [['id', $keyid]]);
        // a mark is no content - cached.php reads by an id from the request
        return ($arr && ((time() - $this->cacheTime) < $arr['stored']) && ((int) $arr['flag'] !== self::FLAG_INVALIDATED)) ? $arr : null;
    }

    /** set function
     *  Cache information based on $keyString
     *  Returns database identifier of the cache value (MD5 of keystring)
     *
     * @param                 $key
     * @param                 $content
     * @param  CacheStr2find  $str2find
     * @param  bool           $force  - if true, the content is stored into cache even
     *                                if ENABLE_PAGE_CACHE is false (we use cache for cached
     *                                javascript in admin interface (modules selectbox
     *                                for example), so we need to use cache here)
     * @param  int            $flag   - pagecache.flag (FLAG_VARY)
     *
     * @return bool
     */
    public function store($key, $content, $str2find, $force = false, int $flag = 0): bool
    {
        $ret = false;

        AA::$debug & 2 && AA::$dbg->log("Pagecache->store(key):$key", 'Pagecache str2find:' . implode(',', $str2find->getStrings()), 'Pagecache content (length):' . strlen($content), 'Pagecache cache_nostore:' . $this->cache_nostore);

        // asked before the write too: most invalidations are there by now, and a page known to be old
        // would replace a fresh one and be served until it is taken back
        $tags = $str2find->getStrings();
        if ($this->mayStore((bool) $force) && !$this->invalidatedSince($tags)) {
            AA::$debug & 2 && AA::$dbg->log("Pagecache->store(): - storing");
            $row = ['id' => $key, 'content' => $content, 'stored' => time(), 'flag' => $flag];

            // true replace mean it calls REPLACE command and no
            // SELECT+INSERT/UPDATE (which is better for tables with
            // autoincremented columns). There is no autoincrement, so we can
            // use true Replace
            // I'm trying to avoid problems with:
            //    Database error: Invalid SQL: INSERT INTO pagecache ...
            //    Error Number (description): 1062 (Duplicate entry '52e2804826c438a439cf301817c07020' for key 1)

            // one transaction, so the three statements cost one commit instead of three
            // (each commit is two fsyncs here) and the str2find rows can never point at
            // a pagecache row that was not written
            DB_AA::transaction(static function () use ($str2find, $key, $row) {
                $str2find->store($key);                         // DELETE + INSERT into pagecache_str2find
                AA::Metabase()->doReplace('pagecache', $row);  // REPLACE INTO pagecache
            });

            // A tag invalidated since the render began: the content may be made of the old data. Looked
            // up after the commit again - invalidateFor() marks the tag before it selects the pages, so
            // it either found this one or its mark is visible here.
            if ($this->invalidatedSince($tags)) {
                AA::$debug & 2 && AA::$dbg->log("Pagecache->store(): - invalidated meanwhile, removed");
                $this->invalidateById($key);
                return false;
            }

            // it is not necessary to check, if the  AA\Later\PagecachePurge is planed
            // store. We check it only once for 1000 (PAGECACHEPURGE_PROBABILITY)
            /** @noinspection RandomApiMigrationInspection */ // mt_rand is used for speed
            if (mt_rand(0, PAGECACHEPURGE_PROBABILITY) === 1) {
                // purge only each PAGECACHEPURGE_PROBABILITY-th call of store
                $cache_purger  = new PagecachePurge();
                (new Toexecute())->laterOnce($cache_purger, [$this->cacheTime], 'PagecachePurge', 101, now() + 300);  // run it once in 5 minutes
            }
            $ret = true;
        }
        return $ret;
    }

    /** store() for what the visitor is shown (a page, the listing of slice.php) - not when the
     *  render read a value of the visitor's own (switchPageNostore()) */
    public function storeOutput($key, string $content, $str2find, bool $force = false): bool
    {
        return !$this->page_nostore && $this->store($key, $content, $str2find, $force);
    }

    /** special cache function for storing whole page. The whole page should be
     *  cached also with headers and id of item, where to count hit.
     *  When page is stored with storePage(), then you have to use getPage()
     *  counterpart function
     */
    public function storePage($key, Cacheentry $entry, $str2find, $force = false): bool
    {
        // @todo - we can use json_encode, when $entry->$h['encoding']==='utf-8' which is quicker, than serialize
        return $this->storeOutput($key, serialize($entry), $str2find, $force);
    }

    public function getPage($key, $action = 'get'): ?Cacheentry
    {
        $action = (string) $action;
        return self::toEntry($this->get($key, $action), $action);
    }

    /** storePage() for a key without cookies - see storeVaried() */
    public function storeVariedPage(string $key, Cacheentry $entry, CacheStr2find $str2find): bool
    {
        return $this->storeVaried($key, serialize($entry), $str2find);
    }

    /** getPage() for a key without cookies - see getVaried() */
    public function getVariedPage(string $key, string $action = 'get'): ?Cacheentry
    {
        return self::toEntry($this->getVaried($key, $action), $action);
    }

    private static function toEntry(false|string $entry, string $action): ?Cacheentry
    {
        AA::$debug & 2 && AA::$dbg->log("Pagecache->getPage(output): " . ($entry ? 'cached text' : 'not found'), 'Pagecache action:' . $action);
        return $entry ? unserialize($entry, ['allowed_classes' => [Cacheentry::class]]) : null;
    }


    /** Removes the pages with the given keys and their tags.
     *  Tags go first: a page stored between the two DELETEs is then removed by the second one and
     *  at most its tags are left (store() of the key or invalidateOlder() sweeps them); a page
     *  left without tags would outlive every invalidation until CACHE_TTL - accepted only when both
     *  pages DELETEs fail or the request dies between the statements.
     *  Cvarset for 'nohalt': a failed invalidation must not stop the item save.
     * @param string|string[] $keys
     */
    public function invalidateById($keys): void
    {
        // chunks keep the statement under max_allowed_packet
        foreach (array_chunk((array) $keys, 10000) as $chunk) {
            $keystring = implode("','", $chunk);
            if ($keystring !== '') {
                $varset = new Cvarset();
                $varset->doDeleteWhere('pagecache_str2find', "pagecache_id IN ('$keystring')", 'nohalt');
                // the tags are gone, so a page left now would be untagged - one more try (lock wait timeout)
                $varset->doDeleteWhere('pagecache', "id IN ('$keystring')", 'nohalt')
                    || $varset->doDeleteWhere('pagecache', "id IN ('$keystring')", 'nohalt');
            }
        }
    }

    /** Deletes everything stored before $time.
     *
     * @param $time
     * @return string
     */
    public static function invalidateOlder($time): string
    {
        // a page: an invalidation mark has no tags, and with it as the newest old row no old tag would go
        $highest_old_pid = DB_AA::select1('id', 'SELECT `id` FROM `pagecache`', [['`stored`', $time, '<'], self::notAMark()], ['`stored`-']);
        if (!$highest_old_pid) {
            return "time<$time, nothing older";
        }
        $highest_old_id  = DB_AA::select1('id', 'SELECT id FROM pagecache_str2find', [['pagecache_id', $highest_old_pid]], ['id-']);
        if ($highest_old_id) {
            DB_AA::delete_low_priority('pagecache_str2find', [['id',$highest_old_id,'<=']]);
        }
        DB_AA::delete_low_priority('pagecache', [['`stored`', $time, '<']]);
        return "time<$time, id<=$highest_old_id";
    }

    /** Removes the cached pages tagged with $strings (a module id: every page it took part in).
     *  Inside DB_AA::transaction() it waits for the commit: until then nobody else sees the change, so a
     *  page rendered meanwhile would be stored from the old data after the invalidation; and a DELETE
     *  failing here (deadlock) would roll the caller's transaction back unnoticed.
     * @param string | array $strings
     * @param string         $type
     * @param int|null       $stored_before  only entries with pagecache.stored < $stored_before
     *                       (AA\Later\PagecacheDateSweep: pages rendered after an item's publish/expiry
     *                       moment are already correct and must survive)
     * @return int number of cache entries deleted; 0 when it waits for the commit
     */
    public function invalidateFor($strings, $type = 'M', ?int $stored_before = null): int
    {
        $tags = (new CacheStr2find($strings, $type))->getStrings();
        if (!DB_AA::inTransaction()) {
            return $this->invalidateTags($tags, $stored_before);
        }
        foreach ($tags as $tag) {
            // one per tag and bound, however many items of a slice the transaction stores
            DB_AA::afterCommit(fn() => $this->invalidateTags([$tag], $stored_before), "pagecache:$tag:$stored_before");
        }
        return 0;
    }

    /** @param string[] $tags CacheStr2find::getStrings() */
    private function invalidateTags(array $tags, ?int $stored_before): int
    {
        if (!$tags) {
            return 0;
        }
        if ($stored_before !== null) {
            // never touches `content`: s via the str2find(20) prefix index, p via PRIMARY (only the inline `stored`).
            // No mark: the caller leaves the renders in flight time to store before it asks.
            $keys = array_unique(DB_AA::select('pagecache_id', 'SELECT s.pagecache_id FROM pagecache_str2find s JOIN pagecache p ON p.id = s.pagecache_id', [['s.str2find', $tags], ['p.stored', $stored_before, '<']]));
            $this->invalidateById($keys);
            return count($keys);
        }

        $deleted = [];
        for ($pass = 1; ; $pass++) {
            // first - a render that read the old data and stores its page after the SELECT below finds the mark
            $marked = $this->markInvalidated($tags);
            $keys   = array_unique(DB_AA::select('pagecache_id', "SELECT pagecache_id FROM pagecache_str2find", [['str2find', $tags]]));

            // A DELETE below may fail (1213 deadlock) and is not reported: a page left in the cache is a
            // smaller problem than a halted save. It is slow when it deletes many rows.
            $this->invalidateById($keys);
            $deleted += array_flip($keys);

            // A render that began while the delete ran may have read a part not deleted yet, and the
            // mark refuses its page only for a moment (MARK_MARGIN) - after a longer delete mark and look again.
            if (!$keys || (($this->clock() - $marked) <= self::MARK_TRUSTED)) {
                break;
            }
            if ($pass === self::MAX_PASSES) {
                // pages are stored faster than they are deleted - one made of an old part may have stayed
                LogOnce::daily(self::MARK_FAILED_EVENT, 'passes', implode(' ', $tags));
                break;
            }
        }
        return count($deleted);
    }

    /** Writes the time of the invalidation of each tag - what store() compares with the start of its render.
     *  'nohalt': a failed mark must not stop the item save.
     * @return float clock() of the oldest mark the tags have now */
    private function markInvalidated(array $tags): float
    {
        $began = $this->clock();
        foreach ($tags as $tag) {
            if (($began - ($this->marked[$tag] ?? -INF)) < self::MARK_STEP) {
                continue;
            }
            // One statement, so the time is the database's own at the write and a mark never goes back:
            // a process that waited for a lock must not put its older time over a newer mark.
            // Metabase cannot write ON DUPLICATE KEY UPDATE; the values are a hash and a number.
            $stored = time();
            $sql    = "INSERT INTO `pagecache` (`id`, `content`, `stored`, `flag`) VALUES ('" . self::markId($tag) . "', " . self::DB_NOW . ", $stored, " . self::FLAG_INVALIDATED . ')'
                . ' ON DUPLICATE KEY UPDATE `content` = GREATEST(' . self::DB_NOW . ", CAST(`content` AS DECIMAL(20,6))), `stored` = $stored, `flag` = " . self::FLAG_INVALIDATED;
            // one more try, as invalidateById(): the purge of old rows locks the same index
            for ($written = false, $try = 0; !$written && ($try < 2); $try++) {
                $sent    = $this->clock();
                $written = DB_AA::sql($sql, null, 'nohalt') !== false;
            }
            if ($written) {
                $this->marked[$tag] = $sent;
            } else {
                LogOnce::daily(self::MARK_FAILED_EVENT, 'mark', $tag);
            }
        }
        return min($began, ...array_map(fn($tag) => $this->marked[$tag] ?? $began, $tags));
    }

    /** seconds of a clock that never goes back - for the time between two moments of this process */
    protected function clock(): float
    {
        return hrtime(true) / 1e9;
    }

    /** Whether one of the tags was invalidated after this request began (MARK_MARGIN earlier counts too).
     *  The request's start stands for the start of the render, also for a part of it: values read earlier
     *  in the request stay in its memory. A long process (cron) so refuses more than it has to; less only
     *  when it runs longer than the cache time, after which the purge takes the mark. */
    private function invalidatedSince(array $tags): bool
    {
        if (!$tags) {
            return false;
        }
        // the database tells the age of the newest mark, so two durations are compared, not two clocks.
        // A mark of the older form (the tag as content) counts as written in 1970.
        $age = DB_AA::select1('age', 'SELECT ' . self::DB_NOW . ' - MAX(CAST(`content` AS DECIMAL(20,6))) AS age FROM `pagecache`', [['id', array_map(self::markId(...), $tags)]]);
        // The age of the render is by this web server's clock, read after the database's: a slow answer
        // only makes the render look longer. A small step of that clock during the render fits in MARK_MARGIN.
        $began = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? $_SERVER['REQUEST_TIME'] ?? 0);
        return self::refusedByMark(is_numeric($age) ? (float) $age : null, microtime(true) - $began);
    }

    /** @param ?float $mark_age   seconds since the newest invalidation of the page's tags, null = never
     *  @param float  $render_age seconds since the render began */
    public static function refusedByMark(?float $mark_age, float $render_age): bool
    {
        return ($mark_age !== null) && ($mark_age <= max(0.0, $render_age) + self::MARK_MARGIN);
    }

    /** row id of the invalidation mark of $tag */
    public static function markId(string $tag): string
    {
        return get_hash('invalidated', $tag);
    }

    /** DB_AA::makeWhere() condition: the pagecache row is no invalidation mark. A page of an older AA
     *  on the same database has no flag at all. */
    private static function notAMark(): array
    {
        return [null, [[['flag', '', 'ISNULL']], [['flag', self::FLAG_INVALIDATED, '<>']]], 'OR'];
    }

    /** invalidate function
     *  Remove cached information for all rows
     */
    public function invalidate(): void
    {
        DB_AA::delete('pagecache_str2find');
        DB_AA::delete('pagecache');
    }

    /** A debug render of the request carries timings and traces and view.php and others do not have
     *  debug in the key, so it is never stored. The level the request was granted counts, not
     *  AA::$debug: {debug:N} left in a template must not stop the caching of a site.
     *  cache_nostore is set e.g. by {user:xxxx}; $force stores even with ENABLE_PAGE_CACHE off.
     *  Never inside a transaction: the content may come from rows nobody else sees yet, and store()
     *  would look for a later invalidation in the transaction's view of the database.
     */
    public function mayStore(bool $force = false): bool
    {
        return !DB_AA::inTransaction() && !DebugAccess::granted() && ($force || (ENABLE_PAGE_CACHE && !$this->cache_nostore));
    }

    /** the page is not stored in the cache */
    public function switchCacheNostore(): void
    {
        $this->cache_nostore = true;
    }

    /** the page is not stored in the cache, smaller results of its render are */
    public function switchPageNostore(): void
    {
        $this->page_nostore = true;
    }
}
