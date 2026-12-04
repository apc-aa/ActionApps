<?php

declare(strict_types=1);

// DB_PDO::query() reads AA::$debug - the AA class comes from include/locsess.php (loaded by the store
// fixtures), which needs the constants include/config.php normally provides.

namespace {
    foreach ([
        'AA_INSTAL_URL'   => 'http://localhost/aa/',
        'AA_INSTAL_PATH'  => '/aa/',
        'IMG_UPLOAD_PATH' => sys_get_temp_dir() . '/',
        'AA_BASE_PATH'    => dirname(__DIR__, 4) . '/',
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

namespace Tests\Unit\IO\DB {

    use AA\IO\DB\DB_AA;
    use AA\IO\DB\DB_PDO;
    use AA\IO\DB\TransactionFailed;
    use PDO;
    use PDOException;
    use PDOStatement;
    use PHPUnit\Framework\TestCase;
    use ReflectionProperty;

    /**
     * A deadlock makes the server roll the whole transaction back, not only the statement. With halting
     * off the statement used to return false, the block went on and what it wrote next was stored alone.
     */
    final class DbPdoDeadlockTest extends TestCase
    {
        private const DEADLOCK  = "INSERT INTO t VALUES ('deadlock')";
        private const DUPLICATE = "INSERT INTO t VALUES ('duplicate')";

        private DB_PDO $db;

        public static function setUpBeforeClass(): void
        {
            require_once __DIR__ . '/../../Legacy/fixtures/store_fixtures.php';
        }

        protected function setUp(): void
        {
            // SQLite cannot deadlock on demand: the two statements above fail the way MariaDB reports them
            $pdo = new class ('sqlite::memory:') extends PDO {
                public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
                {
                    $errors = [
                        "INSERT INTO t VALUES ('deadlock')"  => ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'],
                        "INSERT INTO t VALUES ('duplicate')" => ['23000', 1062, "Duplicate entry 'duplicate' for key 'PRIMARY'"],
                    ];
                    if (isset($errors[$query])) {
                        $e            = new PDOException($errors[$query][2]);
                        $e->errorInfo = $errors[$query];
                        throw $e;
                    }
                    return parent::query($query, $fetchMode, ...$fetchModeArgs);
                }
            };
            $pdo->exec('CREATE TABLE t (id TEXT)');
            $this->db = new DB_PDO(['type' => 'db_pdo:sqlite', 'database' => ':memory:']);
            (new ReflectionProperty(DB_PDO::class, 'dbh'))->setValue($this->db, $pdo);
        }

        /** @return list<string> */
        private function stored(): array
        {
            $this->db->query('SELECT id FROM t ORDER BY id');
            return $this->db->fetch_first_column();
        }

        public function test_a_deadlock_inside_a_transaction_throws_also_with_halting_off(): void
        {
            $this->db->beginTransaction();
            $this->db->query("INSERT INTO t VALUES ('first')");

            try {
                $this->db->query_halt(self::DEADLOCK, 'no');
                $this->fail('the block would go on without its transaction');
            } catch (TransactionFailed $e) {
                $this->assertStringNotContainsString('INSERT', $e->getMessage(), 'a statement may carry a password');
            }
            $this->db->rollback();
        }

        public function test_outside_a_transaction_the_statement_just_fails(): void
        {
            $this->assertFalse($this->db->query_halt(self::DEADLOCK, 'no'));
            $this->assertTrue($this->db->query("INSERT INTO t VALUES ('next')"));
        }

        public function test_another_error_fails_only_its_statement(): void
        {
            $this->db->beginTransaction();

            $this->assertFalse($this->db->query_halt(self::DUPLICATE, 'no'));
            $this->assertTrue($this->db->query("INSERT INTO t VALUES ('kept')"));
            $this->assertTrue($this->db->commit());
            $this->assertSame(['kept'], $this->stored());
        }

        /** a block that swallowed the exception must not store the rest of its statements one by one */
        public function test_nothing_more_runs_on_the_handle_until_the_rollback(): void
        {
            $this->db->beginTransaction();
            try {
                $this->db->query_halt(self::DEADLOCK, 'no');
            } catch (TransactionFailed) {
            }

            try {
                $this->db->query("INSERT INTO t VALUES ('alone')");
                $this->fail('stored outside the transaction');
            } catch (TransactionFailed) {
            }
            $this->assertFalse($this->db->commit(), 'nothing of the block is stored');

            $this->db->rollback();
            $this->assertSame([], $this->stored(), 'the handle works again');
        }

        public function test_the_handle_works_again_after_the_rollback(): void
        {
            $this->db->beginTransaction();
            try {
                $this->db->query_halt(self::DEADLOCK, 'no');
            } catch (TransactionFailed) {
            }
            $this->db->rollback();

            $this->db->beginTransaction();
            $this->assertTrue($this->db->query("INSERT INTO t VALUES ('second try')"));
            $this->assertTrue($this->db->commit());
            $this->assertSame(['second try'], $this->stored());
        }

        public function test_DB_AA_transaction_stores_nothing_and_drops_the_work_waiting_for_the_commit(): void
        {
            $db  = $this->db;
            $ran = false;

            try {
                DB_AA::transaction(static function () use ($db, &$ran): void {
                    $db->query("INSERT INTO t VALUES ('first')");
                    DB_AA::afterCommit(static function () use (&$ran): void {
                        $ran = true;
                    }, 'test');
                    if (!$db->query_halt(self::DEADLOCK, 'no')) {       // what a caller of 'nohalt' does
                        $db->query("INSERT INTO t VALUES ('alone')");
                    }
                }, $db);
                $this->fail('the block is not stored');
            } catch (TransactionFailed) {
            }

            $this->assertFalse($ran);
            $this->assertFalse(DB_AA::inTransaction());
            $this->assertSame([], $this->stored());
        }
    }
}
