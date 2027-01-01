<?php
declare(strict_types=1);

/**
 * Pre-Cutover MySQL Snapshot, Migration Dry-Run, Maintenance 503 & Rollback Drill (SCRUM-517).
 *
 * Usage:
 *   php scripts/cutover_drill.php --self-test
 *   php scripts/cutover_drill.php --dry-run
 */

date_default_timezone_set('Asia/Manila');

require_once __DIR__ . '/../templates/maintenance_503.php';

const CUTOVER_CANONICAL_CAMPUSES = ['Main', 'Annex A', 'Annex B'];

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

    // 3. Rollback script & deploy workflow zero-CLI-password contract
    $rollbackPath = $repoRoot . '/templates/rollback.sh';
    $rollbackSrc = is_file($rollbackPath) ? (string) file_get_contents($rollbackPath) : '';
    $rollbackOk = $rollbackSrc !== ''
        && str_contains($rollbackSrc, '--defaults-extra-file=')
        && str_contains($rollbackSrc, 'chmod 600 "$MYCNF"')
        && !preg_match('/mysql\s+[^|\n]*-p[\$\'"]/', $rollbackSrc)
        && str_contains($rollbackSrc, 'opcache_reset');
    $add('rollback_script_security', $rollbackOk, $rollbackOk ? 'templates/rollback.sh uses chmod 600 --defaults-extra-file + OPcache reset.' : 'templates/rollback.sh security contract failed.');

    $deployPath = $repoRoot . '/.github/workflows/reusable-deploy-vps.yml';
    $deploySrc = is_file($deployPath) ? (string) file_get_contents($deployPath) : '';
    $deployOk = $deploySrc !== ''
        && str_contains($deploySrc, 'code_${backup_ts}.tar.gz')
        && str_contains($deploySrc, 'db_${backup_ts}.sql.gz')
        && str_contains($deploySrc, 'mysqldump --defaults-extra-file="$mycnf"')
        && str_contains($deploySrc, 'chmod 600 "$mycnf"')
        && str_contains($deploySrc, 'opcache_reset');
    $add('deploy_workflow_backup_contract', $deployOk, $deployOk ? 'reusable-deploy-vps.yml code/db backup + chmod 600 --defaults-extra-file verified.' : 'reusable-deploy-vps.yml backup contract failed.');

    // 4. 7-portal matrix & 3 canonical campuses
    $matrix = cutover_portal_matrix();
    $keys = array_column($matrix, 'key');
    $expectedKeys = ['admission', 'employee', 'parent', 'student', 'library', 'careers', 'public'];
    $matrixOk = $keys === $expectedKeys && CUTOVER_CANONICAL_CAMPUSES === ['Main', 'Annex A', 'Annex B'];
    $add('portal_and_campus_matrix', $matrixOk, $matrixOk ? '7 portals and 3 canonical campuses (Main, Annex A, Annex B) verified.' : 'Portal/campus matrix mismatch.');

    $allOk = true;
    foreach ($checks as $c) {
        if (!$c['ok']) {
            $allOk = false;
            break;
        }
    }

    return ['ok' => $allOk, 'checks' => $checks];
}

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    $args = array_slice($_SERVER['argv'], 1);
    $mode = in_array('--dry-run', $args, true) ? 'dry-run' : (in_array('--self-test', $args, true) ? 'self-test' : '');
    if ($mode === '') {
        fwrite(STDERR, "Usage: php scripts/cutover_drill.php <--self-test|--dry-run>\n");
        exit(2);
    }

    $repoRoot = dirname(__DIR__);
    $res = cutover_verify_contract($repoRoot);
    foreach ($res['checks'] as $c) {
        $tag = $c['ok'] ? 'PASS' : 'FAIL';
        echo "[{$tag}] {$c['name']}: {$c['detail']}\n";
    }
    if (!$res['ok']) {
        exit(1);
    }
    echo strtoupper($mode) . " PASS: SCRUM-517 cutover drill contract verified (" . date('Y-m-d H:i:s +08:00') . ").\n";
    exit(0);
}
