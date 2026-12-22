<?php
require_once __DIR__ . '/../autoload.php';

use API\Services\SearchService;

header('Content-Type: application/json; charset=UTF-8');

try {
    $service = new SearchService();

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $raw = file_get_contents('php://input');
        $input = json_decode((string)$raw, true);
        if (!is_array($input)) {
            $input = $_POST;
        }
        $action = $input['action'] ?? '';
        if ($action === 'track_click') {
            $ok = $service->trackClick(
                (string)($input['query'] ?? ''),
                (int)($input['product_id'] ?? 0),
                (string)($input['sku'] ?? '')
            );
            echo json_encode(['status' => $ok ? 'success' : 'ignored']);
            exit;
        }
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Unknown action']);
        exit;
    }

    $params = [
        'q'           => $_GET['q'] ?? ($_GET['search'] ?? ''),
        'mode'        => $_GET['mode'] ?? 'results',
        'limit'       => isset($_GET['limit']) ? (int)$_GET['limit'] : 20,
        'page'        => isset($_GET['page']) ? (int)$_GET['page'] : 1,
        'category'    => $_GET['category'] ?? '',
        'type'        => $_GET['type'] ?? '',
        'filter_mode' => $_GET['filter_mode'] ?? ($_GET['rent_buy'] ?? ''),
        'occasion'    => $_GET['occasion'] ?? '',
        'color'       => $_GET['color'] ?? ($_GET['colors'] ?? ''),
        'size'        => $_GET['size'] ?? '',
        'min_price'   => $_GET['min_price'] ?? '',
        'max_price'   => $_GET['max_price'] ?? '',
        'sort'        => $_GET['sort'] ?? 'relevance',
        'ai'          => isset($_GET['ai']) ? ($_GET['ai'] === '1' || $_GET['ai'] === 'true') : null,
    ];
    if ($params['ai'] === null) {
        unset($params['ai']);
    }

    $result = $service->search($params);
    echo json_encode([
        'status'     => 'success',
        'data'       => $result['products'],
        'pagination' => $result['pagination'],
        'meta'       => $result['meta'],
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'status'  => 'error',
        'message' => $e->getMessage(),
    ]);
}
