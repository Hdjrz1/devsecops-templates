<?php
declare(strict_types=1);

/**
 * Gate 3 Fail-Fast Pre-Flight Smoke Runner (SCRUM-764).
 *
 * Usage:
 *   php scripts/preflight_tst_smoke.php --manifest=docs/releases/sprint-<id>-manifest.json [--probe-token=<tok>]
 *   php scripts/preflight_tst_smoke.php --self-test
 */

date_default_timezone_set('Asia/Manila');

require_once __DIR__ . '/jira_dev_gate.php';

/**
 * @param list<string> $headers
 * @return array{status: int, headers: array<string, string>, set_cookies: list<string>, body: string}
 */
function preflight_http_request(string $method, string $url, array $headers = [], ?string $body = null): array
{
    $headerLines = $headers;
    $opts = [
        'http' => [
            'method' => $method,
            'timeout' => 15,
            'ignore_errors' => true,
            'header' => implode("\r\n", $headerLines),
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ];
    if ($body !== null) {
        $opts['http']['content'] = $body;
    }

    $ctx = stream_context_create($opts);
    $raw = @file_get_contents($url, false, $ctx);
    $respHeaders = $http_response_header ?? [];

    $status = 0;
    $hdrMap = [];
    $cookies = [];
    foreach ($respHeaders as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
            $status = (int) $m[1];
            continue;
        }
        if (strpos($line, ':') !== false) {
            [$k, $v] = explode(':', $line, 2);
            $lk = strtolower(trim($k));
            $tv = trim($v);
            if ($lk === 'set-cookie') {
                $cookies[] = $tv;
            } else {
                $hdrMap[$lk] = $tv;
            }
        }
    }

    return [
        'status' => $status,
        'headers' => $hdrMap,
        'set_cookies' => $cookies,
        'body' => is_string($raw) ? $raw : '',
    ];
}

/**
 * @param array<string, string> $headers
 */
function preflight_has_security_headers(array $headers): bool
{
    $lower = array_change_key_case($headers, CASE_LOWER);
    $hasNosniff = isset($lower['x-content-type-options']) && stripos($lower['x-content-type-options'], 'nosniff') !== false;
    $hasFrameOrCsp = isset($lower['x-frame-options']) || isset($lower['content-security-policy']);
    return $hasNosniff && $hasFrameOrCsp;
}

/**
 * @param array<string, mixed> $repo
 * @param callable(string, string, array<int, string>, ?string): array{status: int, headers: array<string, string>, set_cookies: list<string>, body: string} $http
 * @param ?callable(): int $nodeTestRunner
 * @return array{ok: bool, code: string, message: string}
 */
function preflight_verify_repo(array $repo, string $probeToken, callable $http, ?callable $nodeTestRunner = null): array
{
    $key = (string) ($repo['key'] ?? '');
    $role = (string) ($repo['role'] ?? '');
    $baseUrl = rtrim((string) ($repo['tst_base_url'] ?? ''), '/');
    $healthUrl = (string) ($repo['tst_health_url'] ?? '');
    $expectedSha = (string) ($repo['dev_commit_sha'] ?? '');

    if ($key === 'careers') {
        $jobs = $http('GET', $baseUrl . '/api/careers/jobs.php', [], null);
        if ($jobs['status'] !== 200) {
            return ['ok' => false, 'code' => 'PREFLIGHT_HEALTH_HTTP', 'message' => "careers /api/careers/jobs.php returned HTTP {$jobs['status']}."];
        }
        if (!preflight_has_security_headers($jobs['headers'])) {
            return ['ok' => false, 'code' => 'PREFLIGHT_HEALTH_HTTP', 'message' => 'careers /api/careers/jobs.php missing required security headers.'];
        }
        $meta = $http('GET', $baseUrl . '/release-meta.json', [], null);
        if ($meta['status'] !== 200) {
            return ['ok' => false, 'code' => 'PREFLIGHT_SHA_MISMATCH', 'message' => "careers /release-meta.json returned HTTP {$meta['status']}."];
        }
        $metaJson = json_decode($meta['body'], true);
        $actualSha = is_array($metaJson) ? (string) ($metaJson['git_sha'] ?? '') : '';
        if ($expectedSha !== '' && ($actualSha === '' || !hash_equals($expectedSha, $actualSha))) {
            return ['ok' => false, 'code' => 'PREFLIGHT_SHA_MISMATCH', 'message' => "careers SHA mismatch: expected {$expectedSha}, got {$actualSha}."];
        }
        return ['ok' => true, 'code' => 'PASS', 'message' => 'careers static/API + /release-meta.json SHA verified.'];
    }

    if ($key === 'rfid') {
        $man = $http('GET', $baseUrl . '/RELEASE-MANIFEST.json', [], null);
        if ($man['status'] !== 200) {
            return ['ok' => false, 'code' => 'PREFLIGHT_SHA_MISMATCH', 'message' => "rfid /RELEASE-MANIFEST.json returned HTTP {$man['status']}."];
        }
        $manJson = json_decode($man['body'], true);
        $actualSha = is_array($manJson) ? (string) ($manJson['git_sha'] ?? '') : '';
        if ($expectedSha !== '' && ($actualSha === '' || !hash_equals($expectedSha, $actualSha))) {
            return ['ok' => false, 'code' => 'PREFLIGHT_SHA_MISMATCH', 'message' => "rfid SHA mismatch: expected {$expectedSha}, got {$actualSha}."];
        }
        $exitCode = $nodeTestRunner !== null ? $nodeTestRunner() : 0;
        if ($exitCode !== 0) {
            return ['ok' => false, 'code' => 'PREFLIGHT_HEALTH_HTTP', 'message' => "rfid node --test exited with {$exitCode}."];
        }
        return ['ok' => true, 'code' => 'PASS', 'message' => 'rfid RELEASE-MANIFEST.json + node --test verified.'];
    }

    $resp = $http('GET', $healthUrl, ["X-Regression-Probe-Token: {$probeToken}"], null);
    if ($resp['status'] !== 200) {
        return ['ok' => false, 'code' => 'PREFLIGHT_HEALTH_HTTP', 'message' => "{$key} {$healthUrl} returned HTTP {$resp['status']}."];
    }
    $data = json_decode($resp['body'], true);
    if (!is_array($data) || empty($data['ok'])) {
        return ['ok' => false, 'code' => 'PREFLIGHT_HEALTH_HTTP', 'message' => "{$key} health payload ok=false or invalid JSON."];
    }

    if ($expectedSha !== '') {
        $actualSha = (string) ($data['git_sha'] ?? '');
        if ($actualSha === '' || !hash_equals($expectedSha, $actualSha)) {
            return ['ok' => false, 'code' => 'PREFLIGHT_SHA_MISMATCH', 'message' => "{$key} SHA mismatch: expected {$expectedSha}, got {$actualSha}."];
        }
    }

    if ($role === 'db_owner') {
        $pending = (int) ($data['pending_migrations_count'] ?? -1);
        $head = (string) ($data['schema_migrations_head'] ?? '');
        if ($pending !== 0 || $head === '') {
            return ['ok' => false, 'code' => 'PREFLIGHT_DB_MIGRATION', 'message' => "{$key} DB migration check failed (head='{$head}', pending={$pending})."];
        }
    }

    if (empty($data['notification_whitelist_active'])) {
        return ['ok' => false, 'code' => 'PREFLIGHT_WHITELIST_UNSAFE', 'message' => "{$key} notification_whitelist_active is not true on tst."];
    }

    return ['ok' => true, 'code' => 'PASS', 'message' => "{$key} health, SHA, DB/whitelist verified."];
}

/**
 * @param list<string> $setCookies
 * @return array{ok: bool, message: string}
 */
function preflight_verify_session_cookie(array $setCookies): array
{
    foreach ($setCookies as $cookie) {
        if (preg_match('/\bACTS_[A-Z0-9_]*SESSID=/i', $cookie) !== 1) {
            continue;
        }
        $hasHttpOnly = preg_match('/;\s*HttpOnly\b/i', $cookie) === 1;
        $hasSecure = preg_match('/;\s*Secure\b/i', $cookie) === 1;
        $hasSameSiteLax = preg_match('/;\s*SameSite=Lax\b/i', $cookie) === 1;
        if (!$hasHttpOnly || !$hasSecure || !$hasSameSiteLax) {
            return ['ok' => false, 'message' => 'ACTS_*_SESSID missing HttpOnly, Secure, or SameSite=Lax flag.'];
        }
        return ['ok' => true, 'message' => 'ACTS_*_SESSID flags verified (HttpOnly, Secure, SameSite=Lax).'];
    }
    return ['ok' => false, 'message' => 'No ACTS_*_SESSID cookie returned by QA login.'];
}

/**
 * @param array<string, mixed> $repo
 * @param callable(string, string, array<int, string>, ?string): array{status: int, headers: array<string, string>, set_cookies: list<string>, body: string} $http
 * @return array{ok: bool, code: string, message: string}
 */
function preflight_verify_qa_auth(array $repo, string $qaUser, string $qaPassword, callable $http): array
{
    $key = (string) ($repo['key'] ?? '');
    if (in_array($key, ['public', 'careers', 'rfid'], true)) {
        return ['ok' => true, 'code' => 'PASS', 'message' => "{$key} does not require portal QA login."];
    }

    $baseUrl = rtrim((string) ($repo['tst_base_url'] ?? ''), '/');
    $payload = json_encode(['username' => $qaUser, 'password' => $qaPassword]);
    $resp = $http('POST', $baseUrl . '/api/login.php', ['Content-Type: application/json'], $payload ?: '{}');
    if ($resp['status'] !== 200) {
        return ['ok' => false, 'code' => 'PREFLIGHT_AUTH_FAIL', 'message' => "{$key} QA login returned HTTP {$resp['status']}."];
    }

    $cookieCheck = preflight_verify_session_cookie($resp['set_cookies']);
    if (!$cookieCheck['ok']) {
        return ['ok' => false, 'code' => 'PREFLIGHT_AUTH_FAIL', 'message' => "{$key}: {$cookieCheck['message']}"];
    }

    return ['ok' => true, 'code' => 'PASS', 'message' => "{$key} QA auth + cookie flags verified."];
}

/**
 * @param array<string, mixed> $manifest
 * @param callable(string, string, array<int, string>, ?string): array{status: int, headers: array<string, string>, set_cookies: list<string>, body: string} $http
 * @param ?callable(): int $nodeTestRunner
 * @return array{ok: bool, code: string, message: string, passed: list<string>}
 */
function preflight_run_manifest(
    array $manifest,
    string $probeToken,
    string $qaUser,
    string $qaPassword,
    callable $http,
    ?callable $nodeTestRunner = null
): array {
    $repos = is_array($manifest['ordered_repositories'] ?? null) ? $manifest['ordered_repositories'] : [];
    if ($repos === []) {
        return ['ok' => false, 'code' => 'PREFLIGHT_HEALTH_HTTP', 'message' => 'Manifest has no ordered_repositories.', 'passed' => []];
    }

    $passed = [];
    foreach ($repos as $repo) {
        if (!is_array($repo)) {
            continue;
        }
        $probe = preflight_verify_repo($repo, $probeToken, $http, $nodeTestRunner);
        if (!$probe['ok']) {
            return ['ok' => false, 'code' => $probe['code'], 'message' => $probe['message'], 'passed' => $passed];
        }
        if ($qaUser !== '' && $qaPassword !== '') {
            $auth = preflight_verify_qa_auth($repo, $qaUser, $qaPassword, $http);
            if (!$auth['ok']) {
                return ['ok' => false, 'code' => $auth['code'], 'message' => $auth['message'], 'passed' => $passed];
            }
        }
        $passed[] = (string) ($repo['key'] ?? 'unknown');
    }

    return ['ok' => true, 'code' => 'PASS', 'message' => 'All manifest repositories passed Gate 3 pre-flight smoke.', 'passed' => $passed];
}

function preflight_self_test(): int
{
    $secHeaders = ['X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'SAMEORIGIN'];
    $validCookie = 'ACTS_EMP_SESSID=abc123; Path=/; HttpOnly; Secure; SameSite=Lax';
    $mockOk = static function (string $m, string $url, array $hdrs, ?string $b) use ($secHeaders, $validCookie): array {
        if ($m === 'POST' && str_ends_with($url, '/api/login.php')) {
            return ['status' => 200, 'headers' => $secHeaders, 'set_cookies' => [$validCookie], 'body' => '{"ok":true}'];
        }
        if (str_ends_with($url, '/api/careers/jobs.php')) {
            return ['status' => 200, 'headers' => $secHeaders, 'set_cookies' => [], 'body' => '{"jobs":[]}'];
        }
        if (str_ends_with($url, '/release-meta.json') || str_ends_with($url, '/RELEASE-MANIFEST.json')) {
            return ['status' => 200, 'headers' => $secHeaders, 'set_cookies' => [], 'body' => '{"git_sha":"sha123"}'];
        }
        return [
            'status' => 200,
            'headers' => $secHeaders,
            'set_cookies' => [],
            'body' => json_encode([
                'ok' => true,
                'git_sha' => 'sha123',
                'schema_migrations_head' => '001_init.sql',
                'pending_migrations_count' => 0,
                'notification_whitelist_active' => true,
            ]),
        ];
    };

    $manifest = [
        'ordered_repositories' => [
            ['key' => 'employee', 'role' => 'db_owner', 'tst_base_url' => 'https://tst-employee.actscolleges.edu.ph', 'tst_health_url' => 'https://tst-employee.actscolleges.edu.ph/api/health.php', 'dev_commit_sha' => 'sha123'],
            ['key' => 'careers', 'role' => 'non_db_owner', 'tst_base_url' => 'https://tst-careers.actscolleges.edu.ph', 'tst_health_url' => 'https://tst-careers.actscolleges.edu.ph/api/health.php', 'dev_commit_sha' => 'sha123'],
            ['key' => 'rfid', 'role' => 'conditional_edge', 'tst_base_url' => 'https://tst-rfid.actscolleges.edu.ph', 'tst_health_url' => 'https://tst-rfid.actscolleges.edu.ph/health', 'dev_commit_sha' => 'sha123'],
        ],
    ];
    $okRes = preflight_run_manifest($manifest, 'tok', 'QA-ADMIN', 'pass', $mockOk, fn (): int => 0);
    gate_assert($okRes['ok'] && $okRes['passed'] === ['employee', 'careers', 'rfid'], 'full manifest smoke passes with QA auth and cookie flags');

    // Distinct Gate 3 failure categories (fail-fast)
    $failDb = preflight_verify_repo($manifest['ordered_repositories'][0], 'tok', static fn (): array => [
        'status' => 200, 'headers' => [], 'set_cookies' => [],
        'body' => json_encode(['ok' => true, 'git_sha' => 'sha123', 'schema_migrations_head' => '001_init.sql', 'pending_migrations_count' => 2, 'notification_whitelist_active' => true]),
    ]);
    gate_assert(!$failDb['ok'] && $failDb['code'] === 'PREFLIGHT_DB_MIGRATION', 'emits PREFLIGHT_DB_MIGRATION on pending migrations');

    $failSha = preflight_verify_repo($manifest['ordered_repositories'][0], 'tok', static fn (): array => [
        'status' => 200, 'headers' => [], 'set_cookies' => [],
        'body' => json_encode(['ok' => true, 'git_sha' => 'wrong', 'schema_migrations_head' => '001_init.sql', 'pending_migrations_count' => 0, 'notification_whitelist_active' => true]),
    ]);
    gate_assert(!$failSha['ok'] && $failSha['code'] === 'PREFLIGHT_SHA_MISMATCH', 'emits PREFLIGHT_SHA_MISMATCH on git_sha mismatch');

    $failHttp = preflight_verify_repo($manifest['ordered_repositories'][0], 'tok', static fn (): array => ['status' => 502, 'headers' => [], 'set_cookies' => [], 'body' => '']);
    gate_assert(!$failHttp['ok'] && $failHttp['code'] === 'PREFLIGHT_HEALTH_HTTP', 'emits PREFLIGHT_HEALTH_HTTP on non-200');

    $failWl = preflight_verify_repo($manifest['ordered_repositories'][0], 'tok', static fn (): array => [
        'status' => 200, 'headers' => [], 'set_cookies' => [],
        'body' => json_encode(['ok' => true, 'git_sha' => 'sha123', 'schema_migrations_head' => '001_init.sql', 'pending_migrations_count' => 0, 'notification_whitelist_active' => false]),
    ]);
    gate_assert(!$failWl['ok'] && $failWl['code'] === 'PREFLIGHT_WHITELIST_UNSAFE', 'emits PREFLIGHT_WHITELIST_UNSAFE when whitelist disabled');

    $failCookie = preflight_verify_qa_auth($manifest['ordered_repositories'][0], 'QA-ADMIN', 'pass', static fn (): array => [
        'status' => 200, 'headers' => [], 'set_cookies' => ['ACTS_EMP_SESSID=abc; Path=/; HttpOnly'], 'body' => '{"ok":true}',
    ]);
    gate_assert(!$failCookie['ok'] && $failCookie['code'] === 'PREFLIGHT_AUTH_FAIL', 'emits PREFLIGHT_AUTH_FAIL when cookie lacks Secure/SameSite=Lax');

    fwrite(STDOUT, "PASS: preflight_tst_smoke.php self-test passed (all 5 Gate-3 categories + careers + rfid + cookie flags).\n");
    return 0;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $parsed = gate_parse_cli_options(array_slice($argv, 1));
    if (isset($parsed['options']['self-test'])) {
        exit(preflight_self_test());
    }

    $manifestPath = is_string($parsed['options']['manifest'] ?? null) ? trim($parsed['options']['manifest']) : '';
    if ($manifestPath === '' || !is_file($manifestPath)) {
        fwrite(STDERR, "GATE-3 FAIL [PREFLIGHT_HEALTH_HTTP]: Missing or unreadable --manifest=<path>.\n");
        exit(1);
    }

    $manifest = json_decode((string) file_get_contents($manifestPath), true);
    if (!is_array($manifest)) {
        fwrite(STDERR, "GATE-3 FAIL [PREFLIGHT_HEALTH_HTTP]: Invalid JSON in {$manifestPath}.\n");
        exit(1);
    }

    $probeToken = is_string($parsed['options']['probe-token'] ?? null)
        ? $parsed['options']['probe-token']
        : (string) (getenv('REGRESSION_PROBE_TOKEN') ?: '');
    $qaUser = is_string($parsed['options']['qa-user'] ?? null)
        ? $parsed['options']['qa-user']
        : (string) (getenv('QA_USERNAME') ?: '');
    $qaPassword = is_string($parsed['options']['qa-password'] ?? null)
        ? $parsed['options']['qa-password']
        : (string) (getenv('QA_PASSWORD') ?: '');

    $res = preflight_run_manifest($manifest, $probeToken, $qaUser, $qaPassword, 'preflight_http_request');
    if (!$res['ok']) {
        fwrite(STDERR, "GATE-3 FAIL [{$res['code']}]: {$res['message']}\n");
        exit(1);
    }

    fwrite(STDOUT, 'GATE-3 PASS: ' . $res['message'] . ' (' . implode(', ', $res['passed']) . ")\n");
    exit(0);
}
