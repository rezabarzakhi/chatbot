<?php
/**
 * تست مستقیم GapGPT از همین سرور: /chatbot/api/gap-test.php
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/GapGPTClient.php';

$config = loadConfig();
setCorsHeaders($config);
handleOptions();

$model = $_GET['model'] ?? ($config['default_model'] ?? 'gapgpt-qwen-3.5');
$t0 = microtime(true);
try {
    $client = new GapGPTClient((string)$config['gapgpt_api_key'], 'https://api.gapapi.com/v1', 25);
    $res = $client->chat([
        ['role' => 'user', 'content' => 'سلام فقط یک کلمه جواب بده'],
    ], [
        'model' => $model,
        'max_tokens' => 16,
        'temperature' => 0.2,
    ]);
    $ms = (int)((microtime(true) - $t0) * 1000);
    sendJson([
        'success' => true,
        'ms' => $ms,
        'model' => $res['model'] ?? $model,
        'reply' => $res['choices'][0]['message']['content'] ?? '',
        'base' => 'https://api.gapapi.com/v1',
    ]);
} catch (Throwable $e) {
    sendJson([
        'success' => false,
        'ms' => (int)((microtime(true) - $t0) * 1000),
        'error' => $e->getMessage(),
        'model' => $model,
    ], 500);
}
