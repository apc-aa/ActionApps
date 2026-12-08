<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * {poll:<poll_id>:<expression>} is used on its own on a page, so it must not depend on {polls} having loaded
 * the polls module first.
 */
final class StringexpandPollTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        // loading locsess.php warns about the missing web request
        set_error_handler(static fn(): bool => true);
        try {
            require_once __DIR__ . '/../fixtures/util_shims.php';
            require_once __DIR__ . '/fixtures/store_fixtures.php';
            require_once __DIR__ . '/../../../include/stringexpand.php';
        } finally {
            restore_error_handler();
        }
    }

    public function test_poll_isKnownWithoutThePollsModule(): void
    {
        $this->assertTrue(class_exists('AA_Stringexpand_Poll'));
    }

    public function test_poll_withoutIdGivesNothing(): void
    {
        $this->assertSame('', (new \AA_Stringexpand_Poll(null))->expand('', '_#POLLQUES'));
    }

    public function test_poll_loadsTheAliasesOfAPoll(): void
    {
        // AA_Poll::unalias() needs them; without them a poll id ends in a fatal error
        (new \AA_Stringexpand_Poll(null))->expand('', '');
        $this->assertTrue(class_exists('AA_Aliasgenerator_Polls', false));
    }
}
