<?php

/**
 * Created by PhpStorm.
 * User: honzama
 * Date: 15.10.18
 * Time: 20:17
 */

namespace AA\Widget;

use AA\FormArray;
use AA_Content;
use AA_Formatters;
use AA_Item;
use AA\Util\Langs;
use AA_Property;
use Exception;

/** Textarea widget */
class TxtWidget extends Widget
{
    protected $rows;
    protected $max_characters;
    protected $ajaxtype;
    protected $audio_enable;
    protected $audio_max_seconds;
    protected $audio_lang;
    protected $audio_mode;
    protected $audio_store;

    /** - static member functions
     *  used as simulation of static class variables (not present in php4)
     */
    /** name function
     *
     */
    public static function name(): string
    {
        return _m('Text Area');   // widget name
    }

    /** getClassProperties function of AA_Serializable
     *  Used parameter format (in fields.input_show_func table)
     * @return array
     */
    public static function getClassProperties(): array
    {
        return Widget::propertiesShop(['rows', 'max_characters', 'ajaxtype', 'audio_enable', 'audio_max_seconds', 'audio_lang', 'audio_mode', 'audio_store']);
    }

    /** Whether the speech-dictation UI should render on this widget instance.
     *  Only the plain TxtWidget gets it today; EdtWidget (CKEditor) and
     *  CodWidget (CodeMirror) override the textarea surface so their
     *  integration is deferred. */
    protected function speechEnabled(): bool
    {
        if (static::class !== self::class) {
            return false;
        }
        return (bool) $this->getProperty('audio_enable', false);
    }

    /** whether a code editor offers Edit in Editor (CodWidget::withEditor()) */
    public function offersEditor(): bool
    {
        return false;
    }

    /** libs to run after the page DOM is loaded */
    protected function requireLibs($aa_property, $winfo): array
    {
        $ret = (count($aa_property->getTranslations()) > 1) ? ['aa-jslib@3'] : [];
        // the view follows the stored value (_getRawHtml() passes it); the default flag only without one
        $view = $winfo['view'] ?? (($aa_property->getContentTypeDefault() & FLAG_HTML) ? 'code' : '');
        if ($aa_property->getContentTypeSwitches() || in_array($view, ['switch-code', 'switch-plain'], true)) {
            $ret[] = 'aa-richtext@1';
        } elseif ($view === 'code') {
            $ret[] = 'aa-code@1';
        }
        if ($this->speechEnabled()) {
            $ret[] = 'aa-speech@1';
        }
        return $ret;
    }

    /** Kick auto-attach again after the widget HTML lands. The JS also
     *  auto-attaches on DOMContentLoaded; this call covers AJAX-rendered
     *  forms where that event has already fired. AA_Speech.autoInit() is
     *  idempotent — already-attached textareas are skipped. */
    protected function requireRun($aa_property, $winfo): string
    {
        if (!$this->speechEnabled()) {
            return '';
        }
        return 'if (window.AA_Speech) { AA_Speech.autoInit(); }';
    }

    /** Creates base widget HTML, which will be surrounded by Live, Ajxax
     *  or normal decorations (added by _finalize*Html)
     *
     * @param  AA_Property $aa_property
     * @param  AA_Content  $content
     * @param  string      $type
     *
     * @return array
     * @throws Exception
     */
    public function _getRawHtml(AA_Property $aa_property, AA_Content $content, string $type = 'normal'): array
    {
        $base_name = FormArray::getName4Form($aa_property->getId(), $content, $this->item_index);
        $base_id = FormArray::formName2Id($base_name);

        $attrs = Widget::stdInputAttrs($type, $base_id, ['dirty']);

        $widget_add2 = ($type === 'live') ? '<img width=16 height=16 title="' . _m('To save changes click here or outside the field.') . '" alt="' . _m('Save') . '" class="' . $base_id . 'ico" src="' . AA_INSTAL_PATH . 'images/px.gif" style="position:absolute; right:0;">' : '';

        $widget = '';
        if ($this instanceof \AA\Widget\CodWidget) {
            // use specific GetWidgetValue for CodeMirror (we need some non-breaking-space replacement there)
            $widget .= Widget::getWidgetIdentificationCode($base_name, 'cod');
        }
        $widget .= $widget_add2;

        if ($type === 'ajax') {
            $attrs['autofocus'] = 'autofocus';
        }

        $value = $content->getAaValue($aa_property->getId());
        // how the field is edited follows the format the value has now
        $view       = self::view($this instanceof EdtWidget, $this instanceof CodWidget, $aa_property->getContentTypeSwitches(), (bool) (AA_Formatters::getCurrentFormatter($value, $aa_property) & FLAG_HTML), $this->offersEditor());
        $rich_attrs = in_array($view, ['rich', 'switch-code', 'switch-plain'], true) ? $this->richtextAttrs($base_name, $content, $type, $view) : [];
        $def_rows = $this->getProperty('rows', 4);

        if ($maxlength = (int) $this->getProperty('max_characters', 0)) {
            $attrs['maxlength'] = $maxlength;
        }
        $attrs['class'] = $attrs['class'] ? $attrs['class'] . ' aa-w-full' : 'aa-w-full';

        if ($this->speechEnabled()) {
            $attrs['data-aa-speech']         = '1';
            $attrs['data-aa-speech-max-sec'] = (int) $this->getProperty('audio_max_seconds', defined('AA_SPEECH_MAX_SECONDS') ? AA_SPEECH_MAX_SECONDS : 120);
            // Absolute path to the API endpoint. AA_INSTAL_PATH already ends with "/"
            // and starts with "/"; the site-root "/" default would land at the wrong
            // host path when AA is installed under a subdirectory (e.g. /aadev/).
            $attrs['data-aa-speech-api-url'] = (defined('AA_INSTAL_PATH') ? AA_INSTAL_PATH : '/') . 'api/transcribe.php';
            // Slice / field / item context for server-side storage. The flag
            // itself is NOT sent — the server reads audio_store from the
            // field's stored widget config so a malicious client cannot opt
            // in to disk writes on its own.
            $attrs['data-aa-speech-slice'] = (string) $content->getOwnerID();
            $attrs['data-aa-speech-field'] = (string) $aa_property->getId();
            $attrs['data-aa-speech-item']  = (string) $content->getId();
            // In live mode, programmatic value injection does not fire the
            // textarea's onchange (and therefore AA_SendWidgetLive) — JS will
            // dispatch a change event after insertion when this flag is set.
            if ($type === 'live') {
                $attrs['data-aa-speech-live'] = '1';
            }
            // Transcription path selector. Validated to a known value so we can't
            // leak arbitrary strings to the JS switch.
            $mode = strtolower((string) $this->getProperty('audio_mode', 'auto'));
            $attrs['data-aa-speech-mode'] = in_array($mode, ['auto', 'webspeech', 'openai'], true) ? $mode : 'auto';
            // audio_lang override wins; per-translation langcode fills in from the
            // foreach loop below for multilingual fields; otherwise JS infers from <html lang>.
            if ($audio_lang_prop = trim((string) $this->getProperty('audio_lang', ''))) {
                $attrs['data-aa-speech-lang'] = $audio_lang_prop;
            }
        }

        $required = $aa_property->isRequired() ? 'required' : '';

        if ($this instanceof \AA\Widget\EdtWidget) { // Rich edit textarea allways produces HTML code
            $widget .= AA_Formatters::getHiddenFormatters($base_name, $aa_property, $value, FLAG_HTML);
            // if the value is in plain text - we have to convert it to HTML
            $value->reformatToHtml();
        } else {
            $widget .= ($type === 'normal') ? AA_Formatters::getFormattersRadio($base_name, $aa_property, $value) : AA_Formatters::getHiddenFormatters($base_name, $aa_property, $value); // ajax, live
        }

        if ($value->isEmpty()) {
            $value->addValue('');   // display empty textarea at least
        }
        $value->fixTranslations($aa_property->getTranslations());
        $base = [];
        foreach ($value as $i => $val) {
            $attrs['rows'] = (($my_rows = substr_count($val, "\n")) > $def_rows) ? min($my_rows + 2, 30) : $def_rows;
            // $rows         = max( $def_rows, min($my_rows>$def_rowssubstr_count($val,"\n")+4, 30));

            $input_name = $base_name . "[$i]";
            if (!$base) {
                $base['id']       = FormArray::formName2Id($input_name);
                $base['langcode'] = Langs::getLangName2Code(Langs::getLangNum2Name($i));
            }
            if ($this->speechEnabled()) {
                // Only override the property-level default when we actually have
                // a per-translation language code. For single-language fields
                // both lookups yield '' — keep the audio_lang property (or let JS infer).
                $per_lang = Langs::getLangName2Code(Langs::getLangNum2Name($i)) ?: $base['langcode'];
                if ($per_lang) {
                    $attrs['data-aa-speech-lang'] = $per_lang;
                }
            }
            $widget .= $this->getOneInput($input_name, $i, $val, $attrs, $required, !self::editorAllowed($view, $type), $base, $view, $rich_attrs);
            $required = ''; // only one is required
            unset($attrs['autofocus']);
        }

        return ['html' => $widget, 'last_input_name' => $input_name, 'base_name' => $base_name, 'base_id' => $base_id, 'required' => $aa_property->isRequired(), 'view' => $view];
    }

    /**
     * @param string                $input_name
     * @param int|string            $i
     * @param string                $val
     * @param array                 $attrs
     * @param string                $required
     * @param bool                  $no_htmleditor_link
     * @param array                 $base
     * @param string                $view        see view()
     * @param array<string, string> $rich_attrs  attributes of <aa-richtext>
     * @return string
     */
    protected function getOneInput($input_name, $i, $val, $attrs, $required, $no_htmleditor_link, $base, string $view = '', array $rich_attrs = []): string
    {
        $input_id    = FormArray::formName2Id($input_name);
        $input_value = safe($val);

        $htmlareaedit = '';
        if (in_array($view, ['switch-code', 'switch-plain'], true) && !$no_htmleditor_link) {
            // <aa-richtext> shows the link and opens the editor - without it there is none to open
            $htmlareaedit = '<a href="javascript:;" class="btn aa-arealink" style="display:none" data-aa-editor-for="' . $input_id . '">' . _m('Edit in Editor') . '</a>';
        }

        $attr_string = htmlattr($attrs);
        $ret = "<textarea id=\"$input_id\" name=\"$input_name\" $attr_string $required>$input_value</textarea>";
        $ret = match ($view) {
            'code'                        => '<aa-code syntax="html"' . $this->codeAttrs() . '>' . $ret . '</aa-code>',
            'rich'                        => RichtextMarkup::wrap($ret, 'rich', $rich_attrs),
            'switch-code', 'switch-plain' => RichtextMarkup::wrap($ret, substr($view, 7), $rich_attrs),
            default                       => $ret,
        };
        if ($lang = Langs::getLangNum2Name($i)) {
            $langcode  = Langs::getLangName2Code($lang);
            $translate = '';

            if ($langcode != $base['langcode']) {
                // the editor element when there is one: it shows the text and announces the change,
                // which live mode saves; a bare textarea needs the change fired by hand
                $source_id  = $base['id'];
                $get_source = "(el => (el.closest('aa-richtext, aa-code') ?? el).value)(document.getElementById('$source_id'))";
                $set_target = "(el => { const host = el.closest('aa-richtext, aa-code'); if (host) { host.value = txt; } else { el.value = txt; el.dispatchEvent(new Event('change')); } })(document.getElementById('$input_id'))";
                $translate  = "<span class=\"btn aa-langtrans-tbtn\" onclick=\"AA_TranslateInto(() => $get_source, txt => { $set_target; }, '" . $base['langcode'] . "', '$langcode', this)\">" . _m("translate from") . ' ' . Langs::getLangCode2Name($base['langcode']) . "</span>";
            }
            $ret = "<div class=\"aa-langtrans aa-lang-$lang\"><strong class=\"aa-langtrans-label\">$lang</strong>$ret$translate</div>";
        }
        return "<div class='aa-one-val'>$htmlareaedit$ret</div>";
    }

    /** further attributes of <aa-code> - none here: AA does not expand HTML content of an item */
    protected function codeAttrs(): string
    {
        return '';
    }

    /**
     * How the field is edited: 'rich' TinyMCE (edt); 'switch-code' / 'switch-plain' <aa-richtext>
     * following the HTML / Plain text switch, with Edit in Editor - and a code editor which offers
     * the editor, without a switch; 'code' CodeMirror (HTML without a switch, and cod);
     * '' the bare textarea (plain text only).
     */
    public static function view(bool $is_edt, bool $is_cod, int $switches, bool $is_html, bool $cod_editor = false): string
    {
        return match (true) {
            $is_cod         => $cod_editor ? 'switch-code' : 'code',
            $is_edt         => 'rich',
            $switches !== 0 => $is_html ? 'switch-code' : 'switch-plain',
            $is_html        => 'code',
            default         => '',
        };
    }

    /**
     * Whether TinyMCE may open: edt is the editor in every mode; Edit in Editor of a switch only
     * in the normal form - ajax and live carry the format in a hidden input, and only for HTML,
     * so a plain-text value opened in the editor would be saved as plain text.
     */
    public static function editorAllowed(string $view, string $type): bool
    {
        return ($view === 'rich') || ($type === 'normal');
    }

    /** @return array<string, string> attributes of <aa-richtext> for this field and viewer */
    private function richtextAttrs(string $base_name, AA_Content $content, string $type, string $view): array
    {
        $editor = self::editorAllowed($view, $type);
        $attrs  = RichtextMarkup::contextAttrs((string) $content->getOwnerID(), $editor);   // no editor, nothing to upload with
        if ($view !== 'rich') {
            $attrs['switch-name'] = $base_name . '[flag]';
            $attrs['switch-html'] = (string) FLAG_HTML;
        }
        if ($editor) {
            $attrs['editor'] = 'editor';
        }
        return $attrs;
    }

    /** @inheritDoc */
    public static function description(): string
    {
        return ''; // TODO: Implement description() method.
    }
}
