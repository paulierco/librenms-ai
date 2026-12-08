<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use PDO;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Global Knowledge & Vendor Manual Library backed by SQLite FTS5 (BM25) + Optional Local Semantic Embeddings.
 *
 * Extended in v2.15.0 with:
 *   - Hybrid keyword (FTS5/BM25) + semantic search (local Ollama/OpenAI embeddings + RRF fusion)
 *   - Optional metadata-aware reranking (OS, platform, firmware, approved status, trust tier)
 *   - OCR fallback for scanned PDFs (pdftoppm + tesseract via safe array-form proc_open)
 *   - Internal DOCX, Markdown, HTML, and PDF documentation support
 *   - Rich network metadata (vendor, os, platform, firmware, doc_type, status, version, access_level, knowledge_tier)
 *   - SHA-256 duplicate detection & automatic document version management (supersedes older versions)
 *   - Access controls for sensitive documentation (`public`, `noc`, `admin`, `restricted`)
 *   - Exact page citations (`filename (p. 347)`)
 */
final class ManualLibraryStore
{
    public const TIER_COMPANY_STANDARD = 'company_standard';
    public const TIER_VENDOR_DOC = 'vendor_doc';
    public const TIER_HISTORICAL_INCIDENT = 'historical_incident';
    public const TIER_PERSONAL_MEMORY = 'personal_memory';

    public const ACCESS_PUBLIC = 'public';
    public const ACCESS_NOC = 'noc';
    public const ACCESS_ADMIN = 'admin';
    public const ACCESS_RESTRICTED = 'restricted';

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
    public function listManuals(bool $includeRestricted = true): array
    {
        if (! $this->useSqlite) {
            $rows = $this->readJsonIndex();
            if (! $includeRestricted) {
                $rows = array_values(array_filter($rows, static fn (array $r): bool => self::isAccessAllowed((string) ($r['access_level'] ?? self::ACCESS_PUBLIC), false)));
            }

            return $rows;
        }
        try {
            $pdo = $this->pdo();
            $sql = 'SELECT id, filename, title, vendor, os, platform, firmware, doc_type, status, version, access_level, knowledge_tier, content_sha256, file_size, page_count, chunk_count, indexed_at FROM manuals';
            if (! $includeRestricted) {
                $sql .= " WHERE access_level IN ('public', 'noc')";
            }
            $sql .= ' ORDER BY vendor ASC, filename ASC';
            $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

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
            $rows = $pdo->query("SELECT vendor, COUNT(*) as manuals, SUM(page_count) as pages FROM manuals WHERE status != 'superseded' GROUP BY vendor ORDER BY manuals DESC")->fetchAll(PDO::FETCH_ASSOC);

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
     * Indexes a single PDF, DOCX, HTML, Markdown, or TXT manual into SQLite FTS5 (+ optional embeddings).
     * Supports rich network metadata, SHA-256 duplicate detection, version superseding, and access controls.
     *
     * @param array<string, mixed> $metadata Optional: os, platform, firmware, status, access_level, knowledge_tier, force, embedding_service
     * @return array<string, mixed>
     */
    public function indexFile(
        string $filePath,
        ?string $originalName = null,
        ?string $vendor = null,
        string $docType = 'auto',
        array $metadata = [],
    ): array {
        if (! is_file($filePath) || ! is_readable($filePath)) {
            throw new RuntimeException("File not found or not readable: {$filePath}");
        }

        $filename = basename($originalName ?: $filePath);
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (! in_array($ext, ['pdf', 'docx', 'html', 'htm', 'txt', 'md', 'markdown', 'log', 'cfg', 'conf'], true)) {
            throw new RuntimeException("Unsupported manual format '.{$ext}'. Supported: PDF, DOCX, MD, HTML, TXT.");
        }

        $size = (int) filesize($filePath);
        $contentHash = (string) (@hash_file('sha256', $filePath) ?: sha1($filename.'|'.$size));
        $force = ! empty($metadata['force']);

        // Exact content duplicate detection
        if (! $force) {
            $dup = $this->findByContentHash($contentHash);
            if ($dup !== null) {
                $dup['duplicate'] = true;

                return $dup;
            }
        }

        $detectedVendor = self::normalizeVendor($vendor ?: self::detectVendorFromFilename($filename));
        $detectedOs = trim((string) ($metadata['os'] ?? '')) ?: self::detectOsFromFilename($filename);
        $detectedPlatform = trim((string) ($metadata['platform'] ?? '')) ?: self::detectPlatformFromFilename($filename);
        $detectedFirmware = trim((string) ($metadata['firmware'] ?? '')) ?: self::detectFirmwareFromFilename($filename);
        $detectedType = self::normalizeDocType($docType === 'auto' ? self::detectDocTypeFromFilename($filename) : $docType);
        $status = self::normalizeStatus((string) ($metadata['status'] ?? 'approved'));
        $accessLevel = self::normalizeAccessLevel((string) ($metadata['access_level'] ?? self::ACCESS_PUBLIC));
        $knowledgeTier = self::normalizeKnowledgeTier((string) ($metadata['knowledge_tier'] ?? self::TIER_VENDOR_DOC));

        // Extract page-aware text by format
        $pages = match ($ext) {
            'pdf' => self::extractPdfPages($filePath),
            'docx' => self::extractDocxPages($filePath),
            'html', 'htm' => self::extractHtmlPages($filePath),
            default => [1 => (string) file_get_contents($filePath)],
        };

        $nonEmptyPages = array_filter($pages, static fn (string $p): bool => trim($p) !== '');
        if ($nonEmptyPages === []) {
            throw new RuntimeException("No searchable text could be extracted from '{$filename}'. Install 'poppler-utils' (pdftotext) or 'tesseract-ocr' for scanned PDFs.");
        }

        $id = 'man_'.substr(sha1($filename.'|'.$size.'|'.$contentHash), 0, 14);
        $title = pathinfo($filename, PATHINFO_FILENAME);
        $now = gmdate('c');

        /** @var EmbeddingService|null $embedSvc */
        $embedSvc = ($metadata['embedding_service'] ?? null) instanceof EmbeddingService
            ? $metadata['embedding_service']
            : null;

        if (! $this->useSqlite) {
            $index = $this->readJsonIndex();
            $version = 1;
            foreach ($index as &$existing) {
                if (
                    strcasecmp((string) ($existing['title'] ?? ''), $title) === 0
                    && ($existing['vendor'] ?? '') === $detectedVendor
                    && ($existing['os'] ?? '') === $detectedOs
                    && ($existing['id'] ?? '') !== $id
                ) {
                    $version = max($version, ((int) ($existing['version'] ?? 1)) + 1);
                    $existing['status'] = 'superseded';
                }
            }
            unset($existing);

            $chunks = [];
            foreach ($pages as $pageNum => $pageText) {
                $trimmed = trim($pageText);
                if ($trimmed === '') {
                    continue;
                }
                foreach (AttachmentStore::chunkText($trimmed, 1500, 180) as $chunkText) {
                    $vec = ($embedSvc !== null && $embedSvc->isConfigured() && count($chunks) < 60) ? $embedSvc->embed($chunkText) : null;
                    $chunks[] = ['page' => (int) $pageNum, 'content' => $chunkText, 'embedding' => $vec];
                }
            }
            $meta = [
                'id' => $id,
                'filename' => $filename,
                'title' => $title,
                'vendor' => $detectedVendor,
                'os' => $detectedOs,
                'platform' => $detectedPlatform,
                'firmware' => $detectedFirmware,
                'doc_type' => $detectedType,
                'status' => $status,
                'version' => $version,
                'access_level' => $accessLevel,
                'knowledge_tier' => $knowledgeTier,
                'content_sha256' => $contentHash,
                'file_size' => $size,
                'page_count' => count($pages),
                'chunk_count' => count($chunks),
                'indexed_at' => $now,
                'duplicate' => false,
            ];
            if (! is_dir($this->jsonDir)) {
                @mkdir($this->jsonDir, 0750, true);
            }
            $this->writeJsonFile($this->jsonDir.'/'.$id.'.chunks.json', $chunks);
            $index = array_values(array_filter($index, static fn (array $m): bool => ($m['id'] ?? '') !== $id));
            $index[] = $meta;
            usort($index, static fn (array $a, array $b): int => strcmp((string) ($a['vendor'] ?? ''), (string) ($b['vendor'] ?? '')) ?: strcmp((string) ($a['filename'] ?? ''), (string) ($b['filename'] ?? '')));
            $this->writeJsonFile($this->jsonDir.'/index.json', $index);

            return $meta;
        }

        $pdo = $this->pdo();
        $pdo->beginTransaction();
        try {
            // Document version management: supersede older versions of same title + vendor + os
            $verStmt = $pdo->prepare('SELECT MAX(version) FROM manuals WHERE LOWER(title) = LOWER(?) AND vendor = ? AND os = ? AND id != ?');
            $verStmt->execute([$title, $detectedVendor, $detectedOs, $id]);
            $prevMax = (int) ($verStmt->fetchColumn() ?: 0);
            $version = $prevMax + 1;
            if ($prevMax > 0) {
                $pdo->prepare("UPDATE manuals SET status = 'superseded' WHERE LOWER(title) = LOWER(?) AND vendor = ? AND os = ? AND id != ?")
                    ->execute([$title, $detectedVendor, $detectedOs, $id]);
            }

            // Remove existing version of same ID if re-indexing
            $this->deleteManualInTx($pdo, $id);

            $insertChunk = $pdo->prepare('INSERT INTO manual_chunks (manual_id, page_num, chunk_index, content, embedding) VALUES (?, ?, ?, ?, ?)');
            $insertFts = $pdo->prepare('INSERT INTO manual_chunks_fts (rowid, content, manual_id, page_num) VALUES (?, ?, ?, ?)');

            $chunkCount = 0;
            foreach ($pages as $pageNum => $pageText) {
                $trimmed = trim($pageText);
                if ($trimmed === '') {
                    continue;
                }
                foreach (AttachmentStore::chunkText($trimmed, 1500, 180) as $cIdx => $chunkText) {
                    $vecJson = null;
                    if ($embedSvc !== null && $embedSvc->isConfigured() && $chunkCount < 80) {
                        $vec = $embedSvc->embed($chunkText);
                        if ($vec !== null) {
                            $vecJson = json_encode($vec);
                        }
                    }
                    $insertChunk->execute([$id, (int) $pageNum, (int) $cIdx, $chunkText, $vecJson]);
                    $rowId = (int) $pdo->lastInsertId();
                    $insertFts->execute([$rowId, $chunkText, $id, (int) $pageNum]);
                    $chunkCount++;
                }
            }

            $stmt = $pdo->prepare(
                'INSERT INTO manuals (id, filename, title, vendor, os, platform, firmware, doc_type, status, version, access_level, knowledge_tier, content_sha256, file_size, page_count, chunk_count, indexed_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $id, $filename, $title, $detectedVendor, $detectedOs, $detectedPlatform, $detectedFirmware,
                $detectedType, $status, $version, $accessLevel, $knowledgeTier, $contentHash,
                $size, count($pages), $chunkCount, $now,
            ]);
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
            'os' => $detectedOs,
            'platform' => $detectedPlatform,
            'firmware' => $detectedFirmware,
            'doc_type' => $detectedType,
            'status' => $status,
            'version' => $version,
            'access_level' => $accessLevel,
            'knowledge_tier' => $knowledgeTier,
            'content_sha256' => $contentHash,
            'file_size' => $size,
            'page_count' => count($pages),
            'chunk_count' => $chunkCount,
            'indexed_at' => $now,
            'duplicate' => false,
        ];
    }

    /**
     * Scans a local directory (e.g. /tmp/manuals) and indexes all PDF/DOCX/MD/HTML/TXT files.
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
            if (! in_array($ext, ['pdf', 'docx', 'html', 'htm', 'txt', 'md', 'markdown'], true)) {
                continue;
            }
            $fname = $file->getFilename();
            $key = $fname.'|'.$file->getSize();
            if (! $force && isset($existing[$key])) {
                $skipped[] = $fname;
                continue;
            }

            try {
                $res = $this->indexFile(
                    filePath: $file->getPathname(),
                    originalName: $fname,
                    vendor: $vendorOverride,
                    docType: 'auto',
                    metadata: ['force' => $force],
                );
                if (! empty($res['duplicate'])) {
                    $skipped[] = $fname.' (duplicate content)';
                } else {
                    $indexed[] = $res;
                }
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
     * Hybrid search (FTS5/BM25 + optional local semantic embeddings via RRF) with
     * metadata filtering (vendor, os, platform, firmware, knowledge_tier), access control,
     * metadata-aware reranking, and exact page citations.
     *
     * @param array<string, mixed> $filters Optional: os, platform, firmware, knowledge_tier, include_superseded, is_admin, rerank, embedding_service
     * @return array<int, array<string, mixed>>
     */
    public function search(string $query, ?string $vendor = null, int $limit = 6, array $filters = []): array
    {
        $limit = max(1, min(12, $limit));
        $vendorNorm = ($vendor !== null && trim($vendor) !== '') ? self::normalizeVendor($vendor) : null;
        $osFilter = trim((string) ($filters['os'] ?? ''));
        $platformFilter = trim((string) ($filters['platform'] ?? ''));
        $firmwareFilter = trim((string) ($filters['firmware'] ?? ''));
        $tierFilter = trim((string) ($filters['knowledge_tier'] ?? ''));
        $includeSuperseded = ! empty($filters['include_superseded']);
        $isAdmin = array_key_exists('is_admin', $filters) ? (bool) $filters['is_admin'] : true;
        $useRerank = array_key_exists('rerank', $filters) ? (bool) $filters['rerank'] : true;

        if (! $this->useSqlite) {
            $hits = $this->searchJsonFallback($query, $vendorNorm, $limit * 2, $osFilter, $platformFilter, $firmwareFilter, $tierFilter, $includeSuperseded, $isAdmin);

            return array_slice($useRerank ? EmbeddingService::rerank($hits, $query, $filters) : $hits, 0, $limit);
        }

        $pdo = $this->pdo();
        $bm25Hits = [];
        $ftsQuery = self::buildFtsQuery($query);

        if ($ftsQuery !== '') {
            $sql = 'SELECT c.id AS chunk_id, c.content, c.page_num, m.filename, m.vendor, m.os, m.platform, m.firmware, m.doc_type, m.status, m.version, m.access_level, m.knowledge_tier, bm25(manual_chunks_fts) AS rank
                    FROM manual_chunks_fts
                    JOIN manual_chunks c ON c.id = manual_chunks_fts.rowid
                    JOIN manuals m ON m.id = c.manual_id
                    WHERE manual_chunks_fts MATCH :q';
            $params = [':q' => $ftsQuery];

            if ($vendorNorm !== null && $vendorNorm !== 'all') {
                $sql .= ' AND m.vendor = :v';
                $params[':v'] = $vendorNorm;
            }
            if ($osFilter !== '') {
                $sql .= ' AND LOWER(m.os) = LOWER(:os)';
                $params[':os'] = $osFilter;
            }
            if ($platformFilter !== '') {
                $sql .= ' AND LOWER(m.platform) LIKE LOWER(:plat)';
                $params[':plat'] = '%'.$platformFilter.'%';
            }
            if ($firmwareFilter !== '') {
                $sql .= ' AND LOWER(m.firmware) LIKE LOWER(:fw)';
                $params[':fw'] = '%'.$firmwareFilter.'%';
            }
            if ($tierFilter !== '') {
                $sql .= ' AND m.knowledge_tier = :tier';
                $params[':tier'] = $tierFilter;
            }
            if (! $includeSuperseded) {
                $sql .= " AND m.status != 'superseded'";
            }
            if (! $isAdmin) {
                $sql .= " AND m.access_level IN ('public', 'noc')";
            }
            $sql .= ' ORDER BY rank ASC LIMIT '.(int) ($limit * 2);

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if ($rows === [] && str_contains($ftsQuery, ' AND ')) {
                $params[':q'] = str_replace(' AND ', ' OR ', $ftsQuery);
                $stmt->execute($params);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }

            foreach ((is_array($rows) ? $rows : []) as $r) {
                $bm25Hits[] = self::formatSearchHit($r);
            }
        }

        // Optional semantic vector search + RRF hybrid fusion
        $semanticHits = [];
        /** @var EmbeddingService|null $embedSvc */
        $embedSvc = ($filters['embedding_service'] ?? null) instanceof EmbeddingService
            ? $filters['embedding_service']
            : null;
        if ($embedSvc !== null && $embedSvc->isConfigured()) {
            $qVec = $embedSvc->embed($query);
            if ($qVec !== null) {
                $semanticHits = $this->searchSemanticSqlite($pdo, $qVec, $vendorNorm, $osFilter, $tierFilter, $includeSuperseded, $isAdmin, $limit * 2);
            }
        }

        $combined = $semanticHits !== []
            ? EmbeddingService::hybridFuse($bm25Hits, $semanticHits)
            : $bm25Hits;

        if ($useRerank && $combined !== []) {
            $combined = EmbeddingService::rerank($combined, $query, [
                'os' => $osFilter,
                'platform' => $platformFilter,
                'firmware' => $firmwareFilter,
            ]);
        }

        return array_slice($combined, 0, $limit);
    }

    /**
     * Extracts PDF text split into 1-indexed pages (preserving exact page numbers).
     * Automatically falls back to OCR (`pdftoppm` + `tesseract`, array-form proc_open)
     * when a PDF appears to be scanned (no selectable text layer).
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
                    if (strlen(trim($raw)) >= 40) {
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
        if (strlen(trim($fallback)) >= 40) {
            return [1 => $fallback];
        }

        // Scanned PDF OCR fallback (safe array-form proc_open, bounded to first 30 pages)
        $ocrPages = self::ocrPdfPages($pdfPath, 30);
        if ($ocrPages !== []) {
            return $ocrPages;
        }

        return $fallback !== '' ? [1 => $fallback] : [];
    }

    /**
     * Pure-PHP DOCX page-aware text extractor using ZipArchive.
     *
     * @return array<int, string>
     */
    public static function extractDocxPages(string $docxPath): array
    {
        if (! class_exists(ZipArchive::class)) {
            return [];
        }
        $zip = new ZipArchive();
        if ($zip->open($docxPath) !== true) {
            return [];
        }
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();
        if (! is_string($xml) || trim($xml) === '') {
            return [];
        }

        // Split on explicit Word page breaks or rendered page breaks
        $xml = (string) preg_replace('/<w:br[^>]*w:type="page"[^>]*\/>|<w:lastRenderedPageBreak\s*\/>/i', "\f", $xml);
        $xml = (string) preg_replace('/<\/w:p>/i', "\n", $xml);
        $xml = (string) preg_replace('/<w:tab\s*\/>/i', "\t", $xml);

        $rawPages = explode("\f", $xml);
        $pages = [];
        foreach ($rawPages as $idx => $chunk) {
            $text = html_entity_decode(strip_tags($chunk), ENT_QUOTES | ENT_XML1, 'UTF-8');
            $text = trim((string) preg_replace("/\n{3,}/", "\n\n", $text));
            if ($text !== '') {
                $pages[$idx + 1] = $text;
            }
        }

        return $pages;
    }

    /**
     * Pure-PHP HTML documentation extractor (strips scripts/styles cleanly).
     *
     * @return array<int, string>
     */
    public static function extractHtmlPages(string $htmlPath): array
    {
        $raw = @file_get_contents($htmlPath);
        if (! is_string($raw) || trim($raw) === '') {
            return [];
        }
        $clean = (string) preg_replace('/<(script|style|noscript)\b[^>]*>[\s\S]*?<\/\1>/i', ' ', $raw);
        $clean = (string) preg_replace('/<\/(p|div|h[1-6]|li|tr|br)>/i', "\n", $clean);
        $text = html_entity_decode(strip_tags($clean), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim((string) preg_replace("/[ \t]+/", ' ', (string) preg_replace("/\n{3,}/", "\n\n", $text)));

        return $text !== '' ? [1 => $text] : [];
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

    public static function detectOsFromFilename(string $filename): string
    {
        $n = strtolower($filename);

        return match (true) {
            str_contains($n, 'aos8') || str_contains($n, 'aos-8') || str_contains($n, 'aos_8') || str_contains($n, 'os6860') || str_contains($n, 'os6900') || str_contains($n, 'os6560') => 'AOS8',
            str_contains($n, 'aos6') || str_contains($n, 'aos-6') || str_contains($n, 'aos_6') || str_contains($n, 'os6450') || str_contains($n, 'os6850') => 'AOS6',
            str_contains($n, 'aos-cx') || str_contains($n, 'aoscx') => 'AOS-CX',
            str_contains($n, 'vrp') => 'VRP',
            str_contains($n, 'nxos') || str_contains($n, 'nx-os') => 'NX-OS',
            str_contains($n, 'ios-xe') || str_contains($n, 'iosxe') => 'IOS-XE',
            str_contains($n, 'fortios') => 'FortiOS',
            default => '',
        };
    }

    public static function detectPlatformFromFilename(string $filename): string
    {
        if (preg_match('/(?<![A-Za-z0-9])(OS\d{4}[A-Z0-9-]*|CX\d{4}[A-Z0-9-]*|CE\d{4}[A-Z0-9-]*|C\d{4}[A-Z0-9-]*|FG-\d+[A-Z]?)(?![A-Za-z0-9])/i', $filename, $m) === 1) {
            return strtoupper($m[1]);
        }

        return '';
    }

    public static function detectFirmwareFromFilename(string $filename): string
    {
        if (preg_match('/(?<![A-Za-z0-9])(\d+\.\d+(?:\.\d+|\.x)?(?:\.R\d+)?)(?![A-Za-z0-9])/i', $filename, $m) === 1) {
            return $m[1];
        }

        return '';
    }

    public static function detectDocTypeFromFilename(string $filename): string
    {
        $n = strtolower($filename);

        return match (true) {
            str_contains($n, 'release note') || str_contains($n, 'release_note') || str_contains($n, 'release-note') || str_contains($n, 'changelog') || str_contains($n, 'change log') || preg_match('/\brn\b/', $n) === 1 => 'release_notes',
            str_contains($n, 'cli') || str_contains($n, 'command') => 'cli_guide',
            str_contains($n, 'hardware') || str_contains($n, 'datasheet') || str_contains($n, 'specification') || str_contains($n, 'specs') => 'hardware_guide',
            str_contains($n, 'troubleshoot') => 'troubleshooting',
            str_contains($n, 'standard') || str_contains($n, 'policy') || str_contains($n, 'sop') || str_contains($n, 'baseline') => 'company_standard',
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

    public static function normalizeStatus(string $status): string
    {
        $s = strtolower(trim($status));

        return in_array($s, ['approved', 'draft', 'deprecated', 'superseded'], true) ? $s : 'approved';
    }

    public static function normalizeAccessLevel(string $level): string
    {
        $l = strtolower(trim($level));

        return in_array($l, [self::ACCESS_PUBLIC, self::ACCESS_NOC, self::ACCESS_ADMIN, self::ACCESS_RESTRICTED], true)
            ? $l
            : self::ACCESS_PUBLIC;
    }

    public static function normalizeKnowledgeTier(string $tier): string
    {
        $t = strtolower(trim($tier));

        return in_array($t, [self::TIER_COMPANY_STANDARD, self::TIER_VENDOR_DOC, self::TIER_HISTORICAL_INCIDENT, self::TIER_PERSONAL_MEMORY], true)
            ? $t
            : self::TIER_VENDOR_DOC;
    }

    public static function isAccessAllowed(string $accessLevel, bool $isAdmin): bool
    {
        if ($isAdmin) {
            return true;
        }

        return in_array(strtolower($accessLevel), [self::ACCESS_PUBLIC, self::ACCESS_NOC], true);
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

    /**
     * Optional OCR fallback for scanned PDFs using pdftoppm + tesseract (safe array-form proc_open).
     *
     * @return array<int, string>
     */
    private static function ocrPdfPages(string $pdfPath, int $maxPages = 30): array
    {
        if (! function_exists('proc_open')) {
            return [];
        }
        $check = @proc_open(['which', 'tesseract'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $cp);
        if (! is_resource($check)) {
            return [];
        }
        fclose($cp[1]);
        fclose($cp[2]);
        if (proc_close($check) !== 0) {
            return [];
        }

        $tmpDir = sys_get_temp_dir().'/lnms-ocr-'.bin2hex(random_bytes(4));
        if (! @mkdir($tmpDir, 0700, true)) {
            return [];
        }

        $pages = [];
        try {
            $ppm = @proc_open(['pdftoppm', '-png', '-r', '200', '-f', '1', '-l', (string) $maxPages, $pdfPath, $tmpDir.'/page'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp);
            if (! is_resource($ppm)) {
                return [];
            }
            fclose($pp[1]);
            fclose($pp[2]);
            proc_close($ppm);

            $imgs = glob($tmpDir.'/page-*.png') ?: [];
            sort($imgs);
            foreach ($imgs as $idx => $imgPath) {
                $tess = @proc_open(['tesseract', $imgPath, 'stdout', '--psm', '6'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tp);
                if (is_resource($tess)) {
                    $txt = (string) stream_get_contents($tp[1]);
                    fclose($tp[1]);
                    fclose($tp[2]);
                    proc_close($tess);
                    if (trim($txt) !== '') {
                        $pages[$idx + 1] = trim($txt);
                    }
                }
            }
        } finally {
            foreach (glob($tmpDir.'/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($tmpDir);
        }

        return $pages;
    }

    /**
     * @param array<int, float> $queryVec
     * @return array<int, array<string, mixed>>
     */
    private function searchSemanticSqlite(
        PDO $pdo,
        array $queryVec,
        ?string $vendorNorm,
        string $osFilter,
        string $tierFilter,
        bool $includeSuperseded,
        bool $isAdmin,
        int $limit
    ): array {
        $sql = 'SELECT c.content, c.page_num, c.embedding, m.filename, m.vendor, m.os, m.platform, m.firmware, m.doc_type, m.status, m.version, m.access_level, m.knowledge_tier
                FROM manual_chunks c
                JOIN manuals m ON m.id = c.manual_id
                WHERE c.embedding IS NOT NULL';
        $params = [];
        if ($vendorNorm !== null && $vendorNorm !== 'all') {
            $sql .= ' AND m.vendor = :v';
            $params[':v'] = $vendorNorm;
        }
        if ($osFilter !== '') {
            $sql .= ' AND LOWER(m.os) = LOWER(:os)';
            $params[':os'] = $osFilter;
        }
        if ($tierFilter !== '') {
            $sql .= ' AND m.knowledge_tier = :tier';
            $params[':tier'] = $tierFilter;
        }
        if (! $includeSuperseded) {
            $sql .= " AND m.status != 'superseded'";
        }
        if (! $isAdmin) {
            $sql .= " AND m.access_level IN ('public', 'noc')";
        }
        $sql .= ' LIMIT 1000';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $scored = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $vec = json_decode((string) ($r['embedding'] ?? ''), true);
            if (! is_array($vec) || $vec === []) {
                continue;
            }
            $sim = EmbeddingService::cosineSimilarity($queryVec, $vec);
            if ($sim >= 0.25) {
                $hit = self::formatSearchHit($r);
                $hit['semantic_score'] = round($sim, 4);
                $scored[] = $hit;
            }
        }
        usort($scored, static fn (array $a, array $b): int => ($b['semantic_score'] ?? 0.0) <=> ($a['semantic_score'] ?? 0.0));

        return array_slice($scored, 0, $limit);
    }

    /** @return array<string, mixed>|null */
    private function findByContentHash(string $sha256): ?array
    {
        if (! $this->useSqlite) {
            foreach ($this->readJsonIndex() as $m) {
                if (($m['content_sha256'] ?? '') === $sha256) {
                    return $m;
                }
            }

            return null;
        }
        try {
            $stmt = $this->pdo()->prepare('SELECT * FROM manuals WHERE content_sha256 = ? LIMIT 1');
            $stmt->execute([$sha256]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? $row : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private static function formatSearchHit(array $r): array
    {
        $manual = (string) ($r['filename'] ?? '');
        $page = (int) ($r['page_num'] ?? ($r['page'] ?? 1));

        return [
            'manual' => $manual,
            'citation' => "{$manual} (p. {$page})",
            'vendor' => (string) ($r['vendor'] ?? ''),
            'os' => (string) ($r['os'] ?? ''),
            'platform' => (string) ($r['platform'] ?? ''),
            'firmware' => (string) ($r['firmware'] ?? ''),
            'doc_type' => (string) ($r['doc_type'] ?? 'manual'),
            'status' => (string) ($r['status'] ?? 'approved'),
            'version' => (int) ($r['version'] ?? 1),
            'access_level' => (string) ($r['access_level'] ?? self::ACCESS_PUBLIC),
            'knowledge_tier' => (string) ($r['knowledge_tier'] ?? self::TIER_VENDOR_DOC),
            'page' => $page,
            'excerpt' => substr((string) ($r['content'] ?? ($r['excerpt'] ?? '')), 0, 1500),
        ];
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
            "CREATE TABLE IF NOT EXISTS manuals (
                id TEXT PRIMARY KEY,
                filename TEXT NOT NULL,
                title TEXT NOT NULL,
                vendor TEXT NOT NULL,
                os TEXT NOT NULL DEFAULT '',
                platform TEXT NOT NULL DEFAULT '',
                firmware TEXT NOT NULL DEFAULT '',
                doc_type TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'approved',
                version INTEGER NOT NULL DEFAULT 1,
                access_level TEXT NOT NULL DEFAULT 'public',
                knowledge_tier TEXT NOT NULL DEFAULT 'vendor_doc',
                content_sha256 TEXT NOT NULL DEFAULT '',
                file_size INTEGER NOT NULL,
                page_count INTEGER NOT NULL,
                chunk_count INTEGER NOT NULL,
                indexed_at TEXT NOT NULL
            )"
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS manual_chunks (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                manual_id TEXT NOT NULL,
                page_num INTEGER NOT NULL,
                chunk_index INTEGER NOT NULL,
                content TEXT NOT NULL,
                embedding TEXT NULL
            )'
        );

        // Seamless backward-compatible schema upgrade for pre-v2.15.0 SQLite databases
        $this->ensureColumn($pdo, 'manuals', 'os', "TEXT NOT NULL DEFAULT ''");
        $this->ensureColumn($pdo, 'manuals', 'platform', "TEXT NOT NULL DEFAULT ''");
        $this->ensureColumn($pdo, 'manuals', 'firmware', "TEXT NOT NULL DEFAULT ''");
        $this->ensureColumn($pdo, 'manuals', 'status', "TEXT NOT NULL DEFAULT 'approved'");
        $this->ensureColumn($pdo, 'manuals', 'version', 'INTEGER NOT NULL DEFAULT 1');
        $this->ensureColumn($pdo, 'manuals', 'access_level', "TEXT NOT NULL DEFAULT 'public'");
        $this->ensureColumn($pdo, 'manuals', 'knowledge_tier', "TEXT NOT NULL DEFAULT 'vendor_doc'");
        $this->ensureColumn($pdo, 'manuals', 'content_sha256', "TEXT NOT NULL DEFAULT ''");
        $this->ensureColumn($pdo, 'manual_chunks', 'embedding', 'TEXT NULL');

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

    private function ensureColumn(PDO $pdo, string $table, string $column, string $definition): void
    {
        $cols = $pdo->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_COLUMN, 1);
        if (is_array($cols) && ! in_array($column, $cols, true)) {
            $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
        }
    }

    /**
     * Pure-PHP full-text search fallback when pdo_sqlite is not installed.
     *
     * @return array<int, array<string, mixed>>
     */
    private function searchJsonFallback(
        string $query,
        ?string $vendorNorm,
        int $limit,
        string $osFilter = '',
        string $platformFilter = '',
        string $firmwareFilter = '',
        string $tierFilter = '',
        bool $includeSuperseded = false,
        bool $isAdmin = true
    ): array {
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
            if ($osFilter !== '' && strcasecmp((string) ($man['os'] ?? ''), $osFilter) !== 0) {
                continue;
            }
            if ($platformFilter !== '' && ! str_contains(strtolower((string) ($man['platform'] ?? '')), strtolower($platformFilter))) {
                continue;
            }
            if ($firmwareFilter !== '' && ! str_contains(strtolower((string) ($man['firmware'] ?? '')), strtolower($firmwareFilter))) {
                continue;
            }
            if ($tierFilter !== '' && ($man['knowledge_tier'] ?? '') !== $tierFilter) {
                continue;
            }
            if (! $includeSuperseded && ($man['status'] ?? 'approved') === 'superseded') {
                continue;
            }
            if (! self::isAccessAllowed((string) ($man['access_level'] ?? self::ACCESS_PUBLIC), $isAdmin)) {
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
                    $hit = self::formatSearchHit(array_merge($man, ['page_num' => (int) ($ch['page'] ?? 1), 'content' => (string) $ch['content']]));
                    $hit['score'] = $score;
                    $scored[] = $hit;
                }
            }
        }

        usort($scored, static fn (array $a, array $b): int => ($b['score'] ?? 0) <=> ($a['score'] ?? 0));

        return array_slice($scored, 0, $limit);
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
