<?php
/**
 * CSP violation collector (Report-Only rollout).
 * Accepts POST JSON {"csp-report":{...}} (legacy) or the Reporting API array form.
 * Appends one JSON line per hit to a log OUTSIDE the webroot, replies 204.
 * Rate limited + hard size cap so a noisy page can't fill the disk.
 * Deployed 2026-12-01 (Sly) with Content-Security-Policy-Report-Only.
 */

header('Content-Type: application/json');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('{"ok":false}');
}

$storeDir = rtrim(sys_get_temp_dir(), '/') . '/stellio-csp';
if (!is_dir($storeDir)) { @mkdir($storeDir, 0770, true); }
if (!is_dir($storeDir) || !is_writable($storeDir)) {
    http_response_code(204); // never 500 at the browser over a logging problem
    exit;
}

// --- rate limit: 60 reports / 5 min per IP ---
$ip  = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$ip  = preg_replace('/[^0-9a-fA-F:.]/', '', $ip) ?: 'unknown';
$now = time();
$rlFile = $storeDir . '/rl_' . md5($ip) . '.json';
$hits = [];
if (is_file($rlFile)) {
    $hits = json_decode((string)@file_get_contents($rlFile), true);
    if (!is_array($hits)) { $hits = []; }
}
$hits = array_values(array_filter($hits, fn($t) => is_int($t) && $t > $now - 300));
if (count($hits) >= 60) {
    http_response_code(204);
    exit;
}
$hits[] = $now;
@file_put_contents($rlFile, json_encode($hits), LOCK_EX);

// --- hard disk cap: 10 MB total, daily files ---
$logFile = $storeDir . '/reports-' . gmdate('Ymd') . '.log';
if (is_file($logFile) && filesize($logFile) > 10 * 1024 * 1024) {
    http_response_code(204);
    exit;
}

$raw = file_get_contents('php://input', false, null, 0, 8192);
if ($raw === false || $raw === '') {
    http_response_code(204);
    exit;
}
$in = json_decode($raw, true);

// Flatten legacy {"csp-report":{...}} and Reporting-API [{"type":"csp-violation","body":{...}}]
$rows = [];
if (is_array($in) && isset($in['csp-report']) && is_array($in['csp-report'])) {
    $rows[] = $in['csp-report'];
} elseif (is_array($in) && array_is_list($in)) {
    foreach (array_slice($in, 0, 10) as $item) {
        if (is_array($item)) { $rows[] = $item['body'] ?? $item; }
    }
} elseif (is_array($in)) {
    $rows[] = $in;
}

$ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200);
foreach ($rows as $r) {
    $line = json_encode([
        'ts'     => gmdate('c'),
        'directive' => substr((string)($r['effective-directive'] ?? $r['effectiveDirective'] ?? $r['violated-directive'] ?? ''), 0, 100),
        'blocked'   => substr((string)($r['blocked-uri'] ?? $r['blockedURI'] ?? ''), 0, 500),
        'page'      => substr((string)($r['document-uri'] ?? $r['documentURI'] ?? ''), 0, 500),
        'source'    => substr((string)($r['source-file'] ?? $r['sourceFile'] ?? ''), 0, 500),
        'line'      => (int)($r['line-number'] ?? $r['lineNumber'] ?? 0),
        'sample'    => substr((string)($r['script-sample'] ?? $r['sample'] ?? ''), 0, 300),
        'ua'        => $ua,
    ], JSON_UNESCAPED_SLASHES);
    @file_put_contents($logFile, $line . "\n", FILE_APPEND | LOCK_EX);
}

http_response_code(204);
