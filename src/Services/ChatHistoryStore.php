<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use Throwable;

/**
 * Per-user conversation history store persisted under Laravel's storage directory
 * (`storage/app/librenms-ai/users/{user_id}.json`). Strictly isolated per LibreNMS
 * user_id so conversations are never shared between users, with zero DB migrations.
 */
final class ChatHistoryStore
{
    private const MAX_CONVERSATIONS = 30;
    private const MAX_MESSAGES_PER_CONVERSATION = 60;

    private readonly string $baseDir;

    public function __construct(?string $baseDir = null)
    {
        if ($baseDir !== null && $baseDir !== '') {
            $this->baseDir = rtrim($baseDir, '/');
        } elseif (function_exists('storage_path')) {
            $this->baseDir = storage_path('app/librenms-ai/users');
        } else {
            $this->baseDir = rtrim(sys_get_temp_dir(), '/').'/librenms-ai-users';
        }
    }

    /**
     * Lists conversation summaries (pinned first, then newest first) for the given user.
     * Supports optional case-insensitive search across titles and message contents.
     *
     * @return array<int, array{id: string, title: string, updated_at: string, message_count: int, pinned: bool}>
     */
    public function listForUser(int $userId, string $search = ''): array
    {
        if ($userId <= 0) {
            return [];
        }

        $convs = $this->readUserFile($userId);
        $needle = strtolower(trim($search));
        if ($needle !== '') {
            $convs = array_values(array_filter($convs, static function (array $c) use ($needle): bool {
                if (str_contains(strtolower((string) ($c['title'] ?? '')), $needle)) {
                    return true;
                }
                foreach ((array) ($c['messages'] ?? []) as $m) {
                    if (is_array($m) && str_contains(strtolower((string) ($m['content'] ?? '')), $needle)) {
                        return true;
                    }
                }

                return false;
            }));
        }

        usort($convs, static function (array $a, array $b): int {
            $pinCmp = ((int) ! empty($b['pinned'])) <=> ((int) ! empty($a['pinned']));
            if ($pinCmp !== 0) {
                return $pinCmp;
            }

            return strcmp((string) ($b['updated_at'] ?? ''), (string) ($a['updated_at'] ?? ''));
        });

        return array_map(static fn (array $c): array => [
            'id' => (string) ($c['id'] ?? ''),
            'title' => (string) ($c['title'] ?? 'Untitled chat'),
            'updated_at' => (string) ($c['updated_at'] ?? ''),
            'message_count' => is_array($c['messages'] ?? null) ? count($c['messages']) : 0,
            'pinned' => ! empty($c['pinned']),
        ], $convs);
    }

    /**
     * Toggles pinned state for a user's conversation. Returns new pinned state or null if not found.
     */
    public function togglePinForUser(int $userId, string $conversationId): ?bool
    {
        if ($userId <= 0 || ! self::isValidId($conversationId)) {
            return null;
        }

        $convs = $this->readUserFile($userId);
        $newState = null;
        foreach ($convs as &$c) {
            if (($c['id'] ?? '') === $conversationId) {
                $newState = empty($c['pinned']);
                $c['pinned'] = $newState;
                break;
            }
        }
        unset($c);

        if ($newState === null) {
            return null;
        }

        $this->writeUserFile($userId, $convs);

        return $newState;
    }

    /**
     * Returns a single conversation owned by the given user, or null if not found.
     *
     * @return array<string, mixed>|null
     */
    public function getForUser(int $userId, string $conversationId): ?array
    {
        if ($userId <= 0 || ! self::isValidId($conversationId)) {
            return null;
        }

        foreach ($this->readUserFile($userId) as $conv) {
            if (($conv['id'] ?? '') === $conversationId) {
                return $conv;
            }
        }

        return null;
    }

    /**
     * Appends a user question + assistant reply to an existing or newly created conversation.
     *
     * @param array<int, array<string, mixed>> $toolsUsed
     * @param array<int, array<string, mixed>> $images
     * @return array{id: string, title: string, updated_at: string}
     */
    public function appendExchange(
        int $userId,
        ?string $conversationId,
        string $userMessage,
        string $assistantReply,
        array $toolsUsed = [],
        array $images = [],
        string $meta = '',
    ): array {
        $convs = $this->readUserFile($userId);
        $now = gmdate('c');
        $targetId = ($conversationId !== null && self::isValidId($conversationId))
            ? $conversationId
            : 'c_'.bin2hex(random_bytes(8));

        // Cap stored images to keep per-user JSON files lightweight
        $safeImages = [];
        foreach (array_slice($images, 0, 3) as $img) {
            if (is_array($img) && ! empty($img['data']) && strlen((string) $img['data']) <= 350000) {
                $safeImages[] = [
                    'tool' => (string) ($img['tool'] ?? ''),
                    'mimeType' => (string) ($img['mimeType'] ?? 'image/png'),
                    'data' => (string) $img['data'],
                ];
            }
        }

        $safeTools = [];
        foreach (array_slice($toolsUsed, 0, 20) as $t) {
            if (! is_array($t)) {
                continue;
            }
            $safeTools[] = [
                'name' => (string) ($t['name'] ?? ''),
                'arguments' => is_array($t['arguments'] ?? null) ? $t['arguments'] : [],
                'duration_ms' => (int) ($t['duration_ms'] ?? 0),
                'is_error' => ! empty($t['is_error']),
                'truncated' => ! empty($t['truncated']),
            ];
        }

        $foundIdx = null;
        foreach ($convs as $idx => $c) {
            if (($c['id'] ?? '') === $targetId) {
                $foundIdx = $idx;
                break;
            }
        }

        if ($foundIdx === null) {
            $title = self::makeTitle($userMessage);
            $conv = [
                'id' => $targetId,
                'title' => $title,
                'created_at' => $now,
                'updated_at' => $now,
                'messages' => [],
            ];
        } else {
            $conv = $convs[$foundIdx];
            unset($convs[$foundIdx]);
            $conv['updated_at'] = $now;
            if (empty($conv['title'])) {
                $conv['title'] = self::makeTitle($userMessage);
            }
            if (! is_array($conv['messages'] ?? null)) {
                $conv['messages'] = [];
            }
        }

        $conv['messages'][] = [
            'role' => 'user',
            'content' => $userMessage,
            'timestamp' => $now,
        ];
        $conv['messages'][] = [
            'role' => 'assistant',
            'content' => $assistantReply,
            'tools' => $safeTools,
            'images' => $safeImages,
            'meta' => $meta,
            'timestamp' => $now,
        ];

        if (count($conv['messages']) > self::MAX_MESSAGES_PER_CONVERSATION) {
            $conv['messages'] = array_slice($conv['messages'], -self::MAX_MESSAGES_PER_CONVERSATION);
        }

        // Put updated conversation at the top and enforce max conversation count & retention
        $convs = array_values($convs);
        array_unshift($convs, $conv);
        $maxConvs = max(5, min(100, (int) SettingsStore::get('history_max_conversations', self::MAX_CONVERSATIONS)));
        $retentionDays = max(0, (int) SettingsStore::get('history_retention_days', 0));
        if ($retentionDays > 0) {
            $cutoff = time() - ($retentionDays * 86400);
            $convs = array_values(array_filter($convs, static function (array $c) use ($cutoff): bool {
                if (! empty($c['pinned'])) {
                    return true;
                }
                $ts = strtotime((string) ($c['updated_at'] ?? ''));

                return $ts === false || $ts >= $cutoff;
            }));
        }
        if (count($convs) > $maxConvs) {
            $convs = array_slice($convs, 0, $maxConvs);
        }

        $this->writeUserFile($userId, $convs);

        return [
            'id' => (string) $conv['id'],
            'title' => (string) $conv['title'],
            'updated_at' => $now,
        ];
    }

    public function deleteForUser(int $userId, string $conversationId): bool
    {
        if ($userId <= 0 || ! self::isValidId($conversationId)) {
            return false;
        }

        $convs = $this->readUserFile($userId);
        $before = count($convs);
        $convs = array_values(array_filter(
            $convs,
            static fn (array $c): bool => ($c['id'] ?? '') !== $conversationId
        ));

        if (count($convs) === $before) {
            return false;
        }

        $this->writeUserFile($userId, $convs);

        return true;
    }

    public static function isValidId(string $id): bool
    {
        return preg_match('/^c_[a-f0-9]{8,32}$/', $id) === 1;
    }

    public static function makeTitle(string $firstMessage): string
    {
        $clean = trim((string) preg_replace('/\s+/', ' ', $firstMessage));
        if ($clean === '') {
            return 'New Chat';
        }

        return strlen($clean) > 64 ? substr($clean, 0, 61).'...' : $clean;
    }

    private function filePath(int $userId): string
    {
        return $this->baseDir.'/user_'.$userId.'.json';
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function readUserFile(int $userId): array
    {
        $path = $this->filePath($userId);
        if (! is_file($path)) {
            return [];
        }

        try {
            $raw = file_get_contents($path);
            if ($raw === false || trim($raw) === '') {
                return [];
            }
            $decoded = json_decode($raw, true);

            return is_array($decoded) ? array_values(array_filter($decoded, 'is_array')) : [];
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param array<int, array<string, mixed>> $conversations
     */
    private function writeUserFile(int $userId, array $conversations): void
    {
        if (! is_dir($this->baseDir)) {
            @mkdir($this->baseDir, 0750, true);
        }

        $json = json_encode($conversations, JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return;
        }

        $path = $this->filePath($userId);
        @file_put_contents($path, $json, LOCK_EX);
        @chmod($path, 0640);
    }
}
