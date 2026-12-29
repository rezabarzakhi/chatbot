<?php
/**
 * ذخیره تاریخچه گفتگو
 * اولویت: SQLite (PDO) — در صورت نبود درایور: فایل JSONL
 */
class HistoryStore
{
    private ?PDO $pdo = null;
    private string $jsonPath = '';
    private bool $useJson = false;

    public function __construct(string $dbPath)
    {
        $dir = dirname($dbPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $this->pdo = new PDO('sqlite:' . $dbPath, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $this->pdo->exec('PRAGMA journal_mode=WAL;');
            $this->migrateSqlite();
            return;
        }

        $this->useJson = true;
        $this->jsonPath = preg_replace('/\.sqlite$/i', '', $dbPath) . '.jsonl';
        if (!is_file($this->jsonPath)) {
            file_put_contents($this->jsonPath, '', LOCK_EX);
        }
    }

    private function migrateSqlite(): void
    {
        $this->pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS conversations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    session_id TEXT,
    user_message TEXT NOT NULL,
    assistant_reply TEXT NOT NULL,
    stage TEXT,
    stage_title TEXT,
    used_chunks TEXT,
    model TEXT,
    prompt_tokens INTEGER DEFAULT 0,
    completion_tokens INTEGER DEFAULT 0,
    total_tokens INTEGER DEFAULT 0,
    ip TEXT,
    created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_conv_created ON conversations(created_at DESC);
CREATE INDEX IF NOT EXISTS idx_conv_session ON conversations(session_id);
SQL);
    }

    private function readJsonAll(): array
    {
        if (!is_file($this->jsonPath)) {
            return [];
        }
        $rows = [];
        $fh = fopen($this->jsonPath, 'r');
        if (!$fh) {
            return [];
        }
        while (($line = fgets($fh)) !== false) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $j = json_decode($line, true);
            if (is_array($j)) {
                $rows[] = $j;
            }
        }
        fclose($fh);
        return $rows;
    }

    private function writeJsonAll(array $rows): void
    {
        $fh = fopen($this->jsonPath, 'c+');
        if (!$fh) {
            throw new RuntimeException('cannot write history file');
        }
        flock($fh, LOCK_EX);
        ftruncate($fh, 0);
        foreach ($rows as $r) {
            fwrite($fh, json_encode($r, JSON_UNESCAPED_UNICODE) . "\n");
        }
        flock($fh, LOCK_UN);
        fclose($fh);
    }

    public function add(array $row): int
    {
        $chunks = $row['used_chunks'] ?? null;
        if (is_array($chunks)) {
            $chunksJson = json_encode($chunks, JSON_UNESCAPED_UNICODE);
        } else {
            $chunksJson = $chunks;
        }

        if ($this->useJson) {
            $all = $this->readJsonAll();
            $id = 1;
            foreach ($all as $r) {
                $id = max($id, (int)($r['id'] ?? 0) + 1);
            }
            $item = [
                'id' => $id,
                'session_id' => $row['session_id'] ?? null,
                'user_message' => $row['user_message'] ?? '',
                'assistant_reply' => $row['assistant_reply'] ?? '',
                'stage' => $row['stage'] ?? null,
                'stage_title' => $row['stage_title'] ?? null,
                'used_chunks' => $chunksJson,
                'model' => $row['model'] ?? null,
                'prompt_tokens' => (int)($row['prompt_tokens'] ?? 0),
                'completion_tokens' => (int)($row['completion_tokens'] ?? 0),
                'total_tokens' => (int)($row['total_tokens'] ?? 0),
                'ip' => $row['ip'] ?? null,
                'created_at' => $row['created_at'] ?? gmdate('Y-m-d H:i:s'),
            ];
            $fh = fopen($this->jsonPath, 'a');
            flock($fh, LOCK_EX);
            fwrite($fh, json_encode($item, JSON_UNESCAPED_UNICODE) . "\n");
            flock($fh, LOCK_UN);
            fclose($fh);
            return $id;
        }

        $stmt = $this->pdo->prepare(<<<'SQL'
INSERT INTO conversations
(session_id, user_message, assistant_reply, stage, stage_title, used_chunks, model, prompt_tokens, completion_tokens, total_tokens, ip, created_at)
VALUES
(:session_id, :user_message, :assistant_reply, :stage, :stage_title, :used_chunks, :model, :prompt_tokens, :completion_tokens, :total_tokens, :ip, :created_at)
SQL);
        $stmt->execute([
            ':session_id' => $row['session_id'] ?? null,
            ':user_message' => $row['user_message'] ?? '',
            ':assistant_reply' => $row['assistant_reply'] ?? '',
            ':stage' => $row['stage'] ?? null,
            ':stage_title' => $row['stage_title'] ?? null,
            ':used_chunks' => $chunksJson,
            ':model' => $row['model'] ?? null,
            ':prompt_tokens' => (int)($row['prompt_tokens'] ?? 0),
            ':completion_tokens' => (int)($row['completion_tokens'] ?? 0),
            ':total_tokens' => (int)($row['total_tokens'] ?? 0),
            ':ip' => $row['ip'] ?? null,
            ':created_at' => $row['created_at'] ?? gmdate('Y-m-d H:i:s'),
        ]);
        return (int)$this->pdo->lastInsertId();
    }

    private function normalizeRow(array $it): array
    {
        if (!empty($it['used_chunks']) && is_string($it['used_chunks'])) {
            $decoded = json_decode($it['used_chunks'], true);
            $it['used_chunks'] = is_array($decoded) ? $decoded : $it['used_chunks'];
        } elseif (empty($it['used_chunks'])) {
            $it['used_chunks'] = [];
        }
        return $it;
    }

    public function list(int $page = 1, int $perPage = 20, ?string $q = null, ?string $sessionId = null): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));

        if ($this->useJson) {
            $all = $this->readJsonAll();
            usort($all, fn($a, $b) => ((int)($b['id'] ?? 0)) <=> ((int)($a['id'] ?? 0)));
            if ($q !== null && trim($q) !== '') {
                $qq = mb_strtolower(trim($q));
                $all = array_values(array_filter($all, function ($r) use ($qq) {
                    $blob = mb_strtolower(($r['user_message'] ?? '') . ' ' . ($r['assistant_reply'] ?? '') . ' ' . ($r['session_id'] ?? ''));
                    return mb_strpos($blob, $qq) !== false;
                }));
            }
            if ($sessionId !== null && trim($sessionId) !== '') {
                $sid = trim($sessionId);
                $all = array_values(array_filter($all, fn($r) => ($r['session_id'] ?? '') === $sid));
            }
            $total = count($all);
            $slice = array_slice($all, ($page - 1) * $perPage, $perPage);
            $items = array_map(fn($r) => $this->normalizeRow($r), $slice);
            return [
                'items' => $items,
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $perPage > 0 ? (int)ceil($total / $perPage) : 0,
            ];
        }

        $where = [];
        $params = [];
        if ($q !== null && trim($q) !== '') {
            $where[] = '(user_message LIKE :q OR assistant_reply LIKE :q OR session_id LIKE :q)';
            $params[':q'] = '%' . trim($q) . '%';
        }
        if ($sessionId !== null && trim($sessionId) !== '') {
            $where[] = 'session_id = :sid';
            $params[':sid'] = trim($sessionId);
        }
        $sqlWhere = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
        $countStmt = $this->pdo->prepare("SELECT COUNT(*) AS c FROM conversations $sqlWhere");
        $countStmt->execute($params);
        $total = (int)($countStmt->fetch()['c'] ?? 0);
        $offset = ($page - 1) * $perPage;
        $stmt = $this->pdo->prepare("SELECT * FROM conversations $sqlWhere ORDER BY id DESC LIMIT :lim OFFSET :off");
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $items = array_map(fn($r) => $this->normalizeRow($r), $stmt->fetchAll());
        return [
            'items' => $items,
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => $perPage > 0 ? (int)ceil($total / $perPage) : 0,
        ];
    }

    public function get(int $id): ?array
    {
        if ($this->useJson) {
            foreach ($this->readJsonAll() as $r) {
                if ((int)($r['id'] ?? 0) === $id) {
                    return $this->normalizeRow($r);
                }
            }
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM conversations WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row ? $this->normalizeRow($row) : null;
    }

    public function delete(int $id): bool
    {
        if ($this->useJson) {
            $all = $this->readJsonAll();
            $new = array_values(array_filter($all, fn($r) => (int)($r['id'] ?? 0) !== $id));
            if (count($new) === count($all)) {
                return false;
            }
            $this->writeJsonAll($new);
            return true;
        }
        $stmt = $this->pdo->prepare('DELETE FROM conversations WHERE id = :id');
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    }

    public function stats(): array
    {
        if ($this->useJson) {
            $all = $this->readJsonAll();
            $today = gmdate('Y-m-d');
            $t = 0;
            $tok = 0;
            foreach ($all as $r) {
                $tok += (int)($r['total_tokens'] ?? 0);
                if (str_starts_with((string)($r['created_at'] ?? ''), $today)) {
                    $t++;
                }
            }
            return ['total' => count($all), 'today' => $t, 'total_tokens' => $tok];
        }
        $total = (int)$this->pdo->query('SELECT COUNT(*) FROM conversations')->fetchColumn();
        $today = (int)$this->pdo->query("SELECT COUNT(*) FROM conversations WHERE date(created_at) = date('now')")->fetchColumn();
        $tokens = (int)$this->pdo->query('SELECT COALESCE(SUM(total_tokens),0) FROM conversations')->fetchColumn();
        return ['total' => $total, 'today' => $today, 'total_tokens' => $tokens];
    }
}

function historyDbPath(array $config): string
{
    return $config['history_db_path'] ?? (__DIR__ . '/../data/chat_history.sqlite');
}

function makeHistoryStore(array $config): HistoryStore
{
    return new HistoryStore(historyDbPath($config));
}
