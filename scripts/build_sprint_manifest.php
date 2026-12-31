<?php
declare(strict_types=1);

/**
 * Multi-Repo Sprint Migration Manifest Generator & tst Safety Contract (SCRUM-763).
 *
 * Usage:
 *   php scripts/build_sprint_manifest.php --sprint=<id> [--workspace-root=<dir>] [--offline=<path>]
 *   php scripts/build_sprint_manifest.php --self-test
 */

date_default_timezone_set('Asia/Manila');

require_once __DIR__ . '/jira_dev_gate.php';

/**
 * Canonical ordered repository registry: DB-owners first, then non-DB-owner portals, then conditional rfid.
 *
 * @return array<string, array{key: string, role: string, github: string, dir: string, tst_base_url: string, tst_health_url: string, db_target: ?string, conditional: bool}>
 */
function manifest_repo_registry(): array
{
    return [
        'employee' => [
            'key' => 'employee',
            'role' => 'db_owner',
            'github' => 'Hdjrz1/employeeactscollegeseduph',
            'dir' => 'employeeactscollegeseduph',
            'tst_base_url' => 'https://tst-employee.actscolleges.edu.ph',
            'tst_health_url' => 'https://tst-employee.actscolleges.edu.ph/api/health.php',
            'db_target' => 'actscolleges_test',
            'conditional' => false,
        ],
        'library' => [
            'key' => 'library',
            'role' => 'db_owner',
            'github' => 'Hdjrz1/libraryactscollegeseduph',
            'dir' => 'libraryactscollegeseduph',
            'tst_base_url' => 'https://tst-library.actscolleges.edu.ph',
            'tst_health_url' => 'https://tst-library.actscolleges.edu.ph/api/health.php',
            'db_target' => 'actscolleges_library_test',
            'conditional' => false,
        ],
        'student' => [
            'key' => 'student',
            'role' => 'non_db_owner',
            'github' => 'Hdjrz1/student-actscollegeseduph',
            'dir' => 'student-actscollegeseduph',
            'tst_base_url' => 'https://tst-student.actscolleges.edu.ph',
            'tst_health_url' => 'https://tst-student.actscolleges.edu.ph/api/health.php',
            'db_target' => null,
            'conditional' => false,
        ],
        'parent' => [
            'key' => 'parent',
            'role' => 'non_db_owner',
            'github' => 'Hdjrz1/parent-actscollegeseduph',
            'dir' => 'parent-actscollegeseduph',
            'tst_base_url' => 'https://tst-parent.actscolleges.edu.ph',
            'tst_health_url' => 'https://tst-parent.actscolleges.edu.ph/api/health.php',
            'db_target' => null,
            'conditional' => false,
        ],
        'admission' => [
            'key' => 'admission',
            'role' => 'non_db_owner',
            'github' => 'Hdjrz1/admissionactscollegeseduph',
            'dir' => 'admissionactscollegeseduph',
            'tst_base_url' => 'https://tst-admission.actscolleges.edu.ph',
            'tst_health_url' => 'https://tst-admission.actscolleges.edu.ph/api/health.php',
            'db_target' => null,
            'conditional' => false,
        ],
        'public' => [
            'key' => 'public',
            'role' => 'non_db_owner',
            'github' => 'Hdjrz1/actscollegeseduph',
            'dir' => 'actscollegeseduph',
            'tst_base_url' => 'https://tst.actscolleges.edu.ph',
            'tst_health_url' => 'https://tst.actscolleges.edu.ph/api/health.php',
            'db_target' => null,
            'conditional' => false,
        ],
        'careers' => [
            'key' => 'careers',
            'role' => 'non_db_owner',
            'github' => 'Hdjrz1/careersactcollegeseduph',
            'dir' => 'careersactcollegeseduph',
            'tst_base_url' => 'https://tst-careers.actscolleges.edu.ph',
            'tst_health_url' => 'https://tst-careers.actscolleges.edu.ph/api/health.php',
            'db_target' => null,
            'conditional' => false,
        ],
        'rfid' => [
            'key' => 'rfid',
            'role' => 'conditional_edge',
            'github' => 'Hdjrz1/actscolleges-rfid',
            'dir' => 'actscolleges-rfid',
            'tst_base_url' => 'https://tst-rfid.actscolleges.edu.ph',
            'tst_health_url' => 'https://tst-rfid.actscolleges.edu.ph/health',
            'db_target' => null,
            'conditional' => true,
        ],
    ];
}

/**
 * @return array<string, mixed>
 */
function manifest_default_tst_safety_contract(): array
{
    return [
        'isolated_db_targets' => ['actscolleges_test', 'actscolleges_library_test'],
        'canonical_campuses' => ['Main', 'Annex A', 'Annex B'],
        'qa_account_prefix' => 'QA-',
        'qa_roles' => ['admin', 'registrar', 'faculty', 'librarian', 'student', 'parent', 'applicant'],
        'messaging_whitelists' => [
            'macrokiosk_sms_whitelist' => true,
            'smtp_qa_whitelist' => true,
            'source_ticket' => 'SCRUM-516',
        ],
        'google_sandbox_targets' => [
            'classroom' => 'qa_sandbox',
            'forms' => 'qa_sandbox',
            'meet' => 'qa_sandbox',
        ],
    ];
}

/**
 * @param array<string, mixed> $contract
 * @return array{ok: bool, errors: list<string>}
 */
function manifest_validate_tst_safety(array $contract): array
{
    $errors = [];
    $dbs = $contract['isolated_db_targets'] ?? [];
    if (!is_array($dbs) || $dbs !== ['actscolleges_test', 'actscolleges_library_test']) {
        $errors[] = 'isolated_db_targets must strictly be [actscolleges_test, actscolleges_library_test].';
    }

    $campuses = $contract['canonical_campuses'] ?? [];
    if (!is_array($campuses) || $campuses !== ['Main', 'Annex A', 'Annex B']) {
        $errors[] = 'canonical_campuses must strictly be [Main, Annex A, Annex B].';
    }

    if (($contract['qa_account_prefix'] ?? '') !== 'QA-') {
        $errors[] = 'qa_account_prefix must be QA-.';
    }

    $roles = $contract['qa_roles'] ?? [];
    if (!is_array($roles) || count($roles) === 0) {
        $errors[] = 'qa_roles must list seeded QA-* test roles.';
    }

    $msg = $contract['messaging_whitelists'] ?? [];
    if (!is_array($msg) || empty($msg['macrokiosk_sms_whitelist']) || empty($msg['smtp_qa_whitelist'])) {
        $errors[] = 'Macrokiosk SMS and SMTP QA whitelists (SCRUM-516) must be enabled for tst.';
    }

    $google = $contract['google_sandbox_targets'] ?? [];
    foreach (['classroom', 'forms', 'meet'] as $svc) {
        if (!is_array($google) || ($google[$svc] ?? '') !== 'qa_sandbox') {
            $errors[] = "Google {$svc} target must be qa_sandbox on tst.";
        }
    }

    return ['ok' => $errors === [], 'errors' => $errors];
}

/**
 * @param list<array{key: string, summary: string, status: string, repos: list<string>}> $stories
 * @return array{direct: list<string>, adjacent: list<string>, critical_path: list<string>}
 */
function manifest_classify_blast_radius(array $stories): array
{
    $directMap = [];
    foreach ($stories as $story) {
        foreach ($story['repos'] as $repo) {
            $directMap[$repo] = true;
        }
    }
    $direct = array_keys($directMap);

    $adjacency = [
        'employee' => ['student', 'parent', 'admission', 'careers'],
        'library' => ['student', 'employee'],
        'student' => ['parent', 'employee'],
        'parent' => ['student'],
        'admission' => ['student', 'employee'],
        'careers' => ['employee', 'public'],
        'public' => ['admission', 'careers'],
        'rfid' => ['employee', 'student', 'parent'],
        'devsecops-templates' => ['employee', 'library', 'student', 'parent', 'admission', 'public', 'careers', 'rfid'],
    ];

    $adjacentMap = [];
    foreach ($direct as $repo) {
        foreach ($adjacency[$repo] ?? [] as $adj) {
            if (!isset($directMap[$adj])) {
                $adjacentMap[$adj] = true;
            }
        }
    }

    $criticalPath = [
        'SSOT DB migrations (employee: actscolleges_test, library: actscolleges_library_test)',
        'Auth / Session / 3-Campus RBAC (Main, Annex A, Annex B)',
        'Zero-leak /api/health.php probes & non-prod SMS/SMTP whitelists (SCRUM-516)',
        'Gate-2 dev -> tst PR evidence verification',
    ];

    return [
        'direct' => $direct,
        'adjacent' => array_keys($adjacentMap),
        'critical_path' => $criticalPath,
    ];
}

/**
 * @return array{ok: bool, message: string}
 */
function manifest_run_self_test(): array
{
    $registry = manifest_repo_registry();
    $keys = array_keys($registry);
    gate_assert($keys[0] === 'employee' && $keys[1] === 'library', 'DB-owners employee and library are ordered first');
    gate_assert($registry['careers']['tst_base_url'] === 'https://tst-careers.actscolleges.edu.ph', 'careers tst URL matches AC');
    gate_assert($registry['rfid']['conditional'] === true, 'rfid is marked conditional');

    $validSafety = manifest_validate_tst_safety(manifest_default_tst_safety_contract());
    gate_assert($validSafety['ok'], 'default tst safety contract passes');

    $badSafety = manifest_default_tst_safety_contract();
    $badSafety['isolated_db_targets'] = ['actscolleges_prod'];
    $badSafety['canonical_campuses'] = ['Main', 'Branch X'];
    $badSafetyRes = manifest_validate_tst_safety($badSafety);
    gate_assert(!$badSafetyRes['ok'] && count($badSafetyRes['errors']) >= 2, 'tst safety contract fails closed on prod DB and invalid campus');

    $blast = manifest_classify_blast_radius([
        ['key' => 'SCRUM-763', 'summary' => 'OPS-FACTORY', 'status' => 'In Review', 'repos' => ['employee']],
    ]);
    gate_assert($blast['direct'] === ['employee'], 'blast radius classifies direct repos');
    gate_assert(in_array('student', $blast['adjacent'], true), 'blast radius classifies adjacent shared consumers');
    gate_assert(count($blast['critical_path']) >= 3, 'blast radius includes critical path');

    return ['ok' => true, 'message' => 'PASS: build_sprint_manifest.php P1 self-test passed.'];
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $parsed = gate_parse_cli_options(array_slice($argv, 1));
    if (isset($parsed['options']['self-test'])) {
        $res = manifest_run_self_test();
        fwrite(STDOUT, $res['message'] . "\n");
        exit(0);
    }

    fwrite(STDERR, "Usage: php scripts/build_sprint_manifest.php --sprint=<id> [--workspace-root=<dir>] [--offline=<path>] | --self-test\n");
    exit(1);
}
