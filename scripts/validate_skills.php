#!/usr/bin/env php
<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Manila');

/**
 * Zero-dependency YAML frontmatter validator for .agents/skills/<name>/SKILL.md.
 * Passes cleanly (exit 0) when .agents/skills/ does not exist yet.
 */

/**
 * @return string[] List of validation errors (empty when valid).
 */
function skill_validate_content(string $raw): array
{
    // Strip optional UTF-8 BOM and normalize line endings
    $content = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
    $content = str_replace(["\r\n", "\r"], "\n", $content);

    if (!preg_match('/\A---\n([\s\S]*?)\n---(?:\n|\z)/', $content, $match)) {
        return ['Missing valid YAML frontmatter delimited by ---'];
    }

    $lines = explode("\n", $match[1]);
    $fields = [];
    $currentKey = null;

    foreach ($lines as $line) {
        if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
            continue;
        }
        if (preg_match('/^([A-Za-z0-9_-]+)\s*:\s*(.*)$/', $line, $kv)) {
            $currentKey = $kv[1];
            $val = trim($kv[2]);
            // Block scalar indicators (> | >- |-) collect subsequent indented lines
            $fields[$currentKey] = in_array($val, ['>', '|', '>-', '|-'], true) ? '' : trim($val, "\"'");
            continue;
        }
        if ($currentKey !== null && preg_match('/^[ \t]+(.+)$/', $line, $cont)) {
            $fields[$currentKey] = trim($fields[$currentKey] . ' ' . trim($cont[1]));
            continue;
        }
        return ["Malformed YAML frontmatter line: {$line}"];
    }

    $errors = [];
    foreach (['name', 'description'] as $required) {
        if (!isset($fields[$required]) || trim($fields[$required]) === '') {
            $errors[] = "Missing or empty required frontmatter key: {$required}";
        }
    }
    return $errors;
}

/**
 * @return array{checked: int, errors: array<string, string[]>}
 */
function skill_validate_repo(string $repoRoot): array
{
    $root = rtrim($repoRoot, '/\\');
    $dirs = [
        $root . DIRECTORY_SEPARATOR . '.agents' . DIRECTORY_SEPARATOR . 'skills',
        $root . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'agents' . DIRECTORY_SEPARATOR . 'skills',
    ];
    $files = [];
    foreach ($dirs as $skillsDir) {
        if (is_dir($skillsDir)) {
            $found = glob($skillsDir . DIRECTORY_SEPARATOR . '*' . DIRECTORY_SEPARATOR . 'SKILL.md') ?: [];
            $files = array_merge($files, $found);
        }
    }
    if ($files === []) {
        return ['checked' => 0, 'errors' => []];
    }
    sort($files, SORT_STRING);

    $errors = [];
    foreach ($files as $file) {
        $raw = file_get_contents($file);
        if ($raw === false) {
            $errors[$file] = ['Unable to read SKILL.md'];
            continue;
        }
        $issues = skill_validate_content($raw);
        if ($issues !== []) {
            $errors[$file] = $issues;
        }
    }

    return ['checked' => count($files), 'errors' => $errors];
}

function skill_validate_self_test(): int
{
    $passed = 0;
    $assert = static function (bool $cond, string $label) use (&$passed): void {
        if (!$cond) {
            fwrite(STDERR, "FAIL: {$label}\n");
            exit(1);
        }
        $passed++;
    };

    $assert(skill_validate_content("---\nname: demo\ndescription: Short desc\n---\n# Body\n") === [], 'Accepts valid single-line frontmatter');
    $assert(skill_validate_content("---\r\nname: demo\r\ndescription: >\r\n  Multi-line description.\r\n---\r\n") === [], 'Accepts valid CRLF multi-line block scalar');
    $assert(skill_validate_content("# No frontmatter\n") !== [], 'Rejects missing frontmatter');
    $assert(skill_validate_content("---\nname: only-name\n---\n") !== [], 'Rejects missing description');
    $assert(skill_validate_content("---\ndescription: missing-name\n---\n") !== [], 'Rejects missing name');

    $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'skill_val_test_' . bin2hex(random_bytes(4));
    mkdir($tmp, 0777, true);
    try {
        $empty = skill_validate_repo($tmp);
        $assert($empty['checked'] === 0 && $empty['errors'] === [], 'Passes cleanly when .agents/skills does not exist');

        $okDir = $tmp . DIRECTORY_SEPARATOR . '.agents' . DIRECTORY_SEPARATOR . 'skills' . DIRECTORY_SEPARATOR . 'good-skill';
        $badDir = $tmp . DIRECTORY_SEPARATOR . '.agents' . DIRECTORY_SEPARATOR . 'skills' . DIRECTORY_SEPARATOR . 'bad-skill';
        mkdir($okDir, 0777, true);
        mkdir($badDir, 0777, true);
        file_put_contents($okDir . DIRECTORY_SEPARATOR . 'SKILL.md', "---\nname: good-skill\ndescription: Valid skill.\n---\n");
        file_put_contents($badDir . DIRECTORY_SEPARATOR . 'SKILL.md', "---\nname: bad-skill\n---\n");

        $res = skill_validate_repo($tmp);
        $assert($res['checked'] === 2 && count($res['errors']) === 1, 'Detects invalid SKILL.md while passing valid one');

        $tplDir = $tmp . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'agents' . DIRECTORY_SEPARATOR . 'skills' . DIRECTORY_SEPARATOR . 'template-skill';
        mkdir($tplDir, 0777, true);
        file_put_contents($tplDir . DIRECTORY_SEPARATOR . 'SKILL.md', "---\nname: template-skill\ndescription: Valid template skill.\n---\n");
        $resTpl = skill_validate_repo($tmp);
        $assert($resTpl['checked'] === 3 && count($resTpl['errors']) === 1, 'Validates templates/agents/skills/*/SKILL.md alongside .agents/skills');
    } finally {
        @unlink($tmp . '/templates/agents/skills/template-skill/SKILL.md');
        @rmdir($tmp . '/templates/agents/skills/template-skill');
        @rmdir($tmp . '/templates/agents/skills');
        @rmdir($tmp . '/templates/agents');
        @rmdir($tmp . '/templates');
        @unlink($tmp . '/.agents/skills/good-skill/SKILL.md');
        @unlink($tmp . '/.agents/skills/bad-skill/SKILL.md');
        @rmdir($tmp . '/.agents/skills/good-skill');
        @rmdir($tmp . '/.agents/skills/bad-skill');
        @rmdir($tmp . '/.agents/skills');
        @rmdir($tmp . '/.agents');
        @rmdir($tmp);
    }

    fwrite(STDOUT, "PASS: {$passed} validate_skills self-test assertions passed.\n");
    return 0;
}

if (PHP_SAPI === 'cli' && realpath($argv[0] ?? '') === __FILE__) {
    $arg = $argv[1] ?? '.';
    if ($arg === '--self-test') {
        exit(skill_validate_self_test());
    }
    $result = skill_validate_repo($arg);
    if ($result['checked'] === 0) {
        fwrite(STDOUT, "SKIP: No .agents/skills/*/SKILL.md files present.\n");
        exit(0);
    }
    if ($result['errors'] !== []) {
        foreach ($result['errors'] as $file => $issues) {
            foreach ($issues as $issue) {
                fwrite(STDERR, "FAIL: {$file} — {$issue}\n");
            }
        }
        exit(1);
    }
    fwrite(STDOUT, "PASS: Validated {$result['checked']} skill file(s).\n");
    exit(0);
}
