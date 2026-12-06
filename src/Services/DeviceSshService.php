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

    /** Disallowed write/config/reboot/privileged keywords (case-insensitive word boundaries). */
    private const FORBIDDEN_KEYWORDS_REGEX = '/\b(configure|conf\s+t|write|copy|reload|reboot|reset|shutdown|erase|delete|format|system-view|undo|commit|save|clear|debug|enable|sudo|su|passwd|useradd|rm|mv|cp|dd|mkfs|kill|pkill|reboot|halt|poweroff)\b/i';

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
     * Strictly validates that a CLI command is read-only and free of chaining/write tokens.
     *
     * @return array{ok: bool, command: string, reason?: string}
     */
    public static function validateReadOnlyCommand(string $rawCommand): array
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
        if (preg_match('/^(no|set)\s+/i', $cmd) === 1) {
            return ['ok' => false, 'command' => $cmd, 'reason' => 'Configuration modification commands (no/set) are strictly blocked.'];
        }
        if (preg_match(self::FORBIDDEN_KEYWORDS_REGEX, $cmd, $m) === 1) {
            return ['ok' => false, 'command' => $cmd, 'reason' => "Disallowed keyword '{$m[1]}' blocked by Read-Only SSH Guard."];
        }

        // Strict positive allowlist:
        // - show ... (AOS6/AOS8, Cisco IOS/NX-OS, HPE/Aruba, Juniper, Arista)
        // - display ... (Huawei VRP, H3C)
        // - get ... (FortiGate/FortiOS)
        // - ping ... / traceroute ... / tracert ...
        // - MikroTik RouterOS read-only print commands (e.g. "/interface print", "/ip route print detail")
        $allowed = preg_match('/^(show|display|get|ping|traceroute|tracert)\s+[a-zA-Z0-9._:\/\-\s]+$/i', $cmd) === 1
            || preg_match('/^\/?[a-zA-Z0-9._\/\-]+(\s+[a-zA-Z0-9._\/\-]+)*\s+print(\s+[a-zA-Z0-9._=\-\s]+)?$/i', $cmd) === 1;

        if (! $allowed) {
            return [
                'ok' => false,
                'command' => $cmd,
                'reason' => 'Only read-only inspection commands (show, display, get, ping, traceroute, or MikroTik print) are permitted.',
            ];
        }

        return ['ok' => true, 'command' => $cmd];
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

        $check = self::validateReadOnlyCommand((string) ($args['command'] ?? ''));
        if (! $check['ok']) {
            throw new RuntimeException((string) ($check['reason'] ?? 'Command blocked by Read-Only SSH Guard.'));
        }
        $command = $check['command'];

        $device = $this->resolveAuthorizedDevice($args);
        $targetHost = $device['connect_host'];
        $deviceId = $device['device_id'];
        $hostname = $device['hostname'];

        try {
            $ssh = new SSH2($targetHost, $this->port, $this->timeout);
            $ssh->setTimeout($this->timeout);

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

            // Try clean exec() first (fast for MikroTik, Linux, many switches)
            $output = (string) $ssh->exec($command);

            // Some network switches (e.g. OmniSwitch AOS, older Cisco/HPE) require an interactive PTY shell
            if (trim($output) === '') {
                $ssh->enablePTY();
                $ssh->exec($command);
                $output = (string) $ssh->read('/[#>$]\s*$/', SSH2::READ_REGEX);
            }

            $ssh->disconnect();
            $clean = self::stripAnsi(trim($output));

            $this->logAuditEvent($deviceId, $hostname, $command, true);

            $payload = json_encode([
                'source' => 'native_ssh_ro',
                'device_id' => $deviceId,
                'hostname' => $hostname,
                'command' => $command,
                'output' => $clean !== '' ? $clean : '(no output returned)',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: $clean;

            $truncated = false;
            if (strlen($payload) > $maxChars) {
                $payload = substr($payload, 0, $maxChars)."\n...[truncated at {$maxChars} chars]";
                $truncated = true;
            }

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

        $qb = DB::table('devices')->select(['device_id', 'hostname', 'sysName', 'ip', 'overwrite_ip']);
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
