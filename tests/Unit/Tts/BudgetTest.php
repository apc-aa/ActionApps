<?php

declare(strict_types=1);

namespace Tests\Unit\Tts;

use AA\Tts\Budget;
use AA\Tts\Setting;
use AA_Field;
use PHPUnit\Framework\TestCase;

/** How many characters a key has read aloud this month, and which voice reads the next text. */
final class BudgetTest extends TestCase
{
    private const KEY   = 'module:1234567890abcdef1234567890abcdef';
    private const ITEM  = '0123456789abcdef0123456789abcdef';
    private const FIELD = 'file............';

    /** @var list<array{type: string, selector: string, time: int, params: string}> the log table */
    private array $log = [];

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../fixtures/util_shims.php';
    }

    private function budget(): Budget
    {
        return new Budget($this->select(...), $this->write(...));
    }

    /**
     * The params of the log rows the conditions match - the equality and >= conditions of DB_AA::makeWhere().
     * @param list<array{0: string, 1: mixed, 2?: string}> $where
     * @return list<string>
     */
    private function select(array $where): array
    {
        $rows = array_filter($this->log, static function (array $row) use ($where): bool {
            foreach ($where as $condition) {
                [$column, $value, $type] = array_pad($condition, 3, null);
                $ok = match ($type) {
                    null, 's' => (string) $row[$column] === (string) $value,
                    '>='      => (int) $row[$column] >= (int) $value,
                    default   => throw new \LogicException("the fake does not know the condition $type"),
                };
                if (!$ok) {
                    return false;
                }
            }
            return true;
        });
        return array_values(array_column($rows, 'params'));
    }

    /** @param list<string> $params joined as AA_Log::write() joins them */
    private function write(string $event, string $selector, array $params): void
    {
        $this->log[] = ['type' => $event, 'selector' => $selector, 'time' => time(), 'params' => ParamImplode($params)];
    }

    private static function setting(int $cap, string $fallback): Setting
    {
        $definition = "tts:{_#FULLTEXT}:cs-CZ-Wavenet-B::600:$cap:$fallback";
        $setting    = Setting::ofField(new AA_Field(['id' => self::FIELD, 'input_insert_func' => $definition, 'in_item_tbl' => '', 'text_stored' => 1]));
        self::assertNotNull($setting);
        return $setting;
    }

    public function test_used_sumsOnlyThisKeyAndThisMonth(): void
    {
        $now   = mktime(12, 0, 0, 3, 15, 2027);
        $first = mktime(0, 0, 0, 3, 1, 2027);
        $this->log = [
            ['type' => 'TTS', 'selector' => self::KEY, 'time' => $first, 'params' => '1000:cs-CZ-Wavenet-B:' . self::ITEM . ':' . self::FIELD],
            ['type' => 'TTS', 'selector' => self::KEY, 'time' => $now - 60, 'params' => '250:cs-CZ-Standard-A:' . self::ITEM . ':' . self::FIELD],
            ['type' => 'TTS', 'selector' => self::KEY, 'time' => $first - 1, 'params' => '7000:cs-CZ-Wavenet-B:' . self::ITEM . ':' . self::FIELD],
            ['type' => 'TTS', 'selector' => 'install:', 'time' => $now, 'params' => '9000:cs-CZ-Wavenet-B:' . self::ITEM . ':' . self::FIELD],
            ['type' => 'TTS_ERR', 'selector' => self::KEY, 'time' => $now, 'params' => 'provider:' . self::ITEM . ':' . self::FIELD],
        ];

        $this->assertSame(1250, $this->budget()->used(self::KEY, $now));
        $this->assertSame(0, $this->budget()->used('install:', mktime(0, 0, 0, 4, 1, 2027)));
    }

    public function test_voice_underCap_isTheSetVoice(): void
    {
        $setting = self::setting(1000, 'cs-CZ-Standard-A');
        $this->assertSame('cs-CZ-Wavenet-B', Budget::voice($setting, 0, 1000));
        $this->assertSame('cs-CZ-Wavenet-B', Budget::voice($setting, 400, 600));
    }

    public function test_voice_overCap_isTheFallback(): void
    {
        $setting = self::setting(1000, 'cs-CZ-Standard-A');
        // a text that would cross the cap is read by the fallback voice as a whole
        $this->assertSame('cs-CZ-Standard-A', Budget::voice($setting, 400, 601));
        $this->assertSame('cs-CZ-Standard-A', Budget::voice($setting, 5000, 10));
    }

    public function test_voice_overCapNoFallback_isNull(): void
    {
        $this->assertNull(Budget::voice(self::setting(1000, ''), 1000, 1));
    }

    public function test_record_writesCharsVoiceItemFieldAndFallback(): void
    {
        $budget = $this->budget();
        $budget->record(self::KEY, 4321, 'cs-CZ-Wavenet-B', self::ITEM, self::FIELD, false);
        $budget->record(self::KEY, 10, 'cs-CZ-Standard-A', self::ITEM, self::FIELD, true);
        $budget->failure(self::KEY, self::ITEM, self::FIELD, Budget::FAILED_CAP);

        $this->assertSame('TTS', $this->log[0]['type']);
        $this->assertSame(self::KEY, $this->log[0]['selector']);
        $this->assertSame('4321:cs-CZ-Wavenet-B:' . self::ITEM . ':' . self::FIELD . ':0', $this->log[0]['params']);
        $this->assertSame('10:cs-CZ-Standard-A:' . self::ITEM . ':' . self::FIELD . ':1', $this->log[1]['params']);
        $this->assertSame(['type' => 'TTS_ERR', 'selector' => self::KEY, 'params' => 'cap:' . self::ITEM . ':' . self::FIELD], array_diff_key($this->log[2], ['time' => 1]));
        $this->assertSame(4331, $budget->used(self::KEY, time()));
    }

    public function test_record_longVoiceWithColons_isShortenedToTheColumn_countAndColumnsStayWhole(): void
    {
        require_once __DIR__ . '/../../../include/zids.php';   // ParamExplode()
        $budget = $this->budget();

        // the params column holds 128 bytes and nothing cuts them on the way
        $budget->record(self::KEY, 5, str_repeat('x:', 100), self::ITEM, self::FIELD, true);

        $params = $this->log[0]['params'];
        $this->assertLessThanOrEqual(128, strlen($params));
        [$chars, $voice, $item, $field, $fallback] = ParamExplode($params);
        $this->assertSame(['5', self::ITEM, self::FIELD, '1'], [$chars, $item, $field, $fallback]);
        $this->assertStringStartsWith('x:x:', $voice);
        $this->assertSame(5, $budget->used(self::KEY, time()));
    }

    public function test_failure_unknownKind_isRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->budget()->failure(self::KEY, self::ITEM, self::FIELD, 'timeout');
    }

    public function test_nextMonth_isTheFirstDay(): void
    {
        $this->assertSame(mktime(0, 0, 0, 4, 1, 2027), Budget::nextMonth(mktime(12, 0, 0, 3, 15, 2027)));
        $this->assertSame(mktime(0, 0, 0, 1, 1, 2028), Budget::nextMonth(mktime(23, 59, 59, 12, 31, 2027)));
        $this->assertSame(mktime(0, 0, 0, 2, 1, 2027), Budget::nextMonth(mktime(0, 0, 0, 1, 1, 2027)));
    }
}
