<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Event\Test\Prepared;
use PHPUnit\Event\Test\PreparedSubscriber;
use PHPUnit\Event\TestRunner\ExecutionFinished;
use PHPUnit\Event\TestRunner\ExecutionFinishedSubscriber;
use PHPUnit\Event\TestRunner\ExecutionStarted;
use PHPUnit\Event\TestRunner\ExecutionStartedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Fails the run when a test ends the PHP process (die() of the DB layer, exit()).
 * PHP would otherwise leave with exit code 0 and no summary - a gate that looks green.
 */
final class RunGuard implements Extension
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $run = new \stdClass();
        $run->started  = false;
        $run->finished = false;
        $run->test     = '';

        $facade->registerSubscribers(
            new class ($run) implements ExecutionStartedSubscriber {
                public function __construct(private readonly \stdClass $run) {}

                public function notify(ExecutionStarted $event): void
                {
                    $this->run->started = true;
                }
            },
            new class ($run) implements PreparedSubscriber {
                public function __construct(private readonly \stdClass $run) {}

                public function notify(Prepared $event): void
                {
                    $this->run->test = $event->test()->id();
                }
            },
            new class ($run) implements ExecutionFinishedSubscriber {
                public function __construct(private readonly \stdClass $run) {}

                public function notify(ExecutionFinished $event): void
                {
                    $this->run->finished = true;
                }
            },
        );

        // a test that forks ends its child with exit() - that is the end of the child, not of the run
        $pid = getmypid();
        register_shutdown_function(static function () use ($run, $pid): void {
            if ($run->started && !$run->finished && (getmypid() === $pid)) {
                fwrite(STDERR, "\nPHPUnit run did not finish: the PHP process ended (exit, die or a fatal error) in " . ($run->test ?: 'no test') . "\n");
                exit(1);
            }
        });
    }
}
