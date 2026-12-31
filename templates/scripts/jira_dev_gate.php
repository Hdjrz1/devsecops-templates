<?php
declare(strict_types=1);
// Thin forwarding stub synced from Hdjrz1/devsecops-templates (SCRUM-762).
$ref = (string) (getenv('ACTS_DEVSECOPS_REF') ?: 'v1');
if (preg_match('/^[A-Za-z0-9._-]+$/', $ref) !== 1) { fwrite(STDERR, "GATE STUB ERROR: Invalid ACTS_DEVSECOPS_REF.\n"); exit(1); }
$envDir = trim((string) (getenv('ACTS_DEVSECOPS_TEMPLATES_DIR') ?: ''));
$candidates = array_filter([$envDir !== '' ? rtrim($envDir, "\\/") . '/scripts/jira_dev_gate.php' : '', dirname(__DIR__) . '/.devsecops-templates/scripts/jira_dev_gate.php', dirname(__DIR__, 2) . '/devsecops-templates/scripts/jira_dev_gate.php', dirname(__DIR__, 2) . '/scripts/jira_dev_gate.php']);
$runner = current(array_filter($candidates, 'is_file')) ?: null;
if ($runner === null) {
    $cache = sys_get_temp_dir() . '/acts-gate-' . hash('sha256', __DIR__) . '-' . $ref . '.php';
    if (!is_file($cache) || getenv('ACTS_DEVSECOPS_REFRESH') === '1' || (time() - (int) filemtime($cache)) > 3600) {
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true], 'http' => ['timeout' => 15, 'user_agent' => 'acts-gate-stub/1.0']]);
        $code = @file_get_contents("https://raw.githubusercontent.com/Hdjrz1/devsecops-templates/{$ref}/scripts/jira_dev_gate.php", false, $ctx);
        if (!is_string($code) || !str_starts_with($code, '<?php')) { fwrite(STDERR, "GATE STUB ERROR: Failed to fetch jira_dev_gate.php@{$ref}.\n"); exit(1); }
        $tmp = $cache . '.' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $code) === false || !@chmod($tmp, 0600) || !@rename($tmp, $cache)) { @unlink($tmp); fwrite(STDERR, "GATE STUB ERROR: Cache write failed.\n"); exit(1); }
    }
    $runner = $cache;
}
if (!defined('ACTS_JIRA_GATE_FORWARDED')) { define('ACTS_JIRA_GATE_FORWARDED', true); }
require $runner;
