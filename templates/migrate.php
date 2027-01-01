#!/usr/bin/env php
<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Manila');

/**
 * Zero-dependency idempotent PDO SQL migration runner for ACTS Single-Owner DB repos
 * (`employee` -> actscolleges_*, `library` -> actscolleges_library_*).
 *
 * Flags: --status | --mark-baseline | --dry-run | --dir=<path> | --self-test
 */

const MIGRATE_BASELINE_FILE = '000_baseline.sql';

function migrate_strip_bom(string $text): string
{
    return str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text;
}

function migrate_env_value(array $keys, string $default = ''): string
{
    foreach ($keys as $key) {
        $val = getenv($key);
        if ($val !== false && trim((string) $val) !== '') {
            return trim((string) $val);
        }
    }
    return $default;
}

function migrate_resolve_env_file(string $repoRoot): ?string
{
    $explicit = trim((string) (getenv('ACTS_ENV_FILE') ?: ''));
    if ($explicit !== '' && is_readable($explicit)) {
        return $explicit;
    }

    $base = basename($repoRoot);
    if (preg_match('/^(dev|tst|prod)\./', $base, $m) === 1) {
        $app = trim((string) (getenv('ACTS_APP_NAME') ?: ''));
        if ($app === '') {
            $app = str_contains(strtolower($base), 'library') ? 'library' : 'employee';
        }
        $secretEnv = dirname($repoRoot, 2) . DIRECTORY_SEPARATOR . 'secrets'
            . DIRECTORY_SEPARATOR . $app . DIRECTORY_SEPARATOR . '.env.' . $m[1];
        if (is_readable($secretEnv)) {
            return $secretEnv;
        }
    }

    $localEnv = rtrim($repoRoot, '/\\') . DIRECTORY_SEPARATOR . '.env';
    return is_readable($localEnv) ? $localEnv : null;
}

function migrate_load_env(string $repoRoot): ?string
{
    $envFile = migrate_resolve_env_file($repoRoot);
    if ($envFile === null) {
        return null;
    }

    $raw = file_get_contents($envFile);
    if ($raw === false) {
        return null;
    }

    $lines = preg_split('/\r\n|\r|\n/', migrate_strip_bom($raw)) ?: [];
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$key, $val] = explode('=', $line, 2);
        $key = trim($key);
        if ($key === '') {
            continue;
        }
        $existing = getenv($key);
        if ($existing !== false && $existing !== '') {
            continue;
        }
        $val = trim($val);
        $len = strlen($val);
        if ($len >= 2 && (($val[0] === '"' && $val[$len - 1] === '"') || ($val[0] === "'" && $val[$len - 1] === "'"))) {
            $val = substr($val, 1, -1);
        }
        putenv("{$key}={$val}");
        $_ENV[$key] = $val;
        $_SERVER[$key] = $val;
    }

    return $envFile;
}

/**
 * @return array{mode: string, cutoff: ?string, entries: array<string, true>}
 */
function migrate_read_cutoff(string $dir): array
{
    $cutoffFile = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . '.baseline-cutoff';
    if (!is_file($cutoffFile)) {
        return ['mode' => 'none', 'cutoff' => null, 'entries' => []];
    }

    $raw = file_get_contents($cutoffFile);
    if ($raw === false) {
        return ['mode' => 'none', 'cutoff' => null, 'entries' => []];
    }

    $items = [];
    $lines = preg_split('/\r\n|\r|\n/', migrate_strip_bom($raw)) ?: [];
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed !== '' && !str_starts_with($trimmed, '#')) {
            $items[] = $trimmed;
        }
    }

    if ($items === []) {
        return ['mode' => 'none', 'cutoff' => null, 'entries' => []];
    }
    if (count($items) === 1) {
        return ['mode' => 'single', 'cutoff' => $items[0], 'entries' => []];
    }

    $entries = [];
    foreach ($items as $item) {
        $entries[$item] = true;
    }
    return ['mode' => 'list', 'cutoff' => null, 'entries' => $entries];
}

function migrate_is_skipped_by_cutoff(string $base, array $rules): bool
{
    if ($rules['mode'] === 'single') {
        return $rules['cutoff'] !== null && strcmp($base, $rules['cutoff']) <= 0;
    }
    if ($rules['mode'] === 'list') {
        return isset($rules['entries'][$base]);
    }
    return false;
}

/**
 * Discover top-level *.sql files only (never recurses into ssot/ or subdirectories).
 * 000_baseline.sql is never skipped by .baseline-cutoff and always sorts first.
 *
 * @return array{files: string[], skipped: string[]}
 */
function migrate_discover_files(string $dir): array
{
    if (!is_dir($dir)) {
        return ['files' => [], 'skipped' => []];
    }

    $rules = migrate_read_cutoff($dir);
    $baseline = null;
    $regular = [];
    $skipped = [];

    $items = scandir($dir);
    if ($items === false) {
        return ['files' => [], 'skipped' => []];
    }

    foreach ($items as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $entry;
        if (!is_file($path) || strtolower(pathinfo($entry, PATHINFO_EXTENSION)) !== 'sql') {
            continue;
        }
        if (strcasecmp($entry, MIGRATE_BASELINE_FILE) === 0) {
            $baseline = $entry;
            continue;
        }
        if (migrate_is_skipped_by_cutoff($entry, $rules)) {
            $skipped[] = $entry;
            continue;
        }
        $regular[] = $entry;
    }

    sort($regular, SORT_STRING);
    sort($skipped, SORT_STRING);
    $files = $baseline !== null ? array_merge([$baseline], $regular) : $regular;

    return ['files' => $files, 'skipped' => $skipped];
}

function migrate_checksum(string $sql): string
{
    // Normalize CRLF/CR to LF so Windows and Linux checkouts yield identical hashes.
    return hash('sha256', str_replace(["\r\n", "\r"], "\n", $sql));
}

function migrate_extract_version(string $filename): string
{
    if (preg_match('/^(\d+)_/', $filename, $m) === 1) {
        return $m[1];
    }
    return substr((string) pathinfo($filename, PATHINFO_FILENAME), 0, 64);
}

function migrate_has_executable_sql(string $stmt): bool
{
    $len = strlen($stmt);
    $i = 0;
    while ($i < $len) {
        $ch = $stmt[$i];
        $next = ($i + 1 < $len) ? $stmt[$i + 1] : '';
        if (ctype_space($ch)) {
            $i++;
            continue;
        }
        if (($ch === '-' && $next === '-') || $ch === '#') {
            while ($i < $len && $stmt[$i] !== "\n") {
                $i++;
            }
            continue;
        }
        if ($ch === '/' && $next === '*' && ($i + 2 >= $len || $stmt[$i + 2] !== '!')) {
            $i += 2;
            while ($i + 1 < $len && !($stmt[$i] === '*' && $stmt[$i + 1] === '/')) {
                $i++;
            }
            $i = min($len, $i + 2);
            continue;
        }
        return true;
    }
    return false;
}

/**
 * Split a MySQL script into statements, honoring quotes, comments, and DELIMITER directives.
 *
 * @return string[]
 */
function migrate_split_sql(string $sql): array
{
    $sql = str_replace(["\r\n", "\r"], "\n", migrate_strip_bom($sql));
    $len = strlen($sql);
    $delim = ';';
    $delimLen = 1;
    $buf = '';
    $stmts = [];
    $quote = '';
    $inLineComment = false;
    $inBlockComment = false;
    $atLineStart = true;
    $i = 0;

    while ($i < $len) {
        $ch = $sql[$i];
        $next = ($i + 1 < $len) ? $sql[$i + 1] : '';

        if ($inLineComment) {
            $buf .= $ch;
            if ($ch === "\n") {
                $inLineComment = false;
                $atLineStart = true;
            }
            $i++;
            continue;
        }

        if ($inBlockComment) {
            if ($ch === '*' && $next === '/') {
                $buf .= '*/';
                $inBlockComment = false;
                $i += 2;
                continue;
            }
            $buf .= $ch;
            if ($ch === "\n") {
                $atLineStart = true;
            }
            $i++;
            continue;
        }

        if ($quote !== '') {
            $buf .= $ch;
            if ($ch === '\\' && $quote !== '`' && $i + 1 < $len) {
                $buf .= $sql[$i + 1];
                $i += 2;
                continue;
            }
            if ($ch === $quote) {
                if ($next === $quote) {
                    $buf .= $next;
                    $i += 2;
                    continue;
                }
                $quote = '';
            }
            if ($ch === "\n") {
                $atLineStart = true;
            }
            $i++;
            continue;
        }

        if ($atLineStart && $ch !== ' ' && $ch !== "\t" && $ch !== "\n") {
            $eol = strpos($sql, "\n", $i);
            $lineEnd = ($eol === false) ? $len : $eol;
            $line = substr($sql, $i, $lineEnd - $i);
            if (preg_match('/^DELIMITER\s+(\S+)\s*$/i', $line, $m) === 1) {
                $trimmed = trim($buf);
                if ($trimmed !== '' && migrate_has_executable_sql($trimmed)) {
                    $stmts[] = $trimmed;
                }
                $buf = '';
                $delim = $m[1];
                $delimLen = strlen($delim);
                $i = ($eol === false) ? $len : $eol + 1;
                $atLineStart = true;
                continue;
            }
        }

        if ($delimLen > 0 && substr($sql, $i, $delimLen) === $delim) {
            $trimmed = trim($buf);
            if ($trimmed !== '' && migrate_has_executable_sql($trimmed)) {
                $stmts[] = $trimmed;
            }
            $buf = '';
            $i += $delimLen;
            $atLineStart = ($ch === "\n");
            continue;
        }

        if (($ch === '-' && $next === '-') || $ch === '#') {
            $inLineComment = true;
            $buf .= $ch;
            $atLineStart = false;
            $i++;
            continue;
        }

        if ($ch === '/' && $next === '*') {
            $inBlockComment = true;
            $buf .= '/*';
            $atLineStart = false;
            $i += 2;
            continue;
        }

        if ($ch === "'" || $ch === '"' || $ch === '`') {
            $quote = $ch;
            $buf .= $ch;
            $atLineStart = false;
            $i++;
            continue;
        }

        $buf .= $ch;
        if ($ch === "\n") {
            $atLineStart = true;
        } elseif ($ch !== ' ' && $ch !== "\t") {
            $atLineStart = false;
        }
        $i++;
    }

    $trimmed = trim($buf);
    if ($trimmed !== '' && migrate_has_executable_sql($trimmed)) {
        $stmts[] = $trimmed;
    }

    return $stmts;
}

function migrate_actor(): string
{
    $actor = migrate_env_value(['ACTS_MIGRATE_ACTOR', 'GITHUB_ACTOR', 'USER', 'USERNAME'], 'migrate.php');
    return substr($actor, 0, 128);
}

function migrate_connect_pdo(): PDO
{
    $host = migrate_env_value(['DB_HOST'], '127.0.0.1');
    $port = migrate_env_value(['DB_PORT'], '3306');
    $name = migrate_env_value(['DB_NAME', 'DB_DATABASE']);
    $user = migrate_env_value(['DB_USER', 'DB_USERNAME']);
    $pass = getenv('DB_PASS');
    if ($pass === false || $pass === '') {
        $alt = getenv('DB_PASSWORD');
        $pass = ($alt !== false) ? (string) $alt : '';
    }

    if ($name === '' || $user === '') {
        throw new RuntimeException('Missing DB_NAME/DB_DATABASE or DB_USER/DB_USERNAME in environment.');
    }

    $dsn = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";
    $pdo = new PDO($dsn, $user, (string) $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("SET time_zone = '+08:00'");
    return $pdo;
}

function migrate_ensure_table(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS schema_migrations (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            version VARCHAR(64) NOT NULL,
            filename VARCHAR(255) NOT NULL,
            checksum CHAR(64) NOT NULL,
            applied_at DATETIME NOT NULL,
            applied_by VARCHAR(128) NOT NULL,
            transaction_id VARCHAR(64) NOT NULL,
            UNIQUE KEY uniq_schema_migrations_filename (filename),
            KEY idx_schema_migrations_version (version)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    $stmt = $pdo->prepare(
        "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'schema_migrations'"
    );
    $stmt->execute();
    $existing = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $col) {
        $existing[strtolower((string) $col)] = true;
    }

    $required = [
        'version' => "VARCHAR(64) NOT NULL DEFAULT ''",
        'filename' => "VARCHAR(255) NOT NULL DEFAULT ''",
        'checksum' => "CHAR(64) NOT NULL DEFAULT ''",
        'applied_at' => 'DATETIME NULL',
        'applied_by' => "VARCHAR(128) NOT NULL DEFAULT 'migrate.php'",
        'transaction_id' => "VARCHAR(64) NOT NULL DEFAULT ''",
    ];
    foreach ($required as $col => $def) {
        if (!isset($existing[$col])) {
            $pdo->exec("ALTER TABLE schema_migrations ADD COLUMN `{$col}` {$def}");
        }
    }
}

/**
 * @return array{getApplied: callable, execSql: callable, recordApplied: callable}
 */
function migrate_make_pdo_store(PDO $pdo): array
{
    migrate_ensure_table($pdo);

    return [
        'getApplied' => static function () use ($pdo): array {
            $stmt = $pdo->prepare(
                'SELECT version, filename, checksum, applied_at, applied_by, transaction_id
                 FROM schema_migrations ORDER BY filename ASC'
            );
            $stmt->execute();
            $rows = [];
            foreach ($stmt->fetchAll() as $row) {
                $rows[(string) $row['filename']] = $row;
            }
            return $rows;
        },
        // MySQL DDL implicitly commits; use query() + drain rowsets so PREPARE/EXECUTE SELECT 1 never leaves unbuffered results (HY000/2014).
        'execSql' => static function (string $stmt) use ($pdo): void {
            $res = $pdo->query($stmt);
            if ($res instanceof PDOStatement) {
                do {
                    if ($res->columnCount() > 0) {
                        $res->fetchAll();
                    }
                } while ($res->nextRowset());
                $res->closeCursor();
            }
        },
        'recordApplied' => static function (array $row) use ($pdo): void {
            $stmt = $pdo->prepare(
                'INSERT INTO schema_migrations (version, filename, checksum, applied_at, applied_by, transaction_id)
                 VALUES (:version, :filename, :checksum, :applied_at, :applied_by, :transaction_id)'
            );
            $stmt->execute([
                ':version' => $row['version'],
                ':filename' => $row['filename'],
                ':checksum' => $row['checksum'],
                ':applied_at' => $row['applied_at'],
                ':applied_by' => $row['applied_by'],
                ':transaction_id' => $row['transaction_id'],
            ]);
        },
        'hasExistingTables' => static function () use ($pdo): bool {
            $stmt = $pdo->query(
                "SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME <> 'schema_migrations'"
            );
            return $stmt !== false && (int) $stmt->fetchColumn() > 0;
        },
    ];
}

/**
 * @param array{getApplied: callable, execSql: callable, recordApplied: callable} $store
 * @param array{status?: bool, markBaseline?: bool, dryRun?: bool} $opts
 */
function migrate_run(string $dir, array $store, array $opts = []): int
{
    if (!is_dir($dir)) {
        fwrite(STDERR, "ERROR: Migrations directory not found: {$dir}\n");
        return 1;
    }

    $discovered = migrate_discover_files($dir);
    $applied = ($store['getApplied'])();
    $checksums = [];
    $driftFound = false;

    foreach ($discovered['files'] as $filename) {
        $path = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $filename;
        $content = file_get_contents($path);
        if ($content === false) {
            fwrite(STDERR, "ERROR: Unable to read migration file: {$filename}\n");
            return 1;
        }
        $checksum = migrate_checksum($content);
        $checksums[$filename] = ['sql' => $content, 'checksum' => $checksum];

        if (isset($applied[$filename])) {
            $recorded = (string) ($applied[$filename]['checksum'] ?? '');
            if (!hash_equals($recorded, $checksum)) {
                fwrite(STDERR, "DRIFT ERROR: {$filename} checksum mismatch (recorded={$recorded}, disk={$checksum}).\n");
                $driftFound = true;
            }
        }
    }

    if ($driftFound) {
        return 1;
    }

    $pending = [];
    foreach ($discovered['files'] as $filename) {
        if (!isset($applied[$filename])) {
            $pending[] = $filename;
        }
    }

    $recordMeta = static function (string $filename, string $checksum): array {
        return [
            'version' => migrate_extract_version($filename),
            'filename' => $filename,
            'checksum' => $checksum,
            'applied_at' => date('Y-m-d H:i:s'),
            'applied_by' => migrate_actor(),
            'transaction_id' => bin2hex(random_bytes(16)),
        ];
    };

    if (!empty($opts['markBaseline'])) {
        if (!isset($checksums[MIGRATE_BASELINE_FILE])) {
            fwrite(STDERR, "ERROR: Missing " . MIGRATE_BASELINE_FILE . " in {$dir}\n");
            return 1;
        }
        if (isset($applied[MIGRATE_BASELINE_FILE])) {
            fwrite(STDOUT, "SKIP: " . MIGRATE_BASELINE_FILE . " already marked applied.\n");
            return 0;
        }
        ($store['recordApplied'])($recordMeta(MIGRATE_BASELINE_FILE, $checksums[MIGRATE_BASELINE_FILE]['checksum']));
        fwrite(STDOUT, "MARKED: " . MIGRATE_BASELINE_FILE . " recorded as baseline (no SQL executed).\n");
        return 0;
    }

    if (!empty($opts['status'])) {
        foreach ($discovered['files'] as $filename) {
            $state = isset($applied[$filename]) ? 'APPLIED' : 'PENDING';
            fwrite(STDOUT, "[{$state}] {$filename}\n");
        }
        fwrite(
            STDOUT,
            "Summary: " . (count($discovered['files']) - count($pending)) . " applied, "
            . count($pending) . " pending, " . count($discovered['skipped']) . " skipped by cutoff.\n"
        );
        return 0;
    }

    if (!empty($opts['dryRun'])) {
        foreach ($pending as $filename) {
            fwrite(STDOUT, "[WOULD APPLY] {$filename}\n");
        }
        fwrite(STDOUT, "Dry-run: " . count($pending) . " pending migration(s), 0 executed.\n");
        return 0;
    }

    if ($pending === []) {
        fwrite(STDOUT, "OK: 0 pending migrations (idempotent).\n");
        return 0;
    }

    // Never execute destructive DROP TABLE DDL from 000_baseline.sql on a populated database.
    if (
        in_array(MIGRATE_BASELINE_FILE, $pending, true)
        && isset($store['hasExistingTables'])
        && is_callable($store['hasExistingTables'])
        && ($store['hasExistingTables'])()
    ) {
        ($store['recordApplied'])($recordMeta(MIGRATE_BASELINE_FILE, $checksums[MIGRATE_BASELINE_FILE]['checksum']));
        $pending = array_values(array_filter($pending, static fn (string $f): bool => $f !== MIGRATE_BASELINE_FILE));
        fwrite(STDOUT, "AUTO-BASELINE: Existing database detected; marked " . MIGRATE_BASELINE_FILE . " applied (zero DROP TABLE DDL executed).\n");
    }

    foreach ($pending as $filename) {
        $stmts = migrate_split_sql($checksums[$filename]['sql']);
        foreach ($stmts as $stmt) {
            ($store['execSql'])($stmt);
        }
        ($store['recordApplied'])($recordMeta($filename, $checksums[$filename]['checksum']));
        fwrite(STDOUT, "[APPLIED] {$filename} (" . count($stmts) . " statement(s))\n");
    }

    fwrite(STDOUT, "OK: Applied " . count($pending) . " migration(s).\n");
    return 0;
}

function migrate_self_test(): int
{
    $passed = 0;
    $assert = static function (bool $cond, string $label) use (&$passed): void {
        if (!$cond) {
            fwrite(STDERR, "FAIL: {$label}\n");
            exit(1);
        }
        $passed++;
    };

    $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'acts_migrate_test_' . bin2hex(random_bytes(4));
    $migDir = $tmp . DIRECTORY_SEPARATOR . 'migrations';
    $ssotDir = $migDir . DIRECTORY_SEPARATOR . 'ssot';
    mkdir($ssotDir, 0777, true);

    $origEnvFile = getenv('ACTS_ENV_FILE');
    $origSentinel = getenv('MIGRATE_TEST_SENTINEL');
    $origExisting = getenv('MIGRATE_TEST_EXISTING');

    try {
        // 1. Env loader precedence: process env > ACTS_ENV_FILE > local .env; strips BOM & quotes.
        file_put_contents($tmp . DIRECTORY_SEPARATOR . '.env', "MIGRATE_TEST_SENTINEL=\"local\"\nMIGRATE_TEST_EXISTING='from_local'\n");
        $extEnv = $tmp . DIRECTORY_SEPARATOR . 'ext.env';
        file_put_contents($extEnv, "\xEF\xBB\xBFMIGRATE_TEST_SENTINEL='external'\nMIGRATE_TEST_EXISTING='from_ext'\n");
        putenv("ACTS_ENV_FILE={$extEnv}");
        putenv('MIGRATE_TEST_SENTINEL');
        putenv('MIGRATE_TEST_EXISTING=process_wins');
        $loaded = migrate_load_env($tmp);
        $assert($loaded === $extEnv, 'Prefers ACTS_ENV_FILE over local .env');
        $assert(getenv('MIGRATE_TEST_SENTINEL') === 'external', 'Strips BOM and quotes from env file');
        $assert(getenv('MIGRATE_TEST_EXISTING') === 'process_wins', 'Does not overwrite existing process env');

        // 2. SQL splitter: comments, strings, DELIMITER //.
        $complexSql = "\xEF\xBB\xBF-- leading comment\n"
            . "INSERT INTO t (msg) VALUES ('a; b');\n"
            . "DELIMITER //\n"
            . "CREATE PROCEDURE p() BEGIN SELECT 1; SELECT 2; END//\n"
            . "DELIMITER ;\n"
            . "SELECT 3;\n";
        $parts = migrate_split_sql($complexSql);
        $assert(count($parts) === 3, 'Splits SQL respecting quotes, comments, and DELIMITER');
        $assert(str_contains($parts[1], 'SELECT 1; SELECT 2;'), 'Keeps semicolons inside DELIMITER block');

        // 3. Single-line legacy .baseline-cutoff.
        file_put_contents($migDir . DIRECTORY_SEPARATOR . '000_baseline.sql', 'CREATE TABLE base (id INT);');
        file_put_contents($migDir . DIRECTORY_SEPARATOR . '002_legacy.sql', 'CREATE TABLE l1 (id INT);');
        file_put_contents($migDir . DIRECTORY_SEPARATOR . '010_legacy.sql', 'CREATE TABLE l2 (id INT);');
        file_put_contents($migDir . DIRECTORY_SEPARATOR . '177_add.sql', "CREATE TABLE added (id INT);\n");
        file_put_contents($ssotDir . DIRECTORY_SEPARATOR . '999_ignored.sql', 'DROP TABLE never_run;');
        file_put_contents($migDir . DIRECTORY_SEPARATOR . '.baseline-cutoff', "010_legacy.sql\n");
        $single = migrate_discover_files($migDir);
        $assert($single['files'] === ['000_baseline.sql', '177_add.sql'], 'Single-line cutoff skips <= entry and keeps baseline first');
        $assert($single['skipped'] === ['002_legacy.sql', '010_legacy.sql'], 'Single-line cutoff reports skipped files');

        // 4. Multi-entry .baseline-cutoff (with BOM + non-numeric legacy files) + ssot/ ignore.
        file_put_contents($migDir . DIRECTORY_SEPARATOR . '20260721_epic_integration.sql', 'SELECT 1;');
        file_put_contents($migDir . DIRECTORY_SEPARATOR . 'import_scrum_426_429_combined.sql', 'SELECT 1;');
        file_put_contents(
            $migDir . DIRECTORY_SEPARATOR . '.baseline-cutoff',
            "\xEF\xBB\xBF# Legacy files\n002_legacy.sql\n010_legacy.sql\n20260721_epic_integration.sql\nimport_scrum_426_429_combined.sql\n"
        );
        $multi = migrate_discover_files($migDir);
        $assert($multi['files'] === ['000_baseline.sql', '177_add.sql'], 'Multi-entry cutoff skips exact legacy files and ignores ssot/');
        $assert(count($multi['skipped']) === 4, 'Multi-entry cutoff skips all 4 listed files');

        // In-memory store factory.
        $makeStore = static function (): array {
            $applied = [];
            $executed = [];
            $store = [
                'getApplied' => static function () use (&$applied): array {
                    return $applied;
                },
                'execSql' => static function (string $sql) use (&$executed): void {
                    $executed[] = $sql;
                },
                'recordApplied' => static function (array $row) use (&$applied): void {
                    $applied[$row['filename']] = $row;
                },
            ];
            return ['store' => $store, 'applied' => &$applied, 'executed' => &$executed];
        };

        // 5. Fresh apply records all 6 columns.
        $s1 = $makeStore();
        $rc = migrate_run($migDir, $s1['store']);
        $assert($rc === 0, 'Fresh apply returns 0');
        $assert(count($s1['executed']) === 2, 'Fresh apply executes baseline and 177_add.sql');
        $row = $s1['applied']['177_add.sql'] ?? [];
        foreach (['version', 'filename', 'checksum', 'applied_at', 'applied_by', 'transaction_id'] as $col) {
            $assert(isset($row[$col]) && $row[$col] !== '', "Records schema_migrations.{$col}");
        }
        $assert($row['version'] === '177', 'Extracts numeric version prefix');
        $assert(strlen($row['checksum']) === 64, 'Stores 64-char SHA-256 checksum');

        // 6. Idempotent re-run executes 0 statements.
        $beforeCount = count($s1['executed']);
        $assert(migrate_run($migDir, $s1['store']) === 0, 'Idempotent re-run returns 0');
        $assert(count($s1['executed']) === $beforeCount, 'Idempotent re-run executes 0 statements');

        // 7. --status & --dry-run execute 0 statements.
        $s2 = $makeStore();
        $assert(migrate_run($migDir, $s2['store'], ['status' => true]) === 0 && $s2['executed'] === [], '--status executes 0 SQL');
        $assert(migrate_run($migDir, $s2['store'], ['dryRun' => true]) === 0 && $s2['executed'] === [], '--dry-run executes 0 SQL');

        // 8. --mark-baseline records 000_baseline.sql without executing its SQL, then apply runs only 177_add.sql.
        $assert(migrate_run($migDir, $s2['store'], ['markBaseline' => true]) === 0, '--mark-baseline returns 0');
        $assert($s2['executed'] === [] && isset($s2['applied']['000_baseline.sql']), '--mark-baseline skips baseline SQL');
        $assert(migrate_run($migDir, $s2['store']) === 0 && count($s2['executed']) === 1, 'Post-baseline apply runs only 177_add.sql');
        $assert(str_contains($s2['executed'][0], 'added'), 'Post-baseline executed statement is from 177_add.sql');

        // 9. SHA-256 drift detection returns exit 1 with 0 statements executed.
        file_put_contents($migDir . DIRECTORY_SEPARATOR . '177_add.sql', "CREATE TABLE added (id INT, x INT);\n");
        $s1['executed'] = [];
        $assert(migrate_run($migDir, $s1['store']) === 1, 'Checksum drift exits 1');
        $assert($s1['executed'] === [], 'Checksum drift executes 0 statements');
        $assert(migrate_run($migDir, $s1['store'], ['status' => true]) === 1, '--status also exits 1 on drift');
    } finally {
        $origEnvFile === false ? putenv('ACTS_ENV_FILE') : putenv("ACTS_ENV_FILE={$origEnvFile}");
        $origSentinel === false ? putenv('MIGRATE_TEST_SENTINEL') : putenv("MIGRATE_TEST_SENTINEL={$origSentinel}");
        $origExisting === false ? putenv('MIGRATE_TEST_EXISTING') : putenv("MIGRATE_TEST_EXISTING={$origExisting}");

        foreach (glob($ssotDir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($ssotDir);
        foreach (glob($migDir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
            @unlink($f);
        }
        @unlink($migDir . DIRECTORY_SEPARATOR . '.baseline-cutoff');
        @rmdir($migDir);
        @unlink($tmp . DIRECTORY_SEPARATOR . '.env');
        @unlink($tmp . DIRECTORY_SEPARATOR . 'ext.env');
        @rmdir($tmp);
    }

    fwrite(STDOUT, "PASS: {$passed} migrate.php self-test assertions passed.\n");
    return 0;
}

$migrateIsCli = in_array(PHP_SAPI, ['cli', 'phpdbg'], true)
    || (PHP_SAPI === 'cgi-fcgi' && empty($_SERVER['REQUEST_METHOD']));
$migrateEntry = realpath((string) ($argv[0] ?? $_SERVER['SCRIPT_FILENAME'] ?? ''));
if ($migrateIsCli && $migrateEntry !== false && $migrateEntry === realpath(__FILE__)) {
    $opts = ['status' => false, 'markBaseline' => false, 'dryRun' => false, 'selfTest' => false];
    $dir = null;
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--status') {
            $opts['status'] = true;
        } elseif ($arg === '--mark-baseline') {
            $opts['markBaseline'] = true;
        } elseif ($arg === '--dry-run') {
            $opts['dryRun'] = true;
        } elseif ($arg === '--self-test') {
            $opts['selfTest'] = true;
        } elseif (str_starts_with($arg, '--dir=')) {
            $dir = substr($arg, 6);
        } else {
            fwrite(STDERR, "ERROR: Unknown flag: {$arg}\n");
            exit(1);
        }
    }

    if ($opts['selfTest']) {
        exit(migrate_self_test());
    }

    $repoRoot = dirname(__DIR__);
    migrate_load_env($repoRoot);
    $migrationsDir = $dir !== null && $dir !== ''
        ? $dir
        : $repoRoot . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations';

    try {
        $pdo = migrate_connect_pdo();
        $store = migrate_make_pdo_store($pdo);
        exit(migrate_run($migrationsDir, $store, $opts));
    } catch (Throwable $e) {
        fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
        exit(1);
    }
}
