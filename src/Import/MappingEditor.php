<?php

declare(strict_types=1);

namespace AA\Import;

use AA\IO\Saver;
use AA\IO\SourceRefused;

/**
 * The mapping of an import as a form: one row per field of the slice, saying where its value comes
 * from - a column of the source, a fixed text or an AA expression - and whether it is a key, with the
 * store mode, where the key looks and the rarer settings under it. Above it the columns the newest
 * dry run read and what the mapping made of them.
 *
 * From the request only the choice "from where" and texts are taken: fromPost() writes the names of
 * the transformations and their parameters itself. Rows the form cannot express (other
 * transformations, param: targets, fields it does not offer) stay as stored and in their place. A
 * post that lacks the end mark - PHP drops what is over max_input_vars - or that names anything the
 * form does not offer is refused whole, so a cut post can never delete rows.
 *
 * Whatever came from the source - column names and values - goes out through safe(), and to the
 * script of the page only in data- attributes.
 */
final class MappingEditor
{
    /** what a row can be filled from, as the form posts it */
    public const KINDS = ['column', 'text', 'expr'];

    /** a slice with more fields offered gets rows only for the mapped ones, else the post would
     *  overflow max_input_vars */
    public const ALL_ROWS_UP_TO = 60;

    public const NONE = 'none';
    public const KEEP = 'keep';

    /** fields the system keeps counting itself */
    private const SYSTEM_FIELDS = ['short_id........', 'display_count...', 'disc_count......', 'disc_app........'];

    /** kind => the transformation it writes and its parameters, each filled from an input of the row;
     *  in the order they are stored */
    private const ROWS = [
        'column' => ['copyfield', ['col' => 'field2copy']],
        'text'   => ['exactvalues', ['text' => 'new_content']],
        'expr'   => ['value', ['flag' => 'new_flag', 'expr' => 'new_content']],
    ];

    /** an expression cut into more values is stored by a transformation of its own */
    private const SPLIT_EXPR = ['parsemulti', ['flag' => 'new_flag', 'expr' => 'source', 'delim' => 'delimiter']];

    /** What a column or a fixed text takes besides: the delimiter of more values and the HTML flag. Stored
     *  only when filled in, so a plain row is stored as it always was. */
    private const OPTIONAL = ['delim' => 'delimiter', 'flag' => 'new_flag'];

    /** the inputs of one row */
    private const INPUTS = ['kind', 'col', 'text', 'expr', 'flag', 'delim', 'key'];

    /** what the form posts besides the rows - the only keys a refused post is kept with; with the
     *  hash of the mapping it was made from, so the form shown again cannot undo a change saved meanwhile,
     *  and STALE once a save was refused so - the form keeps showing what is saved until it saves */
    private const POSTED = ['m', 'stored', 'keyless', 'id_column', 'store_mode', 'update_mode', 'silent', 'key_bins', 'filter', 'validate', 'after_stream', 'add_field', 'add', self::STALE];

    /** the input a form shown after a stale save carries */
    public const STALE = 'stale';

    /** the choices of the input "keyless": what tells an item that is already in the slice */
    private const KEY_FIELDS  = '';
    private const KEY_ITEM_ID = 'item';
    private const KEYLESS     = '1';

    private const FORM_ID = 'aa-import-mapform';

    /** the list of the known columns the typed column inputs point at */
    private const COLUMNS_ID = 'aa-import-columns';

    /** a source of more columns has them typed: a select of each row would carry them all */
    private const SELECT_UP_TO = 100;

    /** @var array<string, \AA_Field> the fields the form offers, in the order of the slice */
    private readonly array $offered;

    /** @var list<string> */
    private readonly array $kinds;

    /** @var array<string, true> the passwords among the offered fields: a row of a column, never the key */
    private readonly array $passwordIds;

    /** @var ?array<string, true> sourceNames(), once known */
    private ?array $names = null;

    /** @var list<string> the columns a row can choose from: set by formHtml() for its rows */
    private array $known = [];

    /**
     * @param list<array{source: array<string, string>, names?: list<string>, result: ?array<string, list<string>>, why: string}> $pairs
     *        Run::pairs() of the newest finished dry run, or the rows the newest check of the source read (why
     *        Run::SOURCE_ONLY, no result); [] = none
     * @param bool $pairsCurrent the run ran with the mapping and the settings the definition has now (a check: the settings)
     * @param list<string> $kinds the part of KINDS the form offers and accepts
     * @param bool $columnsCurrent the run read the source with the settings the definition has now: its columns are those of the source
     * @param bool $passwords the user maps the passwords of readers (Mapping::problems())
     */
    public function __construct(
        private readonly Definition $def,
        private readonly \AA_Slice $slice,
        private readonly array $pairs,
        private readonly bool $pairsCurrent,
        array $kinds = self::KINDS,
        private readonly bool $columnsCurrent = true,
        bool $passwords = false,
    ) {
        $this->offered     = self::offered($slice, $passwords);
        $this->kinds       = array_values(array_intersect(self::KINDS, $kinds));
        $this->passwordIds = $passwords ? array_intersect_key(\AA_Field::passwordIds($slice->getFields()), $this->offered) : [];
    }

    /**
     * The fields a row of the form may fill: not a protected one (password, secret) - but the password
     * of a reader with $passwords (Mapping::problems()) -, nor one the Saver sets itself, nor one the system counts,
     * nor one the store stamps with its time (the date of the last edit) - the date of posting only is kept as given.
     * @return array<string, \AA_Field> field id => field, in the order of the slice
     */
    public static function offered(\AA_Slice $slice, bool $passwords = false): array
    {
        $fields    = $slice->getFields();
        $protected = \AA_Field::protectedIds($fields);
        if ($passwords) {
            $protected = array_diff_key($protected, \AA_Field::passwordIds($fields));
        }
        $skip      = array_fill_keys([...Saver::ID_FIELDS, ...self::SYSTEM_FIELDS], true);
        $offered   = [];
        foreach ($fields as $field) {
            $id = (string) $field->getId();
            $stamped = ($id !== 'post_date.......') && (\AA_Inserter::factoryByField($field) instanceof \AA_Inserter_Now);
            if (!isset($protected[$id]) && !isset($skip[$id]) && !$stamped) {
                $offered[$id] = $field;
            }
        }
        return $offered;
    }

    /** the post asks to add a row of a field, not to save */
    public static function isAdd(array $post): bool
    {
        return ($post['add'] ?? null) === '1';
    }

    /** @throws SourceRefused TRUNCATED when the end mark of the form did not arrive */
    public static function checkEnd(array $post): void
    {
        if (($post['end'] ?? null) !== '1') {
            throw new SourceRefused('TRUNCATED', 'Mapping form: the end mark did not arrive');
        }
    }

    /** the values of the form in a post, without the token and the action - what a refused post is shown again with
     *  @return array<string, mixed> */
    public static function postedValues(array $post): array
    {
        return array_intersect_key($post, array_flip(self::POSTED));
    }

    // ------------------------------------------------------------ reading the post

    /**
     * The mapping and the key bins a post of the form asks for. Rows of fields the form does not show
     * and rows it cannot express are taken from $stored as they are; stored rows keep their order,
     * new ones follow in the order of the slice. A row whose post means what its stored row says is
     * that row, so a form saved unchanged changes nothing.
     * @param array<mixed> $post
     * @return array{0: Mapping, 1: ?int}
     * @throws SourceRefused TRUNCATED without the end mark; DEFINITION for anything the form does not
     *                       offer, a stored row of a field missing from the post, or keep without a stored
     *                       row; NO_COLUMN for a column row that names none; TOO_LONG for rows
     *                       the definition could not read back; NOT_UTF8 or NOT_BMP (checkTexts()) with the
     *                       input as the message; NO_KEY for "insert" with no key ticked and neither the
     *                       item id from a column nor rows without a key chosen - only that choice makes an
     *                       import add every row
     */
    public function fromPost(array $post, Mapping $stored): array
    {
        self::checkEnd($post);
        $posted = $this->postedRows($post['m'] ?? []);
        self::checkTexts($posted, $post);
        $rows   = [];
        $done   = [];
        foreach ($stored->rows as $row) {
            $id = $row['to'];
            // param: targets, fields not offered and a second row of a field are not the form's
            if (!isset($this->offered[$id]) || isset($done[$id])) {
                $rows[] = $row;
                continue;
            }
            $done[$id] = true;
            $in  = $posted[$id] ?? throw self::bad('a mapped field is missing from the post');
            $new = $this->rowOf($id, $in, $row);
            if ($new !== null) {
                $rows[] = $new;
            }
        }
        foreach (array_keys($this->offered) as $id) {
            if (isset($posted[$id]) && !isset($done[$id])) {
                $new = $this->rowOf($id, $posted[$id], null);
                if ($new !== null) {
                    $rows[] = $new;
                }
            }
        }
        $keys    = $this->keysOf($posted, $stored->keyFields);
        $mode    = self::storeModeOf($post);
        $key     = $this->keyChoiceOf($post, $stored);
        if (($key !== self::KEY_FIELDS) && ($keys !== [])) {
            throw self::bad('another key than the key fields, yet a key field');
        }
        if (($key === self::KEY_FIELDS) && ($keys === []) && ($mode === 'insert')) {
            // the Mapping takes this shape for rows without a key
            throw new SourceRefused('NO_KEY', 'Mapping form: no key');
        }
        $idColumn = ($key === self::KEY_ITEM_ID) ? self::idColumnOf($post) : '';
        $mode     = ($key === self::KEYLESS) ? 'insert' : $mode;
        // only new items are stored: none is updated
        $update   = ($mode === 'insert') ? '' : self::updateModeOf($post);
        $mapping  = new Mapping($rows, $keys, $mode, self::validateOf($post), self::textOf($post, 'after_stream'), self::textOf($post, 'filter'), $idColumn, $update, self::silentOf($post));
        try {
            // the definition reads its rows back only up to a size - one it cannot read stops the import
            Mapping::fromJson($mapping->toJson());
        } catch (SourceRefused) {
            throw new SourceRefused('TOO_LONG', 'Mapping form: the rows are too long to store');
        }
        return [$mapping, $this->keyBinsOf($post)];
    }

    /**
     * The texts must be UTF-8: the JSON of the mapping cannot hold anything else. The filter and the
     * expression after a stream are stored as they are, in a table that is cp1250 or utf8mb3 on many
     * installs, so they must not hold a character past U+FFFF (an emoji).
     * @param array<string, array<string, string>> $posted the rows of the post
     * @throws SourceRefused NOT_UTF8 or NOT_BMP; its message is where: filter, after_stream, validate or the field id
     */
    private static function checkTexts(array $posted, array $post): void
    {
        $texts = [];
        foreach ($posted as $id => $in) {
            foreach ($in as $text) {
                $texts[] = [$id, $text];
            }
        }
        foreach (is_array($post['validate'] ?? null) ? $post['validate'] : [] as $text) {
            $texts[] = ['validate', $text];
        }
        foreach (['filter', 'after_stream'] as $name) {
            $texts[] = [$name, $post[$name] ?? ''];
        }
        foreach ($texts as [$where, $text]) {
            if (is_string($text) && !mb_check_encoding($text, 'UTF-8')) {
                throw new SourceRefused('NOT_UTF8', (string) $where);
            }
        }
        foreach (['filter', 'after_stream'] as $name) {
            if (is_string($post[$name] ?? null) && preg_match('/[\x{10000}-\x{10FFFF}]/u', $post[$name])) {
                throw new SourceRefused('NOT_BMP', $name);
            }
        }
    }

    /** @return array<string, array<string, string>> field id => its inputs, newlines as \n */
    private function postedRows(mixed $m): array
    {
        if (!is_array($m)) {
            throw self::bad('rows are not a list');
        }
        $rows = [];
        foreach ($m as $id => $in) {
            $id = (string) $id;
            if (!isset($this->offered[$id]) || !is_array($in) || array_diff(array_keys($in), self::INPUTS)) {
                throw self::bad('a row the form does not offer');
            }
            foreach ($in as $name => $value) {
                $rows[$id][(string) $name] = is_string($value) ? self::lines($value) : throw self::bad('a value is not a text');
            }
            $key = $rows[$id]['key'] ?? '1';
            if ($key !== '1') {
                throw self::bad('a key box is not checked or unchecked');
            }
        }
        return $rows;
    }

    /**
     * @param array<string, string> $in the inputs of the row
     * @param ?array{to:string, t:string, p:array<string, string>} $stored
     * @return ?array{to:string, t:string, p:array<string, string>} null = the field is not imported
     */
    private function rowOf(string $id, array $in, ?array $stored): ?array
    {
        $kind = $in['kind'] ?? '';
        if ($kind === self::NONE) {
            return null;
        }
        if ($kind === self::KEEP) {
            return $stored ?? throw self::bad('keep without a stored row');
        }
        if (!in_array($kind, $this->kinds, true)) {
            // a form without expressions is of a user who may not write them
            throw ($kind === 'expr') ? new SourceRefused('EXPRESSION', 'Mapping form: an expression') : self::bad('a kind the form does not offer');
        }
        $flag = $in['flag'] ?? 't';
        if (!in_array($flag, ['t', 'h'], true)) {
            throw self::bad('a flag the form does not offer');
        }
        // any kind may give more values (a delimiter is filled in) and HTML
        $delim = $in['delim'] ?? '';
        if (isset($this->passwordIds[$id]) && (($kind !== 'column') || ($delim !== ''))) {
            throw self::bad('a password not from a column as it is');
        }
        [$t, $params] = (($kind === 'expr') && ($delim !== '')) ? self::SPLIT_EXPR : self::ROWS[$kind];
        $p = [];
        foreach ($params as $input => $param) {
            $p[$param] = ($input === 'flag') ? $flag : ($in[$input] ?? '');
        }
        if ($kind !== 'expr') {
            $p += array_filter(['delimiter' => $delim, 'new_flag' => ($flag === 'h') ? 'h' : ''], static fn(string $value): bool => $value !== '');
        }
        if (($kind === 'column') && (trim($p['field2copy']) === '')) {
            throw new SourceRefused('NO_COLUMN', 'Mapping form: a column row names no column');
        }
        // the form shows a stored "u" as text: unchanged, it stays as stored
        $same = $p;
        if ((($stored['p']['new_flag'] ?? null) === 'u') && (($same['new_flag'] ?? null) === 't')) {
            $same['new_flag'] = 'u';
        }
        if (($stored !== null) && ($stored['t'] === $t) && (self::sorted($stored['p']) === self::sorted($same))) {
            return $stored;
        }
        return ['to' => $id, 't' => $t, 'p' => $p];
    }

    /**
     * The stored key fields that are still checked, in their order, then the newly checked ones in
     * the order of the slice. A stored key the form has no box for stays.
     * @param array<string, array<string, string>> $posted
     * @param list<string> $stored
     * @return list<string>
     */
    private function keysOf(array $posted, array $stored): array
    {
        $keys = array_values(array_filter($stored, static fn(string $id): bool => !isset($posted[$id]) || isset($posted[$id]['key'])));
        // the post has rows of offered fields only
        foreach (array_keys($this->offered) as $id) {
            if (isset($posted[$id]['key']) && !in_array($id, $keys, true)) {
                $keys[] = $id;
            }
        }
        return $keys;
    }

    /** what tells an item of the post: KEY_FIELDS, KEY_ITEM_ID or KEYLESS - every row a new item (Mapping::keyless()) */
    private function keyChoiceOf(array $post, Mapping $stored): string
    {
        $choice = $post['keyless'] ?? self::KEY_FIELDS;
        if (!in_array($choice, [self::KEY_FIELDS, self::KEY_ITEM_ID, self::KEYLESS], true) || (($choice !== self::KEY_FIELDS) && !$this->offersKeyChoice($stored))) {
            throw self::bad('a choice of the key the form does not offer');
        }
        return $choice;
    }

    /** the column of the item id the post names - one line, as a column row names one */
    private static function idColumnOf(array $post): string
    {
        $column = $post['id_column'] ?? '';
        if (!is_string($column) || (trim($column) === '') || !mb_check_encoding($column, 'UTF-8') || (strpbrk($column, "\r\n") !== false)) {
            throw self::bad('the item id is chosen, yet no column of it');
        }
        return $column;
    }

    /** The item id from a column and rows without a key are a choice for a source whose mapping is made on
     *  this page - a CSV file - and for a mapping that has one already; the source of another one gives
     *  the key itself. */
    private function offersKeyChoice(Mapping $mapping): bool
    {
        return Definition::sourceMappingByHand($this->def->sourceType()) || $mapping->keyless() || ($mapping->idColumn !== '');
    }

    /** the stored choice of the key, as the form posts it */
    private static function keyChoice(Mapping $mapping): string
    {
        return match (true) {
            $mapping->idColumn !== '' => self::KEY_ITEM_ID,
            $mapping->keyless()       => self::KEYLESS,
            default                   => self::KEY_FIELDS,
        };
    }

    /** how a found item is updated; none posted - a form of before the choice - is "update" */
    private static function updateModeOf(array $post): string
    {
        $mode = $post['update_mode'] ?? 'update';
        return (is_string($mode) && in_array($mode, Mapping::UPDATE_MODES, true)) ? $mode : throw self::bad('an update mode the form does not offer');
    }

    /** an unticked checkbox posts nothing - nor does a form of before the switch */
    private static function silentOf(array $post): bool
    {
        return match ($post['silent'] ?? null) {
            null    => false,
            '1'     => true,
            default => throw self::bad('a silent switch the form does not offer'),
        };
    }

    private static function storeModeOf(array $post): string
    {
        $mode = $post['store_mode'] ?? null;
        return (is_string($mode) && in_array($mode, Mapping::STORE_MODES, true)) ? $mode : throw self::bad('a store mode the form does not offer');
    }

    /** @return list<string> the validations, the blank ones dropped */
    private static function validateOf(array $post): array
    {
        $list = $post['validate'] ?? [];
        if (!is_array($list)) {
            throw self::bad('validation is not a list');
        }
        $validate = [];
        foreach ($list as $expression) {
            if (!is_string($expression)) {
                throw self::bad('a validation is not a text');
            }
            if (trim($expression) !== '') {
                $validate[] = self::lines($expression);
            }
        }
        return $validate;
    }

    private static function textOf(array $post, string $name): string
    {
        $text = $post[$name] ?? '';
        return is_string($text) ? self::lines($text) : throw self::bad("$name is not a text");
    }

    private function keyBinsOf(array $post): ?int
    {
        $choice  = $post['key_bins'] ?? null;
        $choices = $this->binsChoices();
        return (is_string($choice) && array_key_exists($choice, $choices)) ? $choices[$choice] : throw self::bad('a key bins choice the form does not offer');
    }

    /** @return array<string, ?int> what the form offers for where the key looks: as the source says,
     *  the active bin, everywhere but the trash, and another mask stored by code */
    private function binsChoices(): array
    {
        $choices = ['source' => null, 'active' => \AA_BIN_ACTIVE, 'not_trash' => \AA_BIN_ALL & ~\AA_BIN_TRASH];
        $stored  = $this->storedBins();
        if (($stored !== null) && !in_array($stored, $choices, true)) {
            $choices['stored'] = $stored;
        }
        return $choices;
    }

    private function storedBins(): ?int
    {
        try {
            return $this->def->keyBins();
        } catch (SourceRefused) {
            return null;
        }
    }

    /** browsers send the lines of a text area ended by \r\n */
    private static function lines(string $text): string
    {
        return str_replace("\r\n", "\n", $text);
    }

    /** @param array<string, string> $p  @return array<string, string> */
    private static function sorted(array $p): array
    {
        ksort($p);
        return $p;
    }

    private static function bad(string $what): SourceRefused
    {
        return new SourceRefused('DEFINITION', 'Mapping form: ' . $what);
    }

    /**
     * The kind of the form a stored row is, or null when the form cannot show it whole - another
     * transformation or parameters, a flag it does not offer, a line break an input would lose, or a
     * kind this form does not offer.
     * @param array{to:string, t:string, p:array<string, string>} $row
     */
    private function kindOf(array $row): ?string
    {
        $kind = self::storedKind($row['t']);
        if ($kind === null) {
            return null;
        }
        $p        = $row['p'];
        $inputs   = self::inputsOf($kind, $row['t']);
        $optional = ($kind === 'expr') ? [] : self::OPTIONAL;
        // every parameter the transformation needs, and beside them only those the form can show
        $ok = !array_diff(array_diff($inputs, $optional), array_keys($p)) && !array_diff(array_keys($p), $inputs);
        $oneLine = static fn(string $name): bool => !isset($p[$name]) || (strpbrk($p[$name], "\r\n") === false);
        // a text area gives back \r\n for any line break, and drops a lone \r
        $noCr = static fn(string $name): bool => !isset($p[$name]) || !str_contains($p[$name], "\r");
        $ok = $ok
            && (!isset($p['new_flag']) || in_array($p['new_flag'], ($kind === 'expr') ? ['t', 'h', 'u'] : ['h'], true))
            && $oneLine('field2copy') && $oneLine('delimiter') && $noCr('new_content') && $noCr('source')
            // the form stores a delimiter only when one is filled in
            && (($p['delimiter'] ?? 'x') !== '')
            // a column row must name a column - this one could only be kept
            && (($kind !== 'column') || (trim($p['field2copy']) !== ''));
        return ($ok && in_array($kind, $this->kinds, true)) ? $kind : null;
    }

    /** the kind of row a transformation is stored by; null = none the form edits */
    private static function storedKind(string $t): ?string
    {
        if ($t === self::SPLIT_EXPR[0]) {
            return 'expr';
        }
        foreach (self::ROWS as $kind => [$own]) {
            if ($t === $own) {
                return $kind;
            }
        }
        return null;
    }

    /** the inputs of a row of $kind stored by transformation $t, and the parameter each one fills
     *  @return array<string, string> */
    private static function inputsOf(string $kind, string $t): array
    {
        return match (true) {
            $t === self::SPLIT_EXPR[0] => self::SPLIT_EXPR[1],
            $kind === 'expr'           => self::ROWS[$kind][1],
            default                    => self::ROWS[$kind][1] + self::OPTIONAL,
        };
    }

    // ------------------------------------------------------------ the form

    /**
     * The section's form: the columns of the source, the table of fields, the rows it does not edit,
     * the options under it and the buttons. $posted are the values of a refused post - shown instead
     * of the stored ones, so nothing typed is lost.
     * @param string $hash Service::mappingHash() of the definition - the form carries it back
     * @param int $sample which item of the dry run the result column shows, from 1
     * @param array<mixed> $posted
     * @param string $error why the post was refused, plain text
     * @param array{why?: string, goesOn?: bool, where?: string, dry?: string, run?: string, reset?: string} $off the run in the way of a save
     *                    (DetailPage::mappingBlock()) and why Dry run, Run and Reset cannot be used now ('' = they can)
     * @param bool $stale the post was refused because $mapping was saved meanwhile: where the post differs
     *                    from it, the form shows also what is saved now - another save would undo it
     */
    public function formHtml(Mapping $mapping, string $hash, int $sample, array $posted = [], string $error = '', array $off = [], bool $stale = false): string
    {
        $sample = ($this->pairs === []) ? 0 : max(1, min($sample, count($this->pairs)));
        $pair   = ($sample === 0) ? null : $this->pairs[$sample - 1];
        $this->known = array_map('strval', array_keys($this->sourceNames() + array_fill_keys($mapping->copiedColumns(), true)));
        // a source fed by a file has nothing to read until a file waits for the import: no button that only refuses
        $dry    = !Definition::sourceUploadable($this->def->sourceType()) || ($this->def->stagedFile() !== '');
        // an empty mapping starts with the columns named as the fields - shown as if typed, saved only by the user
        $suggest = (($posted === []) && ($error === '') && !$stale) ? $this->suggested($mapping) : [];
        // a form shown again with what was typed differs from the saved mapping already; else the script shows the reminder at the first change
        $pristine = ($posted === []) && ($error === '') && !$stale && ($suggest === []);
        $shown  = ($suggest !== []) ? ['m' => $suggest] : $posted;
        $in     = is_array($shown['m'] ?? null) ? $shown['m'] : [];
        $rows   = $this->rowFields($mapping, $shown);
        $stored = [];
        foreach ($mapping->rows as $row) {
            $stored[$row['to']] ??= $row;
        }
        // the fields the import fills lead; the rest of a small slice wait one click away, in the same form
        $body  = '';
        $rest  = '';
        $empty = 0;
        foreach ($rows as $id) {
            $posted_kind = is_array($in[$id] ?? null) ? ($in[$id]['kind'] ?? self::NONE) : null;
            $html  = $this->rowHtml($id, $stored[$id] ?? null, is_array($in[$id] ?? null) ? $in[$id] : null, in_array($id, $mapping->keyFields, true), $pair, $stale);
            // a big slice lists only the fields asked for: none of them is hidden again
            if ($this->isBig() || isset($stored[$id]) || (($posted_kind !== null) && ($posted_kind !== self::NONE))) {
                $body .= $html;
            } else {
                $rest .= $html;
                $empty++;
            }
        }
        $heads = '<thead><tr><th scope="col">' . implode('</th><th scope="col">', [_m('Field of the slice'), _m('Filled with'), _m('Value'), _m('Key'), _m('Result for the sample item')]) . '</th></tr></thead>';
        $intro  = $this->isBig()
            ? _m('Listed are the fields of the slice the import fills; the others it leaves as they are.')
            // suggested rows fill nothing until they are saved
            : _m('The import fills %1 of the %2 fields of the slice; the others it leaves as they are.', [($suggest === []) ? count($rows) - $empty : 0, count($rows)]);
        $busy   = $off['why'] ?? '';
        // a run that goes on leaves Save on: the page does not follow its end here, and a refused save keeps the form
        $goesOn = ($busy !== '') && ($off['goesOn'] ?? false);
        // a source that gives no mapping has nothing to reset it from; the one it gives may hold expressions
        $reset  = !Definition::sourceMappingByHand($this->def->sourceType()) && $this->offersExpressions();
        $whys   = array_unique(array_filter([$busy, $dry ? ($off['dry'] ?? '') : '', $dry ? ($off['run'] ?? '') : '', $reset ? ($off['reset'] ?? '') : '']));
        $saveOff = $goesOn ? '' : $busy;
        $url  = DetailPage::urlOf($this->def, ['tab' => 'mapping']);
        // Cancel shows the same sample item again
        $cancel = ($sample > 1) ? DetailPage::urlOf($this->def, ['tab' => 'mapping', 'sample' => (string) $sample]) : $url;
        // the mapping is UTF-8 whatever the charset of the admin page; a page in a single-byte charset would post its own
        $form = '<form method="post" action="' . safe($url) . '" id="' . self::FORM_ID . '" class="aa-import-mapform" accept-charset="UTF-8">'
            . DetailPage::tokenFields(DetailPage::tokenPurpose($this->id()), 'mapping') . DetailPage::hiddenInput('stored', $hash)
            // Enter in a text input clicks the first submit button of the form - Add field would save nothing
            . '<button type="submit" class="aa-import-default" tabindex="-1" aria-hidden="true"></button>'
            // the form is long: the save stays in the window, as on the other forms of the administration
            . DetailPage::saveButtonsHtml(_m('Save mapping'), $saveOff, $cancel, [], 'top')
            . (($sample > 1) ? DetailPage::hiddenInput('sample', (string) $sample) : '')
            . ($stale ? DetailPage::hiddenInput(self::STALE, '1') : '')
            . (($error === '') ? '' : '<div class="aa-err">' . safe($error) . '</div>')
            . '<p class="aa-import-mapintro">' . $intro . ' ' . _m('A tick in "Key" marks the fields by which the import knows an item that is already in the slice.') . '</p>'
            . (($suggest === []) ? '' : '<p class="aa-import-whybox">' . _m('Filled in by the names of the columns of the source: %1. Nothing of it is saved yet - check the rows, tick "Key" and save.', [count($suggest)]) . '</p>')
            . (($body === '') ? '<p class="aa-empty-note">' . _m('The mapping fills no field of the slice yet. Add one below.') . '</p>'
                : '<div class="aa-import-scroll"><table class="aa-import-mapedit">' . $heads . '<tbody>' . $body . '</tbody></table></div>')
            // the id lets a page shown again keep it open
            . (($rest === '') ? '' : '<details id="aa-import-unfilled" class="aa-import-more"' . (($body === '') ? ' open' : '') . '><summary>' . _m('Fields the import does not fill (%1)', [$empty]) . '</summary>'
                . '<div class="aa-import-scroll"><table class="aa-import-mapedit">' . $heads . '<tbody>' . $rest . '</tbody></table></div></details>')
            . $this->keptRowsHtml($mapping)
            // a file exported from the slice starts keyed by the item id it carries, as the rows by the column names
            . $this->optionsHtml($mapping, $posted, $stale, (($suggest !== []) && $this->offersKeyChoice($mapping)) ? (MappingSuggest::idColumn($this->sampleColumns()) ?? '') : '')
            . $this->addFieldHtml($rows)
            . ($this->columnsTyped() ? $this->columnListHtml() : '')
            // the last value of the form: a post cut by max_input_vars lacks it and is refused
            . DetailPage::hiddenInput('end', '1')
            . '<div class="aa-import-mapacts">'
            // the last step of setting an import up is its start: no need to look for it on another tab
            . DetailPage::saveButtonsHtml(_m('Save mapping'), $saveOff, $cancel, ($dry ? [
                'mapdry' => ['value' => _m('Dry run'), 'why' => $off['dry'] ?? '', 'form' => 'aa-import-mapdry'],
                // Run stores items with the saved mapping: never while the form shows another one (the script keeps it so)
                'maprun' => ['value' => _m('Run'), 'why' => (($off['run'] ?? '') !== '') ? $off['run'] : ($pristine ? '' : _m('Save the mapping first.')), 'form' => 'aa-import-maprun'],
            ] : [])
                + ($reset ? ['mapreset' => ['value' => _m('Reset mapping from the source'), 'why' => $off['reset'] ?? '', 'form' => 'aa-import-mapreset']] : []), 'bottom')
            // why a button is off stands right by it, with the way out; the reminder to save shows once something was changed (the script)
            . ($whys ? '<p class="aa-import-why aa-import-whybox">' . safe(implode(' ', $whys))
                . ($goesOn ? ' ' . _m('Until it ends a save is refused; the form keeps what you filled in.') : '')
                . ((($off['where'] ?? '') === '') ? '' : ' ' . a_href($off['where'], $goesOn ? _m('See it on the tab Status and runs') : _m('Resolve it on the tab Status and runs'))) . '</p>' : '')
            . ($dry ? ' <small class="aa-import-unsaved"' . ($pristine ? ' hidden' : '') . '>' . _m('Dry run and the items of the sample use the saved mapping, and Run waits for it - save the changes first.') . '</small>' : '')
            . '</div></form>';
        // their own forms: the confirmation of the reset belongs to the reset only, a dry run sends no mapping
        $form .= ($dry ? '<form method="post" action="' . safe($url) . '" id="aa-import-mapdry" class="aa-import-actions">' . DetailPage::tokenFields(DetailPage::tokenPurpose($this->id()), 'dry') . '</form>'
                . '<form method="post" action="' . safe($url) . '" id="aa-import-maprun" class="aa-import-actions">' . DetailPage::tokenFields(DetailPage::tokenPurpose($this->id()), 'run') . '</form>' : '')
            . ($reset ? '<form method="post" action="' . safe($url) . '" id="aa-import-mapreset" class="aa-import-actions" data-aa-confirm="' . safe(DetailConfig::resetConfirm()) . '">' . DetailPage::tokenFields(DetailPage::tokenPurpose($this->id()), 'reset_mapping') . '</form>' : '');
        return $form;
    }

    /**
     * The rows an empty mapping is offered to start with: the columns of the current dry run by the
     * fields named as they are (MappingSuggest). None once the mapping has a row or was saved by hand,
     * nor from a dry run of other settings - its columns may be gone.
     * @return array<string, array<string, string>> field id => the inputs of its row, as a post has them
     */
    private function suggested(Mapping $mapping): array
    {
        // an empty mapping saved by hand is the user's choice, not a start
        if (($mapping->rows !== []) || $this->def->isMappingEdited() || ($this->pairs === []) || !$this->pairsCurrent) {
            return [];
        }
        $columns = $this->sampleColumns();
        $fields = [];
        // a password is mapped by a choice, never by the name of a column
        foreach (array_diff_key($this->offered, $this->passwordIds) as $id => $field) {
            $fields[$id] = ['name' => (string) $field->getName(), 'date' => $field->getType() === 'date'];
        }
        return array_map(static fn(array $row): array => $row + ['text' => '', 'delim' => '', 'flag' => 't'], MappingSuggest::rows($fields, $columns, $this->kinds));
    }

    /** @return array<array-key, list<string>> the columns of the current dry run => their values in its sample; also
     *          the columns past the sample's limit, known by name, without values */
    private function sampleColumns(): array
    {
        $columns = array_fill_keys(array_keys($this->sourceNames()), []);
        foreach ($this->pairs as $pair) {
            foreach ($pair['source'] as $name => $value) {
                $columns[$name][] = (string) $value;
            }
        }
        return $columns;
    }

    /** @return list<string> the fields that get a row: every offered one of a small slice; of a big one
     *  the mapped ones, those of a refused post and the one asked to be added */
    private function rowFields(Mapping $mapping, array $posted): array
    {
        if (!$this->isBig()) {
            return array_keys($this->offered);
        }
        $want = [];
        foreach ($mapping->rows as $row) {
            $want[$row['to']] = true;
        }
        foreach (is_array($posted['m'] ?? null) ? $posted['m'] : [] as $id => $in) {
            $want[(string) $id] = true;
        }
        $add = $posted['add_field'] ?? null;
        if (self::isAdd($posted) && is_string($add)) {
            $want[$add] = true;
        }
        return array_values(array_filter(array_keys($this->offered), static fn(string $id): bool => isset($want[$id])));
    }

    /**
     * @param ?array{to:string, t:string, p:array<string, string>} $stored
     * @param ?array<mixed> $in the posted inputs of the row
     * @param ?array{source: array<string, string>, names?: list<string>, result: ?array<string, list<string>>, why: string} $pair
     * @param bool $stale show what is saved now when the posted row differs from it
     */
    private function rowHtml(string $id, ?array $stored, ?array $in, bool $isKey, ?array $pair, bool $stale = false): string
    {
        $field = $this->offered[$id];
        $name  = (string) $field->getName();
        $kind  = ($stored === null) ? null : $this->kindOf($stored);
        $keep  = ($stored !== null) && ($kind === null);
        $p     = (($stored !== null) && !$keep) ? $stored['p'] : [];
        $v     = ['kind' => ($stored === null) ? self::NONE : ($kind ?? self::KEEP), 'col' => '', 'text' => '', 'expr' => '', 'delim' => '', 'flag' => 't'];
        foreach (($kind === null) ? [] : self::inputsOf($kind, $stored['t']) as $input => $param) {
            $v[$input] = $p[$param] ?? $v[$input];
        }
        // a stored "u" takes the flag of a source field the item does not have: plain text
        $v['flag'] = ($v['flag'] === 'h') ? 'h' : 't';
        $kinds = [self::NONE => _m('do not import'), 'column' => _m('column of the source'), 'text' => _m('fixed text'), 'expr' => _m('expression')];
        // a password only from a column as it is - no text, expression, split or key
        $password = isset($this->passwordIds[$id]);
        $kinds    = array_intersect_key($kinds, array_flip([self::NONE, ...($password ? ['column'] : $this->kinds)]));
        if ($keep) {
            $kinds[self::KEEP] = _m('keep as it is');
        }
        $saved    = $v;
        $savedKey = $isKey;
        $gaveWay  = false;
        // posted inputs of a kind the row no longer offers - its stored row changed meanwhile - give way
        // to the stored row; so does a row the post did not have, one mapped meanwhile
        if (($in !== null) && isset($kinds[is_string($in['kind'] ?? null) ? $in['kind'] : self::NONE])) {
            foreach ($v as $input => $value) {
                $v[$input] = is_string($in[$input] ?? null) ? $in[$input] : (($input === 'kind') ? self::NONE : '');
            }
            $v['flag'] = ($v['flag'] === 'h') ? 'h' : 't';
            $isKey = ($in['key'] ?? null) === '1';
        } else {
            $gaveWay = $in !== null;
        }
        $differs = $stale && ($gaveWay || (self::usedInputs($v) !== self::usedInputs($saved)) || ($isKey !== $savedKey));
        $n      = 'm[' . $id . ']';
        $label  = static fn(string $text, string $kinds, string $control): string => '<label class="aa-import-in" data-aa-kind="' . $kinds . '"><span>' . $text . '</span> ' . $control . '</label>';
        $value  = ($keep ? '<p class="aa-import-kept">' . self::rowText($stored) . '</p>' : '')
            . $label(_m('Column'), 'column', $this->columnControl($n . '[col]', $v['col']) . $this->columnWarning($v['kind'], $v['col']))
            . ($password ? '' : $label(_m('Text'), 'text', self::textarea($n . '[text]', $v['text'], ''))
            . ($this->offersExpressions() ? $label(_m('Expression'), 'expr', self::textarea($n . '[expr]', $v['expr'], 'aa-import-expr')) : '')
            // every kind may give more values and HTML: one short line under the value
            . '<label class="aa-import-in aa-import-opt" data-aa-kind="column text expr"><span>' . _m('Split by') . '</span> <input' . htmlattr(['type' => 'text', 'name' => $n . '[delim]', 'value' => $v['delim'], 'size' => '3', 'title' => _m('For a field of more values: what separates them, such as a comma. Empty = one value.')]) . '></label>'
            // not ticked sends nothing: a column then keeps what the source says of its value, the rest is plain text
            . '<label class="aa-import-in aa-import-opt" data-aa-kind="column text expr">'
            . '<input type="checkbox" name="' . safe($n . '[flag]') . '" value="h"' . (($v['flag'] === 'h') ? ' checked' : '')
            . htmlattr(['aria-label' => _m('HTML: %1', [$name]), 'title' => _m('Tick to store the value as HTML. Not ticked, it is plain text - only a column the source itself gives as HTML stays HTML.')]) . '> <span>' . _m('HTML') . '</span></label>')
            . ($differs ? self::savedHtml((($stored === null) ? _m('do not import') : self::rowText($stored))
                . (($isKey !== $savedKey) ? ' · ' . ($savedKey ? _m('the key') : _m('not the key')) : '')
                . ($gaveWay ? ' ' . _m('What you sent for this row does not fit the saved row, so the form shows the saved one.') : '')) : '');
        return '<tr data-aa-field="' . safe($id) . '"' . ($differs ? ' class="aa-import-differs"' : '') . '><th scope="row">' . safe($name) . '<span class="aa-import-fid">' . safe($id) . '</span></th>'
            . '<td>' . self::select($n . '[kind]', $kinds, $v['kind'], _m('From: %1', [$name])) . '</td>'
            . '<td class="aa-import-mapval">' . $value . '</td>'
            . '<td>' . ($password ? '' : '<input type="checkbox" name="' . safe($n . '[key]') . '" value="1"' . ($isKey ? ' checked' : '') . ' aria-label="' . safe(_m('Key: %1', [$name])) . '">') . '</td>'
            . '<td class="aa-import-mapres">' . self::resultHtml($pair, $id) . '</td></tr>';
    }

    /** The column a row copies: chosen from the columns the source showed; one the row names that is not among
     *  them stays an option, so a look at the form never changes it. Typed - the known ones offered - when
     *  the page has no sample of the source, so that a column it does not know can be named. */
    private function columnControl(string $name, string $value): string
    {
        if ($this->columnsTyped()) {
            return '<input' . htmlattr(['type' => 'text', 'name' => $name, 'value' => $value, 'list' => self::COLUMNS_ID, 'autocomplete' => 'off']) . '>';
        }
        $options = ['' => _m('- choose -')] + array_combine($this->known, $this->known);
        if (!isset($options[$value])) {
            $options[$value] = $value;
        }
        return self::select($name, $options, $value, '');
    }

    /** No sample of the source as it is set now, or more columns than a select in every row should carry */
    private function columnsTyped(): bool
    {
        return ($this->pairs === []) || !$this->columnsCurrent || (count($this->known) > self::SELECT_UP_TO);
    }

    /** the known columns as the hints of the typed inputs (columnControl()), once for the form */
    private function columnListHtml(): string
    {
        $list = '';
        foreach ($this->known as $name) {
            $list .= '<option value="' . safe($name) . '">';
        }
        return '<datalist id="' . self::COLUMNS_ID . '">' . $list . '</datalist>';
    }

    /** @param array<string, string> $v the inputs of a row  @return array<string, string> those its kind uses, line ends as saved */
    private static function usedInputs(array $v): array
    {
        $used = ['kind' => $v['kind']];
        foreach (isset(self::ROWS[$v['kind']]) ? [...array_keys(self::ROWS[$v['kind']][1]), ...array_keys(self::OPTIONAL)] : [] as $input) {
            $used[$input] = self::lines($v[$input]);
        }
        return $used;
    }

    /** what is saved now beside a value of a stale post, which differs from it  @param string $html */
    private static function savedHtml(string $html): string
    {
        return '<p class="aa-import-saved">' . _m('Saved now:') . ' ' . $html . '</p>';
    }

    /** a warning when the column is not one the dry run read - copyfield of a missing column stores '' */
    private function columnWarning(string $kind, string $column): string
    {
        if (($kind !== 'column') || ($this->pairs === []) || ($column === '') || isset($this->sourceNames()[$column])) {
            return '';
        }
        return '<small class="aa-import-warn">' . _m('Not among the columns the source showed last time. If the source has no such column, the field is emptied.') . '</small>';
    }

    /** the values the mapping made of the field for the sample shown */
    private static function resultHtml(?array $pair, string $id): string
    {
        $values = $pair['result'][$id] ?? null;
        return is_array($values) ? implode('<br>', array_map(static fn($v): string => safe((string) $v), $values)) : '';
    }

    /** rows the form does not edit - param: targets and fields it does not offer - saved as they are */
    private function keptRowsHtml(Mapping $mapping): string
    {
        $items = '';
        foreach ($mapping->rows as $row) {
            if (!isset($this->offered[$row['to']])) {
                $param  = str_starts_with($row['to'], 'param:');
                $items .= '<li><code>' . safe($row['to']) . '</code>' . ($param ? ' <small>' . _m('the field the job parameter names') . '</small>' : '') . ' ' . self::rowText($row) . '</li>';
            }
        }
        return ($items === '') ? '' : '<div class="aa-import-keptrows"><p>' . _m('Rows this form does not edit. They are saved unchanged; Reset mapping from the source replaces them.') . '</p><ul>' . $items . '</ul></div>';
    }

    /** a stored row as text: its transformation and parameters
     *  @param array{to:string, t:string, p:array<string, string>} $row */
    private static function rowText(array $row): string
    {
        $params = [];
        foreach ($row['p'] as $name => $value) {
            $params[] = '<code>' . safe((string) $name) . '</code> <code>' . safe($value) . '</code>';
        }
        return '<code>' . safe($row['t']) . '</code> ' . implode(', ', $params);
    }

    /** store mode, where the key looks, and one click away the filter, validation and the expression after a stream
     *  @param string $idColumn the column of the item id the form starts with (MappingSuggest::idColumn()); '' = the stored key */
    private function optionsHtml(Mapping $mapping, array $posted, bool $stale = false, string $idColumn = ''): string
    {
        $text = static fn(string $name, string $stored): string => is_string($posted[$name] ?? null) ? $posted[$name] : (($posted === []) ? $stored : '');
        $mode = $text('store_mode', $mapping->storeMode);
        $modes = ['insert' => _m('Only insert new items; skip the existing ones'), 'update/insert' => _m('Update existing items and insert new ones'), 'update' => _m('Only update existing items')];
        $update  = $text('update_mode', ($mapping->updateMode === '') ? 'update' : $mapping->updateMode);
        $updates = [
            'update'        => _m('Set the fields the import fills'),
            'update_filled' => _m('Set the fields the import fills, but keep a stored value where the import has none'),
            'add'           => _m('Add the values to those the item has'),
            'overwrite'     => _m('Overwrite the whole item'),
        ];
        $silent  = ($posted === []) ? $mapping->silent : (($posted['silent'] ?? null) === '1');
        $choices = $this->binsChoices();
        $bins    = $text('key_bins', (string) array_search($this->storedBins(), $choices, true));
        $source  = $this->sourceBins();
        $labels  = [
            'source'    => ($source === null) ? _m('As the source says') : _m('As the source says (%1)', [DetailConfig::binsText($source)]),
            'active'    => _m('Only among active items'),
            'not_trash' => _m('Everywhere but the trash'),
            'stored'    => _m('As stored: %1', [DetailConfig::binsText($choices['stored'] ?? null)]),
        ];
        $radios = static function (string $name, array $options, string $checked): string {
            $html = '';
            foreach ($options as $value => $label) {
                $html .= '<label><input type="radio" name="' . $name . '" value="' . safe((string) $value) . '"' . (((string) $value === $checked) ? ' checked' : '') . '> ' . safe($label) . '</label>';
            }
            return $html;
        };
        $validate = ($posted === []) ? $mapping->validate : array_values(array_filter(is_array($posted['validate'] ?? null) ? $posted['validate'] : [], 'is_string'));
        $validate = array_values(array_filter($validate, static fn(string $v): bool => trim($v) !== ''));
        $filter   = $text('filter', $mapping->filter);
        $after    = $text('after_stream', $mapping->afterStream);
        $checks   = '';
        foreach ([...$validate, ''] as $expression) {
            $checks .= self::textarea('validate[]', $expression, '', _m('Check before storing'));
        }
        // what is saved now beside an option of a stale post that differs from it
        $code  = static fn(string $text): string => ($text === '') ? '—' : '<code>' . safe($text) . '</code>';
        $saved = static fn(bool $differs, string $html): string => ($stale && $differs) ? self::savedHtml($html) : '';
        $storedBins = (string) array_search($this->storedBins(), $choices, true);
        $keyed   = [
            self::KEY_FIELDS  => _m('The fields ticked in "Key" tell an item that is already in the slice'),
            self::KEY_ITEM_ID => _m('The id of the item in a column tells it, as in a file exported from the slice'),
            self::KEYLESS     => _m('The rows have no key - every row is added as a new item'),
        ];
        $storedKey = self::keyChoice($mapping);
        $key       = ($idColumn !== '') ? self::KEY_ITEM_ID : $text('keyless', $storedKey);
        $idColumn  = ($idColumn !== '') ? $idColumn : $text('id_column', $mapping->idColumn);
        $notes = [
            'keyless'  => $saved(($key !== $storedKey) || (($key === self::KEY_ITEM_ID) && ($idColumn !== $mapping->idColumn)), safe($keyed[$storedKey]) . (($storedKey === self::KEY_ITEM_ID) ? ' ' . $code($mapping->idColumn) : '')),
            'mode'     => $saved($mode !== $mapping->storeMode, safe($modes[$mapping->storeMode] ?? $mapping->storeMode)),
            'update'   => $saved($update !== (($mapping->updateMode === '') ? 'update' : $mapping->updateMode), safe($updates[$mapping->updateMode ?: 'update'])),
            'silent'   => $saved($silent !== $mapping->silent, safe($mapping->silent ? _m('Silently') : _m('Not silently'))),
            'bins'     => $saved($bins !== $storedBins, safe($labels[$storedBins] ?? '')),
            'filter'   => $saved(self::lines($filter) !== self::lines($mapping->filter), $code($mapping->filter)),
            'validate' => $saved(self::checks($validate) !== self::checks($mapping->validate), implode(' ', array_map($code, $mapping->validate)) ?: '—'),
            'after'    => $saved(self::lines($after) !== self::lines($mapping->afterStream), $code($mapping->afterStream)),
        ];
        $open = ($filter !== '') || ($after !== '') || ($validate !== []) || ($notes['filter'] . $notes['validate'] . $notes['after'] !== '');
        // a file at an address is read again by each step: it may change while the import runs
        $changes = Definition::sourceUploadable($this->def->sourceType()) ? '' : ' ' . _m('If the file changes while the import runs, some rows may be added twice or left out.');
        return '<div class="aa-import-mapopts">'
            . ($this->offersKeyChoice($mapping) ? '<fieldset><legend>' . _m('Key') . '</legend>' . $radios('keyless', $keyed, $key)
                . '<label class="aa-import-in"><span>' . _m('The column of the item id') . '</span> ' . $this->columnControl('id_column', $idColumn) . '</label>'
                . '<small>' . _m('Without a key, every run, a planned one too, adds all the rows again.') . $changes . '</small>' . $notes['keyless'] . '</fieldset>' : '')
            . '<fieldset><legend>' . _m('An item that is already in the slice') . '</legend>' . $radios('store_mode', $modes, $mode) . $notes['mode'] . '</fieldset>'
            . '<fieldset><legend>' . _m('How an item that is already in the slice is updated') . '</legend>' . $radios('update_mode', $updates, $update)
                . '<small>' . _m('Overwriting the whole item also clears the fields the import does not fill - not the passwords, and not the bin, dates, counts and author of the item unless the import fills them.') . '</small>' . $notes['update'] . '</fieldset>'
            . '<fieldset><legend>' . _m('Where the import looks for it') . '</legend>' . $radios('key_bins', array_intersect_key($labels, $choices), $bins) . $notes['bins'] . '</fieldset>'
            . '<fieldset><legend>' . _m('Silently') . '</legend><label><input type="checkbox" name="silent" value="1"' . ($silent ? ' checked' : '') . '> '
                . _m('Do not feed the items to other slices, send no notifications and run no actions on saving them; the date of the last edit stays') . '</label>'
                . '<small>' . _m('The computed fields are computed and the pages of the site are renewed all the same.') . '</small>' . $notes['silent'] . '</fieldset>'
            . '</div>'
            . (!$this->offersExpressions() ? '' : '<details class="aa-import-more"' . ($open ? ' open' : '') . '><summary>' . _m('Filter, checks and the expression after the import') . '</summary>'
            . '<label class="aa-import-in"><span>' . _m('Leave out the items of the source for which this expression gives nothing or 0') . '</span> ' . self::textarea('filter', $filter, 'aa-import-expr') . '</label>' . $notes['filter']
            . '<div class="aa-import-in"><span>' . _m('Checks before storing (an expression each; an empty one is dropped)') . '</span> ' . $checks . '</div>' . $notes['validate']
            . '<label class="aa-import-in"><span>' . (Definition::sourceOneStream($this->def->sourceType()) ? _m('Expression after the import is done') : _m('Expression after a stream is imported')) . '</span> ' . self::textarea('after_stream', $after, '') . '</label>' . $notes['after']
            . '</details>');
    }

    /** @param list<string> $checks  @return list<string> those a save keeps, as it stores them */
    private static function checks(array $checks): array
    {
        return array_values(array_map(self::lines(...), array_filter($checks, static fn(string $v): bool => trim($v) !== '')));
    }

    /** the key bins the source gives, or null when it cannot say now */
    private function sourceBins(): ?int
    {
        try {
            return Registry::create($this->def->sourceType(), Definition::settingsOf($this->def->snapshot()))->keyBins();
        } catch (\Throwable) {
            // a page that only reads logs nothing - a run asks the source again
            return null;
        }
    }

    /** whether the form offers expressions - not to a user who may not write them */
    private function offersExpressions(): bool
    {
        return in_array('expr', $this->kinds, true);
    }

    /** a slice with more fields offered than ALL_ROWS_UP_TO */
    private function isBig(): bool
    {
        return count($this->offered) > self::ALL_ROWS_UP_TO;
    }

    /** a big slice: a field not in the table is added by a post that saves nothing
     *  @param list<string> $rows the fields with a row */
    private function addFieldHtml(array $rows): string
    {
        if (!$this->isBig()) {
            return '';
        }
        $options = '<option value="">' . _m('Choose a field') . '</option>';
        foreach (array_diff_key($this->offered, array_flip($rows)) as $id => $field) {
            $options .= '<option value="' . safe((string) $id) . '">' . safe((string) $field->getName()) . ' (' . safe((string) $id) . ')</option>';
        }
        return '<p class="aa-import-addfield"><label>' . _m('Add field') . ' <select name="add_field">' . $options . '</select></label> '
            . DetailPage::button(_m('Add field'), '', ['name' => 'add', 'value' => '1', 'class' => 'aa-import-quiet'])
            . ' <small>' . _m('The slice has many fields, so only the mapped ones are listed. Adding a field saves nothing yet.') . '</small></p>';
    }

    // ------------------------------------------------------------ the columns of the source

    /** @return array<string, true> the source columns of all items of the dry run */
    private function sourceColumns(): array
    {
        $columns = [];
        foreach ($this->pairs as $pair) {
            foreach (array_keys($pair['source']) as $name) {
                $columns[(string) $name] = true;
            }
        }
        return $columns;
    }

    /** @return array<string, true> the names of all source fields of the items of the dry run - also of those
     *          its columns leave out, such as one past the sample's limit */
    private function sourceNames(): array
    {
        if ($this->names === null) {
            $this->names = [];
            foreach ($this->pairs as $pair) {
                foreach ([...($pair['names'] ?? []), ...array_keys($pair['source'])] as $name) {
                    $this->names[(string) $name] = true;
                }
            }
        }
        return $this->names;
    }

    /** @return array<string, true> the columns offered: those of the dry run, else those the stored rows copy */
    private function knownColumns(Mapping $mapping): array
    {
        return $this->sourceColumns() + array_fill_keys($mapping->copiedColumns(), true);
    }

    /** What the source gives: each column as {index:...} - a click puts it into an expression - with
     *  its value in the sample shown and the fields the mapping stores it in; a switch of samples, and
     *  whether the dry run ran with this mapping. */
    public function columnsHtml(Mapping $mapping, int $sample): string
    {
        $known  = $this->knownColumns($mapping);
        $sample = ($this->pairs === []) ? 0 : max(1, min($sample, count($this->pairs)));
        $html = '<div class="aa-import-columns">';
        $file = Definition::sourceUploadable($this->def->sourceType());
        if ($this->pairs === []) {
            $html .= '<p>' . ($file
                ? _m('This import reads an uploaded file, so there is no sample of the source here yet - upload the file on the tab Source. The columns below are those the mapping copies.')
                : _m('The columns of the source are not known yet. A check of the source or a dry run reads them with sample values. The mapping can be written without it, only without the offered columns and the result for the sample.')) . '</p>';
            // without a dry run the known columns are those the stored rows copy
            return $html . $this->columnTableHtml(array_fill_keys(array_keys($known), ''), $mapping, false) . $this->hintHtml() . '</div>';
        }
        $pair  = $this->pairs[$sample - 1];
        $links = [];
        for ($i = 1, $n = count($this->pairs); $i <= $n; $i++) {
            $links[] = ($i === $sample)
                ? '<strong aria-current="true">' . $i . '</strong>'
                : '<a href="' . safe(DetailPage::urlOf($this->def, ['tab' => 'mapping', 'sample' => (string) $i])) . '">' . $i . '</a>';
        }
        // rows a check of the source read have no result: the mapping was not asked
        $checked = ($pair['why'] === Run::SOURCE_ONLY);
        $html .= '<p class="aa-import-samplenav">' . ($checked ? _m('Sample row of the last check of the source') : _m('Sample item of the newest dry run')) . ': ' . implode(' ', $links)
            . ' <small>' . safe($checked ? _m('A dry run shows what the mapping makes of it.') : self::whyText($pair['why'])) . '</small></p>';
        if (!$this->pairsCurrent) {
            $html .= '<p class="aa-import-warn">' . _m('The mapping or the settings of the source changed since this dry run, so the result shown is that of them then. Run it again to see the result now.') . '</p>';
        }
        return $html . $this->columnTableHtml($pair['source'], $mapping, true) . $this->hintHtml() . '</div>';
    }

    /** @param array<string, string> $columns name => value of the sample ('' = none)
     *  @param bool $values with the values of the sample */
    private function columnTableHtml(array $columns, Mapping $mapping, bool $values): string
    {
        if (!$columns) {
            return '';
        }
        $expr = $this->offersExpressions();
        $html = '<table class="aa-import-cols"><thead><tr><th scope="col">' . ($expr ? _m('Column (a click inserts it)') : _m('Column')) . '</th>'
            . ($values ? '<th scope="col">' . _m('Value in the sample') . '</th>' : '') . '<th scope="col">' . _m('Where the mapping stores it') . '</th></tr></thead><tbody>';
        foreach ($columns as $name => $value) {
            $code  = self::indexOf((string) $name);
            $mark  = self::separatorIn((string) $name);
            $used  = $this->fieldsOf((string) $name, $code, $mapping);
            $html .= '<tr><td>' . (!$expr ? '<code>' . safe((string) $name) . '</code>' : (($code === null)
                ? '<code>' . safe((string) $name) . '</code> <small>' . (($mark === null)
                    ? _m('(a brace in the name: it cannot be written in an expression)')
                    : safe(_m('(the name holds %1, which AA uses inside expressions: it cannot be written in an expression)', [$mark]))) . '</small>'
                : '<button type="button" class="aa-import-col" data-aa-insert="' . safe($code) . '">' . safe($code) . '</button>')) . '</td>'
                . ($values ? '<td>' . safe($value) . '</td>' : '')
                . '<td>' . ($used ? safe(implode(', ', $used)) : '<span class="aa-import-nowhere">' . _m('nowhere') . '</span>') . '</td></tr>';
        }
        return $html . '</tbody></table>';
    }

    /** @return list<string> the names of the fields whose stored row copies column $name or reads it in an expression */
    private function fieldsOf(string $name, ?string $code, Mapping $mapping): array
    {
        $fields = [];
        foreach ($mapping->rows as $row) {
            $reads = (($row['t'] === 'copyfield') && (($row['p']['field2copy'] ?? null) === $name))
                || (($code !== null) && array_filter($row['p'], static fn(string $p): bool => str_contains($p, $code)));
            if ($reads) {
                $fields[] = isset($this->offered[$row['to']]) ? (string) $this->offered[$row['to']]->getName() : $row['to'];
            }
        }
        return array_values(array_unique($fields));
    }

    /** how an expression reads column $name: {index:...} with a colon as #:; null when a brace in the
     *  name would end or open a command, or a separator of ParamExplode() would split it into more
     *  parameters - the third one of {index} reads any item by its id */
    public static function indexOf(string $name): ?string
    {
        return ((strpbrk($name, '{}') !== false) || (self::separatorIn($name) !== null)) ? null : '{index:' . str_replace(':', '#:', $name) . '}';
    }

    /** the separator ParamExplode() uses inside parameters that $name holds; null = none */
    private static function separatorIn(string $name): ?string
    {
        foreach (['##S', '~@|_'] as $mark) {
            if (str_contains($name, $mark)) {
                return $mark;
            }
        }
        return null;
    }

    private function hintHtml(): string
    {
        return !$this->offersExpressions() ? '' : '<p><small>' . _m('A click on a column puts it into the expression the cursor was in last. The value of a column is text: do not pass it to commands that read text as a template again, such as {expand:...} or the parameters of {view...}.') . '</small></p>';
    }

    /** what the import would do with the item of the sample shown */
    private static function whyText(string $why): string
    {
        return match ($why) {
            ''          => _m('It would be stored.'),
            'SAME'      => _m('It would stay unchanged: the stored item holds the same.'),
            'SKIPPED'   => _m('It would be skipped by the store mode.'),
            'EMPTY_KEY' => _m('It would be skipped: its key came out empty.'),
            'VALIDATE'  => _m('It would not be stored: it failed a check before storing.'),
            'COMPLETE'  => _m('It would not be stored: it could not be completed for storing.'),
            'NO_KEY'    => _m('It would not be stored: the mapping has no key yet.'),
            'STORE'     => _m('It would not be stored: storing failed, or it is a duplicate that is skipped.'),
            'BAD_ID'    => _m('It would not be stored: its item id is not an id an item may have.'),
            'FOREIGN'   => _m('It would not be stored: its item id is of an item of another slice.'),
            'DUPLICATE_ID' => _m('It would not be stored: its item id is in the source once more, in an earlier row.'),
            'PASSWORD'  => _m('It would not be stored: its password is not the password itself but the form AA passes one in inside (AA_PASSWD:...).'),
            default     => _m('It would not be stored: %1', [$why]),
        };
    }

    // ------------------------------------------------------------ controls

    /** a text area; the line break after the tag keeps a value that starts with one */
    private static function textarea(string $name, string $value, string $class, string $label = ''): string
    {
        $attr = ['name' => $name, 'rows' => '2', 'cols' => '40', 'class' => $class, 'aria-label' => $label];
        if ($class === 'aa-import-expr') {
            $attr['data-aa-expr'] = '1';
        }
        return '<textarea' . htmlattr($attr) . ">\n" . safe($value) . '</textarea>';
    }

    /** @param array<string, string> $options value => label */
    private static function select(string $name, array $options, string $selected, string $label): string
    {
        $html = '';
        foreach ($options as $value => $text) {
            $html .= '<option value="' . safe((string) $value) . '"' . (((string) $value === $selected) ? ' selected' : '') . '>' . safe($text) . '</option>';
        }
        return '<select' . htmlattr(['name' => $name, 'aria-label' => $label]) . '>' . $html . '</select>';
    }

    private function id(): string
    {
        return (string) $this->def->getId();
    }
}
