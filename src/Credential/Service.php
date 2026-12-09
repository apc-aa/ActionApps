<?php

declare(strict_types=1);

namespace AA\Credential;

/**
 * One outside service a module may have keys of its own for - what the page Keys of services offers
 * (AA_Module::credentialServices()). Built at call time, so the texts are in the user's language.
 */
final class Service
{
    /**
     * @param string                $vendor   as Store names the service ('openai')
     * @param string                $title    the service's name for people
     * @param string                $used_for what in AA uses the key - translated
     * @param array<string, string> $keys     context => label for people; '' is the key of the service itself.
     *                                        More keys are always entered together: one may say where the
     *                                        others are sent, and an old one must not go to a new address
     * @param string                $help     where to get the key - translated
     */
    public function __construct(
        public readonly string $vendor,
        public readonly string $title,
        public readonly string $used_for,
        public readonly array $keys,
        public readonly string $help = '',
    ) {}
}
