<?php

declare(strict_types=1);

namespace AA\Manageraction;

use AA\Later\HistoryPrune;
use AA\Manager;
use AA\Util\FormToken;
use AA_Slice;
use zids;

/** Switch of the History Manager: deletes the history a slice stored before its history was switched off.
 *  The history stays in the database when the slice setting changes - nobody may want to lose it by a
 *  click in the settings - so the History page says how much there is and offers this.
 */
class History_Purge extends AbstractManageraction
{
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
        HistoryPrune::plan($slice_id, null);
        return false;     // OK - the page says the deleting runs
    }

    /** the one who may switch the history off may delete what was stored */
    public function isPerm4Action($manager): bool
    {
        return IfSlPerm(PS_EDIT);
    }

    private static function isOff(string $slice_id): bool
    {
        return (string) AA_Slice::getOwnModule($slice_id)?->getProperty('historylog') === '0';
    }

    /** The note above the listing of the History page: how the slice keeps its history and, when it stores
     *  none, how much of the older one is left - with the button of the switch $switch.
     *  @param string $url the History page of the slice */
    public static function about(string $slice_id, string $switch, string $url): string
    {
        $setting = AA_Slice::getOwnModule($slice_id)?->getProperty('historylog');
        if (($days = HistoryPrune::days($setting)) !== null) {
            return safe(_m('The history of this slice is kept %1 days, the older one is deleted every night.', [$days]));
        }
        if (!self::isOff($slice_id)) {
            return '';
        }
        [$changes, $estimate] = HistoryPrune::estimate($slice_id);
        if (!$changes) {
            return safe(_m('This slice stores no history of its items.'));
        }
        $number = number_format($estimate ? self::rounded($changes) : $changes, 0, '', ' ');
        $ret    = safe($estimate
            ? _m('This slice stores no history of its items, but about %1 changes stored before are still in the database.', [$number])
            : _m('This slice stores no history of its items, but %1 changes stored before are still in the database.', [$number]));
        if (HistoryPrune::isPlanned($slice_id)) {
            return $ret . ' ' . safe(_m('They are being deleted now - a big history takes hours.'));
        }
        if (!IfSlPerm(PS_EDIT)) {
            return $ret;
        }
        // javascript/manager.js POSTs the switch with the token, as it does the action of a row button
        return $ret . ' ' . htmltag('button', safe(_m('Delete the stored history')), [
            'type'            => 'button',
            'class'           => 'aa-button',
            'data-aa-switch'  => $switch,
            'data-aa-url'     => $url,
            'data-aa-confirm' => _m('Delete the whole stored history of the items of this slice? It cannot be taken back.'),
            'data-aa-token'   => FormToken::get(Manager::FORM_TOKEN),
        ]);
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
