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

function sweep_self_test(): int
{
    $manifest = ['adjacent_modules' => ['library_sso']];
    $validSweep = [
        'critical_path' => [['name' => 'auth', 'method' => 'GET', 'url' => 'https://tst-employee.actscolleges.edu.ph/api/health.php']],
        'adjacent' => [['name' => 'library_sso', 'method' => 'GET', 'url' => 'https://tst-library.actscolleges.edu.ph/api/health.php']],
        'rbac_idor' => [
            ['kind' => 'unauthorized_role', 'campus' => 'Main', 'method' => 'POST', 'url' => 'https://tst-employee.actscolleges.edu.ph/api/admin.php'],
            ['kind' => 'cross_campus', 'campus' => 'Annex A', 'method' => 'GET', 'url' => 'https://tst-employee.actscolleges.edu.ph/api/students.php?campus=Main'],
            ['kind' => 'idor_tamper', 'campus' => 'Annex B', 'method' => 'GET', 'url' => 'https://tst-employee.actscolleges.edu.ph/api/admissions.php?id=ADM-INIT-999'],
            ['kind' => 'missing_admin_2fa', 'campus' => 'Main', 'method' => 'POST', 'url' => 'https://tst-employee.actscolleges.edu.ph/api/override.php'],
        ],
    ];

    $ok = sweep_validate_contract($manifest, $validSweep);
    gate_assert($ok['ok'], 'P1 sweep contract passes with critical_path, adjacent, 3-campus RBAC/IDOR, and ADMIN_2FA');

    $badSweep = $validSweep;
    array_pop($badSweep['rbac_idor']);
    $bad = sweep_validate_contract($manifest, $badSweep);
    gate_assert(!$bad['ok'] && str_contains(implode(' ', $bad['errors']), 'missing_admin_2fa'), 'P1 sweep contract rejects missing ADMIN_2FA probe');

    fwrite(STDOUT, "PASS: verify_adjacent_sweep_tst.php P1 contract self-test passed.\n");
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

    $contract = sweep_validate_contract($manifest, $sweep);
    if (!$contract['ok']) {
        foreach ($contract['errors'] as $err) {
            fwrite(STDERR, "CONTRACT FAIL: {$err}\n");
        }
        exit(1);
    }

    if (isset($parsed['options']['dry-run'])) {
        fwrite(STDOUT, "DRY-RUN PASS: Validated adjacent/critical-path and 3-campus RBAC/IDOR contract.\n");
        exit(0);
    }

    fwrite(STDERR, "SWEEP FAIL: Runtime execution not yet implemented (pending P2).\n");
    exit(1);
}
