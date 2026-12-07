<?php

declare(strict_types=1);

namespace AA\Widget;

/**
 * The attributes of <aa-code> which offer the conditions view (javascript/widgets/aa-branching.js) -
 * only on fields AA expands as a template.
 */
final class BranchingMarkup
{
    /** to be put into the tag: ' branching l10n="…"' */
    public static function attrs(): string
    {
        return ' branching l10n="' . safe((string) json_encode(self::labels(), JSON_UNESCAPED_UNICODE)) . '"';
    }

    /**
     * The JS knows the same keys with the English texts. %1 is a line, %2 a count of braces.
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            'toggle'       => _m('Conditions'),
            'code'         => _m('Code'),
            'addOption'    => _m('+ option'),
            'addElseIf'    => _m('+ else if'),
            'addIf'        => _m('+ if'),
            'addElse'      => _m('+ else'),
            'optionBelow'  => _m('Add option below'),
            'codeAtEnd'    => _m('Add code at the end'),
            'delete'       => _m('Delete'),
            'deleted'      => _m('%1 deleted.'),
            'undo'         => _m('Undo'),
            'name'         => _m('name'),
            'actions'      => _m('Actions'),
            'result'       => _m('Resulting code'),
            'showOriginal' => _m('show the original'),
            'showNew'      => _m('show the new'),
            'extra'        => _m('Line %1: closing braces without an opening one: %2.'),
            'missing'      => _m('Line %1: opening braces that are not closed: %2.'),
            'resplit'      => _m('Line %1: this condition would read differently after saving. Check that it stands on its own lines and is not inside another expression.'),
            'resplitParam' => _m('Line %1: a parameter of this condition would read differently after saving. Check that it does not end with # and holds no command with unquoted output (_, dequote, mlx_view).'),
            'unavailable'  => _m('The conditions editor is not available'),
        ];
    }
}
