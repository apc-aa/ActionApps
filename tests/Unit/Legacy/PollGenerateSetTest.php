<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use AA_Poll;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../modules/polls/include/poll.class.php';

/**
 * The module condition of a poll listing ({polls:<module>}).
 *
 * polls.module_id is binary and an `==` condition puts its value into quotes, so the value must be the
 * packed id. A wrong id must keep the condition: ParseEasyConds() drops one with an empty value.
 */
final class PollGenerateSetTest extends TestCase
{
    private const MODULE_ID = '207b7f5855c13de25ff83dcbffd81fc0';

    public static function setUpBeforeClass(): void
    {
        // the constants the legacy require chain of AA_Set needs
        require_once __DIR__ . '/../fixtures/util_shims.php';
    }

    public function test_generateSet_moduleConditionHoldsPackedId(): void
    {
        $cond = AA_Poll::generateSet(self::MODULE_ID)->getConds()[0];

        self::assertSame(1, $cond['module_id'] ?? null);
        self::assertSame('==', $cond['operator']);
        self::assertSame(pack_id(self::MODULE_ID), $cond['value']);
    }

    /** @return array<string, array{mixed}> */
    public static function wrongModuleIds(): array
    {
        return [
            'injection' => ["x' OR '1'='1"],
            'empty'     => [''],
            'array'     => [['x']],
        ];
    }

    #[DataProvider('wrongModuleIds')]
    public function test_generateSet_wrongModuleIdKeepsTheModuleCondition(mixed $pid): void
    {
        $conds = AA_Poll::generateSet($pid)->getConds();
        ParseEasyConds($conds);

        $module = array_values(array_filter($conds, fn($c) => isset($c['module_id'])));
        self::assertCount(1, $module);
        self::assertNotSame(16, strlen((string) $module[0]['value']));   // no packed id equals it
    }
}
