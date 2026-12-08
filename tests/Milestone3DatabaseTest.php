<?php

declare(strict_types=1);

use App\Database\AdminSeeder;
use App\Database\CategorySeeder;
use App\Database\MigrationRunner;
use App\Utils\Config;
use App\Utils\Database;
use App\Utils\Env;
use App\Utils\Logger;

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

$basePath = dirname(__DIR__);
$isolatedPassed = 0;
$isolatedFailed = 0;
$livePassed = 0;
$liveFailed = 0;
$liveSkipped = false;
$currentScope = 'isolated';

function recordAssert(bool $condition, string $label): void
{
    global $isolatedPassed, $isolatedFailed, $livePassed, $liveFailed, $currentScope;

    if ($condition) {
        if ($currentScope === 'live') {
            $livePassed++;
        } else {
            $isolatedPassed++;
        }
        echo "[PASS] [{$currentScope}] {$label}\n";
    } else {
        if ($currentScope === 'live') {
            $liveFailed++;
        } else {
            $isolatedFailed++;
        }
        echo "[FAIL] [{$currentScope}] {$label}\n";
    }
}

function assertSameVal(mixed $expected, mixed $actual, string $label): void
{
    if ($expected === $actual) {
        recordAssert(true, $label);
    } else {
        recordAssert(false, sprintf(
            '%s (expected: %s, actual: %s)',
            $label,
            var_export($expected, true),
            var_export($actual, true)
        ));
    }
}

Env::load($basePath, true);
Config::load($basePath . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'app.php');

// =========================================================================
// PART A: ISOLATED UNIT TESTS (NO LIVE MYSQL REQUIRED)
// =========================================================================
$currentScope = 'isolated';

$invalidConfigs = [
    'empty host' => ['host' => '', 'port' => 3306, 'database' => 'campusfix_db', 'username' => 'root', 'password' => '', 'charset' => 'utf8mb4'],
    'invalid port' => ['host' => '127.0.0.1', 'port' => 0, 'database' => 'campusfix_db', 'username' => 'root', 'password' => '', 'charset' => 'utf8mb4'],
    'empty database' => ['host' => '127.0.0.1', 'port' => 3306, 'database' => '', 'username' => 'root', 'password' => '', 'charset' => 'utf8mb4'],
    'empty username' => ['host' => '127.0.0.1', 'port' => 3306, 'database' => 'campusfix_db', 'username' => '', 'password' => '', 'charset' => 'utf8mb4'],
    'invalid charset' => ['host' => '127.0.0.1', 'port' => 3306, 'database' => 'campusfix_db', 'username' => 'root', 'password' => '', 'charset' => 'utf8;DROP'],
];

foreach ($invalidConfigs as $case => $cfg) {
    $threw = false;
    try {
        Database::createConnection($cfg);
    } catch (RuntimeException) {
        $threw = true;
    }
    recordAssert($threw, "Database::createConnection rejects {$case}");
}

$secretPassword = 'super_secret_db_password_999';
$failureLogFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'campusfix_m3_conn_' . uniqid() . '.log';
$failureLogger = new Logger($failureLogFile);
$sanitizedMessage = '';
$connFailed = false;
try {
    Database::createConnection([
        'host' => '127.0.0.1',
        'port' => 65432,
        'database' => 'campusfix_db',
        'username' => 'secret_user',
        'password' => $secretPassword,
        'charset' => 'utf8mb4',
    ], $failureLogger);
} catch (RuntimeException $exception) {
    $connFailed = true;
    $sanitizedMessage = $exception->getMessage();
}
recordAssert($connFailed, 'Database::createConnection throws RuntimeException on connection failure');
recordAssert(
    !str_contains($sanitizedMessage, $secretPassword)
    && !str_contains($sanitizedMessage, 'secret_user')
    && !str_contains($sanitizedMessage, 'mysql:host='),
    'Connection failure exception message does not leak credentials or DSN'
);
$logText = is_file($failureLogFile) ? (string) file_get_contents($failureLogFile) : '';
recordAssert(
    str_contains($logText, 'Database connection failed') && !str_contains($logText, $secretPassword),
    'Connection failure log records safe metadata without password'
);
@unlink($failureLogFile);

// Isolated transaction commit & rollback using SQLite in-memory PDO
$sqlitePdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$sqlitePdo->exec('CREATE TABLE tx_test (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
Database::setConnection($sqlitePdo);

$commitResult = Database::transaction(static function (PDO $pdo): string {
    $pdo->exec("INSERT INTO tx_test (name) VALUES ('committed_row')");
    return 'ok';
});
assertSameVal('ok', $commitResult, 'Database::transaction returns callback result on commit');
$committedCount = (int) $sqlitePdo->query("SELECT COUNT(*) FROM tx_test WHERE name = 'committed_row'")->fetchColumn();
assertSameVal(1, $committedCount, 'Database::transaction commits inserted row on success');

$rolledBack = false;
try {
    Database::transaction(static function (PDO $pdo): void {
        $pdo->exec("INSERT INTO tx_test (name) VALUES ('rolled_back_row')");
        throw new RuntimeException('Simulated transaction failure');
    });
} catch (RuntimeException) {
    $rolledBack = true;
}
recordAssert($rolledBack, 'Database::transaction rethrows exception after rollback');
$rolledBackCount = (int) $sqlitePdo->query("SELECT COUNT(*) FROM tx_test WHERE name = 'rolled_back_row'")->fetchColumn();
assertSameVal(0, $rolledBackCount, 'Database::transaction rolls back changes on exception');
Database::disconnect();

// Migration discovery order
$migrationsDir = $basePath . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations';
$isolatedRunner = new MigrationRunner($sqlitePdo, $migrationsDir);
$expectedMigrations = [
    '001_create_users_table.sql',
    '002_create_auth_tokens_table.sql',
    '003_create_complaint_categories_table.sql',
    '004_create_complaints_table.sql',
    '005_create_assignments_table.sql',
    '006_create_completion_reports_table.sql',
    '007_create_notifications_table.sql',
    '008_create_complaint_status_history_table.sql',
    '009_create_complaints_creator_xor_insert_trigger.sql',
    '010_create_complaints_creator_xor_update_trigger.sql',
];
assertSameVal($expectedMigrations, $isolatedRunner->getMigrationFiles(), 'MigrationRunner discovers all 10 migrations in deterministic order');

// AdminSeeder input validation (no DB hit expected on invalid inputs)
$isolatedAdminSeeder = new AdminSeeder($sqlitePdo);
$adminValidationCases = [
    'empty name' => ['', 'admin@campusfix.local', 'StrongPass123!'],
    'invalid email' => ['Admin User', 'not-an-email', 'StrongPass123!'],
    'short password' => ['Admin User', 'admin@campusfix.local', 'short'],
];
foreach ($adminValidationCases as $case => [$name, $email, $pass]) {
    $invalidThrew = false;
    try {
        $isolatedAdminSeeder->seed($name, $email, $pass);
    } catch (InvalidArgumentException) {
        $invalidThrew = true;
    }
    recordAssert($invalidThrew, "AdminSeeder::seed rejects {$case}");
}

// =========================================================================
// PART B: LIVE MYSQL INTEGRATION TESTS (TEMPORARY TEST DB + LIVE SCHEMA)
// =========================================================================
$currentScope = 'live';
$dbConfig = Config::get('database', []);
$serverPdo = null;

try {
    $serverDsn = sprintf(
        'mysql:host=%s;port=%d;charset=%s',
        (string) $dbConfig['host'],
        (int) $dbConfig['port'],
        (string) $dbConfig['charset']
    );
    $serverPdo = new PDO($serverDsn, (string) $dbConfig['username'], (string) ($dbConfig['password'] ?? ''), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
} catch (Throwable) {
    $serverPdo = null;
}

if (!$serverPdo instanceof PDO) {
    $liveSkipped = true;
    echo "[SKIP] [live] XAMPP MySQL server is unreachable; live database integration tests skipped.\n";
} else {
    $testDbName = 'campusfix_test_m3';

    try {
        $serverPdo->exec("DROP DATABASE IF EXISTS `{$testDbName}`");
        $serverPdo->exec("CREATE DATABASE `{$testDbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

        $testDbConfig = $dbConfig;
        $testDbConfig['database'] = $testDbName;
        $testPdo = Database::createConnection($testDbConfig);

        // 1. Verify PDO options & charset
        assertSameVal(PDO::ERRMODE_EXCEPTION, $testPdo->getAttribute(PDO::ATTR_ERRMODE), 'PDO ERRMODE is EXCEPTION');
        assertSameVal(PDO::FETCH_ASSOC, $testPdo->getAttribute(PDO::ATTR_DEFAULT_FETCH_MODE), 'PDO FETCH_MODE is ASSOC');
        assertSameVal(false, (bool) $testPdo->getAttribute(PDO::ATTR_EMULATE_PREPARES), 'PDO EMULATE_PREPARES is disabled');
        $charsetRow = $testPdo->query("SHOW VARIABLES LIKE 'character_set_client'")->fetch();
        assertSameVal('utf8mb4', $charsetRow['Value'] ?? null, 'MySQL client connection uses utf8mb4');

        // 2. Run migrations on fresh temporary test database
        $runner = new MigrationRunner($testPdo, $migrationsDir);
        $firstRun = $runner->migrate();
        assertSameVal(10, count($firstRun['executed']), 'MigrationRunner executes all 10 migrations on fresh DB');
        assertSameVal(0, count($firstRun['skipped']), 'MigrationRunner skips 0 migrations on fresh DB');

        $secondRun = $runner->migrate();
        assertSameVal(0, count($secondRun['executed']), 'Re-running MigrationRunner executes 0 migrations');
        assertSameVal(10, count($secondRun['skipped']), 'Re-running MigrationRunner skips all 10 applied migrations');

        // 3. Verify failing migration does not get marked as executed
        $tmpMigrationsDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'campusfix_fail_mig_' . uniqid();
        mkdir($tmpMigrationsDir, 0775, true);
        copy(
            $migrationsDir . DIRECTORY_SEPARATOR . '001_create_users_table.sql',
            $tmpMigrationsDir . DIRECTORY_SEPARATOR . '001_create_users_table.sql'
        );
        file_put_contents(
            $tmpMigrationsDir . DIRECTORY_SEPARATOR . '999_broken_migration.sql',
            'CREATE TABLE broken_table (id INT INVALID_SQL_SYNTAX);'
        );
        $failDbName = 'campusfix_test_m3_fail';
        $serverPdo->exec("DROP DATABASE IF EXISTS `{$failDbName}`");
        $serverPdo->exec("CREATE DATABASE `{$failDbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $failCfg = $testDbConfig;
        $failCfg['database'] = $failDbName;
        $failPdo = Database::createConnection($failCfg);
        $failRunner = new MigrationRunner($failPdo, $tmpMigrationsDir);
        $failedMigrationThrew = false;
        try {
            $failRunner->migrate();
        } catch (RuntimeException) {
            $failedMigrationThrew = true;
        }
        recordAssert($failedMigrationThrew, 'Invalid SQL migration throws RuntimeException');
        $executedInFailDb = $failRunner->getExecutedMigrations();
        recordAssert(isset($executedInFailDb['001_create_users_table.sql']), 'Prior valid migration remains recorded before failure');
        recordAssert(!isset($executedInFailDb['999_broken_migration.sql']), 'Failed migration is NOT recorded in schema_migrations');
        $serverPdo->exec("DROP DATABASE IF EXISTS `{$failDbName}`");
        @unlink($tmpMigrationsDir . DIRECTORY_SEPARATOR . '001_create_users_table.sql');
        @unlink($tmpMigrationsDir . DIRECTORY_SEPARATOR . '999_broken_migration.sql');
        @rmdir($tmpMigrationsDir);

        // 4. Verify all 8 tables exist with InnoDB and utf8mb4_unicode_ci
        $expectedTables = [
            'users',
            'auth_tokens',
            'complaint_categories',
            'complaints',
            'assignments',
            'completion_reports',
            'notifications',
            'complaint_status_history',
        ];
        $tableStmt = $testPdo->prepare(
            'SELECT TABLE_NAME, ENGINE, TABLE_COLLATION FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = :schema'
        );
        $tableStmt->execute(['schema' => $testDbName]);
        $tablesMeta = [];
        foreach ($tableStmt->fetchAll() as $row) {
            $tablesMeta[(string) $row['TABLE_NAME']] = $row;
        }
        foreach ($expectedTables as $table) {
            recordAssert(isset($tablesMeta[$table]), "Table '{$table}' exists");
            assertSameVal('InnoDB', $tablesMeta[$table]['ENGINE'] ?? null, "Table '{$table}' uses InnoDB");
            assertSameVal('utf8mb4_unicode_ci', $tablesMeta[$table]['TABLE_COLLATION'] ?? null, "Table '{$table}' uses utf8mb4_unicode_ci");
        }
        recordAssert(isset($tablesMeta['schema_migrations']), 'Migration tracking table schema_migrations exists');

        // 5. Verify key columns, types, nullability, and absence of obsolete columns
        $colStmt = $testPdo->prepare(
            'SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLUMN_KEY
             FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = :schema'
        );
        $colStmt->execute(['schema' => $testDbName]);
        $columns = [];
        foreach ($colStmt->fetchAll() as $row) {
            $columns[(string) $row['TABLE_NAME']][(string) $row['COLUMN_NAME']] = $row;
        }

        assertSameVal('varchar(150)', $columns['users']['name']['COLUMN_TYPE'] ?? null, 'users.name is varchar(150)');
        assertSameVal('varchar(191)', $columns['users']['email']['COLUMN_TYPE'] ?? null, 'users.email is varchar(191)');
        assertSameVal('YES', $columns['users']['deleted_at']['IS_NULLABLE'] ?? null, 'users.deleted_at is nullable');

        assertSameVal('NO', $columns['auth_tokens']['user_id']['IS_NULLABLE'] ?? null, 'auth_tokens.user_id is NOT NULL');

        assertSameVal('varchar(100)', $columns['complaint_categories']['name']['COLUMN_TYPE'] ?? null, 'complaint_categories.name is varchar(100)');
        assertSameVal('varchar(255)', $columns['complaint_categories']['description']['COLUMN_TYPE'] ?? null, 'complaint_categories.description is varchar(255)');
        recordAssert(!isset($columns['complaint_categories']['updated_at']), 'complaint_categories has NO updated_at column');

        assertSameVal('YES', $columns['complaints']['reporter_id']['IS_NULLABLE'] ?? null, 'complaints.reporter_id is nullable');
        assertSameVal('YES', $columns['complaints']['created_by_admin_id']['IS_NULLABLE'] ?? null, 'complaints.created_by_admin_id is nullable');
        assertSameVal('NO', $columns['complaints']['category_id']['IS_NULLABLE'] ?? null, 'complaints.category_id is NOT NULL');
        assertSameVal('varchar(200)', $columns['complaints']['title']['COLUMN_TYPE'] ?? null, 'complaints.title is varchar(200)');
        assertSameVal('varchar(200)', $columns['complaints']['location']['COLUMN_TYPE'] ?? null, 'complaints.location is varchar(200)');

        recordAssert(!isset($columns['assignments']['ended_at']), 'assignments has NO ended_at column');
        recordAssert(!isset($columns['assignments']['is_active']), 'assignments has NO is_active column');

        assertSameVal('PENDING', trim((string) ($columns['completion_reports']['review_status']['COLUMN_DEFAULT'] ?? ''), "'"), 'completion_reports.review_status defaults to PENDING');
        recordAssert(isset($columns['completion_reports']['review_remark']), 'completion_reports.review_remark exists');
        assertSameVal('YES', $columns['completion_reports']['reviewed_by_admin_id']['IS_NULLABLE'] ?? null, 'completion_reports.reviewed_by_admin_id is nullable');
        assertSameVal('YES', $columns['completion_reports']['reviewed_at']['IS_NULLABLE'] ?? null, 'completion_reports.reviewed_at is nullable');

        assertSameVal('varchar(150)', $columns['notifications']['title']['COLUMN_TYPE'] ?? null, 'notifications.title is varchar(150)');
        assertSameVal('YES', $columns['notifications']['complaint_id']['IS_NULLABLE'] ?? null, 'notifications.complaint_id is nullable');
        assertSameVal('YES', $columns['notifications']['read_at']['IS_NULLABLE'] ?? null, 'notifications.read_at is nullable');

        assertSameVal('YES', $columns['complaint_status_history']['old_status']['IS_NULLABLE'] ?? null, 'complaint_status_history.old_status is nullable');
        recordAssert(isset($columns['complaint_status_history']['created_at']), 'complaint_status_history.created_at exists');

        // 6. Verify all 14 Foreign Keys & exact ON DELETE rules
        $fkStmt = $testPdo->prepare(
            'SELECT kcu.TABLE_NAME, kcu.COLUMN_NAME, kcu.REFERENCED_TABLE_NAME, rc.DELETE_RULE
             FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE kcu
             INNER JOIN INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS rc
               ON rc.CONSTRAINT_SCHEMA = kcu.TABLE_SCHEMA
              AND rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME
              AND rc.TABLE_NAME = kcu.TABLE_NAME
             WHERE kcu.TABLE_SCHEMA = :schema
               AND kcu.REFERENCED_TABLE_NAME IS NOT NULL'
        );
        $fkStmt->execute(['schema' => $testDbName]);
        $actualFks = [];
        foreach ($fkStmt->fetchAll() as $row) {
            $key = $row['TABLE_NAME'] . '.' . $row['COLUMN_NAME'];
            $actualFks[$key] = [
                'ref' => $row['REFERENCED_TABLE_NAME'],
                'on_delete' => $row['DELETE_RULE'],
            ];
        }

        $expectedFks = [
            'auth_tokens.user_id' => ['ref' => 'users', 'on_delete' => 'CASCADE'],
            'complaints.reporter_id' => ['ref' => 'users', 'on_delete' => 'SET NULL'],
            'complaints.created_by_admin_id' => ['ref' => 'users', 'on_delete' => 'RESTRICT'],
            'complaints.category_id' => ['ref' => 'complaint_categories', 'on_delete' => 'RESTRICT'],
            'assignments.complaint_id' => ['ref' => 'complaints', 'on_delete' => 'CASCADE'],
            'assignments.technician_id' => ['ref' => 'users', 'on_delete' => 'RESTRICT'],
            'assignments.assigned_by_admin_id' => ['ref' => 'users', 'on_delete' => 'RESTRICT'],
            'completion_reports.complaint_id' => ['ref' => 'complaints', 'on_delete' => 'CASCADE'],
            'completion_reports.technician_id' => ['ref' => 'users', 'on_delete' => 'RESTRICT'],
            'completion_reports.reviewed_by_admin_id' => ['ref' => 'users', 'on_delete' => 'RESTRICT'],
            'notifications.user_id' => ['ref' => 'users', 'on_delete' => 'CASCADE'],
            'notifications.complaint_id' => ['ref' => 'complaints', 'on_delete' => 'CASCADE'],
            'complaint_status_history.complaint_id' => ['ref' => 'complaints', 'on_delete' => 'CASCADE'],
            'complaint_status_history.changed_by_user_id' => ['ref' => 'users', 'on_delete' => 'RESTRICT'],
        ];
        assertSameVal(count($expectedFks), count($actualFks), 'Schema has all 14 expected foreign keys');
        foreach ($expectedFks as $fkKey => $rule) {
            assertSameVal($rule, $actualFks[$fkKey] ?? null, "FK {$fkKey} targets {$rule['ref']} ON DELETE {$rule['on_delete']}");
        }

        // 7. Verify UNIQUE constraints and key indexes
        $idxStmt = $testPdo->prepare(
            'SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, COLUMN_NAME, SEQ_IN_INDEX
             FROM INFORMATION_SCHEMA.STATISTICS
             WHERE TABLE_SCHEMA = :schema'
        );
        $idxStmt->execute(['schema' => $testDbName]);
        $uniqueCols = [];
        $indexCols = [];
        foreach ($idxStmt->fetchAll() as $row) {
            $t = (string) $row['TABLE_NAME'];
            $c = (string) $row['COLUMN_NAME'];
            $indexCols[$t][$c] = true;
            if ((int) $row['NON_UNIQUE'] === 0 && (int) $row['SEQ_IN_INDEX'] === 1) {
                $uniqueCols[$t . '.' . $c] = true;
            }
        }
        foreach (['users.email', 'auth_tokens.token_hash', 'complaint_categories.name', 'assignments.complaint_id'] as $uqCol) {
            recordAssert(isset($uniqueCols[$uqCol]), "UNIQUE constraint exists on {$uqCol}");
        }
        foreach ([
            ['complaints', 'status'],
            ['complaints', 'category_id'],
            ['complaints', 'reporter_id'],
            ['complaints', 'title'],
            ['complaints', 'location'],
            ['completion_reports', 'review_status'],
            ['notifications', 'user_id'],
            ['notifications', 'is_read'],
        ] as [$t, $c]) {
            recordAssert(isset($indexCols[$t][$c]), "Index covers {$t}.{$c}");
        }

        // 8. CategorySeeder & idempotency
        $catSeeder = new CategorySeeder($testPdo);
        $catFirst = $catSeeder->seed();
        assertSameVal(['inserted' => 6, 'skipped' => 0, 'total' => 6], $catFirst, 'CategorySeeder inserts exact 6 predefined categories');
        $catSecond = $catSeeder->seed();
        assertSameVal(['inserted' => 0, 'skipped' => 6, 'total' => 6], $catSecond, 'Re-running CategorySeeder creates zero duplicates');

        $dbCatNames = $testPdo->query('SELECT name FROM complaint_categories ORDER BY id ASC')->fetchAll(PDO::FETCH_COLUMN);
        $expectedCatNames = array_column(CategorySeeder::PREDEFINED_CATEGORIES, 'name');
        assertSameVal($expectedCatNames, $dbCatNames, 'Seeded category names match SRS Section 6.2');

        // 9. AdminSeeder password hashing & duplicate prevention
        $adminSeeder = new AdminSeeder($testPdo);
        $adminPlainPassword = 'CampusFixAdmin#2026';
        $adminCreated = $adminSeeder->seed('Primary Admin', 'Admin@CampusFix.local', $adminPlainPassword);
        assertSameVal('created', $adminCreated['status'], 'AdminSeeder creates initial Admin account');
        $adminId = (int) $adminCreated['id'];

        $adminRow = $testPdo->query("SELECT * FROM users WHERE id = {$adminId}")->fetch();
        assertSameVal('ADMIN', $adminRow['role'] ?? null, 'Seeded Admin has canonical role ADMIN');
        recordAssert(($adminRow['password_hash'] ?? '') !== $adminPlainPassword, 'Admin password is not stored in plaintext');
        recordAssert(password_verify($adminPlainPassword, (string) ($adminRow['password_hash'] ?? '')), 'Admin password_hash verifies cleanly with password_verify()');

        $adminDuplicate = $adminSeeder->seed('Primary Admin Duplicate', 'admin@campusfix.local', $adminPlainPassword);
        assertSameVal('skipped', $adminDuplicate['status'], 'Re-running AdminSeeder with same email skips duplicate');
        assertSameVal('duplicate_email', $adminDuplicate['reason'], 'Duplicate Admin skip reason is duplicate_email');
        $adminCount = (int) $testPdo->query("SELECT COUNT(*) FROM users WHERE role = 'ADMIN'")->fetchColumn();
        assertSameVal(1, $adminCount, 'Admin count remains 1 after duplicate seed attempt');

        // 10. Live MySQL transaction commit & rollback
        Database::transaction(static function (PDO $pdo): void {
            $stmt = $pdo->prepare(
                "INSERT INTO users (name, email, password_hash, role, created_at, updated_at)
                 VALUES ('Reporter Test', 'reporter.tx@campusfix.local', 'hash', 'REPORTER', UTC_TIMESTAMP(), UTC_TIMESTAMP())"
            );
            $stmt->execute();
        }, $testPdo);
        $reporterId = (int) $testPdo->query("SELECT id FROM users WHERE email = 'reporter.tx@campusfix.local'")->fetchColumn();
        recordAssert($reporterId > 0, 'Live MySQL transaction commits inserted Reporter row');

        $liveRollbackThrew = false;
        try {
            Database::transaction(static function (PDO $pdo): void {
                $pdo->exec(
                    "INSERT INTO users (name, email, password_hash, role, created_at, updated_at)
                     VALUES ('Rollback User', 'rollback@campusfix.local', 'hash', 'REPORTER', UTC_TIMESTAMP(), UTC_TIMESTAMP())"
                );
                throw new RuntimeException('Force rollback');
            }, $testPdo);
        } catch (RuntimeException) {
            $liveRollbackThrew = true;
        }
        recordAssert($liveRollbackThrew, 'Live MySQL transaction rethrows on error');
        $rollbackUserCount = (int) $testPdo->query("SELECT COUNT(*) FROM users WHERE email = 'rollback@campusfix.local'")->fetchColumn();
        assertSameVal(0, $rollbackUserCount, 'Live MySQL transaction rolls back inserted row');

        // 11. Creator XOR trigger enforcement on complaints
        $catId = (int) $testPdo->query('SELECT id FROM complaint_categories ORDER BY id ASC LIMIT 1')->fetchColumn();

        $xorBothNullRejected = false;
        try {
            $stmt = $testPdo->prepare(
                "INSERT INTO complaints (reporter_id, created_by_admin_id, category_id, title, description, location, status)
                 VALUES (NULL, NULL, :cat, 'No Creator', 'Desc', 'Room 1', 'UNDER_REVIEW')"
            );
            $stmt->execute(['cat' => $catId]);
        } catch (PDOException) {
            $xorBothNullRejected = true;
        }
        recordAssert($xorBothNullRejected, 'Creator XOR rejects complaint with both reporter_id and created_by_admin_id NULL');

        $xorBothSetRejected = false;
        try {
            $stmt = $testPdo->prepare(
                "INSERT INTO complaints (reporter_id, created_by_admin_id, category_id, title, description, location, status)
                 VALUES (:rep, :adm, :cat, 'Both Creators', 'Desc', 'Room 1', 'UNDER_REVIEW')"
            );
            $stmt->execute(['rep' => $reporterId, 'adm' => $adminId, 'cat' => $catId]);
        } catch (PDOException) {
            $xorBothSetRejected = true;
        }
        recordAssert($xorBothSetRejected, 'Creator XOR rejects complaint with both reporter_id and created_by_admin_id populated');

        $stmtRep = $testPdo->prepare(
            "INSERT INTO complaints (reporter_id, created_by_admin_id, category_id, title, description, location, status)
             VALUES (:rep, NULL, :cat, 'Reporter Complaint', 'Broken light', 'Lab 2', 'UNDER_REVIEW')"
        );
        $stmtRep->execute(['rep' => $reporterId, 'cat' => $catId]);
        $repComplaintId = (int) $testPdo->lastInsertId();
        recordAssert($repComplaintId > 0, 'Creator XOR allows Reporter-only complaint');

        $stmtAdm = $testPdo->prepare(
            "INSERT INTO complaints (reporter_id, created_by_admin_id, category_id, title, description, location, status)
             VALUES (NULL, :adm, :cat, 'Admin Complaint', 'Broken pipe', 'Hall A', 'UNDER_REVIEW')"
        );
        $stmtAdm->execute(['adm' => $adminId, 'cat' => $catId]);
        $admComplaintId = (int) $testPdo->lastInsertId();
        recordAssert($admComplaintId > 0, 'Creator XOR allows Admin-only complaint');

        $xorUpdateRejected = false;
        try {
            $stmtUpd = $testPdo->prepare('UPDATE complaints SET created_by_admin_id = :adm WHERE id = :id');
            $stmtUpd->execute(['adm' => $adminId, 'id' => $repComplaintId]);
        } catch (PDOException) {
            $xorUpdateRejected = true;
        }
        recordAssert($xorUpdateRejected, 'Creator XOR update trigger rejects setting both creators');

        // 12. Verify primary configured database (campusfix_db) has migrated tables & seeded categories
        $primaryPdo = Database::getConnection();
        $primaryRunner = new MigrationRunner($primaryPdo, $migrationsDir);
        $primaryStatuses = $primaryRunner->status();
        $allExecuted = array_filter($primaryStatuses, static fn (array $r): bool => $r['status'] === 'executed');
        assertSameVal(10, count($allExecuted), 'Primary campusfix_db has all 10 migrations marked executed');
        $primaryCategoriesCount = (int) $primaryPdo->query('SELECT COUNT(*) FROM complaint_categories')->fetchColumn();
        assertSameVal(6, $primaryCategoriesCount, 'Primary campusfix_db has 6 predefined complaint categories');
    } finally {
        Database::disconnect();
        $serverPdo->exec("DROP DATABASE IF EXISTS `{$testDbName}`");
    }
}

echo "\nMilestone 3 Test Summary\n";
echo sprintf("  Isolated tests   : %d passed, %d failed\n", $isolatedPassed, $isolatedFailed);
if ($liveSkipped) {
    echo "  Live MySQL tests : SKIPPED (MySQL server unreachable)\n";
} else {
    echo sprintf("  Live MySQL tests : %d passed, %d failed\n", $livePassed, $liveFailed);
}
echo sprintf("  Total            : %d passed, %d failed\n", $isolatedPassed + $livePassed, $isolatedFailed + $liveFailed);

exit(($isolatedFailed + $liveFailed) > 0 ? 1 : 0);
