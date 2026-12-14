<?php

declare(strict_types=1);

namespace AA\Credential;

use AA_Object;
use AA_Property;

/**
 * The keys of one outside service set for one module, or for one field of a slice, sealed in the
 * object store. Only Store reads and writes them - it checks the rights and which level answers.
 *
 * The id is derived from the owner, the field and the service, so there is never a second record
 * of them, and the seal is bound to the id and the owner: rows copied elsewhere do not open.
 * No object form or Manager edits a record - formRefusal() always refuses.
 */
final class Record extends AA_Object
{
    public const USES_NAME = false;

    /** the service, as Store names it */
    protected $vendor = '';
    /** '' - the keys of the whole module */
    protected $field = '';
    /** sealed JSON: context => key; '' is the key of the service itself */
    protected $sealed = '';
    protected $changed_by = '';
    protected $changed_at = 0;
    /** unixtime the keys stop working, as the one who set them said; 0 - not said */
    protected $expires = 0;

    public static function getClassProperties(): array
    {
        return [
            'vendor'     => new AA_Property('vendor', 'Service', 'string', false),
            'field'      => new AA_Property('field', 'Field', 'string', false),
            'sealed'     => new AA_Property('sealed', 'Keys', 'secret', false),
            'changed_by' => new AA_Property('changed_by', 'Changed by', 'string', false),
            'changed_at' => new AA_Property('changed_at', 'Changed', 'int', false),
            'expires'    => new AA_Property('expires', 'Expires', 'int', false),
        ];
    }

    /** The class name is written out, not self::class: a renamed class must still find its records. */
    public static function idFor(string $owner, string $field, string $vendor): string
    {
        return \string2id("AA\\Credential\\Record\n" . strtolower($owner) . "\n$field\n$vendor");
    }

    /**
     * The record of that place; null - none. Another class at the id is no record: save() of a record
     * replaces it (ownsItsId()).
     *
     * @throws \UnexpectedValueException the record at the id says it belongs to another owner, field or
     *                                   service - its rows were copied there
     */
    public static function find(string $owner, string $field, string $vendor): ?self
    {
        $record = self::load(self::idFor($owner, $field, $vendor), self::class);
        if (!($record instanceof self)) {
            return null;
        }
        if (!$record->ownsItsId()) {
            throw new \UnexpectedValueException("The record of the keys of $vendor at the place of module $owner belongs elsewhere");
        }
        return $record;
    }

    /** a new, empty record of that place */
    public static function make(string $owner, string $field, string $vendor): self
    {
        $record = new self();
        $record->setNew(self::idFor($owner, $field, $vendor), strtolower($owner));
        $record->field  = $field;
        $record->vendor = $vendor;
        return $record;
    }

    /**
     * @return array<string, Secret> context => key
     * @throws \UnexpectedValueException the keys do not open: another AA_SECRET, or rows copied or moved here
     */
    public function keys(): array
    {
        $json = $this->secret('sealed');
        $keys = ($json === null) ? [] : json_decode($json->reveal(), true);
        if (!is_array($keys)) {
            throw new \UnexpectedValueException("The keys of $this->vendor are damaged");
        }
        $out = [];
        foreach ($keys as $context => $key) {
            if (!is_string($key)) {
                throw new \UnexpectedValueException("The keys of $this->vendor are damaged");
            }
            $out[(string) $context] = new Secret($key);
        }
        return $out;
    }

    /**
     * Replaces all the keys of the record; they are sealed by save().
     *
     * @param array<string, string> $keys context => clear value
     * @throws \UnexpectedValueException a key is not UTF-8 text
     */
    public function setKeys(#[\SensitiveParameter] array $keys, string $uid, int $now, int $expires): void
    {
        try {
            $json = json_encode($keys, JSON_FORCE_OBJECT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            // dropped, not chained: the trace of json_encode() holds the keys
            throw new \UnexpectedValueException("The keys of $this->vendor are not text");
        }
        $this->setSecret('sealed', new Secret($json));
        $this->changed_by = $uid;
        $this->changed_at = $now;
        $this->expires    = max(0, $expires);
    }

    /** at the id of its owner, field and service, and its keys open - State Check asks */
    public function opens(): bool
    {
        if (!$this->ownsItsId()) {
            return false;
        }
        try {
            $this->keys();
            return true;
        } catch (\UnexpectedValueException) {
            return false;
        }
    }

    /** its keys open only with the former AA_SECRET (AA_SECRET_OLD) - State Check asks */
    public function sealedWithFormer(): bool
    {
        return $this->ownsItsId() && $this->secretNeedsFormer('sealed');
    }

    /** The keys as they are, sealed with the current AA_SECRET by the next save(). Nobody entered them
     *  anew, so who changed them and when stays.
     *  @throws \UnexpectedValueException the keys do not open */
    public function reseal(): void
    {
        $this->setSecret('sealed', $this->secret('sealed'));
    }

    public function vendor(): string
    {
        return (string) $this->vendor;
    }

    public function field(): string
    {
        return (string) $this->field;
    }

    public function changedBy(): string
    {
        return (string) $this->changed_by;
    }

    public function changedAt(): int
    {
        return (int) $this->changed_at;
    }

    public function expires(): int
    {
        return (int) $this->expires;
    }

    /** Keys are set through Store, which checks who may set them where - never by an object form. */
    public function formRefusal(): string
    {
        return _m('Keys of services are set on their own page, not in this form');
    }

    /** The record lies at the id of its owner, field and service - where find() looks for it. Not after
     *  AA\Optimize\ChangeModuleId, which gives the record a new owner, not a new id. */
    public function ownsItsId(): bool
    {
        return $this->getId() === self::idFor((string) $this->aa_owner, $this->field(), $this->vendor());
    }
}
