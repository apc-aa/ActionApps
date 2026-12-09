<?php

declare(strict_types=1);

namespace AA\Import;

use AA\Credential\Store;
use AA\IO\SourceRefused;
use AA\Later\BatchFailed;
use AA\Widget\CodWidget;
use AA\Widget\PreWidget;
use AA\Widget\TxtWidget;
use AA\Widget\Widget;

/**
 * The part of the import detail that changes what runs are made of: the settings of the source and
 * the source itself, the keys the source needs, and the mapping - a form (MappingEditor) for whoever
 * may manage the import, read only for others - with its reset from the source. No run changes these sections, so the script of the page leaves them alone and a half-filled
 * form stays. Every change goes through Service: new settings end the open run, a new mapping waits
 * until no run is in the way.
 */
final class DetailConfig
{
    /** @param ?\Closure(): array{why: string, goesOn: bool, where: string, dry?: string, run?: string} $busy the run in the way of a change
     *                  of the mapping and why a start is off (DetailPage::mappingBlock()), asked only when the page is shown */
    public function __construct(private readonly Definition $def, private readonly string $uid, private readonly ?\Closure $busy = null) {}

    // ------------------------------------------------------------ actions

    /** @return array{0: string, 1: string, 2?: string} an outcome of DetailPage::handle() */
    public function resetMapping(): array
    {
        $r = Service::resetMapping($this->def, $this->uid);
        return match ($r->code) {
            'CHANGED' => ['mapping_reset', match (true) {
                // the reset of a mapping that could not be read, of a source that gives none
                Definition::sourceMappingByHand($this->def->sourceType()) => 'EMPTIED',
                ($r->detail === 'MARK_ONLY') && !$this->hasSettings()     => 'MARK_ONLY_NO_SETTINGS',
                default                                                   => $r->detail,
            }],
            'SAME'    => ['mapping_same', ''],
            'BUSY'    => ['mapping_busy', $r->detail],
            default   => ['mapping_refused', ...self::refused($r)],
        };
    }

    /**
     * Save mapping: the form read by MappingEditor, saved by Service against the mapping the form was
     * made from. Only for whoever may manage the import - checked before the post is read. Add field
     * saves nothing: the page shows the form again with the posted values.
     * @param array<mixed> $post
     * @return array{0: array{0: string, 1: string, 2?: string}, 1: bool} an outcome of DetailPage::handle(), and
     *         whether the page shows the post in the form again: after anything but a save, a cut post -
     *         which lacks values - and a refusal of the user, who does not get the form
     */
    public function changeMapping(array $post): array
    {
        $refused = $this->def->manageRefusal($this->uid);
        if ($refused !== null) {
            return [['mapping_not_saved', $refused . ':'], false];
        }
        $editor = $this->editor();
        if ($editor === null) {
            return [['mapping_not_saved', 'NO_SLICE:'], false];
        }
        $hash = $post['stored'] ?? null;
        try {
            MappingEditor::checkEnd($post);
            if (MappingEditor::isAdd($post)) {
                return [['mapping_field_added', ''], true];
            }
            try {
                $stored = $this->def->mapping();
            } catch (SourceRefused) {
                return [['mapping_not_saved', 'DEFINITION:STORED'], true];
            }
            [$mapping, $keyBins] = $editor->fromPost($post, $stored);
        } catch (SourceRefused $e) {
            // a form of an older mapping lacks the rows mapped since, or keeps a row gone since
            if (($e->reason === 'DEFINITION') && is_string($hash) && !hash_equals(Service::mappingHash($this->def), $hash)) {
                return [['mapping_stale', ''], true];
            }
            if (in_array($e->reason, ['NOT_UTF8', 'NOT_BMP'], true)) {
                // the message names the input (MappingEditor::fromPost())
                return [['mapping_not_saved', $e->reason . ':', $e->getMessage()], true];
            }
            return [['mapping_not_saved', $e->reason . ':' . $e->detail], $e->reason !== 'TRUNCATED'];
        }
        // a form without the hash would skip the check of a change saved meanwhile
        if (!is_string($hash)) {
            return [['mapping_stale', 'NO_HASH'], true];
        }
        $r = Service::changeMapping($this->def, $mapping, $keyBins, $this->uid, $hash);
        return match ($r->code) {
            'CHANGED' => [['mapping_saved', $this->hasSettings() ? '' : 'NO_SETTINGS'], false],
            'SAME'    => [['mapping_unchanged', ''], false],
            'STALE'   => [['mapping_stale', ''], true],
            'BUSY'    => [['mapping_in_the_way', $r->detail], true],
            // the problems of the mapping are fixed in the form; not so a refusal of the user or the slice
            default   => [['mapping_not_saved', ...self::refused($r)], $r->code === 'MAPPING'],
        };
    }

    /** why a save of the mapping was refused, by the reason of changeMapping()'s outcome; plain text */
    public static function mappingRefusalText(string $reason, string $message = ''): string
    {
        [$code, $detail] = explode(':', $reason, 2) + ['', ''];
        return match (true) {
            $code === 'TRUNCATED'                                   => _m('The form did not arrive whole, so nothing was saved. The server takes at most %1 inputs of a form (max_input_vars of PHP), and a mapping of many rows has more - then the administrator of the server has to raise the limit. Otherwise reload the page and try again.', [(string) ini_get('max_input_vars')]),
            ($code === 'DEFINITION') && ($detail === 'STORED')      => _m('The stored mapping cannot be read. Reset it with the button below.'),
            $code === 'DEFINITION'                                  => _m('The form sent something it does not offer, so nothing was saved. Reload the page and try again.'),
            $code === 'NO_SLICE'                                    => Mapping::problemText('NO_SLICE'),
            ($code === 'MAPPING') && ($detail === 'KEY_BINS')       => _m('Where the key looks is not a choice of the form.'),
            $code === 'NO_COLUMN'                                   => _m('A row takes its value from a column of the source, but names no column.'),
            $code === 'NO_KEY'                                      => Mapping::problemsText('NO_KEY'),
            $code === 'TOO_LONG'                                    => _m('The mapping is too long to be stored. Shorten its longest texts or expressions.'),
            $code === 'NOT_UTF8'                                    => _m('%1 is not valid UTF-8 text, so nothing was saved. Type it again.', [self::inputText($message)]),
            $code === 'NOT_BMP'                                     => _m('%1 holds a character the database may not store, such as an emoji, so nothing was saved. Remove it.', [self::inputText($message)]),
            default                                                 => Definition::refusal($code, $detail, $message),
        };
    }

    /** an input of the mapping form, as MappingEditor::fromPost() names it in a refusal */
    private static function inputText(string $where): string
    {
        return match ($where) {
            'filter'       => _m('The filter'),
            'after_stream' => _m('The expression after a stream'),
            'validate'     => _m('A check before storing'),
            default        => _m('A value of field %1', [$where]),
        };
    }

    /**
     * The settings form: the source - another one only when the user chose it - with the settings
     * the form posts that this source declares. The form carries Service::settingsHash() of what it
     * was made from, so it cannot undo a change saved meanwhile.
     * @param array<mixed> $post
     * @return array{0: string, 1: string, 2?: string} an outcome of DetailPage::handle()
     */
    public function changeSettings(array $post): array
    {
        $source = $post['source'] ?? null;
        if (!is_string($source) || ($source === '')) {
            return ['no_source', ''];
        }
        $stored = $post['stored'] ?? null;
        if (!is_string($stored)) {
            return ['settings_stale', ''];
        }
        // what the save will have done besides storing: said only when it happened
        $ended   = (bool) Run::unfinished($this->id());
        $rereads = $this->remembersSource();
        try {
            $r = Service::changeSettings($this->def, $source, $this->postedSettings($source, $post), $this->uid, $stored);
        } catch (BatchFailed $e) {
            // the open run cannot be ended by this user
            $r = new ChangeResult($e->reason);
        }
        return match ($r->code) {
            'CHANGED' => ['settings_saved', $r->detail, implode(',', array_keys(array_filter(['RUN_ENDED' => $ended, 'REREADS' => $rereads])))],
            'SAME'    => ['settings_same', ''],
            'STALE'   => ['settings_stale', ''],
            default   => ['settings_refused', ...self::refused($r)],
        };
    }

    /** Saves the name of the form basicsHtml() made.
     *  @param array<mixed> $post
     *  @return array{0: string, 1: string, 2?: string} */
    public function changeBasics(array $post): array
    {
        $name   = $this->postedValue(self::nameProperty(), $post);
        $stored = $post['stored'] ?? null;
        $name   = is_string($name) ? trim($name) : '';
        $old    = (string) $this->def->getName();
        // a post without the name is refused as a blank one - after the check of who may change the import
        $r = Service::changeBasics($this->def, $name, null, $this->uid, is_string($stored) ? $stored : '');
        // a planned task that calls the import by its name stops calling it once it has another one
        if (($r->code === 'CHANGED') && self::hasSwitch($this->def) && (Definition::nameKey($name) !== Definition::nameKey($old)) && $this->def->calledByName()) {
            return ['basics_saved', 'UNPLANNED', $old];
        }
        return match ($r->code) {
            'CHANGED' => ['basics_saved', ''],
            'SAME'    => ['basics_same', ''],
            'STALE'   => ['basics_stale', ''],
            default   => ['basics_refused', ...self::refused($r)],
        };
    }

    /** Switches the planned starts on or off, by the button switchHtml() made.
     *  @param array<mixed> $post
     *  @return array{0: string, 1: string, 2?: string} */
    public function changeEnabled(array $post): array
    {
        $on     = $post['enabled'] ?? null;
        $stored = $post['stored'] ?? null;
        // an import fed by a file is started by its upload, never by a plan: it has no switch
        if (!self::hasSwitch($this->def) || !in_array($on, ['0', '1'], true)) {
            return ['no_action', ''];
        }
        $r = Service::changeBasics($this->def, null, $on === '1', $this->uid, is_string($stored) ? $stored : '');
        return match ($r->code) {
            'CHANGED', 'SAME' => ['enabled_saved', ($on === '1') ? 'ON' : 'OFF'],
            'STALE'           => ['basics_stale', ''],
            default           => ['basics_refused', ...self::refused($r)],
        };
    }

    /** whether planned tasks can start the import at all, so that the switch means something */
    private static function hasSwitch(Definition $def): bool
    {
        return !Definition::sourceUploadable($def->sourceType());
    }

    /** the name every stored object has, as the form of an import asks for it */
    private static function nameProperty(): \AA_Property
    {
        $name = clone (Definition::getPropertyObject('aa_name') ?? throw new \LogicException('An import has a name'));
        $name->name     = _m('Name');
        $name->required = true;
        return $name;
    }

    /** what the widget of $property posted (ObjectForm's format): the value - text, unless the post
     *  was forged -, a list when there are more, null when the form did not send it
     *  @param array<mixed> $post */
    private function postedValue(\AA_Property $property, array $post): mixed
    {
        $fields = $post['aa']['u' . $this->id()] ?? null;
        $key    = rawurlencode(\AA_Fields::getVarFromFieldId((string) $property->getId()));
        if (!is_array($fields) || !isset($fields[$key])) {
            return null;
        }
        $values = Widget::getValue((array) $fields[$key])->getValues();
        return (count($values) > 1) ? array_values($values) : ($values ? reset($values) : '');
    }

    /**
     * What the widgets of the form posted (ObjectForm's format) for each setting source $source
     * declares and the page lets edit. A setting the page only shows keeps its stored value; one
     * posted with more values is passed on as a list, which Service refuses - nothing is cut off.
     * Service validates the rest.
     * @param array<mixed> $post
     * @return array<string, mixed>
     */
    private function postedSettings(string $source, array $post): array
    {
        // a source not available or failing: Service asks again, logs it and says why
        $declared = Registry::declaredSettings($source) ?? [];
        $stored   = ($source === $this->def->sourceType()) ? $this->storedSettings() : [];
        $settings = [];
        foreach ($declared as $name => $property) {
            if (!($property instanceof \AA_Property)) {
                continue;
            }
            if (!Registry::isEditable($property)) {
                if (isset($stored[$name])) {
                    $settings[(string) $name] = $stored[$name];
                }
                continue;
            }
            $value = $this->postedValue($property, $post);
            if ($value !== null) {
                $settings[(string) $name] = $value;
            }
        }
        return $settings;
    }

    /** a refusal for the session: "CODE:detail", and the source's words when it has them
     *  @return array{0: string, 1?: string} */
    private static function refused(ChangeResult $r): array
    {
        return [$r->code . ':' . $r->detail, ...(($r->message === '') ? [] : [$r->message])];
    }

    /** What reset_mapping, mapping and settings did, by DetailPage::handle()'s outcome; '' for any other outcome.
     *  A refusal comes as "CODE:detail" with the source's words in $message (refused()). */
    public static function outcomeHtml(string $code, string $reason, string $message = '', string $sourceUrl = ''): string
    {
        [$refusal, $detail] = explode(':', $reason, 2) + ['', ''];
        return match ($code) {
            'mapping_reset'    => MsgOk(match ($reason) {
                'MARK_ONLY'             => _m('The mapping already is as the source gives it, so only its mark of a mapping edited by hand is dropped: new settings of the source change it again.'),
                'MARK_ONLY_NO_SETTINGS' => _m('The mapping already is as the source gives it, so only its mark of a mapping edited by hand is dropped.'),
                'EMPTIED'               => _m('The mapping is empty again: set on this tab what fills the fields and which of them are the key.'),
                default                 => _m('The mapping is set again from the source. The next run reads the whole source again.'),
            }),
            'mapping_same'     => MsgOk(_m('The mapping is the same as the source gives - nothing changed.')),
            'mapping_busy'     => MsgErr(_m('The mapping was not reset:') . ' ' . safe(DetailPage::busyText($reason, false))),
            'mapping_refused'  => MsgErr(_m('The mapping was not reset:') . ' ' . safe(Definition::refusal($refusal, $detail, $message)) . self::settingsPointer($refusal, false, $detail, $sourceUrl)),
            'mapping_saved'    => MsgOk(($reason === 'NO_SETTINGS')
                ? _m('The mapping is saved. The next run reads the whole source again.')
                : _m('The mapping is saved. New settings of the source no longer change it. The next run reads the whole source again.')),
            'mapping_unchanged' => MsgOk(_m('The mapping is the same as stored - nothing changed.')),
            'mapping_stale', 'mapping_in_the_way', 'mapping_not_saved' => MsgErr(safe(self::mappingOutcomeText($code, $reason, $message))),
            'mapping_field_added' => '',
            'settings_saved'   => MsgOk(match ($reason) {
                'MAPPING_KEPT'    => _m('The settings are saved; the mapping edited by hand stays as it is.'),
                'MAPPING_BY_HAND' => _m('The settings are saved.'),
                'MAPPING_EMPTIED' => _m('The source is changed and the mapping is empty: set it on the tab Mapping to fields.'),
                default           => _m('The settings are saved and the mapping is set again from the source.'),
            }
                . (str_contains($message, 'RUN_ENDED') ? ' ' . _m('The run that was open is ended.') : '')
                . (str_contains($message, 'REREADS') ? ' ' . _m('The next run reads the whole source again.') : '')),
            'settings_same'    => MsgOk(_m('The settings are the same as stored - nothing changed.')),
            'settings_refused' => MsgErr(_m('The settings were not saved:') . ' ' . safe(Definition::refusal($refusal, $detail, $message))),
            'settings_stale'   => MsgErr(safe(Definition::refusal('STALE'))),
            'no_source'        => MsgErr(_m('Choose a source.')),
            'basics_saved'     => MsgOk(_m('The name is saved.'))
                . (($reason === 'UNPLANNED') ? MsgErr(safe(_m('A planned task of the slice calls the import by its old name "%1" and no longer starts it. Put the new name into the task, or give the import its old name back.', [$message]))) : ''),
            'basics_same'      => MsgOk(_m('The name is the same as stored - nothing changed.')),
            'enabled_saved'    => MsgOk(($reason === 'ON') ? _m('Planned starts are switched on.') : _m('Planned starts are switched off. By hand the import starts as before.')),
            'basics_stale'     => MsgErr(_m('The import was not saved: it changed meanwhile. The page shows it as it is now - set it again.')),
            'basics_refused'   => MsgErr(_m('The import was not saved:') . ' ' . safe(Definition::refusal($refusal, $detail, $message))),
            default            => '',
        };
    }

    /** Why a save of the mapping did not save, by DetailPage::handle()'s outcome, as plain text - also
     *  for the form shown again with the post; '' for any other outcome */
    public static function mappingOutcomeText(string $code, string $reason, string $message = ''): string
    {
        return match ($code) {
            'mapping_stale'      => ($reason === 'NO_HASH')
                ? _m('The form did not say which mapping it was made from, so nothing was saved. Check it and save again.')
                : _m('The mapping was changed meanwhile, so it was not saved. The form shows what you sent; where it differs from what is saved now, the saved value is shown under it. Check them and save again.'),
            'mapping_in_the_way' => _m('The mapping was not saved:') . ' ' . DetailPage::busyText($reason, false) . ' ' . _m('The form keeps what you sent.'),
            'mapping_not_saved'  => _m('The mapping was not saved:') . ' ' . self::mappingRefusalText($reason, $message),
            default              => '',
        };
    }

    /** Where to fix what refused an action, for the refusals the settings or the source cause; ''
     *  for others. $start: a start or Continue by hand - a planned start does not check the settings
     *  for its user, so it goes on.
     *  @param string $detail of the refusal - a mapping without a key gets it from the settings
     *  @param string $url the tab with the settings; '' = it is only named */
    public static function settingsPointer(string $code, bool $start, string $detail = '', string $url = ''): string
    {
        $tab    = ($url === '') ? _m('Source') : '<a href="' . safe($url) . '">' . _m('Source') . '</a>';
        $no_key = ($code === 'MAPPING') && in_array('NO_KEY', Mapping::splitProblems($detail), true);
        return match (true) {
            $start && in_array($code, ['SETTINGS', 'SLICE'], true)
                => ' ' . _m('Planned starts still run with the stored settings; to run the import by hand, change them on the tab %1.', [$tab]),
            !$start && ($no_key || in_array($code, ['SETTINGS', 'SLICE', 'NO_MAPPING', 'SOURCE'], true))
                => ' ' . _m('Change the settings or the source on the tab %1.', [$tab]),
            default => '',
        };
    }

    // ------------------------------------------------------------ settings

    /**
     * The source and its settings - the one place where they change - and the keys it needs. Picking
     * another source only shows its settings (?source=); one save then changes both, so the state is
     * dropped once and no definition is left with a source but without its settings.
     * @param mixed $chosen the source picked, from the request; anything else = the current one
     */
    public function settingsHtml(mixed $chosen = null): string
    {
        $current = $this->def->sourceType();
        $type    = (is_string($chosen) && isset(Registry::sources()[$chosen])) ? $chosen : $current;
        $html    = '<div class="aa-import-rows">' . $this->sourceChoiceHtml($type) . $this->settingsFormHtml($type) . '</div>';
        return DetailPage::section('settings', _m('Where the import takes the data from'), $html, false);
    }

    /** The source as a fact - it was chosen when the import was made - with what it is in a sentence
     *  and, one click away, a GET form to change it: picking a source only shows its settings. Open
     *  while another one is picked. */
    private function sourceChoiceHtml(string $type): string
    {
        $current = $this->def->sourceType();
        $about   = isset(Registry::sources()[$current]) ? Definition::sourceDescription($current) : _m('This source is not available.');
        $fact    = '<p class="aa-import-sourceline"><strong>' . safe(Definition::sourceName($current)) . '</strong>' . (($about === '') ? '' : ' &ndash; ' . safe($about)) . '</p>';
        // the current source stays listed even when he could not choose it, as it is what the import has
        $sources = array_keys(Definition::sourcesFor($this->uid) + array_intersect_key(Registry::sources(), [$current => true]));
        if (!$this->writesExpressions()) {
            // an editor's import may have only a source he could manage
            $sources = array_values(array_filter($sources, fn(string $t): bool => ($t === $current) || ($this->def->manageRefusal($this->uid, $t) === null)));
        }
        if (array_diff($sources, [$current]) === []) {
            return DetailPage::rowHtml(_m('Kind of source'), $fact);
        }
        $options = '';
        foreach ($sources as $t) {
            $options .= '<option value="' . safe($t) . '"' . (($t === $type) ? ' selected' : '') . '>' . safe(Definition::sourceName($t)) . (($t === $current) ? ' ' . _m('(current)') : '') . '</option>';
        }
        // a GET form drops the query of its action: the parameters of the page go as fields
        [$path, $query] = explode('?', DetailPage::urlOf($this->def, ['tab' => 'source']), 2) + ['', ''];
        parse_str($query, $params);
        $hidden = '';
        foreach ($params as $name => $value) {
            $hidden .= is_string($value) ? DetailPage::hiddenInput((string) $name, $value) : '';
        }
        return DetailPage::rowHtml(_m('Kind of source'), $fact . '<details id="aa-import-change-source" class="aa-import-more"' . ((($type === $current) && isset(Registry::sources()[$current])) ? '' : ' open') . '><summary>' . _m('Change the kind of source') . '</summary>'
            . '<form method="get" action="' . safe($path) . '" class="aa-import-source">' . $hidden
            . '<label>' . _m('Source') . ' <select name="source">' . $options . '</select></label> '
            . '<button type="submit">' . _m('Show its settings') . '</button>'
            . (($type === $current) ? '' : ' <a href="' . safe(DetailPage::urlOf($this->def, ['tab' => 'source'])) . '">' . _m('Keep the current source') . '</a>')
            . '</form></details>');
    }

    /** the settings of source $type, filled with the stored ones when it is the current source */
    private function settingsFormHtml(string $type): string
    {
        $current = $this->def->sourceType();
        if (!isset(Registry::sources()[$type])) {
            return DetailPage::rowHtml(_m('Settings'), _m('This source is not available, so its settings cannot be shown. Choose another kind of source above.'));
        }
        $change = ($type !== $current);
        $note   = '';
        try {
            $stored = $change ? [] : Definition::settingsOf($this->def->snapshot());
        } catch (SourceRefused) {
            $stored = [];
            $note   = '<div class="aa-err">' . _m('The stored settings cannot be read; saving the form stores them again.') . '</div>';
        }
        $declared = Registry::declaredSettings($type);
        if ($declared === null) {
            // a page that only reads logs nothing - a save asks the source again and logs it; a missing key may be the cause
            return '<div class="aa-err">' . _m('The source did not describe its settings, so they cannot be changed now.') . '</div>' . $this->keysHtml($type);
        }
        $fields = $this->fieldsHtml($declared, $stored, $this->keysHtml($type));
        // nothing to set and nothing to repair: no form whose button would save nothing
        if (!$change && ($note === '') && !array_filter($declared, static fn(mixed $p): bool => $p instanceof \AA_Property)) {
            return $fields;
        }
        $why = $this->manageWhy($change ? $type : null);
        $byHand = Definition::sourceMappingByHand($type);
        // the page knows whether a run is open: nothing is said of one, nor asked, when there is none
        $open   = $this->runIsOpen();
        $names  = [safe(Definition::sourceName($current)), safe(Definition::sourceName($type))];
        if ($change && $byHand) {
            $what    = $this->hasMappingRows() ? _m('You are changing the source from %1 to %2. Saving empties the mapping: the new source gives none, it is set on the tab Mapping to fields.', $names) : _m('You are changing the source from %1 to %2.', $names);
            $confirm = $this->hasMappingRows() ? _m('Change the source? The mapping is emptied.') : '';
            $button  = _m('Change the source and save');
        } elseif ($change) {
            $what    = _m('You are changing the source from %1 to %2. Saving takes the mapping from the new source.', $names);
            $confirm = $this->hasMappingRows() ? _m('Change the source? The mapping comes from the new source.') : '';
            $button  = _m('Change the source and save');
        } elseif ($byHand) {
            $what    = '';
            $confirm = '';
            $button  = _m('Save the settings');
        } elseif ($this->def->isMappingEdited()) {
            $what    = _m('The mapping was edited by hand, so the settings no longer change it - they are used for the mapping only by "Reset mapping from the source".');
            $confirm = '';
            $button  = _m('Save the settings');
        } else {
            $what    = _m('Changed settings set the mapping again from the source.');
            $confirm = '';
            $button  = _m('Save the settings');
        }
        if ($open) {
            $what    = trim($what . ' ' . _m('A run of the import is open now: saving changed settings ends it.'));
            $confirm = trim((($confirm === '') ? _m('Save the settings?') : $confirm) . ' ' . _m('A run of the import is open now: if the settings changed, it ends.'));
        }
        if ($this->remembersSource()) {
            $what = trim($what . ' ' . _m('After a save of changed settings the next run reads the whole source again.'));
        }
        if (!$change && Definition::sourceIs($current, Cataloged::class)) {
            $what .= ' ' . _m('What the last check read of the catalog of the source is dropped too, until the next check.');
        }
        return '<form' . htmlattr(['method' => 'post', 'action' => DetailPage::urlOf($this->def, ['tab' => 'source']), 'class' => 'aa-import-settings', 'data-aa-confirm' => $confirm]) . '>'
            . DetailPage::tokenFields(DetailPage::tokenPurpose($this->id()), 'settings') . DetailPage::hiddenInput('source', $type) . DetailPage::hiddenInput('stored', Service::settingsHash($this->def))
            . $note . $fields
            // one bar: the form asks before it is sent, and Ctrl+S with two bars would ask twice
            . DetailPage::saveButtonsHtml($button, $why, DetailPage::urlOf($this->def, ['tab' => 'source']))
            . ((trim($what) === '') ? '' : '<p class="aa-import-sub">' . trim($what) . '</p>') . DetailPage::whyHtml($why)
            . '</form>';
    }

    /** whether a run of the import is unfinished now - a save of changed settings would end it */
    private function runIsOpen(): bool
    {
        return ($this->busy !== null) && (($this->busy)()['where'] !== '');
    }

    /** Whether the import remembers what it read of the source - it imported once, or the state of the
     *  source is recorded (a baseline writes it without an import). A save of changed settings drops it:
     *  the next run, also one of changed streams only, reads the whole source again. */
    private function remembersSource(): bool
    {
        if (Run::newestIds($this->id())[1] !== null) {
            return true;
        }
        // a check only notes when it asked the stream: nothing a run would read less by
        foreach (StreamState::forDefinition($this->id())?->streams() ?? [] as $stream) {
            if (array_intersect_key($stream, ['v' => 0, 'imported' => 0, 'baseline' => 0])) {
                return true;
            }
        }
        return false;
    }

    /** whether a change of the source would throw away rows of the mapping */
    private function hasMappingRows(): bool
    {
        try {
            return $this->def->mapping()->rows !== [];
        } catch (SourceRefused) {
            return false;
        }
    }

    /**
     * The name of the import, with the save bar of the administration - the first thing of the page.
     * Shown for every import, whatever state its source is in: a broken one can still be renamed.
     */
    public function basicsHtml(): string
    {
        $content = (new \AA_Content())->setId($this->id());
        $form    = new \AA_Form();
        $name    = self::nameProperty();
        $content->setAaValue($name->getId(), new \AA_Value((string) $this->def->getName()));
        $name->addPropertyFormrows($form);
        $why = $this->manageWhy(null);
        $url = DetailPage::urlOf($this->def, ['tab' => DetailPage::TABS[0]]);
        return DetailPage::section(
            'basics',
            _m('Name'),
            '<form method="post" action="' . safe($url) . '" class="aa-import-settings aa-import-rows">'
            . DetailPage::tokenFields(DetailPage::tokenPurpose($this->id()), 'basics') . DetailPage::hiddenInput('stored', Service::basicsHash($this->def))
            . $form->getRowsHtml($content)
            . DetailPage::saveButtonsHtml(_m('Save'), $why, $url)
            . DetailPage::whyHtml($why)
            . '</form>',
            false,
        );
    }

    /**
     * The switch of the planned starts, one button: what it does now is said beside it. '' for an
     * import fed by a file - no plan starts it.
     */
    public function switchHtml(): string
    {
        if (!self::hasSwitch($this->def)) {
            return '';
        }
        $on  = $this->def->isEnabled();
        $why = $this->manageWhy(null);
        return '<form method="post" action="' . safe(DetailPage::urlOf($this->def, ['tab' => DetailPage::TABS[0]])) . '" class="aa-import-actions aa-import-switch">'
            . DetailPage::tokenFields(DetailPage::tokenPurpose($this->id()), 'enabled') . DetailPage::hiddenInput('stored', Service::basicsHash($this->def))
            . DetailPage::hiddenInput('enabled', $on ? '0' : '1')
            . DetailPage::button($on ? _m('Switch planned starts off') : _m('Switch planned starts on'), $why, ['class' => 'aa-import-quiet aa-once'])
            . DetailPage::whyHtml($why)
            . ' <small>' . ($on ? _m('Planned tasks then stop starting the import; by hand it starts as before.') : _m('Planned tasks then start the import again.')) . '</small>'
            . '</form>';
    }

    /** @param array<mixed> $properties of the source  @param array<string, string> $stored
     *  @param string $keys the row of the access keys: it goes right under the address they open - the setting "url" - else last */
    private function fieldsHtml(array $properties, array $stored, string $keys = ''): string
    {
        $content = (new \AA_Content())->setId($this->id());
        $html    = '';
        $settings = array_filter($properties, static fn(mixed $p): bool => $p instanceof \AA_Property);
        if (!$settings) {
            return DetailPage::rowHtml(_m('Settings'), _m('The source has no settings.')) . $keys;
        }
        $after   = isset($settings['url']) ? 'url' : array_key_last($settings);
        foreach ($settings as $name => $property) {
            if (!Registry::isEditable($property)) {
                $shown = isset($stored[$name]) && !$property->isSecret();   // a secret stored anyway is not shown
                $html .= DetailPage::rowHtml(safe((string) $property->getName()), $shown ? '<code>' . safe($stored[$name]) . '</code>' : '--') . (($name === $after) ? $keys : '');
                continue;
            }
            $default   = Service::settingDefault($property);
            $validator = $property->getValidator();
            if (isset($stored[$name])) {
                $content->setAaValue($property->getId(), new \AA_Value($stored[$name]));
            } elseif ($default !== null) {
                // a blank setting is not stored, so its default is what the source reads
                $content->setAaValue($property->getId(), new \AA_Value($default));
            }
            $widget = null;
            if ($property->defaultWidget() instanceof CodWidget) {
                // a plain text area: a setting holds lines of data, which the code editor would colour as HTML -
                // as plain text even while empty, when the property's default would make it HTML
                $property = clone $property;
                $property->content_type_switch_default = 0;
                $widget   = new TxtWidget(['rows' => 6]);
            } elseif (!$property->isMulti() && $property->getConstants() && !($validator instanceof \AA_Validate_Enum)) {
                // constants that do not bind the value are presets of a text field: another value can be typed
                $widget = new PreWidget(['const_arr' => $property->getConstants()]);
            }
            $form = new \AA_Form();
            $property->addPropertyFormrows($form, $widget);
            $html .= $form->getRowsHtml($content) . (($name === $after) ? $keys : '');
        }
        return $html;
    }

    /** The keys source $type needs: set, missing or damaged, to all who see the page. The end of a set
     *  key - still a part of it - and the constants to define only to a superadmin; a key never. */
    private function keysHtml(string $type): string
    {
        if (!isset(Registry::sources()[$type])) {
            return '';
        }
        $keys = Definition::sourceKeys($type);
        // not "Keys": the mapping matches items by fields, another thing
        $name = _m('Access keys');
        if ($keys === null) {
            return DetailPage::rowHtml($name, _m('The source did not say which keys it needs.'));
        }
        // most sources need none: nothing to show
        if (!$keys) {
            return '';
        }
        $super = IsSuperadmin();
        $heads = $super ? [_m('Key'), _m('State'), _m('Hint')] : [_m('Key'), _m('State')];
        $rows  = '';
        foreach ($keys as [$vendor, $context]) {
            $state = self::keyState($vendor, $context);
            $rows .= '<tr><td><code>' . safe($vendor) . '</code>' . (($context === '') ? '' : ' <code>' . safe($context) . '</code>') . '</td>'
                . '<td>' . match ($state) {
                    'set'     => _m('Key is set'),
                    'damaged' => _m('Key is damaged'),
                    default   => _m('Key is missing'),
                } . '</td>'
                . ($super ? '<td>' . safe(self::keyHint($vendor, $context, $state)) . '</td>' : '')
                . '</tr>';
        }
        return DetailPage::rowHtml($name, '<table class="aa-import-keys"><thead><tr><th scope="col">' . implode('</th><th scope="col">', $heads) . '</th></tr></thead><tbody>' . $rows . '</tbody></table>'
            . '<p class="aa-import-sub">' . _m('The administrator of the server sets the keys in config.php, never here. Without its key the source fails when it needs it; a damaged key holds a line break and is never sent.') . '</p>');
    }

    /** set, missing or damaged - a damaged key would put a line break into a request */
    private static function keyState(string $vendor, string $context): string
    {
        if (!Store::has($vendor, $context)) {
            return 'missing';
        }
        try {
            Store::resolve($vendor, $context);
        } catch (\UnexpectedValueException) {
            return 'damaged';
        }
        return 'set';
    }

    /** for a superadmin: the end of a set key or the constant of a damaged one; for a missing one,
     *  the constants that would hold it */
    private static function keyHint(string $vendor, string $context, string $state): string
    {
        return ($state === 'missing')
            ? _m('define one of %1 in config.php', [implode(', ', Store::names($vendor, $context))])
            : Store::describe($vendor, $context);
    }

    /** @return array<string, string> the stored settings; [] when they cannot be read */
    private function storedSettings(): array
    {
        try {
            return Definition::settingsOf($this->def->snapshot());
        } catch (SourceRefused) {
            return [];
        }
    }

    // ------------------------------------------------------------ mapping

    /**
     * The mapping: a form (MappingEditor) for whoever may manage the import, the rows as text for
     * others - its expressions are never expanded - and its reset from the source. Says whether the
     * mapping is the source's or edited by hand.
     * @param mixed $sample which item of the newest dry run the form shows, from the request
     * @param array<mixed> $posted the values of a refused post of the form, shown instead of the stored ones
     * @param string $error why that post was refused, plain text
     * @param bool $stale that post was refused because the mapping was saved meanwhile
     */
    public function mappingHtml(mixed $sample = null, array $posted = [], string $error = '', bool $stale = false): string
    {
        $hasSource = isset(Registry::sources()[$this->def->sourceType()]);
        $manageWhy = $this->manageWhy(null);
        // a source that gives no mapping has nothing to reset it from
        $byHand    = Definition::sourceMappingByHand($this->def->sourceType());
        $resetWhy  = $hasSource ? $manageWhy : DetailPage::reasonText('NO_SOURCE');
        $busy      = (($manageWhy === '') && $this->busy) ? ($this->busy)() : ['why' => '', 'goesOn' => false, 'where' => ''];
        $resetWhy  = ($resetWhy === '') ? $busy['why'] : $resetWhy;
        // the mapping as stored now: the form carries it, and it tells whether the dry run ran with it
        $hash      = ($manageWhy === '') ? Service::mappingHash($this->def) : '';
        $editor    = ($manageWhy === '') ? $this->editor(...$this->newestPairs($hash)) : null;
        $origin    = match (true) {
            $byHand                          => '',
            !$this->hasSettings()            => $this->def->isMappingEdited() ? _m('The mapping was edited by hand.') : _m('The mapping is as the source gives it.'),
            $this->def->isMappingEdited()    => _m('The mapping was edited by hand, so new settings of the source no longer change it.'),
            default                          => _m('The mapping is as the source gives it for the stored settings.'),
        };
        try {
            $mapping = $this->def->mapping();
            // stored bins that are no mask leave the mapping unreadable, also for the form
            $keyBins = $this->def->keyBins();
            if ($editor !== null) {
                // a run in the way refuses a save as it refuses a start: said before the work, with the way out
                $noSource = $hasSource ? $busy['why'] : DetailPage::reasonText('NO_SOURCE');
                $off  = $busy + ['dry' => $noSource, 'run' => $noSource, 'reset' => $resetWhy];
                // a form shown again keeps the hash of the mapping it was made from
                $hash = is_string($posted['stored'] ?? null) ? $posted['stored'] : $hash;
                $n    = DetailPage::positiveInt($sample) ?? 1;
                return DetailPage::section('sourcecols', _m('Columns of the source'), $editor->columnsHtml($mapping, $n), false)
                    . DetailPage::section('mapping', _m('What the import fills the fields of the slice with'), $editor->formHtml($mapping, $hash, $n, $posted, $error, $off, $stale)
                        . ($byHand ? '' : '<p class="aa-import-sub">' . $origin . ' ' . $this->resetHelp() . '</p>'), false);
            }
            $html = (($origin === '') ? '' : '<p class="aa-import-origin">' . $origin . '</p>') . $this->mappingRowsHtml($mapping) . self::mappingFactsHtml($mapping, $keyBins);
        } catch (SourceRefused) {
            $unreadable = true;
            $html       = '<div class="aa-err">' . ($byHand ? _m('The mapping of the import cannot be read. Reset it and set it again.') : _m('The mapping of the import cannot be read. Reset it from the source.')) . '</div>';
        }
        // the mapping of the source may hold expressions: not reset by an editor
        if (!$this->writesExpressions()) {
            return DetailPage::section('mapping', _m('What the import fills the fields of the slice with'), $html . (($manageWhy === '') ? '' : '<p class="aa-import-why aa-import-whybox">' . safe($manageWhy) . '</p>'), false);
        }
        $form = fn(string $confirm, string $button): string => '<form method="post" action="' . safe(DetailPage::urlOf($this->def, ['tab' => 'mapping'])) . '" class="aa-import-actions" data-aa-confirm="' . safe($confirm) . '">'
            . DetailPage::tokenFields(DetailPage::tokenPurpose($this->id()), 'reset_mapping') . DetailPage::button($button, $resetWhy, []) . DetailPage::whyHtml($resetWhy) . '</form>';
        $html .= match (true) {
            !$byHand                 => $form(self::resetConfirm(), _m('Reset mapping from the source')) . '<p class="aa-import-sub">' . $this->resetHelp() . '</p>',
            // a mapping set on the page has nothing to be reset from; one that cannot be read starts empty again
            isset($unreadable)       => $form(_m('Reset the mapping? It cannot be read, so it starts empty and is set again on this tab.'), _m('Reset the mapping')),
            default                  => '',
        };
        return DetailPage::section('mapping', _m('What the import fills the fields of the slice with'), $html, false);
    }

    /** what the reset of the mapping asks before it replaces the stored one; plain text */
    public static function resetConfirm(): string
    {
        return _m('Reset the mapping from the source? Everything set on this tab - the rows, the key, what happens to an item already in the slice, the filter and the checks - is replaced by what the source gives.');
    }

    private function resetHelp(): string
    {
        return $this->hasSettings()
            ? _m('Reset mapping from the source replaces everything set on this tab - the rows, the key, what happens to an item already in the slice, the filter and the checks - by what the source gives for the stored settings. After a new mapping the next run reads the whole source again. Saving or resetting is refused while a run is open, stopped by an error or still finishing.')
            : _m('Reset mapping from the source replaces everything set on this tab - the rows, the key, what happens to an item already in the slice, the filter and the checks - by what the source gives. After a new mapping the next run reads the whole source again. Saving or resetting is refused while a run is open, stopped by an error or still finishing.');
    }

    /** whether the settings of the source may make its mapping: it has some and gives a mapping; a source
     *  that cannot say now (missing, its code failed) counts as having them, as the texts said before */
    private function hasSettings(): bool
    {
        $type = $this->def->sourceType();
        return (Registry::declaredSettings($type) !== []) && !Definition::sourceMappingByHand($type);
    }

    /** the form of the mapping over the slice of the import; null when the slice cannot be read
     *  @param list<array{source: array<string, string>, names?: list<string>, result: ?array<string, list<string>>, why: string}> $pairs
     *         of a dry run the form shows; none for a form that only reads a post
     *  @param bool $current the dry run ran with the mapping and the settings the definition has now
     *  @param bool $columns it read the source with the settings the definition has now */
    private function editor(array $pairs = [], bool $current = false, bool $columns = true): ?MappingEditor
    {
        $slice = \AA_Slice::getModule(strtolower((string) $this->def->getOwnerId()));
        $admin = $this->writesExpressions();
        $kinds = $admin ? MappingEditor::KINDS : array_values(array_diff(MappingEditor::KINDS, ['expr']));
        return ($slice instanceof \AA_Slice) ? new MappingEditor($this->def, $slice, $pairs, $current, $kinds, $columns, $admin) : null;
    }

    /** Whether the user writes expressions and the passwords of readers into the mapping: whoever imports into
     *  the slice. An editor of its items gets a form of columns and fixed texts - the run of a file goes in his rights. */
    private function writesExpressions(): bool
    {
        return Definition::mayImportInto($this->uid, strtolower((string) $this->def->getOwnerId()));
    }

    /** What the mapping is written from: the pairs of the newest finished dry run of the source and settings
     *  the definition has - they show the result too; else the rows its newest check read (no result, see
     *  Run::SOURCE_ONLY); else those of a dry run of other settings. One of them, never a mix. And whether
     *  they are of the mapping of hash $hash and the settings the definition has now, and whether of these settings.
     *  @param string $hash Service::mappingHash() of the definition
     *  @return array{0: list<array{source: array<string, string>, names?: list<string>, result: ?array<string, list<string>>, why: string}>, 1: bool, 2: bool} */
    private function newestPairs(string $hash): array
    {
        [, , $dryId, $checkId, $overId] = Run::newestIds($this->id());
        $masked   = $this->def->passwordColumns();
        // the columns of another source would be offered as this one's
        $ofSource = fn(?string $runId): ?Run => (($run = ($runId === null) ? null : Run::get($runId)) && (($run->snapshot()['source'] ?? '') === $this->def->sourceType())) ? $run : null;
        // the run keeps a copy of the mapping and the settings it ran with
        $usable   = fn(?Run $run): ?Run => (($run !== null) && hash_equals(Service::settingsHash($this->def), Service::settingsHash($run)) && $run->pairs()) ? $run : null;
        $old      = $ofSource($dryId);
        $dry      = $usable($old);
        // a check that failed only on the columns the mapping names read the rows too
        $check    = $usable($ofSource($overId)) ?? $usable($ofSource($checkId));
        // the file may have got other columns since the dry run: then the newer check tells the truth
        $newer    = ($check !== null) && ($dry !== null) && ((int) $check->getProperty('started') > (int) $dry->getProperty('started'))
            && (self::columnsOf($check->pairs()) !== self::columnsOf($dry->pairs()));
        if (($dry !== null) && !$newer) {
            return [$dry->pairs($masked), hash_equals($hash, Service::mappingHash($dry)), true];
        }
        if ($check !== null) {
            return [$check->pairs($masked), true, true];
        }
        return ($old === null) ? [[], false, true] : [$old->pairs($masked), false, false];
    }

    /** @param list<array{source: array<string, string>, names?: list<string>, result: ?array<string, list<string>>, why: string}> $pairs
     *  @return list<string> the columns the rows have, sorted */
    private static function columnsOf(array $pairs): array
    {
        $names = [];
        foreach ($pairs as $pair) {
            $names += array_fill_keys(array_map('strval', $pair['names'] ?? array_keys($pair['source'])), true);
        }
        ksort($names, SORT_STRING);
        return array_map('strval', array_keys($names));
    }

    /** the bins of an AA_BIN_* mask by name; null = as the source says */
    public static function binsText(?int $bins): string
    {
        if ($bins === null) {
            return _m('as the source says');
        }
        $names = [\AA_BIN_ACTIVE => _m('Active'), \AA_BIN_PENDING => _m('Pending'), \AA_BIN_EXPIRED => _m('Expired'), \AA_BIN_HOLDING => _m('Holding'), \AA_BIN_TRASH => _m('Trash')];
        return implode(', ', array_filter($names, static fn(int $bin): bool => ($bins & $bin) !== 0, ARRAY_FILTER_USE_KEY));
    }

    /** the rows of the mapping: target, transformation, parameters - all as text */
    private function mappingRowsHtml(Mapping $mapping): string
    {
        if (!$mapping->rows) {
            return '<p class="aa-empty-note">' . _m('The mapping has no rows.') . '</p>';
        }
        $slice = \AA_Slice::getModule(strtolower((string) $this->def->getOwnerId()));
        $heads = [_m('Target'), _m('Transformation'), _m('Parameters')];
        $html  = '<table class="aa-import-mapping"><thead><tr><th scope="col">' . implode('</th><th scope="col">', $heads) . '</th></tr></thead><tbody>';
        foreach ($mapping->rows as $row) {
            $params = [];
            foreach ($row['p'] as $name => $value) {
                $params[] = '<code>' . safe((string) $name) . '</code> <code>' . safe($value) . '</code>';
            }
            $param = str_starts_with($row['to'], 'param:');
            $name  = (!$param && ($slice instanceof \AA_Slice)) ? (string) $slice->getField($row['to'])?->getName() : '';
            $html .= '<tr><td>' . (($name === '') ? '' : safe($name) . ' ') . '<code>' . safe($row['to']) . '</code>'
                . ($param ? ' <small>' . _m('the field the job parameter names') . '</small>' : '') . '</td>'
                . '<td><code>' . safe($row['t']) . '</code></td>'
                . '<td>' . implode('<br>', $params) . '</td></tr>';
        }
        return $html . '</tbody></table>';
    }

    /** @param ?int $keyBins Definition::keyBins() */
    private static function mappingFactsHtml(Mapping $mapping, ?int $keyBins): string
    {
        $codes = static fn(array $list, string $glue): string => $list ? implode($glue, array_map(static fn(string $x): string => '<code>' . safe($x) . '</code>', $list)) : '--';
        return DetailPage::factsHtml([
            _m('Key fields')     => match (true) {
                $mapping->idColumn !== '' => _m('None - the item id in the column %1', ['<code>' . safe($mapping->idColumn) . '</code>']),
                $mapping->keyless()       => _m('None - every row is added as a new item'),
                default                   => $codes($mapping->keyFields, ', '),
            },
            _m('Key looks in')   => self::binsText($keyBins),
            _m('Store mode')     => '<code>' . safe($mapping->storeMode) . '</code>',
            _m('Update mode')    => '<code>' . safe(($mapping->updateMode === '') ? 'update' : $mapping->updateMode) . '</code>',
            _m('Silently')       => $mapping->silent ? _m('Yes - no feeding, no notifications, the date of the last edit kept') : _m('No'),
            _m('Validation')     => $codes($mapping->validate, '<br>'),
            _m('After a stream') => $codes(($mapping->afterStream === '') ? [] : [$mapping->afterStream], ''),
            _m('Filter')         => $codes(($mapping->filter === '') ? [] : [$mapping->filter], ''),
        ]);
    }

    /** why the user may not change the definition (to source $source); '' = he may */
    private function manageWhy(?string $source): string
    {
        $code = $this->def->manageRefusal($this->uid, $source);
        return ($code === null) ? '' : Definition::refusal($code);
    }

    private function id(): string
    {
        return (string) $this->def->getId();
    }
}
