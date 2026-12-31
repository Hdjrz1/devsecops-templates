<?php
declare(strict_types=1);

/**
 * Modular Token-Guarded dev/tst Release Diagnostic Probe (SCRUM-764).
 *
 * Included by portal /api/health.php endpoints. Returns the base SCRUM-516
 * zero-leak payload unchanged on prod or whenever X-Regression-Probe-Token
 * fails constant-time hash_equals() verification.
 *
 * CLI self-test:
 *   php templates/api/health_probe_ext.php --self-test
 */

/**
 * @param array<string, mixed> $baseReport
 * @param array<string, mixed> $opts
 * @return array<string, mixed>
 */
function health_probe_ext_augment(array $baseReport, array $opts = []): array
{
    $shortEnv = strtolower(trim((string) ($opts['short_env'] ?? getenv('ACTS_SHORT_ENV') ?: ($_ENV['ACTS_SHORT_ENV'] ?? ''))));
    if ($shortEnv === 'prod' || !in_array($shortEnv, ['dev', 'tst'], true)) {
        return $baseReport;
    }

    $expected = (string) ($opts['expected_token'] ?? getenv('REGRESSION_PROBE_TOKEN') ?: ($_ENV['REGRESSION_PROBE_TOKEN'] ?? ''));
    $provided = (string) ($opts['provided_token'] ?? ($_SERVER['HTTP_X_REGRESSION_PROBE_TOKEN'] ?? ''));
    if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
        return $baseReport;
    }

    $appRoot = rtrim((string) ($opts['app_root'] ?? dirname(__DIR__)), "\\/");
    $metaPath = $appRoot . '/release-meta.json';
    $gitSha = null;
    $metaEnv = $shortEnv;
    if (is_file($metaPath) && is_readable($metaPath)) {
        $meta = json_decode((string) file_get_contents($metaPath), true);
        if (is_array($meta)) {
            $gitSha = is_string($meta['git_sha'] ?? null) ? $meta['git_sha'] : null;
            if (is_string($meta['short_env'] ?? null) && $meta['short_env'] !== '') {
                $metaEnv = strtolower($meta['short_env']);
            }
        }
    }

    $diag = [
        'git_sha' => $gitSha,
        'short_env' => $metaEnv,
        'notification_whitelist_active' => health_probe_ext_whitelist_active($opts),
        'recent_error_count' => health_probe_ext_recent_errors($opts),
    ];

    if (array_key_exists('schema_migrations_head', $opts) || array_key_exists('pending_migrations_count', $opts) || ($opts['pdo'] ?? null) instanceof PDO) {
        $mig = health_probe_ext_migrations($opts, $appRoot);
        $diag['schema_migrations_head'] = $mig['head'];
        $diag['pending_migrations_count'] = $mig['pending'];
    }

    return array_merge($baseReport, $diag);
}

/**
 * @param array<string, mixed> $opts
 */
function health_probe_ext_whitelist_active(array $opts): bool
{
    if (array_key_exists('notification_whitelist_active', $opts)) {
        return (bool) $opts['notification_whitelist_active'];
    }
    $sms = trim((string) (getenv('SMS_WHITELIST') ?: ($_ENV['SMS_WHITELIST'] ?? '')));
    $smtp = trim((string) (getenv('SMTP_QA_WHITELIST') ?: ($_ENV['SMTP_QA_WHITELIST'] ?? '')));
    if ($sms !== '' && $smtp !== '') {
        return true;
    }
    $flag = getenv('ACTS_NONPROD_WHITELIST_ACTIVE') ?: ($_ENV['ACTS_NONPROD_WHITELIST_ACTIVE'] ?? '');
    return filter_var($flag, FILTER_VALIDATE_BOOLEAN);
}

/**
 * @param array<string, mixed> $opts
 */
function health_probe_ext_recent_errors(array $opts): int
{
    if (array_key_exists('recent_error_count', $opts)) {
        return max(0, (int) $opts['recent_error_count']);
    }
    $logPath = (string) ($opts['error_log_path'] ?? '');
    if ($logPath === '' || !is_file($logPath) || !is_readable($logPath)) {
        return 0;
    }
    $lines = @file($logPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    return is_array($lines) ? count(array_slice($lines, -50)) : 0;
}

/**
 * @param array<string, mixed> $opts
 * @return array{head: ?string, pending: int}
 */
function health_probe_ext_migrations(array $opts, string $appRoot): array
{
    if (array_key_exists('schema_migrations_head', $opts) || array_key_exists('pending_migrations_count', $opts)) {
        return [
            'head' => is_string($opts['schema_migrations_head'] ?? null) ? $opts['schema_migrations_head'] : null,
            'pending' => max(0, (int) ($opts['pending_migrations_count'] ?? 0)),
        ];
    }

    $pdo = $opts['pdo'] ?? null;
    if (!$pdo instanceof PDO) {
        return ['head' => null, 'pending' => 0];
    }

    try {
        $headStmt = $pdo->query('SELECT version FROM schema_migrations ORDER BY applied_at DESC, version DESC LIMIT 1');
        $head = $headStmt ? $headStmt->fetchColumn() : null;
        $appliedStmt = $pdo->query('SELECT COUNT(*) FROM schema_migrations');
        $appliedCount = $appliedStmt ? (int) $appliedStmt->fetchColumn() : 0;
        $migDir = (string) ($opts['migrations_dir'] ?? ($appRoot . '/migrations'));
        $sqlFiles = is_dir($migDir) ? (glob(rtrim($migDir, "\\/") . '/*.sql') ?: []) : [];
        $cutoffPath = rtrim($migDir, "\\/") . '/.baseline-cutoff';
        $cutoff = [];
        if (is_file($cutoffPath) && is_readable($cutoffPath)) {
            foreach (file($cutoffPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $line = trim($line);
                if ($line !== '' && !str_starts_with($line, '#')) {
                    $cutoff[$line] = true;
                }
            }
        }
        $eligible = array_filter($sqlFiles, static fn (string $f): bool => !isset($cutoff[basename($f)]));
        return [
            'head' => is_string($head) && $head !== '' ? $head : null,
            'pending' => max(0, count($eligible) - $appliedCount),
        ];
    } catch (Throwable) {
        return ['head' => null, 'pending' => -1];
    }
}

function health_probe_ext_self_test(): int
{
    $base = ['ok' => true, 'phpVersionId' => PHP_VERSION_ID];
    $tmpDir = sys_get_temp_dir() . '/acts-probe-test-' . bin2hex(random_bytes(4));
    mkdir($tmpDir, 0755, true);
    file_put_contents($tmpDir . '/release-meta.json', json_encode([
        'git_sha' => 'abc1234def5678',
        'short_env' => 'tst',
        'deployed_at_utc' => '2026-12-31T10:00:00Z',
        'github_run_id' => '999',
    ]));

    $assert = static function (bool $cond, string $msg) use ($tmpDir): void {
        if (!$cond) {
            @unlink($tmpDir . '/release-meta.json');
            @rmdir($tmpDir);
            fwrite(STDERR, "FAIL: {$msg}\n");
            exit(1);
        }
    };

    $prod = health_probe_ext_augment($base, [
        'short_env' => 'prod',
        'expected_token' => 'tok-123',
        'provided_token' => 'tok-123',
        'app_root' => $tmpDir,
    ]);
    $assert($prod === $base, 'prod must return zero-leak base payload even with valid token');

    $noTok = health_probe_ext_augment($base, [
        'short_env' => 'tst',
        'expected_token' => 'tok-123',
        'provided_token' => '',
        'app_root' => $tmpDir,
    ]);
    $assert($noTok === $base, 'missing token on tst must return zero-leak base payload');

    $badTok = health_probe_ext_augment($base, [
        'short_env' => 'dev',
        'expected_token' => 'tok-123',
        'provided_token' => 'wrong',
        'app_root' => $tmpDir,
    ]);
    $assert($badTok === $base, 'invalid token on dev must return zero-leak base payload');

    $valid = health_probe_ext_augment($base, [
        'short_env' => 'tst',
        'expected_token' => 'tok-123',
        'provided_token' => 'tok-123',
        'app_root' => $tmpDir,
        'schema_migrations_head' => '001_init.sql',
        'pending_migrations_count' => 0,
        'notification_whitelist_active' => true,
        'recent_error_count' => 2,
    ]);
    $assert(($valid['git_sha'] ?? '') === 'abc1234def5678', 'valid tst probe returns git_sha');
    $assert(($valid['short_env'] ?? '') === 'tst', 'valid tst probe returns short_env');
    $assert(($valid['schema_migrations_head'] ?? '') === '001_init.sql', 'valid tst probe returns schema_migrations_head');
    $assert(($valid['pending_migrations_count'] ?? -1) === 0, 'valid tst probe returns pending_migrations_count');
    $assert(($valid['notification_whitelist_active'] ?? false) === true, 'valid tst probe returns notification_whitelist_active');
    $assert(($valid['recent_error_count'] ?? -1) === 2, 'valid tst probe returns recent_error_count');

    @unlink($tmpDir . '/release-meta.json');
    @rmdir($tmpDir);
    fwrite(STDOUT, "PASS: health_probe_ext.php self-test passed (prod suppression + hash_equals token guard + diagnostics).\n");
    return 0;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if (in_array('--self-test', $argv, true)) {
        exit(health_probe_ext_self_test());
    }
    fwrite(STDERR, "Usage: php templates/api/health_probe_ext.php --self-test\n");
    exit(1);
}
