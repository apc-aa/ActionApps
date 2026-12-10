<?php

declare(strict_types=1);

namespace AA\Optimize;

use AA\IO\DB\DB_AA;
use AA\Tts\AudioFiles;
use AA\Tts\Key;
use AA\Tts\Setting;
use AA\Util\Adminlink;
use AA_Slice;

/**
 * Fields read aloud (Insert function "Text to speech") that can not work: no key to pay the service with,
 * a directory the audio can not be stored in, shown in the edit form (saving the form empties the field),
 * or parameters cut by a narrow column. A LIKE scan over all field definitions, hence extended.
 */
class CheckTtsFields extends AbstractOptimize
{
    public const KEY_OK      = 'ok';
    public const KEY_NONE    = 'none';
    public const KEY_DAMAGED = 'damaged';

    public static function name(): string
    {
        return _m('Fields read aloud');
    }

    public static function description(): string
    {
        return _m('Lists the fields with the Insert function Text to speech that can not work: without a key of the service, with an upload directory that can not be written, shown in the edit form, or with parameters the database cuts at 255 characters.');
    }

    public static function types(): array
    {
        return [self::CHECK_EXTENDED];
    }

    public static function category(): string
    {
        return 'feeds';
    }

    public static function actions(): array
    {
        return ['test'];
    }

    public function findings(): array
    {
        $fields = [];
        $stored = [];   // slice id => is a stored slice
        foreach (DB_AA::select([], 'SELECT LOWER(HEX(`slice_id`)) AS sid, `id` FROM `field`', [['input_insert_func', 'tts', 'BEGIN']]) as $row) {
            $sid = (string) $row['sid'];
            if (!($stored[$sid] ??= AA_Slice::isStoredSlice($sid))) {
                continue;
            }
            $slice = AA_Slice::getModule($sid);
            if (!$slice instanceof AA_Slice) {
                continue;
            }
            $field = $slice->getField((string) $row['id']);
            // the prefix matches "ttsx" too - only the field the converter reads counts
            if (($field === null) || (Setting::ofField($field) === null)) {
                continue;
            }
            $fields[] = [
                'slice'    => $sid,
                'field'    => (string) $row['id'],
                'shown'    => (bool) $field->getProperty('input_show'),
                'key'      => self::keyState($sid, (string) $row['id']),
                'writable' => AudioFiles::ofSlice($slice)?->writable() ?? false,
            ];
        }
        return self::findingsFor($fields, FieldInsertFuncColumn::narrow(), static fn(string $module_id, bool $link): string => AA_Slice::getModuleNameSafe($module_id, $link));
    }

    /** one of the KEY_* constants - the key itself never leaves Key::of() */
    private static function keyState(string $slice_id, string $field_id): string
    {
        try {
            return (Key::of($slice_id, $field_id) === null) ? self::KEY_NONE : self::KEY_OK;
        } catch (\UnexpectedValueException) {
            return self::KEY_DAMAGED;
        }
    }

    /**
     * @param list<array{slice: string, field: string, shown: bool, key: string, writable: bool}> $fields the fields read aloud
     * @param ?string                        $narrow the type of field.input_insert_func when it cuts long parameters
     * @param \Closure(string, bool): string $name   module id, as a link => its name, HTML-escaped
     * @return Finding[]
     */
    public static function findingsFor(array $fields, ?string $narrow, \Closure $name): array
    {
        if (!$fields) {
            return [new Finding(Finding::OK, _m('%1: nothing found', [static::name()]))];
        }
        $findings = [];
        if ($narrow !== null) {
            $findings[] = new Finding(
                Finding::WARNING,
                _m('The parameters of the Insert function of a field are cut at 255 characters'),
                evidence: [[_m('Column') => safe("field.input_insert_func $narrow")]],
                advice: _m('A longer text expression would be cut and the shortened one used. Run Repair of "%1" on the page Optimize, or the database update, before the fields get longer parameters.', [FieldInsertFuncColumn::name()]),
                key: 'column',
            );
        }
        $problems = [
            'no-key'      => [static fn(array $f): bool => $f['key'] === self::KEY_NONE, Finding::ERROR, static fn(int $n): string => _m('%1 fields read aloud have no key of the text to speech service', [$n]), _m('Nothing is read aloud. Enter the key of Google Text-to-Speech on the page Keys of services of the slice or of its website, or ask the administrator of the server for one.')],
            'damaged-key' => [static fn(array $f): bool => $f['key'] === self::KEY_DAMAGED, Finding::ERROR, static fn(int $n): string => _m('%1 fields read aloud have a stored key that does not open', [$n]), _m('Nothing is read aloud. Enter the key again on the page Keys of services; State Check of the keys of services says more.')],
            'directory'   => [static fn(array $f): bool => !$f['writable'], Finding::ERROR, static fn(int $n): string => _m('%1 fields read aloud can not store the audio in the upload directory of their slice', [$n]), _m('Let the web server write to the upload directory of the slice, or ask the administrator of the server.')],
            'shown'       => [static fn(array $f): bool => $f['shown'], Finding::WARNING, static fn(int $n): string => _m('%1 fields read aloud are shown in the edit form', [$n]), _m('Saving the item from the form sends the field empty, so the address of the audio is lost till the next conversion. Hide the field in the edit form (Fields of the slice, column Show).')],
        ];
        foreach ($problems as $key => [$has, $severity, $title, $advice]) {
            $evidence = [];
            foreach (array_filter($fields, $has) as $field) {
                $evidence[] = [
                    _m('Slice') => $name($field['slice'], true),
                    _m('Field') => a_href(Adminlink::fieldUrl($field['slice'], $field['field']), safe($field['field'])),
                ];
            }
            if ($evidence) {
                $findings[] = new Finding($severity, $title(count($evidence)), count: count($evidence), evidence: $evidence, advice: $advice, key: $key);
            }
        }
        return $findings ? CheckRunner::sort($findings) : [new Finding(Finding::OK, _m('%1 fields read aloud, all of them can work', [count($fields)]), count: count($fields))];
    }
}
