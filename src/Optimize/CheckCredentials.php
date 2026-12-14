<?php

declare(strict_types=1);

namespace AA\Optimize;

use AA\Credential\Record;
use AA\Credential\Store;
use AA\IO\DB\DB_AA;
use AA\Util\Secret;

/** Keys of services a website, module or field set for itself are sealed in the database with
 *  AA_SECRET. When it changes they no longer open; when a module gets another id they lie where no lookup
 *  finds them - either way only the runs of that module's service would show it. Finds the records by
 *  their aa_type (index) and opens each - never showing a key or a part of it.
 *
 *  A change of AA_SECRET with the former one kept as AA_SECRET_OLD: the keys open, Repair seals them with
 *  the current one, and then the check says AA_SECRET_OLD can leave config.php.
 */
class CheckCredentials extends AbstractOptimize
{
    /** how long before the end a key set to expire is reported */
    private const EXPIRY_NOTICE = 14 * 86400;
    /** rows of evidence per finding */
    private const ROWS = 20;

    public static function name(): string
    {
        return _m('Keys of services');
    }

    public static function description(): string
    {
        return _m('Checks that the keys of services stored in the database open with AA_SECRET of config.php and tells which of them expire soon.');
    }

    public static function types(): array
    {
        return [self::CHECK_BASIC];
    }

    public static function category(): string
    {
        return 'security';
    }

    public static function actions(): array
    {
        return ['test', 'repair'];
    }

    public function findings(): array
    {
        return self::findingsFor(self::records(), Secret::isSet(), time(), strlen(defined('AA_SECRET_OLD') ? (string) constant('AA_SECRET_OLD') : ''));
    }

    /** Seals the keys that open only with AA_SECRET_OLD with the current AA_SECRET - who set them and when
     *  stays, nobody entered them anew.
     *
     *  Removes the records stored under a former id of their module once the module has its keys there
     *  again. No lookup finds them, but they fail the module's service - removed earlier, the service would
     *  quietly be paid with the website's or the server's key. A record that does not open at its place
     *  stays: the AA_SECRET it was sealed with may come back. */
    public function repair(): bool
    {
        [$ids, $kept, $former] = [[], 0, []];
        foreach (self::stored() as $record) {
            if ($record->sealedWithFormer()) {
                $record->reseal();
                $former[] = $record;
            }
            if ($record->ownsItsId()) {
                continue;
            }
            try {
                $entered = Record::find((string) $record->getOwnerId(), $record->field(), $record->vendor()) !== null;
            } catch (\UnexpectedValueException) {
                $entered = false;   // what lies there is no record of the module - it does not answer for it
            }
            if ($entered) {
                $ids[] = (string) $record->getId();
            } else {
                ++$kept;
            }
        }
        if ($former) {
            // all or none: a half done run would leave the count of the log wrong
            DB_AA::transaction(static function () use ($former): void {
                foreach ($former as $record) {
                    if ($record->save() === false) {
                        throw new \RuntimeException('A record of keys could not be saved');
                    }
                }
            });
            \AA_Log::write(Store::EVENT_SEAL, '', [count($former)]);
        }
        if ($ids) {
            DB_AA::transaction(static fn(): bool => Record::deleteObjects($ids));
        }
        $this->message(_m('Sealed %1 keys of services of the former AA_SECRET with the current one.', [count($former)]) . ' ' . _m('Removed %1 keys of services stored under a former id of their module.', [count($ids)]) . ($kept ? ' ' . _m('%1 stay till the keys of their module are entered again.', [$kept]) : ''));
        return true;
    }

    /**
     * @param list<array{module: string, vendor: string, field: string, changed_at: int, expires: int, placed: bool, opens: bool, former: bool}> $records
     * @param int $former_bytes the length of AA_SECRET_OLD in config.php; 0 - none
     * @return Finding[]
     */
    public static function findingsFor(array $records, bool $secret_set, int $now, int $former_bytes = 0): array
    {
        $findings = self::findingsOf($records, $secret_set, $now);
        $serious  = array_filter($findings, static fn(Finding $f): bool => $f->severity === Finding::ERROR);
        $in_use   = array_filter($records, static fn(array $r): bool => $r['former']);
        if (($former_bytes > 0) && ($former_bytes < Secret::MIN_LENGTH)) {
            $findings[] = new Finding(Finding::WARNING, _m('AA_SECRET_OLD is shorter than %1 bytes, so it is ignored', [Secret::MIN_LENGTH]), advice: _m('AA_SECRET_OLD has to be the whole former AA_SECRET. Remove it from config.php when no key needs it.'), key: 'former-short');
        } elseif (($former_bytes > 0) && !$in_use && !$serious) {
            // not beside keys that do not open: the former secret in config.php may be a wrong one, still to be put right
            $findings[] = new Finding(Finding::INFO, _m('No key of a service needs AA_SECRET_OLD any more'), advice: _m('Remove AA_SECRET_OLD from config.php.'), key: 'former-unneeded');
        }
        return $findings ?: [$records
            ? new Finding(Finding::OK, _m('%1 keys of services are stored in the database, all of them open', [count($records)]), count: count($records))
            : new Finding(Finding::OK, _m('No key of a service is stored in the database'))];
    }

    /**
     * @param list<array{module: string, vendor: string, field: string, changed_at: int, expires: int, placed: bool, opens: bool, former: bool}> $records
     * @return Finding[] what is wrong with the records; none - nothing
     */
    private static function findingsOf(array $records, bool $secret_set, int $now): array
    {
        if (!$records) {
            return [];
        }
        $again = _m('Enter the keys again on the page Keys of services of the module.');
        if (!$secret_set) {
            return [new Finding(Finding::ERROR, _m('%1 keys of services are stored in the database, but config.php has no AA_SECRET to open them', [count($records)]), count: count($records), evidence: self::evidence($records, false), advice: _m('Put the AA_SECRET the keys were stored with back into config.php.') . ' ' . _m('With a new AA_SECRET:') . ' ' . $again, key: 'no-secret')];
        }
        $findings = [];
        $moved    = array_values(array_filter($records, static fn(array $r): bool => !$r['placed']));
        if ($moved) {
            $findings[] = new Finding(Finding::ERROR, _m('%1 keys of services lie under a former id of their module', [count($moved)]), count: count($moved), evidence: self::evidence($moved, false), advice: _m('The module got another id, so its service fails.') . ' ' . $again . ' ' . _m('Then Repair removes the old records.'), repairable: true, key: 'moved');
        }
        $damaged = array_values(array_filter($records, static fn(array $r): bool => $r['placed'] && !$r['opens']));
        if ($damaged) {
            $findings[] = new Finding(Finding::ERROR, _m('%1 keys of services stored in the database do not open', [count($damaged)]), count: count($damaged), evidence: self::evidence($damaged, false), advice: _m('AA_SECRET in config.php changed.') . ' ' . _m('Put the former AA_SECRET into config.php as AA_SECRET_OLD: the keys open again and Repair seals them with the current one.') . ' ' . _m('Without the former AA_SECRET:') . ' ' . $again, key: 'damaged');
        }
        $former = array_values(array_filter($records, static fn(array $r): bool => $r['former']));
        if ($former) {
            $findings[] = new Finding(Finding::WARNING, _m('%1 keys of services are sealed with the former AA_SECRET (AA_SECRET_OLD)', [count($former)]), count: count($former), evidence: self::evidence($former, false), advice: _m('Repair seals them with the current AA_SECRET. Then AA_SECRET_OLD can be removed from config.php.'), repairable: true, key: 'former');
        }
        $expiring = array_values(array_filter($records, static fn(array $r): bool => $r['opens'] && ($r['expires'] > 0) && ($r['expires'] <= $now + self::EXPIRY_NOTICE)));
        if ($expiring) {
            $findings[] = new Finding(Finding::WARNING, _m('%1 keys of services expire within %2 days or have expired', [count($expiring), self::EXPIRY_NOTICE / 86400]), count: count($expiring), evidence: self::evidence($expiring, true), advice: _m('Get new keys from the service and enter them on the page Keys of services of the module.'), key: 'expiring');
        }
        return $findings;
    }

    /** @return list<array{module: string, vendor: string, field: string, changed_at: int, expires: int, placed: bool, opens: bool, former: bool}> */
    private static function records(): array
    {
        $records = array_map(static fn(Record $record): array => ['owner' => (string) $record->getOwnerId(), 'vendor' => $record->vendor(), 'field' => $record->field(), 'changed_at' => $record->changedAt(), 'expires' => $record->expires(), 'placed' => $record->ownsItsId(), 'opens' => $record->opens(), 'former' => $record->sealedWithFormer()], self::stored());
        $names = $records ? DB_AA::select(['unpackid' => 'name'], 'SELECT LOWER(HEX(`id`)) AS unpackid, `name` FROM `module`', [['id', array_values(array_unique(array_column($records, 'owner'))), 'l']]) : [];
        return array_map(static fn(array $r): array => ['module' => (string) ($names[$r['owner']] ?? $r['owner'])] + array_diff_key($r, ['owner' => 1]), $records);
    }

    /** @return list<Record> found by their aa_type (index property), each loaded by its id */
    private static function stored(): array
    {
        $records = [];
        foreach (DB_AA::select([], 'SELECT object_id FROM `object_text`', [['property', 'aa_type'], ['value', Record::class]]) as $row) {
            $record = Record::load((string) $row['object_id'], Record::class);
            if ($record instanceof Record) {
                $records[] = $record;
            }
        }
        return $records;
    }

    /** @param list<array{module: string, vendor: string, field: string, changed_at: int, expires: int, placed: bool, opens: bool, former: bool}> $records
     *  @return list<array<string, string>> */
    private static function evidence(array $records, bool $expiry): array
    {
        return array_map(static fn(array $r): array => [
            _m('Module')  => safe($r['module']),
            _m('Service') => safe($r['vendor']),
            _m('Field')   => safe($r['field']),
            _m('Changed') => $r['changed_at'] ? date('Y-m-d H:i', $r['changed_at']) : '',
        ] + ($expiry ? [_m('Expires') => date('Y-m-d', $r['expires'])] : []), array_slice($records, 0, self::ROWS));
    }
}
