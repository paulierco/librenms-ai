<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use App\Models\Device;
use Illuminate\Support\Facades\DB;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SSH2;
use RuntimeException;
use Throwable;

/**
 * Opt-in Read-Only Live SSH CLI Runner powered by LibreNMS's bundled phpseclib3.
 *
 * Security controls:
 * - Disabled by default; requires explicit opt-in & encrypted RO credentials in AI Settings.
 * - Strict PHP-enforced read-only command allowlist (blocks chaining, config, write, reboot).
 * - Supports Require-Approval (Human-in-the-Loop) or Auto-Run mode.
 * - Enforces per-user LibreNMS device RBAC (Device::hasAccess) and logs every command to eventlog.
 */
final class DeviceSshService
{
    public const APPROVAL_REQUIRE = 'require_approval';
    public const APPROVAL_AUTO = 'auto_run';

    /** Disallowed shell metacharacters & command chaining operators. */
    private const FORBIDDEN_CHARS_REGEX = '/[;&|`$><\r\n]/';

    /** Disallowed write/config/reboot/privileged/shell-escape keywords (case-insensitive word boundaries). */
    private const FORBIDDEN_KEYWORDS_REGEX = '/\b(configure|conf\s+t|write|copy|reload|reboot|reset|shutdown|erase|delete|format|system-view|undo|commit|save|clear|debug|enable|sudo|su|passwd|useradd|rm|mv|cp|dd|mkfs|kill|pkill|halt|poweroff|redirect|tee|tclsh|bash|sh|python|perl|install|upgrade|tech-support|packet-capture|monitor\s+capture)\b/i';

    public function __construct(
        private readonly mixed $user = null,
        private readonly string $username = '',
        private readonly string $password = '',
        private readonly string $privateKey = '',
        private readonly int $port = 22,
        private readonly int $timeout = 15,
        private readonly string $approvalMode = self::APPROVAL_REQUIRE,
        private readonly string $actorUsername = '',
    ) {
    }

    public static function fromSettings(mixed $user = null, ?array $cfg = null): self
    {
        $c = $cfg ?? SettingsStore::all();
        $actor = '';
        if ($user !== null) {
            $actor = (string) ($user->username ?? ('user_'.($user->user_id ?? 0)));
        }

        return new self(
            user: $user,
            username: trim((string) ($c['ssh_username'] ?? '')),
            password: (string) ($c['ssh_password'] ?? ''),
            privateKey: trim((string) ($c['ssh_private_key'] ?? '')),
            port: max(1, min(65535, (int) ($c['ssh_port'] ?? 22))),
            timeout: max(5, min(60, (int) ($c['ssh_timeout'] ?? 15))),
            approvalMode: self::normalizeApprovalMode((string) ($c['ssh_approval_mode'] ?? self::APPROVAL_REQUIRE)),
            actorUsername: $actor,
        );
    }

    public static function normalizeApprovalMode(string $mode): string
    {
        return strtolower(trim($mode)) === self::APPROVAL_AUTO
            ? self::APPROVAL_AUTO
            : self::APPROVAL_REQUIRE;
    }

    public static function handlesTool(string $toolName): bool
    {
        return $toolName === 'device_ssh_show';
    }

    public function requiresApproval(): bool
    {
        return $this->approvalMode !== self::APPROVAL_AUTO;
    }

    public function isReady(): bool
    {
        return $this->username !== '' && ($this->password !== '' || $this->privateKey !== '');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listTools(): array
    {
        return [
            [
                'name' => 'device_ssh_show',
                'description' => 'Run a single read-only CLI inspection command on a LibreNMS device via SSH (strictly limited to safe read-only commands: show ..., display ..., get ..., ping ..., traceroute ..., or MikroTik ... print). Every command is audited in LibreNMS Eventlog.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'Numeric LibreNMS device_id.'],
                        'hostname' => ['type' => 'string', 'description' => 'Device hostname if device_id is not provided.'],
                        'command' => ['type' => 'string', 'description' => 'Single read-only CLI command (e.g. "show unp user details", "show interfaces ddm", "display interface brief", "/interface print").'],
                    ],
                    'required' => ['command'],
                ],
            ],
        ];
    }

    /**
     * Strictly validates that a CLI command is read-only, free of chaining/write tokens,
     * and matches the target vendor OS's read-only command grammar when $os is provided.
     *
     * @return array{ok: bool, command: string, reason?: string}
     */
    public static function validateReadOnlyCommand(string $rawCommand, ?string $os = null): array
    {
        $cmd = trim($rawCommand);
        if ($cmd === '') {
            return ['ok' => false, 'command' => '', 'reason' => 'Command cannot be empty.'];
        }
        if (strlen($cmd) > 220) {
            return ['ok' => false, 'command' => $cmd, 'reason' => 'Command exceeds maximum safe length (220 chars).'];
        }
        if (preg_match(self::FORBIDDEN_CHARS_REGEX, $cmd) === 1) {
            return ['ok' => false, 'command' => $cmd, 'reason' => 'Command chaining, pipes, redirection, and subshells are strictly blocked.'];
        }
        if (preg_match('/^(no|set|request|exec|execute|run)\s+/i', $cmd) === 1) {
            return ['ok' => false, 'command' => $cmd, 'reason' => 'Configuration/execution commands (no/set/request/exec) are strictly blocked.'];
        }
        if (preg_match(self::FORBIDDEN_KEYWORDS_REGEX, $cmd, $m) === 1) {
            return ['ok' => false, 'command' => $cmd, 'reason' => "Disallowed keyword '{$m[1]}' blocked by Read-Only SSH Guard."];
        }

        $isShow = preg_match('/^show\s+[a-zA-Z0-9._:\/\-\s]+$/i', $cmd) === 1;
        $isDisplay = preg_match('/^display\s+[a-zA-Z0-9._:\/\-\s]+$/i', $cmd) === 1;
        $isGet = preg_match('/^get\s+[a-zA-Z0-9._:\/\-\s]+$/i', $cmd) === 1;
        $isNetProbe = preg_match('/^(ping|traceroute|tracert)\s+[a-zA-Z0-9._:\/\-\s]+$/i', $cmd) === 1;
        $isMikroTikPrint = preg_match('/^\/?[a-zA-Z0-9._\/\-]+(\s+[a-zA-Z0-9._\/\-]+)*\s+print(\s+[a-zA-Z0-9._=\-\s]+)?$/i', $cmd) === 1;

        $normOs = strtolower(trim((string) ($os ?? '')));
        if ($normOs !== '') {
            $allowed = match (true) {
                str_contains($normOs, 'routeros') => $isMikroTikPrint || $isNetProbe,
                str_contains($normOs, 'vrp') || str_contains($normOs, 'huawei') || str_contains($normOs, 'comware') => $isDisplay || $isNetProbe,
                str_contains($normOs, 'forti') => $isGet || $isShow || $isNetProbe,
                default => $isShow || $isDisplay || $isGet || $isNetProbe || $isMikroTikPrint,
            };
        } else {
            $allowed = $isShow || $isDisplay || $isGet || $isNetProbe || $isMikroTikPrint;
        }

        if (! $allowed) {
            return [
                'ok' => false,
                'command' => $cmd,
                'reason' => 'Command does not match the read-only allowlist for this device OS (show, display, get, ping, traceroute, or MikroTik print).',
            ];
        }

        return ['ok' => true, 'command' => $cmd];
    }

    /**
     * Verifies a server's SSH host public key against pinned known hosts (TOFU pinning).
     * Rejects connections if a previously pinned host's fingerprint changes (MITM protection).
     *
     * @return array{ok: bool, status: string, fingerprint: string, expected?: string}
     */
    public const HOST_KEY_POLICY_TOFU = 'tofu';
    public const HOST_KEY_POLICY_STRICT = 'strict';

    public static function normalizeHostKeyPolicy(string $policy): string
    {
        return strtolower(trim($policy)) === self::HOST_KEY_POLICY_STRICT
            ? self::HOST_KEY_POLICY_STRICT
            : self::HOST_KEY_POLICY_TOFU;
    }

    public static function computeFingerprint(string $serverPublicKey): string
    {
        $trimmed = trim($serverPublicKey);
        if ($trimmed === '') {
            return '';
        }
        if (str_starts_with($trimmed, 'SHA256:')) {
            return $trimmed;
        }

        return 'SHA256:'.base64_encode(hash('sha256', $serverPublicKey, true));
    }

    /**
     * Fail-closed SSH Host-Key verification & configurable enrollment (`tofu` | `strict`).
     *
     * Strictly fails closed on:
     *   - Unavailable / empty server host key (`host_key_unavailable`)
     *   - Unreadable / unopenable known-hosts storage (`storage_unavailable`)
     *   - Failure to acquire exclusive flock (`lock_failed`)
     *   - Corrupted known-hosts JSON database (`corrupted_db`)
     *   - Changed host key (`mismatch` — blocks and triggers security alert)
     *   - Unknown new host under `strict` enrollment policy (`untrusted_new_host`)
     *
     * @return array{ok: bool, status: string, fingerprint: string, expected?: string, reason?: string}
     */
    public static function verifyOrPinHostKey(
        string $host,
        int $port,
        string $serverPublicKey,
        ?string $knownHostsFile = null,
        ?string $enrollmentPolicy = null
    ): array {
        if (trim($serverPublicKey) === '') {
            return [
                'ok' => false,
                'status' => 'host_key_unavailable',
                'fingerprint' => '',
                'reason' => 'SSH server did not present a usable public host key; refusing to authenticate.',
            ];
        }

        $fp = self::computeFingerprint($serverPublicKey);
        $key = strtolower(trim($host)).':'.$port;
        $policy = self::normalizeHostKeyPolicy(
            $enrollmentPolicy ?? (string) SettingsStore::get('ssh_host_key_policy', self::HOST_KEY_POLICY_TOFU)
        );
        $path = $knownHostsFile ?: self::defaultKnownHostsPath();

        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
            return [
                'ok' => false,
                'status' => 'storage_unavailable',
                'fingerprint' => $fp,
                'reason' => "Cannot create SSH known-hosts directory '{$dir}'; failing closed.",
            ];
        }

        $handle = @fopen($path, 'c+');
        if ($handle === false) {
            return [
                'ok' => false,
                'status' => 'storage_unavailable',
                'fingerprint' => $fp,
                'reason' => "Cannot open SSH known-hosts database '{$path}'; failing closed.",
            ];
        }

        $locked = false;
        try {
            if (! @flock($handle, LOCK_EX)) {
                return [
                    'ok' => false,
                    'status' => 'lock_failed',
                    'fingerprint' => $fp,
                    'reason' => 'Could not acquire exclusive lock on SSH known-hosts database; failing closed.',
                ];
            }
            $locked = true;

            rewind($handle);
            $raw = stream_get_contents($handle);
            if ($raw === false) {
                return [
                    'ok' => false,
                    'status' => 'storage_unavailable',
                    'fingerprint' => $fp,
                    'reason' => 'Failed to read SSH known-hosts database; failing closed.',
                ];
            }

            $map = [];
            if (trim($raw) !== '') {
                $decoded = json_decode($raw, true);
                if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
                    return [
                        'ok' => false,
                        'status' => 'corrupted_db',
                        'fingerprint' => $fp,
                        'reason' => 'SSH known-hosts database is corrupted (invalid JSON); refusing connection until an administrator repairs or re-enrolls host keys.',
                    ];
                }
                $map = $decoded;
            }

            if (isset($map[$key])) {
                $stored = $map[$key];
                $expectedFp = is_string($stored)
                    ? $stored
                    : (is_array($stored) && is_string($stored['fingerprint'] ?? null) ? $stored['fingerprint'] : '');

                if ($expectedFp === '') {
                    return [
                        'ok' => false,
                        'status' => 'corrupted_db',
                        'fingerprint' => $fp,
                        'reason' => "Corrupted host-key entry for '{$key}'; failing closed.",
                    ];
                }

                if (! hash_equals($expectedFp, $fp)) {
                    return [
                        'ok' => false,
                        'status' => 'mismatch',
                        'fingerprint' => $fp,
                        'expected' => $expectedFp,
                        'reason' => "SSH host key changed for {$key}! Possible MITM attack or reprovisioned device.",
                    ];
                }

                return ['ok' => true, 'status' => 'verified', 'fingerprint' => $fp];
            }

            if ($policy === self::HOST_KEY_POLICY_STRICT) {
                return [
                    'ok' => false,
                    'status' => 'untrusted_new_host',
                    'fingerprint' => $fp,
                    'reason' => "Strict SSH host-key policy blocks un-enrolled host '{$key}' ({$fp}). An administrator must explicitly enroll this host key first.",
                ];
            }

            // Trust-On-First-Use (TOFU) pin — fail closed if persisting the pin fails
            $map[$key] = [
                'fingerprint' => $fp,
                'enrolled_by' => 'tofu',
                'enrolled_at' => gmdate('c'),
            ];
            $encoded = json_encode($map, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            if ($encoded === false || ! ftruncate($handle, 0) || ! rewind($handle) || fwrite($handle, $encoded) !== strlen($encoded) || ! fflush($handle)) {
                return [
                    'ok' => false,
                    'status' => 'storage_unavailable',
                    'fingerprint' => $fp,
                    'reason' => 'Failed to persist pinned SSH host key to storage; failing closed.',
                ];
            }
            @chmod($path, 0640);

            return ['ok' => true, 'status' => 'pinned_tofu', 'fingerprint' => $fp];
        } finally {
            if ($locked) {
                @flock($handle, LOCK_UN);
            }
            @fclose($handle);
        }
    }

    /**
     * Administrator-controlled SSH host-key enrollment and intentional replacement workflow.
     *
     * @return array{ok: bool, status: string, host_key: string, fingerprint: string, previous?: string|null, reason?: string}
     */
    public static function enrollHostKey(
        string $host,
        int $port,
        string $fingerprintOrPublicKey,
        string $adminUsername,
        bool $replace = false,
        ?string $knownHostsFile = null
    ): array {
        $fp = self::computeFingerprint($fingerprintOrPublicKey);
        if ($fp === '') {
            return ['ok' => false, 'status' => 'invalid_key', 'host_key' => '', 'fingerprint' => '', 'reason' => 'Host key or SHA256 fingerprint is required.'];
        }
        $key = strtolower(trim($host)).':'.$port;
        $path = $knownHostsFile ?: self::defaultKnownHostsPath();
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
            return ['ok' => false, 'status' => 'storage_unavailable', 'host_key' => $key, 'fingerprint' => $fp, 'reason' => 'Cannot create known-hosts directory.'];
        }

        $handle = @fopen($path, 'c+');
        if ($handle === false) {
            return ['ok' => false, 'status' => 'storage_unavailable', 'host_key' => $key, 'fingerprint' => $fp, 'reason' => 'Cannot open known-hosts database.'];
        }

        $locked = false;
        try {
            if (! @flock($handle, LOCK_EX)) {
                return ['ok' => false, 'status' => 'lock_failed', 'host_key' => $key, 'fingerprint' => $fp, 'reason' => 'Failed to lock known-hosts database.'];
            }
            $locked = true;
            rewind($handle);
            $raw = stream_get_contents($handle);
            $map = [];
            if (is_string($raw) && trim($raw) !== '') {
                $decoded = json_decode($raw, true);
                if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
                    return ['ok' => false, 'status' => 'corrupted_db', 'host_key' => $key, 'fingerprint' => $fp, 'reason' => 'Known-hosts database is corrupted; repair before enrolling.'];
                }
                $map = $decoded;
            }

            $previous = null;
            if (isset($map[$key])) {
                $existing = $map[$key];
                $previous = is_string($existing) ? $existing : (string) ($existing['fingerprint'] ?? '');
                if (! $replace && $previous !== '' && ! hash_equals($previous, $fp)) {
                    return [
                        'ok' => false,
                        'status' => 'already_enrolled',
                        'host_key' => $key,
                        'fingerprint' => $fp,
                        'previous' => $previous,
                        'reason' => "Host '{$key}' already has an enrolled key ({$previous}). Set replace=true to intentionally replace it.",
                    ];
                }
            }

            $map[$key] = [
                'fingerprint' => $fp,
                'enrolled_by' => trim($adminUsername) !== '' ? trim($adminUsername) : 'admin',
                'enrolled_at' => gmdate('c'),
                'replaced_previous' => $previous,
            ];

            $encoded = json_encode($map, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            if ($encoded === false || ! ftruncate($handle, 0) || ! rewind($handle) || fwrite($handle, $encoded) !== strlen($encoded) || ! fflush($handle)) {
                return ['ok' => false, 'status' => 'storage_unavailable', 'host_key' => $key, 'fingerprint' => $fp, 'reason' => 'Failed to write known-hosts database.'];
            }
            @chmod($path, 0640);

            WriteActionManager::logAuditEvent($adminUsername, $previous !== null ? 'ssh_host_key_replace' : 'ssh_host_key_enroll', ['host' => $key, 'fingerprint' => $fp, 'previous' => $previous], true);

            return [
                'ok' => true,
                'status' => $previous !== null ? 'replaced' : 'enrolled',
                'host_key' => $key,
                'fingerprint' => $fp,
                'previous' => $previous,
            ];
        } finally {
            if ($locked) {
                @flock($handle, LOCK_UN);
            }
            @fclose($handle);
        }
    }

    /**
     * Revokes/removes an enrolled SSH host key (admin workflow).
     */
    public static function revokeHostKey(string $host, int $port, string $adminUsername, ?string $knownHostsFile = null): bool
    {
        $key = strtolower(trim($host)).':'.$port;
        $path = $knownHostsFile ?: self::defaultKnownHostsPath();
        if (! is_file($path)) {
            return false;
        }
        $handle = @fopen($path, 'c+');
        if ($handle === false) {
            return false;
        }
        $locked = false;
        try {
            if (! @flock($handle, LOCK_EX)) {
                return false;
            }
            $locked = true;
            rewind($handle);
            $raw = stream_get_contents($handle);
            $map = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : null;
            if (! is_array($map) || ! isset($map[$key])) {
                return false;
            }
            unset($map[$key]);
            $encoded = json_encode($map, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            if ($encoded === false || ! ftruncate($handle, 0) || ! rewind($handle) || fwrite($handle, $encoded) !== strlen($encoded) || ! fflush($handle)) {
                return false;
            }
            WriteActionManager::logAuditEvent($adminUsername, 'ssh_host_key_revoke', ['host' => $key], true);

            return true;
        } finally {
            if ($locked) {
                @flock($handle, LOCK_UN);
            }
            @fclose($handle);
        }
    }

    /** @return array<string, array{fingerprint: string, enrolled_by: string, enrolled_at: string|null}> */
    public static function listKnownHostKeys(?string $knownHostsFile = null): array
    {
        $path = $knownHostsFile ?: self::defaultKnownHostsPath();
        if (! is_file($path)) {
            return [];
        }
        $raw = @file_get_contents($path);
        $decoded = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : null;
        if (! is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $k => $v) {
            if (is_string($v)) {
                $out[(string) $k] = ['fingerprint' => $v, 'enrolled_by' => 'legacy', 'enrolled_at' => null];
            } elseif (is_array($v) && is_string($v['fingerprint'] ?? null)) {
                $out[(string) $k] = [
                    'fingerprint' => $v['fingerprint'],
                    'enrolled_by' => (string) ($v['enrolled_by'] ?? 'unknown'),
                    'enrolled_at' => isset($v['enrolled_at']) ? (string) $v['enrolled_at'] : null,
                ];
            }
        }

        return $out;
    }

    private static function defaultKnownHostsPath(): string
    {
        return function_exists('storage_path')
            ? storage_path('app/librenms-ai/ssh_known_hosts.json')
            : rtrim(sys_get_temp_dir(), '/').'/librenms-ai-ssh-known-hosts.json';
    }

    /**
     * Executes a validated read-only SSH command against a LibreNMS device.
     *
     * @param array<string, mixed> $args
     * @return array{text: string, images: array<int, mixed>, isError: bool, truncated: bool}
     */
    public function runShowCommand(array $args, int $maxChars = 14000): array
    {
        if (! $this->isReady()) {
            throw new RuntimeException('Read-Only SSH Runner credentials are not configured in AI Settings.');
        }
        if (! class_exists(SSH2::class)) {
            throw new RuntimeException('phpseclib3\\Net\\SSH2 is not available on this LibreNMS server.');
        }

        $device = $this->resolveAuthorizedDevice($args);
        $targetHost = $device['connect_host'];
        $deviceId = $device['device_id'];
        $hostname = $device['hostname'];
        $deviceOs = $device['os'] ?? null;

        $check = self::validateReadOnlyCommand((string) ($args['command'] ?? ''), $deviceOs);
        if (! $check['ok']) {
            throw new RuntimeException((string) ($check['reason'] ?? 'Command blocked by Read-Only SSH Guard.'));
        }
        $command = $check['command'];

        try {
            $ssh = new SSH2($targetHost, $this->port, $this->timeout);
            $ssh->setTimeout($this->timeout);

            // Fail-closed SSH server host public key verification BEFORE sending credentials (MITM protection)
            $serverKey = (string) $ssh->getServerPublicHostKey();
            $hk = self::verifyOrPinHostKey($targetHost, $this->port, $serverKey);
            if (! $hk['ok']) {
                $ssh->disconnect();
                $this->logAuditEvent($deviceId, $hostname, '[HOST-KEY-BLOCKED:'.$hk['status'].'] '.$command, false);
                $detail = (string) ($hk['reason'] ?? "SSH host-key check failed ({$hk['status']}).");
                if (($hk['status'] ?? '') === 'mismatch') {
                    $detail .= " Expected {$hk['expected']}, got {$hk['fingerprint']}.";
                }
                throw new RuntimeException("SSH connection blocked for {$hostname} ({$targetHost}:{$this->port}): {$detail}");
            }

            $loggedIn = false;
            if ($this->privateKey !== '') {
                $key = PublicKeyLoader::load($this->privateKey, $this->password !== '' ? $this->password : false);
                $loggedIn = $ssh->login($this->username, $key);
            } else {
                $loggedIn = $ssh->login($this->username, $this->password);
            }

            if (! $loggedIn) {
                throw new RuntimeException("SSH authentication failed on {$hostname} ({$targetHost}:{$this->port}).");
            }

            // Use clean exec() first; only fall back to interactive shell if exec channel is unsupported
            // (getExitStatus() === false && empty output) so a command is never blindly executed twice.
            $output = (string) $ssh->exec($command);
            $exitStatus = $ssh->getExitStatus();

            if (trim($output) === '' && $exitStatus === false) {
                $ssh->read('/[#>$]\s*$/', SSH2::READ_REGEX);
                $ssh->write($command."\n");
                $output = (string) $ssh->read('/[#>$]\s*$/', SSH2::READ_REGEX);
            }

            $ssh->disconnect();
            $clean = self::stripAnsi(trim($output));

            $this->logAuditEvent($deviceId, $hostname, $command, true);

            // Truncate raw output UTF-8-safely BEFORE JSON serialization so JSON is never corrupted
            $truncated = false;
            $maxOutBytes = max(500, $maxChars - 400);
            if (strlen($clean) > $maxOutBytes) {
                $clean = mb_strcut($clean, 0, $maxOutBytes, 'UTF-8')."\n...[output truncated]";
                $truncated = true;
            }

            $payload = json_encode([
                'source' => 'native_ssh_ro',
                'device_id' => $deviceId,
                'hostname' => $hostname,
                'command' => $command,
                'truncated' => $truncated,
                'output' => $clean !== '' ? $clean : '(no output returned)',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: $clean;

            return [
                'text' => $payload,
                'images' => [],
                'isError' => false,
                'truncated' => $truncated,
            ];
        } catch (Throwable $e) {
            $this->logAuditEvent($deviceId, $hostname, $command, false, $e->getMessage());
            throw new RuntimeException("SSH error on {$hostname}: ".$e->getMessage(), 0, $e);
        }
    }

    /**
     * @param array<string, mixed> $args
     * @return array{device_id: int, hostname: string, connect_host: string}
     */
    private function resolveAuthorizedDevice(array $args): array
    {
        if (! class_exists(DB::class)) {
            throw new RuntimeException('Laravel DB facade not available.');
        }

        $qb = DB::table('devices')->select(['device_id', 'hostname', 'sysName', 'ip', 'overwrite_ip', 'os']);
        if (! empty($args['device_id'])) {
            $qb->where('device_id', (int) $args['device_id']);
        } elseif (! empty($args['hostname'])) {
            $h = trim((string) $args['hostname']);
            $qb->where(static function ($w) use ($h): void {
                $w->where('hostname', $h)->orWhere('sysName', $h)->orWhere('display', $h);
            });
        } else {
            throw new RuntimeException('device_ssh_show requires device_id or hostname.');
        }

        $row = $qb->first();
        if ($row === null) {
            throw new RuntimeException('Device not found in LibreNMS.');
        }

        $deviceId = (int) $row->device_id;
        // Enforce RBAC
        if ($this->user !== null && ! SettingsStore::isAdminUser($this->user)) {
            $hasGlobal = method_exists($this->user, 'hasGlobalRead') && $this->user->hasGlobalRead();
            if (! $hasGlobal && class_exists(Device::class)) {
                $allowed = Device::hasAccess($this->user)->where('device_id', $deviceId)->exists();
                if (! $allowed) {
                    throw new RuntimeException("Access denied to device_id={$deviceId}.");
                }
            }
        }

        $connectHost = trim((string) ($row->overwrite_ip ?? ''));
        if ($connectHost === '' && ! empty($row->ip) && is_string($row->ip)) {
            $unpacked = (strlen($row->ip) === 4 || strlen($row->ip) === 16) ? @inet_ntop($row->ip) : $row->ip;
            if (is_string($unpacked) && $unpacked !== '') {
                $connectHost = $unpacked;
            }
        }
        if ($connectHost === '') {
            $connectHost = (string) $row->hostname;
        }

        return [
            'device_id' => $deviceId,
            'hostname' => (string) $row->hostname,
            'connect_host' => $connectHost,
            'os' => (string) ($row->os ?? ''),
        ];
    }

    private function logAuditEvent(int $deviceId, string $hostname, string $command, bool $success, string $error = ''): void
    {
        if (! class_exists(DB::class)) {
            return;
        }
        try {
            $actor = $this->actorUsername !== '' ? $this->actorUsername : 'librenms-ai';
            $status = $success ? 'OK' : ('ERROR: '.substr($error, 0, 120));
            DB::table('eventlog')->insert([
                'device_id' => $deviceId,
                'datetime' => gmdate('Y-m-d H:i:s'),
                'message' => sprintf('[LibreNMS AI SSH] user=%s host=%s cmd="%s" (%s)', $actor, $hostname, $command, $status),
                'type' => 'ai_ssh',
                'reference' => null,
                'username' => $actor,
                'severity' => $success ? 1 : 3,
            ]);
        } catch (Throwable) {
            // Best-effort audit logging
        }
    }

    public static function stripAnsi(string $text): string
    {
        return (string) preg_replace('/\x1B\[[0-9;?]*[ -\/]*[@-~]/', '', $text);
    }
}
