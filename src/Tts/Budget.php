<?php

declare(strict_types=1);

namespace AA\Tts;

use AA\IO\DB\DB_AA;
use AA_Log;

/**
 * What a key has read aloud this calendar month, counted in the log: one row per paid call. The log
 * is kept 40 days, enough for a month. A key is counted in this AA database as a whole - all its voices
 * and all fields that share it; the server's key (config.php) is counted in each database apart.
 */
final class Budget
{
    /** log.type holds 10 bytes */
    public const EVENT        = 'TTS';
    public const EVENT_FAILED = 'TTS_ERR';

    /** why a conversion failed - State Check counts them by kind */
    public const FAILED_KEY      = 'key';
    public const FAILED_PROVIDER = 'provider';
    public const FAILED_FILE     = 'file';
    public const FAILED_STORE    = 'store';
    /** the cap is reached and the field has no fallback voice */
    public const FAILED_CAP      = 'cap';
    private const KINDS          = [self::FAILED_KEY, self::FAILED_PROVIDER, self::FAILED_FILE, self::FAILED_STORE, self::FAILED_CAP];

    /** log.params holds 128 bytes and nothing on the way to it guards the length */
    private const PARAMS_MAX = 128;

    /** @var callable(list<array<mixed>>): list<string> */
    private $select;
    /** @var callable(string, string, list<string>): mixed */
    private $write;

    /**
     * @param ?callable(list<array<mixed>>): list<string>       $select the params of the log rows the DB_AA conditions match - for tests without a database
     * @param ?callable(string, string, list<string>): mixed    $write  as AA_Log::write(): event, selector, params joined by ParamImplode()
     */
    public function __construct(?callable $select = null, ?callable $write = null)
    {
        $this->select = $select ?? static fn(array $where): array => DB_AA::select('params', 'SELECT params FROM log', $where);
        $this->write  = $write ?? AA_Log::write(...);
    }

    /** characters the key has read since the start of the calendar month of $now, by any voice and field */
    public function used(string $key_id, int $now): int
    {
        // the index type_selector_time
        $rows = ($this->select)([['type', self::EVENT], ['selector', $key_id], ['time', self::monthStart($now), '>=']]);
        return array_sum(array_map(static fn($params): int => (int) explode(':', (string) $params, 2)[0], $rows));
    }

    /**
     * The voice that reads $chars more characters: the field's own up to its cap, then the fallback voice;
     * null - wait for the next month. A text that would cross the cap is read by the fallback as a whole.
     */
    public static function voice(Setting $setting, int $used, int $chars): ?string
    {
        if ($used + $chars <= $setting->cap) {
            return $setting->voice;
        }
        return ($setting->fallbackVoice === '') ? null : $setting->fallbackVoice;
    }

    /** One paid call of the service; $fallback - read by the fallback voice over the cap, State Check tells it. */
    public function record(string $key_id, int $chars, string $voice, string $item_id, string $field_id, bool $fallback): void
    {
        $params = [(string) $chars, $voice, $item_id, $field_id, $fallback ? '1' : '0'];
        // the count is summed and must stay whole - the voice is shortened, before the escaping, so no "#:" is cut
        while ((strlen(ParamImplode($params)) > self::PARAMS_MAX) && ($params[1] !== '')) {
            $params[1] = substr($params[1], 0, -1);
        }
        ($this->write)(self::EVENT, $key_id, $params);
    }

    /**
     * @param string $kind one of the FAILED_* constants
     * @throws \InvalidArgumentException another kind
     */
    public function failure(string $key_id, string $item_id, string $field_id, string $kind): void
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException("Unknown kind of a text to speech failure: $kind");
        }
        ($this->write)(self::EVENT_FAILED, $key_id, [$kind, $item_id, $field_id]);
    }

    /** the first second of the calendar month of $now */
    public static function monthStart(int $now): int
    {
        return mktime(0, 0, 0, (int) date('n', $now), 1, (int) date('Y', $now));
    }

    /** the first second of the next calendar month - when a field over its cap may read again */
    public static function nextMonth(int $now): int
    {
        return mktime(0, 0, 0, (int) date('n', $now) + 1, 1, (int) date('Y', $now));
    }
}
