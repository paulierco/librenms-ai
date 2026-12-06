<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Global Vendor Manual & Release Notes Library backed by SQLite FTS5 (BM25).
 * Designed for large (hundreds-of-pages) vendor PDF manuals & release notes
 * (Alcatel-Lucent AOS6/AOS8, HPE/Aruba, Huawei, Cisco, FortiGate, etc.)
 * with zero extra services and zero LibreNMS MySQL migrations.
 */
final class ManualLibraryStore
{
    private readonly string $dbPath;
    private readonly string $jsonDir;
    private readonly bool $useSqlite;
    private ?PDO $pdo = null;

    public function __construct(?string $dbPath = null, ?bool $forceSqlite = null)
    {
        if ($dbPath !== null && $dbPath !== '') {
            $this->dbPath = $dbPath;
            $this->jsonDir = dirname($dbPath).'/manuals_json';
        } elseif (function_exists('storage_path')) {
            $this->dbPath = storage_path('app/librenms-ai/manuals.sqlite');
            $this->jsonDir = storage_path('app/librenms-ai/manuals_json');
        } else {
            $this->dbPath = rtrim(sys_get_temp_dir(), '/').'/librenms-ai-manuals.sqlite';
            $this->jsonDir = rtrim(sys_get_temp_dir(), '/').'/librenms-ai-manuals-json';
        }

        if ($forceSqlite !== null) {
            $this->useSqlite = $forceSqlite;
        } else {
            $drivers = class_exists(PDO::class) ? PDO::getAvailableDrivers() : [];
            $this->useSqlite = in_array('sqlite', $drivers, true);
        }
    }

    public function backendName(): string
    {
        return $this->useSqlite ? 'sqlite_fts5' : 'json_fallback';
    }

    /**
     * Lists all indexed manuals in the global library.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listManuals(): array
    {
        if (! $this->useSqlite) {
            return $this->readJsonIndex();
        }
        try {
            $pdo = $this->pdo();
            $rows = $pdo->query('SELECT id, filename, title, vendor, doc_type, file_size, page_count, chunk_count, indexed_at FROM manuals ORDER BY vendor ASC, filename ASC')->fetchAll(PDO::FETCH_ASSOC);

            return is_array($rows) ? $rows : [];
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Returns a concise summary of indexed vendors & counts for the AI system prompt.
     *
     * @return array<int, array{vendor: string, manuals: int, pages: int}>
     */
    public function vendorSummary(): array
    {
        if (! $this->useSqlite) {
            $byVendor = [];
            foreach ($this->readJsonIndex() as $m) {
                $v = (string) ($m['vendor'] ?? 'general');
                if (! isset($byVendor[$v])) {
                    $byVendor[$v] = ['vendor' => $v, 'manuals' => 0, 'pages' => 0];
                }
                $byVendor[$v]['manuals']++;
                $byVendor[$v]['pages'] += (int) ($m['page_count'] ?? 0);
            }
            $out = array_values($byVendor);
            usort($out, static fn (array $a, array $b): int => $b['manuals'] <=> $a['manuals']);

            return $out;
        }
        try {
            $pdo = $this->pdo();
            $rows = $pdo->query('SELECT vendor, COUNT(*) as manuals, SUM(page_count) as pages FROM manuals GROUP BY vendor ORDER BY manuals DESC')->fetchAll(PDO::FETCH_ASSOC);

            return array_map(static fn (array $r): array => [
                'vendor' => (string) ($r['vendor'] ?? 'general'),
                'manuals' => (int) ($r['manuals'] ?? 0),
                'pages' => (int) ($r['pages'] ?? 0),
            ], is_array($rows) ? $rows : []);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Indexes a single PDF or text/Markdown manual into the SQLite FTS5 database.
     *
     * @return array<string, mixed>
     */
    public function indexFile(
        string $filePath,
        ?string $originalName = null,
        ?string $vendor = null,
        string $docType = 'auto',
    ): array {
        if (! is_file($filePath) || ! is_readable($filePath)) {
            throw new RuntimeException("File not found or not readable: {$filePath}");
        }

        $filename = basename($originalName ?: $filePath);
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (! in_array($ext, ['pdf', 'txt', 'md', 'log', 'cfg', 'conf'], true)) {
            throw new RuntimeException("Unsupported manual format '.{$ext}'. Supported: PDF, TXT, MD.");
        }

        $size = (int) filesize($filePath);
        $detectedVendor = self::normalizeVendor($vendor ?: self::detectVendorFromFilename($filename));
        $detectedType = self::normalizeDocType($docType === 'auto' ? self::detectDocTypeFromFilename($filename) : $docType);

        // Extract page-aware text
        $pages = $ext === 'pdf'
            ? self::extractPdfPages($filePath)
            : [1 => (string) file_get_contents($filePath)];

        $nonEmptyPages = array_filter($pages, static fn (string $p): bool => trim($p) !== '');
        if ($nonEmptyPages === []) {
            throw new RuntimeException("No searchable text could be extracted from '{$filename}'. Install 'poppler-utils' (pdftotext) for full PDF support.");
        }

        $id = 'man_'.substr(sha1($filename.'|'.$size), 0, 14);
        $title = pathinfo($filename, PATHINFO_FILENAME);
        $now = gmdate('c');

        if (! $this->useSqlite) {
            $chunks = [];
            foreach ($pages as $pageNum => $pageText) {
                $trimmed = trim($pageText);
                if ($trimmed === '') {
                    continue;
                }
                foreach (AttachmentStore::chunkText($trimmed, 1500, 180) as $chunkText) {
                    $chunks[] = ['page' => (int) $pageNum, 'content' => $chunkText];
                }
            }
            $meta = [
                'id' => $id,
                'filename' => $filename,
                'title' => $title,
                'vendor' => $detectedVendor,
                'doc_type' => $detectedType,
                'file_size' => $size,
                'page_count' => count($pages),
                'chunk_count' => count($chunks),
                'indexed_at' => $now,
            ];
            if (! is_dir($this->jsonDir)) {
                @mkdir($this->jsonDir, 0750, true);
            }
            $this->writeJsonFile($this->jsonDir.'/'.$id.'.chunks.json', $chunks);
            $index = array_values(array_filter($this->readJsonIndex(), static fn (array $m): bool => ($m['id'] ?? '') !== $id));
            $index[] = $meta;
            usort($index, static fn (array $a, array $b): int => strcmp((string) ($a['vendor'] ?? ''), (string) ($b['vendor'] ?? '')) ?: strcmp((string) ($a['filename'] ?? ''), (string) ($b['filename'] ?? '')));
            $this->writeJsonFile($this->jsonDir.'/index.json', $index);

            return $meta;
        }

        $pdo = $this->pdo();
        $pdo->beginTransaction();
        try {
            // Remove existing version of same ID if re-indexing
            $this->deleteManualInTx($pdo, $id);

            $insertChunk = $pdo->prepare('INSERT INTO manual_chunks (manual_id, page_num, chunk_index, content) VALUES (?, ?, ?, ?)');
            $insertFts = $pdo->prepare('INSERT INTO manual_chunks_fts (rowid, content, manual_id, page_num) VALUES (?, ?, ?, ?)');

            $chunkCount = 0;
            foreach ($pages as $pageNum => $pageText) {
                $trimmed = trim($pageText);
                if ($trimmed === '') {
                    continue;
                }
                foreach (AttachmentStore::chunkText($trimmed, 1500, 180) as $cIdx => $chunkText) {
                    $insertChunk->execute([$id, (int) $pageNum, (int) $cIdx, $chunkText]);
                    $rowId = (int) $pdo->lastInsertId();
                    $insertFts->execute([$rowId, $chunkText, $id, (int) $pageNum]);
                    $chunkCount++;
                }
            }

            $stmt = $pdo->prepare(
                'INSERT INTO manuals (id, filename, title, vendor, doc_type, file_size, page_count, chunk_count, indexed_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([$id, $filename, $title, $detectedVendor, $detectedType, $size, count($pages), $chunkCount, $now]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        return [
            'id' => $id,
            'filename' => $filename,
            'title' => $title,
            'vendor' => $detectedVendor,
            'doc_type' => $detectedType,
            'file_size' => $size,
            'page_count' => count($pages),
            'chunk_count' => $chunkCount,
            'indexed_at' => $now,
        ];
    }

    /**
     * Scans a local directory (e.g. /tmp/manuals) and indexes all PDF/TXT/MD files.
     *
     * @return array{indexed: array<int, array<string, mixed>>, skipped: array<int, string>, errors: array<int, string>}
     */
    public function indexFolder(string $folderPath, ?string $vendorOverride = null, bool $force = false): array
    {
        $real = realpath($folderPath);
        if ($real === false || ! is_dir($real)) {
            throw new RuntimeException("Folder not found: {$folderPath}");
        }

        $existing = [];
        foreach ($this->listManuals() as $m) {
            $existing[(string) ($m['filename'] ?? '').'|'.(int) ($m['file_size'] ?? 0)] = true;
        }

        $indexed = [];
        $skipped = [];
        $errors = [];

        $iter = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($real, \FilesystemIterator::SKIP_DOTS));
        foreach ($iter as $file) {
            if (! $file->isFile()) {
                continue;
            }
            $ext = strtolower($file->getExtension());
            if (! in_array($ext, ['pdf', 'txt', 'md'], true)) {
                continue;
            }
            $fname = $file->getFilename();
            $key = $fname.'|'.$file->getSize();
            if (! $force && isset($existing[$key])) {
                $skipped[] = $fname;
                continue;
            }

            try {
                $indexed[] = $this->indexFile(
                    filePath: $file->getPathname(),
                    originalName: $fname,
                    vendor: $vendorOverride,
                    docType: 'auto',
                );
            } catch (Throwable $e) {
                $errors[] = $fname.': '.$e->getMessage();
            }
        }

        return [
            'indexed' => $indexed,
            'skipped' => $skipped,
            'errors' => $errors,
        ];
    }

    public function deleteManual(string $manualId): bool
    {
        if (! preg_match('/^man_[a-f0-9]{14}$/', $manualId)) {
            return false;
        }
        if (! $this->useSqlite) {
            $index = $this->readJsonIndex();
            $before = count($index);
            $next = array_values(array_filter($index, static fn (array $m): bool => ($m['id'] ?? '') !== $manualId));
            if (count($next) === $before) {
                return false;
            }
            @unlink($this->jsonDir.'/'.$manualId.'.chunks.json');
            $this->writeJsonFile($this->jsonDir.'/index.json', $next);

            return true;
        }
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        try {
            $deleted = $this->deleteManualInTx($pdo, $manualId);
            $pdo->commit();

            return $deleted;
        } catch (Throwable) {
            $pdo->rollBack();

            return false;
        }
    }

    /**
     * Full-text BM25 search across all indexed manuals (optionally filtered by vendor/OS).
     *
     * @return array<int, array<string, mixed>>
     */
    public function search(string $query, ?string $vendor = null, int $limit = 6): array
    {
        $limit = max(1, min(12, $limit));
        $vendorNorm = ($vendor !== null && trim($vendor) !== '') ? self::normalizeVendor($vendor) : null;

        if (! $this->useSqlite) {
            return $this->searchJsonFallback($query, $vendorNorm, $limit);
        }

        $ftsQuery = self::buildFtsQuery($query);
        if ($ftsQuery === '') {
            return [];
        }

        $pdo = $this->pdo();
        $sql = 'SELECT c.content, c.page_num, m.filename, m.vendor, m.doc_type, bm25(manual_chunks_fts) AS rank
                FROM manual_chunks_fts
                JOIN manual_chunks c ON c.id = manual_chunks_fts.rowid
                JOIN manuals m ON m.id = c.manual_id
                WHERE manual_chunks_fts MATCH :q';
        $params = [':q' => $ftsQuery];

        if ($vendorNorm !== null && $vendorNorm !== 'all') {
            $sql .= ' AND m.vendor = :v';
            $params[':v'] = $vendorNorm;
        }
        $sql .= ' ORDER BY rank ASC LIMIT '.(int) $limit;

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // If AND-style query returned nothing, retry with relaxed OR query
        if ($rows === [] && str_contains($ftsQuery, ' AND ')) {
            $params[':q'] = str_replace(' AND ', ' OR ', $ftsQuery);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        return array_map(static fn (array $r): array => [
            'manual' => (string) ($r['filename'] ?? ''),
            'vendor' => (string) ($r['vendor'] ?? ''),
            'doc_type' => (string) ($r['doc_type'] ?? 'manual'),
            'page' => (int) ($r['page_num'] ?? 1),
            'excerpt' => substr((string) ($r['content'] ?? ''), 0, 1500),
        ], is_array($rows) ? $rows : []);
    }

    /**
     * Extracts PDF text split into 1-indexed pages (preserving exact page numbers when pdftotext is installed).
     *
     * @return array<int, string>
     */
    public static function extractPdfPages(string $pdfPath): array
    {
        if (function_exists('exec')) {
            $out = [];
            $rc = 1;
            @exec('which pdftotext 2>/dev/null', $out, $rc);
            if ($rc === 0 && ! empty($out[0])) {
                $tmpTxt = tempnam(sys_get_temp_dir(), 'lnms-man-');
                if ($tmpTxt !== false) {
                    @exec(escapeshellcmd((string) $out[0]).' -layout '.escapeshellarg($pdfPath).' '.escapeshellarg($tmpTxt).' 2>/dev/null');
                    $raw = is_file($tmpTxt) ? (string) file_get_contents($tmpTxt) : '';
                    @unlink($tmpTxt);
                    if (trim($raw) !== '') {
                        $rawPages = explode("\f", $raw);
                        $pages = [];
                        foreach ($rawPages as $idx => $pText) {
                            if (trim($pText) !== '') {
                                $pages[$idx + 1] = $pText;
                            }
                        }
                        if ($pages !== []) {
                            return $pages;
                        }
                    }
                }
            }
        }

        $fallback = AttachmentStore::extractPdfText($pdfPath);

        return $fallback !== '' ? [1 => $fallback] : [];
    }

    public static function detectVendorFromFilename(string $filename): string
    {
        $n = strtolower($filename);

        return match (true) {
            str_contains($n, 'aos8') || str_contains($n, 'aos_8') || str_contains($n, 'aos-8') || preg_match('/\b8\.\d+/', $n) === 1 || str_contains($n, 'os6860') || str_contains($n, 'os6900') || str_contains($n, 'os6560') || str_contains($n, 'os6465') => 'aos8',
            str_contains($n, 'aos6') || str_contains($n, 'aos_6') || str_contains($n, 'aos-6') || preg_match('/\b6\.\d+/', $n) === 1 || str_contains($n, 'os6450') || str_contains($n, 'os6250') || str_contains($n, 'os6850') => 'aos6',
            str_contains($n, 'alcatel') || str_contains($n, 'omniswitch') || str_contains($n, 'ale') => 'aos8',
            str_contains($n, 'aruba') || str_contains($n, 'hpe') || str_contains($n, 'procurve') || str_contains($n, 'aos-cx') => 'hpe',
            str_contains($n, 'huawei') || str_contains($n, 'vrp') || str_contains($n, 'cloudengine') => 'huawei',
            str_contains($n, 'forti') => 'fortios',
            str_contains($n, 'cisco') || str_contains($n, 'ios') || str_contains($n, 'nxos') => 'cisco',
            default => 'general',
        };
    }

    public static function detectDocTypeFromFilename(string $filename): string
    {
        $n = strtolower($filename);

        return match (true) {
            str_contains($n, 'release note') || str_contains($n, 'release_note') || str_contains($n, 'release-note') || str_contains($n, 'changelog') || str_contains($n, 'change log') || preg_match('/\brn\b/', $n) === 1 => 'release_notes',
            str_contains($n, 'cli') || str_contains($n, 'command') => 'cli_guide',
            str_contains($n, 'hardware') || str_contains($n, 'datasheet') || str_contains($n, 'specification') || str_contains($n, 'specs') => 'hardware_guide',
            str_contains($n, 'troubleshoot') => 'troubleshooting',
            default => 'manual',
        };
    }

    public static function normalizeVendor(string $vendor): string
    {
        $clean = strtolower(trim((string) preg_replace('/[^a-zA-Z0-9_-]/', '', $vendor)));

        return $clean !== '' ? $clean : 'general';
    }

    public static function normalizeDocType(string $type): string
    {
        $clean = strtolower(trim((string) preg_replace('/[^a-zA-Z0-9_-]/', '', $type)));

        return $clean !== '' ? $clean : 'manual';
    }

    public static function buildFtsQuery(string $query): string
    {
        $tokens = preg_split('/[^a-zA-Z0-9._-]+/', strtolower($query)) ?: [];
        $stop = ['the', 'and', 'for', 'with', 'from', 'that', 'this', 'are', 'was', 'have', 'has', 'can', 'you', 'what', 'how', 'show', 'check', 'does', 'manual'];
        $clean = array_values(array_unique(array_filter(
            $tokens,
            static fn (string $t): bool => strlen($t) >= 2 && ! in_array($t, $stop, true)
        )));
        if ($clean === []) {
            return '';
        }
        $quoted = array_map(static fn (string $t): string => '"'.str_replace('"', '', $t).'"', array_slice($clean, 0, 8));

        return count($quoted) <= 3 ? implode(' AND ', $quoted) : implode(' OR ', $quoted);
    }

    private function deleteManualInTx(PDO $pdo, string $manualId): bool
    {
        $ids = $pdo->prepare('SELECT id FROM manual_chunks WHERE manual_id = ?');
        $ids->execute([$manualId]);
        $delFts = $pdo->prepare('DELETE FROM manual_chunks_fts WHERE rowid = ?');
        foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $rowId) {
            $delFts->execute([(int) $rowId]);
        }
        $pdo->prepare('DELETE FROM manual_chunks WHERE manual_id = ?')->execute([$manualId]);
        $del = $pdo->prepare('DELETE FROM manuals WHERE id = ?');
        $del->execute([$manualId]);

        return $del->rowCount() > 0;
    }

    private function pdo(): PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }
        $dir = dirname($this->dbPath);
        if (! is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }

        $pdo = new PDO('sqlite:'.$this->dbPath);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA journal_mode = WAL;');

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS manuals (
                id TEXT PRIMARY KEY,
                filename TEXT NOT NULL,
                title TEXT NOT NULL,
                vendor TEXT NOT NULL,
                doc_type TEXT NOT NULL,
                file_size INTEGER NOT NULL,
                page_count INTEGER NOT NULL,
                chunk_count INTEGER NOT NULL,
                indexed_at TEXT NOT NULL
            )'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS manual_chunks (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                manual_id TEXT NOT NULL,
                page_num INTEGER NOT NULL,
                chunk_index INTEGER NOT NULL,
                content TEXT NOT NULL
            )'
        );
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_manual_chunks_manual_id ON manual_chunks(manual_id)');
        $pdo->exec(
            'CREATE VIRTUAL TABLE IF NOT EXISTS manual_chunks_fts USING fts5(
                content,
                manual_id UNINDEXED,
                page_num UNINDEXED,
                tokenize="porter unicode61"
            )'
        );

        return $this->pdo = $pdo;
    }

    /**
     * Pure-PHP full-text search fallback when pdo_sqlite is not installed.
     *
     * @return array<int, array<string, mixed>>
     */
    private function searchJsonFallback(string $query, ?string $vendorNorm, int $limit): array
    {
        $tokens = preg_split('/[^a-zA-Z0-9._-]+/', strtolower($query)) ?: [];
        $stop = ['the', 'and', 'for', 'with', 'from', 'that', 'this', 'are', 'was', 'have', 'has', 'can', 'you', 'what', 'how', 'show', 'check', 'does', 'manual'];
        $terms = array_values(array_unique(array_filter(
            $tokens,
            static fn (string $t): bool => strlen($t) >= 2 && ! in_array($t, $stop, true)
        )));
        if ($terms === []) {
            return [];
        }

        $scored = [];
        foreach ($this->readJsonIndex() as $man) {
            if ($vendorNorm !== null && $vendorNorm !== 'all' && ($man['vendor'] ?? '') !== $vendorNorm) {
                continue;
            }
            $id = (string) ($man['id'] ?? '');
            $chunksPath = $this->jsonDir.'/'.$id.'.chunks.json';
            if (! is_file($chunksPath)) {
                continue;
            }
            $raw = @file_get_contents($chunksPath);
            $chunks = is_string($raw) ? json_decode($raw, true) : null;
            if (! is_array($chunks)) {
                continue;
            }

            foreach ($chunks as $ch) {
                if (! is_array($ch) || empty($ch['content'])) {
                    continue;
                }
                $lower = strtolower((string) $ch['content']);
                $score = 0;
                foreach ($terms as $term) {
                    $hits = substr_count($lower, $term);
                    if ($hits > 0) {
                        $score += 10 + min(5, $hits);
                    }
                }
                if ($score > 0) {
                    $scored[] = [
                        'score' => $score,
                        'manual' => (string) ($man['filename'] ?? ''),
                        'vendor' => (string) ($man['vendor'] ?? ''),
                        'doc_type' => (string) ($man['doc_type'] ?? 'manual'),
                        'page' => (int) ($ch['page'] ?? 1),
                        'excerpt' => substr((string) $ch['content'], 0, 1500),
                    ];
                }
            }
        }

        usort($scored, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return array_map(static fn (array $r): array => [
            'manual' => $r['manual'],
            'vendor' => $r['vendor'],
            'doc_type' => $r['doc_type'],
            'page' => $r['page'],
            'excerpt' => $r['excerpt'],
        ], array_slice($scored, 0, $limit));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function readJsonIndex(): array
    {
        $path = $this->jsonDir.'/index.json';
        if (! is_file($path)) {
            return [];
        }
        $raw = @file_get_contents($path);
        $dec = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($dec) ? array_values(array_filter($dec, 'is_array')) : [];
    }

    /**
     * @param array<mixed> $data
     */
    private function writeJsonFile(string $path, array $data): void
    {
        $dir = dirname($path);
        if (! is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $json = json_encode($data, JSON_UNESCAPED_SLASHES);
        if ($json !== false) {
            @file_put_contents($path, $json, LOCK_EX);
            @chmod($path, 0640);
        }
    }
}
