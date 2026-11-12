<?php

declare(strict_types=1);

// AA_Object lives in include/statestore.php, whose require chain reaches include/locsess.php
// and needs the constants include/config.php normally provides.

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
        'AA_ID'           => '0123456789abcdef0123456789abcdef',
    ] as $k => $v) {
        if (!defined($k)) {
            define($k, $v);
        }
    }
}

namespace Tests\Unit\Legacy {

    use AA\Credential\Secret as SecretValue;
    use AA\Util\Seal;
    use AA_Object;
    use AA_Property;
    use PHPUnit\Framework\Attributes\PreserveGlobalState;
    use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
    use PHPUnit\Framework\TestCase;
    use Tests\Unit\Central\Package\Fixtures\TableDb;

    /** an object with a secret beside an ordinary property - like the keys of a service */
    final class SecretHolder extends AA_Object
    {
        public $title;
        public $token;

        public static function getClassProperties(): array
        {
            return [
                'title' => new AA_Property('title', 'Title', 'string', false),
                'token' => new AA_Property('token', 'Token', 'secret', false),
            ];
        }
    }

    /** a secret declared with more values - a mistake of the class */
    final class SecretListHolder extends AA_Object
    {
        public $tokens;

        public static function getClassProperties(): array
        {
            return ['tokens' => new AA_Property('tokens', 'Tokens', 'secret', true)];
        }
    }

    /**
     * A secret property of an object: sealed when the object is saved, so neither the database nor the
     * saved object holds it in clear, and bound to the object - copied or moved, it does not open.
     * AA_SECRET is a constant, so each test runs in its own process.
     */
    #[RunTestsInSeparateProcesses]
    #[PreserveGlobalState(false)]
    final class ObjectSecretTest extends TestCase
    {
        private const OWNER = 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1';
        private const OTHER = 'b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1';
        private const ID    = 'c1c1c1c1c1c1c1c1c1c1c1c1c1c1c1c1';
        private const COPY  = 'd1d1d1d1d1d1d1d1d1d1d1d1d1d1d1d1';
        private const VALUE = 'sk-example-api-key-0123456789';

        public static function setUpBeforeClass(): void
        {
            require_once __DIR__ . '/fixtures/store_fixtures.php';
            require_once __DIR__ . '/../Central/Package/fixtures/TableDb.php';
        }

        protected function setUp(): void
        {
            TableDb::reset();
            TableDb::$answer     = self::loads(...);
            $GLOBALS['spareDBs'] = [new TableDb(), new TableDb()];
            if ($this->name() !== 'test_save_withoutServerSecret_isRefusedBeforeAnythingIsDeleted') {
                define('AA_SECRET', 'a-long-random-string-of-at-least-32-bytes');
            }
        }

        protected function tearDown(): void
        {
            $GLOBALS['spareDBs'] = [];
            TableDb::reset();
        }

        /** AA_Object::load() reads its tables in one UNION, which TableDb does not parse - answered from them */
        private static function loads(string $sql): ?array
        {
            if (!str_contains($sql, ' AS tbl,') || !preg_match("/object_id[`\"]?\\s*=\\s*'([0-9a-f]{32})'/", $sql, $m)) {
                return null;
            }
            $out = [];
            foreach (['object_text', 'object_integer', 'object_float'] as $table) {
                if (!str_contains($sql, "'$table' AS tbl")) {
                    continue;
                }
                foreach (TableDb::rows($table) as $row) {
                    if ($row['object_id'] === $m[1]) {
                        $out[] = ['tbl' => $table, 'property' => $row['property'], 'value' => $row['value'], 'priority' => $row['priority']];
                    }
                }
            }
            usort($out, static fn(array $a, array $b): int => [$a['property'], $a['priority']] <=> [$b['property'], $b['priority']]);
            return $out;
        }

        /** @return array<string, string> property => value stored under $id */
        private static function stored(string $id): array
        {
            $rows = array_filter(TableDb::rows('object_text'), static fn(array $r): bool => $r['object_id'] === $id);
            return array_map('strval', array_column($rows, 'value', 'property'));
        }

        /** rows of an object as saved earlier: property => value */
        private static function store(string $id, array $rows): void
        {
            foreach ($rows as $property => $value) {
                // far from the numbers the INSERTs of the test get
                TableDb::$tables['object_text'][] = ['id' => 100000 + count(TableDb::$tables['object_text'] ?? []), 'object_id' => $id, 'property' => $property, 'priority' => 0, 'value' => $value, 'flag' => null];
            }
        }

        private static function holder(string $id = self::ID, string $owner = self::OWNER): SecretHolder
        {
            $object = new SecretHolder();
            $object->setNew($id, $owner);
            $object->title = 'title';
            return $object;
        }

        /** a holder with VALUE, saved */
        private static function saved(): SecretHolder
        {
            $object = self::holder()->setSecret('token', new SecretValue(self::VALUE));
            $object->save();
            return $object;
        }

        /** $write fails with $exception before anything stored is deleted, and the value is in no statement */
        private function assertRefused(callable $write, string $exception): void
        {
            $before      = TableDb::rows('object_text');
            TableDb::$log = [];
            try {
                $write();
                self::fail('Expected ' . $exception);
            } catch (\Throwable $e) {
                self::assertInstanceOf($exception, $e);
                self::assertStringNotContainsString(self::VALUE, $e->getMessage());
            }
            self::assertSame([], TableDb::writes(), 'nothing written or deleted');
            self::assertSame($before, TableDb::rows('object_text'));
        }

        public function test_setSecret_isStoredSealed(): void
        {
            $object = self::saved();

            $stored = self::stored(self::ID)['token'];
            self::assertStringStartsWith(Seal::PREFIX, $stored);
            self::assertStringNotContainsString(self::VALUE, implode("\n", TableDb::$log), 'in no statement');
            self::assertSame($stored, $object->token, 'the saved object holds the sealed text, not the value');
        }

        public function test_secret_opensAfterLoad(): void
        {
            self::saved();

            $loaded = SecretHolder::load(self::ID);
            self::assertTrue($loaded->hasSecret('token'));
            self::assertSame(self::VALUE, $loaded->secret('token')?->reveal());
        }

        public function test_secret_noneStored_isNull(): void
        {
            self::holder()->save();

            $loaded = SecretHolder::load(self::ID);
            self::assertFalse($loaded->hasSecret('token'));
            self::assertNull($loaded->secret('token'));
        }

        public function test_secret_rowsCopiedUnderAnotherId_doNotOpen(): void
        {
            self::saved();
            foreach (TableDb::rows('object_text') as $i => $row) {
                if ($row['object_id'] === self::ID) {
                    TableDb::$tables['object_text'][] = ['id' => 200000 + $i, 'object_id' => self::COPY] + $row;
                }
            }

            $copy = SecretHolder::load(self::COPY);
            self::assertTrue($copy->hasSecret('token'));
            $this->expectException(\UnexpectedValueException::class);
            $copy->secret('token');
        }

        /** as a planned task moved to another slice - the value is entered again there */
        public function test_secret_afterTheOwnerChanged_doesNotOpen(): void
        {
            self::saved()->setOwnerId(self::OTHER)->update(['aa_owner']);

            $moved = SecretHolder::load(self::ID);
            self::assertSame(self::OTHER, $moved->getOwnerId());
            $this->expectException(\UnexpectedValueException::class);
            $moved->secret('token');
        }

        public function test_save_unchangedSecret_keepsTheSameSealedText(): void
        {
            self::saved();
            $sealed = self::stored(self::ID)['token'];

            $loaded        = SecretHolder::load(self::ID);
            $loaded->title = 'changed';
            $loaded->save();

            self::assertSame(['changed', $sealed], [self::stored(self::ID)['title'], self::stored(self::ID)['token']]);
        }

        public function test_setSecret_null_clears(): void
        {
            self::saved();

            $loaded = SecretHolder::load(self::ID);
            $loaded->setSecret('token', null)->save();

            self::assertSame('', self::stored(self::ID)['token'] ?? '');
            self::assertFalse($loaded->hasSecret('token'));
            self::assertNull($loaded->secret('token'));
            self::assertFalse(self::holder()->setSecret('token', new SecretValue(''))->hasSecret('token'), 'an empty value clears too');
        }

        public function test_save_plainTextInASecretProperty_isRefusedBeforeAnythingIsDeleted(): void
        {
            self::saved();
            $object        = self::holder();
            $object->token = self::VALUE;

            $this->assertRefused(static fn() => $object->save(), \LogicException::class);
        }

        public function test_update_plainTextInASecretProperty_isRefusedBeforeAnythingIsDeleted(): void
        {
            self::saved();
            $object        = self::holder();
            $object->token = self::VALUE;

            $this->assertRefused(static fn() => $object->update(['token']), \LogicException::class);
        }

        /** the key derived from the database password would sit next to the data it protects */
        public function test_save_withoutServerSecret_isRefusedBeforeAnythingIsDeleted(): void
        {
            self::store(self::ID, ['aa_type' => SecretHolder::class, 'aa_owner' => self::OWNER, 'title' => 'old']);
            $object = self::holder()->setSecret('token', new SecretValue(self::VALUE));

            $this->assertRefused(static fn() => $object->save(), \RuntimeException::class);
        }

        public function test_update_sealsAPendingSecret(): void
        {
            self::holder()->save();

            self::holder()->setSecret('token', new SecretValue(self::VALUE))->update(['token']);

            self::assertStringStartsWith(Seal::PREFIX, self::stored(self::ID)['token']);
            self::assertSame(self::VALUE, SecretHolder::load(self::ID)->secret('token')?->reveal());
        }

        public function test_setSecret_onAnotherProperty_isRefused(): void
        {
            $object = self::holder();
            $calls  = [
                'set title' => static fn() => $object->setSecret('title', new SecretValue(self::VALUE)),
                'get title' => static fn() => $object->secret('title'),
                'has title' => static fn() => $object->hasSecret('title'),
                'set none'  => static fn() => $object->setSecret('none', new SecretValue(self::VALUE)),
            ];
            foreach ($calls as $name => $call) {
                try {
                    $call();
                    self::fail("$name: expected a LogicException");
                } catch (\LogicException $e) {
                    self::assertStringNotContainsString(self::VALUE, $e->getMessage());
                }
            }
            self::assertSame('title', $object->title, 'the other property untouched');
        }

        public function test_save_secretWithMoreValues_isRefusedBeforeAnythingIsDeleted(): void
        {
            $object = new SecretListHolder();
            $object->setNew(self::ID, self::OWNER);
            $object->tokens = [Seal::PREFIX . 'x'];
            self::store(self::ID, ['aa_type' => SecretListHolder::class, 'aa_owner' => self::OWNER]);

            $this->assertRefused(static fn() => $object->save(), \LogicException::class);
            $this->expectException(\LogicException::class);
            $object->setSecret('tokens', new SecretValue(self::VALUE));
        }
    }
}
