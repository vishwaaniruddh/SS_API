<?php
/**
 * Google Places Reviews Proxy (24-hour cached)
 * Endpoint: GET /API/v1/google-reviews.php
 * Reads `google_place_id` and `google_places_api_key` from `site_settings`
 * configured in `/new_admin` -> WhatsApp & Store Info.
 * Supports Places API (New) with fallback to Legacy Places Details API.
 */

@ini_set('display_errors', '0');

if (session_status() === PHP_SESSION_NONE) {
    @session_start();
}
if (!isset($_SESSION['gid'])) {
    $_SESSION['gid'] = 0;
}

require_once __DIR__ . '/../config.php';
@restore_error_handler();
@restore_exception_handler();

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: public, max-age=3600');

$cacheFile = __DIR__ . '/../cache/google_reviews.json';
$cacheTtl = 86400; // 24 hours
$forceRefresh = !empty($_GET['refresh']);

if (!$forceRefresh && is_file($cacheFile) && (time() - @filemtime($cacheFile)) < $cacheTtl) {
    $cached = @file_get_contents($cacheFile);
    if ($cached !== false) {
        header('X-Reviews-Cache: HIT');
        echo $cached;
        exit;
    }
}

global $con;
$placeId = '';
$apiKey = '';

if ($con) {
    mysqli_set_charset($con, 'utf8mb4');
    $res = @mysqli_query($con, "SELECT setting_key, setting_value FROM site_settings WHERE setting_key IN ('google_place_id', 'google_places_api_key')");
    if ($res) {
        while ($row = mysqli_fetch_assoc($res)) {
            if ($row['setting_key'] === 'google_place_id') {
                $placeId = trim((string)$row['setting_value']);
            } elseif ($row['setting_key'] === 'google_places_api_key') {
                $apiKey = trim((string)$row['setting_value']);
            }
        }
    }
}

if ($placeId === '' || $apiKey === '') {
    echo json_encode([
        'status' => 'success',
        'data' => [
            'configured' => false,
            'rating' => null,
            'total_ratings' => 0,
            'url' => 'https://www.google.com/maps/search/?api=1&query=Sri+Shringarr+Fashion+Studio+Vile+Parle+East+Mumbai',
            'reviews' => [],
            'message' => 'Google Places API key or Place ID not configured yet in new_admin.',
        ],
    ]);
    exit;
}

function gr_http_get(string $url, array $headers = []): array {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    if (!empty($headers)) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    }
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    return ['code' => $code, 'body' => $body, 'err' => $err];
}

$normalized = null;

// 1. Try Places API (New): https://places.googleapis.com/v1/places/{placeId}
$newUrl = 'https://places.googleapis.com/v1/places/' . rawurlencode($placeId);
$newResp = gr_http_get($newUrl, [
    'X-Goog-Api-Key: ' . $apiKey,
    'X-Goog-FieldMask: id,displayName,rating,userRatingCount,googleMapsUri,reviews',
]);

if ($newResp['code'] === 200 && is_string($newResp['body'])) {
    $data = json_decode($newResp['body'], true);
    if (is_array($data) && isset($data['rating'])) {
        $reviews = [];
        foreach (($data['reviews'] ?? []) as $r) {
            $text = (string)($r['text']['text'] ?? $r['originalText']['text'] ?? '');
            if ($text === '') continue;
            $pubTime = !empty($r['publishTime']) ? strtotime((string)$r['publishTime']) : 0;
            $origLang = (string)($r['originalText']['languageCode'] ?? 'en');
            $dispLang = (string)($r['text']['languageCode'] ?? $origLang);
            $reviews[] = [
                'author_name' => (string)($r['authorAttribution']['displayName'] ?? 'Google Reviewer'),
                'profile_photo_url' => (string)($r['authorAttribution']['photoUri'] ?? ''),
                'rating' => (float)($r['rating'] ?? 5),
                'relative_time_description' => (string)($r['relativePublishTimeDescription'] ?? ''),
                'time' => $pubTime ?: 0,
                'text' => $text,
                'language' => $dispLang,
                'translated' => ($origLang !== '' && $dispLang !== '' && $origLang !== $dispLang),
            ];
        }
        $normalized = [
            'configured' => true,
            'source' => 'places_v1',
            'rating' => (float)$data['rating'],
            'total_ratings' => (int)($data['userRatingCount'] ?? count($reviews)),
            'url' => (string)($data['googleMapsUri'] ?? ('https://www.google.com/maps/place/?q=place_id:' . rawurlencode($placeId))),
            'reviews' => $reviews,
        ];
    }
}

// 2. Fallback to Legacy Places Details API if Places API (New) isn't enabled on that key
if ($normalized === null) {
    $legacyUrl = 'https://maps.googleapis.com/maps/api/place/details/json?place_id='
        . rawurlencode($placeId)
        . '&fields=name,rating,user_ratings_total,url,reviews'
        . '&reviews_sort=most_relevant'
        . '&key=' . rawurlencode($apiKey);
    $legResp = gr_http_get($legacyUrl);
    if ($legResp['code'] === 200 && is_string($legResp['body'])) {
        $data = json_decode($legResp['body'], true);
        if (is_array($data) && ($data['status'] ?? '') === 'OK' && isset($data['result'])) {
            $resObj = $data['result'];
            $reviews = [];
            foreach (($resObj['reviews'] ?? []) as $r) {
                $text = (string)($r['text'] ?? '');
                if ($text === '') continue;
                $reviews[] = [
                    'author_name' => (string)($r['author_name'] ?? 'Google Reviewer'),
                    'profile_photo_url' => (string)($r['profile_photo_url'] ?? ''),
                    'rating' => (float)($r['rating'] ?? 5),
                    'relative_time_description' => (string)($r['relative_time_description'] ?? ''),
                    'time' => (int)($r['time'] ?? 0),
                    'text' => $text,
                    'language' => (string)($r['language'] ?? 'en'),
                    'translated' => !empty($r['translated']),
                ];
            }
            $normalized = [
                'configured' => true,
                'source' => 'places_legacy',
                'rating' => isset($resObj['rating']) ? (float)$resObj['rating'] : null,
                'total_ratings' => (int)($resObj['user_ratings_total'] ?? count($reviews)),
                'url' => (string)($resObj['url'] ?? ('https://www.google.com/maps/place/?q=place_id:' . rawurlencode($placeId))),
                'reviews' => $reviews,
            ];
        }
    }
}

if ($normalized !== null) {
    $payload = json_encode(['status' => 'success', 'data' => $normalized], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $cacheDir = dirname($cacheFile);
    if (!is_dir($cacheDir)) @mkdir($cacheDir, 0755, true);
    if (is_dir($cacheDir) && is_writable($cacheDir) && $payload !== false) {
        @file_put_contents($cacheFile, $payload);
    }
    header('X-Reviews-Cache: MISS');
    echo $payload;
    exit;
}

// Graceful fallback: serve stale cache if available, else empty configured response
if (is_file($cacheFile)) {
    $stale = @file_get_contents($cacheFile);
    if ($stale !== false) {
        header('X-Reviews-Cache: STALE');
        echo $stale;
        exit;
    }
}

echo json_encode([
    'status' => 'success',
    'data' => [
        'configured' => true,
        'rating' => null,
        'total_ratings' => 0,
        'url' => 'https://www.google.com/maps/place/?q=place_id:' . rawurlencode($placeId),
        'reviews' => [],
        'message' => 'Could not fetch reviews from Google Places API. Check API key restrictions & billing.',
    ],
]);
