<?php

declare(strict_types=1);

namespace AA\Manageraction;

use AA;
use AA\IO\DB\DB_AA;
use AA\Manager;
use AA\Util\ChangesMonitor;
use AA_Property;
use zids;

/** Sets or clears one bit of view.flag (VIEW_FLAG_*) of the views marked in the list of views of a slice.
 *  Each direction is an action of its own, so a list read before another change, or a second click,
 *  sets what it shows - it never flips the bit back.
 */
class View_Flag extends AbstractManageraction
{
    /** the slice whose views the list shows */
    public $slice_id;

    /** VIEW_FLAG_* */
    public $flag;

    /** true - set the bit, false - clear it */
    public $on;

    /** Empty parameters: AA_Storable builds the action from its state too */
    public function __construct($id = '', $slice_id = '', int $flag = 0, bool $on = true)
    {
        $this->slice_id = $slice_id;
        $this->flag     = $flag;
        $this->on       = $on;
        parent::__construct($id);
    }

    /** Name of this Manager's action */
    public function getName(): string
    {
        return match ($this->flag) {
            VIEW_FLAG_DISABLE  => $this->on ? _m('Disable views') : _m('Enable views'),
            VIEW_FLAG_NODIRECT => $this->on ? _m('Let views work only inside pages') : _m('Show views by their addresses again'),
            default            => '',
        };
    }

    /** @inheritDoc */
    public static function getClassProperties(): array
    {
        $properties = parent::getClassProperties();
        $properties['slice_id'] = new AA_Property('slice_id', _m('Slice ID'), 'text', false, true);
        $properties['flag']     = new AA_Property('flag', _m('Flag'), 'int', false, true);
        $properties['on']       = new AA_Property('on', _m('On'), 'bool', false, true);
        return $properties;
    }

    /** @inheritDoc */
    public function perform(Manager $manager, zids $item_zids, $action_param): string|false
    {
        if (!$this->isPerm4Action($manager)) {
            return MsgErr(_m('You do not have permission to change views'));
        }
        if ($item_zids->isEmpty() || !$this->flag) {
            return false;     // OK
        }
        $where = [
            ['slice_id', $this->slice_id, 'l'],
            ['id', $item_zids->shortids(), 'i'],
            // only the views not so already; many old views have no flag at all (NULL)
            $this->on ? [null, [[['flag', $this->flag, 'unset']], [['flag', '', 'ISNULL']]], 'OR'] : ['flag', $this->flag, 'set'],
        ];
        $views = DB_AA::select(['id' => []], 'SELECT id, flag, type FROM view', $where);
        if ($this->flag === VIEW_FLAG_NODIRECT) {
            // an input form is no output of a page: its form has no such setting and would drop it on save
            $views = array_filter($views, static fn(array $view): bool => $view['type'] !== 'inputform');
        }
        if (!$views) {
            return false;     // OK - already so
        }
        $where[1] = ['id', array_keys($views), 'i'];
        $flag     = (int) $this->flag;
        DB_AA::transaction(static function () use ($views, $where, $flag): void {
            foreach ($views as $id => $view) {
                // the same history the form of the view writes
                ChangesMonitor::singleton()->addHistory(ChangesMonitor::getDiff("V.$id", ['flag' => (int) $view['flag']], ['flag' => (int) $view['flag'] ^ $flag]));
            }
            // the bit alone, in one statement: a change of another bit at the same moment stays
            DB_AA::sql('UPDATE view SET flag = IFNULL(flag, 0) ^ ' . $flag, $where);
        });
        // a disabled view shows nothing, and the outputs of view.php of a view kept inside pages must go
        AA::Pagecache()->invalidateFor($this->slice_id);
        return false;         // OK
    }

    /** @inheritDoc */
    public function isPerm4Action($manager): bool
    {
        return IfSlPerm(PS_FULLTEXT, $this->slice_id);
    }
}
