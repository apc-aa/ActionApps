<?php

/**
 *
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
 * @package   UserInput
 * @version   $Id$
 * @author    Honza Malik <honza.malik@ecn.cz>
 * @license   http://opensource.org/licenses/gpl-license.php GNU Public License
 * @copyright Copyright (C) 1999, 2000 Association for Progressive Communications
 * @link      https://www.apc.org/ APC
 *
*/

use AA\Security\RequestCharset;
use AA\Security\UrlValue;
use AA\Security\ViewDirect;
use AA\Security\ViewSlices;
use AA\Util\Hitcounter;
use AA\Util\Langs;
use AA\View\ListTop;

require_once __DIR__ . "/mgettext.php";
require_once __DIR__ . "/itemview.php";
require_once __DIR__ . "/searchlib.php";
require_once __DIR__ . "/../modules/links/util.php";
require_once __DIR__ . "/../modules/links/linksearch.php";
// add mlx functions
require_once __DIR__ . "/mlx.php";


/** Class for storing url commands for view (object of this class stores just
 *  one command
 */
class ViewCommand
{
    private string $command;      /** type of the command (like x, c, d, v, ...) */
    private array $parameters;   /** command parameters */

    /**
     *  @param $command    string - the letter indicating the command (x, c, d, v, ...)
     *  @param $parameters string[] of command parameters
     */
    public function __construct(string $command, array $parameters)
    {
        $this->command    = $command;
        $this->parameters = $parameters;
    }

    /** addParameters function
     *
     * @param $parameters
     */
    public function addParameters($parameters): void
    {
        $this->parameters = array_merge($this->parameters, $parameters);
    }

    /** getCommand function
     * @return string
     */
    public function getCommand(): string
    {
        return $this->command;
    }

    /** getParameter function
     *
     * @param  int  $index
     *
     */
    public function getParameter(int $index): ?string
    {
        return $this->parameters[$index];
    }

    /** getParameterArray function
     *
     * @param  int  $offset
     *
     * @return string[]
     */
    public function getParameterArray(int $offset = 0): array
    {
        return array_slice($this->parameters, $offset);
    }
}

/** Class for storing set of url commands for view  */
class AA_View_Commands
{
    /** @var ViewCommand[] */
    private array $commands = [];     /** array of objects of ViewCommand class */

    /** AA_View_Commands function
     *  constructor - calls parseCommand()
     * @param $cmd
     * @param $als
     */
    public function __construct($cmd, $als = false)
    {
        $this->parseCommand($cmd, $als);
    }

    /** get function
     *  @return ViewCommand command given by command letter (say 'd')
     * @param $command
     */
    public function get($command): ?ViewCommand
    {
        return $this->commands[$command];
    }

    /** count function
     *  @return int number of commands in the set
     */
    public function count(): int
    {
        return count($this->commands);
    }
    /** reset function
     */
    public function reset(): ViewCommand|false
    {
        return reset($this->commands);
    }
    /** next function
     */
    public function next(): ViewCommand|false
    {
        return next($this->commands);
    }
    /** current function
     */
    public function current(): ViewCommand|false
    {
        return current($this->commands);
    }


    /** addCommand function
     *  add new command to the command set
     *
     *  @param $command    string - the letter indicating the command (x, c, d, v, ...)
     *  @param $parameters array of command patameters
     */
    public function addCommand(string $command, array $parameters): void
    {
        // only one command of specific type must be present
        if (isset($this->commands[$command])) {
            // if the command is already set, then the parameters are appended
            $this->commands[$command]->addParameters($parameters);
        } else {
            $this->commands[$command] = new ViewCommand($command, $parameters);
        }
    }

    /** parseCommand function
     * Separates 'cmd' parameters for current view into array.
     *
     * Parameters are separated by '-'. To escape '-' character use '--' (then it
     * is not used as parameter separator. If you use aliases inside cmd[], then
     * the aliases are expanded by this function (depending on als[] alias array)
     * @param string|array $cmd cmd[<vid>] string from url
     * @param array $als array of aliases used to expand inside cmd
     *                   (als[] obviously comes from url, as well)
     */
    public function parseCommand($cmd, $als = false): void
    {

        AA::$debug & 2 && AA::$dbg->log("<br>ParseCommand - cmd:", $cmd);

        // cmd could be array - in this case more commands are passed to view
        // Usage: cmd[89][]=c-1-On&cmd[89][]=c-2-Cars&cmd[89][]=x-89-2233-5244
        // this will display items 2233 and 5244 if passes the conditions
        foreach ((array) $cmd as $cmd_part) {

            // substitute url aliases in cmd
            if (isset($als) && is_array($als)) {
                foreach ($als as $k => $v) {
                    // we are replacing the aliases in the url, so you can write
                    // something like {view.php?vid=12&cmd[]=x-34-CAMPAIGN&als[CAMPAIGN]=42525}
                    // which displays item 42525. als[] could come through url, also.
                    // Be careful with alias names - It is good idea to use longer
                    // aliases (say 8 characters), because you can come into trouble
                    // if you use say als[x], because then all 'x'es are replaced in
                    // cmd including the first x in cmd[]=x-34-..

                    // you can use also _#CAMPAIGN in url:
                    // {view.php?vid=12&cmd[]=x-34-_%23CAMPAIGN&als[CAMPAIGN]=42525}
                    // (%23 is urlencoded #)
                    if (!str_starts_with($k, '_#')) {
                        $cmd_part = str_replace('_#' . $k, $v, $cmd_part);
                    }

                    $cmd_part = str_replace($k, $v, $cmd_part);
                }
            }

            [$command, $params] = explode("-", $cmd_part, 2);
            $command = trim($command);
            $params  = ltrim($params);
            $splited = in_array($command, ['x', 'i', 'o']) ? explode("-", $params) : split_escaped("-", $params, "--");
            $this->addCommand($command, $splited);

            //            $splited = split_escaped("-", $cmd_part, "--");
            //            $this->addCommand($splited[0], array_slice($splited,1));
        }
    }

}


class AA_Showview
{
    protected $_view_param     = [];

    /** @var zids[] the item of an x command and the random item shown - counted once the output is there */
    private array $hits = [];

    /** the parameters come from the URL (AA_View::parseViewParameters() without a query string), so they may
     *  name only the slices and items the request may list; those of templates are trusted */
    private bool $from_request;

    /** this call is the first use of a view marked as probably unused - logged like a view with "Log view usage" */
    private bool $first_use = false;

    /** the views being rendered now - one inside another */
    private static int $rendering = 0;

    /** the outermost of them was asked for by its address (view.php...): the page cache then keeps the output
     *  under the parameters of the view alone, not under the URL as for a page of a site */
    private static bool $by_address = false;

    public function __construct($view_param)
    {
        $this->hits = is_array($view_param['hits'] ?? null) ? $view_param['hits'] : [];
        $this->from_request = ($view_param['from_request'] ?? false) === true;
        unset($view_param['hits'], $view_param['from_request']);
        if ($this->from_request) {
            // the URL gives them as parameters (view.php, jsview.php) or as set[<vid>]=convertfrom-...
            $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
            foreach (['convertfrom', 'convertto'] as $param) {
                if (isset($view_param[$param])) {
                    $view_param[$param] = RequestCharset::fromRequest($view_param[$param], $param, $script);
                }
            }
        }
        $this->_view_param = $view_param;
    }

    /** perform actions on start output */
    protected function outputStart(AA_View $view, float $start_time): void
    {
        AA::$debug & 2 && AA::$dbg->group("view_{$view->getId()}" . '_' . ($start_time));
    }

    protected function outputEnd(AA_View $view, float $start_time, string $warn_msg = ''): void
    {
        if ($warn_msg) {
            AA::$debug && AA::$dbg->warn($warn_msg);
        }
        $vid = $view->getId();
        AA::$debug & 2 && AA::$dbg->groupend("view_$vid" . '_' . ($start_time));
        if ($view->doLog() || $this->first_use) {
            AA_View::logUse($vid, $start_time);
        }
    }

    protected function getListLength(AA_View $view, int $idscount): array
    {
        $listlen           = (int) $this->_view_param["listlen"] ?: (int) $view->f('listlen');
        $to                = (int) $this->_view_param["to"];
        $from              = (int) $this->_view_param["from"];
        $scroller_settings = (int) $view->f('scroller');

        if ($this->_view_param["random"]) {
            $random = (($this->_view_param["random"] == 1) ? 'random' : 'random:' . $this->_view_param["random"]);
        } else {
            $random = 0;
        }

        $page = '';
        if (isset($this->_view_param["page"])) {
            $page = $this->_view_param["page"]; // page could be '2' as well as '2-5' (page 2 of 5)
        } elseif ($scroller_settings === 1 || $scroller_settings === 2) {  // 1 accept xpage, 2 use continuing page
            $page = (string) (int) $GLOBALS['apc_state']['xpage'];
        }

        $list_from = max(0, $from - 1);    // user counts items from 1, we from 0
        $list_to   = max(0, $to - 1);      // user counts items from 1, we from 0

        if ($to > 0) {
            $listlen = max(0, $list_to - $list_from + 1);
        }

        if ($page) {      // split listing to pages
            // Format:  <page>-<number of pages>
            if (str_contains($page, '-')) {
                [$page_n, $no_of_pages] = explode('-', $page, 2);
                $no_of_pages = max(1, (int) $no_of_pages);   // at least one page
                $page_n      = max(0, (int) $page_n - 1);    // count from zero
                // to be last page shorter than others if there is bad number of items
                $list_from = $page_n * floor($idscount / $no_of_pages);
                $listlen   = floor(($idscount * ($page_n + 1)) / $no_of_pages) - floor(($idscount * $page_n) / $no_of_pages);
            } else {
                // second parameter is not specified - take listlen parameter
                // we can also specify both - page and from, which means from the item xy on the page p
                $list_from = max(0, $list_from + $listlen * (max(1, (int) $page) - 1));   // page 0.5 from the URL is (int) 0
            }
        }
        // the site router counts the listings paged by {xpage} (accepted by the view, or passed as
        // page-{xpage}) - when none of them has that page, site.php answers 404. Page 1 always exists.
        $xpage = (int) ($GLOBALS['apc_state']['xpage'] ?? 0);
        // class_exists(): view.php and slice.php take apc_state from the request, without any router
        if (!$random && ($xpage > 1) && ((int) $page === $xpage) && isset($GLOBALS['apc_state']['router']) && class_exists('AA_Router', false)) {
            AA_Router::singleton($GLOBALS['apc_state']['router'])->noteXpageListing(self::hasPage((string) $page, $idscount, (int) $list_from));
        }
        return [$listlen, $random ?: ($list_from ?: 0)];
    }

    /** the listing has the page: "<page>-<number of pages>" splits any count into that many pages,
     *  a plain page starts at $list_from */
    public static function hasPage(string $page, int $idscount, int $list_from): bool
    {
        if (str_contains($page, '-')) {
            [$page_n, $no_of_pages] = explode('-', $page, 2);
            return (int) $page_n <= max(1, (int) $no_of_pages);
        }
        return $idscount > $list_from;
    }

    /** How many first items the listing shows - the query then reads only them, not the ids of every matching
     *  item (tenths of a second on a big slice); 0 = the whole list, $why says why.
     *  @param ?zids $zids the ids the call brought - even none of them is a listing of these ids, not of the slice */
    protected function topLength(AA_View $view, $zids, ?array $sort, bool $mlx, string &$why = ''): int
    {
        $param = $this->_view_param;
        // the view groups by what itemview gets in its format
        $group_by = (string) ($param['group_by'] ?? $view->f('group_by1'));
        $why = match (true) {
            !in_array($view->f('type'), ['list', 'digest', 'rss', 'urls', 'script'], true) => 'view type ' . $view->f('type'),
            $zids !== null                                                => 'the ids of the call',
            // a page "N-M" splits the whole count, the router asks whether the page exists, random picks from all
            isset($param['page']) || in_array((int) $view->f('scroller'), [1, 2], true) => 'pages',
            !empty($param['random'])                                      => 'random items',
            ($group_by !== '') || ((string) $view->f('group_by2') !== '') => 'groups',
            // a group limit counts the items of each group over the whole result
            (bool) array_filter((array) $sort, static fn($s): bool => !empty($s['limit'])) => 'group limit',
            $mlx                                                          => 'MLX slice',
            // the count is needed anyway
            (bool) preg_match('/_#ID_COUNT|\{scroller|\{pager/', implode("\n", [$view->f('before'), $view->f('odd'), $view->f('even'), $view->f('after'), $view->f('row_delimiter'), $view->f('noitem_msg'), $param['noitem'] ?? ''])) => 'the count in the texts of the view',
            default                                                       => '',
        };
        if ($why !== '') {
            return 0;
        }
        // with no page and no random it neither depends on the count nor asks the router
        [$listlen, $list_from] = $this->getListLength($view, 0);
        if ($listlen < 1) {   // negative = n-th group
            $why = "listlen $listlen";
            return 0;
        }
        // the query asks for one row more - a bigger number would not be an int
        if ((int) $listlen >= PHP_INT_MAX - (int) $list_from) {
            $why = 'listlen too long';
            return 0;
        }
        return (int) $list_from + (int) $listlen;
    }

    /** Debug: the whole query too - the top must be its first items; items equal in the order, and all items of
     *  a listing with no or a random order, may come in another order */
    private function checkTop(ListTop $top, int $n, float $top_time, array $slices, $conds, ?array $sort, int $bin): void
    {
        $count = $GLOBALS['QueryIDsCount'] ?? null;
        $start = microtime(true);
        $whole = QueryZids($slices, $conds, $sort, $bin)->longids();
        $GLOBALS['QueryIDsCount'] = $count;   // the listing still counts by its top
        AA::$dbg->log(sprintf('listing top %.4f s, whole list %.4f s (%d items)', $top_time, microtime(true) - $start, count($whole)));

        $top_ids = $top->zids->longids();
        $start   = array_slice($whole, 0, $n);
        if (array_diff($top_ids, $whole) || (count($top_ids) !== count($start))) {
            AA::$dbg->warn('listing top is not in the whole list', $top_ids, $start);
        } elseif ($top_ids !== $start) {
            AA::$dbg->log('listing top differs from the start of the whole list', $top_ids, $start);
        }
    }

    public function getViewOutput(): string
    {
        $start = microtime(true);
        if (self::$rendering++ === 0) {
            self::$by_address = $this->from_request;
        }
        try {
            $ret = $this->viewOutput($start);
        } finally {
            --self::$rendering;
        }
        $this->countHits(false, microtime(true) - $start);
        return $ret;
    }

    /** getViewOutput() reused for the same parameters within the request ({view.php?…}) - the hits count on every call */
    public function getViewOutputCached(): string
    {
        $start = microtime(true);
        $ret   = AA::Contentcache()->get_result([$this, 'getViewOutput']);
        $this->countHits(true, microtime(true) - $start);   // still here only when the output came from the cache
        return $ret;
    }

    private function countHits(bool $cached, float $duration): void
    {
        foreach ($this->hits as $zids) {
            Hitcounter::hit($zids, $cached, false, $duration);
        }
        $this->hits = [];
    }

    /** the text shown when the view finds nothing - noitem given to the view, else the view's own message; both
     *  are templates, except a noitem from the URL, shown as text (AA\Security\UrlValue::template()) */
    protected function noitemMsg(AA_View $view): string
    {
        if (isset($this->_view_param['noitem'])) {
            $noitem = $this->_view_param['noitem'];
            // the log names the view - every view of view.php is the same page
            return $this->from_request ? UrlValue::template('set[' . $view->getId() . ']=noitem-', $noitem) : $noitem;
        }
        return (strlen((string) $view->f('noitem_msg')) > 0)
            ? str_replace('<!--Vacuum-->', '', $view->f('noitem_msg'))
            : ('<div>' . _m('No item found') . '</div>');
    }

    private function viewOutput(float $dbgtime): string
    {
        if (!($view = AA_Views::getView($this->_view_param["vid"]))) {
            return '';
        }
        $vid = $view->getId();

        $this->outputStart($view, $dbgtime);

        $als = $this->_view_param["als"];
        $conds = $this->_view_param["conds"];
        $slices = $this->_view_param["slices"];
        $param_conds = $this->_view_param["param_conds"];
        $param_sort = [];
        if (array_key_exists('sort', $this->_view_param)) {
            $param_sort['sort']        = $this->_view_param['sort'];
        }
        if (array_key_exists('group_by', $this->_view_param)) {
            $param_sort['group_by']    = $this->_view_param['group_by'];
        }
        if (array_key_exists('group_limit', $this->_view_param)) {
            $param_sort['group_limit'] = $this->_view_param['group_limit'];
        }

        $category_id = $this->_view_param['cat'];
        // $item_ids   = $this->_view_param["item_ids"];
        $zids = $this->_view_param["zids"];
        //  $use_short_ids = $this->_view_param["use_short_ids"];

        $selected_item = $this->_view_param["selected"];      // used for boolean (1|0) _#SELECTED

        // alias - =1 for selected item
        // gets view data

        $view_info = $view->getViewInfo();

        if (isset($this->_view_param["page"])) {
            $list_page = (int) $this->_view_param["page"];
        } elseif (in_array((int) $view->f('scroller'), [1,2], true)) {  // 1 accept xpage, 2 use continuing page
            $list_page = (int) $GLOBALS['apc_state']['xpage'];
        } else {
            $list_page = 0;
        }

        if (!$view->isValid()) {
            $this->outputEnd($view, $dbgtime, 'Not valid view (deleted slice/disabled view)');
            return '';
        }

        // the request itself asks for a view that works only inside pages
        if ($this->from_request && ($by = ViewDirect::forbiddenBy($view->isInsideOnly(), unpack_id((string) $view->f('slice_id'))))) {
            ViewDirect::refuse($vid, $by, self::$rendering === 1);   // a banner of a view: only the banner is left out
            $this->outputEnd($view, $dbgtime, 'The view works only inside pages (' . $by[0] . ')');
            return '';
        }

        $this->first_use = $view->takeFirstUse();

        if ($view->isNeverCached()) {
            AA::Pagecache()->switchCacheNostore();
        }

        // Use right language (from slice settings) - languages are used for
        // 'No item found', Next, ... messages
        // Do not load new language if we are in sitemodule - languages are handled
        // there
        if (!isset($GLOBALS['apc_state']['router'])) {
            mgettext_bind($view->getLang(), 'output');
        }
        if (!AA::$langnum) { // for multilingual content (not defined when called from view.php, or cron.php mail, ...)
            AA::$lang    = strtolower(substr($view->getLang(), 0, 2));   // actual language - two letter shortcut cz / es / en
            AA::$langnum = [Langs::getLangName2Num(AA::$lang)];   // array of prefered languages in priority order.
        }

        // also with no banner - the view of an earlier call in the request keeps its banners
        $view->setBannerParam(AA_View::parseBannerParam($this->_view_param['banner'] ?? '', $this->from_request));

        if (($slice_id = $this->_view_param["slice_id"]) && !is_long_id($slice_id)) { // unpacked
            $this->outputEnd($view, $dbgtime, "View parameter slice_id is not slice ID. If you want to use more slices, use parameter slices.");
            return '';
        }
        $refusable = [];
        if ($this->from_request && in_array($view_info['type'], ViewSlices::LISTINGS, true)) {
            // tagged for the cache too - an empty listing must go when the password of a refused slice changes
            $refusable = array_map('strtolower', array_merge($slice_id ? [$slice_id] : [], is_array($slices) ? $slices : []));
            // item listings only; slices and items the request may not list leave an empty listing
            [$slice_id, $slices, $zids] = ViewSlices::forRequest()->narrow($vid, unpack_id($view_info["slice_id"]), (string) ($slice_id ?: ''), is_array($slices) ? $slices : null, ($zids instanceof zids) ? $zids : null);
            if ($zids?->isEmpty()) {
                $GLOBALS['QueryIDsCount'] = 0;   // QueryZids() returns at once for no ids - _#ID_COUNT would show the last listing's count
            }
        }
        $slice_id              = $slice_id ?: unpack_id($view_info["slice_id"]);
        $view_info["slice_id"] = pack_id($slice_id);  // packed,not quoted

        // At this point, view_info["slice_id"] = $slice_id

        // collect used slices for cache invalidation
        AA_Module::mark4cache(array_merge([$slice_id], is_array($slices) ? $slices : [], $refusable));

        if (!AA::$site_id && !AA::$slice_id) {  // it is used as allpage main module to find {_:alias} aliases when called outside of site module
            AA::$slice_id = $slice_id;
        }

        // ---- display content in according to view type ----
        AA::$debug & 2 && AA::$dbg->log("getViewOutput:view_info=", $view_info);

        $ret  = '';
        $type = $view_info['type'];
        if (($show_if = $view->getShowIf()) !== '') {
            if (self::$by_address) {
                // the cache of view.php does not know what the condition asks about (the visitor, other parameters) -
                // also when the view is inside the one asked for
                AA::Pagecache()->switchCacheNostore();
            }
            $context = new AA_Item('', $als);
            $held    = trim($context->unalias($show_if));
            if (($held === '') || IsAlias($held)) {   // the rule of {ifset}
                $ret  = $context->unalias($view->getShowElse());
                $type = '';                           // nothing is listed
            }
        }
        switch ($type) {
            case 'discus':
                // create array of discussion parameters
                $disc = [
                    'ids'         => ($this->_view_param["all_ids"] ? "" : $this->_view_param["ids"]),
                    'item_id'     => $this->_view_param["sh_itm"],
                    'vid'         => $vid,
                    'html_format' => ($view_info['flag'] & DISCUS_HTML_FORMAT),
                    'parent_id'   => $this->_view_param["parent_id"],
                    'disc_ids'    => $this->_view_param["disc_ids"],
                ];
                if (($this->_view_param["disc_type"] === "list") || is_array($this->_view_param["disc_ids"])) {
                    $disc['type'] = "list";
                } elseif ($this->_view_param["add_disc"]) {
                    $disc['type'] = "adddisc";
                } elseif ($this->_view_param["sel_ids"] || $this->_view_param["all_ids"]) {
                    $disc['type'] = "fulltext";
                } else {
                    $disc['type'] = "thread";
                }

                $format = GetDiscussionFormat($view_info);
                // This is probably a bug, I think it should be
                //  $format['slice_id'] = pack_id($slice_id); // packed, not quoted
                //  Re: No, it is not bug - format normaly holds data from slice table,
                //      where id of slice is stored in 'id' column (honzam)

                $format['id'] = pack_id($slice_id);                  // set slice_id because of caching
                // not needed probably - we no longer call get_output_cached here

                // special url parameter disc_url - tell us, where we have to show
                // discussion fulltext (good for discussion search)
                $durl = ($this->_view_param["disc_url"] ?: shtml_url());
                // add state variable, if defined (apc - AA Pointer Cache)
                if ($GLOBALS['apc_state'] && !$GLOBALS['apc_state']['router']) {
                    $durl = con_url($durl, 'apc=' . $GLOBALS['apc_state']['state']);
                }

                $itemview = new itemview($format, new AA_Aliases(new AA_Aliasgenerator_Discussion()), null, "", "", $durl, $disc);
                $ret      = $itemview->get_output("discussion");
                break;

            case 'links':              // links       (module Links)
            case 'categories':         // categories  (module Likns)
            case 'const':              // constants
                if (!$category_id) {
                    $category_id = Links_SliceID2Category($slice_id);             // get default category for the view
                }
                $format    = $view->getViewFormat($selected_item, $this->from_request);
                if (!$conds) {          // conds could be defined via cmd[]=d command
                    $conds = $view->getConds($param_conds);
                }
                $sort      = $view->getSort($param_sort);
                if ($view_info['type'] === 'const') {
                    $zids             = QueryConstantZIDs($view_info['parameter'], $conds, $sort);
                    $content_function = 'GetConstantContent';
                } elseif ($view_info['type'] === 'links' && $category_id) {
                    $cat_path = Links_GetCategoryColumn($category_id, 'path');
                    if ($cat_path) {
                        $zids             = Links_QueryZIDs($cat_path, $conds, $sort, $this->_view_param['show_subcat']);
                        $content_function = 'Links_GetLinkContent';
                    }
                } elseif ($view_info['type'] === 'categories' && $category_id) {
                    $zids             = Links_QueryCatZIDs($category_id, $conds, $sort, $this->_view_param['show_subcat']);
                    $content_function = 'Links_GetCategoryContent';
                }

                $zids ??= new zids();   // links view without a category (no cat parameter, no default category)
                [ $listlen, $list_from ] = $this->getListLength($view, $zids->count());

                $itemview = (new itemview($format, GetAliases4Type($view_info['type'], $als), $zids, $list_from, $listlen))->setContentFunct($content_function);
                $itemview->parameter('category_id', $category_id);
                $itemview->parameter('start_cat', $this->_view_param['start_cat']);

                if (!isset($zids) || $zids->isEmpty()) {
                    $ret = $itemview->unaliasWithScroller($this->noitemMsg($view));   // only when shown - a noitem from the URL may write a log row
                    break;
                }

                $ret = $itemview->get_output();
                break;

            case 'full':  // parameters: zids, als
                $format = $view->getViewFormat($selected_item, $this->from_request);
                AA::$debug & 8 && AA::$dbg->log("view type - full - zids", $zids);
                if (isset($zids) && !$zids->isEmpty() && ($slice = AA_Slice::getModule($slice_id))) {
                    $bins   = AA_BIN_ACTIVE | ($slice->isExpiredContentAllowed() ? AA_BIN_EXPIRED : 0) | ($slice->isPendingContentAllowed() ? AA_BIN_PENDING : 0);
                    $zids  = QueryZids([], '', '', $bins, 0, $zids);
                    AA::$debug & 8 && AA::$dbg->log("view type - full - cleanzids", $zids);
                    if (!$zids->isEmpty()) {
                        //mlx stuff
                        if ($mlxslice = MLXSlice($slice)) {  //mlx stuff, display the item's translation
                            $mlx = ($this->_view_param["mlx"] ?: $this->_view_param["MLX"]);
                            //make sure the lang info doesnt get reused with different view
                            $GLOBALS['mlxView'] = new MLXView($mlx, $mlxslice);
                            $GLOBALS['mlxView']->preQueryZIDs($mlxslice, $conds);
                            $zids3 = new zids($zids->longids());
                            $GLOBALS['mlxView']->postQueryZIDs($zids3, $mlxslice, $slice_id); //.serialize($zids3));
                            $zids->cloneFrom($zids3);
                        }
                        $ret = (new itemview($format, $slice->aliases($als), $zids, 0, 1))->get_output("view");
                        break;
                    }
                }
                $ret      = AA::Un($this->noitemMsg($view));
                break;
            case 'seetoo':
            case 'calendar':
                $today = getdate();
                $month = $this->_view_param['month'];
                if ($month < 1 || $month > 12) {
                    $month = $today['mon'];
                }
                $year = $this->_view_param['year'];
                if ($year < 1900 || $year > 3000) {
                    $year = $today['year'];
                }
                $calendar_conds = [
                    ['operator' => '<',  'value' => mktime(0, 0, 0, $month + 1, 1, $year), $view_info['field1'] => 1],
                    ['operator' => '>=', 'value' => mktime(0, 0, 0, $month, 1, $year),   $view_info['field2'] => 1],
                ];
                // Note drops through to next case

                //        case 'full':  // parameters: zids, als
                // no break
            case 'digest':
            case 'list':
            case 'rss':
            case 'urls':
            case 'script':  // parameters: conds, param_conds, als
                if ($view_info['type'] === 'rss') {
                    AA::$headers['type'] = 'text/xml';
                }

                $cond_values = $view->condValues($param_conds);
                if (!$conds) {        // conds could be defined via cmd[]=d command
                    $conds = $view->getConds($param_conds);
                } else {
                    $cond_values = array_fill_keys(array_keys($cond_values), '');   // the conditions of the view are not in use
                }
                // merge $conds with $calendar_conds
                if (is_array($calendar_conds)) {
                    foreach ($calendar_conds as $v) {
                        $conds[] = $v;
                    }
                }

                $aa_add_aliases = new AA_Aliases();
                if (is_array($als)) {
                    $aa_add_aliases->addFromArray($als);
                }
                if (is_array($conds)) {
                    AA_View::addViewAliases($aa_add_aliases, $conds, $cond_values);
                }

                $slice   = AA_Slice::getModule($slice_id);
                // $aliases = array_merge($slice->aliases($als), AA_View::getViewAliases($conds));
                $aliases = $slice->aa_aliases($aa_add_aliases);

                $multi_aliases = [];
                if (is_array($slices)) {
                    $aa_add_aliases = new AA_Aliases();
                    if (is_array($als)) {
                        $aa_add_aliases->addFromArray($als);
                    }
                    foreach ($slices as $sid) {
                        $multi_aliases[$sid] = new AA_Aliases((new AA_Aliasgenerator_Slice($sid))->addAliases($aa_add_aliases));
                    }
                }

                if ($zids && !array_key_exists('group_limit', $param_sort)) {
                    $param_sort['group_limit'] = 0;   // the call chose the items - the limit set in the view would drop some
                }
                $sort  = $view->getSort($param_sort);

                AA::$debug & 64 && AA::$dbg->log("viewparams", $aliases, $conds, $sort);

                if ($mlxslice = MLXSlice($slice)) {
                    $mlx = $this->_view_param["mlx"] ?: $this->_view_param["MLX"];
                    //make sure the lang info doesn't get reused with different view
                    $GLOBALS['mlxView'] = new MLXView($mlx, $mlxslice);
                    $GLOBALS['mlxView']->preQueryZIDs($mlxslice, $conds);
                }

                $bin   = ($zids && $slice->isExpiredContentAllowed()) ? (AA_BIN_ACTIVE | AA_BIN_EXPIRED) : AA_BIN_ACTIVE;

                $listed_slices = is_array($slices) ? $slices : [$slice_id];
                $top = null;
                $why = '';
                if ($top_length = $this->topLength($view, $zids, $sort, (bool) $mlxslice, $why)) {
                    $top_start = (AA::$debug & 64) ? microtime(true) : 0.0;
                    $top       = QueryZidsTop($listed_slices, $conds, $sort, $bin, $top_length, $why);
                    $zids2     = $top->zids;
                    AA::$debug & 64 && ($why === '') && $this->checkTop($top, $top_length, microtime(true) - $top_start, $listed_slices, $conds, $sort, $bin);
                } else {
                    $zids2 = QueryZids($zids ? false : $listed_slices, $conds, $sort, $bin, 0, ($zids instanceof zids) ? $zids : null);
                }
                AA::$debug & 2 && AA::$dbg->log("view $vid: " . (($why === '') ? "the listing reads its first $top_length items" : "the listing reads the whole list - $why"));

                if ($mlxslice) {
                    $GLOBALS['mlxView']->postQueryZIDs($zids2, $mlxslice, $slice_id);
                }
                //end mlx stuff
                // Note this zids2 is always packed ids, so lost tag information
                AA::$debug & 64 && AA::$dbg->log("getViewOutput retrieved " . $zids2->count() . " IDS");

                // I do not like tagged ids idea so I want to remove it. The following code in retag function was always broken, so now removed, HM 2025
                // if (isset($zids) && ($zids->onetype() === "t")) {
                //     $zids2 = $zids2->retag($zids);
                // }

                $format = $view->getViewFormat($selected_item, $this->from_request);
                $format['calendar_month'] = $month;
                $format['calendar_year']  = $year;
                if (isset($this->_view_param['group_by'])) {
                    // items listed by their ids may come from any slice (set[]=sort- can drop the sort that binds them to one)
                    $format['group_by'] = $this->from_request
                        ? ViewSlices::requestGroupBy("set[$vid]=group_by-", (string) $this->_view_param['group_by'], $zids ? $zids2 : $listed_slices)
                        : $this->_view_param['group_by'];
                    $format['group_desc'] = false;   // the direction set in the view belongs to its own "Group by"
                }
                if (isset($view_info['group_by2'])) {
                    $format['group_by2']    = $view_info['group_by2'];
                    $format['g2_direction'] = $view_info['g2_direction'];
                }

                [$listlen, $list_from] = $this->getListLength($view, $zids2->count());

                $itemview = (new itemview($format, $aliases, $zids2, $list_from, $listlen))->setMultiAliases($multi_aliases)->setContentFunct(($view_info['type'] === 'urls') ? 'GetItemContentMinimal' : '');
                if ($top && !$top->count->isKnown()) {
                    $itemview->countLater($top->count);
                }

                // with a pending count the ids are its first from+listlen, so the test below never counts
                if ($zids2->count() > (ctype_digit((string) $list_from) ? (int) $list_from : 0)) { // $list_from could be 'random:number.........1' ...
                    $ret = $itemview->get_output(($view_info['type'] === 'calendar') ? 'calendar' : 'view');
                } else {
                    $ret = $itemview->unaliasWithScroller($this->noitemMsg($view));
                }

                if ($view_info['type'] === 'list' && $view->f('scroller') == 2 && $GLOBALS['apc_state']['router']) {
                    $ret = AA_Router::singleton($GLOBALS['apc_state']['router'])->getScroller($itemview)->infinite($ret);
                }
                break;

            case 'static':
                // $format = $view->getViewFormat();  // not needed now
                // I create a CurItem object so I can use the unalias function
                $CurItem      = new AA_Item("", $als);
                $formatstring = $view_info["odd"];          // it is better to copy format-
                $ret = $CurItem->unalias($formatstring);  // string to variable - unalias
                break;
        }

        if (isset($itemview->random_hit)) {
            $this->hits[] = $itemview->random_hit;
        }

        AA::$debug & 64 && AA::$dbg->log("getViewOutput: ret=", $ret);

        // user could make the view to display view ID before and after the view output
        // which is useful mainly for debugging. See view setting in admin interface
        if (AA::$debug || ($ret && ($view_info['flag'] & VIEW_FLAG_COMMENTS))) {
            $ret = "<!-- $vid -->$ret<!-- /$vid, " . (microtime(true) - $dbgtime) . ", " . date("y-m-d H:i:s", (int) $dbgtime) . " -->";
        }

        if ($this->_view_param['convertto'] || $this->_view_param['convertfrom']) {
            if (!$this->_view_param['convertfrom']) {
                $slice                     = AA_Slice::getModule($slice_id);
                $this->_view_param['convertfrom'] = $slice->getCharset();
            }
            if ($this->_view_param['convertto'] != $this->_view_param['convertfrom']) {
                $ret                     = ConvertCharset::singleton()->Convert($ret, $this->_view_param['convertfrom'], $this->_view_param['convertto']);
                AA::$headers['encoding'] = $this->_view_param['convertto'];
            }
        }
        $this->outputEnd($view, $dbgtime);
        return $ret;
    }
}
