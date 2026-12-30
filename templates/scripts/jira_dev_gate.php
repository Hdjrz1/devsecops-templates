<?php
declare(strict_types=1);

/**
 * Gate-2 Jira Release PR Verifier (synced from Hdjrz1/devsecops-templates).
 * Invoked by reusable-ci-security.yml on PRs targeting `tst`.
 *
 * Usage:
 *   php scripts/jira_dev_gate.php verify-release-pr
 *   php scripts/jira_dev_gate.php --self-test
 */

date_default_timezone_set('Asia/Manila');

function extract_scrum_keys(string $text): array
{
    if (!preg_match_all('/\bSCRUM-\d+\b/i', $text, $m)) {
        return [];
    }
    $seen = [];
    foreach ($m[0] as $key) {
        $upper = strtoupper($key);
        $seen[$upper] = true;
    }
    return array_keys($seen);
}

/**
 * @return array{ok: bool, keys: list<string>, errors: list<string>}
 */
function evaluate_release_pr(string $prTitle, string $prBody, string $commitMessages = ''): array
{
    $errors = [];
    $keys = extract_scrum_keys($prTitle . "\n" . $prBody . "\n" . $commitMessages);
    if (count($keys) === 0) {
        $errors[] = 'Missing Jira ticket key (expected SCRUM-### in PR title, body, or commit history).';
    }
    if (trim($prBody) !== '' && !preg_match('/-\s*\[[xX]\]\s+\S+/', $prBody)) {
        $errors[] = 'PR body has no checked End-Gate proof item (- [x] ...). Complete the PR checklist before targeting tst.';
    }
    return [
        'ok' => count($errors) === 0,
        'keys' => $keys,
        'errors' => $errors,
    ];
}

function read_github_pr_context(): array
{
    $title = (string) (getenv('PR_TITLE') ?: '');
    $body = (string) (getenv('PR_BODY') ?: '');
    $eventPath = (string) (getenv('GITHUB_EVENT_PATH') ?: '');

    if (($title === '' || $body === '') && $eventPath !== '' && is_file($eventPath)) {
        $decoded = json_decode((string) file_get_contents($eventPath), true);
        if (is_array($decoded) && isset($decoded['pull_request']) && is_array($decoded['pull_request'])) {
            if ($title === '') {
                $title = (string) ($decoded['pull_request']['title'] ?? '');
            }
            if ($body === '') {
                $body = (string) ($decoded['pull_request']['body'] ?? '');
            }
        }
    }

    $commits = (string) (getenv('COMMIT_MESSAGES') ?: '');
    if ($commits === '' && is_dir(getcwd() . '/.git')) {
        $out = @shell_exec('git log -n 20 --pretty=format:%s 2>/dev/null');
        if (is_string($out)) {
            $commits = $out;
        }
    }

    return [$title, $body, $commits];
}

function run_self_test(): int
{
    $r1 = evaluate_release_pr('SCRUM-667: Release dev to tst', "- [x] Verified on dev\n", '');
    if (!$r1['ok'] || $r1['keys'] !== ['SCRUM-667']) {
        fwrite(STDERR, "FAIL: valid release PR rejected\n");
        return 1;
    }

    $r2 = evaluate_release_pr('Release without ticket', "- [x] Checked\n", 'chore: misc');
    if ($r2['ok']) {
        fwrite(STDERR, "FAIL: missing Jira key was not rejected\n");
        return 1;
    }

    $r3 = evaluate_release_pr('scrum-667 release', "- [ ] Unchecked item\n", '');
    if ($r3['ok']) {
        fwrite(STDERR, "FAIL: unchecked PR checklist was not rejected\n");
        return 1;
    }

    $r4 = evaluate_release_pr('Release batch', '', 'SCRUM-667 [P3]: onboard dev');
    if (!$r4['ok'] || $r4['keys'] !== ['SCRUM-667']) {
        fwrite(STDERR, "FAIL: commit-backed SCRUM key with empty body rejected\n");
        return 1;
    }

    fwrite(STDOUT, "PASS: jira_dev_gate.php self-test passed (4/4).\n");
    return 0;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $arg = $argv[1] ?? '';
    if ($arg === '--self-test') {
        exit(run_self_test());
    }
    if ($arg !== 'verify-release-pr') {
        fwrite(STDERR, "Usage: php scripts/jira_dev_gate.php <verify-release-pr|--self-test>\n");
        exit(1);
    }

    [$title, $body, $commits] = read_github_pr_context();
    $res = evaluate_release_pr($title, $body, $commits);
    if (!$res['ok']) {
        foreach ($res['errors'] as $err) {
            fwrite(STDERR, "GATE-2 FAIL: {$err}\n");
        }
        exit(1);
    }

    fwrite(STDOUT, 'GATE-2 PASS: Verified release PR keys (' . implode(', ', $res['keys']) . ") at " . date('Y-m-d H:i:s P') . "\n");
    exit(0);
}
