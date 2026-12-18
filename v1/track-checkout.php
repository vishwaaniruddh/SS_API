<?php
/**
 * Checkout Visitor & Abandoned Cart Tracker
 * Upserts checkout funnel progress into `checkout_visitors` so
 * `/new_admin` Checkout Visitors & Abandoned Carts shows real leads.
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

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid payload']);
    exit;
}

global $con;
if (!$con) {
    echo json_encode(['status' => 'error', 'message' => 'DB unavailable']);
    exit;
}

mysqli_set_charset($con, 'utf8mb4');

@mysqli_query($con, "CREATE TABLE IF NOT EXISTS checkout_visitors (
    id INT AUTO_INCREMENT PRIMARY KEY,
    session_token VARCHAR(80) DEFAULT NULL,
    customer_name VARCHAR(150) DEFAULT NULL,
    customer_email VARCHAR(150) DEFAULT NULL,
    customer_phone VARCHAR(40) DEFAULT NULL,
    cart_items_count INT DEFAULT 0,
    cart_total DECIMAL(10,2) DEFAULT 0.00,
    coupon_code VARCHAR(50) DEFAULT NULL,
    shipping_address TEXT DEFAULT NULL,
    status VARCHAR(30) DEFAULT 'visited',
    order_id INT DEFAULT NULL,
    device_type VARCHAR(50) DEFAULT NULL,
    ip_address VARCHAR(60) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$sessionToken = substr((string)(session_id() ?: ($input['sessionToken'] ?? '')), 0, 80);
$customerName = trim((string)($input['customerName'] ?? ''));
$customerEmail = trim((string)($input['customerEmail'] ?? ''));
$customerPhone = trim((string)($input['customerPhone'] ?? ''));
$itemsCount = max(0, (int)($input['cartItemsCount'] ?? 0));
$cartTotal = max(0, (float)($input['cartTotal'] ?? 0));
$couponCode = trim((string)($input['couponCode'] ?? ''));
$shippingAddress = trim((string)($input['shippingAddress'] ?? ''));
$status = (string)($input['status'] ?? 'visited');
if (!in_array($status, ['visited', 'payment_initiated', 'completed'], true)) {
    $status = 'visited';
}
$orderId = !empty($input['orderId']) ? (int)$input['orderId'] : null;

$ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
$deviceType = preg_match('/mobile|android|iphone|ipad/i', $ua) ? 'mobile' : 'desktop';
$ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 60);

$escToken = mysqli_real_escape_string($con, $sessionToken);
$existingRes = $sessionToken !== ''
    ? @mysqli_query($con, "SELECT id FROM checkout_visitors WHERE session_token = '$escToken' AND status <> 'completed' ORDER BY id DESC LIMIT 1")
    : false;

if ($existingRes && mysqli_num_rows($existingRes) > 0) {
    $existingId = (int)mysqli_fetch_assoc($existingRes)['id'];
    $stmt = mysqli_prepare(
        $con,
        "UPDATE checkout_visitors SET
            customer_name = COALESCE(NULLIF(?, ''), customer_name),
            customer_email = COALESCE(NULLIF(?, ''), customer_email),
            customer_phone = COALESCE(NULLIF(?, ''), customer_phone),
            cart_items_count = ?,
            cart_total = ?,
            coupon_code = NULLIF(?, ''),
            shipping_address = COALESCE(NULLIF(?, ''), shipping_address),
            status = ?,
            order_id = COALESCE(?, order_id),
            device_type = ?,
            ip_address = ?
         WHERE id = ?"
    );
    if ($stmt) {
        mysqli_stmt_bind_param(
            $stmt,
            'sssidsssissi',
            $customerName,
            $customerEmail,
            $customerPhone,
            $itemsCount,
            $cartTotal,
            $couponCode,
            $shippingAddress,
            $status,
            $orderId,
            $deviceType,
            $ip,
            $existingId
        );
        @mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }
} else {
    $stmt = mysqli_prepare(
        $con,
        "INSERT INTO checkout_visitors
            (session_token, customer_name, customer_email, customer_phone, cart_items_count, cart_total, coupon_code, shipping_address, status, order_id, device_type, ip_address)
         VALUES (?, NULLIF(?, ''), NULLIF(?, ''), NULLIF(?, ''), ?, ?, NULLIF(?, ''), NULLIF(?, ''), ?, ?, ?, ?)"
    );
    if ($stmt) {
        mysqli_stmt_bind_param(
            $stmt,
            'ssssidsssiss',
            $sessionToken,
            $customerName,
            $customerEmail,
            $customerPhone,
            $itemsCount,
            $cartTotal,
            $couponCode,
            $shippingAddress,
            $status,
            $orderId,
            $deviceType,
            $ip
        );
        @mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }
}

echo json_encode(['status' => 'success']);
