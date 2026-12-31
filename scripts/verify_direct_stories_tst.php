<?php
declare(strict_types=1);

/**
 * Phase 8A / Phase 2 Direct Sprint Story Runtime Verifier on tst (SCRUM-766).
 *
 * Usage:
 *   php scripts/verify_direct_stories_tst.php --manifest=<manifest.json> --checks=<checks.json> [--out=<report.json>] [--dry-run]
 *   php scripts/verify_direct_stories_tst.php --self-test
 */

date_default_timezone_set('Asia/Manila');

require_once __DIR__ . '/jira_dev_gate.php';

/**
 * @param list<string> $headers
 * @return array{status: int, headers: array<string, string>, body: string}
 */
function direct_story_http_request(string $method, string $url, array $headers = [], ?string $body = null): array
{
    $opts = [
        'http' => [
            'method' => $method,
            'timeout' => 15,
            'ignore_errors' => true,
            'header' => implode("\r\n", $headers),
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
    foreach ($respHeaders as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
            $status = (int) $m[1];
            continue;
        }
        if (strpos($line, ':') !== false) {
            [$k, $v] = explode(':', $line, 2);
            $hdrMap[strtolower(trim($k))] = trim($v);
        }
    }

    return [
        'status' => $status,
        'headers' => $hdrMap,
        'body' => is_string($raw) ? $raw : '',
    ];
}

function direct_story_has_php_leak(string $body): bool
{
    return (bool) preg_match(
        '/(Fatal error:|Parse error:|Uncaught\s+\w+|Stack trace:|PDOException|xdebug-error|\bWarning:\s+.*\bon line\s+\d+|\bNotice:\s+.*\bon line\s+\d+)/i',
        $body
    );
}

/**
 * Validates 1:1 Jira key + AC-# mapping and mandatory boundary/CSRF/DB-audit coverage.
 *
 * @param array<string, mixed> $manifest
 * @param array<string, mixed> $checks
 * @return array{ok: bool, errors: list<string>, story_keys: list<string>}
 */
function direct_story_validate_contract(array $manifest, array $checks): array
{
    $errors = [];
    $rawStories = $manifest['stories'] ?? ($manifest['direct_stories'] ?? []);
    if (!is_array($rawStories) || $rawStories === []) {
        return ['ok' => false, 'errors' => ['Manifest contains no direct stories[].'], 'story_keys' => []];
    }

    $storyKeys = [];
    foreach ($rawStories as $item) {
        $key = is_array($item) ? (string) ($item['key'] ?? '') : (string) $item;
        $key = strtoupper(trim($key));
        if (!preg_match('/^SCRUM-\d+$/', $key)) {
            $errors[] = "Invalid story key in manifest: '{$key}'.";
            continue;
        }
        $storyKeys[] = $key;
    }

    $checkEntries = is_array($checks['stories'] ?? null) ? $checks['stories'] : [];
    $byKey = [];
    foreach ($checkEntries as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $k = strtoupper(trim((string) ($entry['key'] ?? '')));
        if ($k !== '') {
            $byKey[$k] = $entry;
        }
    }

    foreach ($storyKeys as $key) {
        if (!isset($byKey[$key])) {
            $errors[] = "{$key}: missing check definition in --checks payload.";
            continue;
        }
        $acList = is_array($byKey[$key]['ac_checks'] ?? null) ? $byKey[$key]['ac_checks'] : [];
        if ($acList === []) {
            $errors[] = "{$key}: ac_checks[] must map at least one AC-#.";
            continue;
        }

        $hasBoundary = false;
        $hasCsrf = false;
        $hasMutation = false;
        $hasDbAudit = false;

        foreach ($acList as $idx => $ac) {
            if (!is_array($ac)) {
                $errors[] = "{$key}: ac_checks[{$idx}] must be an object.";
                continue;
            }
            $acId = trim((string) ($ac['ac_id'] ?? ''));
            if (!preg_match('/^AC-\d+$/i', $acId)) {
                $errors[] = "{$key}: ac_checks[{$idx}] missing valid ac_id (expected AC-#).";
            }
            if (isset($ac['boundary_invalid']) && is_array($ac['boundary_invalid'])) {
                $hasBoundary = true;
            }
            if (isset($ac['csrf_negative']) && is_array($ac['csrf_negative'])) {
                $hasCsrf = true;
            }
            $method = strtoupper(trim((string) ($ac['happy']['method'] ?? 'GET')));
            if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                $hasMutation = true;
            }
            if (isset($ac['db_audit_readback']) && is_array($ac['db_audit_readback'])) {
                $hasDbAudit = true;
            }
        }

        if (!$hasBoundary) {
            $errors[] = "{$key}: missing mandatory boundary_invalid (400/422) probe.";
        }
        if (!$hasCsrf) {
            $errors[] = "{$key}: missing mandatory csrf_negative (403) probe.";
        }
        if ($hasMutation && !$hasDbAudit) {
            $errors[] = "{$key}: mutation check requires db_audit_readback (uncached readback + transaction_id).";
        }
    }

    return ['ok' => $errors === [], 'errors' => $errors, 'story_keys' => $storyKeys];
}

/**
 * Enforces Strict Runtime Evidence Rule: no PASS without live tst HTTP status + observation/transaction_id.
 *
 * @param array{verdict: string, http_status?: int, observation?: string, transaction_id?: string} $result
 * @return array{verdict: string, http_status: int, observation: string, transaction_id: string}
 */
function direct_story_enforce_evidence(array $result, array $secrets = []): array
{
    $verdict = strtoupper(trim((string) ($result['verdict'] ?? 'FAIL')));
    if (!in_array($verdict, ['PASS', 'FAIL', 'BLOCKED', 'SKIPPED'], true)) {
        $verdict = 'FAIL';
    }
    $httpStatus = (int) ($result['http_status'] ?? 0);
    $obs = gate_redact(trim((string) ($result['observation'] ?? '')), $secrets);
    $txId = gate_redact(trim((string) ($result['transaction_id'] ?? '')), $secrets);

    if ($verdict === 'PASS' && ($httpStatus <= 0 || ($obs === '' && $txId === ''))) {
        $verdict = 'FAIL';
        $obs = 'RUNTIME_EVIDENCE_MISSING: PASS rejected without live tst HTTP status and observation/transaction_id.';
    }

    return [
        'verdict' => $verdict,
        'http_status' => $httpStatus,
        'observation' => $obs,
        'transaction_id' => $txId,
    ];
}

/**
 * @param array<string, mixed> $probe
 * @param callable(string, string, array<int, string>, ?string): array{status: int, headers: array<string, string>, body: string} $http
 * @return array{status: int, headers: array<string, string>, body: string}
 */
function direct_story_exec_probe(array $probe, callable $http, bool $noCache = false): array
{
    $method = strtoupper(trim((string) ($probe['method'] ?? 'GET')));
    $url = trim((string) ($probe['url'] ?? ''));
    $headers = is_array($probe['headers'] ?? null) ? array_values($probe['headers']) : [];
    if ($noCache) {
        $headers[] = 'Cache-Control: no-cache, no-store';
        $headers[] = 'Pragma: no-cache';
        $url .= (str_contains($url, '?') ? '&' : '?') . '_nocache=' . time();
    }
    $body = isset($probe['body']) ? (is_string($probe['body']) ? $probe['body'] : json_encode($probe['body'])) : null;
    return $http($method, $url, $headers, is_string($body) ? $body : null);
}

/**
 * @param array<string, mixed> $manifest
 * @param array<string, mixed> $checks
 * @param callable(string, string, array<int, string>, ?string): array{status: int, headers: array<string, string>, body: string} $http
 * @param list<string> $secrets
 * @return array{ok: bool, results: list<array<string, mixed>>, errors: list<string>}
 */
function direct_story_run_checks(array $manifest, array $checks, callable $http, array $secrets = []): array
{
    $contract = direct_story_validate_contract($manifest, $checks);
    if (!$contract['ok']) {
        return ['ok' => false, 'results' => [], 'errors' => $contract['errors']];
    }

    $byKey = [];
    foreach ($checks['stories'] as $entry) {
        if (is_array($entry) && isset($entry['key'])) {
            $byKey[strtoupper(trim((string) $entry['key']))] = $entry;
        }
    }

    $results = [];
    $allOk = true;

    foreach ($contract['story_keys'] as $storyKey) {
        foreach ($byKey[$storyKey]['ac_checks'] as $ac) {
            $acId = strtoupper(trim((string) ($ac['ac_id'] ?? 'AC-1')));
            $label = "{$storyKey} + {$acId}";

            // 1. Happy path
            $happySpec = is_array($ac['happy'] ?? null) ? $ac['happy'] : null;
            if ($happySpec !== null) {
                $resp = direct_story_exec_probe($happySpec, $http);
                $expected = is_array($happySpec['expected_statuses'] ?? null) ? $happySpec['expected_statuses'] : [200, 201];
                $pass = in_array($resp['status'], $expected, true) && !direct_story_has_php_leak($resp['body']);
                $ev = direct_story_enforce_evidence([
                    'verdict' => $pass ? 'PASS' : 'FAIL',
                    'http_status' => $resp['status'],
                    'observation' => $pass ? "Happy path HTTP {$resp['status']}" : "Unexpected HTTP {$resp['status']} or PHP leak",
                ], $secrets);
                if ($ev['verdict'] !== 'PASS') {
                    $allOk = false;
                }
                $results[] = ['story_ac' => $label, 'check' => 'happy'] + $ev;
            }

            // 2. Boundary / invalid input (400/422 JSON, zero PHP stack trace leak)
            if (isset($ac['boundary_invalid']) && is_array($ac['boundary_invalid'])) {
                $resp = direct_story_exec_probe($ac['boundary_invalid'], $http);
                $decoded = json_decode($resp['body'], true);
                $pass = in_array($resp['status'], [400, 422], true) && is_array($decoded) && !direct_story_has_php_leak($resp['body']);
                $ev = direct_story_enforce_evidence([
                    'verdict' => $pass ? 'PASS' : 'FAIL',
                    'http_status' => $resp['status'],
                    'observation' => $pass ? "Clean HTTP {$resp['status']} JSON rejection" : "Boundary check failed (HTTP {$resp['status']} or stack trace/non-JSON)",
                ], $secrets);
                if ($ev['verdict'] !== 'PASS') {
                    $allOk = false;
                }
                $results[] = ['story_ac' => $label, 'check' => 'boundary_invalid'] + $ev;
            }

            // 3. Missing/invalid CSRF mutation probe (fail-closed 403)
            if (isset($ac['csrf_negative']) && is_array($ac['csrf_negative'])) {
                $resp = direct_story_exec_probe($ac['csrf_negative'], $http);
                $pass = $resp['status'] === 403 && !direct_story_has_php_leak($resp['body']);
                $ev = direct_story_enforce_evidence([
                    'verdict' => $pass ? 'PASS' : 'FAIL',
                    'http_status' => $resp['status'],
                    'observation' => $pass ? 'CSRF probe failed closed HTTP 403' : "CSRF probe expected 403, got HTTP {$resp['status']}",
                ], $secrets);
                if ($ev['verdict'] !== 'PASS') {
                    $allOk = false;
                }
                $results[] = ['story_ac' => $label, 'check' => 'csrf_negative'] + $ev;
            }

            // 4. Fresh uncached DB & immutable transaction_id (+08:00) audit readback
            if (isset($ac['db_audit_readback']) && is_array($ac['db_audit_readback'])) {
                $resp = direct_story_exec_probe($ac['db_audit_readback'], $http, true);
                $decoded = json_decode($resp['body'], true);
                $txId = is_array($decoded) ? trim((string) ($decoded['transaction_id'] ?? '')) : '';
                $ts = is_array($decoded) ? trim((string) ($decoded['created_at'] ?? ($decoded['timestamp'] ?? ''))) : '';
                $hasManilaOffset = $ts === '' || str_contains($ts, '+08:00') || str_contains($ts, '+0800');
                $pass = $resp['status'] === 200 && $txId !== '' && $hasManilaOffset && !direct_story_has_php_leak($resp['body']);
                $ev = direct_story_enforce_evidence([
                    'verdict' => $pass ? 'PASS' : 'FAIL',
                    'http_status' => $resp['status'],
                    'transaction_id' => $txId,
                    'observation' => $pass ? "Uncached DB/audit readback confirmed ({$txId})" : 'Missing transaction_id, non-200, or invalid +08:00 audit readback',
                ], $secrets);
                if ($ev['verdict'] !== 'PASS') {
                    $allOk = false;
                }
                $results[] = ['story_ac' => $label, 'check' => 'db_audit_readback'] + $ev;
            }
        }
    }

    return ['ok' => $allOk, 'results' => $results, 'errors' => []];
}

function direct_story_self_test(): int
{
    $manifest = ['stories' => [['key' => 'SCRUM-701']]];
    $checks = [
        'stories' => [[
            'key' => 'SCRUM-701',
            'ac_checks' => [[
                'ac_id' => 'AC-1',
                'happy' => ['method' => 'POST', 'url' => 'https://tst-employee.actscolleges.edu.ph/api/save.php', 'body' => ['name' => 'QA-User']],
                'boundary_invalid' => ['method' => 'POST', 'url' => 'https://tst-employee.actscolleges.edu.ph/api/save.php?bad=1', 'body' => ['name' => '']],
                'csrf_negative' => ['method' => 'POST', 'url' => 'https://tst-employee.actscolleges.edu.ph/api/save.php?nocsrf=1', 'body' => ['name' => 'QA-User']],
                'db_audit_readback' => ['method' => 'GET', 'url' => 'https://tst-employee.actscolleges.edu.ph/api/audit.php'],
            ]],
        ]],
    ];

    $mockPass = static function (string $m, string $url): array {
        if (str_contains($url, 'bad=1')) {
            return ['status' => 422, 'headers' => [], 'body' => '{"ok":false,"error":"Validation failed"}'];
        }
        if (str_contains($url, 'nocsrf=1')) {
            return ['status' => 403, 'headers' => [], 'body' => '{"ok":false,"error":"Invalid CSRF token"}'];
        }
        if (str_contains($url, '/api/audit.php')) {
            return ['status' => 200, 'headers' => [], 'body' => '{"ok":true,"transaction_id":"TX-20261231-001","created_at":"2026-12-31T23:25:00+08:00"}'];
        }
        return ['status' => 201, 'headers' => [], 'body' => '{"ok":true,"id":42}'];
    };

    $passRes = direct_story_run_checks($manifest, $checks, $mockPass);
    gate_assert($passRes['ok'] && count($passRes['results']) === 4, 'happy/boundary/CSRF/DB-audit runtime checks pass');

    $mockLeak = static function (string $m, string $url) use ($mockPass): array {
        if (str_contains($url, 'bad=1')) {
            return ['status' => 422, 'headers' => [], 'body' => 'Fatal error: Uncaught PDOException in /var/www/api.php on line 12'];
        }
        return $mockPass($m, $url);
    };
    $leakRes = direct_story_run_checks($manifest, $checks, $mockLeak);
    gate_assert(!$leakRes['ok'], 'rejects PHP stack trace leak on 422');

    $mockCsrfOpen = static function (string $m, string $url) use ($mockPass): array {
        if (str_contains($url, 'nocsrf=1')) {
            return ['status' => 200, 'headers' => [], 'body' => '{"ok":true}'];
        }
        return $mockPass($m, $url);
    };
    $csrfRes = direct_story_run_checks($manifest, $checks, $mockCsrfOpen);
    gate_assert(!$csrfRes['ok'], 'rejects fail-open CSRF probe');

    $noEvidence = direct_story_enforce_evidence(['verdict' => 'PASS', 'http_status' => 0, 'observation' => '']);
    gate_assert($noEvidence['verdict'] === 'FAIL', 'Strict Runtime Evidence Rule rejects PASS without live HTTP status');

    $redacted = direct_story_enforce_evidence([
        'verdict' => 'PASS',
        'http_status' => 200,
        'observation' => 'Bearer secret-token-1234567890 observed',
    ], ['secret-token-1234567890']);
    gate_assert(!str_contains($redacted['observation'], 'secret-token-1234567890'), 'redacts secrets from observations');

    fwrite(STDOUT, "PASS: verify_direct_stories_tst.php self-test passed (happy, 422 leak, 403 CSRF, DB/audit, evidence rule, redaction).\n");
    return 0;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $parsed = gate_parse_cli_options(array_slice($argv, 1));
    if (isset($parsed['options']['self-test'])) {
        exit(direct_story_self_test());
    }

    $manifestPath = is_string($parsed['options']['manifest'] ?? null) ? trim($parsed['options']['manifest']) : '';
    $checksPath = is_string($parsed['options']['checks'] ?? null) ? trim($parsed['options']['checks']) : '';
    if ($manifestPath === '' || !is_file($manifestPath) || $checksPath === '' || !is_file($checksPath)) {
        fwrite(STDERR, "VERIFY FAIL: Missing or unreadable --manifest=<path> or --checks=<path>.\n");
        exit(1);
    }

    $manifest = json_decode((string) file_get_contents($manifestPath), true);
    $checks = json_decode((string) file_get_contents($checksPath), true);
    if (!is_array($manifest) || !is_array($checks)) {
        fwrite(STDERR, "VERIFY FAIL: Invalid JSON in manifest or checks file.\n");
        exit(1);
    }

    if (isset($parsed['options']['dry-run'])) {
        $contract = direct_story_validate_contract($manifest, $checks);
        if (!$contract['ok']) {
            foreach ($contract['errors'] as $err) {
                fwrite(STDERR, "CONTRACT FAIL: {$err}\n");
            }
            exit(1);
        }
        fwrite(STDOUT, 'DRY-RUN PASS: Validated ' . count($contract['story_keys']) . " direct story contracts.\n");
        exit(0);
    }

    $secrets = gate_collect_secrets(gate_load_jira_config());
    $res = direct_story_run_checks($manifest, $checks, 'direct_story_http_request', $secrets);
    $outPath = is_string($parsed['options']['out'] ?? null) ? trim($parsed['options']['out']) : '';
    if ($outPath !== '') {
        file_put_contents($outPath, json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }

    if (!$res['ok']) {
        foreach ($res['errors'] as $err) {
            fwrite(STDERR, "VERIFY FAIL: {$err}\n");
        }
        fwrite(STDERR, "VERIFY FAIL: Direct story runtime checks failed.\n");
        exit(1);
    }

    fwrite(STDOUT, 'VERIFY PASS: Executed ' . count($res['results']) . " runtime checks on tst.\n");
    exit(0);
}
