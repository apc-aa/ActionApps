<?php

declare(strict_types=1);

// include/constants.php (the AA_BIN_* bins) needs these config.php constants

namespace {
    foreach ([
        'AA_INSTAL_URL'   => 'http://localhost/aa/',
        'AA_INSTAL_PATH'  => '/aa/',
        'IMG_UPLOAD_PATH' => sys_get_temp_dir() . '/',
        'AA_BASE_PATH'    => dirname(__DIR__, 3) . '/',
        'PERM_LIB'        => 'sql',
        'DB_HOST'         => 'localhost',
        'DB_NAME'         => 'aa_test',
        'DB_USER'         => 'aa',
        'DB_PASSWORD'     => '',
    ] as $k => $v) {
        if (!defined($k)) {
            define($k, $v);
        }
    }
}

namespace Tests\Unit\Import {

    use AA\Import\AbstractSource;
    use AA\Import\Context;
    use AA\Import\RunCursor;
    use AA\Import\SourceInterface;
    use AA\Import\Stream;
    use PHPUnit\Framework\TestCase;

    final class AbstractSourceTest extends TestCase
    {
        public function test_abstractSource_defaults(): void
        {
            $source = self::source();

            self::assertInstanceOf(SourceInterface::class, $source);
            self::assertSame(15, $source->minJobSeconds());
            self::assertSame(RunCursor::MAX_PAGES, $source->maxJobsPerStream());
            self::assertSame([], $source::credentials());
            // a source of an installation written before defaultMapping() still loads, with no rows
            self::assertSame([], $source->defaultMapping()->rows);
            self::assertSame('update/insert', $source->defaultMapping()->storeMode);
        }

        public function test_abstractSource_keyBins_isActive(): void
        {
            require_once __DIR__ . '/../../../include/constants.php';
            self::assertSame(AA_BIN_ACTIVE, self::source()->keyBins());
        }

        /** a source of an installation is anyone's to add, unless it says otherwise */
        public function test_abstractSource_restricted_isFalse(): void
        {
            self::assertFalse(self::source()::restricted());
        }

        private static function source(): AbstractSource
        {
            return new class extends AbstractSource {
                public static function name(): string
                {
                    return 'Test';
                }

                public static function description(): string
                {
                    return 'A source for the test';
                }

                public static function getClassProperties(): array
                {
                    return [];
                }

                public static function fromSettings(array $settings): static
                {
                    return new static();
                }

                public function streams(): iterable
                {
                    return [];
                }

                public function jobs(Stream $stream, Context $ctx, ?string $known): iterable
                {
                    return [];
                }
            };
        }
    }
}
