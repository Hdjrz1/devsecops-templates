<?php
declare(strict_types=1);

/**
 * Phase 3 & 4 Adjacent, Critical-Path, 3-Campus RBAC/IDOR, DevTools & Server/ZAP DAST Sweep on tst (SCRUM-767).
 *
 * Usage:
 *   php scripts/verify_adjacent_sweep_tst.php --manifest=<manifest.json> --sweep=<sweep.json> [--devtools=<dt.json>] [--zap=<zap.json>] [--probe-token=<tok>] [--out=<report.json>] [--dry-run]
 *   php scripts/verify_adjacent_sweep_tst.php --self-test
 */

date_default_timezone_set('Asia/Manila');

require_once __DIR__ . '/jira_dev_gate.php';
require_once __DIR__ . '/preflight_tst_smoke.php';

/**
 * Validates adjacent/critical-path coverage and 3-campus RBAC/IDOR/ADMIN_2FA probe definitions.
 *
 * @param array<string, mixed> $manifest
 * @param array<string, mixed> $sweep
 * @return array{ok: bool, errors: list<string>}
 */
function sweep_validate_contract(array $manifest, array $sweep): array
{
    $errors = [];

    $critical = is_array($sweep['critical_path'] ?? null) ? $sweep['critical_path'] : [];
    if ($critical === []) {
        $errors[] = 'Sweep payload missing critical_path[] probes.';
    }

    $manifestAdjacent = is_array($manifest['adjacent_modules'] ?? null) ? $manifest['adjacent_modules'] : [];
    $sweepAdjacent = is_array($sweep['adjacent'] ?? null) ? $sweep['adjacent'] : [];
    if ($manifestAdjacent !== [] && $sweepAdjacent === []) {
        $errors[] = 'Manifest defines adjacent_modules[] but sweep adjacent[] is empty.';
    }

    $rbacProbes = is_array($sweep['rbac_idor'] ?? null) ? $sweep['rbac_idor'] : [];
    $requiredKinds = ['unauthorized_role', 'cross_campus', 'idor_tamper', 'missing_admin_2fa'];
    $seenKinds = [];
    $seenCampuses = [];
    foreach ($rbacProbes as $probe) {
        if (!is_array($probe)) {
            continue;
        }
        $kind = strtolower(trim((string) ($probe['kind'] ?? '')));
        if ($kind !== '') {
            $seenKinds[$kind] = true;
        }
        $campus = trim((string) ($probe['campus'] ?? ''));
        if ($campus !== '') {
            $seenCampuses[$campus] = true;
        }
    }

    foreach ($requiredKinds as $req) {
        if (!isset($seenKinds[$req])) {
            $errors[] = "Missing mandatory rbac_idor probe kind: {$req}.";
        }
    }

    foreach (['Main', 'Annex A', 'Annex B'] as $campus) {
        if (!isset($seenCampuses[$campus])) {
            $errors[] = "Missing 3-campus RBAC/IDOR coverage for campus: {$campus}.";
        }
    }

    return ['ok' => $errors === [], 'errors' => $errors];
}

/**
 * Executes critical_path[], adjacent[], and fail-closed 403 rbac_idor[] probes.
 *
 * @param array<string, mixed> $manifest
 * @param array<string, mixed> $sweep
 * @param callable(string, string, array<int, string>, ?string): array{status: int, headers: array<string, string>, set_cookies: list<string>, body: string} $http
 * @param list<string> $secrets
 * @return array{ok: bool, results: list<array<string, mixed>>, triage: list<array<string, string>>}
 */
function sweep_run_probes(array $manifest, array $sweep, callable $http, array $secrets = []): array
{
    $contract = sweep_validate_contract($manifest, $sweep);
    if (!$contract['ok']) {
        $triage = array_map(static fn (string $e): array => ['category' => 'CONTRACT', 'severity' => 'P1', 'detail' => $e], $contract['errors']);
        return ['ok' => false, 'results' => [], 'triage' => $triage];
    }

    $results = [];
    $triage = [];
    $allOk = true;

    foreach (['critical_path', 'adjacent'] as $group) {
        $items = is_array($sweep[$group] ?? null) ? $sweep[$group] : [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $name = trim((string) ($item['name'] ?? $group));
            $method = strtoupper(trim((string) ($item['method'] ?? 'GET')));
            $url = trim((string) ($item['url'] ?? ''));
            $headers = is_array($item['headers'] ?? null) ? array_values($item['headers']) : [];
            $body = isset($item['body']) ? (is_string($item['body']) ? $item['body'] : json_encode($item['body'])) : null;

            $resp = $http($method, $url, $headers, is_string($body) ? $body : null);
            $expected = is_array($item['expected_statuses'] ?? null) ? $item['expected_statuses'] : [200, 201];
            $pass = in_array($resp['status'], $expected, true);
            if ($pass && !empty($item['check_headers']) && !preflight_has_security_headers($resp['headers'])) {
                $pass = false;
            }
            $obs = gate_redact($pass ? "{$group}:{$name} HTTP {$resp['status']}" : "{$group}:{$name} failed (HTTP {$resp['status']} at {$url})", $secrets);
            if (!$pass) {
                $allOk = false;
                $triage[] = ['category' => strtoupper($group), 'severity' => 'P1', 'detail' => $obs];
            }
            $results[] = ['group' => $group, 'name' => $name, 'http_status' => $resp['status'], 'verdict' => $pass ? 'PASS' : 'FAIL', 'observation' => $obs];
        }
    }

    foreach ($sweep['rbac_idor'] as $probe) {
        if (!is_array($probe)) {
            continue;
        }
        $kind = trim((string) ($probe['kind'] ?? 'rbac'));
        $campus = trim((string) ($probe['campus'] ?? 'Main'));
        $method = strtoupper(trim((string) ($probe['method'] ?? 'GET')));
        $url = trim((string) ($probe['url'] ?? ''));
        $headers = is_array($probe['headers'] ?? null) ? array_values($probe['headers']) : [];
        $body = isset($probe['body']) ? (is_string($probe['body']) ? $probe['body'] : json_encode($probe['body'])) : null;

        $resp = $http($method, $url, $headers, is_string($body) ? $body : null);
        $pass = $resp['status'] === 403;
        $obs = gate_redact($pass ? "{$kind} ({$campus}) failed closed HTTP 403" : "{$kind} ({$campus}) expected HTTP 403, got {$resp['status']} at {$url}", $secrets);
        if (!$pass) {
            $allOk = false;
            $triage[] = ['category' => 'RBAC_IDOR', 'severity' => 'P0', 'detail' => $obs];
        }
        $results[] = ['group' => 'rbac_idor', 'kind' => $kind, 'campus' => $campus, 'http_status' => $resp['status'], 'verdict' => $pass ? 'PASS' : 'FAIL', 'observation' => $obs];
    }

    return ['ok' => $allOk, 'results' => $results, 'triage' => $triage];
}

/**
 * Evaluates Chrome DevTools desktop/mobile health: console errors, network 4xx/5xx, UI layout, headers, cookies.
 *
 * @param array<string, mixed> $devtools
 * @param list<string> $secrets
 * @return array{ok: bool, triage: list<array<string, string>>}
 */
function sweep_evaluate_devtools(array $devtools, array $secrets = []): array
{
    $routes = is_array($devtools['routes'] ?? null) ? $devtools['routes'] : [];
    $triage = [];

    foreach ($routes as $route) {
        if (!is_array($route)) {
            continue;
        }
        $url = gate_redact(trim((string) ($route['url'] ?? 'unknown')), $secrets);
        $viewport = trim((string) ($route['viewport'] ?? 'desktop'));

        foreach (($route['console_errors'] ?? []) as $err) {
            $triage[] = ['category' => 'DEVTOOLS_CONSOLE', 'severity' => 'P1', 'detail' => gate_redact("{$viewport} {$url}: {$err}", $secrets)];
        }
        foreach (($route['failed_requests'] ?? []) as $req) {
            $reqUrl = is_array($req) ? (string) ($req['url'] ?? '') : (string) $req;
            $status = is_array($req) ? (int) ($req['status'] ?? 0) : 0;
            $triage[] = ['category' => 'DEVTOOLS_NETWORK', 'severity' => 'P1', 'detail' => gate_redact("{$viewport} {$url} -> {$reqUrl} HTTP {$status}", $secrets)];
        }
        foreach (($route['broken_ui'] ?? []) as $ui) {
            $triage[] = ['category' => 'DEVTOOLS_UI', 'severity' => 'P1', 'detail' => gate_redact("{$viewport} {$url}: {$ui}", $secrets)];
        }
        if (isset($route['headers']) && is_array($route['headers']) && !preflight_has_security_headers($route['headers'])) {
            $triage[] = ['category' => 'SECURITY_HEADERS', 'severity' => 'P1', 'detail' => "{$viewport} {$url}: missing X-Content-Type-Options or X-Frame-Options/CSP"];
        }
        if (isset($route['set_cookies']) && is_array($route['set_cookies']) && $route['set_cookies'] !== []) {
            $cookieRes = preflight_verify_session_cookie($route['set_cookies']);
            if (!$cookieRes['ok']) {
                $triage[] = ['category' => 'SESSION_COOKIE', 'severity' => 'P0', 'detail' => gate_redact("{$viewport} {$url}: {$cookieRes['message']}", $secrets)];
            }
        }
    }

    return ['ok' => $triage === [], 'triage' => $triage];
}

/**
 * Evaluates server recent_error_count delta and OWASP ZAP High/Medium alerts for US-10 triage.
 *
 * @param array<string, mixed> $zapReport
 * @param list<string> $secrets
 * @return array{ok: bool, error_delta: int, triage: list<array<string, string>>}
 */
function sweep_evaluate_server_and_zap(int $beforeErrors, int $afterErrors, array $zapReport, array $secrets = []): array
{
    $delta = max(0, $afterErrors - $beforeErrors);
    $triage = [];
    if ($delta > 0) {
        $triage[] = ['category' => 'SERVER_ERROR_DELTA', 'severity' => 'P1', 'detail' => "recent_error_count increased by {$delta} ({$beforeErrors} -> {$afterErrors}) during tst sweep."];
    }

    $alerts = [];
    if (is_array($zapReport['alerts'] ?? null)) {
        $alerts = $zapReport['alerts'];
    } elseif (is_array($zapReport['site'] ?? null)) {
        foreach ($zapReport['site'] as $site) {
            if (is_array($site) && is_array($site['alerts'] ?? null)) {
                array_push($alerts, ...$site['alerts']);
            }
        }
    }

    foreach ($alerts as $alert) {
        if (!is_array($alert)) {
            continue;
        }
        $risk = ucfirst(strtolower(trim((string) ($alert['risk'] ?? ($alert['riskdesc'] ?? '')))));
        if (str_starts_with($risk, 'High') || str_starts_with($risk, 'Medium')) {
            $name = gate_redact(trim((string) ($alert['name'] ?? ($alert['alert'] ?? 'ZAP Alert'))), $secrets);
            $triage[] = [
                'category' => 'ZAP_DAST',
                'severity' => str_starts_with($risk, 'High') ? 'P0' : 'P1',
                'detail' => "{$risk} ZAP alert: {$name}",
            ];
        }
    }

    return ['ok' => $triage === [], 'error_delta' => $delta, 'triage' => $triage];
}

function sweep_probe_error_count(string $healthUrl, string $probeToken, callable $http): ?int
{
    if ($healthUrl === '' || $probeToken === '') {
        return null;
    }
    $resp = $http('GET', $healthUrl, ['X-Regression-Probe-Token: ' . $probeToken], null);
    if ($resp['status'] !== 200) {
        return null;
    }
    $data = json_decode($resp['body'], true);
    return is_array($data) && isset($data['recent_error_count']) ? (int) $data['recent_error_count'] : null;
}

function sweep_self_test(): int
{
    $manifest = ['adjacent_modules' => ['library_sso']];
    $sweep = [
        'critical_path' => [['name' => 'auth', 'method' => 'GET', 'url' => 'https://tst-employee.actscolleges.edu.ph/api/health.php', 'check_headers' => true]],
        'adjacent' => [['name' => 'library_sso', 'method' => 'GET', 'url' => 'https://tst-library.actscolleges.edu.ph/api/health.php']],
        'rbac_idor' => [
            ['kind' => 'unauthorized_role', 'campus' => 'Main', 'method' => 'POST', 'url' => 'https://tst-employee.actscolleges.edu.ph/api/admin.php'],
            ['kind' => 'cross_campus', 'campus' => 'Annex A', 'method' => 'GET', 'url' => 'https://tst-employee.actscolleges.edu.ph/api/students.php?campus=Main'],
            ['kind' => 'idor_tamper', 'campus' => 'Annex B', 'method' => 'GET', 'url' => 'https://tst-employee.actscolleges.edu.ph/api/admissions.php?id=ADM-INIT-999'],
            ['kind' => 'missing_admin_2fa', 'campus' => 'Main', 'method' => 'POST', 'url' => 'https://tst-employee.actscolleges.edu.ph/api/override.php'],
        ],
    ];

    $secHdr = ['x-content-type-options' => 'nosniff', 'x-frame-options' => 'SAMEORIGIN'];
    $mockPass = static function (string $m, string $url) use ($secHdr): array {
        if (str_contains($url, 'health.php')) {
            return ['status' => 200, 'headers' => $secHdr, 'set_cookies' => [], 'body' => '{"ok":true}'];
        }
        return ['status' => 403, 'headers' => $secHdr, 'set_cookies' => [], 'body' => '{"ok":false}'];
    };
    $okSweep = sweep_run_probes($manifest, $sweep, $mockPass);
    gate_assert($okSweep['ok'] && count($okSweep['results']) === 6, 'adjacent, critical_path, and 403 RBAC/IDOR/ADMIN_2FA probes pass');

    $mockIdorLeak = static function (string $m, string $url) use ($secHdr): array {
        if (str_contains($url, 'ADM-INIT-999')) {
            return ['status' => 200, 'headers' => $secHdr, 'set_cookies' => [], 'body' => '{"ok":true}'];
        }
        return str_contains($url, 'health.php')
            ? ['status' => 200, 'headers' => $secHdr, 'set_cookies' => [], 'body' => '{"ok":true}']
            : ['status' => 403, 'headers' => $secHdr, 'set_cookies' => [], 'body' => '{"ok":false}'];
    };
    $badIdor = sweep_run_probes($manifest, $sweep, $mockIdorLeak);
    gate_assert(!$badIdor['ok'] && $badIdor['triage'][0]['category'] === 'RBAC_IDOR', 'flags fail-open IDOR HTTP 200');

    $dtOk = sweep_evaluate_devtools(['routes' => [[
        'url' => 'https://tst-employee.actscolleges.edu.ph/dashboard',
        'viewport' => 'mobile',
        'console_errors' => [],
        'failed_requests' => [],
        'broken_ui' => [],
        'headers' => $secHdr,
        'set_cookies' => ['ACTS_EMP_SESSID=abc; Path=/; HttpOnly; Secure; SameSite=Lax'],
    ]]]);
    gate_assert($dtOk['ok'], 'DevTools check passes with clean mobile route and valid session cookie');

    $dtBad = sweep_evaluate_devtools(['routes' => [[
        'url' => 'https://tst-student.actscolleges.edu.ph/',
        'viewport' => 'desktop',
        'console_errors' => ['TypeError: x is null'],
        'set_cookies' => ['ACTS_STU_SESSID=abc; Path=/; HttpOnly'],
    ]]]);
    gate_assert(!$dtBad['ok'] && count($dtBad['triage']) === 2, 'DevTools check flags console error and insecure cookie');

    $zapRes = sweep_evaluate_server_and_zap(1, 3, ['alerts' => [['risk' => 'High', 'name' => 'SQL Injection'], ['risk' => 'Low', 'name' => 'Info']]]);
    gate_assert(!$zapRes['ok'] && $zapRes['error_delta'] === 2 && count($zapRes['triage']) === 2, 'flags server error delta and High ZAP alert while ignoring Low');

    fwrite(STDOUT, "PASS: verify_adjacent_sweep_tst.php self-test passed (sweep, 3-campus RBAC/IDOR, DevTools, error delta, ZAP).\n");
    return 0;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $parsed = gate_parse_cli_options(array_slice($argv, 1));
    if (isset($parsed['options']['self-test'])) {
        exit(sweep_self_test());
    }

    $manifestPath = is_string($parsed['options']['manifest'] ?? null) ? trim($parsed['options']['manifest']) : '';
    $sweepPath = is_string($parsed['options']['sweep'] ?? null) ? trim($parsed['options']['sweep']) : '';
    if ($manifestPath === '' || !is_file($manifestPath) || $sweepPath === '' || !is_file($sweepPath)) {
        fwrite(STDERR, "SWEEP FAIL: Missing or unreadable --manifest=<path> or --sweep=<path>.\n");
        exit(1);
    }

    $manifest = json_decode((string) file_get_contents($manifestPath), true);
    $sweep = json_decode((string) file_get_contents($sweepPath), true);
    if (!is_array($manifest) || !is_array($sweep)) {
        fwrite(STDERR, "SWEEP FAIL: Invalid JSON in manifest or sweep file.\n");
        exit(1);
    }

    if (isset($parsed['options']['dry-run'])) {
        $contract = sweep_validate_contract($manifest, $sweep);
        if (!$contract['ok']) {
            foreach ($contract['errors'] as $err) {
                fwrite(STDERR, "CONTRACT FAIL: {$err}\n");
            }
            exit(1);
        }
        fwrite(STDOUT, "DRY-RUN PASS: Validated adjacent/critical-path and 3-campus RBAC/IDOR contract.\n");
        exit(0);
    }

    $secrets = gate_collect_secrets(gate_load_jira_config());
    $probeToken = is_string($parsed['options']['probe-token'] ?? null) ? $parsed['options']['probe-token'] : (string) (getenv('REGRESSION_PROBE_TOKEN') ?: '');
    $healthUrl = (string) ($manifest['ordered_repositories'][0]['tst_health_url'] ?? '');

    $beforeErr = sweep_probe_error_count($healthUrl, $probeToken, 'preflight_http_request') ?? 0;
    $probeRes = sweep_run_probes($manifest, $sweep, 'preflight_http_request', $secrets);
    $afterErr = sweep_probe_error_count($healthUrl, $probeToken, 'preflight_http_request') ?? $beforeErr;

    $dtPath = is_string($parsed['options']['devtools'] ?? null) ? trim($parsed['options']['devtools']) : '';
    $dtData = ($dtPath !== '' && is_file($dtPath)) ? (json_decode((string) file_get_contents($dtPath), true) ?: []) : [];
    $dtRes = sweep_evaluate_devtools(is_array($dtData) ? $dtData : [], $secrets);

    $zapPath = is_string($parsed['options']['zap'] ?? null) ? trim($parsed['options']['zap']) : '';
    $zapData = ($zapPath !== '' && is_file($zapPath)) ? (json_decode((string) file_get_contents($zapPath), true) ?: []) : [];
    $szRes = sweep_evaluate_server_and_zap($beforeErr, $afterErr, is_array($zapData) ? $zapData : [], $secrets);

    $allTriage = array_merge($probeRes['triage'], $dtRes['triage'], $szRes['triage']);
    $ok = $probeRes['ok'] && $dtRes['ok'] && $szRes['ok'];
    $report = ['ok' => $ok, 'results' => $probeRes['results'], 'error_delta' => $szRes['error_delta'], 'triage' => $allTriage];

    $outPath = is_string($parsed['options']['out'] ?? null) ? trim($parsed['options']['out']) : '';
    if ($outPath !== '') {
        file_put_contents($outPath, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }

    if (!$ok) {
        fwrite(STDERR, 'SWEEP FAIL: ' . count($allTriage) . " finding(s) routed to US-10 triage.\n");
        exit(1);
    }

    fwrite(STDOUT, 'SWEEP PASS: Executed ' . count($probeRes['results']) . " probes with 0 triage findings.\n");
    exit(0);
}
