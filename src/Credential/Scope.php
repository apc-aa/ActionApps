<?php

declare(strict_types=1);

namespace AA\Credential;

use AA;
use AA_Field;
use AA_Module;
use AA_Module_Site;

/**
 * Whose keys a caller may use: those of its module, of one field of it, of the Site modules of its
 * websites - and the installation's. Of more websites the first that has the service answers.
 *
 * Build it only in code, from the module of the task or of the page - never from an id in an
 * address, a form or a template: whoever names the module chooses whose key is used.
 */
final class Scope
{
    public readonly string $module_id;   // lower case
    public readonly string $field_id;    // '' - no field
    /** @var list<string> the Site modules asked in this order; [] - no Site module level */
    public readonly array $site_ids;

    /**
     * @param array<string> $site_ids
     * @throws \InvalidArgumentException a module id is not a long id
     */
    private function __construct(string $module_id, string $field_id, array $site_ids)
    {
        $this->module_id = self::longId($module_id);
        $this->field_id  = $field_id;
        // the keys of a Site module are its module level - the same record must not count twice
        $this->site_ids  = array_values(array_diff(array_unique(array_map(self::longId(...), $site_ids)), [$this->module_id]));
    }

    /**
     * For a task that knows no website (a save, cron, an import): every Site module the module
     * belongs to, the oldest first.
     *
     * @param ?callable(string): array<string> $sites_of the Site modules a module belongs to, the oldest first - for tests without a database
     * @throws \InvalidArgumentException
     */
    public static function ofModule(string $module_id, ?callable $sites_of = null): self
    {
        $module_id = self::longId($module_id);
        return new self($module_id, '', ($sites_of ?? self::sitesOf(...))($module_id));
    }

    /**
     * For a caller that knows the website of the page (none does yet): its keys first, then those of
     * the module's other websites the website names in its "Additional aliases". The caller vouches
     * the module may use the keys of that Site module.
     *
     * @param ?callable(string): array<string> $sites_of as ofModule()
     * @param ?callable(string): array<mixed>  $named_by the Site modules a website names - for tests without a database
     * @throws \InvalidArgumentException
     */
    public static function ofModuleInSite(string $module_id, string $site_id, ?callable $sites_of = null, ?callable $named_by = null): self
    {
        [$module_id, $site_id] = [self::longId($module_id), self::longId($site_id)];
        $named = array_map(strtolower(...), array_filter(($named_by ?? self::namedBy(...))($site_id), is_string(...)));
        // the module must belong to a named website as well: its admin added the module, so both sides agreed
        $others = array_filter(($sites_of ?? self::sitesOf(...))($module_id), static fn(string $id): bool => in_array(strtolower($id), $named, true));
        return new self($module_id, '', [$site_id, ...$others]);
    }

    /** @throws \InvalidArgumentException not a field id of AA */
    public function withField(string $field_id): self
    {
        if (!AA_Field::isValidFieldId($field_id)) {
            throw new \InvalidArgumentException('A scope takes a field id of AA');
        }
        return new self($this->module_id, $field_id, $this->site_ids);
    }

    /** @return list<array{0: Level, 1: string, 2: string}> level, owning module, field; most specific first, never Install */
    public function levels(): array
    {
        $levels = [];
        if ($this->field_id !== '') {
            $levels[] = [Level::Field, $this->module_id, $this->field_id];
        }
        $levels[] = [Level::Module, $this->module_id, ''];
        foreach ($this->site_ids as $site_id) {
            $levels[] = [Level::Site, $site_id, ''];
        }
        return $levels;
    }

    /** the module a key of $level is stored for; null - the scope has no such level (Install never: config.php
     *  holds those keys), or more websites - which one's keys the level means is not said */
    public function owner(Level $level): ?string
    {
        $owners = array_column(array_filter($this->levels(), static fn(array $each): bool => $each[0] === $level), 1);
        return (count($owners) === 1) ? $owners[0] : null;
    }

    /** @throws \InvalidArgumentException */
    private static function longId(string $id): string
    {
        if (!is_long_id($id)) {
            throw new \InvalidArgumentException('A scope takes long ids of modules');
        }
        return strtolower($id);
    }

    /** @return array<string> */
    private static function sitesOf(string $module_id): array
    {
        // a Site module is a website of its own, also when another site uses it
        if (AA_Module::getModuleType($module_id) === 'W') {
            return [];
        }
        // the oldest Site module first - an order that does not depend on when the module joined which
        return array_reverse(AA::Contentcache()->get_result(['AA_Module', 'belongsToSites'], [$module_id]));
    }

    /** @return array<mixed> */
    private static function namedBy(string $site_id): array
    {
        return (array) AA_Module_Site::getOwnModule($site_id)?->getProperty('add_aliases');
    }
}
