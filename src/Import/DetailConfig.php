<?php

declare(strict_types=1);

namespace AA\Import;

use AA\Credential\Store;
use AA\IO\SourceRefused;
use AA\Later\BatchFailed;
use AA\Widget\CodWidget;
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
    /** @param ?\Closure(): string $busy why a run is in the way of a reset ('' = none), asked only when the page is shown */
    public function __construct(private readonly Definition $def, private readonly string $uid, private readonly ?\Closure $busy = null) {}

    // ------------------------------------------------------------ actions

    /** @return array{0: string, 1: string, 2?: string} an outcome of DetailPage::handle() */
    public function resetMapping(): array
    {
        $r = Service::resetMapping($this->def, $this->uid);
        return match ($r->code) {
            'CHANGED' => ['mapping_reset', (($r->detail === 'MARK_ONLY') && !$this->hasSettings()) ? 'MARK_ONLY_NO_SETTINGS' : $r->detail],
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
            ($code === 'DEFINITION') && ($detail === 'STORED')      => _m('The stored mapping cannot be read. Reset it from the source.'),
            $code === 'DEFINITION'                                  => _m('The form sent something it does not offer, so nothing was saved. Reload the page and try again.'),
            $code === 'NO_SLICE'                                    => Mapping::problemText('NO_SLICE'),
            ($code === 'MAPPING') && ($detail === 'KEY_BINS')       => _m('Where the key looks is not a choice of the form.'),
            $code === 'NO_COLUMN'                                   => _m('A row takes its value from a column of the source, but names no column.'),
            $code === 'TOO_LONG'                                    => _m('The mapping is too long to be stored. Shorten its longest texts or expressions.'),
            $code === 'NO_DELIMITER'                                => _m('A row with more values does not say what splits them.'),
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
        try {
            $r = Service::changeSettings($this->def, $source, $this->postedSettings($source, $post), $this->uid, $stored);
        } catch (BatchFailed $e) {
            // the open run cannot be ended by this user
            $r = new ChangeResult($e->reason);
        }
        return match ($r->code) {
            'CHANGED' => ['settings_saved', $r->detail],
            'SAME'    => ['settings_same', ''],
            'STALE'   => ['settings_stale', ''],
            default   => ['settings_refused', ...self::refused($r)],
        };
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
        $fields   = $post['aa']['u' . $this->id()] ?? null;
        $fields   = is_array($fields) ? $fields : [];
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
            $key = rawurlencode(\AA_Fields::getVarFromFieldId((string) $property->getId()));
            if (isset($fields[$key])) {
                $values = Widget::getValue((array) $fields[$key])->getValues();
                $settings[(string) $name] = (count($values) > 1) ? array_values($values) : ($values ? reset($values) : '');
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
    public static function outcomeHtml(string $code, string $reason, string $message = ''): string
    {
        [$refusal, $detail] = explode(':', $reason, 2) + ['', ''];
        return match ($code) {
            'mapping_reset'    => MsgOk(match ($reason) {
                'MARK_ONLY'             => _m('The mapping already is as the source gives it, so only its mark of a mapping edited by hand is dropped: new settings of the source change it again. What the import knew of the streams stays.'),
                'MARK_ONLY_NO_SETTINGS' => _m('The mapping already is as the source gives it, so only its mark of a mapping edited by hand is dropped. What the import knew of the streams stays.'),
                default                 => _m('The mapping is set again from the source. What the import knew of the streams - versions, import times and the last check of the source - is dropped, so the next run reads them all again.'),
            }),
            'mapping_same'     => MsgOk(_m('The mapping is the same as the source gives - nothing changed.')),
            'mapping_busy'     => MsgErr(_m('The mapping was not reset:') . ' ' . safe(DetailPage::busyText($reason, false))),
            'mapping_refused'  => MsgErr(_m('The mapping was not reset:') . ' ' . safe(Definition::refusal($refusal, $detail, $message)) . self::settingsPointer($refusal, false, $detail)),
            'mapping_saved'    => MsgOk(($reason === 'NO_SETTINGS')
                ? _m('The mapping is saved. What the import knew of the streams is dropped, so the next run reads them all again.')
                : _m('The mapping is saved. New settings of the source no longer change it. What the import knew of the streams is dropped, so the next run reads them all again.')),
            'mapping_unchanged' => MsgOk(_m('The mapping is the same as stored - nothing changed.')),
            'mapping_stale', 'mapping_in_the_way', 'mapping_not_saved' => MsgErr(safe(self::mappingOutcomeText($code, $reason, $message))),
            'mapping_field_added' => '',
            'settings_saved'   => MsgOk(($reason === 'MAPPING_KEPT')
                ? _m('The settings are saved; the mapping edited by hand stays as it is. If a run was open, it is ended, and what the import knew of the streams is dropped.')
                : _m('The settings are saved and the mapping is set again from the source. If a run was open, it is ended, and what the import knew of the streams is dropped.')),
            'settings_same'    => MsgOk(_m('The settings are the same as stored - nothing changed.')),
            'settings_refused' => MsgErr(_m('The settings were not saved:') . ' ' . safe(Definition::refusal($refusal, $detail, $message))),
            'settings_stale'   => MsgErr(safe(Definition::refusal('STALE'))),
            'no_source'        => MsgErr(_m('Choose a source.')),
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
     *  @param string $detail of the refusal - a mapping without a key gets it from the settings */
    public static function settingsPointer(string $code, bool $start, string $detail = ''): string
    {
        $link   = '<a href="#aa-import-settings">' . _m('Settings of the source') . '</a>';
        $no_key = ($code === 'MAPPING') && in_array('NO_KEY', Mapping::splitProblems($detail), true);
        return match (true) {
            $start && in_array($code, ['SETTINGS', 'SLICE'], true)
                => ' ' . _m('Planned starts still run with the stored settings; to run the import by hand, change them in %1 below.', [$link]),
            !$start && ($no_key || in_array($code, ['SETTINGS', 'SLICE', 'NO_MAPPING', 'SOURCE'], true))
                => ' ' . _m('Change the settings or the source in %1 below.', [$link]),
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
        $html    = $this->sourceChoiceHtml($type) . $this->settingsFormHtml($type) . $this->keysHtml($type);
        return DetailPage::section('settings', _m('Settings of the source'), $html, false);
    }

    /** The source as a fact - it was chosen when the import was made - and, one click away, a GET
     *  form to change it: picking a source only shows its settings. Open while another one is picked. */
    private function sourceChoiceHtml(string $type): string
    {
        $current = $this->def->sourceType();
        $fact    = '<p class="aa-import-sourceline">' . _m('Source: %1', ['<strong>' . safe(Definition::sourceName($current)) . '</strong>']) . '</p>';
        // the current source stays listed even when he could not choose it, as it is what the import has
        $sources = array_keys(Definition::sourcesFor($this->uid) + array_intersect_key(Registry::sources(), [$current => true]));
        if (array_diff($sources, [$current]) === []) {
            return $fact;
        }
        $options = '';
        foreach ($sources as $t) {
            $options .= '<option value="' . safe($t) . '"' . (($t === $type) ? ' selected' : '') . '>' . safe(Definition::sourceName($t)) . (($t === $current) ? ' ' . _m('(current)') : '') . '</option>';
        }
        // a GET form drops the query of its action: the parameters of the page go as fields
        [$path, $query] = explode('?', DetailPage::urlOf($this->def), 2) + ['', ''];
        parse_str($query, $params);
        $hidden = '';
        foreach ($params as $name => $value) {
            $hidden .= is_string($value) ? DetailPage::hiddenInput((string) $name, $value) : '';
        }
        return $fact . '<details id="aa-import-change-source" class="aa-import-more"' . (($type === $current) ? '' : ' open') . '><summary>' . _m('Change the source') . '</summary>'
            . '<form method="get" action="' . safe($path) . '" class="aa-import-source">' . $hidden
            . '<label>' . _m('Source') . ' <select name="source">' . $options . '</select></label> '
            . '<button type="submit">' . _m('Show its settings') . '</button>'
            . (($type === $current) ? '' : ' <a href="' . safe(DetailPage::urlOf($this->def)) . '">' . _m('Keep the current source') . '</a>')
            . '</form></details>';
    }

    /** the settings of source $type, filled with the stored ones when it is the current source */
    private function settingsFormHtml(string $type): string
    {
        $current = $this->def->sourceType();
        if (!isset(Registry::sources()[$type])) {
            return '<p class="aa-import-why">' . _m('This source is not available, so its settings cannot be shown. Choose another source above.') . '</p>';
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
            // a page that only reads logs nothing - a save asks the source again and logs it
            return '<div class="aa-err">' . _m('The source did not describe its settings, so they cannot be changed now.') . '</div>';
        }
        $fields = $this->fieldsHtml($declared, $stored);
        $why = $this->manageWhy($change ? $type : null);
        if ($change) {
            $what    = _m('You are changing the source from %1 to %2. Saving ends the open run, drops what the import knows of the streams and the catalog, and takes the mapping from the new source.', [safe(Definition::sourceName($current)), safe(Definition::sourceName($type))]);
            $confirm = _m('Change the source? The open run ends, what the import knows of the streams is dropped and the mapping comes from the new source.');
            $button  = _m('Change the source and save');
        } elseif ($this->def->isMappingEdited()) {
            $what    = _m('The mapping was edited by hand, so the settings no longer change it - they are used for the mapping only by "Reset mapping from the source". Saving changed settings ends the open run and drops what the import knows of the streams and the catalog. Unchanged settings change nothing.');
            $confirm = _m('Save the settings? If they changed, the open run ends and what the import knows of the streams is dropped; the mapping edited by hand stays.');
            $button  = _m('Save the settings');
        } else {
            $what    = _m('Saving changed settings ends the open run, drops what the import knows of the streams and the catalog, and sets the mapping again from the source. Unchanged settings change nothing.');
            $confirm = _m('Save the settings? If they changed, the open run ends, what the import knows of the streams is dropped and the mapping is set again from the source.');
            $button  = _m('Save the settings');
        }
        return '<form method="post" action="' . safe(DetailPage::urlOf($this->def)) . '" class="aa-import-settings" data-aa-confirm="' . safe($confirm) . '">'
            . DetailPage::tokenFields(DetailPage::tokenPurpose($this->id()), 'settings') . DetailPage::hiddenInput('source', $type) . DetailPage::hiddenInput('stored', Service::settingsHash($this->def))
            . $note . $fields
            . '<p class="aa-import-why">' . $what . '</p>'
            . DetailPage::button($button, $why, ['class' => 'aa-button-run']) . DetailPage::whyHtml($why)
            . '</form>';
    }

    /** @param array<mixed> $properties of the source  @param array<string, string> $stored */
    private function fieldsHtml(array $properties, array $stored): string
    {
        $content = (new \AA_Content())->setId($this->id());
        $html    = '';
        foreach ($properties as $name => $property) {
            if (!($property instanceof \AA_Property)) {
                continue;
            }
            if (!Registry::isEditable($property)) {
                $html .= '<p class="aa-import-fixed">' . safe((string) $property->getName()) . ': ' . (isset($stored[$name]) ? '<code>' . safe($stored[$name]) . '</code>' : '--') . '</p>';
                continue;
            }
            $default   = Service::settingDefault($property);
            $validator = $property->getValidator();
            if (isset($stored[$name])) {
                $content->setAaValue($property->getId(), new \AA_Value(($validator instanceof EditedAsText) ? $validator->formText($stored[$name]) : $stored[$name]));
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
            }
            $form = new \AA_Form();
            $property->addPropertyFormrows($form, $widget);
            $html .= $form->getRowsHtml($content);
        }
        return ($html === '') ? '<p class="aa-empty-note">' . _m('The source has no settings.') . '</p>' : $html;
    }

    /** The keys source $type needs: set, missing or damaged, to all who see the page. The end of a set
     *  key - still a part of it - and the constants to define only to a superadmin; a key never. */
    private function keysHtml(string $type): string
    {
        if (!isset(Registry::sources()[$type])) {
            return '';
        }
        $keys = Definition::sourceKeys($type);
        // not "Keys": the mapping has key fields, another thing
        $html = '<h3>' . _m('Access keys of the source') . '</h3>';
        if ($keys === null) {
            return $html . '<p>' . _m('The source did not say which keys it needs.') . '</p>';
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
        return $html . '<table class="aa-import-keys"><thead><tr><th scope="col">' . implode('</th><th scope="col">', $heads) . '</th></tr></thead><tbody>' . $rows . '</tbody></table>'
            . '<p><small>' . _m('The administrator of the server sets the keys in config.php, never here. Without its key the source fails when it needs it; a damaged key holds a line break and is never sent.') . '</small></p>';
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
        $resetWhy  = $hasSource ? $manageWhy : DetailPage::reasonText('NO_SOURCE');
        $resetWhy  = (($resetWhy === '') && $this->busy) ? ($this->busy)() : $resetWhy;
        // the mapping as stored now: the form carries it, and it tells whether the dry run ran with it
        $hash      = ($manageWhy === '') ? Service::mappingHash($this->def) : '';
        $editor    = ($manageWhy === '') ? $this->editor(...$this->newestPairs($hash)) : null;
        $origin    = '<p class="aa-import-origin">' . match (true) {
            !$this->hasSettings()            => $this->def->isMappingEdited() ? _m('The mapping was edited by hand.') : _m('The mapping is as the source gives it.'),
            $this->def->isMappingEdited()    => _m('The mapping was edited by hand, so new settings of the source no longer change it.'),
            default                          => _m('The mapping is as the source gives it for the stored settings.'),
        } . '</p>';
        try {
            $mapping = $this->def->mapping();
            // stored bins that are no mask leave the mapping unreadable, also for the form
            $keyBins = $this->def->keyBins();
            if ($editor !== null) {
                $off  = ['dry' => $this->dryWhy($hasSource), 'reset' => $resetWhy];
                // a form shown again keeps the hash of the mapping it was made from
                $hash = is_string($posted['stored'] ?? null) ? $posted['stored'] : $hash;
                $html = $origin . $editor->formHtml($mapping, $hash, DetailPage::positiveInt($sample) ?? 1, $posted, $error, $off, $stale)
                    . '<p><small>' . $this->resetHelp() . '</small></p>';
                return DetailPage::section('mapping', _m('Mapping'), $html, false);
            }
            $html = $origin . $this->mappingRowsHtml($mapping) . self::mappingFactsHtml($mapping, $keyBins);
        } catch (SourceRefused) {
            $html = '<div class="aa-err">' . _m('The mapping of the import cannot be read. Reset it from the source.') . '</div>';
        }
        $html .= '<form method="post" action="' . safe(DetailPage::urlOf($this->def)) . '" class="aa-import-actions" data-aa-confirm="' . safe(self::resetConfirm()) . '">' . DetailPage::tokenFields(DetailPage::tokenPurpose($this->id()), 'reset_mapping')
            . DetailPage::button(_m('Reset mapping from the source'), $resetWhy, []) . DetailPage::whyHtml($resetWhy) . '</form>'
            . '<p><small>' . $this->resetHelp() . '</small></p>';
        return DetailPage::section('mapping', _m('Mapping'), $html, false);
    }

    /** what the reset of the mapping asks before it replaces the stored one; plain text */
    public static function resetConfirm(): string
    {
        return _m('Reset the mapping from the source? The mapping, the key fields, where the key looks, the store mode, the validation, the expression after a stream and the filter are replaced by what the source gives.');
    }

    private function resetHelp(): string
    {
        return $this->hasSettings()
            ? _m('Reset mapping from the source sets the mapping, the key fields, where the key looks, the store mode, the validation, the expression after a stream and the filter again as the source gives them for the stored settings. A new mapping drops what the import knew of the streams, so the next run reads them all again. Saving or resetting is refused while a run is open, stopped by an error or still finishing.')
            : _m('Reset mapping from the source sets the mapping, the key fields, where the key looks, the store mode, the validation, the expression after a stream and the filter again as the source gives them. A new mapping drops what the import knew of the streams, so the next run reads them all again. Saving or resetting is refused while a run is open, stopped by an error or still finishing.');
    }

    /** why a dry run cannot start from the mapping form; '' = it can (Service decides the rest) */
    private function dryWhy(bool $hasSource): string
    {
        return match (true) {
            !$hasSource                                              => DetailPage::reasonText('NO_SOURCE'),
            Definition::sourceUploadable($this->def->sourceType())   => DetailPage::reasonText('NEEDS_FILE'),
            (bool) $this->busy                                       => ($this->busy)(),
            default                                                  => '',
        };
    }

    /** whether the source of the import has settings - only they may make its mapping; a source that
     *  cannot say now (missing, its code failed) counts as having them, as the texts said before */
    private function hasSettings(): bool
    {
        return Registry::declaredSettings($this->def->sourceType()) !== [];
    }

    /** the form of the mapping over the slice of the import; null when the slice cannot be read
     *  @param list<array{source: array<string, string>, names?: list<string>, result: ?array<string, list<string>>, why: string}> $pairs
     *         of a dry run the form shows; none for a form that only reads a post
     *  @param bool $current the dry run ran with the mapping and the settings the definition has now */
    private function editor(array $pairs = [], bool $current = false): ?MappingEditor
    {
        $slice = \AA_Slice::getModule(strtolower((string) $this->def->getOwnerId()));
        return ($slice instanceof \AA_Slice) ? new MappingEditor($this->def, $slice, $pairs, $current) : null;
    }

    /** The pairs of the newest finished dry run of the source the definition has, and whether it ran
     *  with the mapping of hash $hash and the settings the definition has now.
     *  @param string $hash Service::mappingHash() of the definition
     *  @return array{0: list<array{source: array<string, string>, names?: list<string>, result: ?array<string, list<string>>, why: string}>, 1: bool} */
    private function newestPairs(string $hash): array
    {
        $runId = Run::newestDryRunId($this->id());
        $run   = ($runId === null) ? null : Run::get($runId);
        // the columns of another source would be offered as this one's
        if (($run === null) || (($run->snapshot()['source'] ?? '') !== $this->def->sourceType())) {
            return [[], false];
        }
        // the run keeps a copy of the mapping and the settings it ran with
        return [$run->pairs(), hash_equals($hash, Service::mappingHash($run)) && hash_equals(Service::settingsHash($this->def), Service::settingsHash($run))];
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
            _m('Key fields')     => $codes($mapping->keyFields, ', '),
            _m('Key looks in')   => self::binsText($keyBins),
            _m('Store mode')     => '<code>' . safe($mapping->storeMode) . '</code>',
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
