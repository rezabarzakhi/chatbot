<?php
/**
 * مدیریت پروژه‌ها و کلیدهای API هسته
 */
class ProjectStore
{
    private string $path;

    public function __construct(?string $path = null)
    {
        $this->path = $path ?: (__DIR__ . '/../data/projects.json');
        $dir = dirname($this->path);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        if (!is_file($this->path)) {
            file_put_contents($this->path, json_encode(['projects' => []], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
        }
    }

    private function read(): array
    {
        $data = json_decode((string)file_get_contents($this->path), true);
        if (!is_array($data) || !isset($data['projects']) || !is_array($data['projects'])) {
            return ['projects' => []];
        }
        return $data;
    }

    private function write(array $data): void
    {
        file_put_contents($this->path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
    }

    public function list(): array
    {
        $projects = $this->read()['projects'];
        usort($projects, fn($a, $b) => strcmp($b['created_at'] ?? '', $a['created_at'] ?? ''));
        return $projects;
    }

    public function findByKey(string $key): ?array
    {
        foreach ($this->list() as $p) {
            if (!empty($p['active']) && hash_equals((string)($p['api_key'] ?? ''), $key)) {
                return $p;
            }
        }
        return null;
    }

    public function findById(string $id): ?array
    {
        foreach ($this->list() as $p) {
            if (($p['id'] ?? '') === $id) {
                return $p;
            }
        }
        return null;
    }

    public function create(string $name, ?string $slug = null): array
    {
        $name = trim($name);
        if ($name === '') {
            throw new InvalidArgumentException('نام پروژه الزامی است');
        }
        $slug = $slug !== null && trim($slug) !== '' ? $this->sanitizeSlug($slug) : $this->sanitizeSlug($name);
        if ($slug === '') {
            $slug = 'project';
        }
        // unique slug
        $baseSlug = $slug;
        $i = 1;
        while ($this->slugExists($slug)) {
            $slug = $baseSlug . '-' . $i++;
        }

        $project = [
            'id' => 'proj_' . bin2hex(random_bytes(6)),
            'name' => $name,
            'slug' => $slug,
            'api_key' => bin2hex(random_bytes(32)),
            'active' => true,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ];

        $data = $this->read();
        $data['projects'][] = $project;
        $this->write($data);

        // تأیید نوشتن
        $verify = $this->read();
        $found = false;
        foreach ($verify['projects'] as $vp) {
            if (($vp['id'] ?? '') === $project['id']) {
                $found = true;
                break;
            }
        }
        if (!$found) {
            throw new RuntimeException('پروژه در فایل ذخیره نشد. دسترسی نوشتن پوشه data را بررسی کنید.');
        }

        $dirOk = $this->ensureProjectKnowledgeDir($slug);
        $project['knowledge_dir'] = $dirOk;
        $project['knowledge_ready'] = is_dir($dirOk . '/chunks');
        return $project;
    }

    public function revoke(string $id): bool
    {
        $data = $this->read();
        $found = false;
        foreach ($data['projects'] as &$p) {
            if (($p['id'] ?? '') === $id) {
                $p['active'] = false;
                $p['revoked_at'] = gmdate('Y-m-d H:i:s');
                $found = true;
                break;
            }
        }
        unset($p);
        if ($found) {
            $this->write($data);
        }
        return $found;
    }

    public function rotateKey(string $id): ?array
    {
        $data = $this->read();
        foreach ($data['projects'] as &$p) {
            if (($p['id'] ?? '') === $id && !empty($p['active'])) {
                $p['api_key'] = bin2hex(random_bytes(32));
                $p['rotated_at'] = gmdate('Y-m-d H:i:s');
                $this->write($data);
                return $p;
            }
        }
        return null;
    }

    public function delete(string $id): bool
    {
        $data = $this->read();
        $before = count($data['projects']);
        $data['projects'] = array_values(array_filter($data['projects'], fn($p) => ($p['id'] ?? '') !== $id));
        if (count($data['projects']) === $before) {
            return false;
        }
        $this->write($data);
        return true;
    }

    private function sanitizeSlug(string $s): string
    {
        $s = strtolower(trim($s));
        $s = preg_replace('/[^a-z0-9\-_]+/i', '-', $s) ?? '';
        $s = trim($s, '-_');
        return substr($s, 0, 40);
    }

    private function slugExists(string $slug): bool
    {
        foreach ($this->list() as $p) {
            if (($p['slug'] ?? '') === $slug) {
                return true;
            }
        }
        return false;
    }

    public function ensureProjectKnowledgeDir(string $slug): string
    {
        $root = __DIR__ . '/../knowledge/projects/' . $slug;
        if (!is_dir($root . '/chunks')) {
            if (!@mkdir($root . '/chunks', 0755, true) && !is_dir($root . '/chunks')) {
                throw new RuntimeException('نتوانست پوشه دانش پروژه ساخته شود: ' . $root . ' — دسترسی www-data را روی knowledge/projects بدهید.');
            }
        }
        if (!is_file($root . '/script.md')) {
            @file_put_contents($root . '/script.md', "");
        }
        if (!is_file($root . '/stages.json')) {
            @file_put_contents($root . '/stages.json', "[]");
        }
        return $root;
    }

    public function storagePath(): string
    {
        return $this->path;
    }
}

/**
 * احراز هویت: کلید اصلی config یا کلید یکی از پروژه‌ها
 * @return array{type:string,project:?array,token:string}
 */
function resolveAuth(array $config): array
{
    $token = getBearerToken();
    if (!$token) {
        if (!empty($config['require_core_auth'])) {
            sendJson(['error' => 'احراز هویت نامعتبر. کلید API هسته را در هدر Authorization: Bearer ارسال کنید.'], 401);
        }
        return ['type' => 'anonymous', 'project' => null, 'token' => ''];
    }

    $master = (string)($config['core_api_key'] ?? '');
    if ($master !== '' && hash_equals($master, $token)) {
        return ['type' => 'master', 'project' => null, 'token' => $token];
    }

    $store = new ProjectStore();
    $project = $store->findByKey($token);
    if ($project) {
        return ['type' => 'project', 'project' => $project, 'token' => $token];
    }

    sendJson(['error' => 'احراز هویت نامعتبر. کلید API هسته یا کلید پروژه را بررسی کنید.'], 401);
}

/**
 * مسیر دانش: پروژه در صورت وجود محتوا؛ وگرنه default
 */
function resolveKnowledgeRoots(?array $project): array
{
    $default = __DIR__ . '/../knowledge/default';
    // سازگاری با ساختار قدیمی
    if (!is_dir($default . '/chunks') && is_dir(__DIR__ . '/../knowledge/chunks')) {
        $default = __DIR__ . '/../knowledge';
    }

    $projectRoot = null;
    if ($project && !empty($project['slug'])) {
        $candidate = __DIR__ . '/../knowledge/projects/' . $project['slug'];
        if (is_dir($candidate)) {
            $projectRoot = $candidate;
        }
    }

    return [
        'project' => $projectRoot,
        'default' => $default,
    ];
}

function knowledgeHasContent(string $root): bool
{
    if (!is_dir($root)) {
        return false;
    }
    $chunks = glob($root . '/chunks/*.md') ?: [];
    if ($chunks) {
        return true;
    }
    $script = is_file($root . '/script.md') ? trim((string)file_get_contents($root . '/script.md')) : '';
    if ($script !== '') {
        return true;
    }
    if (is_file($root . '/stages.json')) {
        $st = json_decode((string)file_get_contents($root . '/stages.json'), true);
        if (is_array($st) && count($st) > 0) {
            return true;
        }
    }
    return false;
}
