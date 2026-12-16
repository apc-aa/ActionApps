<?php

declare(strict_types=1);

// Stands in for misc/datovka/datovka.php, so {datovka} can be run without a login, a database or ISDS.
// Load it only in a test of its own process - the real class has the same name.

/** records the messages {datovka} starts */
final class Datovka
{
    /** @var list<list<mixed>> the arguments of each message, as the constructor got them */
    public static array $started = [];

    public function __construct(mixed ...$args)
    {
        self::$started[] = $args;
    }

    public function save(): void {}

    public function startWithLogin(): void {}
}
