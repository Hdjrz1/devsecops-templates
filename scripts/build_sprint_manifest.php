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
            'tst_base_url' => 'https://tst.employee.actscolleges.edu.ph',
            'tst_health_url' => 'https://tst.employee.actscolleges.edu.ph/api/health.php',
            'db_target' => 'actscolleges_test',
            'conditional' => false,
        ],
        'library' => [
            'key' => 'library',
            'role' => 'db_owner',
            'github' => 'Hdjrz1/libraryactscollegeseduph',
            'dir' => 'libraryactscollegeseduph',
            'tst_base_url' => 'https://tst.library.actscolleges.edu.ph',
            'tst_health_url' => 'https://tst.library.actscolleges.edu.ph/api/health.php',
            'db_target' => 'actscolleges_library_test',
            'conditional' => false,
        ],
        'student' => [
            'key' => 'student',
            'role' => 'non_db_owner',
            'github' => 'Hdjrz1/student-actscollegeseduph',
            'dir' => 'student-actscollegeseduph',
            'tst_base_url' => 'https://tst.student.actscolleges.edu.ph',
            'tst_health_url' => 'https://tst.student.actscolleges.edu.ph/api/health.php',
            'db_target' => null,
            'conditional' => false,
        ],
        'parent' => [
            'key' => 'parent',
            'role' => 'non_db_owner',
            'github' => 'Hdjrz1/parent-actscollegeseduph',
            'dir' => 'parent-actscollegeseduph',
            'tst_base_url' => 'https://tst.parent.actscolleges.edu.ph',
            'tst_health_url' => 'https://tst.parent.actscolleges.edu.ph/api/health.php',
            'db_target' => null,
            'conditional' => false,
        ],
        'admission' => [
            'key' => 'admission',
            'role' => 'non_db_owner',
            'github' => 'Hdjrz1/admissionactscollegeseduph',
            'dir' => 'admissionactscollegeseduph',
            'tst_base_url' => 'https://tst.admission.actscolleges.edu.ph',
            'tst_health_url' => 'https://tst.admission.actscolleges.edu.ph/api/health.php',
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
            'tst_base_url' => 'https://tst.careers.actscolleges.edu.ph',
            'tst_health_url' => 'https://tst.careers.actscolleges.edu.ph/api/health.php',
            'db_target' => null,
            'conditional' => false,
        ],
        'rfid' => [
            'key' => 'rfid',
            'role' => 'conditional_edge',
            'github' => 'Hdjrz1/actscolleges-rfid',
            'dir' => 'actscolleges-rfid',
            'tst_base_url' => 'https://tst.rfid.actscolleges.edu.ph',
            'tst_health_url' => 'https://tst.rfid.actscolleges.edu.ph/health',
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
 * @return list<array{key: string, summary: string, status: string, repos: list<string>}>
 */
function manifest_filter_verified_stories(array $rawIssues): array
{
    $allowed = ['in review', 'uat test'];
    $stories = [];
    foreach ($rawIssues as $issue) {
        $fields = is_array($issue['fields'] ?? null) ? $issue['fields'] : [];
        $status = trim((string) ($fields['status']['name'] ?? ''));
        if (!in_array(strtolower($status), $allowed, true)) {
            continue;
        }
        $key = strtoupper(trim((string) ($issue['key'] ?? '')));
        $summary = trim((string) ($fields['summary'] ?? ''));
        $desc = gate_adf_to_text($fields['description'] ?? '');
        $labels = is_array($fields['labels'] ?? null) ? array_map('strval', $fields['labels']) : [];
        $repos = gate_infer_repos($summary, $desc, $labels);
        $stories[] = [
            'key' => $key,
            'summary' => $summary,
            'status' => $status,
            'repos' => $repos,
        ];
    }
    return $stories;
}

/**
 * @return array{ok: bool, source: string, stories: list<array{key: string, summary: string, status: string, repos: list<string>}>, error: string}
 */
function manifest_fetch_verified_stories(string $sprintId, ?string $offlinePath = null): array
{
    $issues = [];
    $source = '';
    $cfg = gate_load_jira_config();

    if ($offlinePath === null && $cfg['configured'] && ctype_digit($sprintId)) {
        $startAt = 0;
        $maxResults = 100;
        $ok = true;
        do {
            $url = "{$cfg['JIRA_BASE_URL']}/rest/agile/1.0/sprint/" . rawurlencode($sprintId)
                . "/issue?fields=summary,status,description,labels&startAt={$startAt}&maxResults={$maxResults}";
            $res = gate_http_request('GET', $url, $cfg);
            if (!$res['ok'] || !is_array($res['body'])) {
                $ok = false;
                $issues = [];
                break;
            }
            $batch = is_array($res['body']['issues'] ?? null) ? $res['body']['issues'] : [];
            $issues = array_merge($issues, $batch);
            $total = (int) ($res['body']['total'] ?? count($issues));
            $startAt += count($batch);
        } while ($batch !== [] && $startAt < $total);
        if ($ok) {
            $source = 'live Jira';
        }
    }

    if ($source === '') {
        $fallback = $offlinePath ?: dirname(__DIR__) . "/docs/jira-board/sprints/sprint-{$sprintId}.md";
        if (!is_file($fallback)) {
            return ['ok' => false, 'source' => '', 'stories' => [], 'error' => "Live Jira unavailable and offline file not found: {$fallback}"];
        }
        $issues = gate_parse_offline_sprint_md((string) file_get_contents($fallback));
        $source = "offline: {$fallback}";
    }

    return [
        'ok' => true,
        'source' => $source,
        'stories' => manifest_filter_verified_stories($issues),
        'error' => '',
    ];
}

function manifest_resolve_dev_sha(string $repoDir, string $workspaceRoot, string $githubSlug = ''): ?string
{
    $root = rtrim($workspaceRoot, "\\/");
    $path = $root . '/' . $repoDir;
    if (!is_dir($path . '/.git') && $githubSlug !== '' && is_dir($root)) {
        // Fallback: match sibling git clones whose origin remote points to $githubSlug.
        foreach (glob($root . '/*', GLOB_ONLYDIR) ?: [] as $cand) {
            if (!is_dir($cand . '/.git')) {
                continue;
            }
            $rem = gate_exec_git($cand, ['remote', 'get-url', 'origin']);
            if ($rem['code'] === 0 && stripos(trim($rem['stdout']), $githubSlug) !== false) {
                $path = $cand;
                break;
            }
        }
    }
    if (!is_dir($path . '/.git')) {
        return null;
    }
    foreach (['origin/dev', 'dev', 'HEAD'] as $ref) {
        $git = gate_exec_git($path, ['rev-parse', $ref]);
        if ($git['code'] === 0 && preg_match('/^[0-9a-f]{40}$/i', trim($git['stdout'])) === 1) {
            return strtolower(trim($git['stdout']));
        }
    }
    return null;
}

/**
 * @param list<array{key: string, summary: string, status: string, repos: list<string>}> $stories
 * @param array<string, mixed>|null $safetyContract
 * @return array{ok: bool, errors: list<string>, manifest: array<string, mixed>}
 */
function manifest_build(string $sprintId, array $stories, string $workspaceRoot, ?array $safetyContract = null): array
{
    $safety = $safetyContract ?? manifest_default_tst_safety_contract();
    $safetyCheck = manifest_validate_tst_safety($safety);
    if (!$safetyCheck['ok']) {
        return ['ok' => false, 'errors' => $safetyCheck['errors'], 'manifest' => []];
    }

    $blast = manifest_classify_blast_radius($stories);
    $storyKeysByRepo = [];
    foreach ($stories as $s) {
        foreach ($s['repos'] as $r) {
            $storyKeysByRepo[$r][] = $s['key'];
        }
    }
    $includeRfid = isset($storyKeysByRepo['rfid']);

    $orderedRepos = [];
    foreach (manifest_repo_registry() as $key => $meta) {
        if ($meta['conditional'] && !$includeRfid) {
            continue;
        }
        $orderedRepos[] = [
            'order' => count($orderedRepos) + 1,
            'key' => $meta['key'],
            'role' => $meta['role'],
            'github' => $meta['github'],
            'dev_commit_sha' => manifest_resolve_dev_sha($meta['dir'], $workspaceRoot, $meta['github']),
            'tst_base_url' => $meta['tst_base_url'],
            'tst_health_url' => $meta['tst_health_url'],
            'db_target' => $meta['db_target'],
            'story_keys' => $storyKeysByRepo[$key] ?? [],
        ];
    }

    return [
        'ok' => true,
        'errors' => [],
        'manifest' => [
            'sprint_id' => $sprintId,
            'manila_prepared_at' => date('c'),
            'verified_story_count' => count($stories),
            'verified_stories' => $stories,
            'ordered_repositories' => $orderedRepos,
            'blast_radius' => $blast,
            'tst_safety_contract' => $safety,
        ],
    ];
}

/**
 * @param array<string, mixed> $manifest
 */
function manifest_render_markdown(array $manifest): string
{
    $md = "# Sprint {$manifest['sprint_id']} Migration Manifest (`dev -> tst`)\n\n";
    $md .= "- **Prepared At (Asia/Manila):** `{$manifest['manila_prepared_at']}`\n";
    $md .= "- **Verified Stories (`In Review` / `UAT Test`):** {$manifest['verified_story_count']}\n\n";

    $md .= "## Ordered Repositories\n\n";
    $md .= "| # | Repo | Role | `dev` SHA | `tst` Health URL | DB Target | Stories |\n";
    $md .= "|---|---|---|---|---|---|---|\n";
    foreach ($manifest['ordered_repositories'] as $r) {
        $sha = $r['dev_commit_sha'] ? substr((string) $r['dev_commit_sha'], 0, 7) : 'N/A';
        $db = $r['db_target'] ?? '-';
        $stories = $r['story_keys'] !== [] ? implode(', ', $r['story_keys']) : '-';
        $md .= "| {$r['order']} | `{$r['github']}` | `{$r['role']}` | `{$sha}` | {$r['tst_health_url']} | `{$db}` | {$stories} |\n";
    }

    $blast = $manifest['blast_radius'];
    $md .= "\n## 3-Tier Blast Radius\n\n";
    $md .= "- **Direct:** " . ($blast['direct'] !== [] ? implode(', ', $blast['direct']) : 'None') . "\n";
    $md .= "- **Adjacent:** " . ($blast['adjacent'] !== [] ? implode(', ', $blast['adjacent']) : 'None') . "\n";
    $md .= "- **Critical Path:**\n";
    foreach ($blast['critical_path'] as $cp) {
        $md .= "  - {$cp}\n";
    }

    $safety = $manifest['tst_safety_contract'];
    $md .= "\n## `tst` Environment Safety Contract\n\n";
    $md .= "- **Isolated DB Targets:** `" . implode('`, `', $safety['isolated_db_targets']) . "`\n";
    $md .= "- **Canonical Campuses:** " . implode(', ', $safety['canonical_campuses']) . "\n";
    $md .= "- **QA Account Prefix:** `{$safety['qa_account_prefix']}` (" . implode(', ', $safety['qa_roles']) . ")\n";
    $md .= "- **Messaging Whitelists (SCRUM-516):** Macrokiosk SMS = true, SMTP QA = true\n";
    $md .= "- **Google Sandbox Targets:** Classroom/Forms/Meet = `qa_sandbox`\n";

    return $md;
}

/**
 * @return array{ok: bool, message: string}
 */
function manifest_run_self_test(): array
{
    $registry = manifest_repo_registry();
    $keys = array_keys($registry);
    gate_assert($keys[0] === 'employee' && $keys[1] === 'library', 'DB-owners employee and library are ordered first');
    gate_assert($registry['careers']['tst_base_url'] === 'https://tst.careers.actscolleges.edu.ph', 'careers tst URL matches live DNS');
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

    $filtered = manifest_filter_verified_stories([
        ['key' => 'SCRUM-801', 'fields' => ['summary' => 'employee DB', 'status' => ['name' => 'In Review'], 'description' => '', 'labels' => []]],
        ['key' => 'SCRUM-802', 'fields' => ['summary' => 'student UI', 'status' => ['name' => 'In Progress'], 'description' => '', 'labels' => []]],
        ['key' => 'SCRUM-803', 'fields' => ['summary' => 'careers page', 'status' => ['name' => 'UAT Test'], 'description' => '', 'labels' => []]],
    ]);
    gate_assert(count($filtered) === 2 && $filtered[0]['key'] === 'SCRUM-801' && $filtered[1]['key'] === 'SCRUM-803', 'filters strictly In Review and UAT Test stories');

    $builtNoRfid = manifest_build('99', $filtered, sys_get_temp_dir());
    gate_assert($builtNoRfid['ok'], 'manifest_build succeeds with valid safety contract');
    $repoKeysNoRfid = array_column($builtNoRfid['manifest']['ordered_repositories'], 'key');
    gate_assert($repoKeysNoRfid === ['employee', 'library', 'student', 'parent', 'admission', 'public', 'careers'], 'omits conditional rfid when not targeted');

    $withRfid = array_merge($filtered, [['key' => 'SCRUM-804', 'summary' => 'rfid gate', 'status' => 'In Review', 'repos' => ['rfid']]]);
    $builtWithRfid = manifest_build('99', $withRfid, sys_get_temp_dir());
    $repoKeysWithRfid = array_column($builtWithRfid['manifest']['ordered_repositories'], 'key');
    gate_assert(end($repoKeysWithRfid) === 'rfid', 'includes conditional rfid last when targeted');

    $md = manifest_render_markdown($builtWithRfid['manifest']);
    gate_assert(str_contains($md, 'Sprint 99 Migration Manifest') && str_contains($md, 'actscolleges_test'), 'renders markdown manifest');

    return ['ok' => true, 'message' => 'PASS: build_sprint_manifest.php self-test passed (contract + ordering + blast-radius + safety + markdown).'];
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $parsed = gate_parse_cli_options(array_slice($argv, 1));
    if (isset($parsed['options']['self-test'])) {
        $res = manifest_run_self_test();
        fwrite(STDOUT, $res['message'] . "\n");
        exit(0);
    }

    $sprintId = is_string($parsed['options']['sprint'] ?? null) ? trim($parsed['options']['sprint']) : '';
    if ($sprintId === '') {
        fwrite(STDERR, "Usage: php scripts/build_sprint_manifest.php --sprint=<id> [--workspace-root=<dir>] [--offline=<path>] | --self-test\n");
        exit(1);
    }

    $workspaceRoot = is_string($parsed['options']['workspace-root'] ?? null)
        ? $parsed['options']['workspace-root']
        : dirname(__DIR__, 2);
    $offlinePath = is_string($parsed['options']['offline'] ?? null) ? $parsed['options']['offline'] : null;

    $fetched = manifest_fetch_verified_stories($sprintId, $offlinePath);
    if (!$fetched['ok']) {
        fwrite(STDERR, "MANIFEST FAIL: {$fetched['error']}\n");
        exit(1);
    }

    $built = manifest_build($sprintId, $fetched['stories'], $workspaceRoot);
    if (!$built['ok']) {
        foreach ($built['errors'] as $err) {
            fwrite(STDERR, "SAFETY CONTRACT FAIL: {$err}\n");
        }
        exit(1);
    }

    $outDir = dirname(__DIR__) . '/docs/releases';
    if (!is_dir($outDir) && !mkdir($outDir, 0755, true) && !is_dir($outDir)) {
        fwrite(STDERR, "MANIFEST FAIL: Could not create {$outDir}\n");
        exit(1);
    }

    $jsonPath = "{$outDir}/sprint-{$sprintId}-manifest.json";
    $mdPath = "{$outDir}/sprint-{$sprintId}-manifest.md";
    file_put_contents($jsonPath, json_encode($built['manifest'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    file_put_contents($mdPath, manifest_render_markdown($built['manifest']));

    fwrite(STDOUT, "MANIFEST PASS: Generated {$jsonPath} and {$mdPath} from {$fetched['source']} ({$built['manifest']['verified_story_count']} verified stories).\n");
    exit(0);
}
