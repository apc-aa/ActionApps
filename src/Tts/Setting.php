<?php

declare(strict_types=1);

namespace AA\Tts;

use AA_Field;
use AA_Fields;
use AA_Inserter;
use AA_Inserter_Tts;

/** How one field reads its item aloud - the parameters of the field's Save function "Text to speech". */
final class Setting
{
    public const DEFAULT_DELAY = 600;
    public const MAX_DELAY     = 86400;
    public const DEFAULT_CAP   = 1000000;

    private function __construct(
        /** expression over the item giving the text to read */
        public readonly string $text,
        public readonly string $voice,
        /** expression over the item; an empty result or 0 = do not convert */
        public readonly string $condition,
        /** seconds from storing the item to the conversion */
        public readonly int $delay,
        /** $voice reads while the key has read fewer characters this calendar month - counted over all voices
         *  and fields of the key in this AA database (the server's key in each database apart) */
        public readonly int $cap,
        /** voice over the cap, '' = wait for the next month */
        public readonly string $fallbackVoice,
    ) {}

    /** null when the field's Save function is not "Text to speech" */
    public static function ofField(AA_Field $field): ?self
    {
        $definition = (string) $field->getProperty('input_insert_func');
        // fieldIds() runs on every item store - parse only the fields that are read aloud
        if (strtolower(explode(':', $definition, 2)[0]) !== 'tts') {
            return null;
        }
        // the same parsing as the inserter itself, so "#:" and the rest of the string are read alike
        $params = AA_Inserter::parseClassProperties($definition);
        if ($params['class'] !== AA_Inserter_Tts::class) {
            return null;
        }
        $delay = self::number((string) ($params['delay'] ?? ''), self::DEFAULT_DELAY);
        return new self(
            (string) ($params['text'] ?? ''),
            (string) ($params['voice'] ?? ''),
            (string) ($params['condition'] ?? ''),
            min(self::MAX_DELAY, max(0, $delay)),
            max(0, self::number((string) ($params['cap'] ?? ''), self::DEFAULT_CAP)),
            (string) ($params['fallback_voice'] ?? ''),
        );
    }

    /** @return list<string> ids of the fields of the slice that are read aloud */
    public static function fieldIds(AA_Fields $fields): array
    {
        $ids = [];
        foreach ($fields as $fid => $field) {
            if (self::ofField($field) !== null) {
                $ids[] = (string) $fid;
            }
        }
        return $ids;
    }

    /** an integer as typed in the field settings - "4 000 000" too; anything else is the default */
    private static function number(string $value, int $default): int
    {
        $value = (string) preg_replace('/\s+/u', '', $value);
        return is_numeric($value) ? (int) $value : $default;
    }
}
