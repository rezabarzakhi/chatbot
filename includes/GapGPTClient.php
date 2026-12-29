<?php
/**
 * کلاینت GapGPT سازگار با OpenAI
 * نکته عملی این سرور: POST به api.gapgpt.app روی chat hang می‌شود.
 * api.gapapi.com کار می‌کند. همچنین PHP curl با Expect: 100-continue روی CF گیر می‌کند.
 */

class GapGPTClient
{
    private string $apiKey;
    private string $baseUrl;
    private int $timeout;

    public function __construct(string $apiKey, string $baseUrl = 'https://api.gapapi.com/v1', int $timeout = 40)
    {
        $this->apiKey = trim($apiKey);
        $this->baseUrl = $this->normalizeBase($baseUrl);
        $this->timeout = max(8, min(50, $timeout));
    }

    private function normalizeBase(string $baseUrl): string
    {
        $baseUrl = rtrim(trim($baseUrl), '/');
        if ($baseUrl === '' || stripos($baseUrl, 'gapgpt.app') !== false) {
            return 'https://api.gapapi.com/v1';
        }
        return $baseUrl;
    }

    public function chat(array $messages, array $options = [])
    {
        $payload = [
            'model' => $options['model'] ?? 'gapgpt-qwen-3.5',
            'messages' => $messages,
            'temperature' => $options['temperature'] ?? 0.7,
            'max_tokens' => $options['max_tokens'] ?? 256,
        ];
        if (isset($options['top_p'])) {
            $payload['top_p'] = $options['top_p'];
        }
        // استریم از این سرور روی CF مشکل‌ساز است؛ همیشه غیر استریم
        $payload['stream'] = false;

        $urls = [
            'https://api.gapapi.com/v1/chat/completions',
            'https://api.gapgpt.app/v1/chat/completions',
        ];
        // اگر کاربر صریحاً gapapi یا دامنه دیگر داده، اول همان
        $preferred = $this->baseUrl . '/chat/completions';
        if (!in_array($preferred, $urls, true)) {
            array_unshift($urls, $preferred);
        } elseif ($preferred !== $urls[0]) {
            $urls = array_values(array_unique(array_merge([$preferred], $urls)));
        }

        $last = null;
        foreach ($urls as $url) {
            try {
                return $this->postJson($url, $payload);
            } catch (RuntimeException $e) {
                $last = $e;
                $m = $e->getMessage();
                $retry = (stripos($m, 'timed out') !== false)
                    || (stripos($m, 'timeout') !== false)
                    || (stripos($m, 'Empty') !== false)
                    || (stripos($m, '0 bytes') !== false);
                if (!$retry) {
                    throw $e;
                }
            }
        }
        throw $last ?: new RuntimeException('GapGPT پاسخ نداد');
    }

    private function postJson(string $url, array $payload): array
    {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $this->apiKey,
                'Content-Type: application/json',
                'Accept: application/json',
                'User-Agent: NiksaChatbot/1.1',
                'Expect:',
            ],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_NOSIGNAL => true,
        ];
        if (defined('CURL_IPRESOLVE_V4')) {
            $opts[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
        }
        curl_setopt_array($ch, $opts);

        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        curl_close($ch);

        if ($errno) {
            throw new RuntimeException('خطا در ارتباط با GapGPT: ' . $error);
        }
        if ($response === false || $response === '') {
            throw new RuntimeException('Empty reply from ' . $url);
        }

        $decoded = json_decode((string) $response, true);
        if ($httpCode >= 400) {
            $msg = is_array($decoded)
                ? ($decoded['error']['message'] ?? $decoded['message'] ?? substr((string) $response, 0, 400))
                : substr((string) $response, 0, 400);
            throw new RuntimeException('خطای GapGPT (کد ' . $httpCode . '): ' . $msg, $httpCode >= 400 ? $httpCode : 0);
        }
        if (!is_array($decoded) || !isset($decoded['choices'][0]['message']['content'])) {
            throw new RuntimeException('پاسخ نامعتبر از GapGPT: ' . substr((string) $response, 0, 400));
        }
        return $decoded;
    }
}
