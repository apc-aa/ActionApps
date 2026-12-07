<?php

declare(strict_types=1);

namespace Tests\Unit\Import;

use AA\Import\Definition;
use AA\Import\Mapping;
use AA\Import\Registry;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Central\Package\Fixtures\TableDb;
use Tests\Unit\Later\Fixtures\BatchRunTables;
use Tests\Unit\Legacy\Fixtures\FakeSlice;

require_once __DIR__ . '/../Later/Fixtures/BatchRunTables.php';

/**
 * Who may upload a file into the imports of a slice - an editor of all its items, not only who
 * manages its feeding - and which imports take a file. Each test in its own process, as
 * DefinitionTest: FakeSlice loads include/locsess.php.
 */
#[RunTestsInSeparateProcesses]
final class DefinitionUploadTest extends TestCase
{
    use BatchRunTables {
        setUp as private tablesSetUp;
        tearDown as private tablesTearDown;
    }

    private const SLICE  = '5b5b5b5b5b5b5b5b5b5b5b5b5b5b5b5b';
    private const OTHER  = '6c6c6c6c6c6c6c6c6c6c6c6c6c6c6c6c';
    private const SITE   = '7d7d7d7d7d7d7d7d7d7d7d7d7d7d7d7d';
    private const UPLOAD = 'custom:upload';
    private const FILE   = 'custom:file';

    protected function setUp(): void
    {
        $this->tablesSetUp();
        $sources = __DIR__ . '/fixtures/upload';
        Registry::setCustomRootForTests(dirname($sources), $sources);
        Registry::sources();
        new FakeSlice(self::SLICE);
        new FakeSlice(self::OTHER);
        self::perms(PS_EDIT_ALL_ITEMS);
    }

    protected function tearDown(): void
    {
        $this->tablesTearDown();
        Registry::setCustomRootForTests(null);
        unset($GLOBALS['permission_uid'], $GLOBALS['permission_to']);
    }

    public function test_mayUpload_editorOfTheSlice_true(): void
    {
        self::assertTrue(Definition::mayUpload(AuthGetUid(), self::SLICE));
        self::assertFalse(Definition::mayImportInto(AuthGetUid(), self::SLICE), 'managing the imports stays the feeding right\'s');
        self::assertFalse(Definition::mayUpload(AuthGetUid(), self::OTHER), 'another slice');
    }

    public function test_mayUpload_readerOnly_false(): void
    {
        self::perms(PS_EDIT_SELF_ITEMS . PS_FEEDING);
        self::assertFalse(Definition::mayUpload(AuthGetUid(), self::SLICE));
        self::assertTrue(Definition::mayImportInto(AuthGetUid(), self::SLICE));
    }

    /** the admin role of a site holds the letter too - files fill slices only */
    public function test_mayUpload_notASlice_false(): void
    {
        $GLOBALS['permission_to']['slice'][self::SITE] = PS_EDIT_ALL_ITEMS;
        // the type of each module, as AA_Module::getModuleInfo() reads it - TableDb has no HEX()
        TableDb::$answer = static fn(string $sql): ?array => str_contains($sql, 'LOWER(HEX(`id`))') ? [['unpackid' => self::SITE, 'type' => 'W']] : null;

        self::assertFalse(Definition::mayUpload(AuthGetUid(), self::SITE));
        self::assertFalse(Definition::mayUpload(AuthGetUid(), 'not-an-id'));
    }

    public function test_uploadablesOf_listsOnlyDefinitionsOfUploadableSources(): void
    {
        $ids = [
            '0123456789abcdef0123456789abcdef' => ['zprávy', self::UPLOAD, self::SLICE],
            '1123456789abcdef0123456789abcdef' => ['prices', 'core:csvurl', self::SLICE],
            '2123456789abcdef0123456789abcdef' => ['Agentura', self::UPLOAD, self::SLICE],
            '3123456789abcdef0123456789abcdef' => ['gone', 'custom:gone', self::SLICE],
            '4123456789abcdef0123456789abcdef' => ['elsewhere', self::UPLOAD, self::OTHER],
        ];
        foreach ($ids as $id => [$name, $source, $slice]) {
            $def = new Definition();
            $def->setNew($id, $slice, $name);
            $def->setProperty('source', $source);
            self::assertSame($id, $def->save());
        }
        TableDb::$answer = static fn(string $sql): ?array => str_contains($sql, 'INNER JOIN object_text as o2') ? self::namesOf($sql) : null;

        $listed = Definition::uploadablesOf(strtoupper(self::SLICE));

        self::assertSame(['Agentura', 'zprávy'], array_map(static fn(Definition $d): string => (string) $d->getName(), $listed));
        self::assertSame([], Definition::uploadablesOf('8e8e8e8e8e8e8e8e8e8e8e8e8e8e8e8e'));
    }

    /** the default mapping of a new import is taken only for whoever may manage the import with it - an
     *  editor's form never stores the expressions (or passwords) of a source */
    public function test_factoryFromForm_editor_defaultHeMayNotManage_notTaken(): void
    {
        \FileSource::$mapping = new Mapping([['to' => 'relation........', 't' => 'value', 'p' => ['new_content' => '{index:id}', 'new_flag' => 't']]], ['relation........']);
        try {
            self::assertSame('', self::posted(self::FILE)->snapshot()['mapping']);

            self::perms(PS_EDIT_ALL_ITEMS . PS_FEEDING);
            self::assertSame(\FileSource::$mapping->toJson(), self::posted(self::FILE)->snapshot()['mapping'], 'whoever manages the feeding takes it');
        } finally {
            \FileSource::$mapping = null;
        }
    }

    /** the Manager form of a new definition of SLICE over $source, read as the form reads it */
    private static function posted(string $source): Definition
    {
        $_POST['aa'] = ['n1_' . self::SLICE => ['aa_name' => ['prices'], 'source' => [$source], 'enabled' => ['']]];
        try {
            return Definition::factoryFromForm(self::SLICE, Definition::class);
        } finally {
            unset($_POST['aa']);
        }
    }

    /** AA_Object::getNameArray() over TableDb, which takes no such join: id => name of the definitions of the slice the SQL names
     *  @return list<array{object_id: string, value: string}> */
    private static function namesOf(string $sql): array
    {
        $objects = [];
        foreach (TableDb::rows('object_text') as $row) {
            $objects[(string) $row['object_id']][(string) $row['property']] = (string) $row['value'];
        }
        $names = [];
        foreach ($objects as $id => $o) {
            if ((($o['aa_type'] ?? '') === Definition::class) && str_contains($sql, "'" . ($o['aa_owner'] ?? '') . "'")) {
                $names[] = ['object_id' => $id, 'value' => $o['aa_name'] ?? ''];
            }
        }
        return $names;
    }

    /** the permission letters of the (anonymous) test user on SLICE */
    private static function perms(string $own): void
    {
        $GLOBALS['permission_uid'] = AuthGetUid();
        $GLOBALS['permission_to']  = ['aa' => [AA_ID => ''], 'slice' => [self::SLICE => $own]];
    }
}
