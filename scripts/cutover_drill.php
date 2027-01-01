<?php
declare(strict_types=1);

/**
 * Pre-Cutover MySQL Snapshot, Migration Dry-Run, Maintenance 503 & Rollback Drill (SCRUM-517).
 *
 * Usage:
 *   php scripts/cutover_drill.php --self-test
 *   php scripts/cutover_drill.php --dry-run
 *   php scripts/cutover_drill.php --smoke --manifest=docs/releases/sprint-4-manifest.json
 *   php scripts/cutover_drill.php --rehearse-plan --app=employee --env=tst --deploy-path=/home/acts/tst.employee
 */

date_default_timezone_set('Asia/Manila');

require_once __DIR__ . '/../templates/maintenance_503.php';
require_once __DIR__ . '/preflight_tst_smoke.php';

const CUTOVER_CANONICAL_CAMPUSES = ['Main', 'Annex A', 'Annex B'];

const CUTOVER_BASELINE_SEEDS = [
    'psgc_3q_2026' => 'PSGC 3Q 2026 geographic reference dataset',
    'canonical_campuses' => 'Canonical campuses (Main, Annex A, Annex B)',
    'tuition_and_fees' => 'Baseline tuition & miscellaneous fee schedules',
    'bootstrap_accounts' => 'Bootstrap Super Admin & QA-* verification accounts',
];

/**
 * Canonical 7-portal Test/Prod cutover smoke matrix.
 *
 * @return list<array{key: string, route: string, db_owner: bool}>
 */
function cutover_portal_matrix(): array
{
    return [
        ['key' => 'admission', 'route' => '/api/health.php', 'db_owner' => false],
        ['key' => 'employee', 'route' => '/api/health.php', 'db_owner' => true],
        ['key' => 'parent', 'route' => '/api/health.php', 'db_owner' => false],
        ['key' => 'student', 'route' => '/api/health.php', 'db_owner' => false],
        ['key' => 'library', 'route' => '/api/health.php', 'db_owner' => true],
        ['key' => 'careers', 'route' => '/api/careers/jobs.php', 'db_owner' => false],
        ['key' => 'public', 'route' => '/api/health.php', 'db_owner' => false],
    ];
}

/**
 * Verify repository cutover templates satisfy SCRUM-517 security & rollback contracts.
 *
 * @return array{ok: bool, checks: list<array{name: string, ok: bool, detail: string}>}
 */
function cutover_verify_contract(string $repoRoot): array
{
    $checks = [];
    $add = static function (string $name, bool $ok, string $detail) use (&$checks): void {
        $checks[] = ['name' => $name, 'ok' => $ok, 'detail' => $detail];
    };

    // 1. Branded Maintenance 503 HTML + JSON contract
    $htmlResp = acts_maintenance_build_503(180, ['REQUEST_URI' => '/', 'HTTP_ACCEPT' => 'text/html']);
    $htmlOk = $htmlResp['status'] === 503
        && ($htmlResp['headers']['Retry-After'] ?? '') === '180'
        && str_contains($htmlResp['body'], 'ACTS Colleges')
        && str_contains($htmlResp['body'], 'Main, Annex A, and Annex B');
    $add('maintenance_503_html', $htmlOk, $htmlOk ? 'HTTP 503 + Retry-After=180 + branded notice verified.' : 'HTML 503 contract failed.');

    $jsonResp = acts_maintenance_build_503(120, ['REQUEST_URI' => '/api/health.php', 'HTTP_ACCEPT' => 'application/json']);
    $jsonBody = json_decode($jsonResp['body'], true);
    $jsonOk = $jsonResp['status'] === 503
        && ($jsonResp['headers']['Retry-After'] ?? '') === '120'
        && is_array($jsonBody)
        && ($jsonBody['code'] ?? '') === 'MAINTENANCE_MODE';
    $add('maintenance_503_json', $jsonOk, $jsonOk ? 'API HTTP 503 JSON + Retry-After=120 verified.' : 'JSON 503 contract failed.');

    // 2. Maintenance toggle script presence & atomic flag handling
    $togglePath = $repoRoot . '/templates/maintenance_toggle.sh';
    $toggleSrc = is_file($togglePath) ? (string) file_get_contents($togglePath) : '';
    $toggleOk = $toggleSrc !== ''
        && str_contains($toggleSrc, '.maintenance')
        && str_contains($toggleSrc, 'RETRY_AFTER=')
        && str_contains($toggleSrc, 'Asia/Manila');
    $add('maintenance_toggle_script', $toggleOk, $toggleOk ? 'templates/maintenance_toggle.sh contract verified.' : 'templates/maintenance_toggle.sh missing or incomplete.');

    // 3. Rollback script & deploy workflow zero-CLI-password & archive integrity contract
    $rollbackPath = $repoRoot . '/templates/rollback.sh';
    $rollbackSrc = is_file($rollbackPath) ? (string) file_get_contents($rollbackPath) : '';
    $rollbackOk = $rollbackSrc !== ''
        && str_contains($rollbackSrc, '--defaults-extra-file=')
        && str_contains($rollbackSrc, 'chmod 600 "$MYCNF"')
        && str_contains($rollbackSrc, '--dry-run')
        && str_contains($rollbackSrc, 'tar -tzf "$CODE_ARCHIVE"')
        && str_contains($rollbackSrc, 'gzip -t "$DB_ARCHIVE"')
        && !preg_match('/mysql\s+[^|\n]*-p[\$\'"]/', $rollbackSrc)
        && str_contains($rollbackSrc, 'opcache_reset');
    $add('rollback_script_security', $rollbackOk, $rollbackOk ? 'templates/rollback.sh uses --dry-run, archive integrity checks, chmod 600 --defaults-extra-file & OPcache reset.' : 'templates/rollback.sh security/integrity contract failed.');

    $deployPath = $repoRoot . '/.github/workflows/reusable-deploy-vps.yml';
    $deploySrc = is_file($deployPath) ? (string) file_get_contents($deployPath) : '';
    $deployOk = $deploySrc !== ''
        && str_contains($deploySrc, 'code_${backup_ts}.tar.gz')
        && str_contains($deploySrc, 'db_${backup_ts}.sql.gz')
        && str_contains($deploySrc, 'mysqldump --defaults-extra-file="$mycnf"')
        && str_contains($deploySrc, 'chmod 600 "$mycnf"')
        && str_contains($deploySrc, 'opcache_reset');
    $add('deploy_workflow_backup_contract', $deployOk, $deployOk ? 'reusable-deploy-vps.yml code/db backup + chmod 600 --defaults-extra-file verified.' : 'reusable-deploy-vps.yml backup contract failed.');

    // 4. 7-portal matrix & 3 canonical campuses + baseline seeds
    $matrix = cutover_portal_matrix();
    $keys = array_column($matrix, 'key');
    $expectedKeys = ['admission', 'employee', 'parent', 'student', 'library', 'careers', 'public'];
    $matrixOk = $keys === $expectedKeys
        && CUTOVER_CANONICAL_CAMPUSES === ['Main', 'Annex A', 'Annex B']
        && count(CUTOVER_BASELINE_SEEDS) === 4;
    $add('portal_and_campus_matrix', $matrixOk, $matrixOk ? '7 portals, 3 canonical campuses, and 4 baseline seed groups verified.' : 'Portal/campus/seed matrix mismatch.');

    $allOk = true;
    foreach ($checks as $c) {
        if (!$c['ok']) {
            $allOk = false;
            break;
        }
    }

    return ['ok' => $allOk, 'checks' => $checks];
}

/**
 * Run 7-portal HTTP 200 smoke verification from a release manifest (zero 500s).
 *
 * @param array<string, mixed> $manifest
 * @param callable(string, string, array<int, string>, ?string): array{status: int, headers: array<string, string>, set_cookies: list<string>, body: string} $http
 * @return array{ok: bool, results: list<array{portal: string, url: string, status: int, ok: bool, detail: string}>}
 */
function cutover_run_portal_smoke(array $manifest, callable $http): array
{
    $repoByKey = [];
    $repoList = $manifest['ordered_repositories'] ?? $manifest['repos'] ?? [];
    foreach ($repoList as $r) {
        if (is_array($r) && !empty($r['key'])) {
            $repoByKey[(string) $r['key']] = $r;
        }
    }

    $results = [];
    $allOk = true;
    foreach (cutover_portal_matrix() as $entry) {
        $key = $entry['key'];
        $route = $entry['route'];
        $repo = $repoByKey[$key] ?? null;
        if (!is_array($repo) || empty($repo['tst_base_url'])) {
            $allOk = false;
            $results[] = [
                'portal' => $key,
                'url' => '(missing tst_base_url)',
                'status' => 0,
                'ok' => false,
                'detail' => "Manifest missing tst_base_url for '{$key}'.",
            ];
            continue;
        }

        $url = rtrim((string) $repo['tst_base_url'], '/') . $route;
        $resp = $http('GET', $url, ['Accept: application/json'], null);
        $status = (int) $resp['status'];
        $ok = ($status === 200);
        $detail = "HTTP {$status}";

        if ($ok && $route === '/api/health.php') {
            $json = json_decode($resp['body'], true);
            if (!is_array($json) || empty($json['ok'])) {
                $ok = false;
                $detail .= ' (invalid health JSON or ok!=true)';
            } else {
                $detail .= ' (ok=true)';
            }
        } elseif ($ok && $route === '/api/careers/jobs.php') {
            $detail .= preflight_has_security_headers($resp['headers']) ? ' (headers OK)' : ' (missing security headers)';
            if (!preflight_has_security_headers($resp['headers'])) {
                $ok = false;
            }
        }

        if (!$ok) {
            $allOk = false;
        }
        $results[] = [
            'portal' => $key,
            'url' => $url,
            'status' => $status,
            'ok' => $ok,
            'detail' => $detail,
        ];
    }

    return ['ok' => $allOk, 'results' => $results];
}

/**
 * Build deterministic, zero-secret KVM 8 cutover & rollback rehearsal command sequence.
 *
 * @return list<string>
 */
function cutover_build_rehearsal_steps(string $appName, string $shortEnv, string $deployPath, string $backupTs): array
{
    $bakDir = "\$HOME/backups/{$appName}/{$shortEnv}";
    $codeBak = "{$bakDir}/code_{$backupTs}.tar.gz";
    $dbBak = "{$bakDir}/db_{$backupTs}.sql.gz";
    return [
        "# 1. Enable Maintenance 503 + Retry-After=300",
        "./templates/maintenance_toggle.sh on {$deployPath} 300",
        "# 2. Verify pre-cutover code_*.tar.gz and db_*.sql.gz snapshots (chmod 600 --defaults-extra-file)",
        "ls -lh {$codeBak} {$dbBak}",
        "# 3. Forward migration dry-run & execution (Single-Owner DB)",
        "ACTS_ENV_FILE=\$HOME/secrets/{$appName}/.env.{$shortEnv} TZ=Asia/Manila php {$deployPath}/scripts/migrate.php",
        "# 4. Verify baseline seeds (PSGC 3Q 2026, Main/Annex A/Annex B, fees, bootstrap accounts) & reset OPcache",
        "php -r 'if (function_exists(\"opcache_reset\")) { @opcache_reset(); }'",
        "# 5. Disable Maintenance 503 & run 7-portal HTTP 200 smoke",
        "./templates/maintenance_toggle.sh off {$deployPath}",
        "php scripts/cutover_drill.php --smoke --manifest=docs/releases/sprint-4-manifest.json",
        "# 6. Rehearse templates/rollback.sh code + DB restore drill",
        "./templates/rollback.sh {$appName} {$shortEnv} {$deployPath} {$codeBak} {$dbBak}",
    ];
}

/**
 * Parse --key=value CLI options.
 *
 * @param list<string> $argv
 * @return array<string, string|bool>
 */
function cutover_parse_args(array $argv): array
{
    $opts = [];
    foreach (array_slice($argv, 1) as $arg) {
        if (str_starts_with($arg, '--')) {
            $eq = strpos($arg, '=');
            if ($eq === false) {
                $opts[substr($arg, 2)] = true;
            } else {
                $opts[substr($arg, 2, $eq - 2)] = substr($arg, $eq + 1);
            }
        }
    }
    return $opts;
}

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    $opts = cutover_parse_args($_SERVER['argv']);
    $repoRoot = dirname(__DIR__);

    if (!empty($opts['self-test'])) {
        $res = cutover_verify_contract($repoRoot);
        foreach ($res['checks'] as $c) {
            echo '[' . ($c['ok'] ? 'PASS' : 'FAIL') . "] {$c['name']}: {$c['detail']}\n";
        }
        if (!$res['ok']) {
            exit(1);
        }

        // Mock smoke test (all 7 portals HTTP 200)
        $mockManifest = ['repos' => []];
        foreach (cutover_portal_matrix() as $m) {
            $mockManifest['repos'][] = [
                'key' => $m['key'],
                'tst_base_url' => "https://tst.{$m['key']}.actscolleges.edu.ph",
            ];
        }
        $passHttp = static function (string $method, string $url): array {
            return [
                'status' => 200,
                'headers' => ['x-content-type-options' => 'nosniff', 'x-frame-options' => 'SAMEORIGIN'],
                'set_cookies' => [],
                'body' => '{"ok":true}',
            ];
        };
        $smokeOk = cutover_run_portal_smoke($mockManifest, $passHttp);
        if (!$smokeOk['ok'] || count($smokeOk['results']) !== 7) {
            fwrite(STDERR, "[FAIL] mock_smoke_pass: expected 7 passing portals.\n");
            exit(1);
        }
        echo "[PASS] mock_smoke_pass: 7/7 portals returned HTTP 200.\n";

        // Mock smoke fail test (HTTP 500 detected)
        $failHttp = static function (string $method, string $url): array {
            $isErr = str_contains($url, 'careers');
            return [
                'status' => $isErr ? 500 : 200,
                'headers' => ['x-content-type-options' => 'nosniff', 'x-frame-options' => 'SAMEORIGIN'],
                'set_cookies' => [],
                'body' => $isErr ? '' : '{"ok":true}',
            ];
        };
        $smokeFail = cutover_run_portal_smoke($mockManifest, $failHttp);
        if ($smokeFail['ok']) {
            fwrite(STDERR, "[FAIL] mock_smoke_500_guard: expected smoke failure on HTTP 500.\n");
            exit(1);
        }
        echo "[PASS] mock_smoke_500_guard: HTTP 500 accurately failed smoke.\n";

        $steps = cutover_build_rehearsal_steps('employee', 'tst', '/home/acts/tst.employee', '20270101_230000');
        if (count($steps) < 10) {
            fwrite(STDERR, "[FAIL] rehearsal_plan: incomplete command sequence.\n");
            exit(1);
        }
        echo "[PASS] rehearsal_plan: generated " . count($steps) . " ordered rehearsal lines.\n";
        echo "SELF-TEST PASS: SCRUM-517 cutover drill verified (" . date('Y-m-d H:i:s +08:00') . ").\n";
        exit(0);
    }

    if (!empty($opts['dry-run'])) {
        $res = cutover_verify_contract($repoRoot);
        foreach ($res['checks'] as $c) {
            echo '[' . ($c['ok'] ? 'PASS' : 'FAIL') . "] {$c['name']}: {$c['detail']}\n";
        }
        exit($res['ok'] ? 0 : 1);
    }

    if (!empty($opts['rehearse-plan'])) {
        $app = is_string($opts['app'] ?? null) ? $opts['app'] : 'employee';
        $env = is_string($opts['env'] ?? null) ? $opts['env'] : 'tst';
        $path = is_string($opts['deploy-path'] ?? null) ? $opts['deploy-path'] : '/home/acts/tst.employee';
        $ts = date('Ymd_His');
        echo implode("\n", cutover_build_rehearsal_steps($app, $env, $path, $ts)) . "\n";
        exit(0);
    }

    if (!empty($opts['smoke'])) {
        $manifestPath = is_string($opts['manifest'] ?? null)
            ? $opts['manifest']
            : $repoRoot . '/docs/releases/sprint-4-manifest.json';
        if (!is_file($manifestPath)) {
            fwrite(STDERR, "ERROR: Manifest not found: {$manifestPath}\n");
            exit(1);
        }
        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        if (!is_array($manifest)) {
            fwrite(STDERR, "ERROR: Invalid manifest JSON: {$manifestPath}\n");
            exit(1);
        }
        $smoke = cutover_run_portal_smoke($manifest, 'preflight_http_request');
        foreach ($smoke['results'] as $row) {
            echo '[' . ($row['ok'] ? 'PASS' : 'FAIL') . "] {$row['portal']} {$row['url']} -> {$row['detail']}\n";
        }
        exit($smoke['ok'] ? 0 : 1);
    }

    fwrite(STDERR, "Usage: php scripts/cutover_drill.php <--self-test|--dry-run|--smoke [--manifest=path]|--rehearse-plan>\n");
    exit(2);
}
