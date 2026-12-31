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
 * @return array<string, array{src: string, lf: bool, exec: bool}>
 */
function standards_manifest(string $templatesRoot): array
{
    $root = rtrim($templatesRoot, "\\/");
    $manifest = [
        'AGENTS.md' => [
            'src' => $root . '/templates/AGENTS.md',
            'lf' => true,
            'exec' => false,
        ],
        'CONSTRAINTS.md' => [
            'src' => $root . '/templates/CONSTRAINTS.md',
            'lf' => true,
            'exec' => false,
        ],
        '.github/PULL_REQUEST_TEMPLATE.md' => [
            'src' => $root . '/templates/PULL_REQUEST_TEMPLATE.md',
            'lf' => true,
            'exec' => false,
        ],
        'scripts/jira_dev_gate.php' => [
            'src' => $root . '/templates/scripts/jira_dev_gate.php',
            'lf' => true,
            'exec' => false,
        ],
    ];

    $hooksDir = $root . '/templates/githooks';
    if (is_dir($hooksDir)) {
        $hooks = glob($hooksDir . '/*') ?: [];
        sort($hooks, SORT_STRING);
        foreach ($hooks as $hookPath) {
            if (is_file($hookPath)) {
                $manifest['.githooks/' . basename($hookPath)] = [
                    'src' => $hookPath,
                    'lf' => true,
                    'exec' => true,
                ];
            }
        }
    }

    $agentsDir = $root . '/templates/agents';
    if (is_dir($agentsDir)) {
        $agentFiles = [];
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($agentsDir, FilesystemIterator::SKIP_DOTS)
        );
        /** @var SplFileInfo $info */
        foreach ($it as $info) {
            if ($info->isFile()) {
                $rel = str_replace('\\', '/', substr($info->getPathname(), strlen($agentsDir) + 1));
                $agentFiles['.agents/' . $rel] = $info->getPathname();
            }
        }
        ksort($agentFiles, SORT_STRING);
        foreach ($agentFiles as $dest => $src) {
            $manifest[$dest] = [
                'src' => $src,
                'lf' => true,
                'exec' => false,
            ];
        }
    }

    return $manifest;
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
        if ($spec['exec']) {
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
        $manifest = standards_manifest($templatesRoot);
        $expectedCount = count($manifest);

        $first = sync_standards($templatesRoot, $tmp, false);
        if (count($first['errors']) > 0 || count($first['changed']) !== $expectedCount) {
            fwrite(STDERR, "FAIL: expected {$expectedCount} synced files on first run, got " . count($first['changed']) . ".\n");
            return 1;
        }

        foreach (['.githooks/commit-msg', '.githooks/pre-commit'] as $hookRel) {
            $hookBytes = (string) file_get_contents($tmp . '/' . $hookRel);
            if (str_contains($hookBytes, "\r")) {
                fwrite(STDERR, "FAIL: {$hookRel} contains CR bytes.\n");
                return 1;
            }
        }

        $stubLines = file($tmp . '/scripts/jira_dev_gate.php') ?: [];
        if (count($stubLines) > 25) {
            fwrite(STDERR, 'FAIL: synced scripts/jira_dev_gate.php stub exceeds 25 lines (' . count($stubLines) . ").\n");
            return 1;
        }

        if (!is_file($tmp . '/.agents/rules/acts-delivery-gates.md')
            || !is_file($tmp . '/.agents/skills/antigravity-jira-story-dev/SKILL.md')
            || !is_file($tmp . '/.agents/skills/antigravity-sprint-regression/SKILL.md')
            || !is_file($tmp . '/.agents/skills/antigravity-sprint-regression/references/phase-playbooks.md')
        ) {
            fwrite(STDERR, "FAIL: central .agents/ templates were not synced.\n");
            return 1;
        }

        if (file_get_contents($tmp . '/.agents/rules/agent.md') !== "# portal-local rule\n") {
            fwrite(STDERR, "FAIL: portal-local .agents/rules/agent.md was modified.\n");
            return 1;
        }

        $second = sync_standards($templatesRoot, $tmp, true);
        if (count($second['errors']) > 0 || count($second['changed']) !== 0 || count($second['unchanged']) !== $expectedCount) {
            fwrite(STDERR, "FAIL: second --check run was not idempotent.\n");
            return 1;
        }

        fwrite(STDOUT, "PASS: sync_repo_standards.php self-test passed ({$expectedCount} files, idempotent, LF-safe, thin stub, preserves portal rules).\n");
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
