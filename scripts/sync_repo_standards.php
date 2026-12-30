<?php
declare(strict_types=1);

/**
 * Syncs standard Bootstrap governance files from devsecops-templates into a target ACTS repo.
 *
 * Usage:
 *   php scripts/sync_repo_standards.php <target_repo_path> [--check]
 *   php scripts/sync_repo_standards.php --self-test
 */

date_default_timezone_set('Asia/Manila');

/**
 * @return array<string, array{src: string, lf: bool}>
 */
function standards_manifest(string $templatesRoot): array
{
    return [
        '.githooks/commit-msg' => [
            'src' => $templatesRoot . '/templates/githooks/commit-msg',
            'lf' => true,
        ],
        '.github/PULL_REQUEST_TEMPLATE.md' => [
            'src' => $templatesRoot . '/templates/PULL_REQUEST_TEMPLATE.md',
            'lf' => true,
        ],
        'CONSTRAINTS.md' => [
            'src' => $templatesRoot . '/templates/CONSTRAINTS.md',
            'lf' => true,
        ],
        'scripts/jira_dev_gate.php' => [
            'src' => $templatesRoot . '/templates/scripts/jira_dev_gate.php',
            'lf' => true,
        ],
    ];
}

/**
 * @return array{changed: list<string>, unchanged: list<string>, errors: list<string>}
 */
function sync_standards(string $templatesRoot, string $targetRepo, bool $checkOnly = false): array
{
    $changed = [];
    $unchanged = [];
    $errors = [];

    if (!is_dir($targetRepo)) {
        return ['changed' => [], 'unchanged' => [], 'errors' => ["Target repo directory not found: {$targetRepo}"]];
    }

    // Ensure .agents/rules exists without overwriting portal-specific rules (e.g. agent.md)
    $agentsRulesDir = rtrim($targetRepo, "\\/") . '/.agents/rules';
    if (!is_dir($agentsRulesDir)) {
        if ($checkOnly) {
            $changed[] = '.agents/rules/';
        } elseif (!mkdir($agentsRulesDir, 0755, true) && !is_dir($agentsRulesDir)) {
            $errors[] = "Failed to create directory: {$agentsRulesDir}";
        } else {
            $changed[] = '.agents/rules/';
        }
    }

    foreach (standards_manifest($templatesRoot) as $relDest => $spec) {
        if (!is_file($spec['src'])) {
            $errors[] = "Missing source template: {$spec['src']}";
            continue;
        }
        $content = (string) file_get_contents($spec['src']);
        if ($spec['lf']) {
            $content = str_replace("\r\n", "\n", $content);
        }

        $destPath = rtrim($targetRepo, "\\/") . '/' . $relDest;
        $existing = is_file($destPath) ? (string) file_get_contents($destPath) : null;
        if ($existing === $content) {
            $unchanged[] = $relDest;
            continue;
        }

        $changed[] = $relDest;
        if ($checkOnly) {
            continue;
        }

        $parent = dirname($destPath);
        if (!is_dir($parent) && !mkdir($parent, 0755, true) && !is_dir($parent)) {
            $errors[] = "Failed to create parent directory for {$relDest}";
            continue;
        }
        if (file_put_contents($destPath, $content) === false) {
            $errors[] = "Failed to write {$destPath}";
            continue;
        }
        if ($relDest === '.githooks/commit-msg') {
            @chmod($destPath, 0755);
        }
    }

    return ['changed' => $changed, 'unchanged' => $unchanged, 'errors' => $errors];
}

function remove_tree(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = scandir($dir);
    if ($items === false) {
        return;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path)) {
            remove_tree($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

function run_self_test(string $templatesRoot): int
{
    $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'acts_sync_test_' . bin2hex(random_bytes(4));
    mkdir($tmp . '/.agents/rules', 0755, true);
    file_put_contents($tmp . '/.agents/rules/agent.md', "# portal-local rule\n");

    try {
        $first = sync_standards($templatesRoot, $tmp, false);
        if (count($first['errors']) > 0 || count($first['changed']) !== 4) {
            fwrite(STDERR, "FAIL: expected 4 synced files on first run.\n");
            return 1;
        }

        $hookBytes = (string) file_get_contents($tmp . '/.githooks/commit-msg');
        if (str_contains($hookBytes, "\r")) {
            fwrite(STDERR, "FAIL: .githooks/commit-msg contains CR bytes.\n");
            return 1;
        }

        if (file_get_contents($tmp . '/.agents/rules/agent.md') !== "# portal-local rule\n") {
            fwrite(STDERR, "FAIL: portal-local .agents/rules/agent.md was modified.\n");
            return 1;
        }

        $second = sync_standards($templatesRoot, $tmp, true);
        if (count($second['errors']) > 0 || count($second['changed']) !== 0 || count($second['unchanged']) !== 4) {
            fwrite(STDERR, "FAIL: second --check run was not idempotent.\n");
            return 1;
        }

        fwrite(STDOUT, "PASS: sync_repo_standards.php self-test passed (idempotent, LF-safe, preserves portal rules).\n");
        return 0;
    } finally {
        remove_tree($tmp);
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $templatesRoot = dirname(__DIR__);
    if (in_array('--self-test', $argv, true)) {
        exit(run_self_test($templatesRoot));
    }

    $checkOnly = in_array('--check', $argv, true);
    $args = array_values(array_filter(array_slice($argv, 1), static fn(string $a): bool => !str_starts_with($a, '--')));
    if (count($args) !== 1) {
        fwrite(STDERR, "Usage: php scripts/sync_repo_standards.php <target_repo_path> [--check] | --self-test\n");
        exit(1);
    }

    $res = sync_standards($templatesRoot, $args[0], $checkOnly);
    if (count($res['errors']) > 0) {
        foreach ($res['errors'] as $err) {
            fwrite(STDERR, "ERROR: {$err}\n");
        }
        exit(1);
    }

    $mode = $checkOnly ? 'CHECK' : 'SYNC';
    fwrite(STDOUT, "{$mode} ({$args[0]}): changed=" . count($res['changed']) . ', unchanged=' . count($res['unchanged']) . "\n");
    foreach ($res['changed'] as $file) {
        fwrite(STDOUT, "  - {$file}\n");
    }
    exit($checkOnly && count($res['changed']) > 0 ? 1 : 0);
}
