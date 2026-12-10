<?php

declare(strict_types=1);

namespace AA\Tts;

use AA\Credential\Level;
use AA\Credential\Scope;
use AA\Credential\Secret;
use AA\Credential\Store;

/** The key a field is read aloud with, and the name its monthly use is counted under. */
final class Key
{
    public const SERVICE = 'google_tts';

    private function __construct(
        public readonly Secret $secret,
        /** level:module[:field] of the key; of config.php install:<website> or install: */
        public readonly string $id,
    ) {}

    /**
     * The key of the field, the slice, its websites from the oldest, the server; null - none.
     *
     * @throws \UnexpectedValueException a stored key does not open - a damaged record must not fall to the server's key
     */
    public static function of(string $slice_id, string $field_id): ?self
    {
        return self::inScope(Scope::ofModule($slice_id)->withField($field_id));
    }

    /**
     * @param ?callable(Scope, string, string): ?Secret                                    $resolve as Store::resolveFor() - for tests without a database
     * @param ?callable(Scope, string, list<string>): ?array{0: Level, 1: string, 2: bool} $answer  as Store::answerFor()
     * @throws \UnexpectedValueException
     */
    public static function inScope(Scope $scope, ?callable $resolve = null, ?callable $answer = null): ?self
    {
        // the server may hold a key per website: AA_APIKEY_GOOGLE_TTS_<ID OF THE SITE MODULE>
        $context = $scope->site_ids[0] ?? '';
        $answer  = ($answer ?? Store::answerFor(...))($scope, self::SERVICE, [$context]);
        if ($answer === null) {
            return null;
        }
        $secret = ($resolve ?? Store::resolveFor(...))($scope, self::SERVICE, $context);
        if ($secret === null) {
            return null;
        }
        [$level, $owner] = $answer;
        $id = match ($level) {
            Level::Field   => "field:$owner:" . $scope->field_id,
            // two websites with constants of their own pay from two accounts - each counts its own cap
            Level::Install => 'install:' . (self::hasConstantOf($context) ? $context : ''),
            default        => $level->value . ":$owner",
        };
        return new self($secret, $id);
    }

    /** whether config.php holds a key of the website, not only the common one */
    private static function hasConstantOf(string $site_id): bool
    {
        // the service name with the website appended is the constant AA_APIKEY_GOOGLE_TTS_<SITE> alone
        return ($site_id !== '') && Store::has(self::SERVICE . '_' . $site_id);
    }
}
