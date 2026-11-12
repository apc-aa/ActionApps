<?php

declare(strict_types=1);

namespace AA\Credential;

use AA;
use AA_Field;
use AA_Module;

/**
 * Whose keys a caller may use: those of its module, of one field of it, of the Site module of its
 * website - and the installation's.
 *
 * Build it only in code, from the module of the task or of the page - never from an id in an
 * address, a form or a template: whoever names the module chooses whose key is used.
 */
final class Scope
{
    public readonly string $module_id;   // lower case
    public readonly string $field_id;    // '' - no field
    public readonly string $site_id;     // '' - no Site module level

    /** @throws \InvalidArgumentException a module id is not a long id */
    private function __construct(string $module_id, string $field_id, string $site_id)
    {
        $this->module_id = self::longId($module_id);
        $this->field_id  = $field_id;
        $site_id         = ($site_id === '') ? '' : self::longId($site_id);
        // the keys of a Site module are its module level - the same record must not count twice
        $this->site_id   = ($site_id === $this->module_id) ? '' : $site_id;
    }

    /**
     * The Site module is the single one the module belongs to; none when it belongs to no or
     * several - it is not known which website's key to use.
     *
     * @param ?callable(string): array<string> $sites_of the Site modules a module belongs to - for tests without a database
     * @throws \InvalidArgumentException
     */
    public static function ofModule(string $module_id, ?callable $sites_of = null): self
    {
        $module_id = self::longId($module_id);
        $sites     = ($sites_of ?? self::sitesOf(...))($module_id);
        return new self($module_id, '', (count($sites) === 1) ? (string) reset($sites) : '');
    }

    /**
     * The caller vouches the module may use the keys of that Site module.
     *
     * @throws \InvalidArgumentException
     */
    public static function ofModuleInSite(string $module_id, string $site_id): self
    {
        return new self($module_id, '', $site_id);
    }

    /** @throws \InvalidArgumentException not a field id of AA */
    public function withField(string $field_id): self
    {
        if (!AA_Field::isValidFieldId($field_id)) {
            throw new \InvalidArgumentException('A scope takes a field id of AA');
        }
        return new self($this->module_id, $field_id, $this->site_id);
    }

    /** @return list<array{0: Level, 1: string, 2: string}> level, owning module, field; most specific first, never Install */
    public function levels(): array
    {
        $levels = [];
        if ($this->field_id !== '') {
            $levels[] = [Level::Field, $this->module_id, $this->field_id];
        }
        $levels[] = [Level::Module, $this->module_id, ''];
        if ($this->site_id !== '') {
            $levels[] = [Level::Site, $this->site_id, ''];
        }
        return $levels;
    }

    /** the module a key of $level is stored for; null - the scope has no such level (Install never: config.php holds those keys) */
    public function owner(Level $level): ?string
    {
        foreach ($this->levels() as [$each, $owner]) {
            if ($each === $level) {
                return $owner;
            }
        }
        return null;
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
        return AA::Contentcache()->get_result(['AA_Module', 'belongsToSites'], [$module_id]);
    }
}
