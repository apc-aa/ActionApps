<?php

declare(strict_types=1);

namespace Tests\Unit\Mail;

use AA\Mail\TemplateChoice;
use PHPUnit\Framework\TestCase;

/** The order of the e-mail templates offered in a module: own, then of the modules of its sites, then the rest. */
final class TemplateChoiceTest extends TestCase
{
    private const OWN     = 'aaaa0000000000000000000000000001';
    private const SITE    = 'f00d0000000000000000000000000002';
    private const MATE_B  = 'bbbb0000000000000000000000000003';
    private const MATE_A  = 'bbbb0000000000000000000000000004';
    private const FAR     = 'cccc0000000000000000000000000005';
    private const NAMES   = [
        self::OWN    => 'Contacts',
        self::SITE   => 'Web',
        self::MATE_B => 'Beta list',
        self::MATE_A => 'Alpha list',
        self::FAR    => 'Another web',
    ];

    /** @return list<array{id: int, description: string, owner: string}> in the order of the database - by id */
    private static function templates(string ...$owners): array
    {
        $rows = [];
        foreach ($owners as $i => $owner) {
            $rows[] = ['id' => 10 + $i, 'description' => "T$i", 'owner' => $owner];
        }
        return $rows;
    }

    /** the options as "key=label" - assertSame() on the array alone would not show the order of mixed keys clearly */
    private static function flat(array $options): array
    {
        return array_map(static fn($k, $v): string => "$k=$v", array_keys($options), $options);
    }

    public function test_options_ownThenSiteModulesThenTheRest(): void
    {
        $templates = self::templates(self::FAR, self::MATE_B, self::OWN, self::MATE_A, self::SITE, self::OWN, self::MATE_B);

        $this->assertSame([
            '=',
            '12=T2',
            '15=T5',
            'AA_OPTGROUP' . self::MATE_A . '=Alpha list',
            '13=T3',
            'AA_OPTGROUP' . self::MATE_B . '=Beta list',
            '11=T1',
            '16=T6',
            'AA_OPTGROUP' . self::SITE . '=Web',
            '14=T4',
            'AA_OPTGROUP' . self::FAR . '=Another web',
            '10=T0',
        ], self::flat(TemplateChoice::options($templates, self::OWN, [self::SITE, self::OWN, self::MATE_A, self::MATE_B], self::NAMES)));
    }

    /** nothing but the own templates: a plain list, no caption */
    public function test_options_ownOnlyHasNoCaption(): void
    {
        $this->assertSame(['' => '', 10 => 'T0', 11 => 'T1'], TemplateChoice::options(self::templates(self::OWN, self::OWN), self::OWN, [], self::NAMES));
    }

    /** a module of no site, with no template of its own: all are of the rest, each under its module */
    public function test_options_moduleOfNoSiteWithoutOwnTemplates(): void
    {
        $this->assertSame([
            '=',
            'AA_OPTGROUP' . self::MATE_A . '=Alpha list',
            '11=T1',
            'AA_OPTGROUP' . self::FAR . '=Another web',
            '10=T0',
            '12=T2',
        ], self::flat(TemplateChoice::options(self::templates(self::FAR, self::MATE_A, self::FAR), self::OWN, [], self::NAMES)));
    }

    /** "no template" must stay the first, so the select never starts on a template nobody chose */
    public function test_options_noTemplateIsTheFirstOption(): void
    {
        $this->assertSame('', array_key_first(TemplateChoice::options(self::templates(self::FAR), self::OWN, [], self::NAMES)));
        $this->assertSame(['' => ''], TemplateChoice::options([], self::OWN, [], []));
    }

    /** every offered template is among the options once, under its id */
    public function test_options_keepTheTemplateIds(): void
    {
        $templates = self::templates(self::FAR, self::MATE_B, self::OWN, '', self::SITE);
        $options   = TemplateChoice::options($templates, self::OWN, [self::SITE, self::MATE_B], self::NAMES + ['' => 'Other']);

        $ids = array_values(array_filter(array_keys($options), 'is_int'));
        sort($ids);
        $this->assertSame([10, 11, 12, 13, 14], $ids);
        $this->assertSame('Other', $options['AA_OPTGROUP']);
    }
}
