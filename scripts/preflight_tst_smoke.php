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

function preflight_self_test(): int
{
    $secHeaders = ['X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'SAMEORIGIN'];
    $mockOk = static function (string $m, string $url, array $hdrs, ?string $b) use ($secHeaders): array {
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

    $rEmp = preflight_verify_repo(['key' => 'employee', 'role' => 'db_owner', 'tst_base_url' => 'https://tst-employee.actscolleges.edu.ph', 'tst_health_url' => 'https://tst-employee.actscolleges.edu.ph/api/health.php', 'dev_commit_sha' => 'sha123'], 'tok', $mockOk);
    gate_assert($rEmp['ok'], 'employee db_owner probe passes');

    $rCar = preflight_verify_repo(['key' => 'careers', 'role' => 'non_db_owner', 'tst_base_url' => 'https://tst-careers.actscolleges.edu.ph', 'tst_health_url' => 'https://tst-careers.actscolleges.edu.ph/api/health.php', 'dev_commit_sha' => 'sha123'], 'tok', $mockOk);
    gate_assert($rCar['ok'], 'careers non-dotfile /release-meta.json + /api/careers/jobs.php passes');

    $rRfid = preflight_verify_repo(['key' => 'rfid', 'role' => 'conditional_edge', 'tst_base_url' => 'https://tst-rfid.actscolleges.edu.ph', 'tst_health_url' => 'https://tst-rfid.actscolleges.edu.ph/health', 'dev_commit_sha' => 'sha123'], 'tok', $mockOk, fn (): int => 0);
    gate_assert($rRfid['ok'], 'rfid RELEASE-MANIFEST.json + node --test passes');

    fwrite(STDOUT, "PASS: preflight_tst_smoke.php P2 self-test passed.\n");
    return 0;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $parsed = gate_parse_cli_options(array_slice($argv, 1));
    if (isset($parsed['options']['self-test'])) {
        exit(preflight_self_test());
    }
    fwrite(STDERR, "Usage: php scripts/preflight_tst_smoke.php --manifest=<path> [--probe-token=<tok>] | --self-test\n");
    exit(1);
}
