<?php
require_once __DIR__ . '/../autoload.php';

use API\Core\Database;

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$db = Database::getConnection();
if (!$db) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Database connection failed']);
    exit;
}

$makeBlogSlug = function (array $row): string {
    $link = trim((string)($row['link'] ?? ''));
    $base = ($link !== '' && !str_starts_with($link, 'http'))
        ? trim($link, '/')
        : strtolower(trim((string)preg_replace('/[^a-z0-9]+/i', '-', (string)($row['title'] ?? '')), '-'));
    if ($base === '') $base = 'article';
    return $base . '-' . (int)$row['id'];
};

$decodeLegacyBlogHtml = function (string $content): string {
    if (str_contains($content, '&lt;')) {
        $content = html_entity_decode($content, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    return $content;
};

$resolveBlogImageUrl = function (string $img, string $contentHtml = ''): string {
    $img = trim($img);
    if ($img === '' && $contentHtml !== '') {
        if (preg_match('/<img[^>]+src=["\']([^"\']+)["\']/i', $contentHtml, $m)) {
            $img = trim($m[1]);
        }
    }
    if ($img === '') return '';
    if (str_starts_with($img, 'http://') || str_starts_with($img, 'https://')) {
        return $img;
    }
    $clean = ltrim($img, '/');
    if (str_starts_with($clean, 'yn/')) {
        $clean = substr($clean, 3);
    }
    if (str_starts_with($clean, 'uploads/')) {
        return 'https://srishringarr.com/yn/' . $clean;
    }
    return 'https://srishringarr.com/yn/uploads/' . $clean;
};

if (isset($_GET['blog_slug']) || isset($_GET['blog_id'])) {
    $blogId = isset($_GET['blog_id']) ? (int)$_GET['blog_id'] : 0;
    $rawSlug = trim((string)($_GET['blog_slug'] ?? ''));
    if ($blogId <= 0 && preg_match('/-(\d+)$/', $rawSlug, $m)) {
        $blogId = (int)$m[1];
    }

    $blog = null;
    if ($blogId > 0) {
        $stmt = mysqli_prepare($db, "SELECT id, title, content, image, link, created_at FROM blogs WHERE id = ? AND isPublished = 1 AND status = 1 LIMIT 1");
        mysqli_stmt_bind_param($stmt, "i", $blogId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $blog = $res ? mysqli_fetch_assoc($res) : null;
        mysqli_stmt_close($stmt);
    } elseif ($rawSlug !== '') {
        $stmt = mysqli_prepare($db, "SELECT id, title, content, image, link, created_at FROM blogs WHERE link = ? AND isPublished = 1 AND status = 1 LIMIT 1");
        mysqli_stmt_bind_param($stmt, "s", $rawSlug);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $blog = $res ? mysqli_fetch_assoc($res) : null;
        mysqli_stmt_close($stmt);
    }

    if ($blog) {
        $blog['content'] = $decodeLegacyBlogHtml((string)$blog['content']);
        $blog['slug'] = $makeBlogSlug($blog);
        $plain = html_entity_decode(trim(preg_replace('/\s+/', ' ', strip_tags((string)$blog['content']))), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $blog['excerpt'] = mb_substr($plain, 0, 180) . (mb_strlen($plain) > 180 ? '...' : '');
        $blog['image_url'] = $resolveBlogImageUrl((string)($blog['image'] ?? ''), (string)$blog['content']);
        $blog['reading_minutes'] = max(2, (int)ceil(str_word_count($plain) / 180));
        $linkSlug = mysqli_real_escape_string($db, trim((string)($blog['link'] ?? ''), '/'));
        $metaRes = $linkSlug !== '' ? @mysqli_query($db, "SELECT meta_title, meta_description, meta_keywords, focus_keyword FROM seo_meta WHERE page_type = 'blog' AND url_slug = '{$linkSlug}' LIMIT 1") : false;
        if ($metaRes && ($meta = mysqli_fetch_assoc($metaRes))) {
            $blog['meta_title'] = $meta['meta_title'];
            $blog['meta_description'] = $meta['meta_description'];
            $blog['meta_keywords'] = $meta['meta_keywords'];
            $blog['focus_keyword'] = $meta['focus_keyword'];
        }
    }

    echo json_encode(['status' => 'success', 'data' => $blog], JSON_UNESCAPED_UNICODE);
    exit;
}

if (isset($_GET['blogs'])) {
    $limit = max(1, min(50, (int)($_GET['limit'] ?? 20)));
    $res = @mysqli_query($db, "SELECT id, title, content, image, link, created_at FROM blogs WHERE isPublished = 1 AND status = 1 ORDER BY id DESC LIMIT {$limit}");
    $blogs = [];
    if ($res) {
        while ($row = mysqli_fetch_assoc($res)) {
            $row['content'] = $decodeLegacyBlogHtml((string)$row['content']);
            $row['slug'] = $makeBlogSlug($row);
            $plain = html_entity_decode(trim(preg_replace('/\s+/', ' ', strip_tags((string)$row['content']))), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $row['excerpt'] = mb_substr($plain, 0, 180) . (mb_strlen($plain) > 180 ? '...' : '');
            $row['image_url'] = $resolveBlogImageUrl((string)($row['image'] ?? ''), (string)$row['content']);
            $row['reading_minutes'] = max(2, (int)ceil(str_word_count($plain) / 180));
            $blogs[] = $row;
        }
    }
    echo json_encode(['status' => 'success', 'data' => $blogs], JSON_UNESCAPED_UNICODE);
    exit;
}

$pageType = trim((string)($_GET['page_type'] ?? 'page'));
$slug = trim((string)($_GET['slug'] ?? ''));

if ($slug !== '') {
    $normSlash = '/' . ltrim($slug, '/');
    if ($normSlash === '/index.php') $normSlash = '/';
    $noSlash = ltrim($normSlash, '/');
    $altSlug = ($normSlash === '/') ? 'index.php' : (($normSlash === '/how-it-works') ? 'how-it-works.php' : $noSlash);

    // Search across category/page/static first by canonical slug variants, then exact page_type match
    $stmt = mysqli_prepare($db, "SELECT * FROM seo_meta WHERE (url_slug IN (?, ?, ?) AND page_type IN ('category','page','static')) OR (page_type = ? AND url_slug = ?) ORDER BY CASE WHEN url_slug = ? THEN 0 WHEN page_type = ? THEN 1 ELSE 2 END, updated_at DESC LIMIT 1");
    mysqli_stmt_bind_param($stmt, "sssssss", $normSlash, $noSlash, $altSlug, $pageType, $slug, $normSlash, $pageType);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $meta = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);

    if ($meta) {
        $faqsParsed = [];
        if (!empty($meta['faqs_json'])) {
            $dec = json_decode((string)$meta['faqs_json'], true);
            if (is_array($dec)) $faqsParsed = $dec;
        }
        $meta['faqs'] = $faqsParsed;
    }

    echo json_encode(['status' => 'success', 'data' => $meta ?: null], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Return global seo_config + recent page/category seo_meta entries
$configs = [];
$cRes = @mysqli_query($db, "SELECT setting_key, setting_value FROM seo_config");
if ($cRes) {
    while ($r = mysqli_fetch_assoc($cRes)) {
        $configs[$r['setting_key']] = $r['setting_value'];
    }
}

$pages = [];
$pRes = @mysqli_query($db, "SELECT * FROM seo_meta WHERE page_type IN ('page','category','blog','static') ORDER BY updated_at DESC LIMIT 60");
if ($pRes) {
    while ($r = mysqli_fetch_assoc($pRes)) {
        $pages[] = $r;
    }
}

echo json_encode([
    'status' => 'success',
    'data' => [
        'config' => $configs,
        'pages' => $pages,
    ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
