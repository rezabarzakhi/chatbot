<?php
/**
 * لایه فیلد‌بندی دانش — فقط نحوه ارائه/ویرایش داده خام
 * پس از ذخیره، به script.md + chunks/*.md + stages.json کامپایل می‌شود
 * تا رفتار چت هیچ تغییری نکند.
 */
declare(strict_types=1);

function fieldsPath(): string
{
    return rtrim(knowledgeWriteDir(), '/\\') . '/fields.json';
}

function fieldsReadPath(): string
{
    // برای خواندن: اول پوشه فعال، بعد write
    $p = rtrim(knowledgeDir(), '/\\') . '/fields.json';
    if (is_file($p)) return $p;
    return fieldsPath();
}

function emptyFieldsDocument(): array
{
    return [
        'version' => 1,
        'meta' => [
            'template' => 'sales',
            'business_name' => '',
            'industry' => '',
            'primary_offer' => '',
            'notes' => 'فیلدها برای ویرایش تکه‌تکه؛ مجموع آن‌ها همان دانش اجرایی است.',
        ],
        'variables' => [
            'brand_name' => '',
            'primary_product' => '',
            'preferred_spec' => '',
            'default_city' => '',
            'competitor_example' => '',
            'recommended_brand' => '',
            'industry' => '',
            'business_type' => '',
            'tone' => '',
            'website' => '',
            'telegram' => '',
            'instagram' => '',
            'working_hours' => '',
            'currency_label' => '',
            'min_horizon' => '',
            'cta_default' => '',
        ],
        'script_sections' => [],
        'stages' => [],
        'knowledge_fields' => [],
    ];
}

function loadFieldsDocument(): array
{
    $path = fieldsReadPath();
    if (!is_file($path)) {
        return emptyFieldsDocument();
    }
    $j = json_decode((string)file_get_contents($path), true);
    if (!is_array($j)) {
        return emptyFieldsDocument();
    }
    $base = emptyFieldsDocument();
    foreach ($base as $k => $v) {
        if (!isset($j[$k])) {
            $j[$k] = $v;
        }
    }
    return $j;
}

function saveFieldsDocument(array $doc): bool
{
    $dir = knowledgeWriteDir();
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $doc['version'] = 1;
    $path = fieldsPath();
    $ok = file_put_contents(
        $path,
        json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
        LOCK_EX
    ) !== false;
    if ($ok) {
        compileFieldsToRuntime($doc);
    }
    return $ok;
}

/**
 * اعمال متغیرها روی متن (جایگزینی ساده {{var}})
 */
function applyFieldVariables(string $text, array $variables): string
{
    foreach ($variables as $k => $v) {
        if (!is_string($k)) continue;
        $text = str_replace(['{{' . $k . '}}', '{{ ' . $k . ' }}'], (string)$v, $text);
    }
    return $text;
}

/**
 * کامپایل فیلدها → فایل‌های اجرایی فعلی (رفتار چت بدون تغییر)
 */
function compileFieldsToRuntime(array $doc): void
{
    $vars = is_array($doc['variables'] ?? null) ? $doc['variables'] : [];
    $write = knowledgeWriteDir();
    if (!is_dir($write)) {
        @mkdir($write, 0755, true);
    }
    $chunksDir = rtrim($write, '/\\') . '/chunks';
    if (!is_dir($chunksDir)) {
        @mkdir($chunksDir, 0755, true);
    }

    // 1) script.md از script_sections — بازسازی پایدار بدون تغییر معنا
    $sections = $doc['script_sections'] ?? [];
    if (is_array($sections) && count($sections) > 0) {
        usort($sections, fn($a, $b) => ((int)($a['order'] ?? 0)) <=> ((int)($b['order'] ?? 0)));
        $parts = [];
        foreach ($sections as $i => $s) {
            $title = trim((string)($s['title'] ?? ''));
            $body = rtrim((string)($s['content'] ?? ''));
            if ($title === '' && trim($body) === '') {
                continue;
            }
            // بخش اول ممکن است هدر # سطح ۱ باشد
            if ($i === 0 && $title !== '' && (strpos($title, 'قوانین') !== false || strpos($body, '## ') === false)) {
                if (strpos($title, '#') === 0) {
                    $parts[] = $title . ($body !== '' ? "\n\n" . $body : '');
                } else {
                    $parts[] = '# ' . $title . ($body !== '' ? "\n\n" . $body : '');
                }
            } elseif ($title !== '') {
                if (strpos($title, '#') === 0) {
                    $parts[] = $title . ($body !== '' ? "\n" . $body : '');
                } else {
                    $parts[] = '## ' . $title . ($body !== '' ? "\n" . $body : '');
                }
            } else {
                $parts[] = $body;
            }
        }
        $script = implode("\n\n", $parts);
        if ($script !== '' && substr($script, -1) !== "\n") {
            $script .= "\n";
        }
        file_put_contents($write . '/script.md', $script, LOCK_EX);
    }

    // 2) stages.json
    if (!empty($doc['stages']) && is_array($doc['stages'])) {
        $stages = $doc['stages'];
        usort($stages, fn($a, $b) => ((int)($a['order'] ?? 0)) <=> ((int)($b['order'] ?? 0)));
        file_put_contents(
            $write . '/stages.json',
            json_encode(array_values($stages), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n",
            LOCK_EX
        );
    }

    // 3) knowledge_fields → chunks/*.md
    $fields = $doc['knowledge_fields'] ?? [];
    if (is_array($fields) && count($fields) > 0) {
        // فقط فایل‌هایی که از فیلد می‌آیند را بازنویسی می‌کنیم؛ حذف خودکار نمی‌کنیم مگر id مشخص
        foreach ($fields as $f) {
            if (!is_array($f)) continue;
            $id = preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)($f['id'] ?? ''));
            if ($id === '') continue;
            $keywords = $f['trigger_keywords'] ?? ($f['keywords'] ?? []);
            if (is_string($keywords)) {
                $keywords = array_values(array_filter(array_map('trim', preg_split('/[,،]/u', $keywords))));
            }
            if (!is_array($keywords)) $keywords = [];
            $content = (string)($f['content'] ?? ''); // بدون جایگزینی متغیر
            // فیلد خالی را به runtime ننویس تا رفتار بازیابی دانش تغییر نکند
            if (trim($content) === '') {
                continue;
            }
            $when = (string)($f['when_label'] ?? $f['when'] ?? '');
            $md = chunkToMarkdown([
                'title' => (string)($f['title'] ?? $id),
                'keywords' => $keywords,
                'type' => (string)($f['type'] ?? 'general'),
                'priority' => (string)($f['priority'] ?? 'normal'),
                'when' => $when,
                'dont' => (string)($f['dont'] ?? ''),
                'content' => $content,
            ]);
            file_put_contents($chunksDir . '/' . $id . '.md', $md, LOCK_EX);
        }
    }
}

/**
 * ساخت fields.json از فایل‌های اجرایی فعلی (مهاجرت بدون از دست رفتن داده)
 */
function migrateRuntimeToFields(): array
{
    $doc = emptyFieldsDocument();

    // script → sections by ##
    $scriptPath = function_exists('scriptPath') ? scriptPath() : (knowledgeWriteDir() . '/script.md');
    // برای migrate از write dir
    $wScript = knowledgeWriteDir() . '/script.md';
    if (!is_file($wScript)) {
        $wScript = $scriptPath;
    }
    if (is_file($wScript)) {
        $raw = (string)file_get_contents($wScript);
        $parts = preg_split('/\n(?=##\s+)/u', $raw) ?: [$raw];
        $order = 1;
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') continue;
            $title = '';
            $content = $part;
            if (preg_match('/^##\s+(.+?)\s*\n(.*)$/su', $part, $m)) {
                $title = trim($m[1]);
                $content = trim($m[2]);
            } elseif (preg_match('/^#\s+(.+?)\s*\n(.*)$/su', $part, $m)) {
                $title = trim($m[1]);
                $content = trim($m[2]);
            }
            $id = 'script_' . $order;
            $doc['script_sections'][] = [
                'id' => $id,
                'title' => $title !== '' ? $title : ('بخش ' . $order),
                'order' => $order,
                'content' => $content,
                'ui_group' => 'script',
            ];
            $order++;
        }
    }

    // stages
    $stPath = knowledgeWriteDir() . '/stages.json';
    if (!is_file($stPath) && function_exists('stagesPath')) {
        $stPath = stagesPath();
    }
    if (is_file($stPath)) {
        $st = json_decode((string)file_get_contents($stPath), true);
        if (is_array($st)) {
            $doc['stages'] = $st;
        }
    }

    // chunks
    $cdir = chunksWriteDir();
    if (is_dir($cdir)) {
        $files = glob($cdir . '/*.md') ?: [];
        sort($files, SORT_NATURAL);
        foreach ($files as $f) {
            $c = parseChunkFile($f);
            if (!$c) continue;
            $doc['knowledge_fields'][] = [
                'id' => $c['id'],
                'title' => $c['title'],
                'when_label' => $c['when'] !== '' ? $c['when'] : ('وقتی موضوع «' . $c['title'] . '» مطرح می‌شود'),
                'trigger_keywords' => $c['keywords'],
                'type' => $c['type'],
                'priority' => $c['priority'],
                'when' => $c['when'],
                'dont' => $c['dont'],
                'content' => $c['content'],
                'ui_group' => 'knowledge',
                'editable_params' => [],
            ];
        }
    }

    return $doc;
}


function assignFieldUiGroups(array $doc): array
{
    $typeMap = [
        'intro' => 'identity',
        'features' => 'product',
        'pricing' => 'pricing',
        'payment' => 'process',
        'support' => 'trust',
        'audience' => 'audience',
        'benefits' => 'sales_process',
        'comparison' => 'competition',
        'security' => 'trust',
        'process' => 'process',
        'objection' => 'objections',
        'cta' => 'sales_process',
        'contact' => 'contact',
        'general' => 'knowledge',
    ];
    if (!isset($doc['knowledge_fields']) || !is_array($doc['knowledge_fields'])) {
        $doc['knowledge_fields'] = [];
    }
    if (!isset($doc['script_sections']) || !is_array($doc['script_sections'])) {
        $doc['script_sections'] = [];
    }
    foreach ($doc['knowledge_fields'] as &$f) {
        if (!is_array($f)) {
            continue;
        }
        if (!empty($f['ui_group']) && $f['ui_group'] !== 'knowledge') {
            // keep
        } else {
            $id = (string)($f['id'] ?? '');
            if (strpos($id, 'nadir') !== false || strpos($id, 'compare') !== false) {
                $f['ui_group'] = 'competition';
            } elseif (strpos($id, 'branch') !== false || strpos($id, 'contact') !== false) {
                $f['ui_group'] = 'contact';
            } elseif (strpos($id, 'product') !== false || strpos($id, 'purity') !== false || strpos($id, 'silver') !== false) {
                $f['ui_group'] = 'product';
            } elseif (strpos($id, 'about') !== false || strpos($id, 'role') !== false) {
                $f['ui_group'] = 'identity';
            } else {
                $f['ui_group'] = $typeMap[(string)($f['type'] ?? 'general')] ?? 'knowledge';
            }
        }
        if (empty($f['when_label'])) {
            $f['when_label'] = (string)($f['when'] ?? $f['title'] ?? '');
        }
    }
    unset($f);
    foreach ($doc['script_sections'] as &$s) {
        if (!is_array($s)) {
            continue;
        }
        if (empty($s['when_label'])) {
            $s['when_label'] = 'بخش اسکریپت: ' . (string)($s['title'] ?? '');
        }
        $s['ui_group'] = 'script';
    }
    unset($s);
    return $doc;
}

function ensureFieldsDocument(): array
{
    $path = fieldsPath();
    $doc = null;
    if (is_file($path)) {
        $doc = loadFieldsDocument();
    }
    $empty = !$doc
        || ((empty($doc['knowledge_fields']) || !is_array($doc['knowledge_fields']) || count($doc['knowledge_fields']) === 0)
            && (empty($doc['script_sections']) || !is_array($doc['script_sections']) || count($doc['script_sections']) === 0));

    if ($empty) {
        $doc = migrateRuntimeToFields();
        if (($doc['variables']['brand_name'] ?? '') === '') {
            $doc['variables']['brand_name'] = 'نیکسا';
            $doc['variables']['primary_product'] = 'شمش نقره';
            $doc['variables']['preferred_spec'] = '999.9';
            $doc['variables']['default_city'] = 'مشهد';
            $doc['variables']['competitor_example'] = 'نادر';
            $doc['meta']['business_name'] = 'نیکسا';
            $doc['meta']['industry'] = 'silver_investment';
            $doc['meta']['primary_offer'] = 'شمش نقره سرمایه‌ای';
        }
        $doc = assignFieldUiGroups($doc);
        @mkdir(knowledgeWriteDir(), 0755, true);
        // فقط fields.json را بنویس؛ compile نکن تا فایل‌های اجرایی دست نخورند
        file_put_contents($path, json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
        return $doc;
    }
    return assignFieldUiGroups($doc);
}
