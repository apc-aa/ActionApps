<?php

declare(strict_types=1);

namespace AA\Manageraction;

use AA\Later\HistoryPrune;
use AA\Manager;
use AA_Slice;
use zids;

/** Switch of the History Manager: deletes the history a slice stored before its history was switched off.
 *  The history stays in the database when the slice setting changes - nobody may want to lose it by a
 *  click in the settings - so the History page says how much there is and offers this.
 */
class History_Purge extends AbstractManageraction
{
    /** changes the listing of the History page still reads at once - it takes the ids of them all */
    public const LISTED = 300000;

    /** @var array<string, array{?int, bool}> slice id => HistoryPrune::estimate(), asked once a request */
    private array $left = [];

    /** Name of this Manager's action */
    public function getName(): string
    {
        return _m('Delete the stored history');
    }

    /** @inheritDoc */
    public function perform(Manager $manager, zids $item_zids, $action_param): string|false
    {
        $slice_id = $manager->getModuleId();
        if (!self::isOff($slice_id)) {
            return MsgErr(_m('The history can be deleted only when the slice stores none (Store item history for N days = 0).'));
        }
        HistoryPrune::plan($slice_id, true);
        return false;     // OK - the page says the deleting runs
    }

    /** the one who may switch the history off may delete what was stored */
    public function isPerm4Action($manager): bool
    {
        return IfSlPerm(PS_EDIT);
    }

    private static function isOff(string $slice_id): bool
    {
        return AA_Slice::getOwnModule($slice_id)?->historyDays() === 0;
    }

    /** @return array{?int, bool} what the history switched off left: HistoryPrune::estimate() */
    private function left(string $slice_id): array
    {
        return $this->left[$slice_id] ??= HistoryPrune::estimate($slice_id);
    }

    /** False for a slice which stores no history and has more than LISTED changes left, or nobody knows
     *  how many: the listing would read them all and not load, and the page with the button to delete
     *  them with it. Nor is the listing asked for when nothing is left. */
    public function isListed(string $slice_id): bool
    {
        if (!self::isOff($slice_id)) {
            return true;
        }
        $changes = $this->left($slice_id)[0];
        return ($changes !== null) && ($changes > 0) && ($changes <= self::LISTED);
    }

    /** The note above the listing of the History page: how the slice keeps its history and, when it stores
     *  none, how much of the older one is left - with the button of this switch.
     *  @param string $url the History page of the slice */
    public function about(Manager $manager, string $url): string
    {
        $slice_id = $manager->getModuleId();
        if ($days = AA_Slice::getOwnModule($slice_id)?->historyDays()) {
            return safe(_m('The history of this slice is kept %1 days, the older one is deleted every night.', [$days]));
        }
        if (!self::isOff($slice_id)) {
            return '';
        }
        [$changes, $estimate] = $this->left($slice_id);
        if ($changes === 0) {
            return safe(_m('This slice stores no history of its items.'));
        }
        $number = number_format($estimate ? self::rounded((int) $changes) : (int) $changes, 0, '', ' ');
        $ret    = safe(match (true) {
            $changes === null => _m('This slice stores no history of its items, but changes stored before are still in the database.'),
            $estimate         => _m('This slice stores no history of its items, but about %1 changes stored before are still in the database.', [$number]),
            default           => _m('This slice stores no history of its items, but %1 changes stored before are still in the database.', [$number]),
        });
        if (!$this->isListed($slice_id)) {
            $ret .= ' ' . safe(($changes === null) ? _m('They are not listed here, as nobody knows how many they are.') : _m('They are too many to be listed here.'));
        }
        if (HistoryPrune::isPlanned($slice_id)) {
            return $ret . ' ' . safe(_m('They are being deleted now - a big history takes hours.'));
        }
        if (!$this->isPerm4Action($manager)) {
            return $ret;
        }
        return $ret . ' ' . $this->button(
            ['label' => safe($this->getName()), 'confirm' => _m('Delete the whole stored history of the items of this slice? It cannot be taken back.')],
            $url,
            ['data-aa-switch' => $this->id],
        );
    }

    /** an estimate to two digits - more would pretend a precision the sample does not have */
    public static function rounded(int $number): int
    {
        if ($number < 100) {
            return $number;
        }
        $unit = 10 ** ((int) floor(log10($number)) - 1);
        return (int) (round($number / $unit) * $unit);
    }
}
