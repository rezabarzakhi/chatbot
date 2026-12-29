<?php
/**
 * مدیریت دانش، اسکریپت و مراحل فروش
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/ProjectStore.php';
require_once __DIR__ . '/../includes/KnowledgeFields.php';

$config = loadConfig();
setCorsHeaders($config);
handleOptions();
$auth = resolveAuth($config);

// انتخاب دانش: اگر master است و project_id/slug فرستاده شده، همان پروژه؛ وگرنه از کلید
$forceProject = null;
$reqProjectId = $_GET['project_id'] ?? null;
$reqProjectSlug = $_GET['project_slug'] ?? null;
if ($auth['type'] === 'master') {
    $store = new ProjectStore();
    if ($reqProjectId) {
        $forceProject = $store->findById((string)$reqProjectId);
    } elseif ($reqProjectSlug) {
        foreach ($store->list() as $p) {
            if (($p['slug'] ?? '') === $reqProjectSlug) {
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

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? $_POST['action'] ?? '';
if ($action === '' && isset($_SERVER['PATH_INFO'])) {
    $action = trim((string)$_SERVER['PATH_INFO'], '/');
}

function knowledgeMeta(): array
{
    $roots = knowledgeRoots();
    $write = knowledgeWriteDir();
    $read = knowledgeDir();
    $proj = $GLOBALS['CHATBOT_ACTIVE_PROJECT'] ?? null;
    return [
        'knowledge_write' => $write,
        'knowledge_read' => $read,
        'using_default_for_chat' => ($write !== $read) || (($roots['project'] ?? null) === null),
        'project' => $proj ? [
            'id' => $proj['id'] ?? null,
            'name' => $proj['name'] ?? null,
            'slug' => $proj['slug'] ?? null,
        ] : null,
        'scope' => $proj ? 'project' : 'default',
    ];
}

if ($method === 'GET') {

    if ($action === 'fields' || $action === 'list_fields') {
        $doc = ensureFieldsDocument();
        sendJson(['success' => true, 'fields' => $doc] + knowledgeMeta());
    }
    if ($action === 'list' || $action === '') {
        // برای ویرایش: از پوشه نوشتن (پروژه) بخوان، نه fallback چت
        $dir = chunksWriteDir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $files = glob($dir . '/*.md') ?: [];
        $chunks = [];
        foreach ($files as $f) {
            $c = parseChunkFile($f);
            if ($c) $chunks[] = $c;
        }
        usort($chunks, fn($a, $b) => strcmp($a['id'], $b['id']));
        $out = array_map(fn($c) => [
            'id' => $c['id'], 'file' => $c['file'], 'title' => $c['title'],
            'keywords' => $c['keywords'], 'type' => $c['type'], 'priority' => $c['priority'],
            'when' => $c['when'], 'dont' => $c['dont'],
            'preview' => (function_exists('mb_substr') ? mb_substr($c['content'], 0, 120) : substr($c['content'], 0, 120))
                . ((function_exists('mb_strlen') ? mb_strlen($c['content']) : strlen($c['content'])) > 120 ? '…' : ''),
        ], $chunks);
        sendJson(['success' => true, 'chunks' => $out, 'count' => count($out)] + knowledgeMeta());
    }
    if ($action === 'get') {
        $id = preg_replace('/[^a-zA-Z0-9_\-]/', '', $_GET['id'] ?? '');
        $c = parseChunkFile(chunksWriteDir() . '/' . $id . '.md');
        if (!$c) sendJson(['error' => 'چانک یافت نشد.'], 404);
        unset($c['path']);
        sendJson(['success' => true, 'chunk' => $c]);
    }
    if ($action === 'script') {
        $path = knowledgeWriteDir() . '/script.md';
        $content = is_file($path) ? (string)file_get_contents($path) : '';
        sendJson(['success' => true, 'content' => $content, 'empty' => trim($content) === ''] + knowledgeMeta());
    }
    if ($action === 'stages') {
        $path = knowledgeWriteDir() . '/stages.json';
        $stages = [];
        if (is_file($path)) {
            $stages = json_decode((string)file_get_contents($path), true) ?: [];
        }
        // اگر پروژه stages خالی دارد، برای ویرایش آرایه خالی برگردان (نه default) تا متوجه شوند
        $meta = knowledgeMeta();
        if (!$stages && ($meta['scope'] ?? '') === 'default') {
            $stages = loadStages();
        }
        sendJson(['success' => true, 'stages' => $stages, 'empty' => count($stages) === 0] + $meta);
    }
    if ($action === 'guide') {
        sendJson(['success' => true, 'guide' => [
            'chunks' => [
                'TITLE' => 'عنوان نمایشی و قابل جستجو',
                'KEYWORDS' => 'کلمات کلیدی با ویرگول برای بازیابی',
                'TYPE' => 'نوع: intro, features, pricing, payment, support, audience, benefits, comparison, integration, security, process, objection, cta, contact, limits, general',
                'PRIORITY' => 'high | normal | low — اولویت در امتیازدهی',
                'WHEN' => 'چه موقع این چانک باید استفاده شود (توصیف فارسی)',
                'DONT' => 'کارهای ممنوع هنگام استفاده از این دانش',
            ],
            'stages' => [
                'id' => 'شناسه لاتین یکتا مثل welcome',
                'title' => 'نام فارسی مرحله',
                'order' => 'ترتیب عددی',
                'goal' => 'هدف مرحله',
                'instructions' => 'دستورالعمل مدل در این مرحله',
                'allowed_chunk_types' => 'انواع چانک مجاز در این مرحله',
                'suggest_next' => 'مراحل بعدی پیشنهادی',
            ],
            'script' => 'قوانین کلی همیشه اعمال می‌شود (لحن، ممنوعیت‌ها، اصول فروش)',
        ]]);
    }
    sendJson(['error' => 'action نامعتبر'], 400);
}

if ($method === 'POST') {
    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true) ?: [];
    $action = $body['action'] ?? $action;
    // اجازه انتخاب پروژه در POST برای کلید master
    if (($auth['type'] ?? '') === 'master') {
        $store = new ProjectStore();
        $fp = null;
        if (!empty($body['project_id'])) {
            $fp = $store->findById((string)$body['project_id']);
        } elseif (!empty($body['project_slug'])) {
            foreach ($store->list() as $p) {
                if (($p['slug'] ?? '') === $body['project_slug']) { $fp = $p; break; }
            }
        }
        if ($fp) {
            setKnowledgeContext($fp);
        }
    }

    if ($action === 'save_fields') {
        $incoming = $body['fields'] ?? null;
        if (!is_array($incoming)) {
            sendJson(['error' => 'fields نامعتبر است'], 400);
        }
        $base = emptyFieldsDocument();
        $doc = $base;
        foreach (['meta', 'variables', 'script_sections', 'stages', 'knowledge_fields', 'version'] as $key) {
            if (isset($incoming[$key])) {
                $doc[$key] = $incoming[$key];
            }
        }
        if (!saveFieldsDocument($doc)) {
            sendJson(['error' => 'ذخیره فیلدها ناموفق بود'], 500);
        }
        sendJson(['success' => true, 'fields' => loadFieldsDocument(), 'compiled' => true] + knowledgeMeta());
    }

    if ($action === 'migrate_fields') {
        $doc = migrateRuntimeToFields();
        // keep existing variables if any
        if (is_file(fieldsPath())) {
            $old = loadFieldsDocument();
            if (!empty($old['variables'])) $doc['variables'] = $old['variables'];
            if (!empty($old['meta'])) $doc['meta'] = array_merge($doc['meta'], $old['meta']);
        }
        if (!saveFieldsDocument($doc)) {
            sendJson(['error' => 'مهاجرت ناموفق'], 500);
        }
        sendJson(['success' => true, 'fields' => loadFieldsDocument(), 'migrated' => true] + knowledgeMeta());
    }

    if ($action === 'save_chunk') {
        $id = preg_replace('/[^a-zA-Z0-9_\-]/', '', $body['id'] ?? '');
        if ($id === '') sendJson(['error' => 'id الزامی است'], 400);
        $keywords = $body['keywords'] ?? [];
        if (is_string($keywords)) $keywords = array_values(array_filter(array_map('trim', preg_split('/[,،]/u', $keywords))));
        if (!is_array($keywords)) $keywords = [];
        $md = chunkToMarkdown([
            'title' => $body['title'] ?? '',
            'keywords' => $keywords,
            'type' => $body['type'] ?? 'general',
            'priority' => $body['priority'] ?? 'normal',
            'when' => $body['when'] ?? '',
            'dont' => $body['dont'] ?? '',
            'content' => $body['content'] ?? '',
        ]);
        if (!is_dir(chunksWriteDir())) mkdir(chunksWriteDir(), 0755, true);
        file_put_contents(chunksWriteDir() . '/' . $id . '.md', $md, LOCK_EX);
        sendJson(['success' => true, 'id' => $id] + knowledgeMeta());
    }

    if ($action === 'create_chunk') {
        $title = trim((string)($body['title'] ?? 'چانک جدید'));
        $existing = listChunks();
        $n = count($existing) + 1;
        $id = sprintf('%02d-chunk', $n);
        $i = 1;
        while (file_exists(chunksWriteDir() . '/' . $id . '.md')) {
            $id = sprintf('%02d-chunk-%d', $n, $i++);
        }
        $keywords = $body['keywords'] ?? [];
        if (is_string($keywords)) $keywords = array_values(array_filter(array_map('trim', preg_split('/[,،]/u', $keywords))));
        $md = chunkToMarkdown([
            'title' => $title,
            'keywords' => is_array($keywords) ? $keywords : [],
            'type' => $body['type'] ?? 'general',
            'priority' => $body['priority'] ?? 'normal',
            'when' => $body['when'] ?? '',
            'dont' => $body['dont'] ?? '',
            'content' => $body['content'] ?? '',
        ]);
        if (!is_dir(chunksWriteDir())) mkdir(chunksWriteDir(), 0755, true);
        file_put_contents(chunksWriteDir() . '/' . $id . '.md', $md, LOCK_EX);
        sendJson(['success' => true, 'id' => $id] + knowledgeMeta());
    }

    if ($action === 'delete_chunk') {
        $id = preg_replace('/[^a-zA-Z0-9_\-]/', '', $body['id'] ?? '');
        $path = chunksWriteDir() . '/' . $id . '.md';
        if (!is_file($path)) sendJson(['error' => 'چانک یافت نشد'], 404);
        unlink($path);
        sendJson(['success' => true]);
    }

    if ($action === 'save_script') {
        file_put_contents(knowledgeWriteDir() . '/script.md', (string)($body['content'] ?? ''), LOCK_EX);
        sendJson(['success' => true]);
    }

    if ($action === 'save_stages') {
        $stages = $body['stages'] ?? null;
        if (!is_array($stages)) sendJson(['error' => 'stages باید آرایه باشد'], 400);
        $clean = [];
        foreach ($stages as $s) {
            if (!is_array($s)) continue;
            $id = preg_replace('/[^a-z0-9_\-]/i', '', (string)($s['id'] ?? ''));
            if ($id === '') continue;
            $types = $s['allowed_chunk_types'] ?? [];
            if (is_string($types)) $types = array_values(array_filter(array_map('trim', explode(',', $types))));
            $next = $s['suggest_next'] ?? [];
            if (is_string($next)) $next = array_values(array_filter(array_map('trim', explode(',', $next))));
            $clean[] = [
                'id' => $id,
                'title' => (string)($s['title'] ?? $id),
                'order' => (int)($s['order'] ?? 0),
                'goal' => (string)($s['goal'] ?? ''),
                'instructions' => (string)($s['instructions'] ?? ''),
                'allowed_chunk_types' => array_values($types),
                'suggest_next' => array_values($next),
            ];
        }
        if (!saveStages($clean)) sendJson(['error' => 'خطا در ذخیره مراحل'], 500);
        sendJson(['success' => true, 'count' => count($clean)]);
    }

    sendJson(['error' => 'action نامعتبر'], 400);
}

sendJson(['error' => 'متد پشتیبانی نمی‌شود'], 405);
