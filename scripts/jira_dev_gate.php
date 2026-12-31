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
    curl_close($ch);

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
    curl_close($ch);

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
        $git = gate_exec_git($cwd, ['log', '-n', '20', '--pretty=format:%s']);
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

    fwrite(STDOUT, "PASS: jira_dev_gate.php self-test passed (verify-release-pr + audit-sprint + start).\n");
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
        $res = evaluate_release_pr($title, $body, $commits);
        if (!$res['ok']) {
            foreach ($res['errors'] as $err) {
                fwrite(STDERR, "GATE-2 FAIL: {$err}\n");
            }
            exit(1);
        }
        fwrite(STDOUT, 'GATE-2 PASS: Verified release PR keys (' . implode(', ', $res['keys']) . ') at ' . date('Y-m-d H:i:s P') . "\n");
        exit(0);
    }
    if ($cmd === 'audit-sprint') {
        exit(gate_cmd_audit_sprint($parsed));
    }
    if ($cmd === 'start') {
        exit(gate_cmd_start($parsed));
    }

    fwrite(STDERR, "Usage: php scripts/jira_dev_gate.php <verify-release-pr|audit-sprint|start|--self-test>\n");
    exit(1);
}
