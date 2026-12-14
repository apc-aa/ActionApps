<?php

declare(strict_types=1);

namespace AA\Tts;

/**
 * The service did not read the text. The message goes to the log and State Check, so it never
 * carries the key or the text.
 */
final class ProviderFailed extends \RuntimeException
{
    public function __construct(
        string $message,
        /** true - the request or the key is refused and asking again gives the same answer; false - the
         *  network, too many requests or an error of the service, worth trying later */
        public readonly bool $permanent,
    ) {
        parent::__construct($message);
    }
}
