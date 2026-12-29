<?php
/**
 * هسته API چت — مرحله‌بندی + دانش غنی + ذخیره تاریخچه
 * POST /chatbot/api/chat.php
 */
declare(strict_types=1);

@set_time_limit(55);
@ini_set('max_execution_time', '55');

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/GapGPTClient.php';
require_once __DIR__ . '/../includes/HistoryStore.php';
require_once __DIR__ . '/../includes/ProjectStore.php';

$config = loadConfig();
setCorsHeaders($config);
handleOptions();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendJson(['error' => 'فقط متد POST مجاز است.'], 405);
}

$auth = resolveAuth($config);
setKnowledgeContext($auth['project'] ?? null);
$clientKey = $auth['token'] ?: ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
simpleRateLimit($config, $clientKey);

$raw = file_get_contents('php://input');
$body = json_decode($raw, true);
if (!is_array($body)) {
    sendJson(['error' => 'بدنه درخواست باید JSON معتبر باشد.'], 400);
}

$stream = false;
$model = $body['model'] ?? $config['default_model'] ?? 'gapgpt-qwen-3.5';
if ($model === 'gapgpt-qwen-3.6' || $model === 'gapgpt-qwen-3.6-thinking') {
    $model = 'gapgpt-qwen-3.5';
}
$temperature = isset($body['temperature']) ? (float)$body['temperature'] : (float)$config['default_temperature'];
$maxTokens = isset($body['max_tokens']) ? (int)$body['max_tokens'] : (int)$config['default_max_tokens'];
$topP = isset($body['top_p']) ? (float)$body['top_p'] : (float)($config['default_top_p'] ?? 0.95);
$sessionId = $body['session_id'] ?? null;
$customPrompt = isset($body['system_prompt']) ? (string)$body['system_prompt'] : null;
$requestedStage = isset($body['stage']) ? preg_replace('/[^a-z0-9_\-]/i', '', (string)$body['stage']) : null;
$autoStage = !isset($body['auto_stage']) || !empty($body['auto_stage']);
$forbidGreeting = false;

$userMessageForSearch = '';
if (!empty($body['message'])) {
    $userMessageForSearch = trim((string)$body['message']);
} elseif (!empty($body['messages']) && is_array($body['messages'])) {
    for ($i = count($body['messages']) - 1; $i >= 0; $i--) {
        if (($body['messages'][$i]['role'] ?? '') === 'user') {
            $userMessageForSearch = (string)($body['messages'][$i]['content'] ?? '');
            break;
        }
    }
}

$stageId = $requestedStage;
if ($autoStage || !$stageId) {
    $histEarly = is_array($body['history'] ?? null) ? $body['history'] : [];
    $turnsEarly = (int)floor(count(array_filter($histEarly, fn($x) => in_array(($x['role'] ?? ''), ['user','assistant'], true))) / 2);
    $stageId = inferStageFromMessage($userMessageForSearch, $requestedStage, $turnsEarly);
}
if ($requestedStage && !$autoStage) {
    $stageId = $requestedStage;
}

$useKnowledge = $body['use_knowledge'] ?? true;
$built = [
    'prompt' => $customPrompt ?: ($config['default_system_prompt'] ?? ''),
    'used_chunks' => [],
    'chunk_count' => 0,
    'stage' => $stageId,
    'stage_title' => $stageId,
    'suggest_next' => [],
];
if ($useKnowledge) {
    $histForFlag = $body['history'] ?? [];
    if (!is_array($histForFlag)) { $histForFlag = []; }
    $priorMessages = 0;
    if (!empty($body['messages']) && is_array($body['messages'])) {
        foreach ($body['messages'] as $pm) {
            if (in_array(($pm['role'] ?? ''), ['user', 'assistant'], true)) {
                $priorMessages++;
            }
        }
    }
    // history یا چند پیام قبلی یا پیام غیر از سلام خالص => سلام ممنوع
    $forbidGreeting = count($histForFlag) > 0
        || $priorMessages > 1
        || !isPureGreetingMessage($userMessageForSearch);
    $histForPrompt = $histForFlag;
    if (!$histForPrompt && !empty($body['messages']) && is_array($body['messages'])) {
        foreach ($body['messages'] as $pm) {
            if (in_array(($pm['role'] ?? ''), ['user', 'assistant'], true)) {
                $histForPrompt[] = $pm;
            }
        }
    }
    $built = buildSystemPromptFromChunks($config, $userMessageForSearch, $customPrompt, $stageId, $forbidGreeting, $histForPrompt);
} else {
    $forbidGreeting = false;
}
$systemPrompt = $built['prompt'];

if (!empty($body['messages']) && is_array($body['messages'])) {
    $messages = $body['messages'];
    $hasSystem = false;
    foreach ($messages as $m) {
        if (($m['role'] ?? '') === 'system') {
            $hasSystem = true;
            break;
        }
    }
    if (!$hasSystem && $systemPrompt) {
        array_unshift($messages, ['role' => 'system', 'content' => $systemPrompt]);
    }
} else {
    $userMessage = trim((string)($body['message'] ?? ''));
    if ($userMessage === '') {
        sendJson(['error' => 'فیلد message یا messages الزامی است.'], 400);
    }
    $history = $body['history'] ?? [];
    if (!is_array($history)) {
        $history = [];
    }
    $maxHist = (int)($config['max_history_messages'] ?? 40);
    if (count($history) > $maxHist) {
        $history = array_slice($history, -$maxHist);
    }
    $messages = buildMessages($systemPrompt, $history, $userMessage);
}

foreach ($messages as $m) {
    if (!isset($m['role'], $m['content']) || !is_string($m['content'])) {
        sendJson(['error' => 'ساختار messages نامعتبر است.'], 400);
    }
}

$options = [
    'model' => $model,
    'temperature' => max(0, min(2, $temperature)),
    'max_tokens' => max(1, min(180, $maxTokens)),
    'top_p' => max(0, min(1, $topP)),
    'stream' => $stream,
];

logMessage($config, 'info', 'درخواست چت', [
    'session' => $sessionId,
    'stage' => $built['stage'],
    'chunks' => $built['used_chunks'],
]);

try {
    $client = new GapGPTClient(
        (string)$config['gapgpt_api_key'],
        'https://api.gapapi.com/v1',
        30
    );

    if ($stream) {
        header('Content-Type: text/event-stream; charset=utf-8');
        header('Cache-Control: no-cache');
        header('Connection: keep-alive');
        header('X-Accel-Buffering: no');
        header('X-Used-Chunks: ' . implode(',', $built['used_chunks']));
        header('X-Stage: ' . ($built['stage'] ?? ''));
        if (function_exists('apache_setenv')) {
            @apache_setenv('no-gzip', '1');
        }
        @ini_set('zlib.output_compression', '0');
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        $client->chat($messages, $options);
        exit;
    }

    $result = $client->chat($messages, $options);
    $reply = $result['choices'][0]['message']['content'] ?? '';
    $reply = stripRepeatedGreeting((string)$reply, !empty($forbidGreeting));
    $finishReason = $result['choices'][0]['finish_reason'] ?? null;
    $usage = $result['usage'] ?? null;

    $nextStage = $built['stage'];
    $inferred = inferStageFromMessage($userMessageForSearch, $built['stage']);
    if ($inferred !== $built['stage']) {
        $nextStage = $inferred;
    } elseif (!empty($built['suggest_next'][0])) {
        $nextStage = $built['suggest_next'][0];
    }

    $historyId = null;
    if (($config['history_enabled'] ?? true) !== false) {
        try {
            $store = makeHistoryStore($config);
            $historyId = $store->add([
                'session_id' => $sessionId,
                'user_message' => $userMessageForSearch,
                'assistant_reply' => $reply,
                'stage' => $built['stage'] ?? null,
                'stage_title' => $built['stage_title'] ?? null,
                'used_chunks' => $built['used_chunks'] ?? [],
                'model' => $result['model'] ?? $model,
                'prompt_tokens' => (int)($usage['prompt_tokens'] ?? 0),
                'completion_tokens' => (int)($usage['completion_tokens'] ?? 0),
                'total_tokens' => (int)($usage['total_tokens'] ?? 0),
                'ip' => $_SERVER['REMOTE_ADDR'] ?? null,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (Throwable $he) {
            logMessage($config, 'error', 'history save failed: ' . $he->getMessage());
        }
    }

    sendJson([
        'success' => true,
        'reply' => $reply,
        'model' => $result['model'] ?? $model,
        'usage' => $usage,
        'finish_reason' => $finishReason,
        'id' => $result['id'] ?? null,
        'history_id' => $historyId,
        'used_chunks' => $built['used_chunks'],
        'chunk_count' => $built['chunk_count'],
        'stage' => $built['stage'],
        'stage_title' => $built['stage_title'],
        'suggest_next' => $built['suggest_next'],
        'next_stage' => $nextStage,
        'project' => $auth['project']['slug'] ?? null,
        'knowledge_source' => (knowledgeDir() === (knowledgeRoots()['default'] ?? '')) ? 'default' : 'project',
    ]);
} catch (Throwable $e) {
    $code = $e->getCode() >= 400 && $e->getCode() < 600 ? (int)$e->getCode() : 500;
    logMessage($config, 'error', $e->getMessage(), ['session' => $sessionId]);
    sendJson(['success' => false, 'error' => $e->getMessage()], $code);
}
