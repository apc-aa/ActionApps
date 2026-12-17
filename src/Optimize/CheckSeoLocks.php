<?php

declare(strict_types=1);

namespace AA\Optimize;

use AA\IO\DB\DB_AA;
use AA\Util\Adminlink;
use AA_Inserter_Seo;
use AA_Slice;
use ItemContent;

/** A SEO Name field with a lock (seo:<source>:<lock>) keeps its address once the lock gives anything but
 *  empty or 0. An alias the slice does not have stays in the text as written - the lock then holds from the
 *  start and the address never follows the name, with no error anywhere. An alias of another slice read by
 *  {item:...} in the lock is listed too.
 */
class CheckSeoLocks extends AbstractOptimize
{
    public static function name(): string
    {
        return _m('Address locks with an unknown alias');
    }

    public static function description(): string
    {
        return _m('Lists the SEO Name fields whose lock (seo:<source>:<lock>) uses an alias the slice does not have. The alias stays in the text, so the lock holds from the start and the address never follows the name.');
    }

    public static function category(): string
    {
        return 'content';
    }

    /** a LIKE scan over all field definitions */
    public static function types(): array
    {
        return [self::CHECK_EXTENDED];
    }

    public static function actions(): array
    {
        return ['test'];
    }

    public function findings(): array
    {
        $fields = [];
        $stored = [];   // slice id => a stored slice
        foreach (DB_AA::select([], 'SELECT LOWER(HEX(`slice_id`)) AS sid, `id`, `input_insert_func` FROM `field`', [['input_insert_func', 'seo:', 'BEGIN']]) as $row) {
            $sid = (string) $row['sid'];
            [, $lock] = AA_Inserter_Seo::definition(substr((string) $row['input_insert_func'], 4));
            if (($lock === null) || !($stored[$sid] ??= AA_Slice::isStoredSlice($sid)) || !($slice = AA_Slice::getOwnModule($sid))) {
                continue;
            }
            // the aliases the lock is expanded with - a setting field (_...) knows those of the other setting fields
            $known = ItemContent::computingAliases($sid, $slice->getFields(str_starts_with((string) $row['id'], '_')))->getNames();
            if ($unknown = self::unknownAliases($lock, $known)) {
                $fields[] = ['slice' => $sid, 'field' => (string) $row['id'], 'aliases' => $unknown];
            }
        }
        return self::findingsFor($fields, static fn(string $module_id, bool $link): string => AA_Slice::getModuleNameSafe($module_id, $link));
    }

    /**
     * @param string[] $known the aliases of the slice
     * @return string[] the aliases in the lock the slice does not have
     */
    public static function unknownAliases(string $lock, array $known): array
    {
        preg_match_all('/_#[A-Z0-9_#]{8}/', $lock, $matches);
        return array_values(array_diff(array_unique($matches[0]), $known));
    }

    /**
     * @param list<array{slice: string, field: string, aliases: string[]}> $fields fields whose lock uses unknown aliases
     * @param \Closure(string, bool): string $name module id, as a link => its name, HTML-escaped
     * @return Finding[]
     */
    public static function findingsFor(array $fields, \Closure $name): array
    {
        if (!$fields) {
            return [new Finding(Finding::OK, _m('Every address lock uses aliases of its slice'))];
        }
        $evidence = [];
        foreach ($fields as $field) {
            $evidence[] = [
                _m('Slice')   => $name($field['slice'], true),
                _m('Field')   => a_href(Adminlink::fieldUrl($field['slice'], $field['field']), safe($field['field'])),
                _m('Aliases') => safe(implode(', ', $field['aliases'])),
            ];
        }
        return [new Finding(
            Finding::WARNING,
            _m('%1 address locks use an alias the slice does not have', [count($evidence)]),
            evidence: $evidence,
            advice: _m('Such a lock holds from the start, so the address never follows the name. Add the alias to a field of the slice, or correct the lock in the field settings (Insert function).'),
        )];
    }
}
