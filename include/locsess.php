<?php
/**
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
* Foundation, Inc., 59 Temple Place, Suite 330, Boston, MA 02111-1307  USA
*
* @package   Include
* @version   $Id$
* @author    Jiri Hejsek, Honza Malik <honza.malik@ecn.cz>
* @license   http://opensource.org/licenses/gpl-license.php GNU Public License
* @copyright Copyright (C) 1999, 2000 Association for Progressive Communications
* @link      https://www.apc.org/ APC
*
*/



/** This file is included to all scripts, so let's set there the main environment */

// set timezone - just for date() speedup
// date_default_timezone_set(date_default_timezone_get());

use AA\Cache\PageCache;
use AA\IO\DB\DB_AA;
use AA\IO\DB\DB_PDO;
use AA\Util\DebugAccess;
use AA\Util\Langs;
use AA\Util\Txt;

// supress PHP notices
error_reporting(error_reporting() & ~(E_WARNING | E_NOTICE | E_DEPRECATED));

// should be set in config.php
if (!defined('AA_INSTAL_PATH')) {
    $url_components = parse_url(AA_INSTAL_URL);
    define('AA_INSTAL_PATH', $url_components['path']);
}
// now it is not necessary to have this constant in config.php - we count it from a current file path
if (!defined('AA_BASE_PATH')) {
    define('AA_BASE_PATH', substr(__DIR__, 0, -7));
}

/* Change this to match your database. */
require_once __DIR__."/phplib.php";
require_once __DIR__."/../vendor/autoload.php";

// behind a reverse proxy: the visitor's address, host and scheme from the headers of a trusted proxy
\AA\Util\TrustedProxy::applyToRequest();

// record fatals / uncaught exceptions as PHP_FATAL rows in the `log` table (config.php opt-in)
if (defined('AA_LOG_PHP_FATALS') && AA_LOG_PHP_FATALS) {
    \AA\Util\FatalLogger::register();
}

spl_autoload_register(static function ($class_name) {
    $PAIRS = [
        'AA_Auth'            => 'include/locauth.php',
        'AA_Components'      => 'include/statestore.php',
        'AA_Fields'          => 'include/field.class.php',
        'AA\FormArray'       => 'include/widget.class.php',
        'AA_Formatters'      => 'include/widget.class.php',
        'AA_iEditable'       => 'include/statestore.php',
        'AA_Items'           => 'include/item.php',
        'AA_Mailman'         => 'include/mailman.php',
        'AA_Mysqlauth'       => 'include/auth.php',
        'AA_Object'          => 'include/statestore.php',
        'AA_Perm'            => 'include/perm_core.php',
        'AA_Permsystem_Ldap' => 'include/perm_ldap.php',
        'AA_Permsystem_Sql'  => 'include/perm_sql.php',
        'AA_Property'        => 'include/widget.class.php',
        'AA_Poll'            => 'modules/polls/include/poll.class.php',
        'AA_Polls'           => 'modules/polls/include/poll.class.php',
        // the site module includes this itself; code elsewhere that translates an address of a
        // website into its state would otherwise have to include it by path
        'AA_Router'          => 'modules/site/router.class.php',
        'AA_Router_Seo'      => 'modules/site/router.class.php',
        'sitetree'           => 'modules/site/sitetree.php',
        'AA_Serializable'    => 'include/statestore.php',
        'AA_Storable'        => 'include/statestore.php',
        'Datovka'            => 'misc/datovka/datovka.php',
        'FormrowWidget'      => 'include/form.class.php',
        'ConvertCharset'     => 'include/convert_charset.class.php',
        'Files'              => 'include/files.class.php',
        'zids'               => 'include/zids.php'
    ];

    if (isset($PAIRS[$class_name])) {
        require (__DIR__ . '/../' . $PAIRS[$class_name]);
        return;
    }

    $matches = [];
    preg_match('/^aa_([a-z0-9]+)/', strtolower($class_name), $matches);

    // the core name of the class (like "widget" for "AA_Widget_Fld", ...); '' for anything else
    $core = $matches[1] ?? '';

    switch ($core) {
        case 'adminpage':
        case 'debug':
        case 'difftext':
        case 'field':
        case 'form':
//        case 'grabber':
//        case 'hitcounter':
        case 'manager':
        case 'profile':
        case 'request':
        case 'searchbar':
        case 'slice':
        case 'table':
//        case 'toexecute':
        case 'transformation':
        case 'widget':
        case 'view':
            require_once __DIR__. '/'. $core. '.class.php';
            return;
        case 'module':
        case 'modulesettings':
            require_once __DIR__ . '/slice.class.php';
            return;
        case 'adminpageutil':
            require_once __DIR__ . '/adminpage.class.php';
            return;
        case 'response':
        case 'clientauth':
            require_once __DIR__ . '/request.class.php';
            return;
        case 'scroller':
            require_once __DIR__ . '/scroller.php';
            return;
        case 'bookmarks':
            require_once __DIR__ . '/searchbar.class.php';
            return;
        case 'views':
            require_once __DIR__ . '/view.class.php';
            return;
        case 'plannedtask':
            require_once __DIR__. '/../src/AA_Plannedtask.php';
            return;
        case 'trees':
        case 'supertree':
            require_once __DIR__ . '/tree.class.php';
            return;
        case 'array':
            require_once __DIR__ . '/table.class.php';
            return;
        case 'validate':
            require_once __DIR__ . '/validate.php';
            return;
        case 'exportsetings':
            require_once __DIR__ . '/exporter.class.php';
            return;
        case 'formrow':
            require_once __DIR__ . '/form.class.php';
            return;
        case 'file':
        case 'directory':
            require_once __DIR__ . '/files.class.php';
            return;
      }

    $CUSTOM_INC_FILES = [
        'AA_Responder'    => 'responder.php'
    ];

    if (defined('AA_CUSTOM_DIR')) {
        foreach ($CUSTOM_INC_FILES as $inc_def => $inc_file) {
            // optional - an install may set AA_CUSTOM_DIR only for other custom files
            if (str_starts_with($class_name, $inc_def) && is_file($inc_path = __DIR__. '/custom/'. AA_CUSTOM_DIR. '/'. $inc_file)) {
                include_once($inc_path);
            }
        }
    }
});

class AA_Debug {
    protected array $_starttime = [];
    protected array $_duration   = [];
    protected array $_tracestack = [];
    /** @var array [<level>, <function>, <fnc_param>, <fnc_param_len>, <time_start>, <time_end>, <output>, <output_len>] */
    protected array $_calls      = [];
    protected array $_repeated   = [];

    function __construct() {
        $this->_starttime = ['main' => microtime(true)];
    }

    // we return true, just to be able to write:
    //   AA::$debug&2 && AA::$dbg->info("OK") && exit;
    function log(...$v): bool { $this->tracepoint('log', $v[0]); $this->_do('log',     $v); return true;}
    function info(...$v): bool { $this->tracepoint('info', $v[0]); $this->_do('info',    $v); return true;}
    function warn(...$v): bool { $this->tracepoint('warn', $v[0]); $this->_do('warn',    $v); return true;}
    function error(...$v): bool { $this->tracepoint('error', $v[0]); $this->_do('error',   $v); return true;}

    function group(...$v): bool {
        $group = array_shift($v);
        $this->_starttime[$group] = microtime(true);
        $this->_groupstart($group);
        $this->_do('log', $v);
        return true;
    }

    function groupend(...$v): bool {
        $group = array_shift($v);
        $this->_do('log', $v);
        $this->_logtime($group);
        //$this->duration($group,microtime(true) - $this->_starttime[$group]);
        $this->_groupend($group);
        return true;
    }

    function tracestart($func, $text=''): void
    {
        if ($func==='Query') {
            $this->_check_repeated($text);
        }
        $this->_calls[]      = [count($this->_tracestack), $func, $this->shorten_message($text), strlen($text),microtime(true)];
        $this->_tracestack[] = count($this->_calls)-1;
    }

    function traceend(string $func, string $text=''): void
    {
        $time = microtime(true);
        $indx = array_pop($this->_tracestack);
        $this->_calls[$indx][] = $time;
        $this->_calls[$indx][] = substr($text,0,20);
        $this->_calls[$indx][] = strlen($text);

        if (!is_array($this->_duration[$func])) {
            $this->_duration[$func] = [];
        }
        $this->_duration[$func][] = $time-$this->_calls[$indx][4];
    }

    function tracepoint($func, $text=''): void
    {
        $text = IsStringable($text) ? (string)$text : print_r($text, true);
        $this->_calls[]      = [count($this->_tracestack), $func, $this->shorten_message($text), strlen($text),microtime(true), microtime(true),'',0];
    }

    function basic_stat(): string {
        global $spareDBs;
        $ret = '<table class=aa-stat>';

        $mem_usage = sprintf('%.3g',(memory_get_usage() / (1024*1024)));
        $mem_peak  = sprintf('%.3g',(memory_get_peak_usage() / (1024*1024)));

        $ret .= '<tr><th>Page generation time</th><td>'. sprintf('%.3g',timestartdiff()).'</td></tr>';
        $ret .= "<tr><th>Memory usage (actual)</th><td>$mem_usage MiB</td></tr>";
        $ret .= "<tr><th>Memory usage (peak)</th><td>$mem_peak MiB</td></tr>";
        $ret .= '<tr><th>Dababase instances</th><td>'. DB_PDO::$_instances_no.' ('. DB_AA::getDbType() .')</td></tr>';
        $ret .= '<tr><th>(spareDBs)</th><td>'. count($spareDBs).'</td></tr>';
        return $ret.'</table>';
    }

    function duration_stat(): string {
        $ret = '
<style>
    table.aa-stat {
      width: 100%;
      margin-top: 1rem;
      border-collapse: collapse; 
      border: 1px solid #888; 
      th, td { padding: 6px 4px 2px; }
      th { background-color: #ddd; }
      td { background-color: #fff; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 50vw; }
      td.num { text-align: right; }
      td.aa-dbgtoggle { display: flex; justify-content: space-between; }
      .aa-line { position: absolute; top: 0; transform: translateY(-50%); height: 4px;}
   }
</style>';

        $row    = [];
        $sumsum = 0;
        $i = 0;
        foreach($this->_duration as $func => $times) {
            $sumsum += ($sum = 1000*array_sum($times));
            $row['a'.sprintf('%f',$sum/100000.0).'-'.$func. ++$i] .= '<tr><td>'.safe($func).'</td><td class=num>'.count($times).'</td><td class=num>'.sprintf('%.4f',$sum/count($times)).'</td><td class=num>'.sprintf('%.4f',$sum).'</td><td class=num>'.sprintf('%.4f',1000*max($times)).'</td><td class=num>'.sprintf('%.4f',1000*min($times)).'</td></tr>';
        }
        krsort($row);
        $ret .= '<table class="aa-stat sortable"><thead><tr><th>function</th><th data-sort=integer>called</th><th data-sort=float>avg</th><th data-sort=float>sum</th><th data-sort=float>max</th><th data-sort=float>min</th></tr></thead><tbody>'.implode('',$row).'</tbody><tfoot><tr><th data-sort=float>Sum</th><th></th><th></th><th>'.$sumsum.'</th><th></th><th></th></tr></tfoot></table>';


        // repeated queries;
        $row    = [];
        $i = 0;
        foreach($this->_repeated as $query => $times) {
            if ($times>1) {
                $row['a' . sprintf('%.09d', $times). ++$i] = '<tr><td class=num>' . safe($times) . '</td><td>' . safe($query) . '</td></tr>';
            }
        }
        if ($row) {
            krsort($row);
            $ret .= '<table class="aa-stat sortable"><tr><th data-sort=integer>used x times</th><th>query</th></tr>' . implode('', $row) . '<tr></table>';
        }

        // longest queries;
        $row    = [];
        $i = 0;
        foreach($this->_calls as $call) {
            if ($call[1]==="Query") {
                $time = sprintf("%.4f", (1000*($call[4]-$_SERVER['REQUEST_TIME_FLOAT'])));
                $row['a' . sprintf('%012.5f',($call[5]-$call[4])*1000.0). ++$i] = '<tr><td class=num>'.$i.'</td><td class=num>'.$time. '</td><td class=num>'.sprintf('%.4f',($call[5]-$call[4])*1000.0) . '</td><td>' . safe($call[2]) . '</td><td class=num>' . safe($call[6]) . '</td></tr>';
            }
        }
        if ($row) {
            krsort($row);
            $ret .= '<table class="aa-stat sortable"><tr><th data-sort=integer>#</th><th data-sort=float>time</th><th data-sort=float>duration</th><th>query</th><th data-sort=integer>out</th></tr>' . implode('', $row) . '<tr></table>';
        }

        $ret .= '<table class="aa-stat sortable"><tr><th data-sort=float>time</th><th data-sort=float>duration</th><th>function</th><th>in</th><th data-sort=integer>out</th></tr>';

        $global_start = $this->_calls[0][4];
        $global_end   = $this->_calls[count($this->_calls)-1][5];
        $global_dur   = $global_end - $global_start;

        // get max of $this->_calls[0][1] (level)
        $max_level = 1;
        if ($this->_calls) {
            $max_level = max(array_column($this->_calls, 0)) ?: 1;
        }

        foreach($this->_calls as $key => $call) {
            $tr_style = 'position: relative;';
            $level = $call[0];
            $next_level = array_key_exists($key+1,$this->_calls) ? $this->_calls[$key+1][0] : 0;
            $style = $level>0 ? " style=\"display: none; $tr_style\"" : " style=\"$tr_style\"";
            $time = sprintf("%.4f", (1000*($call[4]-$_SERVER['REQUEST_TIME_FLOAT'])));
            $dur  = ($call[5]-$call[4]);
            $color = '#0080'. str_pad(dechex((255 * $level / $max_level) % 256), 2, '0', STR_PAD_LEFT);
            $rel_start = round(100*($call[4]-$global_start)/$global_dur,2);
            $rel_dur   = round(100*($dur)/$global_dur,2);
            $func    = str_repeat('.&nbsp;',$level).safe($call[1]);
            $dur = sprintf("%.4f", 1000*$dur);
            $expand = ($next_level>$level) ? '<button type=button onclick="AA_DbgToggleRows(this)">'.($level>0 ? '-':'+').'</button>' : '';
            $linediv = "<div class=aa-line style=\"left: $rel_start%; width: $rel_dur%; background-color: $color\"></div>";
            $ret .= "<tr title=\"{$func} ($dur)\" class=l".str_repeat('_', $level). $style."><td class=num>{$linediv}{$time}</td><td class=num>$dur</td><td class=aa-dbgtoggle>$func{$expand}</td><td>".safe($call[2]).( ($call[3]>200 && !AA::$debug&128) ? '..+'.($call[3]-200) :'' ).'</td><td>'.safe($call[6]).($call[7]>20? '..+'.($call[7]-20) :'' ).'</td></tr>';
        }
        $ret .= '</table>';

        $ret .= <<<EOF
                  <script>
                    function AA_DbgToggleRows(button) {
                        let isVisible = (button.textContent === '-');
                        let nextRows = button.parentNode.parentNode.nextElementSibling;
                        while (nextRows && nextRows.className.startsWith(button.closest('tr').getAttribute('class')+'_')) {
                            nextRows.style.display = isVisible ? 'none' : '';
                            nextRows = nextRows.nextElementSibling;
                        }
                        button.textContent = isVisible ? '+' : '-';
                    }
                    // document.querySelectorAll("tr[class^='l_'] button").forEach(function(el) { el.click(); });
                  </script>
                EOF;

        $ret .= AA::Contentcache()->duration_stat();
        $ret .= StrExp('sortable');

        return $ret;
    }

    /** internal function to shorten log messages for debug output based on AA::$debug level */
    protected function shorten_message(string $txt): string
    {
        if (!(AA::$debug & 128)) {
            $txt = Txt::shorten($txt, 200);
        }
        if (AA::$debug&256) {
            $txt .= "\n<br>".AA_Log::backtrack();
            $txt .= "\n<br>DBs ".DB_PDO::$_instances_no;
        }
        return $txt;
    }

    function _check_repeated($txt): void
    {
        ++$this->_repeated[$txt];
    }

    function _do($func, $params): void
    {
        $time = microtime(true) - $this->_starttime['main'];
        echo "<small><em>$time</em></small><br>\n";

        foreach ($params as $a) {
            if (false && (is_object($a) && is_callable([$a,"__toString"]))) {
                print $a;
            } else {
                print_r($a);
            }
            echo "<br>\n";
        }
    }

    function _groupstart($group): void
    {
        echo "\n<div style='border: 1px #AAA solid; margin: 6px 1px 6px 12px'>";
        $this->_do('log', [$group]);
    }

    function _groupend($group): void
    {
        echo "\n</div>";
    }

    function _logtime($group): void
    {
        $time = microtime(true) - $this->_starttime[$group];
        $this->_do(($time > 1.0) ? 'warn' : 'log', ["$group time: $time"]);
    }
}

/** Page level (global) variables you can count with */
class AA {
    /** @var AA_Debug $dbg  */
    public  static $dbg;
    public  static $debug;
    /** @var  AA_Perm $perm */
    public  static $perm;
    public  static $site_id;
    public  static $slice_id;            // optional - filled by slice.php, or by view.php when site_id is not available (so it is used as allpage main module to find {_:alias} aliases)
                                         //             or for Saver to pass validator the current slice of added item for slice unique
    public  static $encoding;            // inner module's/slice's encoding (utf-8, ...)
    public  static $lang;                // two letters small caps - cz / es / en / ...
    public  static $langnum;             // array of preferred language numbers - > 10000000
    public  static $headers = [];        // [type=>xml|html,status=>404,encoding=>utf-8|windows-1250|...] - sent headers
    public  static $module_id;           // for admin pages - replace of older $slice_id
    /** @var  AA_Stringexpander $stringexpander */
    private static $stringexpander = null;
    /** @var  AA_Contentcache $contentcache */
    private static $contentcache   = null;
    /** @var  PageCache $pagecache */
    private static $pagecache      = null;
    /** @var  AA_Metabase $metabase */
    private static $metabase       = null;

    public static function getHeaders(): array {
        $ret = [];
        $ret['type'] = 'Content-Type: '. (AA::$headers['type'] ?: 'text/html') .'; charset='.(AA::$headers['encoding'] ?: AA::$encoding ?: Langs::getCharset());
        if (isset(AA::$headers['status'])) {
            $ret['status'] = AA::$headers['status'];
        }
        if (isset(AA::$headers['disposition'])) {
            $ret['disposition'] = 'Content-Disposition: '.AA::$headers['disposition'];
        }
        foreach (['CSP','CSP-RO','RT','NEL','XSS','XCTO','RP','CORS','CORSH','XFO'] as $possibleheader) {  // @todo CORS
            if (isset(AA::$headers[$possibleheader])) {
                $ret[$possibleheader] = AA::$headers[$possibleheader];
            }
        }
        if (isset(AA::$headers['frame-ancestors'])) {
            $ret['CSP'] = self::withFrameAncestors($ret['CSP'] ?? '', AA::$headers['frame-ancestors']);
        }
        return $ret;
    }

    /** The CSP header with frame-ancestors set to $sources in each of its policies (a comma parts them).
     *  Within the one header: a second one of the name would replace the template's, and a browser takes
     *  the first frame-ancestors of a policy and, once there is one, ignores X-Frame-Options. A policy
     *  of the template that lets no frame in at all ('none') keeps it. */
    private static function withFrameAncestors(string $header, string $sources): string {
        $space    = " \t\n\f\r";   // the white space of CSP, \f included
        $policies = [];
        foreach (explode(',', ($header === '') ? '' : substr($header, strlen('Content-Security-Policy:'))) as $policy) {
            $directives = [];
            $first      = null;   // the frame-ancestors the browser takes
            foreach (explode(';', $policy) as $directive) {
                $words = preg_split("/[$space]+/", trim($directive, $space), -1, PREG_SPLIT_NO_EMPTY);
                if (!$words) {
                    continue;
                }
                if (strcasecmp($words[0], 'frame-ancestors') === 0) {
                    $first ??= strtolower(implode(' ', array_slice($words, 1)));
                } else {
                    $directives[] = implode(' ', $words);
                }
            }
            if ($directives || !is_null($first) || !$policies) {
                $directives[] = 'frame-ancestors ' . (($first === "'none'") ? "'none'" : $sources);
                $policies[]   = implode('; ', $directives);
            }
        }
        return 'Content-Security-Policy: ' . implode(', ', $policies);
    }

    /** @usage AA::setEncoding($module->getCharset());
     */
    static function setEncoding($encoding): void
    {
        AA::$encoding = $encoding;
        mb_internal_encoding(Langs::isUTF($encoding) ? 'UTF-8' : '8bit');
    }


    /** @usage AA::Un();
     *  @return  AA_Stringexpander
     */
    static function Stringexpander(): AA_Stringexpander {
        return AA::$stringexpander ?: (AA::$stringexpander = new AA_Stringexpander());
    }

    /** shortcut for AA::Un()
     *  @usage AA::Un($text);
     */
    static function Un($text, $remove='', $item=null, $dequote=true, $itemview=null ): string  {
        return AA::Stringexpander()->unalias($text, $remove, $item, $dequote, $itemview);
    }

    /** @usage AA::Contentcache()->set();
     *  @return  AA_Contentcache
     */
    static function Contentcache(): AA_Contentcache {
        return AA::$contentcache ?: (AA::$contentcache = new AA_Contentcache());
    }

    /** @usage AA::Pagecache()->invalidateFor();
     *  @return  Pagecache
     */
    static function Pagecache(): PageCache {
        return AA::$pagecache ?: (AA::$pagecache = new PageCache(CACHE_TTL));
    }

    /** @usage AA::Metabase()->doInsert('log', ['time'=>time(),'user'=>$uid, 'type'=>$event, 'selector'=>$selector, 'params'=>$params]);
     *  @return  AA_Metabase
     */
    static function Metabase(): AA_Metabase {
        return AA::$metabase ?: (AA::$metabase = AA_Metabase::singleton());
    }

    /** @usage AA::Session()->register("tview");
     *  @deprecated 
     *  @return  AA_Session
     */
    static function Session(): AA_Session
    {
        return $GLOBALS['sess'];
        //return AA::$session ?: (AA::$session = ($GLOBALS['sess'] ?: new AA_Session));
    }

    // typically called as AA::sendHeaders(AA::getHeaders());
    static function sendHeaders(array $headers): void
    {
        foreach ($headers as $header) { header($header); }
    }

    /** send all security headers for AA Admin pages */
    public static function sendAdminHeaders($lang=null): void
    {
        self::setEncoding(Langs::getCharset($lang));

        $headers = self::getHeaders();
        // fix for Chrome 57 which do not allow to send HTML in POST request sometimes (ERR_BLOCKED_BY_XSS_AUDITOR) - HM 2017-04-24
        // $headers['XSS']  = 'X-XSS-Protection: 0';  // modern browsers do not use it - it is deprecated - HM 2025-04

        // Clickjacking protection
        $headers['XFO']  = 'X-Frame-Options: SAMEORIGIN';
        // MIME-sniffing protection
        $headers['XCTO'] = 'X-Content-Type-Options: nosniff';
        // Privacy-friendly referrer info
        $headers['RP']   = 'Referrer-Policy: strict-origin-when-cross-origin';

        // Recommended but not tested, yet. HM 2025-04
        // // Strict HTTPS - ( added by server itself in our case - HM 2025-04 )
        // header('Strict-Transport-Security: max-age=63072000; includeSubDomains; preload');
        // // XSS & resource loading policy
        // header("Content-Security-Policy: default-src 'self'; script-src 'self'; object-src 'none'; frame-ancestors 'self'");
        // // Limit browser APIs
        // header("Permissions-Policy: geolocation=(), microphone=(), camera=()");
        // // Context isolation to protect against cross-origin attacks
        // header('Cross-Origin-Opener-Policy: same-origin');
        // header('Cross-Origin-Resource-Policy: same-origin');

        self::sendHeaders($headers);
    }

}

// aa_debug is the Set Debug ON switch of the admin menu; a superadmin gets the level later, in pageOpen()
AA::$debug = DebugAccess::fromRequest($_REQUEST['debug'] ?? null, $_COOKIE['aa_debug'] ?? null, DebugAccess::givenKey($_SERVER), DebugAccess::configuredKey());
AA::$dbg   = new AA_Debug_Console();   // AA_Debug_Firephp removed 2026-09-07 (never shipped, AA::$debug is int so the 'f' branch was unreachable)

// This pair of functions remove the guessing about which of $db $db2
// to use
// Usage: $db = getDB(); ..do stuff with sql ... freeDB($db)
//
$spareDBs     = [];
/** getDB function
 *
 */
function getDB() {
    global $spareDBs;
    // inside DB_AA::transaction() everything must run on the handle owning it
    if ($tx_db = DB_AA::transactionDb()) {
        return $tx_db;
    }
    if (!($db = array_pop($spareDBs))) {
        $db = new DB_PDO(dbConnectionParams());
    }
    return $db;
}

/** DB_PDO connection settings of the AA database (config.php) */
function dbConnectionParams(): array
{
    $type = DB_TYPE;
    //$type = ($_GET['mysqli']==1) ? 'db_mysgl': 'db_pdo:mysql'; //DB_TYPE; // : 'db_pdo:mysql';,
    //$type = ($_GET['mysqli']==1) ? 'db_mysgl': DB_TYPE;        //DB_TYPE; // : 'db_pdo:mysql';
    return [
        'type'          => $type,
        'host'          => DB_HOST,
        'database'      => DB_NAME,
        'user'          => DB_USER,
        'password'      => DB_PASSWORD,
        'charset'       => (defined('DB_CHARACTER_SET') && DB_CHARACTER_SET) ? DB_CHARACTER_SET : '',
        'collation'     => (defined('DB_COLLATION_CONNECTION') && DB_COLLATION_CONNECTION && DB_COLLATION_CONNECTION !== 'latin1') ? DB_COLLATION_CONNECTION : '',   // for some old AAs there was latin1, which is not valid in PDO - use latin1_swedish_ci or we take the default
        'persistent'    => (defined('AA_USE_NON_PERSISTENT_CONNECT') && AA_USE_NON_PERSISTENT_CONNECT) ? false : true
    ];
}

/** store the db to db storage and disallow to use it further
 * @param $db
 */
function freeDB(&$db): void
{
    if (!DB_AA::releaseTransactionDb($db)) {   // the transaction's handle stays pinned
        $GLOBALS['spareDBs'][] = $db;
    }
    $db = null;  // quite important - otherwise you can use it again and when needed second db, we getDB return the same on (stored as $spareDBs) - (aafinder fields search)
}

/** @deprecated GetTable2Array function
 *  function converts table from SQL query to array
 * @param $SQL
 * @param $key - return array's key - 'NoCoLuMn' | '' | 'aa_first' | <database_column> | 'unpack:<database_column>'
 * @param $values - return array's val - 'aa_all' |
 *                                 'aa_mark' |
 *                                 'aa_fields' |
 *                                 <database_column> |
 *                                 'unpack:<database_column>' |
 *                                 true
 * @return array|bool|string|null  null: 'aa_first' of a NULL column (MIN() of an empty table)
 */
function GetTable2Array($SQL, $key="id", $values='aa_all'): bool|array|string|null
{
    $db = getDB();
    $db->query($SQL);

    while ($db->next_record()) {
        if ($values === 'aa_all') {
            $val = $db->record();
        } elseif ($values === 'aa_mark') {
            $val = true;
        } elseif (str_starts_with($values, 'unpack:')) {
            $val = unpack_id($db->f(substr($values,7)));
        } elseif (is_string($values) && array_key_exists( $values, $db->record() )) {
            $val = $db->record($values);
        } else {  // true or 'aa_fields'
            $val = $db->record();
            // $val = DBFields($db);  // I changed the mysql_fetch_array($this->Query_ID, MYSQL_ASSOC) in db_mysql by adding MYSQL_ASSOC, so DBFields is no longer needed
        }

        if ($key === 'aa_first') {
            freeDB($db);
            return $val;
        }

        if ($key === "NoCoLuMn" || !$key) {
            $arr[] = $val;
        } elseif (str_starts_with($key, 'unpack:')) {
            $arr[unpack_id($db->f(substr($key,7)))] = $val;
        } else {
            $arr[$db->f($key)] = $val;
        }
    }
    freeDB($db);
    return $arr ?? false;
}

function AuthGetUid(): string {
    /** @var $auth AA_Auth */
    global $auth;
    return is_object($auth) ? $auth->getUid() : '';
}

function AuthGetUname(): string {
    /** @var $auth AA_Auth */
    global $auth;
    return is_object($auth) ? $auth->getUname() : '';
}

/** the user logged in a moment ago - AA_Auth::isFresh() */
function AuthIsFresh(): bool {
    global $auth;
    return ($auth instanceof AA_Auth) && $auth->isFresh();
}

class AA_Session extends Session
{
    private const AA_FORM_TOKEN_LIFETIME = 172800; // 2 days = 2*24*60*60 seconds =  172800 seconds
    /** what every visit leaves in a session: the login ("nobody"), the rights cached for it, the form tokens (spent or not) */
    private const KEEPS_NOTHING = ['auth', 'perm_cache_v', 'permission_uid', 'permission_to', 'r_superuser', 'r_tokens'];

    function __construct()
    {
        $this->lifetime = defined('AA_LOGIN_TIMEOUT') ? constant('AA_LOGIN_TIMEOUT') : 1440;   // day
        parent::__construct();
        // in AA_Session we also start it
        $this->start();
        $this->dropUnmarkedPermissionCache();
    }

    /** Older AA let a request variable overwrite the permission cache kept in the session (r_superuser,
     *  permission_to), and a session keeps it for as long as it is used. A session without the mark gets
     *  the cache rebuilt from the database once (AA_Perm::cache() on the next permission check).
     */
    private function dropUnmarkedPermissionCache(): void
    {
        if (!is_array($_SESSION ?? null) || (($_SESSION['perm_cache_v'] ?? 0) === 2)) {
            return;
        }
        self::dropPermissionCache();
        $_SESSION['perm_cache_v'] = 2;
    }

    /** the next permission check rebuilds the cache from the database (AA_Perm::cache(), which keeps it in
     *  the session) */
    public static function dropPermissionCache(): void
    {
        if (!is_array($_SESSION ?? null)) {
            return;
        }
        foreach (['permission_uid', 'permission_to', 'r_superuser'] as $key) {
            if (array_key_exists($key, $_SESSION)) {   // start() copied it into the global
                unset($_SESSION[$key]);
                $GLOBALS[$key] = null;
            }
        }
    }

    /** Token store for AA forms - to avoid CSRF attacks
     *  Call AA_Session::tokenStoreSet() to set new token
     *
     * @todo move tokenStore to its class
     */
    public static function tokenStoreSet(string $token): void
    {
        self::ensureStarted();
        self::tokenStoreClean();
        $_SESSION['r_tokens'][$token] = time();
    }

    public static function tokenStoreCheck(string $token): bool
    {
        self::tokenStoreClean();
        if (array_key_exists($token, $_SESSION['r_tokens'])) { // valid token
            unset($_SESSION['r_tokens'][$token]);
            session_write_close();
            return true;
        }
        return false;
    }

    private static function tokenStoreClean(): void
    {
        $_SESSION['r_tokens'] = self::liveTokens($_SESSION['r_tokens'] ?? null, time());
    }

    /** the tokens a form may still come back with (token => time it was issued) */
    private static function liveTokens(mixed $tokens, int $now): array
    {
        return !is_array($tokens) ? [] : array_filter($tokens, static fn($t) => $t > $now - self::AA_FORM_TOKEN_LIFETIME);
    }

    /** The session of a visitor who is not logged in and has no form token waiting keeps nothing and
     *  pageOpenVisitor() ends it. Only the keys of KEEPS_NOTHING count as nothing: any other one (a
     *  widget's connector, a passkey challenge, the state of slice.php or of an admin page) keeps the session.
     *  @param array<string, mixed> $session $_SESSION
     *  @param string               $uid     AuthGetUid() after the login was checked
     */
    public static function keepsNothing(array $session, string $uid, int $now): bool
    {
        return in_array($uid, ['', 'nobody'], true)
            && !array_diff_key($session, array_flip(self::KEEPS_NOTHING))
            && !self::liveTokens($session['r_tokens'] ?? null, $now);
    }

    /** Ends the session: its data are removed and this answer does not set its cookie - neither the
     *  renewal nor a new id - so the cookie in the browser runs out by itself (AA_LOGIN_TIMEOUT, a day
     *  by default).
     *  The cookie is not deleted there: a parallel request of the visitor may just be getting a new
     *  session (a form token, a login), and a delete arriving after it would take that one away.
     */
    public function forget(): void
    {
        session_destroy();
        $_SESSION = [];
        unset($_COOKIE[$this->name]);   // the rest of the request sees a visitor without a session
        $others = self::cookiesExcept(headers_list(), $this->name);
        header_remove('Set-Cookie');
        foreach ($others as $line) {
            header($line, false);
        }
    }

    /** @param  string[] $headers header lines of the answer (headers_list())
     *  @return string[] its Set-Cookie lines which set another cookie than $name
     */
    public static function cookiesExcept(array $headers, string $name): array
    {
        return array_values(preg_grep('~^Set-Cookie\s*:\s*+(?!' . preg_quote($name, '~') . '=)~i', $headers));
    }

    /** pageOpenVisitor(): the browser sent the session cookie. On a page that logs visitors in ($login) not
     *  when the request brings a name to log in with - the page takes that login itself, later (the site
     *  module in its router)
     */
    public static function visitorHasOne(array $cookie, array $get, array $post, bool $login): bool
    {
        $id = $cookie['AA_Session'] ?? '';
        return is_string($id) && ($id !== '') && !($login && (isset($get['username']) || isset($post['username'])));
    }

    /** Runs $request - a request to this server which carries the visitor's session cookie - with the
     *  session unlocked. PHP locks an open session, so the page asked for would wait for this request
     *  until it gives up ({include:/a/local/page} of a logged-in visitor took 10 s and failed).
     *  The session is saved before and opened again after, so what the page writes later is kept as
     *  before. Not when the body has begun: the session could not be opened again, so it stays locked.
     *
     * @template T
     * @param callable(): T $request
     * @return T
     */
    public static function unlocked(callable $request): mixed
    {
        global $sess;

        if (!($sess instanceof self) || (session_status() !== PHP_SESSION_ACTIVE) || headers_sent()) {
            return $request();
        }
        // the session keeps the login as an object - the page goes on with the one it has, not with a copy read back
        $auth = (is_object($_SESSION['auth'] ?? null) && ($_SESSION['auth'] === ($GLOBALS['auth'] ?? null))) ? $_SESSION['auth'] : null;
        session_write_close();
        try {
            return $request();
        } finally {
            // start() sent the cookie and the caching headers: a second cookie would be one without the lifetime
            if (session_start(['use_cookies' => 0, 'cache_limiter' => ''] + $sess->session_setup()) && $auth) {
                $_SESSION['auth'] = $auth;
            }
        }
    }

    /** Opens the session on the first write - public pages do not open it for anonymous visitors.
     *  Must run before the body is sent (the site module renders the page into a string first).
     *  The page then holds what was written (a form token, a connector id), so it belongs to this
     *  visitor's session and must not be cached - also when the session was open already.
     */
    public static function ensureStarted(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            pageOpen('nobody');   // with the cookie of a logged-in user the login is checked, as on any page
        }
        AA::Pagecache()->switchCacheNostore();
    }
}

/** Admin pages are never addressed with a path after the script (admin/index.php/x/y), yet PHP_SELF
 *  holds that path and the pages build links and form actions from it - keep just the script there.
 *  The same for DOCUMENT_URI, which nginx fills with the whole path; the page of an SSI include keeps it.
 */
function NormalizePhpSelf(): void
{
    $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
    foreach (['PHP_SELF', 'DOCUMENT_URI'] as $key) {
        if (($script !== '') && str_starts_with((string) ($_SERVER[$key] ?? ''), $script)) {
            $_SERVER[$key] = $script;
        }
    }
}

function pageOpen($type = ''): void
{
    global $sess;

    $sess = new AA_Session;

    if ($type !== 'noauth') {
        authStart($type === 'nobody');
    }
}

/** Public pages (site module, view.php): the session only of a visitor who has one - login, form tokens.
 *  The others get no session file and no cookie; AA_Session::ensureStarted() opens one at the first write.
 *  The stored login is checked as on any page, "nobody" is allowed. A session that keeps nothing
 *  (AA_Session::keepsNothing()) is ended: its cookie is renewed with every request, so it would never
 *  end by itself.
 *  @param bool $login false for a page that logs nobody in (Auth::takeNoLogin())
 *  @param bool $close save and close the session at once: it is locked while open, so the visitor's other
 *                     requests wait for this one. $_SESSION stays readable. What the page writes later is
 *                     saved only through AA_Session::ensureStarted(), which opens the session again;
 *                     the rights cached by AA_Perm::cache() are not - they are read again next time
 */
function pageOpenVisitor(bool $login = true, bool $close = false): void
{
    global $sess, $auth;

    if (!$login) {
        Auth::takeNoLogin();
    }
    if (!AA_Session::visitorHasOne($_COOKIE, $_GET, $_POST, $login)) {
        return;
    }
    pageOpen('nobody');
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    if (AA_Session::keepsNothing($_SESSION, AuthGetUid(), time())) {
        $sess->forget();
        $sess = $auth = null;   // the visitor goes on as one without a session
    } elseif ($close) {
        session_write_close();
    }
}

/** the login of the session; a superadmin gets the ?debug level asked for */
function authStart(bool $nobody): void
{
    global $auth;

    if (!is_object($auth)) {
        $auth = new AA_Auth;
    }
    $auth->set_nobody($nobody);
    $auth->start();
    AA::$debug = DebugAccess::grant((int) AA::$debug, static fn(): bool => !in_array(AuthGetUid(), ['', 'nobody'], true) && IsSuperadmin());
}

/** ?debug of a logged-in superadmin on pages that do not open the login themselves - call it only
 *  there. Only when debug waits for a superadmin and the browser has a session - the page then
 *  depends on the user, so it is not stored for everyone.
 *  $auth may be an object already: pageOpen('noauth') restores it from the session without starting it.
 */
function pageOpenForDebug(): void
{
    global $sess;

    if (!DebugAccess::opensLogin($_COOKIE)) {
        return;
    }
    AA::Pagecache()->switchCacheNostore();
    if (!is_object($sess)) {
        $sess = new AA_Session;
    }
    authStart(true);
}

// Self-healing scheduled-tasks trigger (no-op when OS cron is healthy).
\AA\Later\CronFallback::maybeTrigger();
