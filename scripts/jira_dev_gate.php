<?php
declare(strict_types=1);

/**
 * ACTS Colleges Centralized Jira Delivery Gate Runner (Hdjrz1/devsecops-templates).
 * Zero-dependency PHP 8.2+ CLI enforcing Gate 0..2 delivery traceability.
 *
 * Subcommands:
 *   php scripts/jira_dev_gate.php verify-release-pr
 *   php scripts/jira_dev_gate.php audit-sprint <SPRINT_ID> [--offline=<path>] [--json]
 *   php scripts/jira_dev_gate.php start <SCRUM-###> --slug=<short-slug> [--repo=<path>] [--dry-run]
 *   php scripts/jira_dev_gate.php plan <SCRUM-###> --file=<path> [--archetype=A|B] [--repo=<path>] [--dry-run]
 *   php scripts/jira_dev_gate.php phase <SCRUM-###> --phase=P<1|2|3> [--decisions=...] [--verify-cmd=...] [--verify-out=...] [--deviations=...] [--repo=<path>] [--dry-run]
 *   php scripts/jira_dev_gate.php verify-phases <SCRUM-###> [--repo=<path>]
 *   php scripts/jira_dev_gate.php sanitize <path> [<path2> ...]
 *   php scripts/jira_dev_gate.php attach-proof <SCRUM-###> --dir=<path> [--mode=auto|ui|backend|fullstack] [--summary=<md>] [--dry-run]
 *   php scripts/jira_dev_gate.php end-gate <SCRUM-###> [--repo=<path>] [--dry-run]
 *   php scripts/jira_dev_gate.php --self-test
 */

date_default_timezone_set('Asia/Manila');

// --- Shared Secret Redaction, Config & HTTP Helpers ---

/**
 * @param array<string, string> $cfg
 * @return list<string>
 */
function gate_collect_secrets(array $cfg): array
{
    $secrets = [];
    foreach (['JIRA_API_TOKEN', 'SSH_PRIVATE_KEY'] as $k) {
        $v = trim((string) ($cfg[$k] ?? ''));
        if ($v !== '') {
            $secrets[] = $v;
        }
    }
    $email = trim((string) ($cfg['JIRA_EMAIL'] ?? ''));
    $token = trim((string) ($cfg['JIRA_API_TOKEN'] ?? ''));
    if ($email !== '' && $token !== '') {
        $secrets[] = base64_encode($email . ':' . $token);
    }
    return $secrets;
}

/**
 * @param list<string> $secrets
 */
function gate_redact(string $text, array $secrets = []): string
{
    foreach ($secrets as $secret) {
        if ($secret !== '') {
            $text = str_replace($secret, '[REDACTED]', $text);
        }
    }
    $patterns = [
        '/Basic\s+[A-Za-z0-9+\/=]{8,}/i' => 'Basic [REDACTED]',
        '/Bearer\s+[A-Za-z0-9._\-+=]{8,}/i' => 'Bearer [REDACTED]',
        '/ATATT[A-Za-z0-9_\-=]+/' => '[REDACTED]',
        '/ghp_[A-Za-z0-9]+/' => '[REDACTED]',
        '/-----BEGIN [A-Z ]+PRIVATE KEY-----[\s\S]*?-----END [A-Z ]+PRIVATE KEY-----/' => '[REDACTED_PRIVATE_KEY]',
    ];
    foreach ($patterns as $pattern => $replacement) {
        $text = (string) preg_replace($pattern, $replacement, $text);
    }
    return $text;
}

/**
 * @return array<string, string>
 */
function gate_parse_env_file(string $path): array
{
    $out = [];
    if ($path === '' || !is_file($path)) {
        return $out;
    }
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return $out;
    }
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            continue;
        }
        $pos = strpos($trimmed, '=');
        if ($pos === false) {
            continue;
        }
        $key = trim(substr($trimmed, 0, $pos));
        $val = trim(substr($trimmed, $pos + 1));
        if (strlen($val) >= 2 && (($val[0] === '"' && str_ends_with($val, '"')) || ($val[0] === "'" && str_ends_with($val, "'")))) {
            $val = substr($val, 1, -1);
        }
        $out[$key] = $val;
    }
    return $out;
}

/**
 * Loads Jira credentials from environment, falling back to ACTS_JIRA_ENV_FILE or ~/.gemini/jira.env.
 *
 * @param array<string, string>|null $env
 * @return array{JIRA_BASE_URL: string, JIRA_EMAIL: string, JIRA_API_TOKEN: string, configured: bool}
 */
function gate_load_jira_config(?array $env = null): array
{
    $source = $env ?? (getenv() ?: []);
    $cfg = [
        'JIRA_BASE_URL' => rtrim(trim((string) ($source['JIRA_BASE_URL'] ?? '')), '/'),
        'JIRA_EMAIL' => trim((string) ($source['JIRA_EMAIL'] ?? '')),
        'JIRA_API_TOKEN' => trim((string) ($source['JIRA_API_TOKEN'] ?? '')),
    ];

    // Only consult local env files when running against process env (not isolated test arrays).
    if ($env === null && ($cfg['JIRA_BASE_URL'] === '' || $cfg['JIRA_EMAIL'] === '' || $cfg['JIRA_API_TOKEN'] === '')) {
        $candidates = [];
        $explicit = trim((string) ($source['ACTS_JIRA_ENV_FILE'] ?? ''));
        if ($explicit !== '') {
            $candidates[] = $explicit;
        }
        $home = trim((string) ($source['USERPROFILE'] ?? ($source['HOME'] ?? '')));
        if ($home !== '') {
            $candidates[] = rtrim($home, "\\/") . '/.gemini/jira.env';
        }
        foreach ($candidates as $file) {
            $parsed = gate_parse_env_file($file);
            foreach (['JIRA_BASE_URL', 'JIRA_EMAIL', 'JIRA_API_TOKEN'] as $k) {
                if ($cfg[$k] === '' && isset($parsed[$k]) && trim($parsed[$k]) !== '') {
                    $cfg[$k] = $k === 'JIRA_BASE_URL' ? rtrim(trim($parsed[$k]), '/') : trim($parsed[$k]);
                }
            }
        }
    }

    $cfg['configured'] = $cfg['JIRA_BASE_URL'] !== '' && $cfg['JIRA_EMAIL'] !== '' && $cfg['JIRA_API_TOKEN'] !== '';
    return $cfg;
}

/**
 * @param array{JIRA_BASE_URL: string, JIRA_EMAIL: string, JIRA_API_TOKEN: string, configured?: bool} $cfg
 * @param array<string, mixed>|null $payload
 * @return array{ok: bool, status: int, body: array<string, mixed>|null, raw: string, error: string}
 */
function gate_http_request(string $method, string $url, array $cfg, ?array $payload = null): array
{
    $secrets = gate_collect_secrets($cfg);
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'status' => 0, 'body' => null, 'raw' => '', 'error' => 'PHP cURL extension is unavailable.'];
    }
    $ch = curl_init($url);
    if ($ch === false) {
        return ['ok' => false, 'status' => 0, 'body' => null, 'raw' => '', 'error' => 'curl_init failed.'];
    }

    $headers = [
        'Authorization: Basic ' . base64_encode($cfg['JIRA_EMAIL'] . ':' . $cfg['JIRA_API_TOKEN']),
        'Accept: application/json',
        'Content-Type: application/json',
        'User-Agent: acts-devsecops-jira-gate/1.0',
    ];

    $opts = [
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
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

    if ($errno !== 0 || $raw === false) {
        return ['ok' => false, 'status' => $status, 'body' => null, 'raw' => '', 'error' => gate_redact($err, $secrets)];
    }

    $decoded = json_decode($raw, true);
    $ok = $status >= 200 && $status < 300;
    return [
        'ok' => $ok,
        'status' => $status,
        'body' => is_array($decoded) ? $decoded : null,
        'raw' => $raw,
        'error' => $ok ? '' : gate_redact("HTTP {$status}: " . substr($raw, 0, 300), $secrets),
    ];
}

/**
 * @param array{JIRA_BASE_URL: string, JIRA_EMAIL: string, JIRA_API_TOKEN: string, configured?: bool} $cfg
 * @return array{ok: bool, status: int, body: array<string, mixed>|null, error: string}
 */
function gate_upload_attachment(string $issueKey, string $filePath, string $uploadName, array $cfg): array
{
    $secrets = gate_collect_secrets($cfg);
    if (!is_file($filePath)) {
        return ['ok' => false, 'status' => 0, 'body' => null, 'error' => "Attachment file not found: {$filePath}"];
    }
    if (!function_exists('curl_init') || !class_exists('CURLFile')) {
        return ['ok' => false, 'status' => 0, 'body' => null, 'error' => 'PHP cURL/CURLFile extension is unavailable.'];
    }
    $url = rtrim($cfg['JIRA_BASE_URL'], '/') . '/rest/api/3/issue/' . rawurlencode($issueKey) . '/attachments';
    $ch = curl_init($url);
    if ($ch === false) {
        return ['ok' => false, 'status' => 0, 'body' => null, 'error' => 'curl_init failed.'];
    }

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [
            'Authorization: Basic ' . base64_encode($cfg['JIRA_EMAIL'] . ':' . $cfg['JIRA_API_TOKEN']),
            'X-Atlassian-Token: no-check',
            'Accept: application/json',
            'User-Agent: acts-devsecops-jira-gate/1.0',
        ],
        CURLOPT_POSTFIELDS => ['file' => new CURLFile($filePath, '', $uploadName)],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);

    $raw = curl_exec($ch);
    $errno = curl_errno($ch);
    $err = $errno !== 0 ? curl_error($ch) : '';
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    if ($errno !== 0 || $raw === false) {
        return ['ok' => false, 'status' => $status, 'body' => null, 'error' => gate_redact($err, $secrets)];
    }
    $decoded = json_decode($raw, true);
    $ok = $status >= 200 && $status < 300;
    return [
        'ok' => $ok,
        'status' => $status,
        'body' => is_array($decoded) && isset($decoded[0]) && is_array($decoded[0]) ? $decoded[0] : (is_array($decoded) ? $decoded : null),
        'error' => $ok ? '' : gate_redact("HTTP {$status}: " . substr($raw, 0, 300), $secrets),
    ];
}

// --- Shared ADF v1 Helpers ---

function gate_adf_to_text(mixed $node): string
{
    if ($node === null) {
        return '';
    }
    if (is_string($node)) {
        return $node;
    }
    if (!is_array($node)) {
        return '';
    }
    $type = (string) ($node['type'] ?? '');
    if ($type === 'text') {
        return (string) ($node['text'] ?? '');
    }
    if ($type === 'hardBreak') {
        return "\n";
    }
    $parts = [];
    if (isset($node['content']) && is_array($node['content'])) {
        foreach ($node['content'] as $child) {
            $parts[] = gate_adf_to_text($child);
        }
    }
    $joined = implode('', $parts);
    return match ($type) {
        'paragraph', 'heading', 'listItem', 'codeBlock', 'tableRow' => $joined . "\n",
        'tableCell', 'tableHeader' => trim($joined) . ' | ',
        default => $joined,
    };
}

/**
 * @param list<string> $headers
 * @param list<list<string>> $rows
 * @return array<string, mixed>
 */
function gate_adf_table(array $headers, array $rows): array
{
    $tableRows = [];
    $headerCells = [];
    foreach ($headers as $h) {
        $headerCells[] = [
            'type' => 'tableHeader',
            'attrs' => new stdClass(),
            'content' => [[
                'type' => 'paragraph',
                'content' => [['type' => 'text', 'text' => $h, 'marks' => [['type' => 'strong']]]],
            ]],
        ];
    }
    $tableRows[] = ['type' => 'tableRow', 'content' => $headerCells];

    foreach ($rows as $row) {
        $cells = [];
        foreach ($row as $val) {
            $cells[] = [
                'type' => 'tableCell',
                'attrs' => new stdClass(),
                'content' => [[
                    'type' => 'paragraph',
                    'content' => [['type' => 'text', 'text' => (string) $val]],
                ]],
            ];
        }
        $tableRows[] = ['type' => 'tableRow', 'content' => $cells];
    }

    return [
        'type' => 'table',
        'attrs' => ['isNumberColumnEnabled' => false, 'layout' => 'default'],
        'content' => $tableRows,
    ];
}

/**
 * @param list<array<string, mixed>> $blocks
 * @return array<string, mixed>
 */
function gate_adf_doc(array $blocks): array
{
    return [
        'type' => 'doc',
        'version' => 1,
        'content' => $blocks,
    ];
}

// --- Shared CLI & Git Helpers ---

/**
 * @param list<string> $args
 * @return array{positional: list<string>, options: array<string, string|true>}
 */
function gate_parse_cli_options(array $args): array
{
    $positional = [];
    $options = [];
    foreach ($args as $arg) {
        if (str_starts_with($arg, '--')) {
            $body = substr($arg, 2);
            $eq = strpos($body, '=');
            if ($eq === false) {
                $options[$body] = true;
            } else {
                $options[substr($body, 0, $eq)] = substr($body, $eq + 1);
            }
        } else {
            $positional[] = $arg;
        }
    }
    return ['positional' => $positional, 'options' => $options];
}

/**
 * Executes git using array argv (no shell interpolation, safe on Windows & Linux).
 *
 * @param list<string> $gitArgs
 * @return array{code: int, stdout: string, stderr: string}
 */
function gate_exec_git(string $repoDir, array $gitArgs): array
{
    $cmd = array_merge(['git', '-C', $repoDir], $gitArgs);
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = @proc_open($cmd, $descriptors, $pipes);
    if (!is_resource($proc)) {
        return ['code' => 1, 'stdout' => '', 'stderr' => 'Failed to execute git command.'];
    }
    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
}

// --- Gate-2: verify-release-pr (Migrated from templates/scripts/jira_dev_gate.php) ---

/**
 * @return list<string>
 */
function extract_scrum_keys(string $text): array
{
    if (!preg_match_all('/\bSCRUM-\d+\b/i', $text, $m)) {
        return [];
    }
    $seen = [];
    foreach ($m[0] as $key) {
        $seen[strtoupper($key)] = true;
    }
    return array_keys($seen);
}

/**
 * @param list<string> $prKeys
 */
function gate_is_legacy_cutover_eligible(string $key, array $prKeys, string $prBody): bool
{
    if (!preg_match('/^SCRUM-(\d+)$/', strtoupper($key), $m)) {
        return false;
    }
    $num = (int) $m[1];
    // Strictly Sprint 1-2 (<664) and Sprint 3 Bootstrap Cohort #1-#12 (SCRUM-664..SCRUM-762) during SCRUM-433.
    if ($num > 762) {
        return false;
    }
    $hasAttestation = preg_match('/legacy_cutover_cohort/i', $prBody) === 1;
    $hasCutoverKey = in_array('SCRUM-433', $prKeys, true);
    return $hasAttestation && ($hasCutoverKey || str_contains(strtolower($prBody), 'scrum-433'));
}

/**
 * @param array<string, mixed> $issue
 * @param list<string> $commitSubjects
 * @return list<string>
 */
function gate_evaluate_ticket_release_evidence(string $key, array $issue, array $commitSubjects): array
{
    $fields = is_array($issue['fields'] ?? null) ? $issue['fields'] : [];
    $errors = [];

    $status = trim((string) ($fields['status']['name'] ?? ''));
    if (!in_array(strtolower($status), ['in review', 'uat test'], true)) {
        $errors[] = "{$key}: status is '{$status}' (expected In Review or UAT Test).";
    }

    $startIso = trim((string) ($fields['customfield_10050'] ?? ''));
    if ($startIso === '' || strtotime($startIso) === false) {
        $errors[] = "{$key}: missing or invalid customfield_10050 (Start Timestamp).";
    }

    $endIso = trim((string) ($fields['customfield_10051'] ?? ''));
    if ($endIso === '' || strtotime($endIso) === false) {
        $errors[] = "{$key}: missing or invalid customfield_10051 (End Timestamp).";
    }

    $comments = is_array($fields['comment']['comments'] ?? null) ? $fields['comment']['comments'] : [];
    $ab = gate_check_anti_batching($comments, $commitSubjects, $key);
    if (!$ab['ok']) {
        foreach ($ab['errors'] as $err) {
            $errors[] = "{$key}: {$ab['code']} - {$err}";
        }
    }

    $hasP4OrEndGate = false;
    foreach ($comments as $c) {
        $txt = gate_adf_to_text($c['body'] ?? '');
        if (preg_match('/\[(END-GATE|GATE-P4)\b/i', $txt) === 1) {
            $hasP4OrEndGate = true;
            break;
        }
    }
    if (!$hasP4OrEndGate) {
        $errors[] = "{$key}: missing [END-GATE] / P4 comment.";
    }

    $attachments = is_array($fields['attachment'] ?? null) ? $fields['attachment'] : [];
    if (count($attachments) === 0) {
        $errors[] = "{$key}: missing proof-of-work attachments.";
    }

    return $errors;
}

/**
 * @param callable(string): array{ok: bool, issue: ?array<string, mixed>, error: string}|null $issueFetcher
 * @return array{ok: bool, keys: list<string>, errors: list<string>, legacy_exempt: list<string>}
 */
function evaluate_release_pr(string $prTitle, string $prBody, string $commitMessages = '', ?callable $issueFetcher = null): array
{
    $errors = [];
    $legacyExempt = [];
    $keys = extract_scrum_keys($prTitle . "\n" . $prBody . "\n" . $commitMessages);
    if (count($keys) === 0) {
        $errors[] = 'Missing Jira ticket key (expected SCRUM-### in PR title, body, or commit history).';
    }
    if (trim($prBody) !== '' && !preg_match('/-\s*\[[xX]\]\s+\S+/', $prBody)) {
        $errors[] = 'PR body has no checked End-Gate proof item (- [x] ...). Complete the PR checklist before targeting tst.';
    }

    if ($issueFetcher !== null && $keys !== []) {
        $commitSubjects = array_values(array_filter(array_map('trim', preg_split('/\R/', $commitMessages) ?: [])));
        foreach ($keys as $key) {
            $fetched = $issueFetcher($key);
            if (!($fetched['ok'] ?? false) || !is_array($fetched['issue'] ?? null)) {
                $errors[] = "{$key}: failed to fetch Jira evidence (" . ($fetched['error'] ?? 'unknown error') . ').';
                continue;
            }
            $ticketErrors = gate_evaluate_ticket_release_evidence($key, $fetched['issue'], $commitSubjects);
            if ($ticketErrors !== []) {
                if (gate_is_legacy_cutover_eligible($key, $keys, $prBody)) {
                    $legacyExempt[] = $key;
                } else {
                    foreach ($ticketErrors as $err) {
                        $errors[] = $err;
                    }
                }
            }
        }
    }

    return [
        'ok' => count($errors) === 0,
        'keys' => $keys,
        'errors' => $errors,
        'legacy_exempt' => $legacyExempt,
    ];
}

/**
 * @return array{0: string, 1: string, 2: string}
 */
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
    $cwd = getcwd() ?: '.';
    if ($commits === '' && is_dir($cwd . '/.git')) {
        $git = gate_exec_git($cwd, ['log', 'origin/tst..HEAD', '--pretty=format:%s']);
        if ($git['code'] !== 0) {
            $git = gate_exec_git($cwd, ['log', '-n', '20', '--pretty=format:%s']);
        }
        if ($git['code'] === 0) {
            $commits = $git['stdout'];
        }
    }

    return [$title, $body, $commits];
}

// --- Gate-0: audit-sprint Readiness Engine (SCRUM-759) ---

/**
 * @param list<string> $labels
 * @return list<string>
 */
function gate_infer_repos(string $summary, string $text, array $labels = []): array
{
    $haystack = strtolower($summary . ' ' . $text . ' ' . implode(' ', $labels));
    $map = [
        'devsecops-templates' => ['devsecops-templates', 'ops-factory', 'ops-ghjira', 'reusable-', 'sync_repo_standards', 'jira_dev_gate', 'jira_sync'],
        'employee' => ['employeeactscollegeseduph', 'employee portal', 'employeeportal', 'employee'],
        'library' => ['libraryactscollegeseduph', 'library portal', 'library'],
        'student' => ['student-actscollegeseduph', 'student portal', 'studentportal', 'student'],
        'parent' => ['parent-actscollegeseduph', 'parent portal', 'parentportal', 'parent'],
        'admission' => ['admissionactscollegeseduph', 'admission portal', 'admissionportal', 'admission'],
        'rfid' => ['actscolleges-rfid', 'rfid'],
        'careers' => ['careersportal', 'careers portal', 'careers'],
        'public' => ['acts-college', 'public portal', 'website'],
    ];
    $found = [];
    foreach ($map as $repo => $needles) {
        foreach ($needles as $needle) {
            if (str_contains($haystack, $needle)) {
                $found[] = $repo;
                break;
            }
        }
    }
    return $found;
}

function gate_has_gwt_ac(string $acText, string $descText): bool
{
    $combined = $acText . "\n" . $descText;
    return preg_match('/\bgiven\b/i', $combined) === 1
        && preg_match('/\bwhen\b/i', $combined) === 1
        && preg_match('/\bthen\b/i', $combined) === 1;
}

function gate_is_blocker_resolved(string $status): bool
{
    return in_array(strtolower(trim($status)), ['in review', 'uat test', 'done'], true);
}

/**
 * Evaluates a normalized sprint story for Gate-0 readiness.
 *
 * @param array<string, mixed> $issue
 * @return array<string, mixed>
 */
function gate_evaluate_sprint_story(array $issue): array
{
    $key = strtoupper(trim((string) ($issue['key'] ?? '')));
    $fields = is_array($issue['fields'] ?? null) ? $issue['fields'] : $issue;
    $summary = trim((string) ($fields['summary'] ?? ''));
    $status = trim((string) ($fields['status']['name'] ?? ($fields['status'] ?? 'To Do')));
    $assignee = trim((string) ($fields['assignee']['displayName'] ?? ($fields['assignee'] ?? 'Unassigned')));
    if ($assignee === '') {
        $assignee = 'Unassigned';
    }
    $spRaw = $fields['customfield_10016'] ?? ($fields['sp'] ?? null);
    $sp = ($spRaw !== null && $spRaw !== '') ? (string) $spRaw : '-';
    $priority = trim((string) ($fields['priority']['name'] ?? ($fields['priority'] ?? 'Medium')));
    $acText = gate_adf_to_text($fields['customfield_10045'] ?? ($fields['ac'] ?? ''));
    $descText = gate_adf_to_text($fields['description'] ?? '');
    $labels = is_array($fields['labels'] ?? null) ? array_map('strval', $fields['labels']) : [];

    $repos = is_array($fields['repos'] ?? null)
        ? array_values(array_filter(array_map('strval', $fields['repos']), static fn(string $r): bool => $r !== ''))
        : gate_infer_repos($summary, $descText . "\n" . $acText, $labels);

    $hasGwt = isset($fields['has_gwt']) ? (bool) $fields['has_gwt'] : gate_has_gwt_ac($acText, $descText);

    $blockedBy = [];
    $unfinishedBlockers = [];
    $blocks = [];
    $links = is_array($fields['issuelinks'] ?? null) ? $fields['issuelinks'] : [];
    foreach ($links as $link) {
        if (!is_array($link)) {
            continue;
        }
        $typeInward = strtolower((string) ($link['type']['inward'] ?? ''));
        $typeOutward = strtolower((string) ($link['type']['outward'] ?? ''));
        if (isset($link['inwardIssue']) && is_array($link['inwardIssue']) && str_contains($typeInward, 'blocked by')) {
            $bKey = strtoupper((string) ($link['inwardIssue']['key'] ?? ''));
            $bStatus = (string) ($link['inwardIssue']['fields']['status']['name'] ?? 'Unknown');
            if ($bKey !== '') {
                $blockedBy[] = "{$bKey} ({$bStatus})";
                if (!gate_is_blocker_resolved($bStatus)) {
                    $unfinishedBlockers[] = $bKey;
                }
            }
        }
        if (isset($link['outwardIssue']) && is_array($link['outwardIssue']) && str_contains($typeOutward, 'blocks')) {
            $oKey = strtoupper((string) ($link['outwardIssue']['key'] ?? ''));
            if ($oKey !== '') {
                $blocks[] = $oKey;
            }
        }
    }

    $ready = 'READY';
    $reasons = [];
    if ($unfinishedBlockers !== []) {
        $ready = 'BLOCKED';
        $reasons[] = 'Blocked by ' . implode(', ', $unfinishedBlockers);
    } elseif (!$hasGwt || $repos === []) {
        $ready = 'NEEDS_REFINEMENT';
        if (!$hasGwt) {
            $reasons[] = 'Missing Given/When/Then AC';
        }
        if ($repos === []) {
            $reasons[] = 'Unclear repo/DB-owner scope';
        }
    }

    return [
        'key' => $key,
        'repos' => $repos,
        'summary' => $summary,
        'status' => $status,
        'assignee' => $assignee,
        'sp' => $sp,
        'priority' => $priority,
        'has_gwt' => $hasGwt,
        'blocked_by' => $blockedBy,
        'unfinished_blockers' => $unfinishedBlockers,
        'blocks' => $blocks,
        'ready' => $ready,
        'reasons' => $reasons,
    ];
}

/**
 * Foundations-First layer ranking:
 *   1 = DB Schema migrations in employee/library
 *   2 = Auth / RBAC / Core PHP Libraries & DevSecOps Foundations
 *   3 = API Endpoints
 *   4 = Dependent Portal UI Flows
 *
 * @param array<string, mixed> $eval
 */
function gate_story_layer_rank(array $eval): int
{
    $text = strtolower((string) ($eval['summary'] ?? ''));
    $repos = is_array($eval['repos'] ?? null) ? $eval['repos'] : [];
    $isDbOwner = in_array('employee', $repos, true) || in_array('library', $repos, true);

    if ($isDbOwner && preg_match('/\b(migration|schema|ddl|table|column|index|sql|seed|ssot)\b/', $text) === 1) {
        return 1;
    }
    if (preg_match('/\b(auth|rbac|session|sso|csrf|middleware|core|library|helper|devsecops|standardization|ops-factory|ops-ghjira|hook|ci|template|gate|sanitize)\b/', $text) === 1) {
        return 2;
    }
    if (preg_match('/\b(api|endpoint|webhook|rest|json|route|handler|controller)\b/', $text) === 1) {
        return 3;
    }
    return 4;
}

/**
 * @param list<array<string, mixed>> $evaluated
 * @return list<array<string, mixed>>
 */
function gate_sort_foundations_first(array $evaluated): array
{
    $priorityOrder = ['highest' => 1, 'high' => 2, 'medium' => 3, 'low' => 4, 'lowest' => 5];
    $byKey = [];
    foreach ($evaluated as $item) {
        $byKey[$item['key']] = $item;
    }

    $compare = static function (array $a, array $b) use ($priorityOrder): int {
        $la = gate_story_layer_rank($a);
        $lb = gate_story_layer_rank($b);
        if ($la !== $lb) {
            return $la <=> $lb;
        }
        $pa = $priorityOrder[strtolower((string) $a['priority'])] ?? 3;
        $pb = $priorityOrder[strtolower((string) $b['priority'])] ?? 3;
        if ($pa !== $pb) {
            return $pa <=> $pb;
        }
        preg_match('/(\d+)$/', (string) $a['key'], $ma);
        preg_match('/(\d+)$/', (string) $b['key'], $mb);
        return ((int) ($ma[1] ?? 0)) <=> ((int) ($mb[1] ?? 0));
    };

    // Kahn topological sort over intra-sprint Blocks edges, breaking ties by Foundations-First rank.
    $inDegree = [];
    $adj = [];
    foreach (array_keys($byKey) as $k) {
        $inDegree[$k] = 0;
        $adj[$k] = [];
    }
    foreach ($byKey as $k => $item) {
        foreach ($item['blocks'] as $target) {
            if (isset($byKey[$target]) && !in_array($target, $adj[$k], true)) {
                $adj[$k][] = $target;
                $inDegree[$target]++;
            }
        }
    }

    $available = [];
    foreach ($inDegree as $k => $deg) {
        if ($deg === 0) {
            $available[] = $byKey[$k];
        }
    }

    $sorted = [];
    while ($available !== []) {
        usort($available, $compare);
        $cur = array_shift($available);
        $sorted[] = $cur;
        foreach ($adj[$cur['key']] as $next) {
            $inDegree[$next]--;
            if ($inDegree[$next] === 0) {
                $available[] = $byKey[$next];
            }
        }
    }

    // Append any cycle members in Foundations-First order rather than dropping them.
    if (count($sorted) < count($byKey)) {
        $placed = array_column($sorted, 'key');
        $rest = [];
        foreach ($byKey as $k => $item) {
            if (!in_array($k, $placed, true)) {
                $rest[] = $item;
            }
        }
        usort($rest, $compare);
        $sorted = array_merge($sorted, $rest);
    }

    return $sorted;
}

/**
 * Parses an offline sprint markdown file (11-column readiness table) into normalized issues.
 *
 * @return list<array<string, mixed>>
 */
function gate_parse_offline_sprint_md(string $markdown): array
{
    $issues = [];
    foreach (preg_split('/\r?\n/', $markdown) ?: [] as $line) {
        $trimmed = trim($line);
        if (!str_starts_with($trimmed, '|') || preg_match('/^\|\s*:?-+/', $trimmed) === 1) {
            continue;
        }
        $cols = array_map('trim', explode('|', trim($trimmed, '|')));
        if (count($cols) < 10) {
            continue;
        }
        $key = strtoupper(trim($cols[0], " `*"));
        if (preg_match('/^SCRUM-\d+$/', $key) !== 1) {
            continue;
        }
        $repos = array_values(array_filter(array_map('trim', explode(',', $cols[1])), static fn(string $r): bool => $r !== '' && $r !== '-'));
        $gwtCell = strtolower($cols[7]);
        $hasGwt = in_array($gwtCell, ['yes', 'true', 'y', 'pass'], true);
        $links = [];
        if (trim($cols[8]) !== '' && trim($cols[8]) !== '-') {
            foreach (explode(',', $cols[8]) as $b) {
                if (preg_match('/(SCRUM-\d+)(?:\s*\(([^)]+)\))?/i', trim($b), $m)) {
                    $links[] = [
                        'type' => ['inward' => 'is blocked by', 'outward' => 'blocks'],
                        'inwardIssue' => [
                            'key' => strtoupper($m[1]),
                            'fields' => ['status' => ['name' => trim($m[2] ?? 'To Do')]],
                        ],
                    ];
                }
            }
        }
        if (trim($cols[9]) !== '' && trim($cols[9]) !== '-') {
            foreach (explode(',', $cols[9]) as $o) {
                if (preg_match('/(SCRUM-\d+)/i', trim($o), $m)) {
                    $links[] = [
                        'type' => ['inward' => 'is blocked by', 'outward' => 'blocks'],
                        'outwardIssue' => ['key' => strtoupper($m[1])],
                    ];
                }
            }
        }
        $issues[] = [
            'key' => $key,
            'fields' => [
                'repos' => $repos,
                'summary' => $cols[2],
                'status' => ['name' => $cols[3]],
                'assignee' => ['displayName' => $cols[4]],
                'customfield_10016' => $cols[5] === '-' ? null : $cols[5],
                'priority' => ['name' => $cols[6]],
                'has_gwt' => $hasGwt,
                'issuelinks' => $links,
            ],
        ];
    }
    return $issues;
}

/**
 * @param list<array<string, mixed>> $evaluated
 */
function gate_render_sprint_audit_md(string $sprintId, array $evaluated, string $source): string
{
    $sorted = gate_sort_foundations_first($evaluated);
    $layerLabels = [
        1 => 'DB Schema / Migrations (employee/library)',
        2 => 'Auth / RBAC / Core PHP / DevSecOps Foundations',
        3 => 'API Endpoints',
        4 => 'Dependent Portal UI Flows',
    ];

    $lines = [];
    $lines[] = "## Sprint {$sprintId} Readiness Audit ({$source} | " . date('Y-m-d H:i +08:00') . ')';
    $lines[] = '';
    $lines[] = '| Key | Repo(s) | Title | Status | Assignee | SP | Priority | GWT AC? | Blocked By | Blocks | Ready? |';
    $lines[] = '| :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- |';

    $readyQueue = [];
    $excluded = [];
    foreach ($sorted as $item) {
        $title = str_replace('|', '/', (string) $item['summary']);
        $repos = $item['repos'] !== [] ? implode(', ', $item['repos']) : '-';
        $blockedBy = $item['blocked_by'] !== [] ? implode(', ', $item['blocked_by']) : '-';
        $blocks = $item['blocks'] !== [] ? implode(', ', $item['blocks']) : '-';
        $gwt = $item['has_gwt'] ? 'Yes' : 'No';
        $lines[] = "| {$item['key']} | {$repos} | {$title} | {$item['status']} | {$item['assignee']} | {$item['sp']} | {$item['priority']} | {$gwt} | {$blockedBy} | {$blocks} | {$item['ready']} |";
        if ($item['ready'] === 'READY') {
            $readyQueue[] = $item;
        } else {
            $excluded[] = $item;
        }
    }

    $lines[] = '';
    $lines[] = '### Foundations-First Queue (Ready Stories)';
    if ($readyQueue === []) {
        $lines[] = '- _No unblocked, fully refined stories ready for immediate kickoff._';
    } else {
        $i = 1;
        foreach ($readyQueue as $item) {
            $layer = $layerLabels[gate_story_layer_rank($item)] ?? 'Other';
            $lines[] = "{$i}. `{$item['key']}` ({$layer}) — {$item['summary']}";
            $i++;
        }
    }

    if ($excluded !== []) {
        $lines[] = '';
        $lines[] = '### Excluded (BLOCKED / NEEDS_REFINEMENT)';
        foreach ($excluded as $item) {
            $why = $item['reasons'] !== [] ? implode('; ', $item['reasons']) : $item['ready'];
            $lines[] = "- `{$item['key']}` **{$item['ready']}**: {$why}";
        }
    }

    $lines[] = '';
    $lines[] = '**GATE 0 (HALT):** Confirm next `SCRUM-###` key before running `php scripts/jira_dev_gate.php start`. No Jira status or file was modified.';
    return implode("\n", $lines) . "\n";
}

/**
 * @param array{positional: list<string>, options: array<string, string|true>} $parsed
 */
function gate_cmd_audit_sprint(array $parsed): int
{
    $sprintId = trim((string) ($parsed['positional'][0] ?? ''));
    if ($sprintId === '') {
        fwrite(STDERR, "Usage: php scripts/jira_dev_gate.php audit-sprint <SPRINT_ID> [--offline=<path>] [--json]\n");
        return 1;
    }

    $offlineOpt = $parsed['options']['offline'] ?? null;
    $asJson = isset($parsed['options']['json']);
    $issues = [];
    $source = '';

    $cfg = gate_load_jira_config();
    $tryLive = $offlineOpt === null && $cfg['configured'] && ctype_digit($sprintId);
    if ($tryLive) {
        $startAt = 0;
        $maxResults = 100;
        $ok = true;
        do {
            $url = "{$cfg['JIRA_BASE_URL']}/rest/agile/1.0/sprint/" . rawurlencode($sprintId)
                . "/issue?fields=summary,status,assignee,priority,description,customfield_10045,customfield_10016,issuelinks,labels&startAt={$startAt}&maxResults={$maxResults}";
            $res = gate_http_request('GET', $url, $cfg);
            if (!$res['ok'] || !is_array($res['body'])) {
                fwrite(STDERR, "WARN: Live Jira sprint query failed ({$res['error']}); attempting offline fallback.\n");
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
        $fallbackPath = is_string($offlineOpt) && $offlineOpt !== ''
            ? $offlineOpt
            : (getcwd() ?: '.') . "/docs/jira-board/sprints/sprint-{$sprintId}.md";
        if (!is_file($fallbackPath)) {
            fwrite(STDERR, "AUDIT-SPRINT FAIL: Live Jira unavailable and offline file not found: {$fallbackPath}\n");
            return 1;
        }
        $issues = gate_parse_offline_sprint_md((string) file_get_contents($fallbackPath));
        $source = "offline: {$fallbackPath}";
    }

    $evaluated = array_map('gate_evaluate_sprint_story', $issues);
    $sorted = gate_sort_foundations_first($evaluated);
    if ($asJson) {
        fwrite(STDOUT, json_encode(['sprint_id' => $sprintId, 'source' => $source, 'stories' => $sorted], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        return 0;
    }

    fwrite(STDOUT, gate_render_sprint_audit_md($sprintId, $sorted, $source));
    return 0;
}

// --- Gate-1: start Pre-Development Start Gate (SCRUM-760) ---

function gate_validate_scrum_key(string $key): ?string
{
    $trimmed = strtoupper(trim($key));
    return preg_match('/^SCRUM-\d+$/', $trimmed) === 1 ? $trimmed : null;
}

function gate_validate_slug(string $slug): bool
{
    return preg_match('/^[a-z0-9][a-z0-9-]{1,40}$/', $slug) === 1;
}

function gate_format_manila_iso(?int $ts = null): string
{
    return date('Y-m-d\TH:i:s.000O', $ts ?? time());
}

/**
 * Evaluates Gate-1 start preconditions for a Jira issue payload.
 *
 * @param array<string, mixed> $issue
 * @return array{ok: bool, blockers: list<string>, rework_resume: bool, existing_start: string, current_status: string}
 */
function gate_evaluate_start_preconditions(array $issue): array
{
    $fields = is_array($issue['fields'] ?? null) ? $issue['fields'] : [];
    $currentStatus = trim((string) ($fields['status']['name'] ?? ''));
    $existingStart = trim((string) ($fields['customfield_10050'] ?? ''));
    $blockers = [];
    $links = is_array($fields['issuelinks'] ?? null) ? $fields['issuelinks'] : [];
    foreach ($links as $link) {
        if (!is_array($link)) {
            continue;
        }
        $typeInward = strtolower((string) ($link['type']['inward'] ?? ''));
        if (isset($link['inwardIssue']) && is_array($link['inwardIssue']) && str_contains($typeInward, 'blocked by')) {
            $bKey = strtoupper((string) ($link['inwardIssue']['key'] ?? ''));
            $bStatus = trim((string) ($link['inwardIssue']['fields']['status']['name'] ?? 'Unknown'));
            if ($bKey !== '' && !gate_is_blocker_resolved($bStatus)) {
                $blockers[] = "{$bKey} ({$bStatus})";
            }
        }
    }
    return [
        'ok' => $blockers === [],
        'blockers' => $blockers,
        'rework_resume' => $existingStart !== '',
        'existing_start' => $existingStart,
        'current_status' => $currentStatus,
    ];
}

/**
 * @return array<string, mixed>
 */
function gate_build_rework_resume_adf(string $issueKey, string $branch, string $existingStart, string $stamp): array
{
    return gate_adf_doc([[
        'type' => 'paragraph',
        'content' => [
            ['type' => 'text', 'text' => "[REWORK-RESUME | {$stamp}]", 'marks' => [['type' => 'strong']]],
            ['type' => 'text', 'text' => " Resuming {$issueKey} on {$branch} (original customfield_10050 preserved: {$existingStart})."],
        ],
    ]]);
}

/**
 * @param array<string, mixed> $receipt
 */
function gate_write_started_receipt(string $gitDir, array $receipt): string
{
    $gateDir = rtrim($gitDir, "\\/") . DIRECTORY_SEPARATOR . 'acts-gate';
    if (!is_dir($gateDir) && !mkdir($gateDir, 0755, true) && !is_dir($gateDir)) {
        throw new RuntimeException("Failed to create gate receipt directory: {$gateDir}");
    }
    $path = $gateDir . DIRECTORY_SEPARATOR . strtoupper((string) $receipt['key']) . '.started';
    $json = json_encode($receipt, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    if (file_put_contents($path, $json) === false) {
        throw new RuntimeException("Failed to write gate receipt: {$path}");
    }
    return $path;
}

/**
 * @param array{positional: list<string>, options: array<string, string|true>} $parsed
 */
function gate_cmd_start(array $parsed): int
{
    $key = gate_validate_scrum_key((string) ($parsed['positional'][0] ?? ''));
    $slug = trim((string) (is_string($parsed['options']['slug'] ?? null) ? $parsed['options']['slug'] : ''));
    $repoDir = trim((string) (is_string($parsed['options']['repo'] ?? null) ? $parsed['options']['repo'] : (getcwd() ?: '.')));
    $dryRun = isset($parsed['options']['dry-run']);

    if ($key === null || !gate_validate_slug($slug)) {
        fwrite(STDERR, "GATE-1 FAIL: Usage: php scripts/jira_dev_gate.php start <SCRUM-###> --slug=<lowercase-hyphen-slug> [--repo=<path>] [--dry-run]\n");
        return 1;
    }

    $cfg = gate_load_jira_config();
    if (!$cfg['configured']) {
        fwrite(STDERR, "GATE-1 FAIL (HALT): Missing Jira credentials (JIRA_BASE_URL, JIRA_EMAIL, JIRA_API_TOKEN).\n");
        return 1;
    }

    $issueUrl = "{$cfg['JIRA_BASE_URL']}/rest/api/3/issue/" . rawurlencode($key);
    $issueRes = gate_http_request('GET', "{$issueUrl}?fields=status,summary,issuelinks,customfield_10050", $cfg);
    if (!$issueRes['ok'] || !is_array($issueRes['body'])) {
        fwrite(STDERR, "GATE-1 FAIL (HALT): Could not fetch {$key} ({$issueRes['error']}).\n");
        return 1;
    }

    $check = gate_evaluate_start_preconditions($issueRes['body']);
    if (!$check['ok']) {
        fwrite(STDERR, "GATE-1 FAIL (HALT): {$key} has unresolved blocker(s): " . implode(', ', $check['blockers']) . "\n");
        return 1;
    }

    $branch = "feature/{$key}-{$slug}";
    $isoNow = gate_format_manila_iso();
    $stamp = date('Y-m-d H:i +08:00');
    $effectiveStart = $check['rework_resume'] ? $check['existing_start'] : $isoNow;

    if ($dryRun) {
        $action = $check['rework_resume']
            ? "preserve customfield_10050 ({$check['existing_start']}) + post [REWORK-RESUME | {$stamp}]"
            : "set customfield_10050={$isoNow}";
        $trAction = strtolower($check['current_status']) === 'in progress'
            ? "keep 'In Progress'"
            : "transition '{$check['current_status']}' -> 'In Progress' (ID 21)";
        fwrite(STDOUT, "GATE-1 DRY-RUN PASS: {$key} unblocked | {$action} | {$trAction} | branch={$branch}\n");
        return 0;
    }

    // 1. Write customfield_10050 (or preserve + post [REWORK-RESUME] on rework bounce).
    if (!$check['rework_resume']) {
        $putRes = gate_http_request('PUT', $issueUrl, $cfg, ['fields' => ['customfield_10050' => $isoNow]]);
        if (!$putRes['ok']) {
            fwrite(STDERR, "GATE-1 FAIL (HALT): Failed to set customfield_10050 on {$key} ({$putRes['error']}).\n");
            return 1;
        }
    } else {
        $resumeAdf = gate_build_rework_resume_adf($key, $branch, $check['existing_start'], $stamp);
        $cmRes = gate_http_request('POST', "{$issueUrl}/comment", $cfg, ['body' => $resumeAdf]);
        if (!$cmRes['ok']) {
            fwrite(STDERR, "GATE-1 FAIL (HALT): Failed to post [REWORK-RESUME] comment on {$key} ({$cmRes['error']}).\n");
            return 1;
        }
    }

    // 2. Transition To Do -> In Progress (transition ID 21) if not already In Progress.
    if (strtolower($check['current_status']) !== 'in progress') {
        $trList = gate_http_request('GET', "{$issueUrl}/transitions", $cfg);
        if (!$trList['ok'] || !is_array($trList['body']['transitions'] ?? null)) {
            fwrite(STDERR, "GATE-1 FAIL (HALT): Could not fetch transitions for {$key} ({$trList['error']}).\n");
            return 1;
        }
        $has21 = false;
        foreach ($trList['body']['transitions'] as $t) {
            if (is_array($t) && (string) ($t['id'] ?? '') === '21') {
                $has21 = true;
                break;
            }
        }
        if (!$has21) {
            fwrite(STDERR, "GATE-1 FAIL (HALT): Transition ID 21 (In Progress) not available from '{$check['current_status']}' on {$key}.\n");
            return 1;
        }
        $postTr = gate_http_request('POST', "{$issueUrl}/transitions", $cfg, ['transition' => ['id' => '21']]);
        if (!$postTr['ok']) {
            fwrite(STDERR, "GATE-1 FAIL (HALT): Failed to transition {$key} to In Progress ({$postTr['error']}).\n");
            return 1;
        }
    }

    // 3. Checkout/create feature/SCRUM-###-<slug> from latest origin/dev and write receipt.
    $fetch = gate_exec_git($repoDir, ['fetch', 'origin', 'dev']);
    if ($fetch['code'] !== 0) {
        fwrite(STDERR, 'GATE-1 FAIL (HALT): git fetch origin dev failed: ' . trim($fetch['stderr']) . "\n");
        return 1;
    }

    $exists = gate_exec_git($repoDir, ['show-ref', '--verify', '--quiet', "refs/heads/{$branch}"]);
    $co = $exists['code'] === 0
        ? gate_exec_git($repoDir, ['checkout', $branch])
        : gate_exec_git($repoDir, ['checkout', '-b', $branch, 'origin/dev']);
    if ($co['code'] !== 0) {
        fwrite(STDERR, "GATE-1 FAIL (HALT): git checkout {$branch} failed: " . trim($co['stderr']) . "\n");
        return 1;
    }

    $gd = gate_exec_git($repoDir, ['rev-parse', '--git-dir']);
    if ($gd['code'] !== 0 || trim($gd['stdout']) === '') {
        fwrite(STDERR, "GATE-1 FAIL (HALT): Could not resolve git dir in {$repoDir}.\n");
        return 1;
    }
    $gitDirRaw = trim($gd['stdout']);
    $isAbs = str_starts_with($gitDirRaw, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $gitDirRaw) === 1;
    $gitDir = $isAbs ? $gitDirRaw : rtrim($repoDir, "\\/") . DIRECTORY_SEPARATOR . $gitDirRaw;

    $receiptPath = gate_write_started_receipt($gitDir, [
        'key' => $key,
        'branch' => $branch,
        'started_at' => $isoNow,
        'customfield_10050' => $effectiveStart,
        'rework_resume' => $check['rework_resume'],
    ]);

    fwrite(STDOUT, "GATE-1 PASS: {$key} started on {$branch} | customfield_10050={$effectiveStart} | receipt={$receiptPath}\n");
    return 0;
}

// --- Phase 2-3: plan, phase & Anti-Batching Inspector (SCRUM-761) ---

function gate_has_local_file_uri(string $text): bool
{
    return preg_match('#file:///#i', $text) === 1;
}

function gate_resolve_git_dir(string $repoDir): ?string
{
    $gd = gate_exec_git($repoDir, ['rev-parse', '--git-dir']);
    if ($gd['code'] !== 0 || trim($gd['stdout']) === '') {
        return null;
    }
    $raw = trim($gd['stdout']);
    $isAbs = str_starts_with($raw, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $raw) === 1;
    return $isAbs ? $raw : rtrim($repoDir, "\\/") . DIRECTORY_SEPARATOR . $raw;
}

/**
 * Validates a 4-phase plan markdown file (Archetype A or B, P1..P4 present, zero file:/// links).
 *
 * @return array{ok: bool, archetype: string, phases: list<array{0: string, 1: string}>, errors: list<string>}
 */
function gate_validate_plan_markdown(string $content, string $explicitArchetype = ''): array
{
    $errors = [];
    if (gate_has_local_file_uri($content)) {
        $errors[] = 'Plan file contains forbidden local file:/// link(s).';
    }

    $archetype = strtoupper(trim($explicitArchetype));
    if ($archetype === '') {
        if (preg_match('/\bArchetype\s+([AB])\b/i', $content, $m)) {
            $archetype = strtoupper($m[1]);
        }
    }
    if (!in_array($archetype, ['A', 'B'], true)) {
        $errors[] = 'Missing or invalid Archetype declaration (expected Archetype A or Archetype B, or pass --archetype=A|B).';
    }

    $phases = [];
    foreach (['P1', 'P2', 'P3', 'P4'] as $p) {
        $num = substr($p, 1);
        if (preg_match('/^(?:#+\s*)?(?:\*\*)?(?:\[' . $p . '\]|' . $p . '|Phase\s+' . $num . ')\b[:\s—–-]*(.*)$/im', $content, $m)) {
            $desc = trim(strip_tags((string) ($m[1] ?? '')), " *`|");
            $phases[] = [$p, $desc !== '' ? $desc : "Phase {$num}"];
        } else {
            $errors[] = "Plan is missing required {$p} / Phase {$num} section.";
        }
    }

    return [
        'ok' => $errors === [],
        'archetype' => $archetype,
        'phases' => $phases,
        'errors' => $errors,
    ];
}

/**
 * @param list<array{0: string, 1: string}> $phaseRows
 * @return array<string, mixed>
 */
function gate_build_plan_adf(string $issueKey, string $archetype, array $phaseRows, string $stamp): array
{
    $archLabel = $archetype === 'A' ? 'Archetype A (Full-Stack UI Story)' : 'Archetype B (Backend/DB/DevOps Story)';
    return gate_adf_doc([
        [
            'type' => 'paragraph',
            'content' => [
                ['type' => 'text', 'text' => "[GATE-PLAN | {$stamp}]", 'marks' => [['type' => 'strong']]],
                ['type' => 'text', 'text' => " {$issueKey} — {$archLabel}"],
            ],
        ],
        gate_adf_table(['Phase', 'Planned Scope'], $phaseRows),
    ]);
}

/**
 * Finds the latest atomic commit matching `^SCRUM-### [P<n>]: <summary>`.
 *
 * @param list<array{sha: string, short_sha: string, date: string, subject: string, files?: list<string>}> $commits
 * @return array{sha: string, short_sha: string, date: string, subject: string, files?: list<string>}|null
 */
function gate_find_phase_commit(array $commits, string $issueKey, string $phase): ?array
{
    $pattern = '/^' . preg_quote(strtoupper($issueKey), '/') . '\s+\[' . preg_quote(strtoupper($phase), '/') . '\]:\s+.+/i';
    foreach ($commits as $commit) {
        if (preg_match($pattern, trim($commit['subject'])) === 1) {
            return $commit;
        }
    }
    return null;
}

/**
 * @return array<string, mixed>
 */
function gate_build_phase_adf(
    string $issueKey,
    string $phase,
    string $stamp,
    string $windowElapsed,
    string $commitSummary,
    string $decisions,
    string $verification,
    string $deviations
): array {
    return gate_adf_doc([
        [
            'type' => 'paragraph',
            'content' => [
                ['type' => 'text', 'text' => "[GATE-{$phase} | {$stamp}]", 'marks' => [['type' => 'strong']]],
                ['type' => 'text', 'text' => " {$issueKey} incremental phase progress"],
            ],
        ],
        gate_adf_table(
            ['Phase Window & Elapsed Mins', 'Commit SHA & Modified Files', 'Key Decisions', 'Verification Command & Output', 'Plan Deviations'],
            [[$windowElapsed, $commitSummary, $decisions, $verification, $deviations]]
        ),
    ]);
}

/**
 * Reusable anti-batching check consumed by `verify-phases` and SCRUM-762 `end-gate`.
 *
 * @param list<array<string, mixed>> $comments
 * @param list<string> $commitSubjects
 * @return array{ok: bool, code: string, errors: list<string>, timestamps: array<string, int>, phase_minutes: array<string, float>}
 */
function gate_check_anti_batching(array $comments, array $commitSubjects, string $issueKey, int $minSpacingSeconds = 60): array
{
    $key = strtoupper($issueKey);
    $timestamps = [];
    foreach ($comments as $cm) {
        if (!is_array($cm)) {
            continue;
        }
        $body = gate_adf_to_text($cm['body'] ?? '');
        $createdRaw = (string) ($cm['created'] ?? '');
        $createdTs = $createdRaw !== '' ? strtotime($createdRaw) : false;
        if ($createdTs === false) {
            continue;
        }
        foreach (['PLAN', 'P1', 'P2', 'P3'] as $tag) {
            if (!isset($timestamps[$tag]) && preg_match('/\[GATE-' . $tag . '\b/i', $body) === 1) {
                $timestamps[$tag] = $createdTs;
            }
        }
    }

    $errors = [];
    foreach (['PLAN', 'P1', 'P2', 'P3'] as $tag) {
        if (!isset($timestamps[$tag])) {
            $errors[] = "Missing [GATE-{$tag}] comment on {$key}.";
        }
    }

    $phaseMinutes = [];
    if (isset($timestamps['PLAN'], $timestamps['P1'], $timestamps['P2'], $timestamps['P3'])) {
        if ($timestamps['P1'] < $timestamps['PLAN']) {
            $errors[] = 'Out-of-order timestamps: [GATE-P1] posted before [GATE-PLAN].';
        }
        if ($timestamps['P2'] <= $timestamps['P1']) {
            $errors[] = 'Out-of-order timestamps: [GATE-P2] is not after [GATE-P1].';
        }
        if ($timestamps['P3'] <= $timestamps['P2']) {
            $errors[] = 'Out-of-order timestamps: [GATE-P3] is not after [GATE-P2].';
        }
        $d12 = $timestamps['P2'] - $timestamps['P1'];
        $d23 = $timestamps['P3'] - $timestamps['P2'];
        if ($d12 >= 0 && $d12 < $minSpacingSeconds) {
            $errors[] = "Batching detected: [GATE-P2] posted only {$d12}s after [GATE-P1] (minimum {$minSpacingSeconds}s).";
        }
        if ($d23 >= 0 && $d23 < $minSpacingSeconds) {
            $errors[] = "Batching detected: [GATE-P3] posted only {$d23}s after [GATE-P2] (minimum {$minSpacingSeconds}s).";
        }
        $phaseMinutes['P1'] = round(max(0, $timestamps['P1'] - $timestamps['PLAN']) / 60, 1);
        $phaseMinutes['P2'] = round(max(0, $d12) / 60, 1);
        $phaseMinutes['P3'] = round(max(0, $d23) / 60, 1);
    }

    foreach (['P1', 'P2', 'P3'] as $p) {
        $pat = '/^' . preg_quote($key, '/') . '\s+\[' . $p . '\]:\s+.+/i';
        $found = false;
        foreach ($commitSubjects as $subj) {
            if (preg_match($pat, trim($subj)) === 1) {
                $found = true;
                break;
            }
        }
        if (!$found) {
            $errors[] = "Missing atomic git commit matching '{$key} [{$p}]: <summary>'.";
        }
    }

    return [
        'ok' => $errors === [],
        'code' => $errors === [] ? 'OK' : 'ANTI_BATCH_VIOLATION',
        'errors' => $errors,
        'timestamps' => $timestamps,
        'phase_minutes' => $phaseMinutes,
    ];
}

/**
 * @param array{positional: list<string>, options: array<string, string|true>} $parsed
 */
function gate_cmd_plan(array $parsed): int
{
    $key = gate_validate_scrum_key((string) ($parsed['positional'][0] ?? ''));
    $planFile = trim((string) (is_string($parsed['options']['file'] ?? null) ? $parsed['options']['file'] : ''));
    $explicitArch = trim((string) (is_string($parsed['options']['archetype'] ?? null) ? $parsed['options']['archetype'] : ''));
    $repoDir = trim((string) (is_string($parsed['options']['repo'] ?? null) ? $parsed['options']['repo'] : (getcwd() ?: '.')));
    $dryRun = isset($parsed['options']['dry-run']);

    if ($key === null || $planFile === '' || !is_file($planFile)) {
        fwrite(STDERR, "PLAN FAIL: Usage: php scripts/jira_dev_gate.php plan <SCRUM-###> --file=<plan.md> [--archetype=A|B] [--repo=<path>] [--dry-run]\n");
        return 1;
    }

    $gitDir = gate_resolve_git_dir($repoDir);
    if ($gitDir === null) {
        fwrite(STDERR, "PLAN FAIL: Not a git repository: {$repoDir}\n");
        return 1;
    }

    $receiptPath = rtrim($gitDir, "\\/") . DIRECTORY_SEPARATOR . 'acts-gate' . DIRECTORY_SEPARATOR . "{$key}.started";
    if (!is_file($receiptPath)) {
        fwrite(STDERR, "PLAN FAIL: Missing Gate-1 receipt ({$receiptPath}). Run `php scripts/jira_dev_gate.php start {$key} --slug=<slug>` first.\n");
        return 1;
    }

    $br = gate_exec_git($repoDir, ['symbolic-ref', '--quiet', '--short', 'HEAD']);
    $branch = trim($br['stdout']);
    if ($br['code'] !== 0 || preg_match('/^feature\/' . preg_quote($key, '/') . '-/i', $branch) !== 1) {
        fwrite(STDERR, "PLAN FAIL: Expected branch matching feature/{$key}-*, got '{$branch}'.\n");
        return 1;
    }

    $cnt = gate_exec_git($repoDir, ['rev-list', '--count', 'origin/dev..HEAD']);
    if ($cnt['code'] !== 0 || trim($cnt['stdout']) !== '0') {
        $ahead = trim($cnt['stdout']) !== '' ? trim($cnt['stdout']) : 'unknown';
        fwrite(STDERR, "PLAN FAIL: Pre-code plan requires 0 commits ahead of origin/dev on {$branch} (found {$ahead}).\n");
        return 1;
    }

    $planCheck = gate_validate_plan_markdown((string) file_get_contents($planFile), $explicitArch);
    if (!$planCheck['ok']) {
        foreach ($planCheck['errors'] as $err) {
            fwrite(STDERR, "PLAN FAIL: {$err}\n");
        }
        return 1;
    }

    $stamp = date('Y-m-d H:i +08:00');
    $adf = gate_build_plan_adf($key, $planCheck['archetype'], $planCheck['phases'], $stamp);

    if ($dryRun) {
        fwrite(STDOUT, "PLAN DRY-RUN PASS: {$key} | Archetype {$planCheck['archetype']} | attachment={$key}-plan.md | [GATE-PLAN | {$stamp}] | 0 commits ahead of origin/dev\n");
        return 0;
    }

    $cfg = gate_load_jira_config();
    if (!$cfg['configured']) {
        fwrite(STDERR, "PLAN FAIL: Missing Jira credentials (JIRA_BASE_URL, JIRA_EMAIL, JIRA_API_TOKEN).\n");
        return 1;
    }

    $up = gate_upload_attachment($key, $planFile, "{$key}-plan.md", $cfg);
    if (!$up['ok']) {
        fwrite(STDERR, "PLAN FAIL: Attachment upload failed ({$up['error']}).\n");
        return 1;
    }

    $cm = gate_http_request('POST', "{$cfg['JIRA_BASE_URL']}/rest/api/3/issue/" . rawurlencode($key) . '/comment', $cfg, ['body' => $adf]);
    if (!$cm['ok']) {
        fwrite(STDERR, "PLAN FAIL: Failed to post [GATE-PLAN] comment ({$cm['error']}).\n");
        return 1;
    }

    fwrite(STDOUT, "PLAN PASS: Attached {$key}-plan.md and posted [GATE-PLAN | {$stamp}] on {$key}.\n");
    return 0;
}

/**
 * @param array{positional: list<string>, options: array<string, string|true>} $parsed
 */
function gate_cmd_phase(array $parsed): int
{
    $key = gate_validate_scrum_key((string) ($parsed['positional'][0] ?? ''));
    $phase = strtoupper(trim((string) (is_string($parsed['options']['phase'] ?? null) ? $parsed['options']['phase'] : '')));
    $repoDir = trim((string) (is_string($parsed['options']['repo'] ?? null) ? $parsed['options']['repo'] : (getcwd() ?: '.')));
    $decisions = trim((string) (is_string($parsed['options']['decisions'] ?? null) ? $parsed['options']['decisions'] : 'Followed approved plan.'));
    $verifyCmd = trim((string) (is_string($parsed['options']['verify-cmd'] ?? null) ? $parsed['options']['verify-cmd'] : 'n/a'));
    $verifyOut = trim((string) (is_string($parsed['options']['verify-out'] ?? null) ? $parsed['options']['verify-out'] : 'PASS'));
    $deviations = trim((string) (is_string($parsed['options']['deviations'] ?? null) ? $parsed['options']['deviations'] : 'None'));
    $dryRun = isset($parsed['options']['dry-run']);

    if ($key === null || !in_array($phase, ['P1', 'P2', 'P3'], true)) {
        fwrite(STDERR, "PHASE FAIL: Usage: php scripts/jira_dev_gate.php phase <SCRUM-###> --phase=P<1|2|3> [--decisions=...] [--verify-cmd=...] [--verify-out=...] [--deviations=...] [--repo=<path>] [--dry-run]\n");
        return 1;
    }

    foreach ([$decisions, $verifyCmd, $verifyOut, $deviations] as $val) {
        if (gate_has_local_file_uri($val)) {
            fwrite(STDERR, "PHASE FAIL: Local file:/// links are forbidden in Jira phase comments.\n");
            return 1;
        }
    }

    $log = gate_exec_git($repoDir, ['log', 'origin/dev..HEAD', '--pretty=format:%H|%h|%cI|%s']);
    if ($log['code'] !== 0) {
        fwrite(STDERR, 'PHASE FAIL: Could not inspect git history against origin/dev: ' . trim($log['stderr']) . "\n");
        return 1;
    }

    $commits = [];
    foreach (preg_split('/\r?\n/', trim($log['stdout'])) ?: [] as $line) {
        $parts = explode('|', $line, 4);
        if (count($parts) === 4) {
            $commits[] = ['sha' => $parts[0], 'short_sha' => $parts[1], 'date' => $parts[2], 'subject' => $parts[3]];
        }
    }

    $match = gate_find_phase_commit($commits, $key, $phase);
    if ($match === null) {
        fwrite(STDERR, "PHASE FAIL: No atomic commit matching '{$key} [{$phase}]: <summary>' found ahead of origin/dev.\n");
        return 1;
    }

    $filesRes = gate_exec_git($repoDir, ['show', '--pretty=', '--name-only', $match['sha']]);
    $files = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $filesRes['stdout']) ?: []), static fn(string $f): bool => $f !== ''));
    $commitSummary = $match['short_sha'] . ' — ' . ($files !== [] ? implode(', ', $files) : '(no files)');

    $stamp = date('Y-m-d H:i +08:00');
    $nowTs = time();
    $windowElapsed = "{$stamp} (elapsed: n/a)";
    $verification = "{$verifyCmd} => {$verifyOut}";

    if ($dryRun) {
        $adf = gate_build_phase_adf($key, $phase, $stamp, $windowElapsed, $commitSummary, $decisions, $verification, $deviations);
        fwrite(STDOUT, "PHASE DRY-RUN PASS: {$key} [{$phase}] | commit={$match['short_sha']} | files=" . count($files) . "\n");
        fwrite(STDOUT, gate_adf_to_text($adf));
        return 0;
    }

    $cfg = gate_load_jira_config();
    if (!$cfg['configured']) {
        fwrite(STDERR, "PHASE FAIL: Missing Jira credentials (JIRA_BASE_URL, JIRA_EMAIL, JIRA_API_TOKEN).\n");
        return 1;
    }

    $issueUrl = "{$cfg['JIRA_BASE_URL']}/rest/api/3/issue/" . rawurlencode($key);
    $prevTag = match ($phase) {
        'P1' => 'PLAN',
        'P2' => 'P1',
        'P3' => 'P2',
    };
    $cmList = gate_http_request('GET', "{$issueUrl}/comment?maxResults=100", $cfg);
    if (!$cmList['ok'] || !is_array($cmList['body']['comments'] ?? null)) {
        fwrite(STDERR, "PHASE FAIL: Could not fetch comments for {$key} ({$cmList['error']}).\n");
        return 1;
    }
    $prevTs = null;
    foreach ($cmList['body']['comments'] as $cm) {
        if (!is_array($cm)) {
            continue;
        }
        if (preg_match('/\[GATE-' . $prevTag . '\b/i', gate_adf_to_text($cm['body'] ?? '')) === 1) {
            $parsedTs = strtotime((string) ($cm['created'] ?? ''));
            if ($parsedTs !== false) {
                $prevTs = $parsedTs;
            }
        }
    }
    if ($prevTs === null) {
        fwrite(STDERR, "PHASE FAIL: Prerequisite [GATE-{$prevTag}] comment not found on {$key}.\n");
        return 1;
    }

    $elapsedMins = round(max(0, $nowTs - $prevTs) / 60, 1);
    $windowElapsed = date('H:i', $prevTs) . ' -> ' . date('H:i', $nowTs) . " +08:00 ({$elapsedMins} min)";

    $adf = gate_build_phase_adf($key, $phase, $stamp, $windowElapsed, $commitSummary, $decisions, $verification, $deviations);
    $post = gate_http_request('POST', "{$issueUrl}/comment", $cfg, ['body' => $adf]);
    if (!$post['ok']) {
        fwrite(STDERR, "PHASE FAIL: Failed to post [GATE-{$phase}] comment ({$post['error']}).\n");
        return 1;
    }

    fwrite(STDOUT, "PHASE PASS: Posted [GATE-{$phase} | {$stamp}] on {$key} (commit {$match['short_sha']}, {$elapsedMins} min).\n");
    return 0;
}

/**
 * @param array{positional: list<string>, options: array<string, string|true>} $parsed
 */
function gate_cmd_verify_phases(array $parsed): int
{
    $key = gate_validate_scrum_key((string) ($parsed['positional'][0] ?? ''));
    $repoDir = trim((string) (is_string($parsed['options']['repo'] ?? null) ? $parsed['options']['repo'] : (getcwd() ?: '.')));
    if ($key === null) {
        fwrite(STDERR, "Usage: php scripts/jira_dev_gate.php verify-phases <SCRUM-###> [--repo=<path>]\n");
        return 1;
    }
    $cfg = gate_load_jira_config();
    if (!$cfg['configured']) {
        fwrite(STDERR, "VERIFY-PHASES FAIL: Missing Jira credentials.\n");
        return 1;
    }
    $cmList = gate_http_request('GET', "{$cfg['JIRA_BASE_URL']}/rest/api/3/issue/" . rawurlencode($key) . '/comment?maxResults=100', $cfg);
    if (!$cmList['ok'] || !is_array($cmList['body']['comments'] ?? null)) {
        fwrite(STDERR, "VERIFY-PHASES FAIL: Could not fetch comments for {$key} ({$cmList['error']}).\n");
        return 1;
    }
    $log = gate_exec_git($repoDir, ['log', 'origin/dev..HEAD', '--pretty=format:%s']);
    $subjects = $log['code'] === 0 ? array_values(array_filter(preg_split('/\r?\n/', $log['stdout']) ?: [], static fn(string $s): bool => trim($s) !== '')) : [];
    $res = gate_check_anti_batching($cmList['body']['comments'], $subjects, $key);
    if (!$res['ok']) {
        foreach ($res['errors'] as $err) {
            fwrite(STDERR, "{$res['code']}: {$err}\n");
        }
        return 1;
    }
    fwrite(STDOUT, "VERIFY-PHASES PASS: {$key} passed chronological & anti-batching checks.\n");
    return 0;
}

// --- Phase 4: Pre-Upload Secret & PII Sanitizer Gate (SCRUM-762) ---

function gate_is_text_scannable_file(string $path): bool
{
    $ext = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
    $binaryExts = ['png', 'jpg', 'jpeg', 'webp', 'gif', 'ico', 'pdf', 'zip', 'gz', 'tar', 'woff', 'woff2', 'ttf', 'eot'];
    if ($ext !== '' && in_array($ext, $binaryExts, true)) {
        return false;
    }
    $fh = @fopen($path, 'rb');
    if ($fh === false) {
        return false;
    }
    $sample = (string) fread($fh, 4096);
    fclose($fh);
    return !str_contains($sample, "\0");
}

function gate_is_placeholder_secret(string $value): bool
{
    $v = strtolower(trim($value, " \t\r\n\"'`,;"));
    if ($v === '' || in_array($v, ['[redacted]', 'redacted', '***', '...', 'null', 'none', 'n/a', '-', 'changeme', 'placeholder'], true)) {
        return true;
    }
    if (preg_match('/^<[^>]+>$/', $v) === 1 || preg_match('/^\$\{[^}]+\}$/', $v) === 1 || str_starts_with($v, 'your_')) {
        return true;
    }
    return false;
}

/**
 * Scans text for unredacted secrets and non-QA-* student/employee PII.
 * Never stores or returns matched secret/PII values — only file, line, and rule ID.
 *
 * @return list<array{file: string, line: int, rule: string}>
 */
function gate_scan_text_for_leaks(string $content, string $label = '<memory>'): array
{
    $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;
    $safeDomains = ['example.com', 'example.org', 'example.net', 'example.test', 'test.local', 'acts.test', 'localhost.localdomain'];
    $dummyMobiles = ['09000000000', '639000000000', '09123456789', '639123456789'];
    $violations = [];
    $seen = [];

    $record = static function (int $lineNo, string $rule) use (&$violations, &$seen, $label): void {
        $k = "{$label}:{$lineNo}:{$rule}";
        if (!isset($seen[$k])) {
            $seen[$k] = true;
            $violations[] = ['file' => $label, 'line' => $lineNo, 'rule' => $rule];
        }
    };

    $lines = preg_split('/\r?\n/', $content) ?: [];
    foreach ($lines as $idx => $line) {
        $lineNo = $idx + 1;

        // 1. Secret env/config assignments
        if (preg_match_all('/(?:^|[\s,{\'"`])(DB_PASS|DB_PASSWORD|JIRA_API_TOKEN|LIBRARY_SSO_SECRET|SSH_PRIVATE_KEY|[A-Z][A-Z0-9_]{1,40}_(?:SECRET|TOKEN|PASSWORD|API_KEY))\s*[:=]\s*["\']?([^"\'\s,;}\r\n]+)/', $line, $envMatches, PREG_SET_ORDER)) {
            foreach ($envMatches as $m) {
                if (!gate_is_placeholder_secret((string) $m[2])) {
                    $record($lineNo, 'ENV_SECRET_KEY');
                }
            }
        }

        // 2. Authorization Bearer/Basic headers
        if (preg_match('/Authorization\s*:\s*(Bearer|Basic)\s+(?!\[REDACTED\])[^\s"\']{6,}/i', $line) === 1) {
            $record($lineNo, 'AUTH_HEADER');
        }

        // 3. Literal API tokens
        if (preg_match('/\b(ATATT[A-Za-z0-9_\-=]{10,}|ghp_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{20,})\b/', $line) === 1) {
            $record($lineNo, 'API_TOKEN_LITERAL');
        }

        // 4. Private key headers
        if (preg_match('/-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----/', $line) === 1) {
            $record($lineNo, 'PRIVATE_KEY_BLOCK');
        }

        // 5. Session cookies
        if (preg_match('/\b(ACTS_[A-Z0-9_]*SESSID|PHPSESSID)\s*[=:]\s*["\']?(?!\[REDACTED\])[A-Za-z0-9._-]{8,}/i', $line) === 1) {
            $record($lineNo, 'SESSION_COOKIE');
        }

        // 6. Non-QA-* / non-synthetic email addresses
        if (preg_match_all('/\b([A-Za-z0-9._%+-]+)@([A-Za-z0-9.-]+\.[A-Za-z]{2,})\b/', $line, $emailMatches, PREG_SET_ORDER)) {
            foreach ($emailMatches as $em) {
                $local = strtolower((string) $em[1]);
                $domain = strtolower((string) $em[2]);
                $isQa = str_starts_with($local, 'qa-') || str_starts_with($local, 'qa_') || str_starts_with($local, 'qa.');
                if (!$isQa && !in_array($domain, $safeDomains, true)) {
                    $record($lineNo, 'PII_EMAIL');
                }
            }
        }

        // 7. Philippine mobile numbers (skip synthetic dummies)
        if (preg_match_all('/(?<![0-9])(?:\+?63|0)9\d{2}[-\s]?\d{3}[-\s]?\d{4}(?![0-9])/', $line, $mobMatches)) {
            foreach ($mobMatches[0] as $mob) {
                $digits = preg_replace('/\D+/', '', (string) $mob) ?? '';
                if (!in_array($digits, $dummyMobiles, true)) {
                    $record($lineNo, 'PII_PH_MOBILE');
                }
            }
        }

        // 8. Structured student/employee PII fields not prefixed QA- or redacted
        if (preg_match_all('/["\']?(student_id|employee_id|student_no|employee_no|full_name|first_name|last_name|tin|sss|philhealth|pagibig)["\']?\s*[:=]\s*["\']?([^"\',;\r\n}]+)/i', $line, $piiMatches, PREG_SET_ORDER)) {
            foreach ($piiMatches as $pm) {
                $val = trim((string) $pm[2]);
                if ($val === '' || preg_match('/^QA-/i', $val) === 1 || gate_is_placeholder_secret($val)) {
                    continue;
                }
                $record($lineNo, 'PII_STRUCTURED_FIELD');
            }
        }
    }

    return $violations;
}

/**
 * Recursively scans files/directories for unredacted secrets and PII.
 *
 * @param list<string> $paths
 * @return array{ok: bool, scanned_files: int, skipped_binary: int, violations: list<array{file: string, line: int, rule: string}>, errors: list<string>}
 */
function gate_sanitize_paths(array $paths): array
{
    $scanned = 0;
    $skippedBinary = 0;
    $violations = [];
    $errors = [];

    $scanFile = static function (string $file) use (&$scanned, &$skippedBinary, &$violations, &$errors): void {
        if (!gate_is_text_scannable_file($file)) {
            $skippedBinary++;
            return;
        }
        $raw = @file_get_contents($file);
        if ($raw === false) {
            $errors[] = "Could not read file: {$file}";
            return;
        }
        $scanned++;
        $violations = array_merge($violations, gate_scan_text_for_leaks($raw, $file));
    };

    foreach ($paths as $target) {
        if (is_file($target)) {
            $scanFile($target);
            continue;
        }
        if (!is_dir($target)) {
            $errors[] = "Path not found: {$target}";
            continue;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($target, FilesystemIterator::SKIP_DOTS),
                static fn(SplFileInfo $f): bool => !($f->isDir() && $f->getFilename() === '.git')
            )
        );
        /** @var SplFileInfo $info */
        foreach ($it as $info) {
            if ($info->isFile()) {
                $scanFile($info->getPathname());
            }
        }
    }

    return [
        'ok' => $errors === [] && $violations === [],
        'scanned_files' => $scanned,
        'skipped_binary' => $skippedBinary,
        'violations' => $violations,
        'errors' => $errors,
    ];
}

/**
 * @param array{positional: list<string>, options: array<string, string|true>} $parsed
 */
function gate_cmd_sanitize(array $parsed): int
{
    $paths = array_values(array_filter(array_map('trim', $parsed['positional']), static fn(string $p): bool => $p !== ''));
    if ($paths === []) {
        fwrite(STDERR, "Usage: php scripts/jira_dev_gate.php sanitize <path> [<path2> ...]\n");
        return 1;
    }
    foreach ($paths as $p) {
        if (!file_exists($p)) {
            fwrite(STDERR, "SANITIZE ERROR: Path not found: {$p}\n");
            return 1;
        }
    }

    $res = gate_sanitize_paths($paths);
    if ($res['errors'] !== []) {
        foreach ($res['errors'] as $err) {
            fwrite(STDERR, "SANITIZE ERROR: {$err}\n");
        }
        return 1;
    }
    if ($res['violations'] !== []) {
        foreach ($res['violations'] as $v) {
            fwrite(STDERR, "SANITIZE FAIL: {$v['file']}:{$v['line']} [{$v['rule']}]\n");
        }
        return 2;
    }

    fwrite(STDOUT, "SANITIZE PASS: Scanned {$res['scanned_files']} file(s) ({$res['skipped_binary']} binary skipped) — 0 secret/PII findings.\n");
    return 0;
}

// --- Phase 4-5: attach-proof & Hard end-gate (SCRUM-762) ---

/**
 * Validates proof artifact coverage (UI desktop+mobile populated/error PNGs, backend _proof.txt)
 * and runs the pre-upload secret & PII sanitizer before any Jira upload.
 *
 * @return array{ok: bool, mode: string, artifacts: list<string>, ui_files: list<string>, backend_files: list<string>, sanitize_failed: bool, violations: list<array{file: string, line: int, rule: string}>, errors: list<string>}
 */
function gate_collect_and_validate_proof(string $issueKey, string $dir, string $mode = 'auto', ?string $summaryFile = null): array
{
    $key = gate_validate_scrum_key($issueKey);
    $modeNorm = strtolower(trim($mode));
    if ($key === null) {
        return ['ok' => false, 'mode' => $modeNorm, 'artifacts' => [], 'ui_files' => [], 'backend_files' => [], 'sanitize_failed' => false, 'violations' => [], 'errors' => ["Invalid Jira key: {$issueKey}"]];
    }
    if (!in_array($modeNorm, ['auto', 'ui', 'backend', 'fullstack'], true)) {
        return ['ok' => false, 'mode' => $modeNorm, 'artifacts' => [], 'ui_files' => [], 'backend_files' => [], 'sanitize_failed' => false, 'violations' => [], 'errors' => ["Invalid mode '{$mode}' (expected auto|ui|backend|fullstack)."]];
    }
    if (!is_dir($dir)) {
        return ['ok' => false, 'mode' => $modeNorm, 'artifacts' => [], 'ui_files' => [], 'backend_files' => [], 'sanitize_failed' => false, 'violations' => [], 'errors' => ["Artifacts directory not found: {$dir}"]];
    }
    if ($summaryFile !== null && $summaryFile !== '' && !is_file($summaryFile)) {
        return ['ok' => false, 'mode' => $modeNorm, 'artifacts' => [], 'ui_files' => [], 'backend_files' => [], 'sanitize_failed' => false, 'violations' => [], 'errors' => ["Summary file not found: {$summaryFile}"]];
    }

    $uiFiles = [];
    $backendFiles = [];
    $uiPattern = '/^' . preg_quote($key, '/') . '_AC(\d+)_([A-Za-z0-9_-]+)\.png$/i';
    $bePattern = '/^' . preg_quote($key, '/') . '_AC(\d+)_proof\.txt$/i';

    $it = new RecursiveIteratorIterator(
        new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            static fn(SplFileInfo $f): bool => !($f->isDir() && $f->getFilename() === '.git')
        )
    );
    /** @var SplFileInfo $info */
    foreach ($it as $info) {
        if (!$info->isFile()) {
            continue;
        }
        $name = $info->getFilename();
        if (preg_match($uiPattern, $name) === 1) {
            $uiFiles[] = $info->getPathname();
        } elseif (preg_match($bePattern, $name) === 1) {
            $backendFiles[] = $info->getPathname();
        }
    }
    sort($uiFiles, SORT_STRING);
    sort($backendFiles, SORT_STRING);

    $effectiveMode = $modeNorm;
    if ($effectiveMode === 'auto') {
        if ($uiFiles !== [] && $backendFiles !== []) {
            $effectiveMode = 'fullstack';
        } elseif ($uiFiles !== []) {
            $effectiveMode = 'ui';
        } elseif ($backendFiles !== []) {
            $effectiveMode = 'backend';
        }
    }

    $errors = [];
    if ($effectiveMode === 'auto') {
        $errors[] = "No matching proof artifacts found in {$dir} (expected {$key}_AC<n>_<state>.png and/or {$key}_AC<n>_proof.txt).";
    }
    if (in_array($effectiveMode, ['ui', 'fullstack'], true)) {
        if ($uiFiles === []) {
            $errors[] = "UI proof required but no {$key}_AC<n>_<state>.png screenshots found.";
        } else {
            $names = array_map(static fn(string $p): string => strtolower(basename($p)), $uiFiles);
            $hasDesktop = false;
            $hasMobile = false;
            $hasPopulated = false;
            $hasError = false;
            foreach ($names as $n) {
                if (str_contains($n, 'desktop')) {
                    $hasDesktop = true;
                }
                if (str_contains($n, 'mobile')) {
                    $hasMobile = true;
                }
                if (preg_match('/(populated|filled|success|loaded)/', $n) === 1) {
                    $hasPopulated = true;
                }
                if (preg_match('/(error|validation|invalid|fail)/', $n) === 1) {
                    $hasError = true;
                }
            }
            if (!$hasDesktop) {
                $errors[] = "Missing desktop viewport screenshot (filename token 'desktop').";
            }
            if (!$hasMobile) {
                $errors[] = "Missing mobile viewport screenshot (filename token 'mobile').";
            }
            if (!$hasPopulated) {
                $errors[] = "Missing populated/success state screenshot (filename token 'populated'|'filled'|'success'|'loaded').";
            }
            if (!$hasError) {
                $errors[] = "Missing validation/error state screenshot (filename token 'error'|'validation'|'invalid'|'fail').";
            }
        }
    }
    if (in_array($effectiveMode, ['backend', 'fullstack'], true) && $backendFiles === []) {
        $errors[] = "Backend proof required but no {$key}_AC<n>_proof.txt log found.";
    }

    $scanPaths = [$dir];
    if ($summaryFile !== null && $summaryFile !== '') {
        $scanPaths[] = $summaryFile;
    }
    $san = gate_sanitize_paths($scanPaths);
    $violations = $san['violations'];
    $sanitizeFailed = $violations !== [];
    if ($san['errors'] !== []) {
        $errors = array_merge($errors, $san['errors']);
    }

    $artifacts = array_merge($uiFiles, $backendFiles);
    return [
        'ok' => $errors === [] && !$sanitizeFailed,
        'mode' => $effectiveMode,
        'artifacts' => $artifacts,
        'ui_files' => $uiFiles,
        'backend_files' => $backendFiles,
        'sanitize_failed' => $sanitizeFailed,
        'violations' => $violations,
        'errors' => $errors,
    ];
}

/**
 * @param array{positional: list<string>, options: array<string, string|true>} $parsed
 */
function gate_cmd_attach_proof(array $parsed): int
{
    $key = gate_validate_scrum_key((string) ($parsed['positional'][0] ?? ''));
    $dir = trim((string) (is_string($parsed['options']['dir'] ?? null) ? $parsed['options']['dir'] : ''));
    $mode = trim((string) (is_string($parsed['options']['mode'] ?? null) ? $parsed['options']['mode'] : 'auto'));
    $summary = is_string($parsed['options']['summary'] ?? null) ? trim($parsed['options']['summary']) : null;
    $dryRun = isset($parsed['options']['dry-run']);

    if ($key === null || $dir === '') {
        fwrite(STDERR, "Usage: php scripts/jira_dev_gate.php attach-proof <SCRUM-###> --dir=<artifacts_dir> [--mode=auto|ui|backend|fullstack] [--summary=<md>] [--dry-run]\n");
        return 1;
    }

    $res = gate_collect_and_validate_proof($key, $dir, $mode, $summary);
    if ($res['sanitize_failed']) {
        foreach ($res['violations'] as $v) {
            fwrite(STDERR, "SANITIZE FAIL: {$v['file']}:{$v['line']} [{$v['rule']}]\n");
        }
        return 2;
    }
    if (!$res['ok']) {
        foreach ($res['errors'] as $err) {
            fwrite(STDERR, "ATTACH-PROOF FAIL: {$err}\n");
        }
        return 1;
    }

    $names = array_map('basename', $res['artifacts']);
    if ($dryRun) {
        fwrite(STDOUT, "ATTACH-PROOF DRY-RUN PASS: {$key} | mode={$res['mode']} | sanitizer=PASS | files=" . implode(', ', $names) . "\n");
        return 0;
    }

    $cfg = gate_load_jira_config();
    if (!$cfg['configured']) {
        fwrite(STDERR, "ATTACH-PROOF FAIL: Missing Jira credentials (JIRA_BASE_URL, JIRA_EMAIL, JIRA_API_TOKEN).\n");
        return 1;
    }

    foreach ($res['artifacts'] as $path) {
        $baseName = basename($path);
        $up = gate_upload_attachment($key, $path, $baseName, $cfg);
        if (!$up['ok']) {
            fwrite(STDERR, "ATTACH-PROOF FAIL: Upload failed for {$baseName} ({$up['error']}).\n");
            return 1;
        }
        $id = (string) ($up['body']['id'] ?? 'unknown');
        fwrite(STDOUT, "UPLOADED: {$baseName} (attachment id: {$id})\n");
    }

    fwrite(STDOUT, "ATTACH-PROOF PASS: {$key} uploaded " . count($res['artifacts']) . " sanitized artifact(s) (mode={$res['mode']}).\n");
    return 0;
}

/**
 * Extracts AC-1..AC-N from customfield_10045 (falling back to description).
 *
 * @return list<array{id: string, num: int, summary: string}>
 */
function gate_extract_acceptance_criteria(string $acText, string $descText = ''): array
{
    $source = trim($acText) !== '' ? $acText : $descText;
    if ($source === '') {
        return [];
    }
    $acs = [];
    $seq = 1;
    foreach (preg_split('/\r?\n/', $source) ?: [] as $rawLine) {
        $line = trim($rawLine);
        $line = (string) preg_replace('/^[-*+]\s+/', '', $line);
        $line = (string) preg_replace('/^\d+\.\s+/', '', $line);
        if ($line === '') {
            continue;
        }
        $isExplicitAc = preg_match('/^AC[- ]?(\d+)\b[:\s—–-]*(.*)$/i', $line, $m) === 1;
        $isGwt = preg_match('/\bgiven\b/i', $line) === 1
            && (preg_match('/\bwhen\b/i', $line) === 1 || preg_match('/\bthen\b/i', $line) === 1);
        if (!$isExplicitAc && !$isGwt) {
            continue;
        }
        $num = $isExplicitAc ? (int) $m[1] : $seq;
        $summary = strlen($line) > 140 ? substr($line, 0, 137) . '...' : $line;
        $acs[] = ['id' => "AC-{$num}", 'num' => $num, 'summary' => $summary];
        $seq++;
    }
    return $acs;
}

/**
 * Maps extracted AC-1..AC-N to uploaded Jira attachment filenames.
 *
 * @param list<array{id: string, num: int, summary: string}> $acs
 * @param list<array<string, mixed>> $attachments
 * @return array{ok: bool, matrix: list<array{id: string, summary: string, files: list<string>, status: string}>, unmapped: list<string>}
 */
function gate_map_acs_to_attachments(string $issueKey, array $acs, array $attachments): array
{
    $key = strtoupper($issueKey);
    $filenames = [];
    foreach ($attachments as $att) {
        if (is_array($att) && isset($att['filename']) && is_string($att['filename'])) {
            $filenames[] = $att['filename'];
        }
    }

    $matrix = [];
    $unmapped = [];
    foreach ($acs as $ac) {
        $pat = '/^' . preg_quote($key, '/') . '_AC-?' . $ac['num'] . '_[A-Za-z0-9_.-]+\.(png|txt|log|json)$/i';
        $matched = [];
        foreach ($filenames as $fn) {
            if (preg_match($pat, $fn) === 1) {
                $matched[] = $fn;
            }
        }
        $status = $matched !== [] ? 'MAPPED' : 'MISSING';
        if ($matched === []) {
            $unmapped[] = $ac['id'];
        }
        $matrix[] = ['id' => $ac['id'], 'summary' => $ac['summary'], 'files' => $matched, 'status' => $status];
    }

    return [
        'ok' => $acs !== [] && $unmapped === [],
        'matrix' => $matrix,
        'unmapped' => $unmapped,
    ];
}

/**
 * Runs local DB-free .github/ci-test-manifest.txt tests with DB_PORT=65530 and TZ=Asia/Manila.
 *
 * @return array{ok: bool, ran: int, results: list<string>, note: string}
 */
function gate_run_ci_test_manifest(string $repoDir): array
{
    $manifest = rtrim($repoDir, "\\/") . '/.github/ci-test-manifest.txt';
    if (!is_file($manifest)) {
        return ['ok' => true, 'ran' => 0, 'results' => [], 'note' => 'SKIP: .github/ci-test-manifest.txt not found.'];
    }
    $lines = file($manifest, FILE_IGNORE_NEW_LINES) ?: [];
    $ran = 0;
    $results = [];
    $env = getenv() ?: [];
    $env['DB_PORT'] = '65530';
    $env['TZ'] = 'Asia/Manila';

    foreach ($lines as $rawLine) {
        $entry = trim($rawLine);
        if ($entry === '' || str_starts_with($entry, '#')) {
            continue;
        }
        $fullPath = rtrim($repoDir, "\\/") . '/' . ltrim($entry, "\\/");
        if (!is_file($fullPath)) {
            return ['ok' => false, 'ran' => $ran, 'results' => array_merge($results, ["MISSING: {$entry}"]), 'note' => "Manifest test file not found: {$entry}"];
        }
        $lower = strtolower($entry);
        if (str_ends_with($lower, '.php')) {
            $cmd = [PHP_BINARY, $fullPath];
        } elseif (preg_match('/\.test\.(js|mjs|cjs)$/', $lower) === 1) {
            $cmd = ['node', '--test', $fullPath];
        } elseif (preg_match('/\.(js|mjs|cjs)$/', $lower) === 1) {
            $cmd = ['node', $fullPath];
        } elseif (str_ends_with($lower, '.py')) {
            $cmd = [PHP_OS_FAMILY === 'Windows' ? 'python' : 'python3', $fullPath];
        } else {
            return ['ok' => false, 'ran' => $ran, 'results' => array_merge($results, ["UNSUPPORTED: {$entry}"]), 'note' => "Unsupported test extension: {$entry}"];
        }

        $proc = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $repoDir, $env);
        if (!is_resource($proc)) {
            return ['ok' => false, 'ran' => $ran, 'results' => array_merge($results, ["EXEC_FAIL: {$entry}"]), 'note' => "Failed to start test runner for {$entry}"];
        }
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        $ran++;
        if ($code !== 0) {
            $results[] = "FAIL ({$code}): {$entry}";
            return ['ok' => false, 'ran' => $ran, 'results' => $results, 'note' => "Test failed ({$code}): {$entry}"];
        }
        $results[] = "PASS: {$entry}";
    }

    return ['ok' => true, 'ran' => $ran, 'results' => $results, 'note' => $ran === 0 ? 'SKIP: manifest has no active test entries.' : "PASS: {$ran} manifest test(s) passed."];
}

/**
 * Evaluates all Phase 5 hard End-Gate checks without mutating Jira.
 *
 * @param array<string, mixed> $issue
 * @param list<string> $commitSubjects
 * @param array{ok: bool, ran: int, results: list<string>, note: string} $testResult
 * @return array{ok: bool, errors: list<string>, start_iso: string, phase_minutes: array<string, float>, matrix: list<array{id: string, summary: string, files: list<string>, status: string}>}
 */
function gate_evaluate_end_gate(array $issue, array $commitSubjects, string $issueKey, array $testResult): array
{
    $fields = is_array($issue['fields'] ?? null) ? $issue['fields'] : [];
    $errors = [];

    $status = trim((string) ($fields['status']['name'] ?? ''));
    if (strtolower($status) !== 'in progress') {
        $errors[] = "Issue {$issueKey} must be 'In Progress' to transition to 'In Review' (current: '{$status}').";
    }

    $startIso = trim((string) ($fields['customfield_10050'] ?? ''));
    if ($startIso === '' || strtotime($startIso) === false) {
        $errors[] = "Missing or invalid customfield_10050 (Start Timestamp) on {$issueKey}.";
    }

    $comments = is_array($fields['comment']['comments'] ?? null) ? $fields['comment']['comments'] : [];
    $ab = gate_check_anti_batching($comments, $commitSubjects, $issueKey);
    if (!$ab['ok']) {
        foreach ($ab['errors'] as $err) {
            $errors[] = "{$ab['code']}: {$err}";
        }
    }

    $acText = gate_adf_to_text($fields['customfield_10045'] ?? '');
    $descText = gate_adf_to_text($fields['description'] ?? '');
    $acs = gate_extract_acceptance_criteria($acText, $descText);
    $attachments = is_array($fields['attachment'] ?? null) ? $fields['attachment'] : [];
    $trace = gate_map_acs_to_attachments($issueKey, $acs, $attachments);
    if ($acs === []) {
        $errors[] = "No Given/When/Then acceptance criteria found on {$issueKey} (customfield_10045 / description).";
    } elseif (!$trace['ok']) {
        $errors[] = 'Unmapped AC attachment(s): ' . implode(', ', $trace['unmapped']);
    }

    if (!$testResult['ok']) {
        $errors[] = 'CI test manifest failed: ' . $testResult['note'];
    }

    return [
        'ok' => $errors === [],
        'errors' => $errors,
        'start_iso' => $startIso,
        'phase_minutes' => $ab['phase_minutes'],
        'matrix' => $trace['matrix'],
    ];
}

/**
 * @param array<string, float> $phaseMinutes
 * @param list<array{id: string, summary: string, files: list<string>, status: string}> $matrix
 * @param array{ok: bool, ran: int, results: list<string>, note: string} $testResult
 * @return array<string, mixed>
 */
function gate_build_end_gate_adf(
    string $issueKey,
    string $startIso,
    string $endIso,
    string $stamp,
    array $phaseMinutes,
    array $matrix,
    array $testResult
): array {
    $startTs = strtotime($startIso) ?: time();
    $endTs = strtotime($endIso) ?: time();
    $totalMins = round(max(0, $endTs - $startTs) / 60, 1);
    $phaseBreakdown = sprintf(
        'P1: %sm | P2: %sm | P3: %sm',
        $phaseMinutes['P1'] ?? 0,
        $phaseMinutes['P2'] ?? 0,
        $phaseMinutes['P3'] ?? 0
    );

    $effortRows = [
        ['Start (customfield_10050)', $startIso],
        ['End (customfield_10051)', $endIso],
        ['Total Elapsed (mins)', (string) $totalMins],
        ['Phase Breakdown', $phaseBreakdown],
        ['CI Test Manifest', $testResult['note']],
    ];

    $acRows = [];
    foreach ($matrix as $row) {
        $acRows[] = [$row['id'], $row['summary'], $row['files'] !== [] ? implode(', ', $row['files']) : '-', $row['status']];
    }

    return gate_adf_doc([
        [
            'type' => 'paragraph',
            'content' => [
                ['type' => 'text', 'text' => "[GATE-END | {$stamp}]", 'marks' => [['type' => 'strong']]],
                ['type' => 'text', 'text' => " {$issueKey} — Handoff & Effort Breakdown (In Progress -> In Review)"],
            ],
        ],
        gate_adf_table(['Metric', 'Value'], $effortRows),
        gate_adf_table(['AC ID', 'Requirement Summary', 'Jira Attachment(s)', 'Status'], $acRows),
    ]);
}

/**
 * @param array{positional: list<string>, options: array<string, string|true>} $parsed
 */
function gate_cmd_end_gate(array $parsed): int
{
    $key = gate_validate_scrum_key((string) ($parsed['positional'][0] ?? ''));
    $repoDir = trim((string) (is_string($parsed['options']['repo'] ?? null) ? $parsed['options']['repo'] : (getcwd() ?: '.')));
    $dryRun = isset($parsed['options']['dry-run']);

    if ($key === null) {
        fwrite(STDERR, "Usage: php scripts/jira_dev_gate.php end-gate <SCRUM-###> [--repo=<path>] [--dry-run]\n");
        return 1;
    }

    $cfg = gate_load_jira_config();
    if (!$cfg['configured']) {
        fwrite(STDERR, "END-GATE FAIL: Missing Jira credentials (JIRA_BASE_URL, JIRA_EMAIL, JIRA_API_TOKEN).\n");
        return 1;
    }

    $issueUrl = "{$cfg['JIRA_BASE_URL']}/rest/api/3/issue/" . rawurlencode($key);
    $issueRes = gate_http_request('GET', "{$issueUrl}?fields=status,summary,description,customfield_10045,customfield_10050,customfield_10051,attachment,comment", $cfg);
    if (!$issueRes['ok'] || !is_array($issueRes['body'])) {
        fwrite(STDERR, "END-GATE FAIL: Could not fetch {$key} ({$issueRes['error']}).\n");
        return 1;
    }

    $subjects = [];
    if (is_dir($repoDir . '/.git')) {
        $log = gate_exec_git($repoDir, ['log', 'origin/dev..HEAD', '--pretty=format:%s']);
        if ($log['code'] === 0) {
            $subjects = array_values(array_filter(preg_split('/\r?\n/', $log['stdout']) ?: [], static fn(string $s): bool => trim($s) !== ''));
        }
    }

    $testResult = gate_run_ci_test_manifest($repoDir);
    $eval = gate_evaluate_end_gate($issueRes['body'], $subjects, $key, $testResult);
    if (!$eval['ok']) {
        foreach ($eval['errors'] as $err) {
            fwrite(STDERR, "END-GATE FAIL: {$err}\n");
        }
        return 1;
    }

    $endIso = gate_format_manila_iso();
    $stamp = date('Y-m-d H:i +08:00');
    $adf = gate_build_end_gate_adf($key, $eval['start_iso'], $endIso, $stamp, $eval['phase_minutes'], $eval['matrix'], $testResult);
    $adfText = gate_adf_to_text($adf);

    if (gate_has_local_file_uri($adfText)) {
        fwrite(STDERR, "END-GATE FAIL: Generated handoff comment contains forbidden local file:/// link.\n");
        return 1;
    }
    $leaks = gate_scan_text_for_leaks($adfText, 'end-gate-comment');
    if ($leaks !== []) {
        foreach ($leaks as $v) {
            fwrite(STDERR, "SANITIZE FAIL: {$v['file']}:{$v['line']} [{$v['rule']}]\n");
        }
        return 2;
    }

    if ($dryRun) {
        fwrite(STDOUT, "END-GATE DRY-RUN PASS: {$key} | customfield_10051={$endIso} | transition=31 (In Review) | ACs=" . count($eval['matrix']) . "\n");
        fwrite(STDOUT, $adfText);
        return 0;
    }

    // 1. Write customfield_10051 (Asia/Manila +0800)
    $putRes = gate_http_request('PUT', $issueUrl, $cfg, ['fields' => ['customfield_10051' => $endIso]]);
    if (!$putRes['ok']) {
        fwrite(STDERR, "END-GATE FAIL: Failed to set customfield_10051 on {$key} ({$putRes['error']}).\n");
        return 1;
    }

    // 2. Transition In Progress -> In Review (transition ID 31)
    $trList = gate_http_request('GET', "{$issueUrl}/transitions", $cfg);
    if (!$trList['ok'] || !is_array($trList['body']['transitions'] ?? null)) {
        fwrite(STDERR, "END-GATE FAIL: Could not fetch transitions for {$key} ({$trList['error']}).\n");
        return 1;
    }
    $has31 = false;
    foreach ($trList['body']['transitions'] as $t) {
        if (is_array($t) && (string) ($t['id'] ?? '') === '31') {
            $has31 = true;
            break;
        }
    }
    if (!$has31) {
        fwrite(STDERR, "END-GATE FAIL: Transition ID 31 (In Review) not available on {$key}.\n");
        return 1;
    }
    $postTr = gate_http_request('POST', "{$issueUrl}/transitions", $cfg, ['transition' => ['id' => '31']]);
    if (!$postTr['ok']) {
        fwrite(STDERR, "END-GATE FAIL: Failed to transition {$key} to In Review ({$postTr['error']}).\n");
        return 1;
    }

    // 3. Post Handoff & Effort Breakdown ADF Comment
    $postCm = gate_http_request('POST', "{$issueUrl}/comment", $cfg, ['body' => $adf]);
    if (!$postCm['ok']) {
        fwrite(STDERR, "END-GATE FAIL: Failed to post [GATE-END] comment ({$postCm['error']}).\n");
        return 1;
    }

    fwrite(STDOUT, "END-GATE PASS: {$key} transitioned to In Review (31) | customfield_10051={$endIso} | ACs=" . count($eval['matrix']) . "\n");
    return 0;
}

// --- Self-Test ---

function gate_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
}

function run_self_test(): int
{
    // 1. Migrated verify-release-pr checks (4/4 parity)
    $r1 = evaluate_release_pr('SCRUM-667: Release dev to tst', "- [x] Verified on dev\n", '');
    gate_assert($r1['ok'] && $r1['keys'] === ['SCRUM-667'], 'verify-release-pr accepts valid PR');
    $r2 = evaluate_release_pr('Release without ticket', "- [x] Checked\n", 'chore: misc');
    gate_assert(!$r2['ok'], 'verify-release-pr rejects missing Jira key');
    $r3 = evaluate_release_pr('scrum-667 release', "- [ ] Unchecked item\n", '');
    gate_assert(!$r3['ok'], 'verify-release-pr rejects unchecked checklist');
    $r4 = evaluate_release_pr('Release batch', '', 'SCRUM-667 [P3]: onboard dev');
    gate_assert($r4['ok'] && $r4['keys'] === ['SCRUM-667'], 'verify-release-pr accepts commit-backed key');

    // 1b. Gate-2 Jira evidence & legacy_cutover_cohort checks (SCRUM-763)
    $validReleaseIssue = [
        'fields' => [
            'status' => ['name' => 'In Review'],
            'customfield_10050' => '2026-12-31T18:00:00.000+0800',
            'customfield_10051' => '2026-12-31T18:10:00.000+0800',
            'attachment' => [['filename' => 'SCRUM-763_AC1_proof.png']],
            'comment' => [
                'comments' => [
                    ['created' => '2026-12-31T18:01:00.000+0800', 'body' => '[GATE-PLAN | 2026-12-31 18:01 +08:00]'],
                    ['created' => '2026-12-31T18:02:00.000+0800', 'body' => '[GATE-P1 | 2026-12-31 18:02 +08:00]'],
                    ['created' => '2026-12-31T18:04:00.000+0800', 'body' => '[GATE-P2 | 2026-12-31 18:04 +08:00]'],
                    ['created' => '2026-12-31T18:06:00.000+0800', 'body' => '[GATE-P3 | 2026-12-31 18:06 +08:00]'],
                    ['created' => '2026-12-31T18:10:00.000+0800', 'body' => '[END-GATE | 2026-12-31 18:10 +08:00]'],
                ],
            ],
        ],
    ];
    $g2Ok = evaluate_release_pr(
        'SCRUM-763: Release to tst',
        "- [x] End gate verified\n",
        "SCRUM-763 [P1]: a\nSCRUM-763 [P2]: b\nSCRUM-763 [P3]: c",
        fn (string $k): array => ['ok' => true, 'issue' => $validReleaseIssue, 'error' => '']
    );
    gate_assert($g2Ok['ok'], 'Gate-2 passes when story has In Review, timestamps, sequential P1..P4, and attachment');

    $missingEvidenceIssue = ['fields' => ['status' => ['name' => 'In Progress'], 'customfield_10050' => '', 'customfield_10051' => '', 'attachment' => [], 'comment' => ['comments' => []]]];
    $g2Fail763 = evaluate_release_pr(
        'SCRUM-763: Release with legacy_cutover_cohort',
        "- [x] Checked\nlegacy_cutover_cohort: SCRUM-433\n",
        '',
        fn (string $k): array => ['ok' => true, 'issue' => $missingEvidenceIssue, 'error' => '']
    );
    gate_assert(!$g2Fail763['ok'], 'Gate-2 blocks #13+ story (SCRUM-763) even with legacy_cutover_cohort');

    $g2LegacyOk = evaluate_release_pr(
        'SCRUM-433: Cutover Sprint 1-3 Bootstrap',
        "- [x] Audited cutover\nlegacy_cutover_cohort: SCRUM-433\n",
        'SCRUM-762 [P3]: bootstrap',
        fn (string $k): array => ['ok' => true, 'issue' => $missingEvidenceIssue, 'error' => '']
    );
    gate_assert($g2LegacyOk['ok'] && in_array('SCRUM-762', $g2LegacyOk['legacy_exempt'], true), 'Gate-2 accepts legacy_cutover_cohort for SCRUM-433 and #1-#12 (SCRUM-664..SCRUM-762)');

    // 2. Secret redaction & timezone
    gate_assert(str_ends_with(date('Y-m-d H:i:s P'), '+08:00'), 'timezone is Asia/Manila (+08:00)');
    $redacted = gate_redact('Authorization: Bearer secretToken123456 ATATT3xFakeToken', ['secretToken123456']);
    gate_assert(!str_contains($redacted, 'secretToken123456') && !str_contains($redacted, 'ATATT3xFakeToken'), 'gate_redact masks secrets');

    // 3. audit-sprint readiness evaluation
    gate_assert(gate_has_gwt_ac('Given a user, When saved, Then persisted.', ''), 'detects GWT AC');
    gate_assert(!gate_has_gwt_ac('Should work properly.', ''), 'rejects non-GWT AC');

    $storyReady = gate_evaluate_sprint_story([
        'key' => 'SCRUM-101',
        'fields' => [
            'summary' => 'Add migration table in Employee Portal',
            'status' => ['name' => 'To Do'],
            'priority' => ['name' => 'Medium'],
            'customfield_10045' => 'Given schema, When migrate runs, Then table exists.',
            'issuelinks' => [[
                'type' => ['inward' => 'is blocked by', 'outward' => 'blocks'],
                'inwardIssue' => ['key' => 'SCRUM-99', 'fields' => ['status' => ['name' => 'In Review']]],
            ]],
        ],
    ]);
    gate_assert($storyReady['ready'] === 'READY', 'story with In Review blocker and GWT AC is READY');

    $storyBlocked = gate_evaluate_sprint_story([
        'key' => 'SCRUM-102',
        'fields' => [
            'summary' => 'Student Portal UI dashboard',
            'status' => ['name' => 'To Do'],
            'priority' => ['name' => 'Highest'],
            'customfield_10045' => 'Given student, When opened, Then rendered.',
            'issuelinks' => [[
                'type' => ['inward' => 'is blocked by', 'outward' => 'blocks'],
                'inwardIssue' => ['key' => 'SCRUM-101', 'fields' => ['status' => ['name' => 'In Progress']]],
            ]],
        ],
    ]);
    gate_assert($storyBlocked['ready'] === 'BLOCKED', 'story with In Progress blocker is BLOCKED');

    $storyNeedsRef = gate_evaluate_sprint_story([
        'key' => 'SCRUM-103',
        'fields' => [
            'summary' => 'Misc cleanup task',
            'status' => ['name' => 'To Do'],
            'priority' => ['name' => 'Low'],
            'description' => 'Do something later.',
        ],
    ]);
    gate_assert($storyNeedsRef['ready'] === 'NEEDS_REFINEMENT' && count($storyNeedsRef['reasons']) === 2, 'story missing GWT and repo scope is NEEDS_REFINEMENT');

    // 4. Foundations-First ordering (UI Highest < API < Auth/Core < DB migration)
    $sUi = gate_evaluate_sprint_story(['key' => 'SCRUM-201', 'fields' => ['summary' => 'Employee Portal UI modal', 'priority' => ['name' => 'Highest'], 'customfield_10045' => 'Given a, When b, Then c.']]);
    $sApi = gate_evaluate_sprint_story(['key' => 'SCRUM-202', 'fields' => ['summary' => 'Employee Portal API endpoint', 'priority' => ['name' => 'Low'], 'customfield_10045' => 'Given a, When b, Then c.']]);
    $sCore = gate_evaluate_sprint_story(['key' => 'SCRUM-203', 'fields' => ['summary' => 'Employee Portal RBAC middleware', 'priority' => ['name' => 'Low'], 'customfield_10045' => 'Given a, When b, Then c.']]);
    $sDb = gate_evaluate_sprint_story(['key' => 'SCRUM-204', 'fields' => ['summary' => 'Employee Portal SQL migration', 'priority' => ['name' => 'Lowest'], 'customfield_10045' => 'Given a, When b, Then c.']]);
    $ordered = array_column(gate_sort_foundations_first([$sUi, $sApi, $sCore, $sDb]), 'key');
    gate_assert($ordered === ['SCRUM-204', 'SCRUM-203', 'SCRUM-202', 'SCRUM-201'], 'Foundations-First sorts DB -> Auth/Core -> API -> UI');

    // 5. Offline markdown parser & 11-column header
    $sampleMd = <<<'MD'
| Key | Repo(s) | Title | Status | Assignee | SP | Priority | GWT AC? | Blocked By | Blocks | Ready? |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| SCRUM-301 | devsecops-templates | Core gate script | To Do | Hadje | 3 | High | Yes | - | SCRUM-302 | READY |
| SCRUM-302 | employee | Portal UI integration | To Do | Jhon | 2 | Medium | Yes | SCRUM-301 (To Do) | - | BLOCKED |
MD;
    $parsedIssues = gate_parse_offline_sprint_md($sampleMd);
    gate_assert(count($parsedIssues) === 2, 'offline sprint markdown parses 2 rows');
    $evalOffline = array_map('gate_evaluate_sprint_story', $parsedIssues);
    $rendered = gate_render_sprint_audit_md('42', $evalOffline, 'offline');
    gate_assert(str_contains($rendered, '| Key | Repo(s) | Title | Status | Assignee | SP | Priority | GWT AC? | Blocked By | Blocks | Ready? |'), 'renders exact 11-column header');
    gate_assert(str_contains($rendered, 'GATE 0 (HALT)'), 'renders GATE 0 (HALT) notice');

    // 6. Gate-1 start preconditions, timestamp, slug & receipt
    gate_assert(gate_validate_scrum_key('scrum-760') === 'SCRUM-760', 'normalizes valid SCRUM key');
    gate_assert(gate_validate_scrum_key('OPS-1') === null, 'rejects non-SCRUM key');
    gate_assert(gate_validate_slug('start-gate-1'), 'accepts valid lowercase slug');
    gate_assert(!gate_validate_slug('Bad_Slug!'), 'rejects invalid slug');
    $iso = gate_format_manila_iso(1735603200);
    gate_assert(preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.000\+0800$/', $iso) === 1, 'formats ISO-8601 Asia/Manila +0800 timestamp');

    $startOk = gate_evaluate_start_preconditions([
        'fields' => [
            'status' => ['name' => 'To Do'],
            'customfield_10050' => '',
            'issuelinks' => [[
                'type' => ['inward' => 'is blocked by', 'outward' => 'blocks'],
                'inwardIssue' => ['key' => 'SCRUM-759', 'fields' => ['status' => ['name' => 'In Review']]],
            ]],
        ],
    ]);
    gate_assert($startOk['ok'] && !$startOk['rework_resume'], 'unblocked start passes without rework flag');

    $startBlocked = gate_evaluate_start_preconditions([
        'fields' => [
            'status' => ['name' => 'To Do'],
            'issuelinks' => [[
                'type' => ['inward' => 'is blocked by', 'outward' => 'blocks'],
                'inwardIssue' => ['key' => 'SCRUM-713', 'fields' => ['status' => ['name' => 'To Do']]],
            ]],
        ],
    ]);
    gate_assert(!$startBlocked['ok'] && str_contains($startBlocked['blockers'][0], 'SCRUM-713'), 'start rejects unresolved blocker');

    $startRework = gate_evaluate_start_preconditions([
        'fields' => [
            'status' => ['name' => 'In Progress'],
            'customfield_10050' => '2026-12-30T09:00:00.000+0800',
            'issuelinks' => [],
        ],
    ]);
    gate_assert($startRework['ok'] && $startRework['rework_resume'] && $startRework['existing_start'] === '2026-12-30T09:00:00.000+0800', 'rework resume preserves existing customfield_10050');
    $resumeAdf = gate_build_rework_resume_adf('SCRUM-760', 'feature/SCRUM-760-fix', $startRework['existing_start'], '2026-12-31 10:00 +08:00');
    gate_assert(str_contains(gate_adf_to_text($resumeAdf), '[REWORK-RESUME | 2026-12-31 10:00 +08:00]'), 'rework ADF includes [REWORK-RESUME] stamp');

    $tmpGit = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'acts_gate_receipt_' . bin2hex(random_bytes(4));
    mkdir($tmpGit, 0755, true);
    try {
        $rp = gate_write_started_receipt($tmpGit, ['key' => 'SCRUM-760', 'branch' => 'feature/SCRUM-760-demo', 'started_at' => $iso, 'customfield_10050' => $iso, 'rework_resume' => false]);
        gate_assert(is_file($rp) && str_contains((string) file_get_contents($rp), '"SCRUM-760"'), 'writes .started receipt file');
    } finally {
        @unlink($tmpGit . '/acts-gate/SCRUM-760.started');
        @rmdir($tmpGit . '/acts-gate');
        @rmdir($tmpGit);
    }

    // 7. Phase 2-3 plan, phase & anti-batching inspector
    $planA = "# Plan\nArchetype A\n## P1: UI states\n## P2: API & RBAC\n## P3: Core PDO migration\n## P4: Verification\n";
    $pvA = gate_validate_plan_markdown($planA);
    gate_assert($pvA['ok'] && $pvA['archetype'] === 'A' && count($pvA['phases']) === 4, 'validates Archetype A 4-phase plan');
    $planBad = "# Plan\nArchetype B\nSee file:///C:/secret\n## P1: Contract\n";
    $pvBad = gate_validate_plan_markdown($planBad);
    gate_assert(!$pvBad['ok'] && count($pvBad['errors']) >= 2, 'rejects file:/// URI and missing phases in plan');
    $planAdf = gate_build_plan_adf('SCRUM-761', 'A', $pvA['phases'], '2026-12-31 11:00 +08:00');
    gate_assert(str_contains(gate_adf_to_text($planAdf), '[GATE-PLAN | 2026-12-31 11:00 +08:00]'), 'plan ADF includes [GATE-PLAN] stamp');

    $phaseCommits = [
        ['sha' => 'abc123def456', 'short_sha' => 'abc123d', 'date' => '2026-12-31T11:10:00+08:00', 'subject' => 'SCRUM-761 [P1]: add plan command'],
    ];
    gate_assert(gate_find_phase_commit($phaseCommits, 'SCRUM-761', 'P1') !== null, 'finds atomic [P1] commit');
    gate_assert(gate_find_phase_commit($phaseCommits, 'SCRUM-761', 'P2') === null, 'rejects missing [P2] commit');
    $phaseAdf = gate_build_phase_adf('SCRUM-761', 'P1', '2026-12-31 11:10 +08:00', '11:00 -> 11:10 +08:00 (10 min)', 'abc123d — scripts/jira_dev_gate.php', 'Used ADF v1', 'php -l => OK', 'None');
    $phaseText = gate_adf_to_text($phaseAdf);
    gate_assert(str_contains($phaseText, 'Phase Window & Elapsed Mins') && str_contains($phaseText, 'Plan Deviations') && !gate_has_local_file_uri($phaseText), 'phase ADF renders 5-column table without file:/// links');

    $okComments = [
        ['created' => '2026-12-31T10:00:00+08:00', 'body' => '[GATE-PLAN | 2026-12-31 10:00 +08:00]'],
        ['created' => '2026-12-31T10:05:00+08:00', 'body' => '[GATE-P1 | 2026-12-31 10:05 +08:00]'],
        ['created' => '2026-12-31T10:12:00+08:00', 'body' => '[GATE-P2 | 2026-12-31 10:12 +08:00]'],
        ['created' => '2026-12-31T10:20:00+08:00', 'body' => '[GATE-P3 | 2026-12-31 10:20 +08:00]'],
    ];
    $okSubjects = ['SCRUM-761 [P1]: a', 'SCRUM-761 [P2]: b', 'SCRUM-761 [P3]: c'];
    gate_assert(gate_check_anti_batching($okComments, $okSubjects, 'SCRUM-761')['ok'], 'anti-batching passes staggered P1..P3 with commits');

    $batchedComments = [
        ['created' => '2026-12-31T10:00:00+08:00', 'body' => '[GATE-PLAN]'],
        ['created' => '2026-12-31T10:20:00+08:00', 'body' => '[GATE-P1]'],
        ['created' => '2026-12-31T10:20:20+08:00', 'body' => '[GATE-P2]'],
        ['created' => '2026-12-31T10:20:40+08:00', 'body' => '[GATE-P3]'],
    ];
    $batchedRes = gate_check_anti_batching($batchedComments, $okSubjects, 'SCRUM-761');
    gate_assert(!$batchedRes['ok'] && $batchedRes['code'] === 'ANTI_BATCH_VIOLATION', 'flags ANTI_BATCH_VIOLATION for <60s batch comments');

    $missingP2 = gate_check_anti_batching([$okComments[0], $okComments[1], $okComments[3]], ['SCRUM-761 [P1]: a', 'SCRUM-761 [P2]: b'], 'SCRUM-761');
    gate_assert(!$missingP2['ok'] && $missingP2['code'] === 'ANTI_BATCH_VIOLATION', 'flags ANTI_BATCH_VIOLATION for missing P2 comment and P3 commit');

    $outOfOrder = gate_check_anti_batching([
        ['created' => '2026-12-31T10:00:00+08:00', 'body' => '[GATE-PLAN]'],
        ['created' => '2026-12-31T10:15:00+08:00', 'body' => '[GATE-P1]'],
        ['created' => '2026-12-31T10:10:00+08:00', 'body' => '[GATE-P2]'],
        ['created' => '2026-12-31T10:20:00+08:00', 'body' => '[GATE-P3]'],
    ], $okSubjects, 'SCRUM-761');
    gate_assert(!$outOfOrder['ok'] && $outOfOrder['code'] === 'ANTI_BATCH_VIOLATION', 'flags ANTI_BATCH_VIOLATION for out-of-order phase comments');

    // 8. Pre-upload secret & PII sanitizer (SCRUM-762)
    $dirtySample = implode("\n", [
        'DB_PASS=superSecretDbPass',
        'JIRA_API_TOKEN=ATATT3xFakeJiraTokenValue99',
        'LIBRARY_SSO_SECRET=ssoSecretValue123',
        'SSH_PRIVATE_KEY=someRawKeyBlob',
        'Authorization: Bearer liveBearerToken999',
        'Authorization: Basic dXNlcjpwYXNzMTIz',
        'Cookie: ACTS_EMP_SESSID=sess9876543210ab',
        '-----BEGIN OPENSSH PRIVATE KEY-----',
        'user=juan.delacruz@actscolleges.edu.ph',
        'mobile=+639171234567',
        '{"student_id": "2026-00412", "full_name": "Juan Dela Cruz"}',
    ]);
    $dirtyFindings = gate_scan_text_for_leaks($dirtySample, 'dirty.log');
    $rulesFound = array_unique(array_column($dirtyFindings, 'rule'));
    foreach (['ENV_SECRET_KEY', 'AUTH_HEADER', 'API_TOKEN_LITERAL', 'PRIVATE_KEY_BLOCK', 'SESSION_COOKIE', 'PII_EMAIL', 'PII_PH_MOBILE', 'PII_STRUCTURED_FIELD'] as $expectedRule) {
        gate_assert(in_array($expectedRule, $rulesFound, true), "sanitizer detects {$expectedRule}");
    }
    $serializedFindings = (string) json_encode($dirtyFindings);
    foreach (['superSecretDbPass', 'ATATT3xFakeJiraTokenValue99', 'ssoSecretValue123', 'liveBearerToken999', 'sess9876543210ab', 'juan.delacruz', '09171234567', '2026-00412', 'Juan Dela Cruz'] as $rawVal) {
        gate_assert(!str_contains($serializedFindings, $rawVal), "sanitizer output never leaks raw value");
    }

    $cleanSample = implode("\n", [
        'DB_PASS=[REDACTED]',
        'JIRA_API_TOKEN=[REDACTED]',
        'Authorization: Bearer [REDACTED]',
        'Cookie: ACTS_EMP_SESSID=[REDACTED]',
        'tester=qa-student1@example.test',
        'staff=qa-emp@actscolleges.edu.ph',
        '{"student_id": "QA-2026-001", "full_name": "QA-Test Student"}',
    ]);
    gate_assert(gate_scan_text_for_leaks($cleanSample, 'clean.log') === [], 'sanitizer passes redacted secrets and QA-* synthetic PII');
    $bomFindings = gate_scan_text_for_leaks("\xEF\xBB\xBFDB_PASS=bomSecret123", 'bom.env');
    gate_assert(count($bomFindings) === 1 && $bomFindings[0]['rule'] === 'ENV_SECRET_KEY', 'sanitizer strips UTF-8 BOM before scanning line 1');

    $tmpSan = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'acts_sanitize_test_' . bin2hex(random_bytes(4));
    mkdir($tmpSan, 0755, true);
    try {
        file_put_contents($tmpSan . '/clean.log', $cleanSample);
        file_put_contents($tmpSan . '/shot.png', "\x89PNG\r\n\x1a\n\0\0DB_PASS=notText");
        $sanRes = gate_sanitize_paths([$tmpSan]);
        gate_assert($sanRes['ok'] && $sanRes['scanned_files'] === 1 && $sanRes['skipped_binary'] === 1, 'sanitize skips binary .png and passes clean text file');
    } finally {
        @unlink($tmpSan . '/clean.log');
        @unlink($tmpSan . '/shot.png');
        @rmdir($tmpSan);
    }

    // 9. Phase 4-5 attach-proof & hard end-gate (SCRUM-762)
    $tmpProof = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'acts_proof_test_' . bin2hex(random_bytes(4));
    mkdir($tmpProof, 0755, true);
    try {
        file_put_contents($tmpProof . '/SCRUM-762_AC1_desktop_populated.png', "\x89PNG\r\n\x1a\n\0\0");
        $uiMissing = gate_collect_and_validate_proof('SCRUM-762', $tmpProof, 'ui');
        gate_assert(!$uiMissing['ok'] && !$uiMissing['sanitize_failed'], 'attach-proof rejects UI proof missing mobile/error screenshot');

        file_put_contents($tmpProof . '/SCRUM-762_AC1_mobile_error.png', "\x89PNG\r\n\x1a\n\0\0");
        $uiOk = gate_collect_and_validate_proof('SCRUM-762', $tmpProof, 'ui');
        gate_assert($uiOk['ok'] && count($uiOk['ui_files']) === 2, 'attach-proof accepts desktop+mobile populated+error UI screenshots');

        file_put_contents($tmpProof . '/SCRUM-762_AC2_proof.txt', "HTTP 200\ntransaction_id=TXN-20261231-QA1\n");
        $fsOk = gate_collect_and_validate_proof('SCRUM-762', $tmpProof, 'auto');
        gate_assert($fsOk['ok'] && $fsOk['mode'] === 'fullstack', 'attach-proof auto-detects fullstack mode');

        file_put_contents($tmpProof . '/SCRUM-762_AC2_proof.txt', "JIRA_API_TOKEN=ATATT3xSecretLeakTest999\n");
        $leakAbort = gate_collect_and_validate_proof('SCRUM-762', $tmpProof, 'backend');
        gate_assert(!$leakAbort['ok'] && $leakAbort['sanitize_failed'], 'attach-proof aborts on secret leak before upload');
    } finally {
        @unlink($tmpProof . '/SCRUM-762_AC1_desktop_populated.png');
        @unlink($tmpProof . '/SCRUM-762_AC1_mobile_error.png');
        @unlink($tmpProof . '/SCRUM-762_AC2_proof.txt');
        @rmdir($tmpProof);
    }

    $acTextSample = "- Given UI changes, When captured, Then screenshots attach.\n- Given backend changes, When verified, Then proof log attaches.";
    $extractedAcs = gate_extract_acceptance_criteria($acTextSample);
    gate_assert(count($extractedAcs) === 2 && $extractedAcs[0]['id'] === 'AC-1' && $extractedAcs[1]['id'] === 'AC-2', 'extracts sequential GWT ACs');

    $validIssue = [
        'fields' => [
            'status' => ['name' => 'In Progress'],
            'customfield_10050' => '2026-12-31T09:00:00.000+0800',
            'customfield_10045' => $acTextSample,
            'attachment' => [
                ['filename' => 'SCRUM-762_AC1_desktop_populated.png'],
                ['filename' => 'SCRUM-762_AC2_proof.txt'],
            ],
            'comment' => ['comments' => $okComments],
        ],
    ];
    $passTest = ['ok' => true, 'ran' => 1, 'results' => ['PASS: tests/check.php'], 'note' => 'PASS: 1 manifest test(s) passed.'];
    $egOk = gate_evaluate_end_gate($validIssue, ['SCRUM-762 [P1]: a', 'SCRUM-762 [P2]: b', 'SCRUM-762 [P3]: c'], 'SCRUM-762', $passTest);
    gate_assert($egOk['ok'] && count($egOk['matrix']) === 2, 'end-gate passes when all prerequisites are satisfied');

    $egAdf = gate_build_end_gate_adf('SCRUM-762', $egOk['start_iso'], '2026-12-31T12:00:00.000+0800', '2026-12-31 12:00 +08:00', $egOk['phase_minutes'], $egOk['matrix'], $passTest);
    $egText = gate_adf_to_text($egAdf);
    gate_assert(str_contains($egText, '[GATE-END | 2026-12-31 12:00 +08:00]') && !gate_has_local_file_uri($egText) && gate_scan_text_for_leaks($egText) === [], 'end-gate ADF passes hygiene & zero-leak scan');

    $badIssue = $validIssue;
    $badIssue['fields']['customfield_10050'] = '';
    $badIssue['fields']['attachment'] = [['filename' => 'SCRUM-762_AC1_desktop_populated.png']];
    $badIssue['fields']['comment']['comments'] = $batchedComments;
    $egBad = gate_evaluate_end_gate($badIssue, ['SCRUM-762 [P1]: a', 'SCRUM-762 [P2]: b', 'SCRUM-762 [P3]: c'], 'SCRUM-762', ['ok' => false, 'ran' => 1, 'results' => [], 'note' => 'boom']);
    gate_assert(!$egBad['ok'] && count($egBad['errors']) >= 4, 'end-gate rejects missing start timestamp, batching, unmapped AC-2, and failed tests');

    fwrite(STDOUT, "PASS: jira_dev_gate.php self-test passed (verify-release-pr + audit-sprint + start + plan/phase/anti-batching + sanitize + attach-proof/end-gate).\n");
    return 0;
}

if (PHP_SAPI === 'cli' && (defined('ACTS_JIRA_GATE_FORWARDED') || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__)) {
    $cmd = (string) ($argv[1] ?? '');
    $parsed = gate_parse_cli_options(array_slice($argv, 2));

    if ($cmd === '--self-test') {
        exit(run_self_test());
    }
    if ($cmd === 'verify-release-pr') {
        [$title, $body, $commits] = read_github_pr_context();
        $cfg = gate_load_jira_config();
        if (!$cfg['configured']) {
            fwrite(STDERR, "GATE-2 FAIL: Missing Jira credentials (JIRA_BASE_URL, JIRA_EMAIL, JIRA_API_TOKEN) to verify tst release evidence.\n");
            exit(1);
        }
        $fetcher = static function (string $key) use ($cfg): array {
            $url = "{$cfg['JIRA_BASE_URL']}/rest/api/3/issue/" . rawurlencode($key)
                . '?fields=status,customfield_10050,customfield_10051,comment,attachment';
            $res = gate_http_request('GET', $url, $cfg);
            return [
                'ok' => $res['ok'] && is_array($res['body']),
                'issue' => is_array($res['body']) ? $res['body'] : null,
                'error' => (string) ($res['error'] ?? ''),
            ];
        };
        $res = evaluate_release_pr($title, $body, $commits, $fetcher);
        if (!$res['ok']) {
            foreach ($res['errors'] as $err) {
                fwrite(STDERR, "GATE-2 FAIL: {$err}\n");
            }
            exit(1);
        }
        $exemptNote = $res['legacy_exempt'] !== [] ? ' | legacy_cutover_cohort: ' . implode(', ', $res['legacy_exempt']) : '';
        fwrite(STDOUT, 'GATE-2 PASS: Verified release PR keys (' . implode(', ', $res['keys']) . ')' . $exemptNote . ' at ' . date('Y-m-d H:i:s P') . "\n");
        exit(0);
    }
    if ($cmd === 'audit-sprint') {
        exit(gate_cmd_audit_sprint($parsed));
    }
    if ($cmd === 'start') {
        exit(gate_cmd_start($parsed));
    }
    if ($cmd === 'plan') {
        exit(gate_cmd_plan($parsed));
    }
    if ($cmd === 'phase') {
        exit(gate_cmd_phase($parsed));
    }
    if ($cmd === 'verify-phases') {
        exit(gate_cmd_verify_phases($parsed));
    }
    if ($cmd === 'sanitize') {
        exit(gate_cmd_sanitize($parsed));
    }
    if ($cmd === 'attach-proof') {
        exit(gate_cmd_attach_proof($parsed));
    }
    if ($cmd === 'end-gate') {
        exit(gate_cmd_end_gate($parsed));
    }

    fwrite(STDERR, "Usage: php scripts/jira_dev_gate.php <verify-release-pr|audit-sprint|start|plan|phase|verify-phases|sanitize|attach-proof|end-gate|--self-test>\n");
    exit(1);
}
