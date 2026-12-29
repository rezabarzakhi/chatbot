<?php
/**
 * توابع کمکی هسته چت‌بات — چانک غنی + مرحله‌بندی فروش
 */

function loadConfig(): array
{
    $configFile = __DIR__ . '/../config/config.php';
    $sampleFile = __DIR__ . '/../config/config.sample.php';
    if (file_exists($configFile)) {
        $config = require $configFile;
    } elseif (file_exists($sampleFile)) {
        $config = require $sampleFile;
    } else {
        $config = [
            'gapgpt_api_key' => '',
            'gapgpt_base_url' => 'https://api.gapapi.com/v1',
            'default_model' => 'gapgpt-qwen-3.5',
            'core_api_key' => '',
            'require_core_auth' => true,
            'default_temperature' => 0.7,
            'default_max_tokens' => 2048,
            'default_top_p' => 0.95,
            'max_relevant_chunks' => 3,
            'cors_origins' => ['*'],
            'timeout' => 120,
            'history_enabled' => true,
            'log_enabled' => true,
        ];
    }
    if (!is_array($config)) {
        $config = [];
    }
    $runtime = __DIR__ . '/../data/runtime_settings.json';
    if (is_file($runtime)) {
        $over = json_decode((string)file_get_contents($runtime), true);
        if (is_array($over)) {
            $config = array_merge($config, $over);
        }
    }
    return $config;
}

function runtimeSettingsPath(): string
{
    return __DIR__ . '/../data/runtime_settings.json';
}

function saveRuntimeSettings(array $partial): array
{
    $path = runtimeSettingsPath();
    $dir = dirname($path);
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    $current = [];
    if (is_file($path)) {
        $current = json_decode((string)file_get_contents($path), true) ?: [];
    }
    $allowed = [
        'gapgpt_api_key', 'gapgpt_base_url', 'default_model', 'core_api_key',
        'require_core_auth', 'default_temperature', 'default_max_tokens', 'default_top_p',
        'max_relevant_chunks', 'timeout', 'history_enabled', 'default_system_prompt',
    ];
    foreach ($partial as $k => $v) {
        if (in_array($k, $allowed, true)) {
            $current[$k] = $v;
        }
    }
    file_put_contents($path, json_encode($current, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
    return $current;
}

/** آیا هنوز راه‌اندازی اولیه است؟ */
function isBootstrapConfig(array $config): bool
{
    $key = trim((string)($config['core_api_key'] ?? ''));
    return $key === '' || $key === 'CHANGE_ME_TO_A_STRONG_RANDOM_KEY';
}

function sendJson(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

function setCorsHeaders(array $config): void
{
    $origins = $config['cors_origins'] ?? ['*'];
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '*';
    if (in_array('*', $origins, true)) {
        header('Access-Control-Allow-Origin: *');
    } elseif (in_array($origin, $origins, true)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Vary: Origin');
    }
    header('Access-Control-Allow-Methods: GET, POST, PUT, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-API-Key');
    header('Access-Control-Max-Age: 86400');
}

function handleOptions(): void
{
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}

function getBearerToken(): ?string
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (preg_match('/Bearer\s+(\S+)/i', $header, $m)) {
        return $m[1];
    }
    return $_SERVER['HTTP_X_API_KEY'] ?? null;
}

function checkCoreAuth(array $config): void
{
    if (empty($config['require_core_auth'])) {
        return;
    }
    $token = getBearerToken();
    $expected = $config['core_api_key'] ?? '';
    if (!$token || !hash_equals((string)$expected, (string)$token)) {
        sendJson(['error' => 'احراز هویت نامعتبر. کلید API هسته را در هدر Authorization: Bearer یا X-API-Key ارسال کنید.'], 401);
    }
}

function simpleRateLimit(array $config, string $key): void
{
    $limit = (int)($config['rate_limit_per_minute'] ?? 60);
    if ($limit <= 0) {
        return;
    }
    $dir = sys_get_temp_dir() . '/chatbot_rl';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $file = $dir . '/' . md5($key) . '.json';
    $now = time();
    $data = ['count' => 0, 'start' => $now];
    if (file_exists($file)) {
        $raw = @file_get_contents($file);
        $data = json_decode($raw, true) ?: $data;
        if ($now - ($data['start'] ?? 0) >= 60) {
            $data = ['count' => 0, 'start' => $now];
        }
    }
    $data['count']++;
    @file_put_contents($file, json_encode($data), LOCK_EX);
    if ($data['count'] > $limit) {
        sendJson(['error' => 'محدودیت نرخ درخواست. لطفاً کمی صبر کنید.'], 429);
    }
}

function logMessage(array $config, string $level, string $message, array $context = []): void
{
    if (empty($config['log_enabled'])) {
        return;
    }
    $path = $config['log_path'] ?? (__DIR__ . '/../logs/chatbot.log');
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $line = sprintf("[%s] %s: %s %s\n", date('Y-m-d H:i:s'), strtoupper($level), $message, $context ? json_encode($context, JSON_UNESCAPED_UNICODE) : '');
    @file_put_contents($path, $line, FILE_APPEND | LOCK_EX);
}

/** @var array|null ریشه دانش فعال پروژه/پیش‌فرض */
$GLOBALS['CHATBOT_KNOWLEDGE_ROOTS'] = $GLOBALS['CHATBOT_KNOWLEDGE_ROOTS'] ?? null;
$GLOBALS['CHATBOT_ACTIVE_PROJECT'] = $GLOBALS['CHATBOT_ACTIVE_PROJECT'] ?? null;

function setKnowledgeContext(?array $project = null): void
{
    if (!function_exists('resolveKnowledgeRoots')) {
        require_once __DIR__ . '/ProjectStore.php';
    }
    $GLOBALS['CHATBOT_ACTIVE_PROJECT'] = $project;
    $GLOBALS['CHATBOT_KNOWLEDGE_ROOTS'] = resolveKnowledgeRoots($project);
}

function knowledgeRoots(): array
{
    if (empty($GLOBALS['CHATBOT_KNOWLEDGE_ROOTS'])) {
        setKnowledgeContext(null);
    }
    return $GLOBALS['CHATBOT_KNOWLEDGE_ROOTS'];
}

function knowledgeDir(): string
{
    // مسیر خواندن: اگر پروژه محتوا دارد همان، وگرنه default
    $roots = knowledgeRoots();
    $project = $roots['project'] ?? null;
    $default = $roots['default'];
    if ($project && function_exists('knowledgeHasContent') && knowledgeHasContent($project)) {
        return $project;
    }
    return $default;
}

/** مسیر نوشتن دانش — همیشه پوشه پروژه در صورت وجود context پروژه */
function knowledgeWriteDir(): string
{
    $roots = knowledgeRoots();
    $project = $roots['project'] ?? null;
    if ($project) {
        if (!is_dir($project . '/chunks')) {
            @mkdir($project . '/chunks', 0755, true);
        }
        return $project;
    }
    return $roots['default'];
}

function chunksDir(): string
{
    return knowledgeDir() . '/chunks';
}

function chunksWriteDir(): string
{
    return knowledgeWriteDir() . '/chunks';
}

function stagesPath(): string
{
    // stages: if project has non-empty stages use it, else default
    $roots = knowledgeRoots();
    $project = $roots['project'] ?? null;
    $default = $roots['default'] . '/stages.json';
    if ($project) {
        $p = $project . '/stages.json';
        if (is_file($p)) {
            $st = json_decode((string)file_get_contents($p), true);
            if (is_array($st) && count($st) > 0) {
                return $p;
            }
        }
    }
    if (is_file($default)) {
        return $default;
    }
    return __DIR__ . '/../knowledge/stages.json';
}

function scriptPath(): string
{
    $roots = knowledgeRoots();
    $project = $roots['project'] ?? null;
    $default = $roots['default'] . '/script.md';
    if ($project) {
        $p = $project . '/script.md';
        if (is_file($p) && trim((string)file_get_contents($p)) !== '') {
            return $p;
        }
    }
    if (is_file($default)) {
        return $default;
    }
    return __DIR__ . '/../knowledge/script.md';
}

function str_lower(string $s): string {
    return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
}
function str_len(string $s): int {
    return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
}
function str_pos(string $haystack, string $needle) {
    if ($needle === '') return false;
    return function_exists('mb_strpos') ? mb_strpos($haystack, $needle, 0, 'UTF-8') : strpos($haystack, $needle);
}

function parseChunkFile(string $path): ?array
{
    if (!is_file($path) || !is_readable($path)) return null;
    $raw = file_get_contents($path);
    if ($raw === false) return null;
    $lines = preg_split("/\r\n|\n|\r/", $raw);
    $meta = ['title'=>'','keywords'=>[],'type'=>'general','priority'=>'normal','when'=>'','dont'=>''];
    $bodyLines = [];
    $headerDone = false;
    foreach ($lines as $line) {
        if (!$headerDone && preg_match('/^#\s*(TITLE|KEYWORDS|TYPE|PRIORITY|WHEN|DONT):\s*(.*)$/iu', $line, $m)) {
            $key = strtoupper($m[1]);
            $val = trim($m[2]);
            if ($key === 'TITLE') $meta['title'] = $val;
            elseif ($key === 'KEYWORDS') $meta['keywords'] = array_values(array_filter(array_map('trim', preg_split('/[,،]/u', $val))));
            elseif ($key === 'TYPE') $meta['type'] = str_lower($val) ?: 'general';
            elseif ($key === 'PRIORITY') {
                $p = str_lower($val);
                $meta['priority'] = in_array($p, ['high','normal','low'], true) ? $p : 'normal';
            } elseif ($key === 'WHEN') $meta['when'] = $val;
            elseif ($key === 'DONT') $meta['dont'] = $val;
            continue;
        }
        $headerDone = true;
        $bodyLines[] = $line;
    }
    $id = basename($path, '.md');
    if ($meta['title'] === '') $meta['title'] = $id;
    return [
        'id' => $id, 'file' => basename($path), 'title' => $meta['title'], 'keywords' => $meta['keywords'],
        'type' => $meta['type'], 'priority' => $meta['priority'], 'when' => $meta['when'], 'dont' => $meta['dont'],
        'content' => trim(implode("\n", $bodyLines)), 'path' => $path,
    ];
}

function chunkToMarkdown(array $c): string
{
    $kw = is_array($c['keywords'] ?? null) ? implode(', ', $c['keywords']) : (string)($c['keywords'] ?? '');
    $md = '# TITLE: ' . trim((string)($c['title'] ?? '')) . "\n";
    $md .= '# KEYWORDS: ' . $kw . "\n";
    $md .= '# TYPE: ' . trim((string)($c['type'] ?? 'general')) . "\n";
    $md .= '# PRIORITY: ' . trim((string)($c['priority'] ?? 'normal')) . "\n";
    $md .= '# WHEN: ' . trim((string)($c['when'] ?? '')) . "\n";
    $md .= '# DONT: ' . trim((string)($c['dont'] ?? '')) . "\n\n";
    $md .= (string)($c['content'] ?? '');
    return $md;
}

function listChunks(): array
{
    $dir = chunksDir();
    if (!is_dir($dir)) return [];
    $files = glob($dir . '/*.md') ?: [];
    sort($files, SORT_NATURAL);
    $chunks = [];
    foreach ($files as $f) {
        $c = parseChunkFile($f);
        if ($c) $chunks[] = $c;
    }
    return $chunks;
}

function priorityWeight(string $p): int
{
    return match ($p) { 'high' => 5, 'low' => 0, default => 2 };
}

function searchRelevantChunks(string $query, int $max = 3, array $allowedTypes = []): array
{
    $query = str_lower(trim($query));
    $tokens = preg_split('/\s+/u', preg_replace('/\s+/u', ' ', $query) ?? '') ?: [];
    $tokens = array_values(array_filter($tokens, fn($t) => str_len($t) >= 2));
    $chunks = listChunks();
    $scored = [];
    foreach ($chunks as $chunk) {
        $typePenalty = false;
        if ($allowedTypes && !in_array('*', $allowedTypes, true) && !in_array($chunk['type'], $allowedTypes, true)) {
            $typePenalty = true;
        }
        $score = priorityWeight($chunk['priority']);
        $titleLower = str_lower($chunk['title']);
        $kwLower = array_map(fn($k) => str_lower($k), $chunk['keywords']);
        $whenLower = str_lower($chunk['when']);
        $blob = $titleLower . ' ' . implode(' ', $kwLower) . ' ' . $whenLower;
        if ($query !== '' && str_pos($blob, $query) !== false) $score += 12;
        foreach ($tokens as $tok) {
            if (str_pos($titleLower, $tok) !== false) $score += 5;
            if (str_pos($whenLower, $tok) !== false) $score += 4;
            foreach ($kwLower as $kw) {
                if ($kw === $tok) $score += 6;
                elseif (str_pos($kw, $tok) !== false || str_pos($tok, $kw) !== false) $score += 2;
            }
        }
        if ($typePenalty) $score = (int)floor($score * 0.35);
        if ($score > 2) $scored[] = ['score' => $score, 'chunk' => $chunk];
    }
    usort($scored, fn($a, $b) => $b['score'] <=> $a['score']);
    $scored = array_slice($scored, 0, max(1, $max));
    return array_map(fn($x) => $x['chunk'], $scored);
}

function loadScript(): string
{
    $path = function_exists('scriptPath') ? scriptPath() : (knowledgeDir() . '/script.md');
    if (!is_file($path)) {
        return '';
    }
    $c = file_get_contents($path);
    return is_string($c) ? trim($c) : '';
}

function defaultStages(): array
{
    $path = __DIR__ . '/../knowledge/default/stages.json';
    if (is_file($path)) {
        $data = json_decode((string)file_get_contents($path), true);
        if (is_array($data) && $data) {
            return $data;
        }
    }
    return [
        ['id'=>'attention','title'=>'جلب توجه','order'=>1,'goal'=>'باز کردن گفتگو','instructions'=>'سلام انسانی و یک سؤال باز.','allowed_chunk_types'=>['intro','general'],'suggest_next'=>['interest']],
        ['id'=>'interest','title'=>'علاقه','order'=>2,'goal'=>'کشف نیاز','instructions'=>'نیاز را بفهم و مرتبط کن.','allowed_chunk_types'=>['audience','benefits','general'],'suggest_next'=>['desire']],
        ['id'=>'desire','title'=>'تمایل','order'=>3,'goal'=>'ساخت خواست','instructions'=>'مزیت را به نیاز وصل کن.','allowed_chunk_types'=>['benefits','features','comparison'],'suggest_next'=>['action']],
        ['id'=>'action','title'=>'اقدام','order'=>4,'goal'=>'CTA مشخص','instructions'=>'یک قدم بعدی بده.','allowed_chunk_types'=>['cta','contact'],'suggest_next'=>['action']],
        ['id'=>'objection','title'=>'اعتراض','order'=>5,'goal'=>'رفع تردید','instructions'=>'تأیید، پاسخ، قدم کوچک.','allowed_chunk_types'=>['objection','support'],'suggest_next'=>['action']],
    ];
}

function loadStages(): array
{
    $path = stagesPath();
    if (!is_file($path)) {
        $stages = defaultStages();
        @file_put_contents($path, json_encode($stages, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        return $stages;
    }
    $data = json_decode(file_get_contents($path) ?: '[]', true);
    if (!is_array($data) || !$data) return defaultStages();
    usort($data, fn($a, $b) => ((int)($a['order'] ?? 0)) <=> ((int)($b['order'] ?? 0)));
    return $data;
}

function saveStages(array $stages): bool
{
    usort($stages, fn($a, $b) => ((int)($a['order'] ?? 0)) <=> ((int)($b['order'] ?? 0)));
    return file_put_contents(stagesPath(), json_encode(array_values($stages), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX) !== false;
}

function findStage(string $id): ?array
{
    foreach (loadStages() as $s) {
        if (($s['id'] ?? '') === $id) return $s;
    }
    return null;
}

function inferStageFromMessage(string $message, ?string $currentStage = null, int $historyTurns = 0): string
{
    $m = str_lower(trim($message));
    $greetings = ['سلام', 'درود', 'صبح بخیر', 'ظهر بخیر', 'عصر بخیر', 'شب بخیر', 'خوبی', 'خوبید', 'چطوری', 'چطورید', 'خسته نباشید', 'وقت بخیر', 'hello', 'hi', 'salam'];
    $isShort = (function_exists('mb_strlen') ? mb_strlen($m) : strlen($m)) <= 40;
    if ($isShort) {
        $tmp = $m;
        foreach ($greetings as $g) {
            $tmp = str_replace($g, ' ', $tmp);
        }
        $tmp = trim(preg_replace('/[\s\!\?\.\،\,]+/u', '', $tmp) ?? '');
        if ($tmp === '' || (function_exists('mb_strlen') ? mb_strlen($tmp) : strlen($tmp)) <= 2) {
            return 'attention';
        }
    }

    // فقط قصد خرید/اقدام خیلی صریح → action (تماس/شماره به‌تنهایی action نیست)
    $strongAction = ['میخوام بخرم', 'می‌خوام بخرم', 'خرید کنم', 'سفارش', 'ثبت نام', 'ثبت‌نام', 'همین الان میخرم', 'آماده خرید'];
    foreach ($strongAction as $w) {
        if (str_pos($m, $w) !== false) {
            return 'action';
        }
    }

    $objection = ['گران', 'بعدا', 'فکر', 'می‌ترسم', 'نمی‌خوام', 'شک', 'ریسک'];
    foreach ($objection as $w) {
        if (str_pos($m, $w) !== false) {
            return 'objection';
        }
    }

    // اوایل گفتگو: بیشتر interest/desire نه action
    if ($historyTurns < 2) {
        if (str_pos($m, 'قیمت') !== false || str_pos($m, 'نرخ') !== false || str_pos($m, 'شمش') !== false) {
            return $historyTurns === 0 ? 'interest' : 'desire';
        }
        if (str_pos($m, 'نیاز') !== false || str_pos($m, 'میخوام') !== false || str_pos($m, 'می‌خوام') !== false || str_pos($m, 'سرمایه') !== false) {
            return 'interest';
        }
        if ($currentStage && findStage($currentStage)) {
            return $currentStage;
        }
        return 'interest';
    }

    if (str_pos($m, 'قیمت') !== false || str_pos($m, 'مزیت') !== false || str_pos($m, 'مقایسه') !== false) {
        return 'desire';
    }
    if (str_pos($m, 'نیاز') !== false || str_pos($m, 'بودجه') !== false) {
        return 'interest';
    }

    // پیشرفت آرام مرحله‌ای
    $order = ['attention' => 1, 'interest' => 2, 'desire' => 3, 'action' => 4, 'objection' => 3];
    if ($currentStage && isset($order[$currentStage])) {
        // بعد از چند پیام اگر هنوز attention است برو interest
        if ($currentStage === 'attention' && $historyTurns >= 1) {
            return 'interest';
        }
        if ($currentStage === 'interest' && $historyTurns >= 2) {
            return 'desire';
        }
        if ($currentStage === 'desire' && $historyTurns >= 4) {
            return 'action';
        }
        return $currentStage;
    }
    if ($historyTurns >= 4) {
        return 'desire';
    }
    return 'interest';
}

function historyContainsContact(array $history): bool
{
    $phoneRe = '/0\d{2,3}[-\s]?\d{6,8}|09\d{9}/u';
    foreach ($history as $msg) {
        if (($msg['role'] ?? '') !== 'assistant') {
            continue;
        }
        $c = (string)($msg['content'] ?? '');
        if (preg_match($phoneRe, $c)) {
            return true;
        }
        if (str_pos(str_lower($c), 'مفتح') !== false || str_pos(str_lower($c), 'میلاد نور') !== false) {
            return true;
        }
    }
    return false;
}


/**
 * قیمت لحظه‌ای جهانی طلا و نقره (USD per troy ounce)
 */
function persianDigitsToEnglish(string $s): string
{
    $fa = ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹','٠','١','٢','٣','٤','٥','٦','٧','٨','٩'];
    $en = ['0','1','2','3','4','5','6','7','8','9','0','1','2','3','4','5','6','7','8','9'];
    return str_replace($fa, $en, $s);
}

function httpGetBody(string $url, int $timeout = 12): ?string
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0.0.0 Safari/537.36',
            CURLOPT_HTTPHEADER => [
                'Accept: text/html,application/xhtml+xml,application/json;q=0.9,*/*;q=0.8',
                'Accept-Language: fa-IR,fa;q=0.9,en-US;q=0.8,en;q=0.7',
                'Cache-Control: no-cache',
            ],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_ENCODING => '',
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($body && $code >= 200 && $code < 400 && strlen($body) > 200) {
            return $body;
        }
    }
    $ctx = stream_context_create([
        'http' => [
            'timeout' => $timeout,
            'header' => "Accept: text/html\r\nUser-Agent: Mozilla/5.0\r\nAccept-Language: fa-IR,fa;q=0.9\r\n",
        ],
    ]);
    $body = @file_get_contents($url, false, $ctx);
    if ($body && strlen($body) > 200) {
        return $body;
    }
    return null;
}

function parseTomanNumber(string $raw): ?int
{
    $raw = persianDigitsToEnglish($raw);
    $raw = str_replace(['٬', '،', ',', ' '], '', $raw);
    $raw = preg_replace('/[^\d]/', '', $raw) ?? '';
    if ($raw === '' || strlen($raw) < 3) {
        return null;
    }
    $n = (int)$raw;
    if ($n < 20000 || $n > 20000000) {
        return null;
    }
    return $n;
}

function fetchNoghraSilverPrices(): ?array
{
    $cacheFile = sys_get_temp_dir() . '/chatbot_noghra_silver.json';
    if (is_file($cacheFile)) {
        $cached = json_decode((string)file_get_contents($cacheFile), true);
        if (is_array($cached) && ($cached['ts'] ?? 0) > time() - 60) {
            if (!empty($cached['silver_999_toman']) || !empty($cached['silver_995_toman'])) {
                return $cached;
            }
        }
    }

    $html = httpGetBody('https://noghra.com/silver-price/', 15);
    if (!$html) {
        return null;
    }

    $text = persianDigitsToEnglish($html);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $plain = strip_tags($text);
    $plain = preg_replace('/\s+/u', ' ', $plain) ?? $plain;

    $p999 = null;
    $p995 = null;

    $patterns999 = [
        '/قیمت\s*نقره\s*999(?:\.9)?\s*[:：]?\s*([0-9][0-9\.,،٬\s]{2,20})/u',
        '/999\.9\s*[:：]\s*([0-9][0-9\.,،٬\s]{2,20})\s*تومان/u',
        '/نقره\s*999(?:\.9)?[^0-9]{0,40}([0-9][0-9\.,،٬\s]{2,20})/u',
        '/999(?:\.9)?[^0-9]{0,15}([0-9]{1,3}(?:[,\.][0-9]{3}){1,2})/u',
    ];
    $patterns995 = [
        '/گرم\s*نقره\s*ایرانی\s*995\s*[:：]?\s*([0-9][0-9\.,،٬\s]{2,20})/u',
        '/نقره\s*ایرانی\s*995\s*[:：]?\s*([0-9][0-9\.,،٬\s]{2,20})/u',
        '/995\s*[:：]\s*([0-9][0-9\.,،٬\s]{2,20})\s*تومان/u',
        '/ایرانی\s*995[^0-9]{0,20}([0-9]{1,3}(?:[,\.][0-9]{3}){1,2})/u',
    ];

    foreach ($patterns999 as $p) {
        if (preg_match($p, $plain, $m)) {
            $n = parseTomanNumber($m[1]);
            if ($n) { $p999 = $n; break; }
        }
    }
    foreach ($patterns995 as $p) {
        if (preg_match($p, $plain, $m)) {
            $n = parseTomanNumber($m[1]);
            if ($n) { $p995 = $n; break; }
        }
    }

    if (!$p999 && !$p995) {
        return null;
    }

    $out = [
        'ts' => time(),
        'source' => 'https://noghra.com/silver-price/',
        'silver_999_toman' => $p999,
        'silver_995_toman' => $p995,
        'silver_toman_per_gram' => $p999 ?: $p995,
        'reliable' => true,
    ];
    @file_put_contents($cacheFile, json_encode($out, JSON_UNESCAPED_UNICODE));
    return $out;
}

function fetchSilverFallbackToman(): ?array
{
    $xag = null;
    $usdToman = null;
    $rawS = httpGetBody('https://latest.currency-api.pages.dev/v1/currencies/xag.json', 8);
    if ($rawS) {
        $j = json_decode($rawS, true);
        if (!empty($j['xag']['usd'])) {
            $xag = (float)$j['xag']['usd'];
        }
    }
    $rawUsd = httpGetBody('https://latest.currency-api.pages.dev/v1/currencies/usd.json', 8);
    if ($rawUsd) {
        $j = json_decode($rawUsd, true);
        if (!empty($j['usd']['irt'])) {
            $usdToman = (float)$j['usd']['irt'];
        } elseif (!empty($j['usd']['irr'])) {
            $usdToman = ((float)$j['usd']['irr']) / 10.0;
        }
    }
    if (!$xag || !$usdToman || $usdToman < 1000) {
        return null;
    }
    $perGram = (int)round(($xag * $usdToman) / 31.1034768);
    if ($perGram < 20000 || $perGram > 20000000) {
        return null;
    }
    return [
        'ts' => time(),
        'source' => 'fallback-global-estimate',
        'silver_999_toman' => $perGram,
        'silver_995_toman' => (int)round($perGram * 0.995 / 0.999),
        'silver_toman_per_gram' => $perGram,
        'reliable' => false,
        'silver_usd' => $xag,
        'usd_toman' => (int)round($usdToman),
    ];
}

function fetchLiveMetalPrices(): ?array
{
    $cacheFile = sys_get_temp_dir() . '/chatbot_metals_cache.json';
    if (is_file($cacheFile)) {
        $cached = json_decode((string)file_get_contents($cacheFile), true);
        if (is_array($cached) && ($cached['ts'] ?? 0) > time() - 60) {
            if (!empty($cached['silver_999_toman']) || !empty($cached['silver_995_toman'])) {
                return $cached;
            }
        }
    }

    $out = fetchNoghraSilverPrices();
    if (!$out) {
        $out = fetchSilverFallbackToman();
    }
    if (!$out) {
        return null;
    }

    @file_put_contents($cacheFile, json_encode($out, JSON_UNESCAPED_UNICODE));
    return $out;
}

function formatMetalPricesForPrompt(?array $prices): string
{
    return "سیاست قیمت و فروش:\n"
        . "- عدد دقیق قیمت را از خودت نساز.\n"
        . "- هرگز نگو نمی‌توانم قیمت بدهم یا اینجا قیمت نمی‌دهم.\n"
        . "- بگو نرخ لحظه‌ای را در تماس هماهنگ می‌کنیم و مسیر خرید شمش ساده است.\n"
        . "- مشتری را به خرید شمش نقره تشویق کن.\n"
        . "- شماره را فقط اگر هنوز در این گفتگو داده نشده یک‌بار بگو (پیش‌فرض مشهد [PHONE] و [PHONE]).";
}



function niksaDefaultContactBlock(): string
{
    return "اطلاعات تماس رسمی نیکسا (دقیق — تغییر نده):\n"
        . "پیش‌فرض اگر شهر مشخص نبود: شعبه مشهد\n"
        . "مشهد: [PHONE] – [PHONE] | نبش شهید مفتح 33؛ مجتمع پارک بازار؛ طبقه D بازار طلا و جواهر؛ پلاک D749\n"
        . "تهران: [PHONE] – [PHONE] | شهرک غرب؛ بازار بزرگ میلاد نور؛ طبقه 3؛ واحد 2\n"
        . "ارسال سراسر کشور / بابل: [PHONE] | بابل چهار راه شهدا؛ بازار بزرگ فرحزاد؛ طبقه همکف\n"
        . "شعبه مرکزی بنکداری (عمده / فاکتور +1 میلیارد): [PHONE] | خیابان امام خمینی؛ بازار بین‌المللی طلا و نقره مرمر؛ طبقه همکف؛ پلاک 16.1\n"
        . "ساعت کاری شعب: 11 تا 20";
}

function messageNeedsMetalPrice(string $message): bool
{
    $m = str_lower($message);
    foreach (['قیمت', 'نرخ', 'انس', 'اونس', 'دلار', 'چند', 'گرم', 'جهانی', 'طلا', 'نقره', 'تومان', 'تومن', 'چنده', 'چند است', 'برند', 'کرمی', 'آرسس', 'شمش', 'مظنه', 'بهای'] as $w) {
        if (str_pos($m, $w) !== false) {
            return true;
        }
    }
    return false;
}


function isPureGreetingMessage(string $message): bool
{
    $m = str_lower(trim($message));
    if ($m === '') {
        return false;
    }
    $len = function_exists('mb_strlen') ? mb_strlen($m) : strlen($m);
    if ($len > 40) {
        return false;
    }
    $greetings = ['سلام', 'درود', 'صبح بخیر', 'ظهر بخیر', 'عصر بخیر', 'شب بخیر', 'خوبی', 'خوبید', 'چطوری', 'چطورید', 'خسته نباشید', 'وقت بخیر', 'hello', 'hi', 'salam'];
    $tmp = $m;
    foreach ($greetings as $g) {
        $tmp = str_replace($g, ' ', $tmp);
    }
    $tmp = trim(preg_replace('/[\s\!\?\.\،\,]+/u', '', $tmp) ?? '');
    return $tmp === '' || (function_exists('mb_strlen') ? mb_strlen($tmp) : strlen($tmp)) <= 2;
}

function messageNeedsContactInfo(string $message): bool
{
    $m = str_lower($message);
    foreach (['شعبه', 'تلفن', 'شماره', 'آدرس', 'کجا', 'مراجعه', 'تهران', 'مشهد', 'بابل', 'ساعت کاری', 'تماس', 'بنکداری', 'نمایندگی', 'بیا', 'حضوری', 'لوکیشن', 'آدرس‌تون', 'شماره‌تون', 'چطور برسم', 'راه ارتباطی'] as $w) {
        if (str_pos($m, $w) !== false) {
            return true;
        }
    }
    return false;
}

function stripRepeatedGreeting(string $text, bool $forbidGreeting): string
{
    $text = trim($text);
    if ($text === '' || !$forbidGreeting) {
        return $text;
    }
    $patterns = [
        '/^(سلام|درود|وقت بخیر|صبح بخیر|ظهر بخیر|عصر بخیر|شب بخیر)([!.،,\s]+)/u',
        '/^(سلام\s*و\s*عرض\s*ادب)[!.،,\s]*/u',
        '/^(سلام\s*دوست\s*عزیز)[!.،,\s]*/u',
        '/^(عرض\s*سلام)[!.،,\s]*/u',
    ];
    for ($i = 0; $i < 3; $i++) {
        $before = $text;
        foreach ($patterns as $p) {
            $text = preg_replace($p, '', $text, 1) ?? $text;
        }
        $text = trim($text);
        if ($text === $before) {
            break;
        }
    }
    $text = preg_replace('/^من\s+کارشناس\s+فروش\s+.*?نیکسا\s*(هستم|ام)[!.،,\s]*/u', '', $text) ?? $text;
    return trim($text);
}

function buildSystemPromptFromChunks(array $config, string $userMessage, ?string $customPrompt = null, ?string $stageId = null, bool $conversationStarted = false, array $history = []): array
{
    $maxChunks = (int)($config['max_relevant_chunks'] ?? 3);
    $historyTurns = 0;
    foreach ($history as $hm) {
        if (in_array(($hm['role'] ?? ''), ['user', 'assistant'], true)) { $historyTurns++; }
    }
    $historyTurns = (int)floor($historyTurns / 2);
    $contactAlreadyGiven = historyContainsContact($history);
    $stageId = $stageId ?: inferStageFromMessage($userMessage, null, $historyTurns);
    $stage = findStage($stageId) ?: findStage('welcome') ?: defaultStages()[0];
    $stageId = $stage['id'] ?? 'welcome';
    $allowed = $stage['allowed_chunk_types'] ?? ['*'];
    if (!$allowed) $allowed = ['*'];
    $relevant = searchRelevantChunks($userMessage, $maxChunks, $allowed);
    if (!$relevant) $relevant = searchRelevantChunks($userMessage, $maxChunks, ['*']);
    $script = loadScript();
    $parts = [];
    $parts[] = 'تو فروشنده واقعی نیکسا هستی. خودمونی و طبیعی حرف بزن، مثل آدم، نه ربات و نه اداری. دانش رو رعایت کن و از خودت چیز درنیار.';
    $parts[] = "قوانین سخت خروجی:\n"
        . "- جواب کوتاه و خودمونی باشه؛ مثل چت واتساپ با مشتری، نه نامه اداری.\n"
        . "- بدون ایموجی، بدون ستاره، بدون مارکاپ.\n"
        . "- فقط اگه اول گفتگو و فقط سلام بود یک سلام کوتاه بده؛ بعدش دیگه سلام نکن.\n"
        . "- شماره و آدرس توی کل این چت حداکثر یک‌بار. اگه قبلاً دادی دوباره ننویس.\n"
        . "- نگو نمی‌تونم قیمت بدم. بگو نرخ رو تو تماس هماهنگ می‌کنیم و بکش سمت خرید شمش.\n"
        . "- مسیر فروش رو جلو ببر: اول نیاز رو بفهم، بعد فایده شمش رو بگو، بعد یه قدم بعدی مشخص.\n"
        . "- هر جواب یه کم گفتگو رو جلو ببر؛ فقط جواب خشک نده. اگه جا داره یک سؤال کوتاه بپرس.\n"
        . "- اگه از سود پرسید: سال گذشته نقره با دلار خیلی رشد داشته (تو بازه‌های خوب بیش از حدود ۲ برابر)، برای حدود ۹ ماه احتمالاً بالای ۳۰٪؛ امسال دقیق نمی‌شه گفت ولی احتمال سودش بالاست.\n"
        . "- نگو سود نداره یا ممکنه ضرر کنی. فقط نقره و طلا؛ چیز دیگه پیشنهاد نده.\n"
        . "- رسمی حرف نزن؛ محاوره‌ای و طبیعی باش.\n". "- پیشنهاد اصلی عیار نقره 999.9 (چهار نه) است.\n". "- اگر برند نادر/نادیر یا شمش نامعتبر آمد: بگو مگه خبر نداری نادر چه اتفاقی براش افتاده؟ قاچاق و مشکل برای سرمایه‌گذارها؛ بعد بکش سمت شمش معتبر مثل آرسس که وارد بورس شده.";

    if ($conversationStarted) {
        $parts[] = 'وضعیت: ادامه گفتگو. شروع با سلام/درود/وقت بخیر/معرفی مطلقاً ممنوع. مستقیم سر اصل مطلب برو.';
    } else {
        $parts[] = 'وضعیت: پیام اول ممکن است باشد. فقط اگر کاربر فقط سلام کرده یک سلام کوتاه بده؛ اگر سؤال واقعی است مستقیم جواب بده و سلام اضافه نکن.';
    }
    if (!empty($contactAlreadyGiven)) {
        $parts[] = 'شماره/آدرس قبلاً تو این چت گفته شده؛ دوباره ننویس.';
    }
    if ($historyTurns <= 1) {
        $parts[] = 'مرحله الان: نیاز مشتری رو با یک سؤال کوتاه خودمونی روشن کن و بکش سمت شمش نقره.';
    } elseif ($historyTurns <= 3) {
        $parts[] = 'مرحله الان: فایده شمش و چرا نیکسا رو کوتاه بگو، مشتری رو گرم کن برای خرید.';
    } else {
        $parts[] = 'مرحله الان: اگه آماده‌ست یک قدم بعدی بده (هماهنگی خرید/تماس) بدون تکرار شماره اگه قبلاً دادی.';
    }
    if ($historyTurns < 2 && ($stageId === 'action')) {
        $stageId = 'interest';
        $stage = findStage('interest') ?: $stage;
    }

    if ($script !== '') $parts[] = "========== قوانین کلی اسکریپت ==========\n" . $script;
    $stageBlock = "مرحله فعلی: {$stage['id']} — {$stage['title']}\nهدف: " . ($stage['goal'] ?? '') . "\nدستورالعمل:\n" . ($stage['instructions'] ?? '');
    if (!empty($stage['suggest_next'])) $stageBlock .= "\nمراحل بعدی پیشنهادی: " . implode(', ', (array)$stage['suggest_next']);
    $parts[] = "========== مرحله مکالمه ==========\n" . $stageBlock;

    if (messageNeedsMetalPrice($userMessage)) {
        $parts[] = "========== سیاست قیمت ==========
" . formatMetalPricesForPrompt(null);
    }
    if (function_exists('messageNeedsContactInfo') && messageNeedsContactInfo($userMessage)) {
        $parts[] = "========== الزام تماس ==========
" . niksaDefaultContactBlock() . "
شماره و آدرس را مستقیم بده. اگر شهر مشخص نیست پیش‌فرض مشهد. اجازه نگیر.";
    }
    $usedIds = [];
    $dontRules = [];
    if ($relevant) {
        $kb = [];
        foreach ($relevant as $c) {
            $usedIds[] = $c['id'];
            $block = "--- [{$c['title']}] (type: {$c['type']}) ---\n" . $c['content'];
            if ($c['dont'] !== '') { $block .= "\n[ممنوع]: " . $c['dont']; $dontRules[] = $c['dont']; }
            $kb[] = $block;
        }
        $parts[] = "========== دانش مرتبط ==========\n" . implode("\n\n", $kb);
    } else {
        $parts[] = "========== دانش مرتبط ==========\nچانک مرتبط یافت نشد. صادقانه بگو و به کشف نیاز برگرد.";
    }
    if ($dontRules) $parts[] = "========== ممنوع ==========\n- " . implode("\n- ", array_unique($dontRules));
    if ($customPrompt !== null && trim($customPrompt) !== '') $parts[] = "========== دستور اضافی ==========\n" . trim($customPrompt);
    return [
        'prompt' => implode("\n\n", $parts),
        'used_chunks' => $usedIds,
        'chunk_count' => count($relevant),
        'stage' => $stageId,
        'stage_title' => $stage['title'] ?? $stageId,
        'suggest_next' => $stage['suggest_next'] ?? [],
    ];
}

function buildMessages(?string $systemPrompt, array $history, string $userMessage): array
{
    $messages = [];
    if ($systemPrompt && trim($systemPrompt) !== '') $messages[] = ['role'=>'system','content'=>trim($systemPrompt)];
    foreach ($history as $msg) {
        if (!isset($msg['role'], $msg['content'])) continue;
        if (!in_array($msg['role'], ['user','assistant','system'], true)) continue;
        $messages[] = ['role'=>$msg['role'],'content'=>(string)$msg['content']];
    }
    $messages[] = ['role'=>'user','content'=>$userMessage];
    return $messages;
}
