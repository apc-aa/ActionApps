<?php

declare(strict_types=1);

namespace AA\Credential;

use AA\IO\DB\DB_AA;
use AA\Util\Secret as ServerSecret;

/**
 * Where a key for an outside service comes from: constants in the installation's
 * include/config.php.
 *     define('AA_APIKEY_NZIS_LOGIN', '...');   // vendor + context
 *     define('AA_APIKEY_CSU', '...');          // vendor alone
 * The more specific one wins. Callers ask resolve() and get a Secret, so they will not change
 * when keys get another home.
 *
 * A key is one line: it goes into HTTP headers, where a line break would add a header of its
 * own. A JSON key (a Google service account) fits on one line: paste the line `jq -c . key.json`
 * prints - its output ends with a line break, so file_get_contents() of it would not do.
 *
 * A missing key is a normal answer (null): a website that has not connected a service yet is a
 * normal state.
 *
 * A field, a module or the Site module of a website may have keys of its own (Record, sealed in the
 * database); resolveFor() asks them before config.php.
 */
final class Store
{
    private const PREFIX = 'AA_APIKEY_';
    /** the longest key put() takes - the JSON key of a Google service account is about 2.3 kB */
    private const MAX_LENGTH = 16384;

    /** logged by put() and forget(): module id | vendor:field_id:level[:contexts]:uid - never a value; the
     *  user column names the logged-in user, the one put() acted for may be another */
    public const EVENT_SET = 'KEY_SET';
    public const EVENT_DEL = 'KEY_DEL';
    /** logged when State Check seals the keys of a former AA_SECRET with the current one: how many records */
    public const EVENT_SEAL = 'KEY_SEAL';

    /**
     * The key for one vendor, or null when the installation has not got it.
     *
     * @param string $vendor  the service: 'csu', 'nzis', 'dataforseo', 'google', ...
     * @param string $context which of its keys: 'login', 'password', 'service_account', ...
     * @throws \UnexpectedValueException when the key holds CR, LF or NUL; the message names the constant only
     */
    public static function resolve(string $vendor, string $context = ''): ?Secret
    {
        return self::lookup(self::names($vendor, $context));
    }

    /**
     * The key for a caller: of the most specific level of $scope that has keys of the service, else of
     * config.php (resolve()). All keys of one service come from one level - a website that set its own
     * address of a service must not get the server's token sent there - so a record without the
     * $context answers with its key of the service, or with none.
     *
     * @throws \UnexpectedValueException a record of the service there does not open, or a more specific level
     *                                   has one under a former id of its module - the message names the
     *                                   service and the module, never a key
     */
    public static function resolveFor(Scope $scope, string $vendor, string $context = ''): ?Secret
    {
        $vendor = self::part($vendor);
        if ($vendor === '') {
            return null;
        }
        $levels = $scope->levels();
        foreach ($levels as $i => [, $owner, $field]) {
            try {
                $keys = Record::find($owner, $field, $vendor)?->keys();
            } catch (\UnexpectedValueException) {
                // a level whose record does not open never lets a less specific key in
                throw new \UnexpectedValueException("The keys of $vendor stored for module $owner do not open - enter them again");
            }
            if ($keys !== null) {
                self::refuseStray(array_slice($levels, 0, $i), $vendor);
                return $keys[self::part($context)] ?? $keys[''] ?? null;
            }
        }
        self::refuseStray($levels, $vendor);
        return self::resolve($vendor, $context);
    }

    /**
     * Which level answers for the service; null - none. A record that does not open answers too, and so
     * does one stored under a former id of the level's module - resolveFor() fails on them.
     *
     * @param list<string> $contexts the keys of the service config.php may hold - a vendor with a login and
     *                               a password often has no constant of the vendor alone
     */
    public static function levelFor(Scope $scope, string $vendor, array $contexts = ['']): ?Level
    {
        return self::answerFor($scope, $vendor, $contexts)[0] ?? null;
    }

    /**
     * As levelFor(), with the module whose keys answer - of more websites of a module only one does - and
     * whether its record can not be read, so resolveFor() fails.
     *
     * @param list<string> $contexts as levelFor()
     * @return ?array{0: Level, 1: string, 2: bool} level, its module ('' - config.php), the record does not open
     */
    public static function answerFor(Scope $scope, string $vendor, array $contexts = ['']): ?array
    {
        $vendor = self::part($vendor);
        if ($vendor === '') {
            return null;
        }
        $levels = $scope->levels();
        foreach ($levels as $i => [$level, $owner, $field]) {
            try {
                $record = Record::find($owner, $field, $vendor);
            } catch (\UnexpectedValueException) {
                return [$level, $owner, true];
            }
            if ($record) {
                $stray = self::stray(array_slice($levels, 0, $i), $vendor);
                return $stray ? [$stray[0], $stray[1], true] : [$level, $owner, !$record->opens()];
            }
        }
        if ($stray = self::stray($levels, $vendor)) {
            return [$stray[0], $stray[1], true];
        }
        foreach ($contexts as $context) {
            if (self::has($vendor, $context)) {
                return [Level::Install, '', false];
            }
        }
        return null;
    }

    /**
     * For a key page and State Check: what one level holds of the service - never a key, hints only of
     * that level. Install tells nothing of config.php but 'answers'. The hints are still a part of the
     * keys and this does not check rights: a page shows them only to whom mayManage() allows the level.
     *
     * @param list<string> $contexts as levelFor()
     * @return array{here: bool, damaged: bool, hints: array<string, string>, changed_by: string, changed_at: int, expires: int, answers: ?Level}
     */
    public static function stateFor(Scope $scope, Level $level, string $vendor, array $contexts = ['']): array
    {
        $state  = ['here' => false, 'damaged' => false, 'hints' => [], 'changed_by' => '', 'changed_at' => 0, 'expires' => 0, 'answers' => self::levelFor($scope, $vendor, $contexts)];
        $owner  = $scope->owner($level);
        $vendor = self::part($vendor);
        if (($owner === null) || ($vendor === '')) {
            return $state;
        }
        try {
            $record = Record::find($owner, self::fieldOf($scope, $level), $vendor);
        } catch (\UnexpectedValueException) {
            return ['here' => true, 'damaged' => true] + $state;
        }
        if ($record === null) {
            // the level answers with no record at its id: one lies under a former id of its module
            return ($state['answers'] === $level) ? ['here' => true, 'damaged' => true] + $state : $state;
        }
        $state = ['here' => true, 'changed_by' => $record->changedBy(), 'changed_at' => $record->changedAt(), 'expires' => $record->expires()] + $state;
        try {
            $state['hints'] = array_map(static fn(Secret $key): string => $key->hint(), $record->keys());
        } catch (\UnexpectedValueException) {
            $state['damaged'] = true;
        }
        return $state;
    }

    /**
     * Who may set and remove keys of a level: of a field the one who edits the fields of its slice, of a
     * module the one who sets the module, of a website the one who sets its Site module. Keys of the
     * installation are only in config.php.
     *
     * @param ?callable(string, string): bool $perm module id, letter of the right => has it - for tests
     */
    public static function mayManage(Scope $scope, Level $level, string $uid, ?callable $perm = null): bool
    {
        $owner = $scope->owner($level);
        if (($owner === null) || ($uid === '')) {
            return false;
        }
        class_exists(\AA_Perm::class);   // loads CheckPerms() and the PS_* letters - a cron or API request has not
        // CheckPerms() caches what it asks in the session, so only for the logged-in user
        $perm ??= static fn(string $module_id, string $letter): bool => ($uid === \AuthGetUid()) ? \CheckPerms($uid, 'slice', $module_id, $letter) : \AA::$perm->hasSlicePerm($uid, $module_id, $letter);

        // the letters mean other things in other module types - only 'A' means the settings in all of them
        return match ($level) {
            Level::Field   => \AA_Slice::isStoredSlice($owner) && $perm($owner, \PS_FIELDS),
            Level::Module  => $perm($owner, \PS_EDIT),
            Level::Site    => (\AA_Module_Site::getOwnModule($owner) !== null) && $perm($owner, \PS_MODW_SETTINGS),
            Level::Install => false,
        };
    }

    /**
     * Stores keys of a service at a level of $scope. Store checks the right itself - a page that forgot
     * to ask does not open a way around it.
     *
     * @param array<mixed> $keys    context => clear value, as a form may post it (a value that is no text is
     *                              refused); an empty one, or a context left out, keeps its stored key
     *                              only for the one who stored them last or a superadmin (keptKeys())
     * @param int          $expires unixtime the keys stop working, as the one who sets them says; 0 - not said
     * @return ?string why nothing was stored - translated, for the page; null - stored
     */
    public static function put(Scope $scope, Level $level, string $vendor, #[\SensitiveParameter] array $keys, string $uid, int $expires = 0): ?string
    {
        if (($refusal = self::refusal($scope, $level, $vendor, $uid)) !== null) {
            return $refusal;
        }
        if (!ServerSecret::isSet()) {
            return _m('Set AA_SECRET in config.php first');
        }
        $given = [];
        foreach ($keys as $context => $value) {
            if (!is_string($value)) {
                return _m('A key is text');
            }
            if ($value === '') {
                continue;
            }
            if (strlen($value) > self::MAX_LENGTH) {
                return _m('A key is at most %1 bytes long', [self::MAX_LENGTH]);
            }
            if (($value = self::oneLine($value)) === null) {
                return _m('A key is one line of text - only a JSON key may span more lines');
            }
            $given[self::part((string) $context)] = $value;
        }
        if (!$given) {
            return _m('No key is given');
        }
        [$owner, $field, $vendor] = [(string) $scope->owner($level), self::fieldOf($scope, $level), self::part($vendor)];

        // a new instance, not the loaded one: if the write fails, the request goes on with what is stored
        $record = Record::make($owner, $field, $vendor);
        $record->setKeys($given + self::keptKeys($owner, $field, $vendor, $uid), $uid, time(), $expires);
        DB_AA::transaction(static fn(): string|false => $record->save());
        \AA_Log::write(self::EVENT_SET, $owner, [$vendor, $field, $level->value, implode(',', array_keys($given)), $uid]);
        return null;
    }

    /**
     * Removes the keys of a service at a level of $scope - the next less specific level answers then.
     *
     * @return ?string why nothing was removed - translated, for the page; null - removed
     */
    public static function forget(Scope $scope, Level $level, string $vendor, string $uid): ?string
    {
        if (($refusal = self::refusal($scope, $level, $vendor, $uid)) !== null) {
            return $refusal;
        }
        [$owner, $field, $vendor] = [(string) $scope->owner($level), self::fieldOf($scope, $level), self::part($vendor)];
        $id = Record::idFor($owner, $field, $vendor);
        // a record that does not open goes too, another object at the id stays - it is not the keys; and so do
        // the records left under a former id of the module, which fail its service just the same
        $ids = \AA_Object::isClass(\AA_Object::storedIdentity($id)['aa_type'], Record::class) ? [$id] : [];
        $ids = array_values(array_unique([...$ids, ...self::recordIds(self::recordsOf([$owner], $vendor), $owner, $field)]));
        if (!$ids) {
            return _m('No key of this service is set here');
        }
        DB_AA::transaction(static fn(): bool => Record::deleteObjects($ids));
        \AA_Log::write(self::EVENT_DEL, $owner, [$vendor, $field, $level->value, $uid]);
        return null;
    }

    /**
     * The stored keys put() keeps beside the ones given. A service may take its address and its token as two
     * keys: whoever enters only a new address must not get the token somebody else entered sent there - so
     * they stay only for the one who stored them last, or a superadmin. A record that does not open keeps none.
     *
     * @return array<string, string> context => clear value
     */
    private static function keptKeys(string $owner, string $field, string $vendor, string $uid): array
    {
        try {
            $record = Record::find($owner, $field, $vendor);
            if (($record === null) || (($record->changedBy() !== $uid) && !self::isSuperadmin($uid))) {
                return [];
            }
            return array_map(static fn(Secret $key): string => $key->reveal(), $record->keys());
        } catch (\UnexpectedValueException) {
            return [];
        }
    }

    /** IsSuperadmin() caches what it asks in the session, so only for the logged-in user */
    private static function isSuperadmin(string $uid): bool
    {
        class_exists(\AA_Perm::class);   // loads IsSuperadmin()
        return ($uid === \AuthGetUid()) ? \IsSuperadmin() : \AA::$perm->isSuperadminUser($uid);
    }

    /** why put() or forget() must not touch the level - translated; null - they may */
    private static function refusal(Scope $scope, Level $level, string $vendor, string $uid): ?string
    {
        return match (true) {
            $level === Level::Install            => _m('The keys of the server are set in its config.php'),
            $scope->owner($level) === null       => _m('The keys can not be set at this level here'),
            !self::mayManage($scope, $level, $uid) => _m('You may not change the keys here'),
            self::part($vendor) === ''           => _m('No service is named'),
            default                              => null,
        };
    }

    /** whether the constant is set, damaged or not - resolve() tells the difference */
    public static function has(string $vendor, string $context = ''): bool
    {
        return !is_null(self::first(self::names($vendor, $context)));
    }

    /**
     * For State Check and forms: whether it is there and which one it is - never the whole value.
     * The hint is still part of the key and the text is not escaped: print it into HTML only
     * through safe(), and only to people who may manage the key.
     */
    public static function describe(string $vendor, string $context = ''): string
    {
        $name = self::first(self::names($vendor, $context));
        return match (true) {
            is_null($name)                   => _m('not set'),
            self::breaks(self::value($name)) => _m('damaged (a line break or NUL in %1)', [$name]),
            default                          => _m('set (%1)', [(new Secret(self::value($name)))->hint()]),
        };
    }

    /**
     * The key constants among $constants that hold CR, LF or NUL - names only, for State Check.
     * @param array<string, mixed> $constants name => value, as get_defined_constants(true)['user']
     * @return list<string>
     */
    public static function damagedIn(#[\SensitiveParameter] array $constants): array
    {
        $damaged = [];
        foreach ($constants as $name => $value) {
            if (str_starts_with((string) $name, self::PREFIX) && is_string($value) && self::breaks($value)) {
                $damaged[] = (string) $name;
            }
        }
        return $damaged;
    }

    /**
     * Constant names for one key, most specific first.
     *
     * @return list<string>
     */
    public static function names(string $vendor, string $context = ''): array
    {
        $vendor  = self::part($vendor);
        $context = self::part($context);
        if ($vendor === '') {
            return [];
        }

        return $context === ''
            ? [self::PREFIX . $vendor]
            : [self::PREFIX . "{$vendor}_{$context}", self::PREFIX . $vendor];
    }

    /**
     * The key of the first of $names that is set.
     *
     * @param list<string> $names
     * @throws \UnexpectedValueException the key holds CR, LF or NUL
     */
    private static function lookup(array $names): ?Secret
    {
        $name = self::first($names);
        if (is_null($name)) {
            return null;
        }
        $value = self::value($name);
        if (self::breaks($value)) {
            throw new \UnexpectedValueException("$name holds a line break or NUL - fix it in the configuration");
        }

        return new Secret($value);
    }

    /**
     * The first of $names that holds a key; null when none does.
     *
     * @param list<string> $names
     */
    private static function first(array $names): ?string
    {
        foreach ($names as $name) {
            if (self::value($name) !== '') {
                return $name;
            }
        }

        return null;
    }

    /** The constant as text; '' when it is not defined or holds no text. */
    private static function value(string $name): string
    {
        $value = defined($name) ? constant($name) : null;

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * AA\Optimize\ChangeModuleId gives a record the new id of its module as owner, not a new id, so find()
     * no longer sees it, and the module would silently be paid with a less specific key.
     *
     * @param list<array{0: Level, 1: string, 2: string}> $levels as Scope::levels() - the ones that have no record
     * @throws \UnexpectedValueException one of them has a record of the service under a former id
     */
    private static function refuseStray(array $levels, string $vendor): void
    {
        if ($stray = self::stray($levels, $vendor)) {
            throw new \UnexpectedValueException("The keys of $vendor for module $stray[1] were stored under a former id of the module - enter them again");
        }
    }

    /**
     * The first of $levels with a record of the service that is not at the id of its place, and none for no
     * level. Asked only for levels with no record at their id, so any record of the level counts.
     *
     * @param list<array{0: Level, 1: string, 2: string}> $levels as Scope::levels()
     * @return ?array{0: Level, 1: string, 2: string} the one of $levels
     */
    private static function stray(array $levels, string $vendor): ?array
    {
        if (!$levels) {
            return null;
        }
        $rows = self::recordsOf(array_values(array_unique(array_column($levels, 1))), $vendor);
        foreach ($levels as $each) {
            if (self::recordIds($rows, $each[1], $each[2])) {
                return $each;
            }
        }
        return null;
    }

    /**
     * The records of the service stored for the owners, at the id of their place or under a former id of
     * the module - one read over the indexes of object_text (property for the service, object_id for the rest).
     *
     * @param list<string> $owners
     * @return list<array<string, mixed>> object_id, vendor, owner, field
     */
    private static function recordsOf(array $owners, string $vendor): array
    {
        $rows = DB_AA::select([], 'SELECT o1.object_id, o1.value AS vendor, o2.value AS owner, o3.value AS field FROM `object_text` AS o1 INNER JOIN `object_text` AS o2 ON o2.object_id = o1.object_id INNER JOIN `object_text` AS o3 ON o3.object_id = o1.object_id INNER JOIN `object_text` AS o4 ON o4.object_id = o1.object_id', [
            ['o1.property', 'vendor'],
            ['o1.value', $vendor],
            ['o2.property', 'aa_owner'],
            ['o2.value', $owners],
            ['o3.property', 'field'],
            ['o4.property', 'aa_type'],
            ['o4.value', Record::class],
        ]);
        // the database compares without case - the service must match exactly
        return array_values(array_filter($rows, static fn(array $row): bool => (string) $row['vendor'] === $vendor));
    }

    /**
     * @param list<array<string, mixed>> $rows as recordsOf()
     * @return list<string> the ids of the records of the owner's field ('' - of the whole module)
     */
    private static function recordIds(array $rows, string $owner, string $field): array
    {
        $ids = [];
        foreach ($rows as $row) {
            // the record of another field of the module is not this one's
            if ((strcasecmp((string) $row['owner'], $owner) === 0) && ((string) $row['field'] === $field)) {
                $ids[] = (string) $row['object_id'];
            }
        }
        return $ids;
    }

    private static function fieldOf(Scope $scope, Level $level): string
    {
        return ($level === Level::Field) ? $scope->field_id : '';
    }

    /**
     * The value as one line: as given, or a JSON key (a Google service account file) compacted;
     * null - another text with a line break or NUL, or no UTF-8.
     */
    private static function oneLine(#[\SensitiveParameter] string $value): ?string
    {
        if (!mb_check_encoding($value, 'UTF-8')) {
            return null;
        }
        if (!self::breaks($value)) {
            return $value;
        }
        try {
            $json = json_decode($value, false, 512, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);
            return (is_array($json) || is_object($json)) ? json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR) : null;
        } catch (\JsonException) {
            return null;
        }
    }

    private static function breaks(string $value): bool
    {
        return strpbrk($value, "\r\n\0") !== false;
    }

    /** a name of a service or a context as keys are stored under it ('login' -> 'LOGIN') */
    public static function part(string $name): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]+/', '_', trim($name, " \t\n\r\0\x0B_")));
    }
}
