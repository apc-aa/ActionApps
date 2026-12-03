<?php

declare(strict_types=1);

namespace Tests\Unit\Import;

use AA\Import\Run;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The counts of a run as its record keeps them - State Check reads them without loading the run. */
final class RunCountsTest extends TestCase
{
    private const ZERO = ['read' => 0, 'new' => 0, 'updated' => 0, 'same' => 0, 'skipped' => 0, 'filtered' => 0, 'errors' => 0, 'jobs' => 0, 'streams' => 0, 'unchanged' => 0, 'skipped_jobs' => 0, 'unversioned' => 0];

    /** @return array<string, array{string, array<string, int>}> */
    public static function stored(): array
    {
        return [
            'empty'        => ['', self::ZERO],
            'some'         => ['{"read":10,"errors":3}', array_replace(self::ZERO, ['read' => 10, 'errors' => 3])],
            'unknown key'  => ['{"bogus":5,"new":"2"}', array_replace(self::ZERO, ['new' => 2])],
            'damaged'      => ['{"read":', self::ZERO],
            'not a object' => ['7', self::ZERO],
        ];
    }

    /** @param array<string, int> $counts */
    #[DataProvider('stored')]
    public function test_countsOf(string $json, array $counts): void
    {
        $this->assertSame($counts, Run::countsOf($json));
    }

    public function test_run_pairs_garbageJson_isEmpty(): void
    {
        foreach (['', 'garbage', '{"a":1}', '7', '{"source":{"a":"b"}}'] as $json) {
            $this->assertSame([], (new Run(['pairs' => $json]))->pairs(), $json);
        }
        $run = new Run(['pairs' => json_encode([
            1,
            ['source' => ['a' => 'b', 'n' => ['x']], 'result' => ['f' => ['1', ['y']], 'g' => '2'], 'why' => 'SAME'],
            ['source' => ['first', 'second'], 'result' => 'none', 'why' => ['SKIPPED']],
            ['source' => 'x'],
        ], JSON_THROW_ON_ERROR)]);

        $this->assertSame([
            ['source' => ['a' => 'b', 'n' => ''], 'result' => ['f' => ['1', ''], 'g' => ['2']], 'why' => 'SAME'],
            ['source' => ['first', 'second'], 'result' => null, 'why' => ''],
            ['source' => [], 'result' => null, 'why' => ''],
        ], $run->pairs(), 'columns named 0, 1 come back as a JSON list');
    }

    public function test_run_pairs_names_readAsTexts(): void
    {
        $run = new Run(['pairs' => json_encode([
            ['source' => ['a' => 'b'], 'names' => ['a', 'api_token', 2024, ['x'], null], 'result' => null, 'why' => ''],
            ['source' => ['a' => 'b'], 'names' => 'a', 'result' => null, 'why' => ''],
        ], JSON_THROW_ON_ERROR)]);

        $pairs = $run->pairs();

        $this->assertSame(['a', 'api_token', '2024'], $pairs[0]['names'] ?? null);
        $this->assertArrayNotHasKey('names', $pairs[1], 'not a list: as a run that kept none');
    }

    public function test_states_named(): void
    {
        $this->assertSame(['running', 'error', 'done', 'ended'], [Run::RUNNING, Run::ERROR, Run::DONE, Run::ENDED]);
    }
}
