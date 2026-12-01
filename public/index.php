<?php
/**
 * Stellio SPA fallback (index.php) — soft-404 fix.
 *
 * Serves index.html for valid routes; returns a REAL 404 with noindex for
 * anything else (unknown paths previously returned 200 + the SPA shell, so
 * search engines could index junk like /team, /login, /pricing).
 *
 * Valid = static app route, DB-driven route family (/for/, /blog/, /examples/),
 * or a slug listed in the DB-generated sitemap.xml.
 *
 * Also sets security headers + a short HTML cache here, because .htaccess is
 * not enforced for PHP on this server (verified: its Cache-Control and
 * rewrite blocks never reach the browser).
 */

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$path = $path === false ? '/' : $path;
if ($path === '/index.php' || $path === '/index.html') $path = '/';
$path = rtrim($path, '/');
if ($path === '') $path = '/';

// Static routes — keep in sync with src/App.jsx
$static = [
    '/', '/about', '/work', '/services', '/blog', '/contact', '/faq',
    '/site-audit', '/ai-audit', '/eofy', '/privacy', '/terms',
    '/onboarding', '/web-questionnaire', '/logo-questionnaire',
    '/showcase', '/admin',
];

$valid = in_array($path, $static, true);

// DB-driven route families (pages CMS slugs, blog posts, niche landings, templates)
if (!$valid) {
    foreach (['/for/', '/blog/', '/examples/'] as $prefix) {
        if (strpos($path, $prefix) === 0) { $valid = true; break; }
    }
}

// Remaining pages-CMS slugs live in the DB-generated sitemap — honour those too
if (!$valid) {
    $sitemap = @file_get_contents(__DIR__ . '/sitemap.xml');
    if ($sitemap !== false && preg_match_all('#<loc>\s*(https?://[^<]+?)/?\s*</loc>#i', $sitemap, $m)) {
        foreach ($m[1] as $loc) {
            $u = parse_url($loc, PHP_URL_PATH);
            $u = rtrim((string)$u, '/');
            if ($u === $path) { $valid = true; break; }
        }
    }
}

if (!$valid) {
    http_response_code(404);
    header('X-Robots-Tag: noindex, nofollow');
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="robots" content="noindex, nofollow"><title>404 Not Found</title></head><body><h1>404</h1><p>Page not found.</p></body></html>';
    exit;
}

// Security headers (server-side; .htaccess is not enforced for PHP here)
header('Strict-Transport-Security: max-age=31536000');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');
// CSP in Report-Only: collects violations at /csp-report.php without blocking.
// Promote to enforcing (same value, drop -Report-Only) once the log is quiet.
$csp = "default-src 'self'; "
     . "script-src 'self' 'unsafe-inline' https://www.googletagmanager.com https://www.google-analytics.com https://ssl.google-analytics.com; "
     . "style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://fonts.googleapis.com https://api.fontshare.com; "
     . "font-src 'self' data: https://cdn.jsdelivr.net https://fonts.gstatic.com https://cdn.fontshare.com; "
     . "img-src 'self' data: blob: https:; "
     . "media-src 'self' https: blob:; "
     . "connect-src 'self' https://cuakekfosklppjqucihu.supabase.co wss://cuakekfosklppjqucihu.supabase.co https://*.google-analytics.com https://*.analytics.google.com https://www.googletagmanager.com; "
     . "frame-src https://www.googletagmanager.com; "
     . "object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'; "
     . "upgrade-insecure-requests; report-uri /csp-report.php";
header('Content-Security-Policy-Report-Only: ' . $csp);
// Cache the SPA shell briefly so repeat hits are instant; short enough to pick up deploys
header('Cache-Control: public, max-age=60');

// ---------------------------------------------------------------------------
// Per-post Open Graph / Twitter tags.
// Social crawlers (Facebook, LinkedIn, X, WhatsApp, Slack) do not run JS, so the
// React app's <title>/meta can never reach them. Rewrite the shell's head here
// for /blog/<slug> using the blog_posts row.
// ---------------------------------------------------------------------------
function stellio_meta_replace($html, $attr, $key, $value)
{
    $esc = htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    $pattern = '#(<meta\s+' . $attr . '="' . preg_quote($key, '#') . '"\s+content=")[^"]*(")#i';
    $out = preg_replace($pattern, '${1}' . str_replace(['\\', '$'], ['\\\\', '\$'], $esc) . '${2}', $html, 1);
    return $out === null ? $html : $out;
}

function stellio_blog_meta($slug)
{
    if (!preg_match('/^[a-z0-9][a-z0-9-]{0,120}$/', $slug)) {
        return null;
    }
    $cfgFile = __DIR__ . '/audit-config.php';
    if (!is_file($cfgFile)) {
        return null;
    }
    $cfg = @include $cfgFile;
    if (!is_array($cfg) || empty($cfg['sb_url']) || empty($cfg['sb_anon'])) {
        return null;
    }

    // 10 minute file cache so crawler bursts don't hit the database
    $cacheDir = __DIR__ . '/audit-cache';
    if (!is_dir($cacheDir)) { @mkdir($cacheDir, 0755, true); }
    $cacheFile = $cacheDir . '/meta_v2_' . md5($slug) . '.json';
    if (is_file($cacheFile) && (time() - filemtime($cacheFile)) < 300) {
        $cached = json_decode((string)@file_get_contents($cacheFile), true);
        if (is_array($cached)) { return $cached; }
    }

    $url = rtrim($cfg['sb_url'], '/') . '/rest/v1/blog_posts?slug=eq.' . rawurlencode($slug)
         . '&status=eq.published&select=title,excerpt,cover_image,category,date,created_at&limit=1';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 4,
        CURLOPT_HTTPHEADER => [
            'apikey: ' . $cfg['sb_anon'],
            'Authorization: Bearer ' . $cfg['sb_anon'],
            'Accept: application/json',
        ],
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code !== 200 || !$body) { return null; }

    $rows = json_decode($body, true);
    if (!is_array($rows) || empty($rows[0]['title'])) { return null; }
    $row = $rows[0];

    $meta = [
        'title'       => (string)$row['title'],
        'description' => trim(preg_replace('/\s+/', ' ', (string)($row['excerpt'] ?? ''))),
        'image'       => (string)($row['cover_image'] ?? ''),
        'category'    => (string)($row['category'] ?? ''),
        'published'   => (string)($row['created_at'] ?? ''),
    ];
    @file_put_contents($cacheFile, json_encode($meta), LOCK_EX);
    return $meta;
}

$html = null;
if (strpos($path, '/blog/') === 0) {
    $slug = substr($path, strlen('/blog/'));
    $meta = stellio_blog_meta($slug);

    if ($meta && $meta['title'] !== '') {
        $pageTitle = $meta['title'] . ' | Stellio Creative Labs';
        $desc = $meta['description'] !== '' ? $meta['description'] : 'Stellio Creative Labs, Brisbane. Practical AI and web guidance for Australian business owners.';
        $canonical = 'https://stellio.com.au/blog/' . $slug;
        $image = $meta['image'] !== '' ? $meta['image'] : 'https://stellio.com.au/og-default.jpg';

        $html = (string)@file_get_contents(__DIR__ . '/index.html');
        if ($html !== '') {
            $html = preg_replace('#<title>.*?</title>#is', '<title>' . htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') . '</title>', $html, 1);
            $html = preg_replace('#(<link\s+rel="canonical"\s+href=")[^"]*(")#i', '${1}' . htmlspecialchars($canonical, ENT_QUOTES, 'UTF-8') . '${2}', $html, 1);
            $html = stellio_meta_replace($html, 'property', 'og:type', 'article');
            $html = stellio_meta_replace($html, 'property', 'og:title', $pageTitle);
            $html = stellio_meta_replace($html, 'property', 'og:description', $desc);
            $html = stellio_meta_replace($html, 'property', 'og:url', $canonical);
            $html = stellio_meta_replace($html, 'property', 'og:image', $image);
            $html = stellio_meta_replace($html, 'name', 'twitter:title', $pageTitle);
            $html = stellio_meta_replace($html, 'name', 'twitter:description', $desc);
            $html = stellio_meta_replace($html, 'name', 'twitter:image', $image);
            $html = stellio_meta_replace($html, 'name', 'description', $desc);

            $extra = '';
            if ($meta['published'] !== '') {
                $ts = strtotime($meta['published']);
                if ($ts) { $extra .= '<meta property="article:published_time" content="' . date('c', $ts) . '" />' . "\n"; }
            }
            if ($meta['category'] !== '') {
                $extra .= '<meta property="article:section" content="' . htmlspecialchars($meta['category'], ENT_QUOTES, 'UTF-8') . '" />' . "\n";
            }
            if ($extra !== '') {
                $html = preg_replace('#</head>#i', $extra . '</head>', $html, 1);
            }
        }
    }
}

if ($html !== null && $html !== '') {
    echo $html;
} else {
    include __DIR__ . '/index.html';
}
