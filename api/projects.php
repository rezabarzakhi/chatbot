<?php
/**
 * مدیریت پروژه‌ها و کلیدهای API
 * فقط با کلید اصلی (master core_api_key)
 *
 * GET  ?action=list
 * POST {action:create, name, slug?}
 * POST {action:rotate, id}
 * POST {action:revoke, id}
 * POST {action:delete, id}
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/ProjectStore.php';

$config = loadConfig();
setCorsHeaders($config);
handleOptions();

$token = getBearerToken();
$master = (string)($config['core_api_key'] ?? '');
if (!$token || $master === '' || !hash_equals($master, $token)) {
    sendJson(['error' => 'فقط با کلید اصلی هسته (master) می‌توان پروژه‌ها را مدیریت کرد.'], 401);
}

$store = new ProjectStore();
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

if ($method === 'GET') {
    if ($action === 'list' || $action === '') {
        $list = $store->list();
        // mask keys partially for list safety? user needs full key - show full for admin panel
        sendJson(['success' => true, 'projects' => $list, 'count' => count($list), 'storage' => $store->storagePath()]);
    }
    sendJson(['error' => 'action نامعتبر'], 400);
}

if ($method === 'POST') {
    $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
    $action = $body['action'] ?? $action;

    try {
        if ($action === 'create') {
            $p = $store->create((string)($body['name'] ?? ''), isset($body['slug']) ? (string)$body['slug'] : null);
            sendJson(['success' => true, 'project' => $p, 'projects' => $store->list(), 'count' => count($store->list())]);
        }
        if ($action === 'rotate') {
            $p = $store->rotateKey((string)($body['id'] ?? ''));
            if (!$p) sendJson(['error' => 'پروژه یافت نشد'], 404);
            sendJson(['success' => true, 'project' => $p]);
        }
        if ($action === 'revoke') {
            $ok = $store->revoke((string)($body['id'] ?? ''));
            sendJson(['success' => $ok]);
        }
        if ($action === 'delete') {
            $ok = $store->delete((string)($body['id'] ?? ''));
            sendJson(['success' => $ok]);
        }
    } catch (Throwable $e) {
        sendJson(['error' => $e->getMessage()], 400);
    }
    sendJson(['error' => 'action نامعتبر'], 400);
}

sendJson(['error' => 'متد پشتیبانی نمی‌شود'], 405);
