<?php
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Cache-Control: public, max-age=300');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../config.php';

$cacheDir = __DIR__ . '/../cache';
if (!is_dir($cacheDir)) {
    @mkdir($cacheDir, 0775, true);
}
$cacheFile = $cacheDir . '/google_reviews.json';
$placesSyncMarker = $cacheDir . '/google_places_sync.txt';
$cacheTtl = 21600; // 6 hours (cleared immediately on admin moderation)
$forceRefresh = !empty($_GET['refresh']) || !empty($_GET['nocache']);

if (!$forceRefresh && is_file($cacheFile) && (time() - filemtime($cacheFile)) < $cacheTtl) {
    $cachedJson = file_get_contents($cacheFile);
    if ($cachedJson !== false) {
        $decoded = json_decode($cachedJson, true);
        if (is_array($decoded) && isset($decoded['reviews'])) {
            $decoded['cached'] = true;
            echo json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            exit;
        }
    }
}

$ensureSchema = function ($con) {
    if (!$con) return;
    mysqli_query($con, "CREATE TABLE IF NOT EXISTS google_reviews (
        id INT AUTO_INCREMENT PRIMARY KEY,
        external_id VARCHAR(191) DEFAULT NULL,
        author_name VARCHAR(191) NOT NULL,
        profile_photo_url VARCHAR(500) DEFAULT '',
        rating DECIMAL(2,1) NOT NULL DEFAULT 5.0,
        review_text TEXT,
        relative_time VARCHAR(120) DEFAULT '',
        review_time INT UNSIGNED DEFAULT 0,
        photos_json MEDIUMTEXT,
        source VARCHAR(40) NOT NULL DEFAULT 'manual',
        is_approved TINYINT(1) NOT NULL DEFAULT 0,
        is_featured TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_external_id (external_id),
        KEY idx_status_featured (is_approved, is_featured, review_time)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    mysqli_query($con, "CREATE TABLE IF NOT EXISTS site_settings (
        setting_key VARCHAR(100) PRIMARY KEY,
        setting_value TEXT,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
};

if (isset($con) && $con) {
    $ensureSchema($con);
}

$settings = [];
if (isset($con) && $con) {
    $res = mysqli_query($con, "SELECT setting_key, setting_value FROM site_settings WHERE setting_key IN ('google_place_id','google_places_api_key','google_rating_override','google_total_reviews_override','google_reviews_url','google_place_rating','google_place_total_ratings','google_place_url')");
    if ($res) {
        while ($row = mysqli_fetch_assoc($res)) {
            $settings[$row['setting_key']] = trim((string)$row['setting_value']);
        }
    }
}

$placeId = $settings['google_place_id'] ?? (getenv('GOOGLE_PLACE_ID') ?: '');
$apiKey  = $settings['google_places_api_key'] ?? (getenv('GOOGLE_PLACES_API_KEY') ?: '');

// Background / periodic Places API sync into Pending queue (never auto-publishes)
$needsPlacesSync = ($placeId !== '' && $apiKey !== '' && function_exists('curl_init'))
    && (!empty($_GET['refresh']) || !is_file($placesSyncMarker) || (time() - filemtime($placesSyncMarker)) >= 86400);

if ($needsPlacesSync && isset($con) && $con) {
    $synced = null;

    // 1. Places API (New)
    $urlNew = 'https://places.googleapis.com/v1/places/' . rawurlencode($placeId) . '?languageCode=en';
    $ch = curl_init($urlNew);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_HTTPHEADER => [
            'X-Goog-Api-Key: ' . $apiKey,
            'X-Goog-FieldMask: id,displayName,rating,userRatingCount,googleMapsUri,reviews',
        ],
    ]);
    $resp = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if (PHP_VERSION_ID < 80000) curl_close($ch);
    unset($ch);

    if ($httpCode === 200 && $resp) {
        $data = json_decode($resp, true);
        if (is_array($data)) {
            $revs = [];
            foreach ((array)($data['reviews'] ?? []) as $rev) {
                $author = $rev['authorAttribution']['displayName'] ?? 'Google User';
                $ts = isset($rev['publishTime']) ? (int)(strtotime($rev['publishTime']) ?: time()) : time();
                $extId = !empty($rev['name'])
                    ? 'gp_' . sha1((string)$rev['name'])
                    : 'gp_' . sha1($author . '|' . $ts);
                $revs[] = [
                    'external_id' => $extId,
                    'author_name' => $author,
                    'profile_photo_url' => $rev['authorAttribution']['photoUri'] ?? '',
                    'rating' => (float)($rev['rating'] ?? 5),
                    'relative_time_description' => $rev['relativePublishTimeDescription'] ?? '',
                    'text' => $rev['text']['text'] ?? ($rev['originalText']['text'] ?? ''),
                    'time' => $ts,
                ];
            }
            $synced = [
                'rating' => isset($data['rating']) ? (float)$data['rating'] : null,
                'total_ratings' => isset($data['userRatingCount']) ? (int)$data['userRatingCount'] : null,
                'url' => $data['googleMapsUri'] ?? '',
                'reviews' => $revs,
            ];
        }
    }

    // 2. Fallback Legacy Places Details API
    if ($synced === null) {
        $urlLegacy = 'https://maps.googleapis.com/maps/api/place/details/json?place_id=' . urlencode($placeId)
            . '&fields=name,rating,user_ratings_total,url,reviews&reviews_sort=newest&key=' . urlencode($apiKey);
        $ch2 = curl_init($urlLegacy);
        curl_setopt_array($ch2, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
        ]);
        $resp2 = curl_exec($ch2);
        $httpCode2 = (int)curl_getinfo($ch2, CURLINFO_HTTP_CODE);
        if (PHP_VERSION_ID < 80000) curl_close($ch2);
        unset($ch2);

        if ($httpCode2 === 200 && $resp2) {
            $data2 = json_decode($resp2, true);
            if (!empty($data2['status']) && $data2['status'] === 'OK' && !empty($data2['result'])) {
                $r = $data2['result'];
                $revs = [];
                foreach ((array)($r['reviews'] ?? []) as $rev) {
                    $author = $rev['author_name'] ?? 'Google User';
                    $ts = (int)($rev['time'] ?? time());
                    $revs[] = [
                        'external_id' => 'gp_' . sha1($author . '|' . $ts),
                        'author_name' => $author,
                        'profile_photo_url' => $rev['profile_photo_url'] ?? '',
                        'rating' => (float)($rev['rating'] ?? 5),
                        'relative_time_description' => $rev['relative_time_description'] ?? '',
                        'text' => $rev['text'] ?? '',
                        'time' => $ts,
                    ];
                }
                $synced = [
                    'rating' => isset($r['rating']) ? (float)$r['rating'] : null,
                    'total_ratings' => isset($r['user_ratings_total']) ? (int)$r['user_ratings_total'] : null,
                    'url' => $r['url'] ?? '',
                    'reviews' => $revs,
                ];
            }
        }
    }

    if ($synced !== null) {
        $saveKv = [
            'google_place_rating' => $synced['rating'] !== null ? (string)$synced['rating'] : ($settings['google_place_rating'] ?? ''),
            'google_place_total_ratings' => $synced['total_ratings'] !== null ? (string)$synced['total_ratings'] : ($settings['google_place_total_ratings'] ?? ''),
            'google_place_url' => !empty($synced['url']) ? (string)$synced['url'] : ($settings['google_place_url'] ?? ''),
        ];
        foreach ($saveKv as $k => $v) {
            if ($v === '') continue;
            $settings[$k] = $v;
            $stmtKv = mysqli_prepare($con, "INSERT INTO site_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
            if ($stmtKv) {
                mysqli_stmt_bind_param($stmtKv, "ss", $k, $v);
                mysqli_stmt_execute($stmtKv);
                mysqli_stmt_close($stmtKv);
            }
        }
        foreach ($synced['reviews'] as $rev) {
            $stmtIns = mysqli_prepare($con, "INSERT IGNORE INTO google_reviews (external_id, author_name, profile_photo_url, rating, review_text, relative_time, review_time, photos_json, source, is_approved) VALUES (?, ?, ?, ?, ?, ?, ?, '[]', 'google_places', 0)");
            if ($stmtIns) {
                mysqli_stmt_bind_param(
                    $stmtIns,
                    "sssdssi",
                    $rev['external_id'],
                    $rev['author_name'],
                    $rev['profile_photo_url'],
                    $rev['rating'],
                    $rev['text'],
                    $rev['relative_time_description'],
                    $rev['time']
                );
                mysqli_stmt_execute($stmtIns);
                mysqli_stmt_close($stmtIns);
            }
        }
        @file_put_contents($placesSyncMarker, (string)time());
    }
}

$baseOrigin = !empty($is_local) ? 'http://127.0.0.1/ss' : 'https://srishringarr.com';
$approvedReviews = [];

if (isset($con) && $con) {
    $res = mysqli_query($con, "SELECT id, author_name, profile_photo_url, rating, review_text, relative_time, review_time, photos_json, source, is_featured FROM google_reviews WHERE is_approved = 1 ORDER BY is_featured DESC, review_time DESC, id DESC LIMIT 100");
    if ($res) {
        while ($row = mysqli_fetch_assoc($res)) {
            $rawPhotos = json_decode((string)($row['photos_json'] ?? '[]'), true);
            $photos = [];
            if (is_array($rawPhotos)) {
                foreach ($rawPhotos as $p) {
                    $p = trim((string)$p);
                    if ($p === '') continue;
                    if (str_starts_with($p, '/')) {
                        $photos[] = $baseOrigin . $p;
                    } else {
                        $photos[] = $p;
                    }
                }
            }
            $approvedReviews[] = [
                'id' => (int)$row['id'],
                'author_name' => (string)$row['author_name'],
                'profile_photo_url' => (string)$row['profile_photo_url'],
                'rating' => (float)$row['rating'],
                'relative_time_description' => (string)$row['relative_time'],
                'text' => (string)$row['review_text'],
                'time' => (int)$row['review_time'],
                'photos' => $photos,
                'featured' => !empty($row['is_featured']),
                'source' => (string)$row['source'],
                'translated' => false,
            ];
        }
    }
}

$summaryRating = ($settings['google_rating_override'] ?? '') !== ''
    ? (float)$settings['google_rating_override']
    : (($settings['google_place_rating'] ?? '') !== '' ? (float)$settings['google_place_rating'] : 4.7);

$summaryTotal = ($settings['google_total_reviews_override'] ?? '') !== ''
    ? (int)$settings['google_total_reviews_override']
    : (($settings['google_place_total_ratings'] ?? '') !== '' ? (int)$settings['google_place_total_ratings'] : 326);

$summaryUrl = ($settings['google_reviews_url'] ?? '') !== ''
    ? $settings['google_reviews_url']
    : (($settings['google_place_url'] ?? '') !== ''
        ? $settings['google_place_url']
        : 'https://www.google.com/search?q=Sri+Shringarr+Fashion+Studio+reviews');

$updatedAt = date('c');
$dataPayload = [
    'source' => 'moderated_db',
    'rating' => $summaryRating,
    'total_ratings' => $summaryTotal,
    'url' => $summaryUrl,
    'reviews' => $approvedReviews,
    'updated_at' => $updatedAt,
];

$payload = [
    'status' => 'success',
    'source' => 'moderated_db',
    'rating' => $summaryRating,
    'total_ratings' => $summaryTotal,
    'url' => $summaryUrl,
    'reviews' => $approvedReviews,
    'data' => $dataPayload,
    'cached' => false,
    'updated_at' => $updatedAt,
];

@file_put_contents($cacheFile, json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
