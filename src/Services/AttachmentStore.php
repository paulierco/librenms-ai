<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use RuntimeException;
use Throwable;

/**
 * Private per-user file & PDF manual attachment store persisted under
 * `storage/app/librenms-ai/attachments/user_{id}/` (zero DB migrations).
 * Supports PDF manuals (via pdftotext + pure-PHP FlateDecode fallback),
 * plain text/config/log/CSV/JSON files, and smart chunk retrieval so large
 * vendor manuals stay within LLM context budgets.
 */
final class AttachmentStore
{
    public const MAX_FILE_BYTES = 15728640; // 15 MB
    public const MAX_FILES_PER_USER = 20;

    private const TEXT_EXTENSIONS = ['txt', 'log', 'cfg', 'conf', 'md', 'csv', 'json', 'yaml', 'yml', 'xml', 'ini', 'sh', 'py'];
    private const IMAGE_EXTENSIONS = ['png', 'jpg', 'jpeg', 'webp'];

    private readonly string $baseDir;

    public function __construct(?string $baseDir = null)
    {
        if ($baseDir !== null && $baseDir !== '') {
            $this->baseDir = rtrim($baseDir, '/');
        } elseif (function_exists('storage_path')) {
            $this->baseDir = storage_path('app/librenms-ai/attachments');
        } else {
            $this->baseDir = rtrim(sys_get_temp_dir(), '/').'/librenms-ai-attachments';
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listForUser(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        return $this->readIndex($userId);
    }

    /**
     * Stores an uploaded file for $userId, extracts searchable text chunks for PDFs/text files.
     *
     * @return array<string, mixed>
     */
    public function storeFile(int $userId, string $tmpPath, string $originalName, string $mimeType = ''): array
    {
        if ($userId <= 0) {
            throw new RuntimeException('Authenticated user required.');
        }
        if (! is_file($tmpPath) || ! is_readable($tmpPath)) {
            throw new RuntimeException('Uploaded file is not readable.');
        }
        $size = (int) filesize($tmpPath);
        if ($size <= 0 || $size > self::MAX_FILE_BYTES) {
            throw new RuntimeException('File size must be between 1 byte and 15 MB.');
        }

        $safeName = preg_replace('/[^a-zA-Z0-9._ -]/', '_', basename($originalName)) ?: 'attachment';
        $ext = strtolower(pathinfo($safeName, PATHINFO_EXTENSION));

        $kind = match (true) {
            $ext === 'pdf' => 'pdf',
            in_array($ext, self::TEXT_EXTENSIONS, true) => 'text',
            in_array($ext, self::IMAGE_EXTENSIONS, true) => 'image',
            default => throw new RuntimeException("Unsupported file type '.{$ext}'. Allowed: PDF, TXT, LOG, CFG, CONF, MD, CSV, JSON, YAML, XML, PNG, JPG, WEBP."),
        };

        $id = 'att_'.bin2hex(random_bytes(8));
        $userDir = $this->userDir($userId);
        if (! is_dir($userDir)) {
            @mkdir($userDir, 0750, true);
        }

        $extractedChars = 0;
        $chunkCount = 0;

        if ($kind === 'pdf') {
            $text = self::extractPdfText($tmpPath);
            if (trim($text) === '') {
                throw new RuntimeException('Could not extract searchable text from this PDF (it may be scanned images only). Installing poppler-utils (pdftotext) improves PDF extraction.');
            }
            $chunks = self::chunkText($text);
            $extractedChars = strlen($text);
            $chunkCount = count($chunks);
            $this->writeJson($userDir.'/'.$id.'.chunks.json', $chunks);
        } elseif ($kind === 'text') {
            $raw = (string) file_get_contents($tmpPath);
            $chunks = self::chunkText($raw);
            $extractedChars = strlen($raw);
            $chunkCount = count($chunks);
            $this->writeJson($userDir.'/'.$id.'.chunks.json', $chunks);
        } else {
            // Image: store base64 preview metadata
            $raw = (string) file_get_contents($tmpPath);
            $mime = $mimeType !== '' ? $mimeType : ('image/'.($ext === 'jpg' ? 'jpeg' : $ext));
            $this->writeJson($userDir.'/'.$id.'.img.json', [
                'mimeType' => $mime,
                'data' => base64_encode($raw),
            ]);
        }

        $meta = [
            'id' => $id,
            'name' => $safeName,
            'kind' => $kind,
            'size_bytes' => $size,
            'extracted_chars' => $extractedChars,
            'chunk_count' => $chunkCount,
            'created_at' => gmdate('c'),
        ];

        $index = $this->readIndex($userId);
        array_unshift($index, $meta);
        while (count($index) > self::MAX_FILES_PER_USER) {
            $old = array_pop($index);
            if (is_array($old) && ! empty($old['id'])) {
                $this->removeDataFiles($userId, (string) $old['id']);
            }
        }
        $this->writeJson($userDir.'/index.json', $index);

        return $meta;
    }

    public function deleteForUser(int $userId, string $attachmentId): bool
    {
        if ($userId <= 0 || ! self::isValidId($attachmentId)) {
            return false;
        }
        $index = $this->readIndex($userId);
        $before = count($index);
        $next = array_values(array_filter($index, static fn (array $a): bool => ($a['id'] ?? '') !== $attachmentId));
        if (count($next) === $before) {
            return false;
        }
        $this->removeDataFiles($userId, $attachmentId);
        $this->writeJson($this->userDir($userId).'/index.json', $next);

        return true;
    }

    /**
     * Builds a concise, query-relevant context string from the selected user attachments.
     *
     * @param array<int, string> $attachmentIds
     */
    public function buildContextForQuery(int $userId, array $attachmentIds, string $question, int $maxTotalChars = 12000): string
    {
        if ($userId <= 0 || $attachmentIds === []) {
            return '';
        }

        $indexById = [];
        foreach ($this->readIndex($userId) as $item) {
            if (! empty($item['id'])) {
                $indexById[(string) $item['id']] = $item;
            }
        }

        $qTokens = self::tokenize($question);
        $sections = [];
        $usedChars = 0;

        foreach (array_slice($attachmentIds, 0, 5) as $attId) {
            $attId = (string) $attId;
            if (! self::isValidId($attId) || ! isset($indexById[$attId])) {
                continue;
            }
            $meta = $indexById[$attId];
            $name = (string) ($meta['name'] ?? $attId);
            $kind = (string) ($meta['kind'] ?? 'text');

            if ($kind === 'image') {
                $sections[] = "[Attached Image: {$name} — note: image binary stored; describe or reference filename if needed]";
                continue;
            }

            $chunks = $this->readJson($this->userDir($userId).'/'.$attId.'.chunks.json');
            if ($chunks === []) {
                continue;
            }

            // Rank chunks by keyword overlap with question; always include chunk 0 if small
            $scored = [];
            foreach ($chunks as $idx => $chunkText) {
                $cStr = (string) $chunkText;
                $score = self::overlap($qTokens, self::tokenize($cStr));
                if ($idx === 0) {
                    $score += 0.5;
                }
                $scored[] = ['idx' => $idx, 'score' => $score, 'text' => $cStr];
            }
            usort($scored, static fn (array $a, array $b): int => ($b['score'] <=> $a['score']) ?: ($a['idx'] <=> $b['idx']));

            $picked = array_slice($scored, 0, 5);
            usort($picked, static fn (array $a, array $b): int => $a['idx'] <=> $b['idx']);

            $buf = "=== Attached Document: {$name} ({$kind}, ".count($chunks)." chunks) ===\n";
            foreach ($picked as $p) {
                $part = "--- Excerpt #".($p['idx'] + 1)." ---\n".$p['text']."\n";
                if ($usedChars + strlen($buf) + strlen($part) > $maxTotalChars) {
                    break;
                }
                $buf .= $part;
            }
            $sections[] = $buf;
            $usedChars += strlen($buf);
            if ($usedChars >= $maxTotalChars) {
                break;
            }
        }

        return implode("\n", $sections);
    }

    /**
     * Extracts text from a PDF using `pdftotext` when available, with a pure-PHP fallback.
     */
    public static function extractPdfText(string $pdfPath): string
    {
        if (function_exists('exec')) {
            $out = [];
            $rc = 1;
            @exec('which pdftotext 2>/dev/null', $out, $rc);
            if ($rc === 0 && ! empty($out[0])) {
                $tmpTxt = tempnam(sys_get_temp_dir(), 'lnms-pdf-');
                if ($tmpTxt !== false) {
                    @exec(escapeshellcmd((string) $out[0]).' -layout -nopgbrk '.escapeshellarg($pdfPath).' '.escapeshellarg($tmpTxt).' 2>/dev/null', $o2, $rc2);
                    $txt = is_file($tmpTxt) ? (string) file_get_contents($tmpTxt) : '';
                    @unlink($tmpTxt);
                    if (trim($txt) !== '') {
                        return $txt;
                    }
                }
            }
        }

        // Pure-PHP fallback: decompress FlateDecode PDF streams and pull text literals
        $raw = @file_get_contents($pdfPath);
        if (! is_string($raw) || $raw === '') {
            return '';
        }

        $extracted = [];
        if (preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $raw, $matches)) {
            foreach ($matches[1] as $stream) {
                $decoded = @gzuncompress($stream);
                if ($decoded === false) {
                    $decoded = @gzinflate($stream);
                }
                $target = is_string($decoded) ? $decoded : $stream;
                if (preg_match_all('/\(([^()\\\\]*(?:\\\\.[^()\\\\]*)*)\)\s*Tj/s', $target, $tj)) {
                    foreach ($tj[1] as $str) {
                        $extracted[] = stripcslashes($str);
                    }
                }
                if (preg_match_all('/\[(.*?)\]\s*TJ/s', $target, $tjs)) {
                    foreach ($tjs[1] as $arr) {
                        if (preg_match_all('/\(([^()\\\\]*(?:\\\\.[^()\\\\]*)*)\)/s', $arr, $inner)) {
                            $extracted[] = implode('', array_map('stripcslashes', $inner[1]));
                        }
                    }
                }
            }
        }

        $clean = preg_replace('/[^\x09\x0A\x0D\x20-\x7E]/', ' ', implode("\n", $extracted)) ?? '';

        return trim((string) preg_replace('/[ \t]{2,}/', ' ', $clean));
    }

    /**
     * Splits text into ~1,600-character chunks with slight overlap.
     *
     * @return array<int, string>
     */
    public static function chunkText(string $text, int $chunkSize = 1600, int $overlap = 200): array
    {
        $clean = trim(str_replace(["\r\n", "\r"], "\n", $text));
        if ($clean === '') {
            return [];
        }
        $len = strlen($clean);
        if ($len <= $chunkSize) {
            return [$clean];
        }

        $chunks = [];
        $pos = 0;
        $step = max(400, $chunkSize - $overlap);
        while ($pos < $len && count($chunks) < 250) {
            $chunks[] = trim(substr($clean, $pos, $chunkSize));
            $pos += $step;
        }

        return $chunks;
    }

    public static function isValidId(string $id): bool
    {
        return preg_match('/^att_[a-f0-9]{16}$/', $id) === 1;
    }

    /**
     * @return array<int, string>
     */
    private static function tokenize(string $text): array
    {
        $words = preg_split('/[^a-z0-9._-]+/i', strtolower($text)) ?: [];
        $stop = ['the', 'and', 'for', 'with', 'from', 'that', 'this', 'are', 'was', 'have', 'has', 'can', 'you', 'what', 'how', 'show', 'check'];

        return array_values(array_unique(array_filter(
            $words,
            static fn (string $w): bool => strlen($w) >= 3 && ! in_array($w, $stop, true)
        )));
    }

    /**
     * @param array<int, string> $a
     * @param array<int, string> $b
     */
    private static function overlap(array $a, array $b): float
    {
        if ($a === [] || $b === []) {
            return 0.0;
        }

        return (float) count(array_intersect($a, $b));
    }

    private function userDir(int $userId): string
    {
        return $this->baseDir.'/user_'.$userId;
    }

    private function removeDataFiles(int $userId, string $attId): void
    {
        $dir = $this->userDir($userId);
        @unlink($dir.'/'.$attId.'.chunks.json');
        @unlink($dir.'/'.$attId.'.img.json');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function readIndex(int $userId): array
    {
        $rows = $this->readJson($this->userDir($userId).'/index.json');

        return array_values(array_filter($rows, 'is_array'));
    }

    /**
     * @return array<int, mixed>
     */
    private function readJson(string $path): array
    {
        if (! is_file($path)) {
            return [];
        }
        try {
            $raw = file_get_contents($path);
            $dec = is_string($raw) ? json_decode($raw, true) : null;

            return is_array($dec) ? $dec : [];
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param array<mixed> $data
     */
    private function writeJson(string $path, array $data): void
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
