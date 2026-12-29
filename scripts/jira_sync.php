#!/usr/bin/env php
<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Manila');

/**
 * Native PHP 8+ Jira Cloud REST API v3 sync helper for reusable-jira-sync.yml.
 * Zero external dependencies, fail-open (exits 0 on missing keys/creds/transitions),
 * and redacts secrets from all log output.
 */

function jira_collect_secrets(array $env): array
{
    $secrets = [];
    foreach (['JIRA_API_TOKEN', 'SSH_PRIVATE_KEY'] as $k) {
        $v = trim((string) ($env[$k] ?? ''));
        if ($v !== '') {
            $secrets[] = $v;
        }
    }
    $email = trim((string) ($env['JIRA_EMAIL'] ?? ''));
    $token = trim((string) ($env['JIRA_API_TOKEN'] ?? ''));
    if ($email !== '' && $token !== '') {
        $secrets[] = base64_encode($email . ':' . $token);
    }
    return $secrets;
}

function jira_redact(string $text, array $secrets = []): string
{
    foreach ($secrets as $secret) {
        if ($secret !== '') {
            $text = str_replace($secret, '[REDACTED]', $text);
        }
    }
    $patterns = [
        '/Basic\s+[A-Za-z0-9+\/=]{8,}/i' => 'Basic [REDACTED]',
        '/ATATT[A-Za-z0-9_\-=]+/' => '[REDACTED]',
        '/-----BEGIN [A-Z ]+PRIVATE KEY-----[\s\S]*?-----END [A-Z ]+PRIVATE KEY-----/' => '[REDACTED_PRIVATE_KEY]',
    ];
    foreach ($patterns as $pattern => $replacement) {
        $text = (string) preg_replace($pattern, $replacement, $text);
    }
    return $text;
}

function jira_log(string $level, string $message, array $secrets = []): void
{
    $ts = date('Y-m-d H:i:s P');
    $safe = jira_redact($message, $secrets);
    fwrite(STDOUT, "[{$ts}] [{$level}] {$safe}" . PHP_EOL);
}

function jira_extract_keys(array $sources): array
{
    $found = [];
    foreach ($sources as $src) {
        $text = (string) $src;
        if ($text === '') {
            continue;
        }
        if (preg_match_all('/\b[A-Za-z]+-\d+\b/', $text, $matches)) {
            foreach ($matches[0] as $key) {
                $upper = strtoupper($key);
                if (!in_array($upper, $found, true)) {
                    $found[] = $upper;
                }
            }
        }
    }
    return $found;
}

function jira_resolve_target_status(
    string $eventContext,
    string $currentStatus,
    bool $isDraft = false,
    string $override = ''
): ?string {
    $ctx = strtolower(trim($eventContext));
    $cur = strtolower(trim($currentStatus));
    $ovr = trim($override);

    if ($cur === 'done') {
        return null;
    }

    switch ($ctx) {
        case 'pr_opened':
            if ($isDraft) {
                return in_array($cur, ['in progress', 'in review', 'uat test'], true)
                    ? null
                    : 'In Progress';
            }
            if (in_array($cur, ['in review', 'uat test'], true)) {
                return null;
            }
            return $ovr !== '' ? $ovr : 'In Review';

        case 'deploy_dev':
            // Preserve In Review / UAT Test / In Progress; only advance To Do -> In Progress.
            return $cur === 'to do' ? 'In Progress' : null;

        case 'deploy_tst':
            if ($cur === 'uat test') {
                return null;
            }
            return $ovr !== '' ? $ovr : 'UAT Test';

        case 'deploy_prod':
            // Preserve UAT Test for manual Product Owner Done sign-off.
            return null;

        default:
            if ($ovr !== '' && strtolower($ovr) !== $cur) {
                return $ovr;
            }
            return null;
    }
}

function jira_find_transition_id(array $transitions, string $targetName): ?string
{
    $needle = strtolower(trim($targetName));
    if ($needle === '') {
        return null;
    }
    foreach ($transitions as $t) {
        if (!is_array($t) || !isset($t['id'])) {
            continue;
        }
        $name = strtolower(trim((string) ($t['name'] ?? '')));
        $toName = strtolower(trim((string) ($t['to']['name'] ?? '')));
        if ($name === $needle || $toName === $needle) {
            return (string) $t['id'];
        }
    }
    return null;
}

function jira_derive_env(string $eventContext, string $explicitEnv = ''): string
{
    $env = strtolower(trim($explicitEnv));
    if ($env !== '') {
        return $env;
    }
    return match (strtolower(trim($eventContext))) {
        'deploy_dev' => 'dev',
        'deploy_tst' => 'tst',
        'deploy_prod' => 'prod',
        'pr_opened' => 'pr',
        default => 'ci',
    };
}

function jira_build_adf_comment(
    string $eventContext,
    string $repo,
    string $headRef,
    string $prTitle,
    string $messageUrl,
    string $transitionNote,
    string $timestamp
): array {
    $content = [
        [
            'type' => 'text',
            'text' => "CI/CD Sync ({$eventContext})",
            'marks' => [['type' => 'strong']],
        ],
        [
            'type' => 'text',
            'text' => " | Repo: {$repo}"
                . ($headRef !== '' ? " | Ref: {$headRef}" : '')
                . ($prTitle !== '' ? " | Title: {$prTitle}" : '')
                . " | Status: {$transitionNote} | Time: {$timestamp}",
        ],
    ];

    if ($messageUrl !== '' && preg_match('#^https?://#i', $messageUrl)) {
        $content[] = ['type' => 'text', 'text' => ' | '];
        $content[] = [
            'type' => 'text',
            'text' => 'View Run / PR',
            'marks' => [['type' => 'link', 'attrs' => ['href' => $messageUrl]]],
        ];
    }

    return [
        'type' => 'doc',
        'version' => 1,
        'content' => [
            ['type' => 'paragraph', 'content' => $content],
        ],
    ];
}

function jira_build_remote_link(string $repo, string $env, string $messageUrl, string $eventContext): array
{
    return [
        'globalId' => "cicd:{$repo}:{$env}",
        'object' => [
            'url' => $messageUrl,
            'title' => "CI/CD {$repo} ({$env}) - {$eventContext}",
        ],
    ];
}

function jira_http_request(
    string $method,
    string $url,
    string $email,
    string $token,
    ?array $payload,
    array $secrets
): array {
    $ch = curl_init($url);
    if ($ch === false) {
        return ['ok' => false, 'status' => 0, 'body' => null, 'error' => 'curl_init failed'];
    }

    $headers = [
        'Authorization: Basic ' . base64_encode($email . ':' . $token),
        'Accept: application/json',
        'Content-Type: application/json',
        'User-Agent: acts-devsecops-jira-sync/1.0',
    ];

    $opts = [
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_SSL_VERIFYPEER => true,
    ];

    if ($payload !== null) {
        $opts[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $errno = curl_errno($ch);
    $err = $errno !== 0 ? curl_error($ch) : '';
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($errno !== 0 || $raw === false) {
        return ['ok' => false, 'status' => $status, 'body' => null, 'error' => jira_redact($err, $secrets)];
    }

    $decoded = json_decode($raw, true);
    $ok = $status >= 200 && $status < 300;
    return [
        'ok' => $ok,
        'status' => $status,
        'body' => is_array($decoded) ? $decoded : null,
        'error' => $ok ? '' : jira_redact("HTTP {$status}: " . substr($raw, 0, 300), $secrets),
    ];
}

function jira_sync_main(array $env): int
{
    $secrets = jira_collect_secrets($env);
    $eventContext = trim((string) ($env['EVENT_CONTEXT'] ?? ''));
    $targetOverride = trim((string) ($env['TARGET_TRANSITION'] ?? ''));
    $messageUrl = trim((string) ($env['MESSAGE_URL'] ?? ''));
    $prTitle = trim((string) ($env['PR_TITLE'] ?? ''));
    $headRef = trim((string) ($env['HEAD_REF'] ?? ''));
    $commitMessages = (string) ($env['COMMIT_MESSAGES'] ?? '');
    $isDraft = in_array(strtolower(trim((string) ($env['IS_DRAFT'] ?? 'false'))), ['1', 'true', 'yes'], true);
    $repo = trim((string) ($env['REPO_NAME'] ?? ($env['GITHUB_REPOSITORY'] ?? 'unknown/repo')));
    $deployEnv = jira_derive_env($eventContext, (string) ($env['DEPLOY_ENV'] ?? ''));

    $keys = jira_extract_keys([$prTitle, $headRef, $commitMessages]);
    if ($keys === []) {
        jira_log('INFO', 'No Jira issue keys found in PR title, branch ref, or commits; skipping sync.', $secrets);
        return 0;
    }

    $baseUrl = rtrim(trim((string) ($env['JIRA_BASE_URL'] ?? '')), '/');
    $email = trim((string) ($env['JIRA_EMAIL'] ?? ''));
    $token = trim((string) ($env['JIRA_API_TOKEN'] ?? ''));

    if ($baseUrl === '' || $email === '' || $token === '') {
        jira_log('INFO', 'Jira credentials (JIRA_BASE_URL/JIRA_EMAIL/JIRA_API_TOKEN) not configured; skipping sync.', $secrets);
        return 0;
    }

    if (!function_exists('curl_init')) {
        jira_log('WARN', 'PHP cURL extension is unavailable; skipping live Jira sync.', $secrets);
        return 0;
    }

    $timestamp = date('Y-m-d H:i:s P');

    foreach ($keys as $key) {
        $issueUrl = "{$baseUrl}/rest/api/3/issue/" . rawurlencode($key);

        $issueRes = jira_http_request('GET', "{$issueUrl}?fields=status", $email, $token, null, $secrets);
        if (!$issueRes['ok']) {
            jira_log('WARN', "{$key}: failed to fetch status ({$issueRes['error']}); continuing.", $secrets);
            continue;
        }

        $currentStatus = (string) ($issueRes['body']['fields']['status']['name'] ?? '');
        $targetStatus = jira_resolve_target_status($eventContext, $currentStatus, $isDraft, $targetOverride);
        $transitionNote = "Kept '{$currentStatus}'";

        if ($targetStatus !== null) {
            $trRes = jira_http_request('GET', "{$issueUrl}/transitions", $email, $token, null, $secrets);
            if ($trRes['ok'] && is_array($trRes['body']['transitions'] ?? null)) {
                $transitionId = jira_find_transition_id($trRes['body']['transitions'], $targetStatus);
                if ($transitionId !== null) {
                    $postTr = jira_http_request(
                        'POST',
                        "{$issueUrl}/transitions",
                        $email,
                        $token,
                        ['transition' => ['id' => $transitionId]],
                        $secrets
                    );
                    if ($postTr['ok']) {
                        $transitionNote = "Transitioned '{$currentStatus}' -> '{$targetStatus}'";
                        jira_log('INFO', "{$key}: {$transitionNote}", $secrets);
                    } else {
                        $transitionNote = "Transition to '{$targetStatus}' failed; kept '{$currentStatus}'";
                        jira_log('WARN', "{$key}: {$transitionNote} ({$postTr['error']})", $secrets);
                    }
                } else {
                    $transitionNote = "No transition matching '{$targetStatus}'; kept '{$currentStatus}'";
                    jira_log('INFO', "{$key}: {$transitionNote}", $secrets);
                }
            } else {
                jira_log('WARN', "{$key}: could not list transitions ({$trRes['error']}); skipping transition.", $secrets);
            }
        } else {
            jira_log('INFO', "{$key}: {$transitionNote} for event '{$eventContext}'.", $secrets);
        }

        $adf = jira_build_adf_comment($eventContext, $repo, $headRef, $prTitle, $messageUrl, $transitionNote, $timestamp);
        $commentRes = jira_http_request('POST', "{$issueUrl}/comment", $email, $token, ['body' => $adf], $secrets);
        if ($commentRes['ok']) {
            jira_log('INFO', "{$key}: posted ADF comment.", $secrets);
        } else {
            jira_log('WARN', "{$key}: failed to post ADF comment ({$commentRes['error']}).", $secrets);
        }

        if ($messageUrl !== '' && preg_match('#^https?://#i', $messageUrl)) {
            $remoteLink = jira_build_remote_link($repo, $deployEnv, $messageUrl, $eventContext);
            $linkRes = jira_http_request('POST', "{$issueUrl}/remotelink", $email, $token, $remoteLink, $secrets);
            if ($linkRes['ok']) {
                jira_log('INFO', "{$key}: upserted remote link {$remoteLink['globalId']}.", $secrets);
            } else {
                jira_log('WARN', "{$key}: failed to upsert remote link ({$linkRes['error']}).", $secrets);
            }
        }
    }

    return 0;
}

function jira_assert(bool $condition, string $label): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$label}" . PHP_EOL);
        exit(1);
    }
}

function jira_run_self_test(): int
{
    // 1. Unique uppercase key extraction
    jira_assert(
        jira_extract_keys(['scrum-665 [P1]: sync', 'feature/SCRUM-665-jira', 'refs ops-12 & SCRUM-665']) === ['SCRUM-665', 'OPS-12'],
        'extract unique uppercase keys preserving order'
    );
    jira_assert(jira_extract_keys(['chore: no ticket here', '']) === [], 'empty result when no Jira key present');

    // 2. Transition matrix (non-regression & draft handling)
    jira_assert(jira_resolve_target_status('pr_opened', 'In Progress', false) === 'In Review', 'pr_opened -> In Review');
    jira_assert(jira_resolve_target_status('pr_opened', 'To Do', true) === 'In Progress', 'draft pr_opened -> In Progress');
    jira_assert(jira_resolve_target_status('pr_opened', 'In Review', true) === null, 'draft pr_opened preserves In Review');
    jira_assert(jira_resolve_target_status('deploy_dev', 'To Do') === 'In Progress', 'deploy_dev moves To Do -> In Progress');
    jira_assert(jira_resolve_target_status('deploy_dev', 'In Review') === null, 'deploy_dev preserves In Review');
    jira_assert(jira_resolve_target_status('deploy_dev', 'UAT Test') === null, 'deploy_dev preserves UAT Test');
    jira_assert(jira_resolve_target_status('deploy_dev', 'In Progress') === null, 'deploy_dev keeps In Progress');
    jira_assert(jira_resolve_target_status('deploy_tst', 'In Review') === 'UAT Test', 'deploy_tst -> UAT Test');
    jira_assert(jira_resolve_target_status('deploy_tst', 'Done') === null, 'deploy_tst preserves Done');
    jira_assert(jira_resolve_target_status('deploy_prod', 'UAT Test') === null, 'deploy_prod keeps UAT Test for manual PO Done');

    // 3. Case-insensitive transition lookup
    $sampleTransitions = [
        ['id' => '21', 'name' => 'Start Progress', 'to' => ['name' => 'In Progress']],
        ['id' => '31', 'name' => 'In Review', 'to' => ['name' => 'In Review']],
        ['id' => '41', 'name' => 'Move to UAT', 'to' => ['name' => 'UAT Test']],
    ];
    jira_assert(jira_find_transition_id($sampleTransitions, 'in review') === '31', 'match transition by name case-insensitively');
    jira_assert(jira_find_transition_id($sampleTransitions, 'uat test') === '41', 'match transition by to.name case-insensitively');
    jira_assert(jira_find_transition_id($sampleTransitions, 'Nonexistent') === null, 'missing transition returns null');

    // 4. ADF comment payload + Asia/Manila timestamp
    $ts = date('Y-m-d H:i:s P');
    jira_assert(str_ends_with($ts, '+08:00'), 'timezone is Asia/Manila (+08:00)');
    $adf = jira_build_adf_comment(
        'deploy_dev',
        'Hdjrz1/employeeactscollegeseduph',
        'dev',
        'SCRUM-665 [P1]: sync',
        'https://github.com/Hdjrz1/employeeactscollegeseduph/actions/runs/1',
        "Kept 'In Review'",
        $ts
    );
    jira_assert($adf['type'] === 'doc' && $adf['version'] === 1, 'ADF doc v1 structure');
    $adfJson = (string) json_encode($adf, JSON_UNESCAPED_SLASHES);
    jira_assert(str_contains($adfJson, 'https://github.com/Hdjrz1/employeeactscollegeseduph/actions/runs/1'), 'ADF includes message_url link');

    // 5. Idempotent Remote Link globalId
    $rl = jira_build_remote_link('Hdjrz1/employeeactscollegeseduph', jira_derive_env('deploy_dev'), 'https://example.test/run/1', 'deploy_dev');
    jira_assert($rl['globalId'] === 'cicd:Hdjrz1/employeeactscollegeseduph:dev', 'idempotent remote link globalId format');

    // 6. Secret redaction
    $mockEnv = [
        'JIRA_EMAIL' => 'ci@acts.edu.ph',
        'JIRA_API_TOKEN' => 'ATATT3xSecretTokenValue12345',
        'SSH_PRIVATE_KEY' => "-----BEGIN OPENSSH PRIVATE KEY-----\nabc123\n-----END OPENSSH PRIVATE KEY-----",
    ];
    $secrets = jira_collect_secrets($mockEnv);
    $dirty = "Auth: Authorization: Basic " . base64_encode('ci@acts.edu.ph:ATATT3xSecretTokenValue12345')
        . " token=ATATT3xSecretTokenValue12345 key=" . $mockEnv['SSH_PRIVATE_KEY'];
    $clean = jira_redact($dirty, $secrets);
    jira_assert(!str_contains($clean, 'ATATT3xSecretTokenValue12345'), 'redacts JIRA_API_TOKEN');
    jira_assert(!str_contains($clean, 'abc123'), 'redacts SSH_PRIVATE_KEY');
    jira_assert(!str_contains($clean, base64_encode('ci@acts.edu.ph:ATATT3xSecretTokenValue12345')), 'redacts Basic auth base64');

    // 7. Fail-open when keys or credentials are missing
    jira_assert(jira_sync_main(['EVENT_CONTEXT' => 'deploy_dev', 'PR_TITLE' => 'no key']) === 0, 'fail-open on missing key');
    jira_assert(jira_sync_main(['EVENT_CONTEXT' => 'deploy_dev', 'PR_TITLE' => 'SCRUM-665']) === 0, 'fail-open on missing creds');

    fwrite(STDOUT, 'PASS: jira_sync.php --self-test (all 7 check groups passed)' . PHP_EOL);
    return 0;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $args = array_slice($argv ?? [], 1);
    if (in_array('--self-test', $args, true)) {
        exit(jira_run_self_test());
    }
    exit(jira_sync_main(getenv() ?: []));
}
