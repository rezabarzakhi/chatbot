<?php
/**
 * تنظیمات سرور از پنل (شخصی)
 * GET  — خواندن (بدون نمایش کامل کلیدها مگر مجاز)
 * POST — ذخیره gapgpt_api_key و core_api_key و ...
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/ProjectStore.php';

$config = loadConfig();
setCorsHeaders($config);
handleOptions();

$method = $_SERVER['REQUEST_METHOD'];
$bootstrap = isBootstrapConfig($config);
$token = getBearerToken();
$master = (string)($config['core_api_key'] ?? '');
$authorized = false;
if ($bootstrap) {
    $authorized = true; // راه‌اندازی اول بدون کلید
} elseif ($token && $master !== '' && hash_equals($master, $token)) {
    $authorized = true;
}

if (!$authorized) {
    sendJson(['error' => 'برای تغییر تنظیمات سرور باید با کلید اصلی وارد شوید.'], 401);
}

if ($method === 'GET') {
    sendJson([
        'success' => true,
        'bootstrap' => $bootstrap,
        'settings' => [
            'gapgpt_api_key' => (string)($config['gapgpt_api_key'] ?? ''),
            'gapgpt_base_url' => (string)($config['gapgpt_base_url'] ?? 'https://api.gapgpt.app/v1'),
            'default_model' => (string)($config['default_model'] ?? 'gapgpt-qwen-3.6'),
            'core_api_key' => (string)($config['core_api_key'] ?? ''),
            'require_core_auth' => !empty($config['require_core_auth']),
            'default_temperature' => (float)($config['default_temperature'] ?? 0.7),
            'default_max_tokens' => (int)($config['default_max_tokens'] ?? 2048),
            'default_top_p' => (float)($config['default_top_p'] ?? 0.95),
            'max_relevant_chunks' => (int)($config['max_relevant_chunks'] ?? 3),
            'timeout' => (int)($config['timeout'] ?? 120),
            'history_enabled' => ($config['history_enabled'] ?? true) !== false,
            'default_system_prompt' => (string)($config['default_system_prompt'] ?? ''),
        ],
    ]);
}

if ($method === 'POST') {
    $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
    $partial = [];
    $map = [
        'gapgpt_api_key' => 'string',
        'gapgpt_base_url' => 'string',
        'default_model' => 'string',
        'core_api_key' => 'string',
        'default_system_prompt' => 'string',
        'require_core_auth' => 'bool',
        'history_enabled' => 'bool',
        'default_temperature' => 'float',
        'default_max_tokens' => 'int',
        'default_top_p' => 'float',
        'max_relevant_chunks' => 'int',
        'timeout' => 'int',
    ];
    foreach ($map as $key => $type) {
        if (!array_key_exists($key, $body)) {
            continue;
        }
        $v = $body[$key];
        if ($type === 'string') {
            $partial[$key] = trim((string)$v);
        } elseif ($type === 'bool') {
            $partial[$key] = filter_var($v, FILTER_VALIDATE_BOOLEAN);
        } elseif ($type === 'float') {
            $partial[$key] = (float)$v;
        } elseif ($type === 'int') {
            $partial[$key] = (int)$v;
        }
    }
    // اگر core خالی فرستاده شد و از قبل کلید بود، آن را پاک نکن مگر صریح
    if (isset($partial['core_api_key']) && $partial['core_api_key'] === '' && !$bootstrap) {
        unset($partial['core_api_key']);
    }
    if (isset($partial['gapgpt_api_key']) && $partial['gapgpt_api_key'] === '' && !empty($config['gapgpt_api_key'])) {
        // اجازه به‌روزرسانی خالی برای پاک کردن عمدی
    }
    $saved = saveRuntimeSettings($partial);
    $newConfig = loadConfig();
    sendJson([
        'success' => true,
        'message' => 'تنظیمات روی سرور ذخیره شد.',
        'bootstrap' => isBootstrapConfig($newConfig),
        'settings' => [
            'gapgpt_api_key' => (string)($newConfig['gapgpt_api_key'] ?? ''),
            'gapgpt_base_url' => (string)($newConfig['gapgpt_base_url'] ?? ''),
            'default_model' => (string)($newConfig['default_model'] ?? ''),
            'core_api_key' => (string)($newConfig['core_api_key'] ?? ''),
            'require_core_auth' => !empty($newConfig['require_core_auth']),
            'default_temperature' => (float)($newConfig['default_temperature'] ?? 0.7),
            'default_max_tokens' => (int)($newConfig['default_max_tokens'] ?? 2048),
            'history_enabled' => ($newConfig['history_enabled'] ?? true) !== false,
        ],
    ]);
}

sendJson(['error' => 'متد پشتیبانی نمی‌شود'], 405);
