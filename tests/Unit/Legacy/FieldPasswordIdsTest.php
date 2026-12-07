<?php

declare(strict_types=1);

// RecordingDb (store_fixtures) loads the real locsess.php, which needs the constants include/config.php normally provides.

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

namespace Tests\Unit\Legacy {

    use AA_Field;
    use PHPUnit\Framework\TestCase;

    /**
     * AA_Field::passwordIds(): the fields an import may fill with the password of a reader - the pwd insert
     * function hashes what it gets -, but not the copy of a password (bck_field) nor a 2FA secret.
     */
    final class FieldPasswordIdsTest extends TestCase
    {
        private const SLICE = '5555555555555555bbbbbbbbbbbbbbbb';

        public static function setUpBeforeClass(): void
        {
            require_once __DIR__ . '/fixtures/store_fixtures.php';
        }

        private static function field(string $id, string $insert): AA_Field
        {
            return new AA_Field(['id' => $id, 'slice_id' => pack_id(self::SLICE), 'name' => $id, 'input_show_func' => 'fld', 'input_insert_func' => $insert, 'input_validate' => 'text', 'content_edit' => 0, 'text_stored' => 1] + array_fill_keys(['multiple', 'required', 'html_default', 'html_show', 'input_pri', 'search_pri', 'feed'], 0) + array_fill_keys(AA_Field::USED_FIELDS, ''));
        }

        public function test_passwordIds_pwdInsertFunctions_withoutCopiesAndSecrets(): void
        {
            $fields = [
                self::field('password........', 'pwd:'),
                self::field('text...........1', 'PWD:'),
                self::field('text...........2', 'pwd'),
                self::field('secret.........1', 'pwd'),
                // its copy is a pwd field itself: still a copy
                self::field('text...........3', 'pwd:text...........4'),
                self::field('text...........4', 'pwd'),
                self::field('text...........5', 'pwdx'),
                self::field('headline........', 'qte'),
            ];

            $this->assertSame(['password........', 'text...........1', 'text...........2', 'text...........3'], array_keys(AA_Field::passwordIds($fields)));
        }

        public function test_passwordIds_noFields_none(): void
        {
            $this->assertSame([], AA_Field::passwordIds([]));
        }
    }
}
