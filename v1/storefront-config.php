<?php
/**
 * Public Storefront Config API
 * Returns non-sensitive `site_settings` (WhatsApp, store info, pixel IDs)
 * and the currently active `offer_popups` row configured in `/new_admin`.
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
header('Cache-Control: no-cache, must-revalidate');

global $con;

$defaults = [
    'theme_mode' => 'dark',
    'whatsapp_number' => '917400413163',
    'whatsapp_btn_label' => 'Inquire on WhatsApp',
    'whatsapp_product_message' => 'Hello Sri Shringarr Fashion Studio, I am interested in "{product_name}" (SKU: {sku}, {price}). Link: {product_url}',
    'whatsapp_floating_message' => 'Hi Sri Shringarr Studio! I would like to inquire about bridal outfits, jewellery rentals, or booking a studio trial.',
    'store_phone' => '+91-7400413163',
    'store_email' => 'support@srishringarr.com',
    'store_hours' => 'Tue-Sun 11:00 AM - 8:00 PM (Closed Monday)',
    'store_address' => 'Shyamkamal Building B/1, Office No. 104, 1st Floor, Agarwal Market, Vile Parle East, Mumbai - 400057',
    'meta_pixel_id' => '',
    'google_ads_id' => '',
];

$allowedKeys = array_keys($defaults);
$settings = $defaults;
$activeOffer = null;

if ($con) {
    mysqli_set_charset($con, 'utf8mb4');
    @mysqli_query($con, "CREATE TABLE IF NOT EXISTS site_settings (
        setting_key VARCHAR(100) PRIMARY KEY,
        setting_value TEXT,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Ensure core configurable keys exist so admin UI controls live storefront immediately
    $seedStmt = @mysqli_prepare($con, "INSERT IGNORE INTO site_settings (setting_key, setting_value) VALUES (?, ?)");
    if ($seedStmt) {
        foreach (['whatsapp_number', 'whatsapp_btn_label', 'whatsapp_product_message', 'whatsapp_floating_message', 'store_phone', 'store_hours', 'store_email', 'store_address'] as $sk) {
            $sv = $defaults[$sk];
            mysqli_stmt_bind_param($seedStmt, "ss", $sk, $sv);
            @mysqli_stmt_execute($seedStmt);
        }
        mysqli_stmt_close($seedStmt);
    }
    $keyList = "'" . implode("','", array_map(fn($k) => mysqli_real_escape_string($con, $k), $allowedKeys)) . "'";
    $res = @mysqli_query($con, "SELECT setting_key, setting_value FROM site_settings WHERE setting_key IN ($keyList)");
    if ($res) {
        while ($row = mysqli_fetch_assoc($res)) {
            $k = (string)$row['setting_key'];
            $v = trim((string)$row['setting_value']);
            if ($v !== '' && array_key_exists($k, $settings)) {
                $settings[$k] = $v;
            }
        }
    }

    $offerRes = @mysqli_query($con, "SELECT id, title, layout_type, card_style, badge_text, heading, subheading, body_text, coupon_code, coupon_note, auto_apply_coupon, allow_dont_show_again, cta_label, cta_url, bg_color, secondary_color, text_color FROM offer_popups WHERE is_active = 1 ORDER BY id DESC LIMIT 1");
    if ($offerRes && mysqli_num_rows($offerRes) > 0) {
        $row = mysqli_fetch_assoc($offerRes);
        $activeOffer = [
            'id' => (int)$row['id'],
            'title' => (string)$row['title'],
            'layout_type' => (string)$row['layout_type'],
            'card_style' => (string)$row['card_style'],
            'badge_text' => (string)$row['badge_text'],
            'heading' => (string)$row['heading'],
            'subheading' => (string)$row['subheading'],
            'body_text' => (string)$row['body_text'],
            'coupon_code' => (string)$row['coupon_code'],
            'coupon_note' => (string)$row['coupon_note'],
            'auto_apply_coupon' => (bool)$row['auto_apply_coupon'],
            'allow_dont_show_again' => (bool)$row['allow_dont_show_again'],
            'cta_label' => (string)$row['cta_label'],
            'cta_url' => (string)$row['cta_url'],
            'bg_color' => (string)$row['bg_color'],
            'secondary_color' => (string)$row['secondary_color'],
            'text_color' => (string)$row['text_color'],
        ];
    }
}

echo json_encode([
    'status' => 'success',
    'data' => [
        'settings' => $settings,
        'active_offer' => $activeOffer,
    ],
]);
