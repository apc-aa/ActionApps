<?php

declare(strict_types=1);

namespace AA\Import;

use AA;
use AA\IO\Saver;
use AA\IO\SourceRefused;
use AA_Field;
use AA_Slice;
use AA_Transformation;
use AA_Transformation_AddValue;
use AA_Transformation_CopyField;
use AA_Transformation_Exactvalues;
use AA_Transformation_ParseMulti;
use AA_Transformation_Replace;
use AA_Transformation_Setflag;
use AA_Transformation_Value;
use JsonException;

/**
 * How an item of a source becomes an item of the target slice: rows "target <- transformation"
 * in the order the Saver runs them, plus the key, store mode, validation, the expression after
 * a stream and the filter of source items - all the definition takes from Source::defaultMapping().
 *
 * A row's target is a field of the slice, or "param:<name>": the field is then the value of that
 * job parameter (one row serves every indicator of NSZM). That value comes from the data of the
 * source, so it may only name an ordinary field - never one the engine keeps in the item table.
 * No target may be a password, secret or unreadable field - but the hashed password of a reader, set up by
 * whoever manages the feeding of the slice (the $passwords of problems() and forJob()), from a column as it is.
 *
 * Built from stored JSON and from code alike, so the constructor checks the shape; an invalid
 * mapping is SourceRefused('DEFINITION') - the run stops instead of failing on every item.
 */
final class Mapping
{
    /**
     * Without "overwrite" - it drops the fields the import does not fill - and "insert_if_new": it has
     * no key, so a repeated run counts every stored item as an error and a source without item ids
     * stores only its first item ("insert" with key fields stores only what is new; without them, see keyless()).
     */
    public const STORE_MODES = ['update/insert', 'update', 'insert'];

    /** how an item the key finds is updated (Saver::setUpdateMode()); "update" is kept as '' - as a mapping
     *  made before the choice, so a form saved unchanged keeps its mapping and a run its snapshot */
    public const UPDATE_MODES = Saver::UPDATE_MODES;

    /** how an item the key finds is updated: '' (= "update") or another of UPDATE_MODES */
    public readonly string $updateMode;

    private const PARAM          = 'param:';
    private const PARAM_NAME     = '/^[a-z][a-z0-9_]{0,31}\z/';
    private const TRANSFORMATION = '/^[A-Za-z][A-Za-z0-9]{0,63}\z/';
    private const MAX_JSON       = 65536;
    private const MAX_ROWS       = 200;
    /** fields a message names per problem, each cut to FIELD_CHARS */
    private const FIELDS_NAMED = 5;
    private const FIELD_CHARS  = 64;
    /** between the codes and the fields of joinProblems(); no code holds it */
    private const FIELDS_APART = ' | ';

    /**
     * What a row may name, with the parameters the constructor reads without a default.
     * Left out: translate, regexpreplace (evaluate source data as AA expressions), recompute (returns no value).
     * @var array<string, array{class-string<AA_Transformation>, list<string>}>
     */
    private const TRANSFORMATIONS = [
        'value'       => [AA_Transformation_Value::class, ['new_flag', 'new_content']],
        'exactvalues' => [AA_Transformation_Exactvalues::class, ['new_content']],
        'addvalue'    => [AA_Transformation_AddValue::class, ['new_content']],
        'parsemulti'  => [AA_Transformation_ParseMulti::class, ['new_flag', 'source', 'delimiter']],
        'setflag'     => [AA_Transformation_Setflag::class, ['new_flag']],
        'replace'     => [AA_Transformation_Replace::class, ['searchpattern', 'replacestring']],
        'copyfield'   => [AA_Transformation_CopyField::class, ['field2copy']],
    ];

    /**
     * @param list<array{to:string, t:string, p:array<string, string>}> $rows
     * @param list<string> $keyFields
     * @param list<string> $validate
     */
    public function __construct(
        public readonly array $rows,
        public readonly array $keyFields = [],
        public readonly string $storeMode = 'update/insert',
        public readonly array $validate = [],
        public readonly string $afterStream = '',
        /** expression over a source item; '' or 0 leaves the item out (ParamsGrabber). A template - never built from settings or data */
        public readonly string $filter = '',
        /** the column of the source holding the id of the item - the key in place of key fields; '' = none */
        public readonly string $idColumn = '',
        string $updateMode = '',
        /** store without feeding and events, the date of the last edit kept (Saver::setSilent()) */
        public readonly bool $silent = false,
    ) {
        self::checkRows($rows);
        self::checkLists($keyFields, $validate);
        if (!in_array($storeMode, self::STORE_MODES, true)) {
            throw self::refused('unknown store mode');
        }
        if (!mb_check_encoding($idColumn, 'UTF-8')) {
            throw self::refused('the id column is not UTF-8 text');
        }
        if (($idColumn !== '') && ($keyFields !== [])) {
            // two keys could point to two items
            throw self::refused('the item id from a column and key fields');
        }
        if (($updateMode !== '') && !in_array($updateMode, self::UPDATE_MODES, true)) {
            throw self::refused('unknown update mode');
        }
        $this->updateMode = ($updateMode === 'update') ? '' : $updateMode;
    }

    /** only the rows, as the definition stores them in its property "mapping" */
    public static function fromJson(string $json): self
    {
        if (strlen($json) > self::MAX_JSON) {
            throw self::refused('too long');
        }
        try {
            $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw self::refused('not valid JSON');
        }
        if (!is_array($data) || (array_keys($data) !== ['rows']) || !is_array($data['rows']) || !array_is_list($data['rows'])) {
            throw self::refused('expected {"rows":[...]}');
        }
        $rows = [];
        foreach ($data['rows'] as $row) {
            if (!is_array($row) || !is_string($row['to'] ?? null) || !is_string($row['t'] ?? null) || array_diff(array_keys($row), ['to', 't', 'p'])) {
                throw self::refused('a row needs "to" and "t" texts and may have "p"');
            }
            $p = $row['p'] ?? [];
            if (!is_array($p) || (count(array_filter($p, is_string(...))) !== count($p))) {
                throw self::refused('"p" must be an object of texts');
            }
            $rows[] = ['to' => $row['to'], 't' => $row['t'], 'p' => $p];
        }
        return new self($rows);
    }

    public function toJson(): string
    {
        // empty parameters as {} - the stored JSON keeps one shape; ASCII, as object_text is cp1250
        // or utf8mb3 on many installs, where a 4-byte character would break the JSON
        $rows = array_map(static fn(array $row): array => ['to' => $row['to'], 't' => $row['t'], 'p' => (object) $row['p']], $this->rows);
        return json_encode(['rows' => $rows], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * What is wrong whatever the job: a transformation imports may not use or one missing a
     * parameter, a fixed target that is not a field of the slice, is protected or is filled twice,
     * no key, a key field no fixed row fills (a field reached only through a parameter cannot be the
     * key - it changes from job to job), a key field filled by an empty fixed text (the Saver skips an
     * item with an empty part of its key: no item would ever be stored).
     * @return list<string> codes, each once: NO_SLICE, UNKNOWN_TRANSFORMATION, BAD_PARAMS,
     *                      UNKNOWN_FIELD, PROTECTED_FIELD, PASSWORD_ROW, DUPLICATE_TARGET, NO_KEY, KEY_NOT_TARGET, KEY_EMPTY
     * @param bool $passwords the mapping may fill the passwords of readers (Saver::passwordFields()): it is set
     *                        up by whoever manages the feeding of the slice. A stored mapping is - Service checks
     *                        who saves one -, so a run of it, by anyone, passes true.
     */
    public function problems(string $sliceId, bool $passwords = false): array
    {
        return $this->examine($sliceId, $passwords)[0];
    }

    /** The fields problems() are about, for a message: UNKNOWN_FIELD the fixed targets the slice has no
     *  field of, KEY_NOT_TARGET the key fields no fixed row fills, KEY_EMPTY those filled by an empty
     *  fixed text - the first FIELDS_NAMED of each, cut to FIELD_CHARS; the mapping shows the rest.
     *  @return array<string, list<string>> code => fields, only codes with some */
    public function problemFields(string $sliceId, bool $passwords = false): array
    {
        [, $unknown, $keys, $empty] = $this->examine($sliceId, $passwords);
        $named = static fn(array $fields): array => array_map(static fn(string $f): string => mb_substr($f, 0, self::FIELD_CHARS), array_slice($fields, 0, self::FIELDS_NAMED));
        return array_filter(['UNKNOWN_FIELD' => $named($unknown), 'KEY_NOT_TARGET' => $named($keys), 'KEY_EMPTY' => $named($empty)]);
    }

    /** @return array{list<string>, list<string>, list<string>, list<string>} problems(), the targets the
     *          slice has no field of, the key fields no fixed row fills and those filled by an empty fixed text */
    private function examine(string $sliceId, bool $passwords): array
    {
        $slice = self::slice($sliceId);
        if ($slice === null) {
            return [['NO_SLICE'], [], [], []];
        }
        $allowed  = $passwords ? Saver::passwordFields($slice->getFields()) : [];
        $problems = [];
        $targets  = [];
        $unknown  = [];
        $empty    = [];
        foreach ($this->rows as $row) {
            if (in_array($row['to'], $this->keyFields, true) && self::alwaysEmpty($row)) {
                $problems[] = 'KEY_EMPTY';
                $empty[]    = $row['to'];
            }
            $problem = self::transformationProblem($row);
            if ($problem !== null) {
                $problems[] = $problem;
            }
            if (self::paramName($row['to']) !== null) {
                continue;
            }
            $field = $slice->getField($row['to']);
            if ($field === null) {
                $problems[] = 'UNKNOWN_FIELD';
                $unknown[]  = $row['to'];
            } elseif ($field->isProtected() && !isset($allowed[$row['to']])) {
                $problems[] = 'PROTECTED_FIELD';
            } elseif ($field->isProtected() && !$this->passwordRow($row)) {
                $problems[] = 'PASSWORD_ROW';
            }
            if (isset($targets[$row['to']])) {
                $problems[] = 'DUPLICATE_TARGET';
            }
            $targets[$row['to']] = true;
        }
        if (!$this->hasKey()) {
            $problems[] = 'NO_KEY';
        }
        $keys = array_values(array_diff($this->keyFields, array_keys($targets)));
        if ($keys) {
            $problems[] = 'KEY_NOT_TARGET';
        }
        return [array_values(array_unique($problems)), array_values(array_unique($unknown)), $keys, array_values(array_unique($empty))];
    }

    /** @param list<string> $codes of problems(), as one text a refusal carries - splitProblems() reads it
     *  @param array<string, list<string>> $fields problemFields(), for the texts of the codes */
    public static function joinProblems(array $codes, array $fields = []): string
    {
        return implode(', ', $codes) . ($fields ? self::FIELDS_APART . json_encode($fields, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) : '');
    }

    /** @return list<string> the codes of joinProblems() */
    public static function splitProblems(string $joined): array
    {
        return array_values(array_filter(explode(', ', explode(self::FIELDS_APART, $joined, 2)[0])));
    }

    /** @return array<string, list<string>> code => the fields joinProblems() names */
    private static function fieldsOf(string $joined): array
    {
        $fields = json_decode(explode(self::FIELDS_APART, $joined, 2)[1] ?? '[]', true);
        if (!is_array($fields)) {
            return [];
        }
        $named = [];
        foreach ($fields as $code => $list) {
            if (is_array($list)) {
                $named[(string) $code] = array_values(array_filter($list, 'is_string'));
            }
        }
        return $named;
    }

    /** the codes of joinProblems() in words, each with its code, plain text */
    public static function problemsText(string $joined): string
    {
        $fields = self::fieldsOf($joined);
        return implode(' ', array_map(static fn(string $code): string => self::problemText($code, $fields[$code] ?? []) . " ($code)", self::splitProblems($joined)));
    }

    /** a code of problems() in words, plain text
     *  @param list<string> $fields the fields it is about, by problemFields() */
    public static function problemText(string $code, array $fields = []): string
    {
        return match ($code) {
            'NO_SLICE'               => _m('The slice of the import is not available.'),
            'UNKNOWN_TRANSFORMATION' => _m('A row of the mapping uses a transformation that does not exist.'),
            'BAD_PARAMS'             => _m('A row of the mapping has parameters its transformation does not take.'),
            'UNKNOWN_FIELD'          => $fields ? _m('The mapping fills a field the slice does not have: %1.', [implode(', ', $fields)]) : _m('The mapping fills a field the slice does not have.'),
            'PROTECTED_FIELD'        => _m('The mapping fills a field an import may not set.'),
            'PASSWORD_ROW'           => _m('A password is imported only from a column of the source, as it is: not from a fixed text or an expression, not split into more values, and not as the key.'),
            'DUPLICATE_TARGET'       => _m('Two rows of the mapping fill the same field.'),
            'NO_KEY'                 => _m('The mapping has no key, so an item already in the slice could not be found again. Tick "Key" at one field at least, on the tab Mapping to fields.'),
            'KEY_NOT_TARGET'         => match (count($fields)) {
                0       => _m('A key field is not filled by the mapping.'),
                1       => _m('The mapping does not fill the key field %1.', $fields),
                default => _m('The mapping does not fill the key fields %1.', [implode(', ', $fields)]),
            },
            'KEY_EMPTY'              => $fields
                ? _m('A field of the key is filled by an empty text or expression (%1), so the key of every item would be empty and no item would be stored. Leave the field out of the key, or fill it from the source.', [implode(', ', $fields)])
                : _m('A field of the key is filled by an empty text or expression, so the key of every item would be empty and no item would be stored. Leave the field out of the key, or fill it from the source.'),
            default                  => _m('The mapping has a problem.'),
        };
    }

    /** the problems() of the key: they stop only a run that stores items (runProblems()) */
    public const KEY_PROBLEMS = ['NO_KEY', 'KEY_EMPTY'];

    /** problems() that stop a run. One that stores nothing (Run::stores(): a dry run, a check of the
     *  source) needs no key: it reads the columns of the source before the mapping is written. Nor is a
     *  key that comes out empty in its way: the check reads no mapping, the dry run says it at every item.
     *  @return list<string> */
    public function runProblems(string $sliceId, bool $stores, bool $passwords = false): array
    {
        $problems = $this->problems($sliceId, $passwords);
        return $stores ? $problems : array_values(array_diff($problems, self::KEY_PROBLEMS));
    }

    /** A row that gives an empty value whatever the source holds: an empty fixed text - or one of
     *  nothing but its delimiter - or an empty expression. The same trim as the Saver's test of a key.
     *  @param array{to:string, t:string, p:array<string, string>} $row */
    private static function alwaysEmpty(array $row): bool
    {
        $p = $row['p'];
        return match (strtolower($row['t'])) {
            'exactvalues' => trim(str_replace((string) ($p['delimiter'] ?? ''), '', (string) ($p['new_content'] ?? ''))) === '',
            'value'       => trim((string) ($p['new_content'] ?? '')) === '',
            'parsemulti'  => trim((string) ($p['source'] ?? '')) === '',
            default       => false,
        };
    }

    /** the mapping only lacks its key - of a new import, it is not written yet
     *  @param ?list<string> $problems problems() */
    public static function onlyKeyMissing(?array $problems): bool
    {
        return $problems === ['NO_KEY'];
    }

    /** @return list<string> the columns of the source the rows copy as they are, and that of the item id */
    public function copiedColumns(): array
    {
        $columns = ($this->idColumn === '') ? [] : [$this->idColumn => true];
        foreach ($this->rows as $row) {
            // the name of a transformation is stored in any case, as checkRows() takes it
            if ((strtolower($row['t']) === 'copyfield') && isset($row['p']['field2copy'])) {
                $columns[(string) $row['p']['field2copy']] = true;
            }
        }
        return array_map('strval', array_keys($columns));
    }

    /** @return list<string> the columns the rows copy into the password of a reader (Saver::passwordFields()) */
    public function passwordColumns(string $sliceId): array
    {
        $slice = self::slice($sliceId);
        $ids   = ($slice === null) ? [] : Saver::passwordFields($slice->getFields());
        $columns = [];
        foreach ($this->rows as $row) {
            if (isset($ids[$row['to']]) && (strtolower($row['t']) === 'copyfield') && isset($row['p']['field2copy'])) {
                $columns[] = (string) $row['p']['field2copy'];
            }
        }
        return array_values(array_unique($columns));
    }

    /** Whether a row fills the password of a reader (Saver::passwordFields()) - of any kind, also one the
     *  form would refuse: such a mapping is the feeding right's, to save and to run */
    public function fillsPassword(string $sliceId): bool
    {
        $slice = self::slice($sliceId);
        $ids   = ($slice === null) ? [] : Saver::passwordFields($slice->getFields());
        foreach ($this->rows as $row) {
            if (isset($ids[$row['to']])) {
                return true;
            }
        }
        return false;
    }

    /** No key - neither key fields nor the item id from a column - and "insert": every item of the source
     *  becomes a new item, at every run - a choice of its own on the mapping form. Any other store mode
     *  without a key is a mapping not written yet. */
    public function keyless(): bool
    {
        return ($this->keyFields === []) && ($this->idColumn === '') && ($this->storeMode === 'insert');
    }

    /** Whether the mapping says how an item of the source is found: by key fields, by its id from a
     *  column, or as a new one each time (keyless()) - without it the mapping is not written yet */
    public function hasKey(): bool
    {
        return ($this->keyFields !== []) || ($this->idColumn !== '') || $this->keyless();
    }

    /** Whether the mapping holds an AA expression: a row other than a copied column or a fixed text - both
     *  store the data as they are -, a validation, a filter or an expression after a stream. Only whoever
     *  manages the feeding of the slice writes them (Definition::manageRefusal()). */
    public function hasExpression(): bool
    {
        foreach ($this->rows as $row) {
            if (!in_array(strtolower($row['t']), ['copyfield', 'exactvalues'], true)) {
                return true;
            }
        }
        return ($this->validate !== []) || ($this->filter !== '') || ($this->afterStream !== '');
    }

    /** The id mode of the Saver: the item is found by the key fields (Saver reads them as a JSON list) or
     *  by its id in the column idColumn; without a key (keyless()) each item is new, under the id of its row. */
    public function idMode(): string
    {
        if ($this->idColumn !== '') {
            return Saver::ID_ITEM;
        }
        if ($this->keyless()) {
            return Saver::ID_ROW;
        }
        if ($this->keyFields === []) {
            // "[]" would match every item of the slice
            throw self::refused('the store mode needs key fields');
        }
        return json_encode($this->keyFields, JSON_THROW_ON_ERROR);
    }

    /**
     * The transformations of one job for the Saver, "param:<name>" replaced by the parameter.
     * Checked again here, as a field may have left the slice since the definition was saved.
     * @param array<string, string> $params parameters of the job
     * @param bool $passwords as in problems(); a field the data name (param:) is never a password
     * @return array<string, AA_Transformation> field id => transformation, in the order of the rows
     */
    public function forJob(array $params, string $sliceId, bool $passwords = false): array
    {
        $slice = self::slice($sliceId) ?? throw self::refused('the target slice does not exist');
        $system = self::systemFields();
        $allowed = $passwords ? Saver::passwordFields($slice->getFields()) : [];
        $t13s = [];
        foreach ($this->rows as $i => $row) {
            $at   = 'row ' . ($i + 1);
            $name = self::paramName($row['to']);
            $field_id = ($name === null) ? $row['to'] : ($params[$name] ?? throw self::refused("$at: the job has no parameter $name"));
            if (($name !== null) && isset($system[$field_id])) {
                throw self::refused("$at: parameter $name names a system field");
            }
            $field = $slice->getField($field_id) ?? throw self::refused("$at: the target is not a field of the slice");
            if ($field->isProtected() && (($name !== null) || !isset($allowed[$field_id]))) {
                throw self::refused("$at: the target is a protected field");
            }
            if ($field->isProtected() && !$this->passwordRow($row)) {
                throw self::refused("$at: a password only from a column as it is, not the key");
            }
            if (isset($t13s[$field_id])) {
                // the Saver keys transformations by field - the second would silently replace the first
                throw new SourceRefused('DUPLICATE_TARGET', "Mapping: $at: the field is already filled by another row");
            }
            if (self::transformationProblem($row) !== null) {
                throw self::refused("$at: the transformation is not allowed or lacks a parameter");
            }
            $class = self::TRANSFORMATIONS[strtolower($row['t'])][0];
            $t13s[$field_id] = new $class($row['p']);
        }
        return $t13s;
    }

    /** A row a password may be filled by: a column as it is - a fixed text would give every reader one
     *  password, a split value more hashes -, and not the key: the stored hash never equals the password.
     *  @param array{to:string, t:string, p:array<string, string>} $row */
    private function passwordRow(array $row): bool
    {
        return (strtolower($row['t']) === 'copyfield') && (($row['p']['delimiter'] ?? '') === '') && !in_array($row['to'], $this->keyFields, true);
    }

    /** @param array<mixed> $rows */
    private static function checkRows(array $rows): void
    {
        if (!array_is_list($rows) || (count($rows) > self::MAX_ROWS)) {
            throw self::refused('expected a list of at most ' . self::MAX_ROWS . ' rows');
        }
        foreach ($rows as $i => $row) {
            $at = 'row ' . ($i + 1);
            if (!is_array($row) || (count($row) !== 3) || !isset($row['to'], $row['t']) || !array_key_exists('p', $row)) {
                throw self::refused("$at: expected to, t and p");
            }
            $to = $row['to'];
            if (!is_string($to) || (str_starts_with($to, self::PARAM) ? (self::paramName($to) === null) : !AA_Field::isValidFieldId($to))) {
                throw self::refused("$at: the target is neither a field id nor param:<name>");
            }
            if (!is_string($row['t']) || (preg_match(self::TRANSFORMATION, $row['t']) !== 1)) {
                throw self::refused("$at: bad transformation name");
            }
            if (!is_array($row['p'])) {
                throw self::refused("$at: parameters must be an object");
            }
            foreach ($row['p'] as $name => $value) {
                // text only - a transformation gets nothing it could take for an object or a callable
                if (!is_string($name) || (preg_match(self::PARAM_NAME, $name) !== 1) || !is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
                    throw self::refused("$at: a parameter is not name => text");
                }
            }
        }
    }

    /**
     * @param array<mixed> $keyFields
     * @param array<mixed> $validate
     */
    private static function checkLists(array $keyFields, array $validate): void
    {
        if (!array_is_list($keyFields) || (count(array_unique($keyFields)) !== count($keyFields))) {
            throw self::refused('key fields must be a list of different fields');
        }
        foreach ($keyFields as $field_id) {
            if (!is_string($field_id) || !AA_Field::isValidFieldId($field_id)) {
                throw self::refused('a key field is not a field id');
            }
        }
        if (!array_is_list($validate) || (count(array_filter($validate, is_string(...))) !== count($validate))) {
            throw self::refused('validation must be a list of expressions');
        }
    }

    /** the parameter name of a "param:<name>" target, null for anything else */
    private static function paramName(string $to): ?string
    {
        if (!str_starts_with($to, self::PARAM)) {
            return null;
        }
        $name = substr($to, strlen(self::PARAM));
        return (preg_match(self::PARAM_NAME, $name) === 1) ? $name : null;
    }

    /** null also for a slice in the trash - nothing is imported there */
    private static function slice(string $sliceId): ?AA_Slice
    {
        // getModule() takes an unknown id for a slice, isValid() asks the module table
        $slice = AA_Slice::getModule($sliceId);
        return (($slice instanceof AA_Slice) && $slice->isValid()) ? $slice : null;
    }

    /**
     * @param array{to:string, t:string, p:array<string, string>} $row
     * @return ?string UNKNOWN_TRANSFORMATION, BAD_PARAMS or null when the row can be built
     */
    private static function transformationProblem(array $row): ?string
    {
        $allowed = self::TRANSFORMATIONS[strtolower($row['t'])] ?? null;
        if ($allowed === null) {
            return 'UNKNOWN_TRANSFORMATION';
        }
        if (array_diff($allowed[1], array_keys($row['p']))) {
            return 'BAD_PARAMS';
        }
        // the transformation splits by it - explode('') throws inside the Saver's run
        return (($allowed[0] === AA_Transformation_ParseMulti::class) && ($row['p']['delimiter'] === '')) ? 'BAD_PARAMS' : null;
    }

    /** @return array<string, true> ids of the fields stored in the item table (status, dates, author, ...) */
    public static function systemFields(): array
    {
        $ids = array_map(static fn(string $column): string => str_pad($column, 16, '.'), AA::Metabase()->getColumnNames('item'));
        return array_fill_keys($ids, true);
    }

    private static function refused(string $what): SourceRefused
    {
        return new SourceRefused('DEFINITION', 'Mapping: ' . $what);
    }
}
