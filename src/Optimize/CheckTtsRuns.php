<?php

declare(strict_types=1);

namespace AA\Optimize;

use AA\IO\DB\DB_AA;
use AA\Tts\AaItemAccess;
use AA\Tts\Budget;
use AA_Log;

/**
 * Items are read aloud in the task queue, long after they were stored: a failed conversion, a key over its
 * monthly limit or a queue that does not run leaves an item without its audio and nobody sees why.
 * Read are the log rows of the month (index type_time), the queue rows of the task (index selector) and one item
 * per key, field and voice - its field tells whether the voice is the fallback one.
 */
class CheckTtsRuns extends AbstractOptimize
{
    private const DAY = 86400;
    /** a provider outage writes up to ten rows per item */
    private const ROWS = 5000;
    private const EVIDENCE = 10;
    /** items of one key, field and voice asked before giving up - a deleted item does not tell */
    private const TRIES = 3;

    public static function name(): string
    {
        return _m('Reading aloud');
    }

    public static function description(): string
    {
        return _m('Warns about items whose text was not turned into audio in the last day, keys of the text to speech service over their monthly limit of characters and conversions the task queue has not run for over a day.');
    }

    public static function types(): array
    {
        return [self::CHECK_BASIC];
    }

    public static function category(): string
    {
        return 'feeds';
    }

    public static function actions(): array
    {
        return ['test'];
    }

    /** @return Finding[] */
    public function findings(): array
    {
        $now   = time();
        $month = Budget::monthStart($now);
        $items = new AaItemAccess();
        return self::findingsFor(
            self::logRows(Budget::EVENT_FAILED, min($month, $now - self::DAY)),
            self::logRows(Budget::EVENT, $month),
            DB_AA::select([], 'SELECT `selector`, `execute_after` FROM `toexecute`', self::waitingWhere($now), ['execute_after'], null, self::ROWS),
            static function (string $item_id, string $field_id) use ($items): ?array {
                $setting = $items->load($item_id, $field_id)?->setting;
                return ($setting === null) ? null : [$setting->voice, $setting->fallbackVoice];
            },
            $now,
        );
    }

    /**
     * a deferred task (the key waits for the next month) is due in the future, so it is left out
     * @return list<array<mixed>>
     */
    public static function waitingWhere(int $now): array
    {
        return [['selector', 'tts-', 'BEGIN'], ['execute_after', $now - self::DAY, '<']];
    }

    /**
     * @param list<array<string, mixed>> $failures Budget::EVENT_FAILED log rows (time, selector, params "kind:item:field") of this month and the last day
     * @param list<array<string, mixed>> $reads    Budget::EVENT log rows (time, selector, params "chars:voice:item:field") of this month
     * @param list<array<string, mixed>> $tasks    queue rows (selector "tts-<field>-<item>", execute_after) due over a day ago
     * @param \Closure(string, string): ?array{0: string, 1: string} $voices item, field => the voice and the fallback voice of the field; null - gone
     * @return Finding[]
     */
    public static function findingsFor(array $failures, array $reads, array $tasks, \Closure $voices, int $now): array
    {
        $month    = Budget::monthStart($now);
        $findings = self::failed($failures, $now - self::DAY);
        $capped   = [];   // key => time of the first cap row
        foreach ($failures as $row) {
            [$kind] = explode(':', (string) $row['params'], 2);
            if (($kind === Budget::FAILED_CAP) && ((int) $row['time'] >= $month)) {
                $key          = (string) $row['selector'];
                $capped[$key] = min($capped[$key] ?? PHP_INT_MAX, (int) $row['time']);
            }
        }
        $used     = [];   // key => characters this month
        $fallback = [];   // key => [voice => first time]
        $asked    = [];   // key, field, voice => is a fallback - one item tells for the others
        $tries    = [];   // key, field, voice => items asked
        foreach ($reads as $row) {
            if ((int) $row['time'] < $month) {
                continue;
            }
            $key = (string) $row['selector'];
            [$chars, $voice, $item, $field] = explode(':', (string) $row['params'], 4) + ['', '', '', ''];
            $used[$key] = ($used[$key] ?? 0) + (int) $chars;
            $group = "$key:$field:$voice";
            if (!isset($asked[$group]) && (($tries[$group] = ($tries[$group] ?? 0) + 1) <= self::TRIES)) {
                $asked[$group] = self::isFallback($voices($item, $field), $voice);
            }
            if ($asked[$group] ?? false) {
                $fallback[$key][$voice] = min($fallback[$key][$voice] ?? PHP_INT_MAX, (int) $row['time']);
            }
        }
        foreach ($capped as $key => $since) {
            $findings[] = new Finding(
                Finding::WARNING,
                _m('The key %1 has reached its monthly limit of characters: items wait for the next month', [self::keyName($key)]),
                since: $since,
                evidence: [[_m('Key') => safe(self::keyName($key)), _m('Characters this month') => (string) ($used[$key] ?? 0)]],
                advice: _m('Items of fields without a fallback voice get their audio in the next month. To have them sooner, give the field a fallback voice or a higher limit in the parameters of its Save function, or a key of its own.'),
                links: [_m('Log rows') => AA_Log::getAdminUrl(Budget::EVENT_FAILED, $key)],
                key: "cap:$key",
            );
        }
        foreach ($fallback as $key => $voices_used) {
            $findings[] = new Finding(
                Finding::INFO,
                _m('The key %1 has reached its monthly limit of characters: items are read by the fallback voice', [self::keyName($key)]),
                since: min($voices_used),
                evidence: [[_m('Key') => safe(self::keyName($key)), _m('Characters this month') => (string) ($used[$key] ?? 0), _m('Voice') => safe(implode(', ', array_keys($voices_used)))]],
                advice: _m('The audio is made by the fallback voice till the end of the month. If that is not wanted, raise the limit in the parameters of the Save function of the field.'),
                links: [_m('Log rows') => AA_Log::getAdminUrl(Budget::EVENT, $key)],
                key: "fallback:$key",
            );
        }
        if ($tasks) {
            $findings[] = self::waiting($tasks);
        }
        return $findings ? CheckRunner::sort($findings) : [new Finding(Finding::OK, _m('%1: nothing found', [static::name()]))];
    }

    /**
     * failures of the last day by kind, the limit apart
     * @param list<array<string, mixed>> $failures
     * @return Finding[]
     */
    private static function failed(array $failures, int $since): array
    {
        $kinds = [];
        foreach ($failures as $row) {
            [$kind] = explode(':', (string) $row['params'], 2);
            if (((int) $row['time'] >= $since) && ($kind !== Budget::FAILED_CAP)) {
                $kinds[$kind][] = $row;
            }
        }
        $findings = [];
        foreach ($kinds as $kind => $rows) {
            $kind  = (string) $kind;
            $times = array_map(static fn(array $row): int => (int) $row['time'], $rows);
            usort($rows, static fn(array $a, array $b): int => (int) $b['time'] <=> (int) $a['time']);
            $evidence = [];
            foreach (array_slice($rows, 0, self::EVIDENCE) as $row) {
                [, $item, $field] = explode(':', (string) $row['params'], 3) + ['', '', ''];
                $evidence[] = [
                    _m('Time')  => date('Y-m-d H:i', (int) $row['time']),
                    _m('Key')   => safe(self::keyName((string) $row['selector'])),
                    _m('Item')  => safe($item),
                    _m('Field') => safe($field),
                ];
            }
            [$severity, $what, $advice] = self::kind($kind);
            $findings[] = new Finding(
                $severity,
                _m('%1 times in the last day an item was not read aloud: %2', [count($rows), $what]),
                count: count($rows),
                since: min($times),
                evidence: $evidence,
                advice: $advice,
                links: [_m('Log rows') => AA_Log::getAdminUrl(Budget::EVENT_FAILED, '', 'RLIKE')],
                key: "failed:$kind",
                last: max($times),
            );
        }
        return $findings;
    }

    /** @return array{0: string, 1: string, 2: string} severity, what failed, what to do */
    private static function kind(string $kind): array
    {
        return match ($kind) {
            Budget::FAILED_KEY      => [Finding::ERROR, _m('no key of the service'), _m('Enter the key of Google Text-to-Speech on the page Keys of services of the slice or of its website. State Check of the fields read aloud names the fields without one.')],
            Budget::FAILED_PROVIDER => [Finding::WARNING, _m('the service did not read the text'), _m('A busy service is asked again within hours; a refused key or a voice the service does not know is not. Check the voice in the parameters of the Save function of the field and the key on the page Keys of services; the task queue log says what the service answered.')],
            Budget::FAILED_FILE     => [Finding::ERROR, _m('the audio file can not be stored'), _m('Let the web server write to the upload directory of the slice, and check that the disk is not full.')],
            Budget::FAILED_STORE    => [Finding::ERROR, _m('the address of the audio can not be stored in the field'), _m('The task queue log says more. Check that the field still exists and the item can be stored.')],
            default                 => [Finding::WARNING, $kind, _m('The task queue log says more.')],
        };
    }

    /** @param list<array<string, mixed>> $tasks */
    private static function waiting(array $tasks): Finding
    {
        usort($tasks, static fn(array $a, array $b): int => (int) $a['execute_after'] <=> (int) $b['execute_after']);
        $evidence = [];
        foreach (array_slice($tasks, 0, self::EVIDENCE) as $task) {
            // tts-<field>-<item>: the item id is the last 32 characters, a field id may hold a dash
            $selector   = (string) $task['selector'];
            $evidence[] = [
                _m('Item')  => safe(substr($selector, -32)),
                _m('Field') => safe(substr($selector, 4, -33)),
                _m('Due')   => date('Y-m-d H:i', (int) $task['execute_after']),
            ];
        }
        return new Finding(
            Finding::WARNING,
            _m('%1 items wait for reading aloud for over a day', [count($tasks)]),
            count: count($tasks),
            since: (int) $tasks[0]['execute_after'],
            evidence: $evidence,
            advice: _m('The task queue does not run them. Check that cron runs the task queue and that the queue does not stop on another task.'),
            links: [_m('Task Manager') => get_admin_url('aa_toexecute.php')],
            key: 'waiting',
        );
    }

    /** @param ?array{0: string, 1: string} $set the voice and the fallback voice of the field; null - the item is gone, so it does not tell */
    private static function isFallback(?array $set, string $voice): ?bool
    {
        if ($set === null) {
            return null;
        }
        [$own, $fallback] = [Budget::loggedVoice($set[0]), Budget::loggedVoice($set[1])];
        return ($fallback !== '') && ($voice === $fallback) && ($voice !== $own);
    }

    /** a failure without a key is logged as none:<slice> */
    private static function keyName(string $selector): string
    {
        return str_starts_with($selector, 'none:') ? _m('none') : $selector;
    }

    /** @return list<array<string, mixed>> the newest first */
    private static function logRows(string $type, int $since): array
    {
        // the index type_time
        return DB_AA::select([], 'SELECT `time`, `selector`, `params` FROM `log`', [['type', $type], ['time', $since, '>=']], ['time-'], null, self::ROWS);
    }
}
