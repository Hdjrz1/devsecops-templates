<?php
declare(strict_types=1);

/**
 * Branded ACTS Colleges Maintenance Mode (HTTP 503 + Retry-After) handler (SCRUM-517).
 *
 * Drop-in usage at portal front-controller / bootstrap:
 *   if (is_file(__DIR__ . '/.maintenance')) { require __DIR__ . '/maintenance_503.php'; exit; }
 */

/**
 * @param array<string, mixed> $server
 * @return array{status: int, headers: array<string, string>, content_type: string, body: string}
 */
function acts_maintenance_build_503(int $retryAfter = 300, array $server = []): array
{
    $retry = max(30, min(86400, $retryAfter));
    $tz = new DateTimeZone('Asia/Manila');
    $now = (new DateTimeImmutable('now', $tz))->format('Y-m-d H:i:s +08:00');

    $accept = strtolower((string) ($server['HTTP_ACCEPT'] ?? ''));
    $xhr = strtolower((string) ($server['HTTP_X_REQUESTED_WITH'] ?? ''));
    $uri = (string) ($server['REQUEST_URI'] ?? '');
    $wantsJson = str_contains($accept, 'application/json')
        || $xhr === 'xmlhttprequest'
        || str_starts_with($uri, '/api/');

    $headers = [
        'Retry-After' => (string) $retry,
        'Cache-Control' => 'no-store, no-cache, must-revalidate',
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'DENY',
    ];

    if ($wantsJson) {
        $payload = json_encode([
            'ok' => false,
            'code' => 'MAINTENANCE_MODE',
            'message' => 'ACTS Colleges portal is undergoing scheduled maintenance. Please retry shortly.',
            'retry_after' => $retry,
            'timestamp' => $now,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return [
            'status' => 503,
            'headers' => $headers,
            'content_type' => 'application/json; charset=utf-8',
            'body' => is_string($payload) ? $payload : '{"ok":false,"code":"MAINTENANCE_MODE"}',
        ];
    }

    $minutes = (int) ceil($retry / 60);
    $safeNow = htmlspecialchars($now, ENT_QUOTES, 'UTF-8');
    $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Scheduled Maintenance | ACTS Colleges</title>
  <style>
    body{margin:0;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#f8fafc;color:#0f172a;display:grid;place-items:center;min-height:100vh;padding:1.25rem}
    main{max-width:34rem;width:100%;background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:2rem;box-shadow:0 8px 24px rgba(15,23,42,.06)}
    .badge{display:inline-block;padding:.25rem .65rem;border-radius:999px;background:#eff6ff;color:#1e3a8a;font-weight:700;font-size:.78rem;letter-spacing:.02em}
    h1{margin:.75rem 0 .5rem;font-size:1.35rem;color:#0f172a}
    p{margin:.5rem 0;line-height:1.55;color:#334155;font-size:.95rem}
    .meta{margin-top:1.25rem;padding-top:1rem;border-top:1px solid #e2e8f0;font-size:.82rem;color:#475569}
  </style>
</head>
<body>
  <main role="main" aria-labelledby="maint-title">
    <span class="badge">ACTS Colleges &middot; Scheduled Maintenance</span>
    <h1 id="maint-title">We&rsquo;ll be right back</h1>
    <p>ACTS Colleges online portals (Main, Annex A, and Annex B) are temporarily unavailable while we complete a scheduled release cutover.</p>
    <p>Please try again in approximately <strong>{$minutes} minute(s)</strong>.</p>
    <div class="meta">HTTP 503 Service Unavailable &middot; Retry-After: {$retry}s &middot; {$safeNow}</div>
  </main>
</body>
</html>
HTML;

    return [
        'status' => 503,
        'headers' => $headers,
        'content_type' => 'text/html; charset=utf-8',
        'body' => $html,
    ];
}

function acts_maintenance_read_retry_after(?string $flagPath = null): int
{
    $default = 300;
    if ($flagPath === null || !is_file($flagPath)) {
        return $default;
    }
    $raw = @file_get_contents($flagPath);
    if (!is_string($raw)) {
        return $default;
    }
    if (preg_match('/^RETRY_AFTER=(\d+)$/m', $raw, $m)) {
        return max(30, min(86400, (int) $m[1]));
    }
    return $default;
}

if (PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    $retryAfter = acts_maintenance_read_retry_after(__DIR__ . '/.maintenance');
    $resp = acts_maintenance_build_503($retryAfter, $_SERVER);
    http_response_code($resp['status']);
    header('Content-Type: ' . $resp['content_type']);
    foreach ($resp['headers'] as $name => $val) {
        header($name . ': ' . $val);
    }
    echo $resp['body'];
}
