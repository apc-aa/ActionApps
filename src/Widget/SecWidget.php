<?php

declare(strict_types=1);

namespace AA\Widget;

use AA\FormArray;
use AA_Content;
use AA_Property;

/**
 * The input of a secret property of an object (AA_Object::setSecret()) - a key or a token. It never
 * shows a value, so an empty input keeps the stored one; the browser offers no saved login for it,
 * and the length is not limited - the key of a service account has kilobytes.
 */
final class SecWidget extends Widget
{
    /** none - not offered for fields: an item field keeps no secret, and its empty input would erase the value */
    public static function name(): string
    {
        return '';
    }

    public function _getRawHtml(AA_Property $aa_property, AA_Content $content, string $type = 'normal'): array
    {
        if (!$aa_property->isSecret()) {
            throw new \LogicException('The secret input is only for a secret property of an object');
        }
        $base_name  = FormArray::getName4Form($aa_property->getId(), $content, $this->item_index);
        $base_id    = FormArray::formName2Id($base_name);
        $input_name = $base_name . '[0]';
        $attrs      = Widget::stdInputAttrs($type, $base_id, ['dirty']);
        $attrs['class'] = trim(($attrs['class'] ?? '') . ' aa-w-full');
        $attrs += ['type' => 'password', 'name' => $input_name, 'id' => FormArray::formName2Id($input_name), 'autocomplete' => 'new-password'];

        $html = '<div class="aa-one-val"><input' . htmlattr($attrs) . '>' . Widget::_saveIcon($base_id, $type === 'live') . '</div>';
        return ['html' => $html, 'last_input_name' => $input_name, 'base_name' => $base_name, 'base_id' => $base_id, 'required' => false];
    }
}
