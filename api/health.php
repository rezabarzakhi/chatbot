<?php
/**
 * بررسی سلامت هسته
 * GET /chatbot/api/health.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/helpers.php';

$config = loadConfig();
setCorsHeaders($config);
handleOptions();

$hasKey = !empty($config['gapgpt_api_key']) && $config['gapgpt_api_key'] !== 'sk-YOUR_GAPGPT_API_KEY_HERE';

sendJson([
    'status' => 'ok',
    'service' => 'GapGPT Chatbot Core',
    'model' => $config['default_model'] ?? 'gapgpt-qwen-3.6',
    'api_configured' => $hasKey,
    'time' => date('c'),
    'php_version' => PHP_VERSION,
]);
