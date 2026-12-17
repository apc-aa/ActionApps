<?php

declare(strict_types=1);

namespace Tests\Unit\Stringexpand;

use AA\Stringexpand\Params;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ParamsTest extends TestCase
{
    public static function splitProvider(): array
    {
        return [
            'empty'                       => ['', ['']],
            'no colon'                    => ['_#HEADLINE', ['_#HEADLINE']],
            'plain colons'                => ['a:b:c', ['a', 'b', 'c']],
            'empty parts'                 => [':a:', ['', 'a', '']],
            'colon inside brackets'       => ['{asis:headline........}', ['{asis:headline........}']],
            'nested brackets'             => ['{ifset:{_#HEADLINE}:{_#HEADLINE}:itm-{_#SITEM_ID}}', ['{ifset:{_#HEADLINE}:{_#HEADLINE}:itm-{_#SITEM_ID}}']],
            'brackets then colon'         => ['{ifset:{a}:b}:{ifset:{c}:1}', ['{ifset:{a}:b}', '{ifset:{c}:1}']],
            'text around brackets'        => ['audit-{_#MESTO_NM}-{_#YEAR____}:x', ['audit-{_#MESTO_NM}-{_#YEAR____}', 'x']],
            'escaped colon stays'         => ['a#:b:c', ['a#:b', 'c']],
            'url does not split'          => ['http://x.cz:https://y.cz', ['http://x.cz', 'https://y.cz']],
            'tp at the start is no url'   => ['tp:x', ['tp', 'x']],
            'colon at the very start'     => [':0', ['', '0']],
            'unclosed bracket is a char'  => ['a{b:c', ['a{b', 'c']],
            'stray closing bracket'       => ['a}b:c', ['a}b', 'c']],
            'alias with spaces'           => ['_#ROCNIK__ -_#CISLO___', ['_#ROCNIK__ -_#CISLO___']],
        ];
    }

    #[DataProvider('splitProvider')]
    public function test_split_splits_outside_brackets(string $text, array $parts): void
    {
        $this->assertSame($parts, Params::split($text));
    }

    public static function limitProvider(): array
    {
        return [
            'two parts, rest kept whole'  => ['_#HEADLINE:_#SEO_LOCK:x', 2, ['_#HEADLINE', '_#SEO_LOCK:x']],
            'two parts, none to split'    => ['{asis:headline........}', 2, ['{asis:headline........}']],
            'two parts, brackets in rest' => ['a:{ifset:{c}:1}', 2, ['a', '{ifset:{c}:1}']],
            'one part is the whole text'  => ['a:b', 1, ['a:b']],
        ];
    }

    #[DataProvider('limitProvider')]
    public function test_split_stops_at_the_limit(string $text, int $limit, array $parts): void
    {
        $this->assertSame($parts, Params::split($text, $limit));
    }

    /** where no bracket is involved, it splits the same as the expansion of parameters does */
    public function test_split_agrees_with_ParamExplode_without_brackets(): void
    {
        require_once __DIR__ . '/../../../include/zids.php';
        foreach (['a:b', 'a#:b:c', 'http://x:y', 'x:https://y:z', '::'] as $text) {
            $this->assertSame(\ParamExplode($text), str_replace('#:', ':', Params::split($text)), $text);
        }
    }
}
