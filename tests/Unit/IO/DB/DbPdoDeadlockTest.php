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
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;
    use ReflectionProperty;

    /**
     * A deadlock makes the server roll the whole transaction back, not only the statement. With halting
     * off the statement used to return false, the block went on and what it wrote next was stored alone.
     */
    final class DbPdoDeadlockTest extends TestCase
    {
        private const DEADLOCK  = "INSERT INTO t VALUES ('deadlock')";
        private const CHANGED   = "INSERT INTO t VALUES ('changed')";
        private const DUPLICATE = "INSERT INTO t VALUES ('duplicate')";

        private DB_PDO $db;

        public static function setUpBeforeClass(): void
        {
            require_once __DIR__ . '/../../Legacy/fixtures/store_fixtures.php';
        }

        protected function setUp(): void
        {
            // SQLite cannot deadlock on demand: the statements above fail the way MariaDB reports them
            $pdo = new class ('sqlite::memory:') extends PDO {
                public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
                {
                    $errors = [
                        "INSERT INTO t VALUES ('deadlock')"  => ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'],
                        "INSERT INTO t VALUES ('changed')"   => ['HY000', 1020, "Record has changed since last read in table 't'"],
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

        /** a transaction the server has just rolled back */
        private function loseTransaction(): void
        {
            $this->db->beginTransaction();
            try {
                $this->db->query_halt(self::DEADLOCK, 'no');
            } catch (TransactionFailed) {
            }
        }

        /** @return array<string, array{string}> */
        public static function errorsThatRollTheTransactionBack(): array
        {
            return ['deadlock' => [self::DEADLOCK], 'row changed since the snapshot' => [self::CHANGED]];
        }

        #[DataProvider('errorsThatRollTheTransactionBack')]
        public function test_query_halt_in_a_transaction_throws_also_with_halting_off(string $sql): void
        {
            $this->db->beginTransaction();
            $this->db->query("INSERT INTO t VALUES ('first')");

            try {
                $this->db->query_halt($sql, 'no');
                $this->fail('the block would go on without its transaction');
            } catch (TransactionFailed $e) {
                $this->assertStringNotContainsString('INSERT', $e->getMessage(), 'a statement may carry a password');
            }
            $this->db->rollback();
        }

        /** the handle goes back to the pool: left quiet, the errors of the next user would be ignored */
        public function test_query_halt_puts_the_halt_mode_back_when_it_throws(): void
        {
            $this->db->beginTransaction();
            try {
                $this->db->query_halt(self::DEADLOCK, 'no');
            } catch (TransactionFailed) {
            }

            $this->assertSame('yes', $this->db->get_halt());
        }

        public function test_query_halt_outside_a_transaction_just_fails(): void
        {
            $this->assertFalse($this->db->query_halt(self::DEADLOCK, 'no'));
            $this->assertTrue($this->db->query("INSERT INTO t VALUES ('next')"));
        }

        public function test_query_halt_another_error_fails_only_its_statement(): void
        {
            $this->db->beginTransaction();

            $this->assertFalse($this->db->query_halt(self::DUPLICATE, 'no'));
            $this->assertTrue($this->db->query("INSERT INTO t VALUES ('kept')"));
            $this->assertTrue($this->db->commit());
            $this->assertSame(['kept'], $this->stored());
        }

        public function test_tryQuery_in_a_transaction_throws_too(): void
        {
            $this->db->beginTransaction();

            $this->expectException(TransactionFailed::class);
            $this->db->tryQuery(self::DEADLOCK);
        }

        /** a block that swallowed the exception must not store the rest of its statements one by one */
        public function test_query_after_a_lost_transaction_throws_until_the_rollback(): void
        {
            $this->loseTransaction();

            foreach (['query', 'tryQuery'] as $method) {
                try {
                    $this->db->$method("INSERT INTO t VALUES ('alone')");
                    $this->fail("$method(): stored outside the transaction");
                } catch (TransactionFailed) {
                }
            }
            $this->db->rollback();
            $this->assertSame([], $this->stored(), 'the handle works again');
        }

        public function test_commit_after_a_lost_transaction_throws(): void
        {
            $this->loseTransaction();

            try {
                $this->db->commit();
                $this->fail('nothing of the block is stored');
            } catch (TransactionFailed $e) {
                $this->assertStringContainsString('rolled the transaction back', $e->getMessage(), 'not "commit failed"');
            }
        }

        public function test_beginTransaction_after_the_rollback_starts_clean(): void
        {
            $this->loseTransaction();
            $this->db->rollback();

            $this->db->beginTransaction();
            $this->assertTrue($this->db->query("INSERT INTO t VALUES ('second try')"));
            $this->assertTrue($this->db->commit());
            $this->assertSame(['second try'], $this->stored());
        }

        public function test_transaction_of_DB_AA_stores_nothing_and_drops_the_work_waiting_for_the_commit(): void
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

        /** the statement that threw never gave the handle back: the next one must tell what happened,
         *  not that a second handle was asked for */
        public function test_transactionDb_of_DB_AA_after_a_lost_transaction_tells_it(): void
        {
            $db = $this->db;

            $this->expectException(TransactionFailed::class);
            DB_AA::transaction(static function () use ($db): void {
                try {
                    $handle = DB_AA::transactionDb();
                    $handle->query_halt(self::DEADLOCK, 'no');
                } catch (TransactionFailed) {
                }
                DB_AA::transactionDb();
            }, $db);
        }
    }
}
