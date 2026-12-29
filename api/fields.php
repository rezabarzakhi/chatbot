<?php
/**
 * API اختصاصی فیلدهای ساختاری دانش
 * جدا از knowledge.php تا با نسخه‌های قدیمی سرور تداخل نداشته باشد.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/ProjectStore.php';
require_once __DIR__ . '/../includes/KnowledgeFields.php';

$config = loadConfig();
setCorsHeaders($config);
handleOptions();
$auth = resolveAuth($config);

// context پروژه
$forceProject = null;
$reqProjectId = $_GET['project_id'] ?? null;
$reqProjectSlug = $_GET['project_slug'] ?? null;
$rawPeek = file_get_contents('php://input');
$bodyPeek = json_decode($rawPeek ?: '[]', true);
if (!is_array($bodyPeek)) {
    $bodyPeek = [];
}
if (!$reqProjectId && !empty($bodyPeek['project_id'])) {
    $reqProjectId = $bodyPeek['project_id'];
}
if (!$reqProjectSlug && !empty($bodyPeek['project_slug'])) {
    $reqProjectSlug = $bodyPeek['project_slug'];
}

if (($auth['type'] ?? '') === 'master') {
    $store = new ProjectStore();
    if ($reqProjectId) {
        $forceProject = $store->findById((string)$reqProjectId);
    } elseif ($reqProjectSlug) {
        foreach ($store->list() as $p) {
            if (($p['slug'] ?? '') === (string)$reqProjectSlug) {
                $forceProject = $p;
                break;
            }
        }
    }
}
if ($forceProject) {
    setKnowledgeContext($forceProject);
} else {
    setKnowledgeContext($auth['project'] ?? null);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = $_GET['action'] ?? '';
if ($action === '' && !empty($bodyPeek['action'])) {
    $action = (string)$bodyPeek['action'];
}
// aliases
$aliases = [
    'list' => 'fields',
    'list_fields' => 'fields',
    'get' => 'fields',
    'load' => 'fields',
    'rebuild' => 'migrate_fields',
    'migrate' => 'migrate_fields',
    'save' => 'save_fields',
];
if (isset($aliases[$action])) {
    $action = $aliases[$action];
}
if ($action === '') {
    $action = 'fields';
}

function fieldsApiMeta(): array
{
    $roots = knowledgeRoots();
    $write = knowledgeWriteDir();
    $read = knowledgeDir();
    $proj = $GLOBALS['CHATBOT_ACTIVE_PROJECT'] ?? null;
    return [
        'endpoint' => 'fields.php',
        'knowledge_write' => $write,
        'knowledge_read' => $read,
        'fields_path' => function_exists('fieldsPath') ? fieldsPath() : null,
        'fields_exists' => function_exists('fieldsPath') && is_file(fieldsPath()),
        'using_default_for_chat' => ($write !== $read) || (($roots['project'] ?? null) === null),
        'project' => $proj ? [
            'id' => $proj['id'] ?? null,
            'name' => $proj['name'] ?? null,
            'slug' => $proj['slug'] ?? null,
        ] : null,
        'scope' => $proj ? 'project' : 'default',
    ];
}

try {
    if ($method === 'GET') {
        if ($action === 'fields' || $action === 'ping') {
            $doc = ensureFieldsDocument();
            sendJson([
                'success' => true,
                'action' => $action,
                'fields' => $doc,
                'counts' => [
                    'knowledge_fields' => count($doc['knowledge_fields'] ?? []),
                    'script_sections' => count($doc['script_sections'] ?? []),
                    'variables' => count($doc['variables'] ?? []),
                    'stages' => count($doc['stages'] ?? []),
                ],
            ] + fieldsApiMeta());
        }
        sendJson(['error' => 'action نامعتبر در fields.php', 'action' => $action, 'allowed' => ['fields', 'ping', 'save_fields', 'migrate_fields']], 400);
    }

    if ($method === 'POST') {
        $body = $bodyPeek;
        $action = (string)($body['action'] ?? $action);
        if (isset($aliases[$action])) {
            $action = $aliases[$action];
        }

        if ($action === 'save_fields') {
            $incoming = $body['fields'] ?? null;
            if (!is_array($incoming)) {
                sendJson(['error' => 'fields نامعتبر است'], 400);
            }
            $doc = emptyFieldsDocument();
            foreach (['meta', 'variables', 'script_sections', 'stages', 'knowledge_fields', 'version'] as $key) {
                if (isset($incoming[$key])) {
                    $doc[$key] = $incoming[$key];
                }
            }
            if (function_exists('assignFieldUiGroups')) {
                $doc = assignFieldUiGroups($doc);
            }
            if (!saveFieldsDocument($doc)) {
                sendJson(['error' => 'ذخیره فیلدها ناموفق بود — دسترسی نوشتن knowledge را چک کنید'], 500);
            }
            $saved = loadFieldsDocument();
            sendJson([
                'success' => true,
                'compiled' => true,
                'fields' => $saved,
                'counts' => [
                    'knowledge_fields' => count($saved['knowledge_fields'] ?? []),
                    'script_sections' => count($saved['script_sections'] ?? []),
                ],
            ] + fieldsApiMeta());
        }

        if ($action === 'migrate_fields') {
            $doc = migrateRuntimeToFields();
            if (is_file(fieldsPath())) {
                $old = loadFieldsDocument();
                if (!empty($old['variables'])) {
                    $doc['variables'] = array_merge($doc['variables'] ?? [], $old['variables']);
                }
                if (!empty($old['meta'])) {
                    $doc['meta'] = array_merge($doc['meta'] ?? [], $old['meta']);
                }
                // اگر migrate خالی بود ولی old پر بود، old را نگه دار
                if (empty($doc['knowledge_fields']) && !empty($old['knowledge_fields'])) {
                    $doc['knowledge_fields'] = $old['knowledge_fields'];
                }
                if (empty($doc['script_sections']) && !empty($old['script_sections'])) {
                    $doc['script_sections'] = $old['script_sections'];
                }
            }
            if (function_exists('assignFieldUiGroups')) {
                $doc = assignFieldUiGroups($doc);
            }
            if (!saveFieldsDocument($doc)) {
                sendJson(['error' => 'مهاجرت ناموفق — دسترسی نوشتن را چک کنید', 'path' => fieldsPath()], 500);
            }
            $saved = loadFieldsDocument();
            sendJson([
                'success' => true,
                'migrated' => true,
                'fields' => $saved,
                'counts' => [
                    'knowledge_fields' => count($saved['knowledge_fields'] ?? []),
                    'script_sections' => count($saved['script_sections'] ?? []),
                ],
            ] + fieldsApiMeta());
        }

        sendJson(['error' => 'action نامعتبر در fields.php', 'action' => $action, 'allowed' => ['fields', 'save_fields', 'migrate_fields']], 400);
    }

    sendJson(['error' => 'متد پشتیبانی نمی‌شود', 'method' => $method], 405);
} catch (Throwable $e) {
    sendJson([
        'error' => 'خطای سرور فیلدها: ' . $e->getMessage(),
        'file' => basename($e->getFile()),
        'line' => $e->getLine(),
    ], 500);
}
