<?php
/**
 * تاریخچه گفتگو
 * GET  ?action=list&page=1&per_page=20&q=
 * GET  ?action=get&id=1
 * GET  ?action=stats
 * POST { "action":"delete", "id":1 }
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/HistoryStore.php';
require_once __DIR__ . '/../includes/ProjectStore.php';

$config = loadConfig();
setCorsHeaders($config);
handleOptions();
$auth = resolveAuth($config);
setKnowledgeContext($auth['project'] ?? null);

if (empty($config['history_enabled']) && isset($config['history_enabled'])) {
    // if explicitly false
}

$store = makeHistoryStore($config);
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

if ($method === 'GET') {
    if ($action === 'list' || $action === '') {
        $page = (int)($_GET['page'] ?? 1);
        $perPage = (int)($_GET['per_page'] ?? 20);
        $q = isset($_GET['q']) ? (string)$_GET['q'] : null;
        $sessionId = isset($_GET['session_id']) ? (string)$_GET['session_id'] : null;
        $result = $store->list($page, $perPage, $q, $sessionId);
        sendJson(['success' => true] + $result);
    }
    if ($action === 'get') {
        $id = (int)($_GET['id'] ?? 0);
        $row = $store->get($id);
        if (!$row) {
            sendJson(['error' => 'یافت نشد'], 404);
        }
        sendJson(['success' => true, 'item' => $row]);
    }
    if ($action === 'stats') {
        sendJson(['success' => true, 'stats' => $store->stats()]);
    }
    sendJson(['error' => 'action نامعتبر'], 400);
}

if ($method === 'POST') {
    $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
    $action = $body['action'] ?? $action;
    if ($action === 'delete') {
        $id = (int)($body['id'] ?? 0);
        if ($id <= 0) {
            sendJson(['error' => 'id نامعتبر'], 400);
        }
        $ok = $store->delete($id);
        sendJson(['success' => $ok]);
    }
    sendJson(['error' => 'action نامعتبر'], 400);
}

sendJson(['error' => 'متد پشتیبانی نمی‌شود'], 405);
