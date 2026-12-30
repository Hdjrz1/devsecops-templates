#!/usr/bin/env php
<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Manila');

/**
 * Zero-dependency SQL Safety Lint for ACTS migration directories.
 * Blocks unapproved DROP TABLE, DROP COLUMN, TRUNCATE, or unguarded DELETE FROM
 * unless `-- allow-destructive` is present, skipping 000_baseline.sql and files <= .baseline-cutoff.
 */

function sql_lint_strip_comments_and_strings(string $sql): string
{
    $out = '';
    $len = strlen($sql);
    $i = 0;
    while ($i < $len) {
        $ch = $sql[$i];
        $next = ($i + 1 < $len) ? $sql[$i + 1] : '';

        // Single-quoted SQL string literal (replace body to avoid false positives on keywords or ';')
        if ($ch === "'") {
            $out .= "''";
            $i++;
            while ($i < $len) {
                if ($sql[$i] === '\\' && $i + 1 < $len) {
                    $i += 2;
                    continue;
                }
                if ($sql[$i] === "'") {
                    if ($i + 1 < $len && $sql[$i + 1] === "'") {
                        $i += 2;
                        continue;
                    }
                    $i++;
                    break;
                }
                $i++;
            }
            continue;
        }

        // Line comments: -- ... or # ...
        if (($ch === '-' && $next === '-') || $ch === '#') {
            while ($i < $len && $sql[$i] !== "\n") {
                $i++;
            }
            $out .= ' ';
            continue;
        }

        // Block comments: /* ... */
        if ($ch === '/' && $next === '*') {
            $i += 2;
            while ($i + 1 < $len && !($sql[$i] === '*' && $sql[$i + 1] === '/')) {
                $i++;
            }
            $i = min($len, $i + 2);
            $out .= ' ';
            continue;
        }

        $out .= $ch;
        $i++;
    }
    return $out;
}

/**
 * @return string[] List of violation messages for a single SQL file's content.
 */
function sql_lint_check_content(string $sql): array
{
    if (preg_match('/--\s*allow-destructive\b/i', $sql) === 1) {
        return [];
    }

    $cleaned = sql_lint_strip_comments_and_strings($sql);
    $statements = explode(';', $cleaned);
    $violations = [];

    foreach ($statements as $stmt) {
        $stmt = trim($stmt);
        if ($stmt === '') {
            continue;
        }
        if (preg_match('/\bDROP\s+(?:TEMPORARY\s+)?TABLE\b/i', $stmt) === 1) {
            $violations[] = 'Unapproved DROP TABLE (add `-- allow-destructive` if intentional)';
        }
        if (preg_match('/\bDROP\s+COLUMN\b/i', $stmt) === 1) {
            $violations[] = 'Unapproved DROP COLUMN (add `-- allow-destructive` if intentional)';
        }
        if (preg_match('/\bTRUNCATE\b/i', $stmt) === 1) {
            $violations[] = 'Unapproved TRUNCATE (add `-- allow-destructive` if intentional)';
        }
        if (preg_match('/\bDELETE\b[\s\S]*?\bFROM\b/i', $stmt) === 1 && preg_match('/\bWHERE\b/i', $stmt) !== 1) {
            $violations[] = 'Unguarded DELETE FROM without WHERE (add WHERE or `-- allow-destructive`)';
        }
    }

    return array_values(array_unique($violations));
}

function sql_lint_read_cutoff(string $dir): ?string
{
    $cutoffFile = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . '.baseline-cutoff';
    if (!is_file($cutoffFile)) {
        return null;
    }
    $lines = file($cutoffFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return null;
    }
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed !== '' && !str_starts_with($trimmed, '#')) {
            return $trimmed;
        }
    }
    return null;
}

/**
 * @return array{checked: int, skipped: int, violations: array<string, string[]>}
 */
function sql_lint_directory(string $dir): array
{
    if (!is_dir($dir)) {
        return ['checked' => 0, 'skipped' => 0, 'violations' => []];
    }

    $rootCutoff = sql_lint_read_cutoff($dir);
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
    );

    $files = [];
    foreach ($iterator as $fileInfo) {
        if ($fileInfo->isFile() && strtolower($fileInfo->getExtension()) === 'sql') {
            $files[] = $fileInfo->getPathname();
        }
    }
    sort($files, SORT_STRING);

    $checked = 0;
    $skipped = 0;
    $violations = [];
    $normRoot = rtrim(str_replace('\\', '/', realpath($dir) ?: $dir), '/');

    foreach ($files as $path) {
        $base = basename($path);
        $parentCutoff = sql_lint_read_cutoff(dirname($path)) ?? $rootCutoff;

        if (strtolower($base) === '000_baseline.sql') {
            $skipped++;
            continue;
        }
        if ($parentCutoff !== null && strcmp($base, $parentCutoff) <= 0) {
            $skipped++;
            continue;
        }

        $checked++;
        $content = file_get_contents($path);
        if ($content === false) {
            $violations[$path] = ['Unable to read SQL file'];
            continue;
        }

        $issues = sql_lint_check_content($content);
        if ($issues !== []) {
            $normPath = str_replace('\\', '/', realpath($path) ?: $path);
            $rel = str_starts_with($normPath, $normRoot . '/')
                ? substr($normPath, strlen($normRoot) + 1)
                : $base;
            $violations[$rel] = $issues;
        }
    }

    return ['checked' => $checked, 'skipped' => $skipped, 'violations' => $violations];
}

function sql_lint_self_test(): int
{
    $passed = 0;
    $assert = static function (bool $cond, string $label) use (&$passed): void {
        if (!$cond) {
            fwrite(STDERR, "FAIL: {$label}\n");
            exit(1);
        }
        $passed++;
    };

    $assert(sql_lint_check_content('DROP TABLE users;') !== [], 'Blocks DROP TABLE');
    $assert(sql_lint_check_content('ALTER TABLE users DROP COLUMN legacy_col;') !== [], 'Blocks DROP COLUMN');
    $assert(sql_lint_check_content('TRUNCATE TABLE audit_logs;') !== [], 'Blocks TRUNCATE');
    $assert(sql_lint_check_content('DELETE FROM temp_tokens;') !== [], 'Blocks unguarded DELETE FROM');
    $assert(sql_lint_check_content('DELETE FROM temp_tokens WHERE expired = 1;') === [], 'Allows guarded DELETE FROM ... WHERE');
    $assert(sql_lint_check_content("-- allow-destructive\nDROP TABLE legacy_tmp;") === [], 'Allows -- allow-destructive override');
    $assert(sql_lint_check_content("INSERT INTO logs (msg) VALUES ('DROP TABLE fake; TRUNCATE fake');") === [], 'Ignores destructive keywords inside SQL strings');

    $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sql_lint_test_' . bin2hex(random_bytes(4));
    mkdir($tmp, 0777, true);
    try {
        file_put_contents($tmp . DIRECTORY_SEPARATOR . '000_baseline.sql', 'DROP TABLE old_base;');
        file_put_contents($tmp . DIRECTORY_SEPARATOR . '.baseline-cutoff', "010_legacy.sql\n");
        file_put_contents($tmp . DIRECTORY_SEPARATOR . '005_old.sql', 'TRUNCATE TABLE legacy;');
        file_put_contents($tmp . DIRECTORY_SEPARATOR . '010_legacy.sql', 'DELETE FROM legacy;');
        file_put_contents($tmp . DIRECTORY_SEPARATOR . '011_safe.sql', 'ALTER TABLE users ADD COLUMN nick VARCHAR(50);');
        file_put_contents($tmp . DIRECTORY_SEPARATOR . '012_bad.sql', 'DROP COLUMN_OK; ALTER TABLE users DROP COLUMN x;');

        $res = sql_lint_directory($tmp);
        $assert($res['skipped'] === 3, 'Skips 000_baseline.sql and files <= .baseline-cutoff');
        $assert($res['checked'] === 2, 'Checks only files after .baseline-cutoff');
        $assert(array_keys($res['violations']) === ['012_bad.sql'], 'Flags only 012_bad.sql');

        $missing = sql_lint_directory($tmp . DIRECTORY_SEPARATOR . 'does_not_exist');
        $assert($missing['checked'] === 0 && $missing['violations'] === [], 'Missing directory passes cleanly');
    } finally {
        foreach (glob($tmp . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
            @unlink($f);
        }
        @unlink($tmp . DIRECTORY_SEPARATOR . '.baseline-cutoff');
        @rmdir($tmp);
    }

    fwrite(STDOUT, "PASS: {$passed} sql_safety_lint self-test assertions passed.\n");
    return 0;
}

if (PHP_SAPI === 'cli' && realpath($argv[0] ?? '') === __FILE__) {
    $arg = $argv[1] ?? 'database/migrations';
    if ($arg === '--self-test') {
        exit(sql_lint_self_test());
    }
    if (!is_dir($arg)) {
        fwrite(STDOUT, "SKIP: Migrations directory not found ({$arg}).\n");
        exit(0);
    }
    $result = sql_lint_directory($arg);
    if ($result['violations'] !== []) {
        foreach ($result['violations'] as $file => $issues) {
            foreach ($issues as $issue) {
                fwrite(STDERR, "FAIL: {$file} — {$issue}\n");
            }
        }
        exit(1);
    }
    fwrite(STDOUT, "PASS: SQL safety lint checked {$result['checked']} file(s), skipped {$result['skipped']}.\n");
    exit(0);
}
