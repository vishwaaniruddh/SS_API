<?php
/**
 * Google Merchant Center (Shopping & Free Listings) XML Product Feed
 * Endpoint: https://srishringarr.com/API/v1/google-merchant-feed.php
 * Optional query params:
 *   ?type=all|jewellery|garments|rentals
 *     - all|jewellery|garments: Buy-eligible catalog (availability <> 'rent'), policy-safe Buy price;
 *       titles include "Rent & Buy" for dual-mode items so Shopping matches rental intent.
 *     - rentals: Rent-only catalog (availability = 'rent') as a separate secondary feed with
 *       "3-Day Rental" in titles and exact matching rental price (zero URL overlap with main feed).
 *   ?refresh=1   (bypass 6-hour file cache)
 */

@ini_set('display_errors', '0');
@set_time_limit(120);

if (session_status() === PHP_SESSION_NONE) {
    @session_start();
}
if (!isset($_SESSION['gid'])) {
    $_SESSION['gid'] = 0;
}

require_once __DIR__ . '/../autoload.php';

use API\Core\Database;
use API\Services\DiscountService;

$typeFilter = $_GET['type'] ?? 'all';
if (!in_array($typeFilter, ['all', 'jewellery', 'garments', 'rentals'], true)) {
    $typeFilter = 'all';
}
$isRentalsFeed = ($typeFilter === 'rentals');
$forceRefresh = !empty($_GET['refresh']);

$cacheDir = __DIR__ . '/../cache';
$cacheFile = $cacheDir . '/google-merchant-feed-' . $typeFilter . '.xml';
$cacheTtl = 21600; // 6 hours

if (!$forceRefresh && is_file($cacheFile) && (time() - filemtime($cacheFile)) < $cacheTtl) {
    header('Content-Type: application/xml; charset=UTF-8');
    header('X-Feed-Cache: HIT');
    readfile($cacheFile);
    exit;
}

$db = Database::getConnection('con');
$db3 = Database::getConnection('con3');
@restore_error_handler();
@restore_exception_handler();

if (!$db) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Database connection unavailable.';
    exit;
}

mysqli_set_charset($db, 'utf8mb4');
if ($db3) {
    mysqli_set_charset($db3, 'utf8mb4');
}

$SITE_ORIGIN = 'https://srishringarr.com';
$UPLOADS_FS_ROOT = realpath(__DIR__ . '/../../yn/uploads') ?: '';
$HAS_LIVE_UPLOADS = ($UPLOADS_FS_ROOT !== '' && is_dir($UPLOADS_FS_ROOT) && count((array)glob($UPLOADS_FS_ROOT . '/20*', GLOB_ONLYDIR)) >= 3);
$discountService = new DiscountService();

function gmc_slugify(string $text): string {
    $s = strtolower($text);
    $s = preg_replace('/[^\w\s-]/', '', $s);
    $s = preg_replace('/[\s_-]+/', '-', $s);
    return trim((string)$s, '-');
}

function gmc_clean_text(?string $html, int $maxLen = 4500): string {
    $text = html_entity_decode(strip_tags((string)$html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = trim((string)preg_replace('/\s+/', ' ', $text));
    if ($maxLen > 0 && mb_strlen($text) > $maxLen) {
        return mb_substr($text, 0, $maxLen - 3) . '...';
    }
    return $text;
}

function gmc_is_valid_image(?string $url): bool {
    if (!$url) return false;
    $u = strtolower(trim($url));
    if ($u === '' || preg_match('/(?:default|placeholder[-_]?product|no[-_]?image|main_logo)\.(?:jpg|jpeg|png|gif|webp|svg)$/i', $u)) {
        return false;
    }
    return true;
}

function gmc_normalize_image(?string $img, string $origin): ?string {
    $img = trim((string)$img);
    if ($img === '') return null;
    if (preg_match('#^https?://#i', $img)) {
        return gmc_is_valid_image($img) ? $img : null;
    }
    $clean = ltrim(str_replace(['../../yn/uploads', '../yn/uploads', '/yn/uploads', 'yn/uploads/'], ['', '', '', ''], $img), '/');
    $url = $origin . '/yn/uploads/' . $clean;
    return gmc_is_valid_image($url) ? $url : null;
}

/**
 * Resolve /yn/uploads URLs on local disk when running on the live host so
 * 404 images and <250x250 thumbnails are filtered out and highest-res image
 * becomes the primary <g:image_link>.
 */
function gmc_filter_and_sort_images(array $urls, string $origin, string $uploadsRoot, bool $hasLiveUploads): array {
    if (!$hasLiveUploads || $uploadsRoot === '') {
        return array_values(array_unique($urls));
    }

    $prefix = rtrim($origin, '/') . '/yn/uploads/';
    $valid = [];
    foreach (array_unique($urls) as $url) {
        if (strpos($url, $prefix) !== 0) {
            $valid[] = ['url' => $url, 'area' => 250000];
            continue;
        }
        $rel = rawurldecode(substr($url, strlen($prefix)));
        $rel = ltrim(str_replace(['..\\', '../'], '', $rel), '/\\');
        $localPath = $uploadsRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
        if (!is_file($localPath)) {
            continue;
        }
        $sz = @getimagesize($localPath);
        if (!$sz || empty($sz[0]) || empty($sz[1])) {
            continue;
        }
        $w = (int)$sz[0];
        $h = (int)$sz[1];
        if ($w < 500 || $h < 500) {
            continue;
        }
        $valid[] = ['url' => str_replace(' ', '%20', $url), 'area' => $w * $h];
    }

    if (empty($valid)) {
        return [];
    }

    usort($valid, static fn($a, $b) => $b['area'] <=> $a['area']);
    return array_column($valid, 'url');
}

function gmc_parse_colors(?string $raw): array {
    $raw = trim((string)$raw);
    if ($raw === '') return [];
    $decoded = json_decode($raw, true);
    if (is_array($decoded)) {
        $list = $decoded;
    } else {
        $list = array_map('trim', explode(',', $raw));
    }
    $out = [];
    foreach ($list as $c) {
        $clean = trim(strip_tags((string)$c));
        if ($clean !== '') $out[] = $clean;
    }
    return array_values(array_unique($out));
}

function gmc_google_category(string $type, string $name): string {
    $n = strtolower($name);
    if ($type === 'garments') {
        if (strpos($n, 'gown') !== false) {
            return 'Apparel & Accessories > Clothing > Dresses';
        }
        return 'Apparel & Accessories > Clothing > Traditional & Ceremonial Clothing';
    }
    if (strpos($n, 'earring') !== false || strpos($n, 'jhumk') !== false || strpos($n, 'chandbali') !== false || strpos($n, 'stud') !== false) {
        return 'Apparel & Accessories > Jewelry > Earrings';
    }
    if (strpos($n, 'bangle') !== false || strpos($n, 'kada') !== false || strpos($n, 'bracelet') !== false || strpos($n, 'hath') !== false) {
        return 'Apparel & Accessories > Jewelry > Bracelets';
    }
    if (strpos($n, 'ring') !== false && strpos($n, 'earring') === false) {
        return 'Apparel & Accessories > Jewelry > Rings';
    }
    if (strpos($n, 'tikka') !== false || strpos($n, 'mathapatti') !== false || strpos($n, 'damini') !== false || strpos($n, 'borla') !== false || strpos($n, 'hair') !== false) {
        return 'Apparel & Accessories > Clothing Accessories > Hair Accessories';
    }
    if (strpos($n, 'set') !== false || strpos($n, 'combo') !== false) {
        return 'Apparel & Accessories > Jewelry > Jewelry Sets';
    }
    return 'Apparel & Accessories > Jewelry > Necklaces';
}

function gmc_normalize_brand(?string $raw): string {
    $b = trim((string)$raw);
    if ($b === '' || preg_match('/^sri\s*shringa+r+$/i', $b)) {
        return 'Sri Shringarr';
    }
    // Unify ALL-CAPS multi-word brands like "HER CLOSET" -> "Her Closet"
    if (strlen($b) > 3 && $b === strtoupper($b) && preg_match('/[A-Z]/', $b)) {
        return ucwords(strtolower($b));
    }
    return $b;
}

function gmc_normalize_title_case(string $title): string {
    $keepUpper = ['AD', 'CZ', 'XS', 'XL', 'XXL', 'XXXL', '2XL', '3XL', 'SKU', 'MRP', 'INR', 'KDM'];
    return (string)preg_replace_callback('/\b[A-Z]{3,}\b/', static function ($m) use ($keepUpper) {
        $w = $m[0];
        if (in_array($w, $keepUpper, true)) {
            return $w;
        }
        return ucfirst(strtolower($w));
    }, $title);
}

function gmc_xml_esc(string $s): string {
    // Strip invalid XML 1.0 control chars
    $s = (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $s);
    return htmlspecialchars($s, ENT_XML1, 'UTF-8');
}

function gmc_infer_material(string $type, string $title, string $desc): string {
    $hay = strtolower($title . ' ' . $desc);
    $map = $type === 'garments'
        ? [
            'raw silk' => 'Raw Silk',
            'banarasi' => 'Banarasi Silk',
            'silk' => 'Silk',
            'velvet' => 'Velvet',
            'tulle' => 'Tulle',
            'georgette' => 'Georgette',
            'chiffon' => 'Chiffon',
            'organza' => 'Organza',
            'brocade' => 'Brocade',
            'satin' => 'Satin',
            'crepe' => 'Crepe',
            'linen' => 'Linen',
            'cotton' => 'Cotton',
            'sequin' => 'Net',
            'net' => 'Net',
        ]
        : [
            'american diamond' => 'American Diamond',
            'cubic zirconia' => 'Cubic Zirconia',
            'polki' => 'Polki',
            'kundan' => 'Kundan',
            'silver plated' => 'Silver Plated Brass',
            'oxidized' => 'Oxidized Alloy',
            'oxidised' => 'Oxidized Alloy',
            'gold plated' => 'Gold Plated Brass',
            'pearl' => 'Pearl',
            'brass' => 'Brass',
            'alloy' => 'Metal Alloy',
        ];
    foreach ($map as $needle => $label) {
        if (preg_match('/\b' . preg_quote($needle, '/') . '\b/i', $hay)) {
            return $label;
        }
    }
    return $type === 'jewellery' ? 'Gold Plated Brass' : '';
}

function gmc_infer_colors(string $title, array $existingColors): array {
    if (!empty($existingColors)) {
        return array_values(array_unique($existingColors));
    }
    $n = strtolower($title);
    $palette = [
        'rose gold' => 'Rose Gold',
        'antique gold' => 'Antique Gold',
        'off white' => 'Off White',
        'navy blue' => 'Navy Blue',
        'royal blue' => 'Royal Blue',
        'teal blue' => 'Teal',
        'pastel pink' => 'Pastel Pink',
        'dusty pink' => 'Dusty Pink',
        'ruby pink' => 'Pink',
        'mint green' => 'Mint Green',
        'dark green' => 'Dark Green',
        'emerald' => 'Green',
        'maroon' => 'Maroon',
        'crimson' => 'Red',
        'vermilion' => 'Red',
        'burgundy' => 'Burgundy',
        'wine' => 'Wine',
        'magenta' => 'Magenta',
        'purple' => 'Purple',
        'lavender' => 'Lavender',
        'lilac' => 'Lilac',
        'mustard' => 'Mustard',
        'yellow' => 'Yellow',
        'haldi' => 'Yellow',
        'orange' => 'Orange',
        'peach' => 'Peach',
        'coral' => 'Coral',
        'beige' => 'Beige',
        'cream' => 'Cream',
        'ivory' => 'Ivory',
        'nude' => 'Beige',
        'brown' => 'Brown',
        'teal' => 'Teal',
        'turquoise' => 'Blue',
        'blue' => 'Blue',
        'green' => 'Green',
        'pink' => 'Pink',
        'red' => 'Red',
        'silver' => 'Silver',
        'rhodium' => 'Silver',
        'grey' => 'Grey',
        'gray' => 'Grey',
        'black' => 'Black',
        'white' => 'White',
        'gold' => 'Gold',
        'multi' => 'Multicolor',
    ];
    $found = [];
    foreach ($palette as $needle => $label) {
        if (preg_match('/\b' . preg_quote($needle, '/') . '\b/i', $n) && !in_array($label, $found, true)) {
            $found[] = $label;
            if (count($found) >= 3) break;
        }
    }
    return $found;
}

function gmc_infer_size(string $type, string $sizeAvail, string $sku, string $title): string {
    $s = trim(strip_tags($sizeAvail));
    $cleanVal = static function (string $val) use ($type): string {
        $v = trim($val);
        if ($v === '' || strtolower($v) === 'null') return '';
        // Skip bare legacy DB numeric IDs on garments (e.g. "5"), while keeping real bust sizes like 32–52
        if ($type === 'garments' && preg_match('/^\d+(\.\d+)?$/', $v)) {
            $n = (float)$v;
            if ($n < 28 || $n > 60) return '';
        }
        return $v;
    };
    if ($s !== '' && strtolower($s) !== 'null') {
        $dec = json_decode($s, true);
        if (is_array($dec)) {
            $vals = array_values(array_filter(array_map($cleanVal, array_map('strval', $dec))));
            if (!empty($vals)) return substr(implode('/', array_slice($vals, 0, 3)), 0, 100);
        } else {
            $single = $cleanVal($s);
            if ($single !== '') return substr($single, 0, 100);
        }
    }
    if ($type === 'garments') {
        $hay = ' ' . strtoupper($sku . ' ' . $title) . ' ';
        if (preg_match('/\b(3XL|XXXL)\b/', $hay) || stripos($sku, '3xl') !== false) return '3XL';
        if (preg_match('/\b(2XL|XXL)\b/', $hay) || stripos($sku, 'xxl') !== false) return 'XXL';
        if (preg_match('/\b(XL)\b/', $hay) || preg_match('/xl$/i', $sku)) return 'XL';
        return '';
    }
    if (preg_match('/\b(bangle|kada|ring)\b/i', $title) && stripos($title, 'earring') === false) {
        return '';
    }
    return 'One Size';
}

function gmc_sub_label(string $type, string $name): string {
    $n = strtolower($name);
    if ($type === 'garments') {
        if (strpos($n, 'lehenga') !== false) return 'Bridal Lehenga';
        if (strpos($n, 'gown') !== false) return 'Evening Gown';
        if (strpos($n, 'indo') !== false || strpos($n, 'cape') !== false || strpos($n, 'drape') !== false) return 'Indo-Western';
        if (strpos($n, 'saree') !== false || strpos($n, 'sari') !== false) return 'Designer Saree';
        return 'Occasion Wear';
    }
    if (strpos($n, 'polki') !== false || strpos($n, 'vilandi') !== false) return 'Polki Jewellery';
    if (strpos($n, 'kundan') !== false) return 'Kundan Jewellery';
    if (strpos($n, 'american diamond') !== false || strpos($n, 'cubic zirconia') !== false || preg_match('/\bad\b/', $n)) return 'American Diamond';
    if (strpos($n, 'bangle') !== false || strpos($n, 'kada') !== false) return 'Bridal Bangles';
    if (strpos($n, 'earring') !== false || strpos($n, 'jhumk') !== false) return 'Earrings';
    if (strpos($n, 'tikka') !== false || strpos($n, 'matha') !== false || strpos($n, 'damini') !== false) return 'Head Jewellery';
    return 'Bridal Jewellery';
}

function gmc_price_tier(float $price): string {
    if ($price < 2000) return 'Under 2000';
    if ($price < 5000) return '2000-5000';
    if ($price < 15000) return '5000-15000';
    return '15000+';
}

// 1. Fetch candidate products (buy-eligible main feed OR rent-only secondary feed)
$products = [];
$availSql = $isRentalsFeed ? "IFNULL(%s.availability, 'both') = 'rent'" : "IFNULL(%s.availability, 'both') <> 'rent'";

if ($typeFilter === 'all' || $typeFilter === 'jewellery' || $isRentalsFeed) {
    $jCond = sprintf($availSql, 'p');
    $jq = "SELECT p.product_id AS id, p.product_name AS name, p.product_code AS code, 'jewellery' AS type,
                  p.product_desc AS description, p.short_desc, p.sales_price AS original_sales_price,
                  p.rent_price AS db_rent_price, p.deposit AS db_deposit, p.price_source,
                  p.availability, p.brand_name, p.size_avail, p.brand_color, p.subcat_id AS cat_id,
                  p.product_image AS main_image
           FROM product p
           WHERE TRIM(IFNULL(p.product_name, '')) <> ''
             AND {$jCond}
           ORDER BY p.product_id DESC";
    $jr = mysqli_query($db, $jq);
    if ($jr) {
        while ($row = mysqli_fetch_assoc($jr)) {
            $products[] = $row;
        }
    }
}

if ($typeFilter === 'all' || $typeFilter === 'garments' || $isRentalsFeed) {
    $gCond = sprintf($availSql, 'gp');
    $gq = "SELECT gp.gproduct_id AS id, gp.gproduct_name AS name, gp.gproduct_code AS code, 'garments' AS type,
                  gp.gproduct_desc AS description, gp.short_desc, gp.sales_price AS original_sales_price,
                  gp.rent_price AS db_rent_price, gp.deposit AS db_deposit, gp.price_source,
                  gp.availability, gp.brand_name, gp.size_avail, gp.brand_color, gp.product_for AS cat_id,
                  gp.gproduct_image AS main_image
           FROM garment_product gp
           WHERE TRIM(IFNULL(gp.gproduct_name, '')) <> ''
             AND {$gCond}
           ORDER BY gp.gproduct_id DESC";
    $gr = mysqli_query($db, $gq);
    if ($gr) {
        while ($row = mysqli_fetch_assoc($gr)) {
            $products[] = $row;
        }
    }
}

// 2. Batch lookup POS stock/MRP + commissions + gallery images in chunks of 400
$posItems = [];
$commissions = [];
$imagesByKey = [];

$skuList = [];
foreach ($products as $p) {
    $code = trim((string)$p['code']);
    if ($code !== '') {
        $skuList[$code] = $code;
    }
}
$skuChunks = array_chunk(array_values($skuList), 400);

if ($db3) {
    foreach ($skuChunks as $chunk) {
        $in = "'" . implode("','", array_map(fn($s) => mysqli_real_escape_string($db3, $s), $chunk)) . "'";
        $pr = @mysqli_query($db3, "SELECT name AS sku, category_type, unit_price, quantity FROM phppos_items WHERE name IN ($in)");
        if ($pr) {
            while ($r = mysqli_fetch_assoc($pr)) {
                $posItems[strtolower($r['sku'])] = $r;
            }
        }
        $cr = @mysqli_query($db3, "SELECT item_id AS sku, SUM(CAST(REPLACE(commission_amt, ',', '') AS DECIMAL(10,2))) AS total_comm
                                   FROM order_detail
                                   WHERE item_id IN ($in)
                                     AND bill_id IN (SELECT bill_id FROM phppos_rent WHERE booking_status != 'Booked')
                                   GROUP BY item_id");
        if ($cr) {
            while ($r = mysqli_fetch_assoc($cr)) {
                $commissions[strtolower($r['sku'])] = (float)$r['total_comm'];
            }
        }
    }
}

foreach (array_chunk($products, 350) as $pChunk) {
    $clauses = [];
    foreach ($pChunk as $p) {
        $id = (int)$p['id'];
        $skuEsc = mysqli_real_escape_string($db, (string)$p['code']);
        $imgCol = ($p['type'] === 'jewellery') ? 'product_id' : 'gproduct_id';
        $clauses[] = "(pro_code = '$skuEsc' AND $imgCol = $id)";
    }
    if (!empty($clauses)) {
        $iq = "SELECT product_id, gproduct_id, img_name, rank, id FROM product_images_new WHERE " . implode(' OR ', $clauses) . " ORDER BY rank ASC, id ASC";
        $ir = @mysqli_query($db, $iq);
        if ($ir) {
            while ($r = mysqli_fetch_assoc($ir)) {
                $k = !empty($r['product_id']) ? ('jewellery:' . (int)$r['product_id']) : ('garments:' . (int)$r['gproduct_id']);
                $u = gmc_normalize_image($r['img_name'] ?? '', $SITE_ORIGIN);
                if ($u && (!isset($imagesByKey[$k]) || !in_array($u, $imagesByKey[$k], true))) {
                    $imagesByKey[$k][] = $u;
                }
            }
        }
    }
}

// 3. Build RSS 2.0 XML feed
$out = [];
$out[] = '<?xml version="1.0" encoding="UTF-8"?>';
$out[] = '<rss xmlns:g="http://base.google.com/ns/1.0" version="2.0">';
$out[] = '  <channel>';
$out[] = '    <title>Sri Shringarr — Bridal Couture &amp; Heritage Jewellery</title>';
$out[] = '    <link>' . $SITE_ORIGIN . '</link>';
$out[] = '    <description>Designer bridal lehengas, evening gowns, Kundan, Polki &amp; American Diamond jewellery available to rent and buy across India from Sri Shringarr, Mumbai.</description>';

$exportedCount = 0;

foreach ($products as $p) {
    $id = (int)$p['id'];
    $type = $p['type'];
    $name = trim((string)$p['name']);
    $slug = gmc_slugify($name);
    if ($slug === '') continue;

    $sku = trim((string)$p['code']);
    $lowerSku = strtolower($sku);
    $pos = $posItems[$lowerSku] ?? null;
    $comm = $commissions[$lowerSku] ?? 0.0;
    $mrp = (float)($pos['unit_price'] ?? 0);
    $qty = $pos ? (int)($pos['quantity'] ?? 0) : 1; // If POS unavailable, keep item eligible unless explicitly 0
    if ($qty <= 0) continue; // Exclude out-of-stock products from Google Merchant Center

    // Images
    $imgKey = $type . ':' . $id;
    $imgs = $imagesByKey[$imgKey] ?? [];
    $mainImg = gmc_normalize_image($p['main_image'] ?? '', $SITE_ORIGIN);
    if ($mainImg) {
        $idx = array_search($mainImg, $imgs, true);
        if ($idx !== false) {
            if ($idx > 0) {
                array_splice($imgs, $idx, 1);
                array_unshift($imgs, $mainImg);
            }
        } else {
            array_unshift($imgs, $mainImg);
        }
    }
    if (empty($imgs)) continue; // GMC requires a valid product image
    $imgs = gmc_filter_and_sort_images($imgs, $SITE_ORIGIN, $UPLOADS_FS_ROOT, $HAS_LIVE_UPLOADS);
    if (empty($imgs)) continue; // Skip broken 404 or <500x500 images on live host

    // Sale price calculation matching ProductModel::calculateDetailsWithBatchData
    $priceSource = $p['price_source'] ?? 'pos';
    $salePrice = 0.0;
    $rentPrice = 0.0;

    if ($priceSource === 'manual') {
        $salePrice = (float)($p['original_sales_price'] ?? 0);
        $rentPrice = (float)($p['db_rent_price'] ?? 0);
    } else {
        $productTypeId = ($type === 'jewellery') ? 1 : 2;
        if ($pos && !empty($pos['category_type'])) {
            $productTypeId = (int)$pos['category_type'];
        }
        $currentsp = $mrp - $comm;
        $sellingCalc = ($mrp - $comm) * 0.6;
        $salePrice = ($mrp >= 10000) ? max(5000, $sellingCalc) : ($mrp * 0.5);
        if (!empty($p['original_sales_price']) && (float)$p['original_sales_price'] > 0) {
            $salePrice = (float)$p['original_sales_price'];
        }
        $courier = ($productTypeId == 1)
            ? (($mrp <= 2000) ? 100 : (($mrp <= 5000) ? 250 : (($mrp <= 10000) ? 500 : 1000)))
            : (($mrp <= 10000) ? 1000 : 2000);
        if ($currentsp > 0) {
            $rp = ($mrp <= 10000)
                ? ($mrp * 0.20)
                : (($currentsp <= 40000) ? ($currentsp * 0.20) : (($currentsp <= 60000) ? ($currentsp * 0.17) : ($currentsp * 0.15)));
            $rentPrice = ($mrp <= 10000) ? ($courier + $rp) : max(3000, $courier + $rp);
        } else {
            $rentPrice = ($mrp <= 10000) ? ($courier + $mrp * 0.20) : 3000;
        }
        $rentPrice = ceil($rentPrice / 100) * 100;
    }

    if ($isRentalsFeed) {
        if ($rentPrice <= 0) continue;
        $discountCheck = [
            'id' => $id,
            'type' => $type,
            'cat_id' => $p['cat_id'] ?? null,
            'details' => [
                'rent_price' => $rentPrice,
                'sale_price' => $salePrice,
            ],
        ];
        $discountService->applyDiscounts($discountCheck);
        $finalPrice = !empty($discountCheck['details']['has_discount']) && isset($discountCheck['details']['discounted_rent'])
            ? (float)$discountCheck['details']['discounted_rent']
            : $rentPrice;
        $compareAtPrice = ($rentPrice > $finalPrice) ? $rentPrice : 0.0;
    } else {
        if ($salePrice <= 0) continue; // GMC requires positive purchase price

        // Apply DiscountService rules if active
        $discountCheck = [
            'id' => $id,
            'type' => $type,
            'cat_id' => $p['cat_id'] ?? null,
            'details' => [
                'rent_price' => $rentPrice,
                'sale_price' => $salePrice,
            ],
        ];
        $discountService->applyDiscounts($discountCheck);
        $finalPrice = !empty($discountCheck['details']['has_discount']) && isset($discountCheck['details']['discounted_sale'])
            ? (float)$discountCheck['details']['discounted_sale']
            : $salePrice;
        $compareAtPrice = ($mrp > $finalPrice) ? $mrp : (($salePrice > $finalPrice) ? $salePrice : 0.0);
    }

    $availMode = strtolower(trim((string)($p['availability'] ?? 'both')));
    $colors = gmc_infer_colors($name, gmc_parse_colors($p['brand_color'] ?? ''));
    $size = gmc_infer_size($type, (string)($p['size_avail'] ?? ''), $sku, $name);

    $baseTitle = gmc_normalize_title_case(gmc_clean_text($name, 120));
    if ($isRentalsFeed) {
        $suffix = ' — 3-Day Rental' . ($size !== '' && $size !== 'One Size' ? " / {$size}" : '');
    } elseif ($availMode === 'both') {
        $suffix = ' — Rent & Buy';
    } else {
        $suffix = '';
    }
    $title = ($suffix !== '' && stripos($baseTitle, 'rent') === false)
        ? gmc_clean_text($baseTitle . $suffix, 150)
        : gmc_clean_text($baseTitle, 150);

    $material = gmc_infer_material($type, $name, (string)($p['description'] ?? ''));
    $subLabel = gmc_sub_label($type, $name);
    $modeLabel = $isRentalsFeed ? '3-Day Rental' : ($availMode === 'both' ? 'Rent & Buy' : 'Buy Only');
    $tierLabel = gmc_price_tier($finalPrice);

    $descRaw = trim((string)($p['description'] ?? ''));
    if ($descRaw === '') $descRaw = trim((string)($p['short_desc'] ?? ''));
    $descBase = gmc_clean_text($descRaw, 4100);
    if (mb_strlen($descBase) < 160) {
        $extraDetails = array_filter([
            $descBase,
            "{$baseTitle} from Sri Shringarr Fashion Studio, Mumbai.",
            $material !== '' ? "Crafted in {$material}" . (!empty($colors) ? ' in ' . implode(', ', array_slice($colors, 0, 3)) . ' tones.' : '.') : (!empty($colors) ? 'Color: ' . implode(', ', array_slice($colors, 0, 3)) . '.' : ''),
            "Category: {$subLabel}. Ideal for weddings, bridal styling, sangeet, reception, and festive celebrations.",
        ]);
        $descBase = gmc_clean_text(implode(' ', $extraDetails), 4100);
    }
    $rentalNote = $isRentalsFeed
        ? ' 3-day rental (flexible 3–7 day plans) with custom fitting, steam sanitization, and refundable security deposit. Visit our Vile Parle East, Mumbai studio (Tue–Sun 11 AM–8 PM, Closed Mondays) or book video call styling with pan-India delivery.'
        : ($availMode === 'both' && $rentPrice > 0
            ? ' Also available for 3-day rental at ₹' . number_format((int)round($rentPrice)) . ' with custom fitting and sanitization. Studio trials in Vile Parle East, Mumbai (Tue–Sun 11 AM–8 PM, Closed Mondays) & pan-India delivery.'
            : ' Studio trials in Vile Parle East, Mumbai (Tue–Sun 11 AM–8 PM, Closed Mondays) & pan-India delivery with 7-day free returns.');
    $desc = gmc_clean_text($descBase . $rentalNote, 4500);

    $link = "{$SITE_ORIGIN}/product/{$slug}-{$id}";
    $gId = ($isRentalsFeed ? 'SS-R-' : 'SS-') . ($type === 'jewellery' ? 'J-' : 'G-') . $id;
    $brand = gmc_normalize_brand($p['brand_name'] ?? '');
    $availability = ($qty > 0) ? 'in_stock' : 'out_of_stock';
    $googleCat = gmc_google_category($type, $name);
    $productType = ($type === 'garments')
        ? ($isRentalsFeed ? 'Bridal Wear on Rent > Designer Outfits' : 'Bridal Wear > Designer Outfits')
        : ($isRentalsFeed ? 'Bridal Jewellery on Rent > Heritage Jewellery' : 'Jewellery > Heritage & Bridal Jewellery');

    $highlights = $isRentalsFeed
        ? [
            '3-day standard rental (3–7 day plans available)',
            'Custom fitting & steam sanitization included',
            'Vile Parle East, Mumbai showroom trials (Tue–Sun)',
            'Video call styling & 2–3 day pan-India courier',
        ]
        : [
            $availMode === 'both' ? 'Available to Buy or Rent (3–7 days) in Mumbai' : 'Ready-to-buy with 7-day free returns across India',
            'Vile Parle East, Mumbai showroom trials (Tue–Sun)',
            'Custom fitting & sanitized luxury finish',
            'Video call styling & pan-India doorstep delivery',
        ];

    $out[] = '    <item>';
    $out[] = '      <g:id>' . gmc_xml_esc($gId) . '</g:id>';
    $out[] = '      <g:title>' . gmc_xml_esc($title) . '</g:title>';
    $out[] = '      <g:description>' . gmc_xml_esc($desc) . '</g:description>';
    $out[] = '      <g:link>' . gmc_xml_esc($link) . '</g:link>';
    $out[] = '      <g:image_link>' . gmc_xml_esc($imgs[0]) . '</g:image_link>';
    foreach (array_slice($imgs, 1, 9) as $extraImg) {
        $out[] = '      <g:additional_image_link>' . gmc_xml_esc($extraImg) . '</g:additional_image_link>';
    }
    $out[] = '      <g:availability>' . $availability . '</g:availability>';
    if ($compareAtPrice > $finalPrice) {
        $out[] = '      <g:price>' . number_format($compareAtPrice, 2, '.', '') . ' INR</g:price>';
        $out[] = '      <g:sale_price>' . number_format($finalPrice, 2, '.', '') . ' INR</g:sale_price>';
    } else {
        $out[] = '      <g:price>' . number_format($finalPrice, 2, '.', '') . ' INR</g:price>';
    }
    $out[] = '      <g:brand>' . gmc_xml_esc($brand) . '</g:brand>';
    $out[] = '      <g:condition>new</g:condition>';
    if ($sku !== '') {
        $out[] = '      <g:mpn>' . gmc_xml_esc($sku) . '</g:mpn>';
    }
    $out[] = '      <g:identifier_exists>false</g:identifier_exists>';
    $out[] = '      <g:google_product_category>' . gmc_xml_esc($googleCat) . '</g:google_product_category>';
    $out[] = '      <g:product_type>' . gmc_xml_esc($productType) . '</g:product_type>';
    if (!empty($colors)) {
        $out[] = '      <g:color>' . gmc_xml_esc(implode('/', array_slice($colors, 0, 3))) . '</g:color>';
    }
    if ($material !== '') {
        $out[] = '      <g:material>' . gmc_xml_esc($material) . '</g:material>';
    }
    if ($size !== '') {
        $out[] = '      <g:size>' . gmc_xml_esc($size) . '</g:size>';
    }
    if ($isRentalsFeed) {
        $out[] = '      <g:return_policy_label>rental_terms</g:return_policy_label>';
    }
    foreach ($highlights as $hl) {
        $out[] = '      <g:product_highlight>' . gmc_xml_esc($hl) . '</g:product_highlight>';
    }
    $out[] = '      <g:custom_label_0>' . gmc_xml_esc($modeLabel) . '</g:custom_label_0>';
    $out[] = '      <g:custom_label_1>' . gmc_xml_esc($subLabel) . '</g:custom_label_1>';
    $out[] = '      <g:custom_label_2>' . gmc_xml_esc($tierLabel) . '</g:custom_label_2>';
    $out[] = '      <g:gender>female</g:gender>';
    $out[] = '      <g:age_group>adult</g:age_group>';
    $out[] = '    </item>';

    $exportedCount++;
}

$out[] = '  </channel>';
$out[] = '</rss>';

$xmlPayload = implode("\n", $out) . "\n";

if (!is_dir($cacheDir)) {
    @mkdir($cacheDir, 0755, true);
}
if (is_dir($cacheDir) && is_writable($cacheDir)) {
    @file_put_contents($cacheFile, $xmlPayload);
}

header('Content-Type: application/xml; charset=UTF-8');
header('X-Feed-Cache: MISS');
header('X-Feed-Items: ' . $exportedCount);
echo $xmlPayload;
