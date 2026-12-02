<?php
/**
 * Admin Session & JWT Verification Endpoint
 * Used by the storefront (client) to check if an admin is currently logged into new_admin
 * with a valid, non-expired, single-device JWT.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../../new_admin/Core/JwtService.php';
require_once __DIR__ . '/../../new_admin/Core/Permissions.php';

use Core\JwtService;
use Core\Permissions;

// Never cache auth state
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Content-Type: application/json; charset=utf-8');

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin && (str_contains($origin, 'localhost') || str_contains($origin, '127.0.0.1') || str_contains($origin, 'srishringarr.com'))) {
    header("Access-Control-Allow-Origin: $origin");
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Allow-Methods: GET, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization');
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$token = null;
$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
if (!$authHeader && function_exists('apache_request_headers')) {
    $headers = apache_request_headers();
    $authHeader = $headers['Authorization'] ?? $headers['authorization'] ?? '';
}
if ($authHeader && preg_match('/^Bearer\s+(.+)$/i', trim($authHeader), $m)) {
    $token = trim($m[1]);
} elseif (!empty($_COOKIE['ss_admin_jwt'])) {
    $token = trim($_COOKIE['ss_admin_jwt']);
}

if (!$token) {
    echo json_encode(['status' => 'success', 'authenticated' => false]);
    exit;
}

$payload = JwtService::decode($token);
if (!$payload || empty($payload['sub']) || empty($payload['jti'])) {
    echo json_encode(['status' => 'success', 'authenticated' => false]);
    exit;
}

$userId = (int)$payload['sub'];
$authenticated = false;
$adminData = null;

if (isset($con) && $con) {
    $colCheck = @mysqli_query($con, "SHOW COLUMNS FROM admin_users LIKE 'active_jti'");
    if ($colCheck && mysqli_num_rows($colCheck) > 0) {
        $stmt = $con->prepare("SELECT id, username, role, permissions, status, email_verified, active_jti FROM admin_users WHERE id = ? LIMIT 1");
        if ($stmt) {
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $res = $stmt->get_result();
            $row = $res ? $res->fetch_assoc() : null;
            $stmt->close();

            if (
                $row &&
                $row['status'] === 'active' &&
                (int)($row['email_verified'] ?? 1) === 1 &&
                !empty($row['active_jti']) &&
                hash_equals((string)$row['active_jti'], (string)$payload['jti'])
            ) {
                $role = $row['role'] ?? 'editor';
                $perms = Permissions::resolveUserCapabilities($role, $row['permissions'] ?? null);
                $authenticated = true;
                $adminData = [
                    'id'          => (int)$row['id'],
                    'username'    => $row['username'],
                    'role'        => $role,
                    'permissions' => $perms,
                    'can_edit_products' => ($role === 'administrator' || in_array('edit_products', $perms, true)),
                ];
            }
        }
    }
}

echo json_encode([
    'status'        => 'success',
    'authenticated' => $authenticated,
    'admin'         => $adminData,
]);
