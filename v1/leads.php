<?php
require_once __DIR__ . '/../config.php';

header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

if (!$con) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Database connection unavailable']);
    exit;
}

@mysqli_set_charset($con, 'utf8mb4');

@mysqli_query($con, "CREATE TABLE IF NOT EXISTS leads (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(150) NOT NULL,
    phone VARCHAR(40) NOT NULL DEFAULT '',
    email VARCHAR(150) NOT NULL DEFAULT '',
    source VARCHAR(50) NOT NULL DEFAULT 'contact_form',
    subject VARCHAR(180) NOT NULL DEFAULT '',
    message TEXT NULL,
    product_id INT NOT NULL DEFAULT 0,
    product_sku VARCHAR(64) NOT NULL DEFAULT '',
    product_name VARCHAR(255) NOT NULL DEFAULT '',
    event_date VARCHAR(32) NOT NULL DEFAULT '',
    budget VARCHAR(64) NOT NULL DEFAULT '',
    status VARCHAR(32) NOT NULL DEFAULT 'new',
    priority VARCHAR(16) NOT NULL DEFAULT 'normal',
    notes TEXT NULL,
    assigned_to VARCHAR(80) NOT NULL DEFAULT '',
    ip_address VARCHAR(64) NOT NULL DEFAULT '',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_status (status),
    INDEX idx_source (source),
    INDEX idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['status' => 'ok', 'message' => 'Leads API ready']);
    exit;
}

$raw = file_get_contents('php://input');
$input = json_decode((string)$raw, true);
if (!is_array($input)) {
    $input = $_POST;
}

$name        = trim((string)($input['name'] ?? ''));
$phone       = trim((string)($input['phone'] ?? $input['mobile'] ?? ''));
$email       = trim((string)($input['email'] ?? ''));
$source      = trim((string)($input['source'] ?? 'contact_form'));
$subject     = trim((string)($input['subject'] ?? 'Bridal Consultation'));
$message     = trim((string)($input['message'] ?? $input['msg'] ?? ''));
$eventDate   = trim((string)($input['event_date'] ?? $input['eventDate'] ?? ''));
$budget      = trim((string)($input['budget'] ?? ''));
$productId   = (int)($input['product_id'] ?? 0);
$productSku  = trim((string)($input['product_sku'] ?? ''));
$productName = trim((string)($input['product_name'] ?? ''));
$honeypot    = trim((string)($input['website'] ?? ''));

if ($honeypot !== '') {
    // Silently pretend success for automated bots
    echo json_encode(['status' => 'success', 'lead_id' => 0]);
    exit;
}

if ($name === '' || ($phone === '' && $email === '')) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Please enter your name and phone number or email.']);
    exit;
}

if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Please enter a valid email address.']);
    exit;
}

// Reject obvious SEO/loan spam payloads containing raw URLs or spam domains
if (preg_match('/https?:\/\/|crypto|casino|business\s+loan|backlink/i', $message . ' ' . $name)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Please remove external links from your message and try again.']);
    exit;
}

$allowedSources = ['contact_form', 'studio_trial', 'product_enquiry', 'checkout_recovery', 'whatsapp', 'instagram', 'justdial', 'wedmegood', 'walk_in', 'manual'];
if (!in_array($source, $allowedSources, true)) {
    $source = 'contact_form';
}

$priority = ($productId > 0 || $eventDate !== '' || stripos($subject, 'Bridal') !== false) ? 'high' : 'normal';
$ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 60);

$stmt = @mysqli_prepare($con, "INSERT INTO leads (name, phone, email, source, subject, message, product_id, product_sku, product_name, event_date, budget, status, priority, ip_address) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'new', ?, ?)");
if (!$stmt) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Failed to save enquiry.']);
    exit;
}

mysqli_stmt_bind_param(
    $stmt,
    'ssssssissssss',
    $name,
    $phone,
    $email,
    $source,
    $subject,
    $message,
    $productId,
    $productSku,
    $productName,
    $eventDate,
    $budget,
    $priority,
    $ip
);

$ok = @mysqli_stmt_execute($stmt);
$leadId = $ok ? (int)mysqli_insert_id($con) : 0;
mysqli_stmt_close($stmt);

if (!$ok) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Could not store your enquiry.']);
    exit;
}

// Mirror contact form entries into legacy `contactus` table for continuity
if ($source === 'contact_form') {
    $legacyMsg = trim(($subject !== '' ? "[$subject] " : '') . $message . ($eventDate !== '' ? " (Event: $eventDate)" : ''));
    $cStmt = @mysqli_prepare($con, "INSERT INTO contactus (name, mobile, email, msg, status, created_at) VALUES (?, ?, ?, ?, 1, NOW())");
    if ($cStmt) {
        $mShort = substr($phone, 0, 20);
        mysqli_stmt_bind_param($cStmt, 'ssss', $name, $mShort, $email, $legacyMsg);
        @mysqli_stmt_execute($cStmt);
        mysqli_stmt_close($cStmt);
    }
}

echo json_encode([
    'status'  => 'success',
    'lead_id' => $leadId,
    'message' => 'Thank you! Our bridal concierge will reach out shortly.',
]);
