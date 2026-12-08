<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Manages Read-Only vs Read-Write tool classification (explicit permission registry,
 * deny-by-default for unknown tools), atomically locked Human-in-the-Loop pending
 * approval actions (per-user, 15-minute TTL, idempotency keys), Destructive-Delete Guard,
 * and LibreNMS Eventlog audit logging.
 */
final class WriteActionManager
{
    public const STATE_PENDING = 'pending_approval';
    public const STATE_APPROVED = 'approved';
    public const STATE_REJECTED = 'rejected';
    public const STATE_CLAIMED = 'execution_claimed';
    public const STATE_EXECUTING = 'executing';
    public const STATE_COMPLETED = 'completed';
    public const STATE_FAILED = 'failed';
    public const STATE_OUTCOME_UNKNOWN = 'outcome_unknown';

    private const TTL_SECONDS = 900; // 15 minutes
    private const MAX_HISTORY_RECORDS = 50;

    /** Tool name fragments considered destructive (blocked when destructive guard is on). */
    private const DESTRUCTIVE_TOKENS = [
        'delete', 'remove', 'destroy', 'purge', 'drop', 'truncate', 'reboot',
    ];

    private readonly string $baseDir;

    public function __construct(?string $baseDir = null)
    {
        if ($baseDir !== null && $baseDir !== '') {
            $this->baseDir = rtrim($baseDir, '/');
        } elseif (function_exists('storage_path')) {
            $this->baseDir = storage_path('app/librenms-ai/pending_actions');
        } else {
            $this->baseDir = rtrim(sys_get_temp_dir(), '/').'/librenms-ai-pending-actions';
        }
    }

    /**
     * Capability-based permission check (v2.22.4 — P1 3.4):
     * Returns false ONLY for registered/declared read-only tools (network_read | application_read).
     * State-changing operations (application_write, external_write, network_write) and unknown/unregistered
     * MCP tools without declared read-only capability return true (fail-closed, NO suffix guessing).
     *
     * @param array<string, mixed> $toolMeta Optional registered tool metadata/capabilities/MCP annotations
     */
    public static function isWriteTool(string $toolName, array $toolMeta = []): bool
    {
        $cat = SecurityGuardService::classifyToolCategory($toolName, [], $toolMeta);

        return ! in_array($cat, [
            SecurityGuardService::CATEGORY_NETWORK_READ,
            SecurityGuardService::CATEGORY_APPLICATION_READ,
        ], true);
    }

    /**
     * Returns true if the tool is a local application-state write (governed by user policy
     * rather than network-change admin lock).
     *
     * @param array<string, mixed> $toolMeta
     */
    public static function isApplicationWriteTool(string $toolName, array $toolMeta = []): bool
    {
        return SecurityGuardService::classifyToolCategory($toolName, [], $toolMeta) === SecurityGuardService::CATEGORY_APPLICATION_WRITE;
    }

    public static function isDestructiveTool(string $toolName, array $toolMeta = []): bool
    {
        if (! empty($toolMeta['annotations']['destructiveHint'])) {
            return true;
        }
        $n = strtolower(trim($toolName));
        if (str_starts_with($n, 'ext_') && str_contains($n, '__')) {
            $n = substr($n, strpos($n, '__') + 2);
        }
        $parts = preg_split('/[^a-z0-9]+/', $n) ?: [];
        foreach ($parts as $p) {
            if (in_array($p, self::DESTRUCTIVE_TOKENS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Filters a tool list according to the 5-category permission model, admin status,
     * user app-write policy, and destructive guard.
     *
     * @param array<int, array<string, mixed>> $tools
     * @return array<int, array<string, mixed>>
     */
    public static function filterToolsForPolicy(array $tools, bool $canWrite, bool $blockDestructive, bool $allowAppWrites = true): array
    {
        return array_values(array_filter($tools, static function (array $t) use ($canWrite, $blockDestructive, $allowAppWrites): bool {
            $name = (string) ($t['name'] ?? '');
            $cat = SecurityGuardService::classifyToolCategory($name, [], $t);

            if ($cat === SecurityGuardService::CATEGORY_NETWORK_READ || $cat === SecurityGuardService::CATEGORY_APPLICATION_READ) {
                return true;
            }
            if ($cat === SecurityGuardService::CATEGORY_APPLICATION_WRITE) {
                return $allowAppWrites;
            }
            if (! $canWrite) {
                return false;
            }
            if ($blockDestructive && self::isDestructiveTool($name, $t)) {
                return false;
            }

            return true;
        }));
    }

    /**
     * Atomically queues a pending write action awaiting administrator confirmation,
     * deduplicating identical pending actions via an idempotency key.
     * Fails closed (throws RuntimeException) if persistence or locking fails.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public function queue(
        int $userId,
        string $toolName,
        array $arguments,
        ?string $extSlug = null,
        ?string $extOrigTool = null,
        string $requestingUser = '',
    ): array {
        $now = time();
        $nowIso = gmdate('c', $now);
        $idemKey = hash('sha256', $userId.'|'.$toolName.'|'.(json_encode($arguments, JSON_UNESCAPED_SLASHES) ?: ''));

        return $this->withUserLock($userId, static function (array $list) use ($userId, $toolName, $arguments, $extSlug, $extOrigTool, $requestingUser, $now, $nowIso, $idemKey): array {
            // Retain active pending actions plus recent completed/failed/rejected audit history
            $list = self::pruneList($list, $now);

            // Idempotency: return existing pending action if identical request is already queued
            foreach ($list as $existing) {
                $st = (string) ($existing['state'] ?? ($existing['status'] ?? ''));
                if (($existing['idempotency_key'] ?? '') === $idemKey && ($st === self::STATE_PENDING || $st === 'pending')) {
                    return ['list' => $list, 'result' => $existing];
                }
            }

            $reqActor = trim($requestingUser) !== '' ? trim($requestingUser) : ('user_'.$userId);
            $action = [
                'id' => 'act_'.bin2hex(random_bytes(8)),
                'idempotency_key' => $idemKey,
                'user_id' => $userId,
                'requesting_user' => $reqActor,
                'approving_user' => null,
                'tool' => $toolName,
                'arguments' => $arguments,
                'ext_slug' => $extSlug,
                'ext_orig_tool' => $extOrigTool,
                'is_destructive' => self::isDestructiveTool($toolName),
                'state' => self::STATE_PENDING,
                'status' => self::STATE_PENDING,
                'created_at' => $nowIso,
                'expires_at' => $now + self::TTL_SECONDS,
                'executed_at' => null,
                'execution_result' => null,
                'audit_history' => [
                    ['at' => $nowIso, 'state' => self::STATE_PENDING, 'actor' => $reqActor, 'note' => 'Action queued for human approval.'],
                ],
            ];

            array_unshift($list, $action);
            if (count($list) > self::MAX_HISTORY_RECORDS) {
                $list = array_slice($list, 0, self::MAX_HISTORY_RECORDS);
            }

            return ['list' => $list, 'result' => $action];
        });
    }

    /**
     * Atomically transitions a pending action through:
     *   pending_approval -> approved -> execution_claimed -> executing
     * and persists the state BEFORE execution so concurrent callers cannot claim it twice
     * and crash recovery can identify interrupted `executing` actions.
     *
     * @return array<string, mixed>|null
     */
    public function claimForExecution(int $userId, string $actionId, string $approvingUser = ''): ?array
    {
        if ($userId <= 0 || ! preg_match('/^act_[a-f0-9]{16}$/', $actionId)) {
            return null;
        }

        $now = time();
        $nowIso = gmdate('c', $now);
        $actor = trim($approvingUser) !== '' ? trim($approvingUser) : ('user_'.$userId);

        return $this->withUserLock($userId, static function (array $list) use ($actionId, $now, $nowIso, $actor): array {
            $found = null;
            foreach ($list as $idx => $a) {
                if (($a['id'] ?? '') !== $actionId) {
                    continue;
                }
                $st = (string) ($a['state'] ?? ($a['status'] ?? ''));
                if (($st === self::STATE_PENDING || $st === 'pending') && (int) ($a['expires_at'] ?? 0) >= $now) {
                    $history = is_array($a['audit_history'] ?? null) ? $a['audit_history'] : [];
                    $history[] = ['at' => $nowIso, 'state' => self::STATE_APPROVED, 'actor' => $actor, 'note' => 'Approved by operator.'];
                    $history[] = ['at' => $nowIso, 'state' => self::STATE_CLAIMED, 'actor' => $actor, 'note' => 'Execution slot claimed exclusively.'];
                    $history[] = ['at' => $nowIso, 'state' => self::STATE_EXECUTING, 'actor' => $actor, 'note' => 'Execution started.'];

                    $a['state'] = self::STATE_EXECUTING;
                    $a['status'] = self::STATE_EXECUTING;
                    $a['approving_user'] = $actor;
                    $a['executed_at'] = $nowIso;
                    $a['audit_history'] = $history;
                    $list[$idx] = $a;
                    $found = $a;
                }
                break;
            }

            return ['list' => self::pruneList($list, $now), 'result' => $found];
        });
    }

    /**
     * Backward-compatible alias for `claimForExecution()`.
     *
     * @return array<string, mixed>|null
     */
    public function consume(int $userId, string $actionId, string $approvingUser = ''): ?array
    {
        return $this->claimForExecution($userId, $actionId, $approvingUser);
    }

    /**
     * Atomically transitions a `pending_approval` action to `rejected`.
     */
    public function reject(int $userId, string $actionId, string $actor = '', string $reason = 'Rejected by user.'): ?array
    {
        if ($userId <= 0 || ! preg_match('/^act_[a-f0-9]{16}$/', $actionId)) {
            return null;
        }
        $nowIso = gmdate('c');
        $who = trim($actor) !== '' ? trim($actor) : ('user_'.$userId);

        return $this->withUserLock($userId, static function (array $list) use ($actionId, $nowIso, $who, $reason): array {
            $updated = null;
            foreach ($list as $idx => $a) {
                if (($a['id'] ?? '') !== $actionId) {
                    continue;
                }
                $st = (string) ($a['state'] ?? ($a['status'] ?? ''));
                if ($st === self::STATE_PENDING || $st === 'pending') {
                    $a['state'] = self::STATE_REJECTED;
                    $a['status'] = self::STATE_REJECTED;
                    $a['approving_user'] = $who;
                    $a['execution_result'] = ['rejected' => true, 'reason' => $reason];
                    $a['audit_history'][] = ['at' => $nowIso, 'state' => self::STATE_REJECTED, 'actor' => $who, 'note' => $reason];
                    $list[$idx] = $a;
                    $updated = $a;
                }
                break;
            }

            return ['list' => $list, 'result' => $updated];
        });
    }

    /** @return array<string, mixed>|null */
    public function markCompleted(int $userId, string $actionId, mixed $result, string $actor = ''): ?array
    {
        return $this->finalizeExecution($userId, $actionId, self::STATE_COMPLETED, ['ok' => true, 'output' => $result], $actor, 'Execution completed.');
    }

    /** @return array<string, mixed>|null */
    public function markFailed(int $userId, string $actionId, string $error, string $actor = ''): ?array
    {
        return $this->finalizeExecution($userId, $actionId, self::STATE_FAILED, ['ok' => false, 'error' => $error], $actor, 'Execution failed: '.$error);
    }

    /** @return array<string, mixed>|null */
    public function markOutcomeUnknown(int $userId, string $actionId, string $reason, string $actor = 'system'): ?array
    {
        return $this->finalizeExecution($userId, $actionId, self::STATE_OUTCOME_UNKNOWN, ['ok' => null, 'reason' => $reason], $actor, 'Outcome unknown: '.$reason);
    }

    /**
     * Marks any `executing` action older than `$staleAfterSeconds` as `outcome_unknown` (crash recovery).
     */
    public function reconcileStaleExecuting(int $userId, int $staleAfterSeconds = 300): int
    {
        $cutoff = time() - max(1, $staleAfterSeconds);
        $nowIso = gmdate('c');

        return (int) $this->withUserLock($userId, static function (array $list) use ($cutoff, $nowIso): array {
            $count = 0;
            foreach ($list as $idx => $a) {
                if (($a['state'] ?? '') !== self::STATE_EXECUTING) {
                    continue;
                }
                $execTs = strtotime((string) ($a['executed_at'] ?? '')) ?: 0;
                if ($execTs > 0 && $execTs <= $cutoff) {
                    $a['state'] = self::STATE_OUTCOME_UNKNOWN;
                    $a['status'] = self::STATE_OUTCOME_UNKNOWN;
                    $a['execution_result'] = ['ok' => null, 'reason' => 'Execution timed out or process crashed before finalization.'];
                    $a['audit_history'][] = ['at' => $nowIso, 'state' => self::STATE_OUTCOME_UNKNOWN, 'actor' => 'system', 'note' => 'Marked outcome_unknown after stale executing timeout.'];
                    $list[$idx] = $a;
                    $count++;
                }
            }

            return ['list' => $list, 'result' => $count];
        });
    }

    /** @return array<string, mixed>|null */
    public function getAction(int $userId, string $actionId): ?array
    {
        if ($userId <= 0 || ! preg_match('/^act_[a-f0-9]{16}$/', $actionId)) {
            return null;
        }

        return $this->withUserLock($userId, static function (array $list) use ($actionId): array {
            foreach ($list as $a) {
                if (($a['id'] ?? '') === $actionId) {
                    return ['list' => $list, 'result' => $a];
                }
            }

            return ['list' => $list, 'result' => null];
        });
    }

    /**
     * @param array<string, mixed> $resultPayload
     * @return array<string, mixed>|null
     */
    private function finalizeExecution(int $userId, string $actionId, string $terminalState, array $resultPayload, string $actor, string $note): ?array
    {
        if ($userId <= 0 || ! preg_match('/^act_[a-f0-9]{16}$/', $actionId)) {
            return null;
        }
        $nowIso = gmdate('c');
        $who = trim($actor) !== '' ? trim($actor) : ('user_'.$userId);

        return $this->withUserLock($userId, static function (array $list) use ($actionId, $terminalState, $resultPayload, $nowIso, $who, $note): array {
            $updated = null;
            foreach ($list as $idx => $a) {
                if (($a['id'] ?? '') !== $actionId) {
                    continue;
                }
                if (($a['state'] ?? '') === self::STATE_EXECUTING) {
                    $a['state'] = $terminalState;
                    $a['status'] = $terminalState;
                    $a['execution_result'] = $resultPayload;
                    $a['audit_history'][] = ['at' => $nowIso, 'state' => $terminalState, 'actor' => $who, 'note' => mb_strcut($note, 0, 300, 'UTF-8')];
                    $list[$idx] = $a;
                    $updated = $a;
                }
                break;
            }

            return ['list' => $list, 'result' => $updated];
        });
    }

    /**
     * @param array<int, array<string, mixed>> $list
     * @return array<int, array<string, mixed>>
     */
    private static function pruneList(array $list, int $now): array
    {
        $kept = [];
        foreach ($list as $a) {
            $st = (string) ($a['state'] ?? ($a['status'] ?? ''));
            if ($st === self::STATE_PENDING || $st === 'pending') {
                if ((int) ($a['expires_at'] ?? 0) > $now) {
                    $kept[] = $a;
                }
            } else {
                // Retain non-pending lifecycle audit records up to MAX_HISTORY_RECORDS
                $kept[] = $a;
            }
        }

        return array_slice($kept, 0, self::MAX_HISTORY_RECORDS);
    }

    /**
     * Records an audit entry in LibreNMS's `eventlog` table (best effort).
     *
     * @param array<string, mixed> $arguments
     */
    public static function logAuditEvent(string $username, string $toolName, array $arguments, bool $ok): void
    {
        if (! class_exists(DB::class) || ! class_exists(Schema::class)) {
            return;
        }

        try {
            if (! Schema::hasTable('eventlog')) {
                return;
            }
            $deviceId = 0;
            if (! empty($arguments['device_id']) && is_numeric($arguments['device_id'])) {
                $deviceId = (int) $arguments['device_id'];
            }
            $argsPreview = mb_strcut((string) json_encode($arguments, JSON_UNESCAPED_SLASHES), 0, 220, 'UTF-8');
            $status = $ok ? 'OK' : 'FAILED';
            $msg = "LibreNMS AI write action [{$status}] by {$username}: {$toolName}({$argsPreview})";

            DB::table('eventlog')->insert([
                'device_id' => $deviceId,
                'datetime' => gmdate('Y-m-d H:i:s'),
                'message' => mb_strcut($msg, 0, 500, 'UTF-8'),
                'type' => 'ai-plugin',
                'reference' => null,
                'username' => substr($username, 0, 64),
                'severity' => $ok ? 3 : 4,
            ]);
        } catch (Throwable) {
            // Non-fatal outside LibreNMS DB
        }
    }

    /**
     * Executes a read-modify-write callback under an exclusive `flock(LOCK_EX)` lock.
     * STRICTLY FAIL-CLOSED: throws RuntimeException on directory/open/lock/decode/write failure
     * so an approval can NEVER report success without durable persistence.
     *
     * @template T
     * @param callable(array<int, array<string, mixed>>): array{list: array<int, array<string, mixed>>, result: T} $fn
     * @return T
     */
    private function withUserLock(int $userId, callable $fn): mixed
    {
        if (! is_dir($this->baseDir) && ! @mkdir($this->baseDir, 0750, true) && ! is_dir($this->baseDir)) {
            throw new RuntimeException("Write approval storage directory '{$this->baseDir}' is unavailable.");
        }
        $path = $this->baseDir.'/user_'.$userId.'.json';
        $fp = @fopen($path, 'c+');
        if ($fp === false) {
            throw new RuntimeException("Cannot open write approval storage '{$path}'; failing closed.");
        }

        $locked = false;
        try {
            if (! @flock($fp, LOCK_EX)) {
                throw new RuntimeException("Cannot acquire exclusive lock on write approval storage '{$path}'; failing closed.");
            }
            $locked = true;

            rewind($fp);
            $raw = stream_get_contents($fp);
            if ($raw === false) {
                throw new RuntimeException("Failed to read write approval storage '{$path}'; failing closed.");
            }

            $list = [];
            if (trim($raw) !== '') {
                $decoded = json_decode($raw, true);
                if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
                    throw new RuntimeException("Write approval storage '{$path}' is corrupted (invalid JSON); failing closed.");
                }
                $list = array_values(array_filter($decoded, 'is_array'));
            }

            $out = $fn($list);
            $json = json_encode($out['list'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($json === false || ! ftruncate($fp, 0) || ! rewind($fp) || fwrite($fp, $json) !== strlen($json) || ! fflush($fp)) {
                throw new RuntimeException("Failed to durably persist write approval state to '{$path}'; failing closed.");
            }
            @chmod($path, 0640);

            return $out['result'];
        } finally {
            if ($locked) {
                @flock($fp, LOCK_UN);
            }
            @fclose($fp);
        }
    }
}
