<?php

declare(strict_types=1);

namespace Tests\Unit\Tts;

use AA\Tts\Job;
use AA\Tts\Trigger;
use AA_Field;
use AA_Fields;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/** A stored item queues one task per field that is read aloud, after the delay of the field. */
final class TriggerTest extends TestCase
{
    private const SLICE = 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1';
    private const ITEM  = '0123456789abcdef0123456789abcdef';

    private string $error_log = '';
    private string $log_file  = '';

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../fixtures/util_shims.php';
    }

    protected function setUp(): void
    {
        $this->log_file  = (string) tempnam(sys_get_temp_dir(), 'tts-trigger');
        $this->error_log = (string) ini_set('error_log', $this->log_file);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->error_log);
        @unlink($this->log_file);
    }

    /** @param array<string, string> $inserts field id => Insert function */
    private static function fields(array $inserts): AA_Fields
    {
        $list = [];
        foreach ($inserts as $id => $insert) {
            $list[$id] = new AA_Field(['id' => $id, 'input_insert_func' => $insert, 'in_item_tbl' => '', 'text_stored' => 1]);
        }
        $fields = new AA_Fields(self::SLICE);
        (new ReflectionProperty(AA_Fields::class, 'fields'))->setValue($fields, $list);
        (new ReflectionProperty(AA_Fields::class, 'loaded_all'))->setValue($fields, true);
        return $fields;
    }

    public function test_trigger_twoTtsFields_scheduleTwoTasksAfterTheirDelays(): void
    {
        $fields = self::fields([
            'headline........' => 'qte',
            'text...........1' => 'tts:{_#HEADLINE}:cs-CZ-Wavenet-B::300',
            'text...........2' => 'tts:{_#FULLTEXT}:cs-CZ-Wavenet-B',
        ]);
        $queued   = [];
        $schedule = static function (object $job, array $params, string $selector, int $priority, int $time) use (&$queued): void {
            $queued[] = [$job, $params, $selector, $priority, $time];
        };

        $before = time();
        Trigger::itemStored(self::SLICE, self::ITEM, $schedule, $fields);
        $after = time();

        $this->assertCount(2, $queued);
        foreach ([['text...........1', 300], ['text...........2', 600]] as $i => [$field_id, $delay]) {
            [$job, $params, $selector, $priority, $time] = $queued[$i];
            $this->assertInstanceOf(Job::class, $job);
            $this->assertSame([self::ITEM, $field_id, 0], $params);
            $this->assertSame(Job::selector($field_id, self::ITEM), $selector);
            $this->assertSame(Job::PRIORITY, $priority);
            $this->assertGreaterThanOrEqual($before + $delay, $time);
            $this->assertLessThanOrEqual($after + $delay, $time);
        }
    }

    public function test_trigger_onlyFieldsReadAloud_anyCaseOfTheName(): void
    {
        $fields = self::fields([
            'text...........1' => 'tts:{_#HEADLINE}:cs-CZ-Wavenet-B',
            'headline........' => 'qte',
            'number.........1' => 'seq',
            'text...........2' => 'TTS:{_#FULLTEXT}',
            'text...........3' => 'co2:tts:',
        ]);
        $queued   = [];
        $schedule = static function (object $job, array $params) use (&$queued): void {
            $queued[] = $params[1];
        };

        Trigger::itemStored(self::SLICE, self::ITEM, $schedule, $fields);

        $this->assertSame(['text...........1', 'text...........2'], $queued);
    }

    public function test_trigger_sliceWithoutTts_schedulesNothing(): void
    {
        $fields   = self::fields(['headline........' => 'qte', 'number.........1' => 'seq']);
        $queued   = 0;
        $schedule = static function () use (&$queued): void {
            ++$queued;
        };

        Trigger::itemStored(self::SLICE, self::ITEM, $schedule, $fields);

        $this->assertSame(0, $queued);
    }

    public function test_trigger_schedulingFails_doesNotThrow(): void
    {
        $fields   = self::fields(['text...........1' => 'tts:{_#HEADLINE}:cs-CZ-Wavenet-B']);
        $schedule = static function (): void {
            throw new \RuntimeException('the queue is gone');
        };

        Trigger::itemStored(self::SLICE, self::ITEM, $schedule, $fields);

        $this->assertStringContainsString('RuntimeException', (string) file_get_contents($this->log_file));
    }
}
