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
            return _m('You do not have permission to change views');
        }
        if ($item_zids->isEmpty() || !$this->flag) {
            return false;     // OK
        }
        $flags = DB_AA::select(['id' => 'flag'], 'SELECT id, flag FROM view', [
            ['slice_id', $this->slice_id, 'l'],
            ['id', $item_zids->shortids(), 'i'],
        ]);
        $changed = [];
        foreach ($flags as $id => $flag) {
            $new = $this->on ? ((int) $flag | $this->flag) : ((int) $flag & ~$this->flag);
            if ($new !== (int) $flag) {
                $changed[$id] = [(int) $flag, $new];
            }
        }
        if (!$changed) {
            return false;     // OK - already so
        }
        DB_AA::transaction(static function () use ($changed): void {
            foreach ($changed as $id => [$old, $new]) {
                // the same history the form of the view writes
                ChangesMonitor::singleton()->addHistory(ChangesMonitor::getDiff("V.$id", ['flag' => $old], ['flag' => $new]));
                DB_AA::update('view', [['flag', $new, 'i']], [['id', $id, 'i']]);
            }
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
