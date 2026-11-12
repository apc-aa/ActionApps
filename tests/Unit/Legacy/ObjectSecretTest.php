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
        'SCROLLER_LENGTH' => 3,
        'CACHE_TTL'       => 600,
        'DB_TYPE'         => 'db_pdo:mysql',
    ] as $k => $v) {
        if (!defined($k)) {
            define($k, $v);
        }
    }
}

namespace Tests\Unit\Legacy {

    use AA\Credential\Secret as SecretValue;
    use AA\Util\Seal;
    use AA\Util\Searchfields;
    use AA_Aliases;
    use AA_Condition;
    use AA_Form;
    use AA_Object;
    use AA_Property;
    use AA_Set;
    use AA_Sortorder;
    use PHPUnit\Framework\Attributes\PreserveGlobalState;
    use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
    use PHPUnit\Framework\TestCase;
    use Tests\Unit\Central\Package\Fixtures\TableDb;
    use zids;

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

    /** a secret the class declares as required - an empty input keeps a stored one, so it can not be */
    final class RequiredSecretHolder extends AA_Object
    {
        public $token;

        public static function getClassProperties(): array
        {
            return ['token' => new AA_Property('token', 'Token', 'secret', false, true, null, true)];
        }
    }

    /** an object holding another one, which is written after the holder deleted its rows */
    final class SecretParent extends AA_Object
    {
        public $child;

        public static function getClassProperties(): array
        {
            return ['child' => new AA_Property('child', 'Child', SecretHolder::class, false)];
        }
    }

    /**
     * A secret property of an object: sealed when the object is saved, so neither the database nor the
     * saved object holds it in clear, and bound to the object - copied or moved, it does not open. The
     * generic paths - Manager, aliases, search, form - never show it; an empty input keeps it.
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
            if (!str_contains($this->name(), 'withoutServerSecret')) {
                define('AA_SECRET', 'a-long-random-string-of-at-least-32-bytes');
            }
        }

        protected function tearDown(): void
        {
            $GLOBALS['spareDBs'] = [];
            TableDb::reset();
            [$_POST, $_REQUEST] = [[], []];
        }

        /** AA_Object::load() reads its tables in one UNION, which TableDb does not parse - answered from them;
         *  the joins of AA_Object::querySet() find nothing */
        private static function loads(string $sql): ?array
        {
            if (str_contains($sql, 't0.object_id as objectid')) {
                return [];
            }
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

        public function test_getContent_secretIsEmpty(): void
        {
            self::saved();

            $content = AA_Object::getContent(new zids([self::ID], 'l'), ['class' => SecretHolder::class])[self::ID];

            self::assertSame('', (string) $content->getAaValue('token')->getValue());
            self::assertSame('title', $content->getAaValue('title')->getValue());
        }

        public function test_aliases_haveNoneForASecret(): void
        {
            $names = (new AA_Aliases())->addFromProperties(SecretHolder::getClassProperties())->getNames();

            self::assertContains('_#TITLE___', $names);
            self::assertNotContains('_#TOKEN___', $names);
        }

        public function test_searchfields_haveNoneForASecret(): void
        {
            self::assertSame(['title'], Searchfields::factoryFromProperties(SecretHolder::getClassProperties())->getFieldidsArray());
        }

        /** the SELECT of AA_Object::querySet() for $set */
        private static function querySql(AA_Set $set): string
        {
            AA_Object::querySet(SecretHolder::class, $set);
            $selects = array_values(array_filter(TableDb::$log, static fn(string $s): bool => str_contains($s, 'objectid')));
            self::assertCount(1, $selects);
            return $selects[0];
        }

        public function test_querySet_conditionOnASecret_isDropped(): void
        {
            $sql = self::querySql(new AA_Set([self::OWNER], new AA_Condition(['token'], 'RLIKE', Seal::PREFIX), new AA_Sortorder(['token' => 'a'])));

            self::assertStringNotContainsString('token', $sql);
            self::assertStringNotContainsString(Seal::PREFIX, $sql);
        }

        /** a search in all fields of the Manager passes over a secret - it would tell whether one is set */
        public function test_querySet_searchInAllFields_passesOverASecret(): void
        {
            $sql = self::querySql(new AA_Set([self::OWNER], new AA_Condition(['all_fields'], 'RLIKE', 'x')));

            self::assertMatchesRegularExpression("/LEFT JOIN object_text as (t\\d+) ON \\(\\1\\.object_id=t0\\.object_id AND NOT \\(\\1\\.property = 'token'\\)\\)/", $sql);
        }

        /** posts the form of a page working on OWNER, built for $id ('' - a new object) */
        private static function post(string $id, array $aa): int
        {
            $_POST['aa'] = $aa;
            $form        = new AA_Form();
            $form->setObject(SecretHolder::class, $id, self::OWNER);
            return $form->process($aa);
        }

        /** @return list<string> ids of the stored SecretHolders */
        private static function holders(): array
        {
            $rows = array_filter(TableDb::rows('object_text'), static fn(array $r): bool => ($r['property'] === 'aa_type') && ($r['value'] === SecretHolder::class));
            return array_values(array_unique(array_column($rows, 'object_id')));
        }

        public function test_form_emptyInput_keepsTheStoredSecret(): void
        {
            self::saved();
            $sealed = self::stored(self::ID)['token'];

            self::assertSame(AA_Form::SAVED, self::post(self::ID, ['u' . self::ID => ['title' => ['edited'], 'token' => ['']]]));

            self::assertSame(['edited', $sealed], [self::stored(self::ID)['title'], self::stored(self::ID)['token']]);
        }

        public function test_form_filledInput_replacesTheSecret(): void
        {
            self::saved();
            $new = 'sk-another-api-key-9876543210';

            self::assertSame(AA_Form::SAVED, self::post(self::ID, ['u' . self::ID => ['title' => ['title'], 'token' => [$new]]]));

            self::assertStringStartsWith(Seal::PREFIX, self::stored(self::ID)['token']);
            self::assertStringNotContainsString($new, implode("\n", TableDb::$log));
            self::assertSame($new, SecretHolder::load(self::ID)->secret('token')?->reveal());
        }

        /** the Manager gives a new object its id after the object is built from the form */
        public function test_form_newObject_sealsWithItsFinalId(): void
        {
            self::assertSame(AA_Form::SAVED, self::post('', ['n1_' . self::OWNER => ['title' => ['new'], 'token' => [self::VALUE]]]));

            $ids = self::holders();
            self::assertCount(1, $ids);
            self::assertSame(self::VALUE, SecretHolder::load($ids[0])->secret('token')?->reveal());
        }

        /** an Add form posted with the id of another module's object takes nothing of it */
        public function test_form_emptyInput_takesNothingOfAnotherModulesObject(): void
        {
            $theirs = self::saved()->setOwnerId(self::OTHER);
            $theirs->update(['aa_owner']);

            self::assertSame(AA_Form::SAVED, self::post('', ['u' . self::ID => ['title' => ['new'], 'token' => ['']]]));

            $new = array_values(array_diff(self::holders(), [self::ID]));
            self::assertCount(1, $new);
            self::assertArrayNotHasKey('token', array_filter(self::stored($new[0])));
            self::assertFalse(SecretHolder::load($new[0])->hasSecret('token'));
        }

        public function test_editForm_showsNeitherTheSecretNorItsSealedText(): void
        {
            self::saved();
            $sealed = self::stored(self::ID)['token'];

            $html = AA_Form::factoryForm(SecretHolder::class, self::ID, self::OWNER)->getObjectEditHtml();

            self::assertStringNotContainsString(self::VALUE, $html);
            self::assertStringNotContainsString($sealed, $html);
            self::assertStringNotContainsString(Seal::PREFIX, $html);
        }

        /** the browser offers no saved login for it, a key file of kilobytes fits, and an empty input is
         *  allowed - it keeps the stored value */
        public function test_editForm_secretInput(): void
        {
            self::saved();

            $html = AA_Form::factoryForm(SecretHolder::class, self::ID, self::OWNER)->getObjectEditHtml();

            self::assertSame(1, preg_match('/<input[^>]*\[token\]\[0\][^>]*>/', $html, $m), 'one input of the secret');
            $input = $m[0];
            self::assertStringContainsString('type="password"', $input);
            self::assertStringContainsString('autocomplete="new-password"', $input);
            self::assertStringNotContainsString('maxlength', $input);
            self::assertStringNotContainsString('required', $input);
            self::assertStringNotContainsString('value=', $input);
        }

        /** an instance with another owner than the stored one - or none - would seal for an owner load() never gives */
        public function test_update_ofAnotherOwnerThanStored_isRefusedBeforeAnythingIsDeleted(): void
        {
            self::saved();
            $ownerless = new SecretHolder();
            $ownerless->setId(self::ID);
            $ownerless->setSecret('token', new SecretValue(self::VALUE));
            $other = self::holder(self::ID, self::OTHER)->setSecret('token', new SecretValue(self::VALUE));

            $this->assertRefused(static fn() => $ownerless->update(['token']), \LogicException::class);
            $this->assertRefused(static fn() => $other->update(['token']), \LogicException::class);
        }

        /** the owner written together with the secret - the secret is sealed for it */
        public function test_update_withTheOwner_sealsForTheNewOwner(): void
        {
            self::saved();
            $new = 'sk-another-api-key-9876543210';

            self::holder(self::ID, self::OTHER)->setSecret('token', new SecretValue($new))->update(['token', 'aa_owner']);

            $moved = SecretHolder::load(self::ID);
            self::assertSame([self::OTHER, $new], [$moved->getOwnerId(), $moved->secret('token')?->reveal()]);
        }

        /** an Add form posted with the id of an own object would copy its sealed text, which opens nowhere else */
        public function test_form_addFormWithTheIdOfAnOwnObject_takesNoSecretOfIt(): void
        {
            self::saved();

            self::assertSame(AA_Form::SAVED, self::post('', ['u' . self::ID => ['title' => ['new'], 'token' => ['']]]));

            $new = array_values(array_diff(self::holders(), [self::ID]));
            self::assertCount(1, $new);
            self::assertFalse(SecretHolder::load($new[0])->hasSecret('token'));
        }

        /** the form says why, instead of an error page */
        public function test_form_withoutServerSecret_aFilledSecretIsRefusedWithAMessage(): void
        {
            self::store(self::ID, ['aa_type' => SecretHolder::class, 'aa_owner' => self::OWNER, 'title' => 'old']);
            $_POST['aa'] = ['u' . self::ID => ['title' => ['new'], 'token' => [self::VALUE]]];
            $form        = new AA_Form();
            $form->setObject(SecretHolder::class, self::ID, self::OWNER);

            self::assertSame(AA_Form::REFUSED, $form->process($_POST['aa']));
            self::assertStringContainsString('AA_SECRET', $form->getError());
            self::assertStringNotContainsString(self::VALUE, $form->getError());
            self::assertSame([], TableDb::writes());
        }

        /** an empty input keeps the stored secret - without AA_SECRET too, the rest is saved */
        public function test_form_withoutServerSecret_anEmptyInputSavesTheRest(): void
        {
            self::store(self::ID, ['aa_type' => SecretHolder::class, 'aa_owner' => self::OWNER, 'title' => 'old', 'token' => Seal::PREFIX . 'sealed-earlier']);

            self::assertSame(AA_Form::SAVED, self::post(self::ID, ['u' . self::ID => ['title' => ['new'], 'token' => ['']]]));

            self::assertSame(['new', Seal::PREFIX . 'sealed-earlier'], [self::stored(self::ID)['title'], self::stored(self::ID)['token']]);
        }

        /** a held object is written after the holder deleted its rows - its refusal would come too late */
        public function test_save_aHeldObjectWithASecret_isRefusedBeforeAnythingIsDeleted(): void
        {
            self::store(self::ID, ['aa_type' => SecretParent::class, 'aa_owner' => self::OWNER]);
            $parent = new SecretParent();
            $parent->setNew(self::ID, self::OWNER);
            $parent->child = self::holder(self::COPY)->setSecret('token', new SecretValue(self::VALUE));

            $this->assertRefused(static fn() => $parent->save(), \LogicException::class);
        }

        public function test_save_aRequiredSecret_isRefusedBeforeAnythingIsDeleted(): void
        {
            self::store(self::ID, ['aa_type' => RequiredSecretHolder::class, 'aa_owner' => self::OWNER]);
            $object = new RequiredSecretHolder();
            $object->setNew(self::ID, self::OWNER);
            $object->setSecret('token', new SecretValue(self::VALUE));

            $this->assertRefused(static fn() => $object->save(), \LogicException::class);
        }
    }
}
