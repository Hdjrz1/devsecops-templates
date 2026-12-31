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

function direct_story_self_test(): int
{
    $manifest = ['stories' => [['key' => 'SCRUM-701']]];
    $validChecks = [
        'stories' => [[
            'key' => 'SCRUM-701',
            'ac_checks' => [[
                'ac_id' => 'AC-1',
                'happy' => ['method' => 'POST', 'url' => 'https://tst-employee.actscolleges.edu.ph/api/test.php'],
                'boundary_invalid' => ['method' => 'POST', 'url' => 'https://tst-employee.actscolleges.edu.ph/api/test.php'],
                'csrf_negative' => ['method' => 'POST', 'url' => 'https://tst-employee.actscolleges.edu.ph/api/test.php'],
                'db_audit_readback' => ['url' => 'https://tst-employee.actscolleges.edu.ph/api/audit.php'],
            ]],
        ]],
    ];
    $ok = direct_story_validate_contract($manifest, $validChecks);
    gate_assert($ok['ok'], 'P1 contract validation passes for complete story check');

    $missingCsrf = $validChecks;
    unset($missingCsrf['stories'][0]['ac_checks'][0]['csrf_negative']);
    $bad = direct_story_validate_contract($manifest, $missingCsrf);
    gate_assert(!$bad['ok'] && str_contains(implode(' ', $bad['errors']), 'csrf_negative'), 'P1 contract rejects missing CSRF negative probe');

    fwrite(STDOUT, "PASS: verify_direct_stories_tst.php P1 contract self-test passed.\n");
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

    $contract = direct_story_validate_contract($manifest, $checks);
    if (!$contract['ok']) {
        foreach ($contract['errors'] as $err) {
            fwrite(STDERR, "CONTRACT FAIL: {$err}\n");
        }
        exit(1);
    }

    if (isset($parsed['options']['dry-run'])) {
        fwrite(STDOUT, 'DRY-RUN PASS: Validated ' . count($contract['story_keys']) . " direct story contracts.\n");
        exit(0);
    }

    fwrite(STDERR, "VERIFY FAIL: Runtime execution not yet implemented (pending P2).\n");
    exit(1);
}
