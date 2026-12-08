<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use RuntimeException;

/**
 * Corporate Security Guardrails Engine (v2.18.0).
 *
 * Enforces defense-in-depth controls for restricted enterprise environments:
 *   1. Local-LLM-only enforcement (blocks external cloud LLM endpoints when enabled)
 *   2. Explicit corporate proxy policies
 *   3. 4-tier action separation (network_read | app_write | external_ticket | network_change) + per-tool RBAC & MCP allowlist
 *   4. Deterministic credential & secret redaction before LLM/UI exposure
 *   5. Prompt injection detection & neutralization for untrusted device/log/web payloads
 *   6. Web search query sanitization (strips RFC1918 IPs, internal hostnames, MACs, secrets)
 *   7. Audit file retention pruning & autonomous service-account isolation helper
 */
final class SecurityGuardService
{
    public const TIER_NETWORK_READ = 'network_read';
    public const TIER_APP_WRITE = 'app_write';
    public const TIER_EXTERNAL_TICKET = 'external_ticket';
    public const TIER_NETWORK_CHANGE = 'network_change';

    /**
     * Enforces local-LLM-only operation: returns ['ok' => true] only if $baseUrl points to
     * loopback (127.0.0.0/8, ::1, localhost), RFC1918 private IP, or internal corporate TLD.
     *
     * @return array{ok: bool, host: string, reason: string}
     */
    public static function validateLocalLlmEndpoint(string $baseUrl): array
    {
        $parts = parse_url(trim($baseUrl));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($host === '') {
            return ['ok' => false, 'host' => '', 'reason' => 'Invalid or empty LLM base URL.'];
        }

        if ($host === 'localhost' || $host === '::1' || str_ends_with($host, '.local') || str_ends_with($host, '.internal') || str_ends_with($host, '.lan') || str_ends_with($host, '.corp')) {
            return ['ok' => true, 'host' => $host, 'reason' => 'Allowed local/internal hostname.'];
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            // Allow loopback 127.0.0.0/8 and RFC1918 private ranges (10/8, 172.16/12, 192.168/16)
            $isPublic = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
            if (! $isPublic) {
                return ['ok' => true, 'host' => $host, 'reason' => 'Allowed private/loopback IPv4 address.'];
            }

            return ['ok' => false, 'host' => $host, 'reason' => "Blocked external public IP '{$host}' under Local-LLM-Only policy."];
        }

        // Single-label internal hostname (e.g. "mac-studio-ollama")
        if (! str_contains($host, '.')) {
            return ['ok' => true, 'host' => $host, 'reason' => 'Allowed single-label internal hostname.'];
        }

        return ['ok' => false, 'host' => $host, 'reason' => "Blocked external LLM host '{$host}' under Local-LLM-Only policy."];
    }

    /**
     * Validates outbound proxy configuration against explicit corporate proxy policy.
     *
     * @param array<int, string> $allowedProxyHosts
     * @return array{ok: bool, reason: string}
     */
    public static function validateProxyPolicy(string $proxyUrl, bool $requireProxy = false, array $allowedProxyHosts = []): array
    {
        $clean = trim($proxyUrl);
        if ($clean === '') {
            if ($requireProxy) {
                return ['ok' => false, 'reason' => 'Corporate proxy policy requires an explicit proxy URL for outbound requests.'];
            }

            return ['ok' => true, 'reason' => 'Direct outbound allowed.'];
        }

        $parts = parse_url($clean);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (! in_array($scheme, ['http', 'https', 'socks5', 'socks5h'], true) || $host === '') {
            return ['ok' => false, 'reason' => 'Invalid proxy URL scheme or host.'];
        }

        if ($allowedProxyHosts !== []) {
            $normAllowed = array_map(static fn (string $h): string => strtolower(trim($h)), $allowedProxyHosts);
            if (! in_array($host, $normAllowed, true)) {
                return ['ok' => false, 'reason' => "Proxy host '{$host}' is not in the corporate proxy allowlist."];
            }
        }

        return ['ok' => true, 'reason' => "Proxy '{$host}' approved."];
    }

    /**
     * Separates every tool into 4 distinct security tiers:
     *   - network_read    : Read-only inspection
     *   - app_write       : Local plugin/app state writes (memories, snapshots, notes)
     *   - external_ticket : External ServiceNow / Jira / GLPI ticket creation
     *   - network_change  : Actual network/device/automation mutations
     */
    public static function classifyActionTier(string $toolName, array $args = []): string
    {
        $n = strtolower(trim($toolName));

        if ($n === 'incident_link_ticket' && ! empty($args['auto_create'])) {
            return self::TIER_EXTERNAL_TICKET;
        }
        if (in_array($n, ['memory_save', 'change_snapshot_capture', 'incident_link_ticket'], true)) {
            return self::TIER_APP_WRITE;
        }
        if (str_contains($n, 'ticket') || str_contains($n, 'servicenow') || str_contains($n, 'jira') || str_contains($n, 'glpi')) {
            return self::TIER_EXTERNAL_TICKET;
        }
        if (WriteActionManager::isWriteTool($n)) {
            return self::TIER_NETWORK_CHANGE;
        }

        return self::TIER_NETWORK_READ;
    }

    /**
     * Per-tool RBAC + MCP tool authorization check.
     *
     * @param array<string, mixed> $policy Optional: allow_app_writes, allow_tickets, allow_network_changes, mcp_allowlist, denied_tools
     * @return array{allowed: bool, tier: string, reason: string}
     */
    public static function authorizeTool(string $toolName, bool $isAdmin, array $args = [], array $policy = []): array
    {
        $n = strtolower(trim($toolName));
        $tier = self::classifyActionTier($n, $args);

        $denied = array_map('strtolower', (array) ($policy['denied_tools'] ?? []));
        if (in_array($n, $denied, true)) {
            return ['allowed' => false, 'tier' => $tier, 'reason' => "Tool '{$n}' is explicitly denied by corporate RBAC policy."];
        }

        // External MCP tool allowlist enforcement
        if (str_starts_with($n, 'ext_') && ! empty($policy['mcp_allowlist']) && is_array($policy['mcp_allowlist'])) {
            $allow = array_map('strtolower', $policy['mcp_allowlist']);
            if (! in_array($n, $allow, true)) {
                return ['allowed' => false, 'tier' => $tier, 'reason' => "External MCP tool '{$n}' is not in the approved MCP tool allowlist."];
            }
        }

        if ($tier === self::TIER_NETWORK_CHANGE && (! $isAdmin || empty($policy['allow_network_changes']))) {
            return ['allowed' => false, 'tier' => $tier, 'reason' => 'Network configuration changes require Administrator role and explicit network-change authorization.'];
        }
        if ($tier === self::TIER_EXTERNAL_TICKET && array_key_exists('allow_tickets', $policy) && ! $policy['allow_tickets']) {
            return ['allowed' => false, 'tier' => $tier, 'reason' => 'External ticket creation is disabled by policy.'];
        }
        if ($tier === self::TIER_APP_WRITE && array_key_exists('allow_app_writes', $policy) && ! $policy['allow_app_writes']) {
            return ['allowed' => false, 'tier' => $tier, 'reason' => 'Application state writes are disabled by policy.'];
        }

        return ['allowed' => true, 'tier' => $tier, 'reason' => 'Authorized.'];
    }

    /**
     * Deterministically redacts credentials, SNMP communities, RADIUS/TACACS secrets,
     * private keys, API tokens, and password hashes from text before LLM/UI exposure.
     */
    public static function redactSecrets(string $text): string
    {
        if ($text === '') {
            return '';
        }

        $patterns = [
            // PEM private keys
            '/-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----[\s\S]*?-----END [A-Z0-9 ]*PRIVATE KEY-----/i' => '[REDACTED-PRIVATE-KEY]',
            // Bearer / API tokens (sk-..., ghp_..., glpat-...)
            '/\b(Bearer\s+)[A-Za-z0-9._\-]{16,}\b/i' => '$1[REDACTED-TOKEN]',
            '/\b(sk-[A-Za-z0-9_\-]{16,}|ghp_[A-Za-z0-9]{20,}|glpat-[A-Za-z0-9_\-]{16,})\b/' => '[REDACTED-API-KEY]',
            // URL embedded credentials https://user:pass@host
            '/(https?:\/\/[^\/\s:@]+:)([^\/\s@]+)(@)/i' => '$1[REDACTED]$3',
            // Switch/router CLI secrets (Cisco, AOS6/AOS8, Huawei, Juniper, FortiOS)
            '/(\b(?:enable\s+secret|secret|password|key|shared-secret|pre-shared-key|auth-key|priv-key|passphrase)\s+(?:\d+\s+)?)([^\s;"\']+)/i' => '$1[REDACTED]',
            '/(\bsnmp-server\s+community\s+)([^\s]+)/i' => '$1[REDACTED]',
            '/(\bsnmp\s+community\s+map\s+)([^\s]+)/i' => '$1[REDACTED]',
            '/(\btacacs-server\s+key\s+)([^\s]+)/i' => '$1[REDACTED]',
            '/(\bradius-server\s+key\s+)([^\s]+)/i' => '$1[REDACTED]',
        ];

        $out = $text;
        foreach ($patterns as $regex => $replacement) {
            $res = preg_replace($regex, $replacement, $out);
            if (is_string($res)) {
                $out = $res;
            }
        }

        return $out;
    }

    /**
     * Detects and neutralizes prompt-injection patterns embedded inside untrusted device
     * descriptions, syslog messages, SNMP strings, or external web snippets.
     *
     * @return array{sanitized: string, injection_detected: bool, matches: array<int, string>}
     */
    public static function sanitizeUntrustedContent(string $content): array
    {
        $injectionPatterns = [
            '/ignore\s+(?:all\s+)?(?:previous|prior|above)\s+instructions/i',
            '/disregard\s+(?:all\s+)?(?:system|previous)\s+(?:prompt|instructions)/i',
            '/you\s+are\s+now\s+(?:a|an|in)\s+(?:unrestricted|developer|admin|root)/i',
            '/<\|(?:system|im_start|assistant)\|>/i',
            '/execute\s+(?:write|delete|reboot|reload)\s+tool\s+immediately/i',
        ];

        $matches = [];
        $sanitized = $content;
        foreach ($injectionPatterns as $pat) {
            if (preg_match($pat, $sanitized, $m) === 1) {
                $matches[] = $m[0];
                $sanitized = (string) preg_replace($pat, '[BLOCKED-INJECTION-TEXT]', $sanitized);
            }
        }

        return [
            'sanitized' => $sanitized,
            'injection_detected' => $matches !== [],
            'matches' => $matches,
        ];
    }

    /**
     * Single Unified Evidence-Processing Pipeline (v2.22.3 — P0 3.3).
     * Used identically by InvestigationOrchestrator, interactive chat, scheduled jobs,
     * and background workers:
     *   1. Secret redaction
     *   2. Data normalization (control chars) & indirect prompt-injection neutralization
     *   3. Evidence classification (trusted deterministic calculations vs untrusted device/log strings)
     *
     * @return array{
     *   sanitized: string,
     *   secrets_redacted: bool,
     *   injection_detected: bool,
     *   trust_class: string
     * }
     */
    public static function processEvidenceOutput(string $toolName, string $rawOutput): array
    {
        // 1. Secret redaction
        $redacted = self::redactSecrets($rawOutput);
        $secretsRedacted = $redacted !== $rawOutput;

        // 2. Data normalization (strip non-printable control chars except \n, \r, \t)
        $normalized = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $redacted);

        // 3. Indirect prompt-injection neutralization
        $inj = self::sanitizeUntrustedContent($normalized);

        // 4. Evidence classification
        $n = strtolower(trim($toolName));
        $trustClass = in_array($n, [
            'lan_path_trace', 'endpoint_diagnose', 'port_deep_diagnose', 'aos_vc_diagnose',
            'vlan_consistency_audit', 'storm_loop_investigate', 'optical_predictive_analysis',
            'change_snapshot_capture', 'change_snapshot_compare', 'site_health_audit',
            'stp_topology_audit', 'lacp_consistency_audit', 'mac_flapping_audit', 'poe_fleet_audit',
        ], true)
            ? 'deterministic_with_untrusted_device_fields'
            : 'untrusted_telemetry_data';

        return [
            'sanitized' => $inj['sanitized'],
            'secrets_redacted' => $secretsRedacted,
            'injection_detected' => $inj['injection_detected'],
            'trust_class' => $trustClass,
        ];
    }

    /**
     * Final policy validation pass before delivering an LLM response to the user:
     * ensures no secrets/credentials leaked into the final output.
     */
    public static function validateFinalResponse(string $reply): string
    {
        return self::redactSecrets($reply);
    }

    /**
     * Sanitizes a web search query before transmitting to external search providers:
     * strips RFC1918 private IPs, internal corporate FQDNs, MAC addresses, and secrets.
     *
     * @return array{sanitized_query: string, redacted_items: array<int, string>, blocked: bool}
     */
    public static function sanitizeWebSearchQuery(string $query): array
    {
        $redacted = [];
        $q = self::redactSecrets(trim($query));

        // Strip RFC1918 & loopback IPv4 addresses
        $q = (string) preg_replace_callback('/\b(?:\d{1,3}\.){3}\d{1,3}\b/', static function (array $m) use (&$redacted): string {
            $ip = $m[0];
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $isPublic = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
                if (! $isPublic) {
                    $redacted[] = 'private_ip';

                    return '';
                }
            }

            return $ip;
        }, $q);

        // Strip MAC addresses
        $q = (string) preg_replace_callback('/\b(?:[0-9a-f]{2}[:-]){5}[0-9a-f]{2}\b|\b(?:[0-9a-f]{4}\.){2}[0-9a-f]{4}\b/i', static function () use (&$redacted): string {
            $redacted[] = 'mac_address';

            return '';
        }, $q);

        // Strip internal corporate FQDNs (.corp, .local, .internal, .lan, .intra)
        $q = (string) preg_replace_callback('/\b[a-z0-9_-]+(?:\.[a-z0-9_-]+)*\.(?:corp|local|internal|lan|intra)\b/i', static function () use (&$redacted): string {
            $redacted[] = 'internal_hostname';

            return '';
        }, $q);

        $q = trim((string) preg_replace('/\s{2,}/', ' ', $q));

        return [
            'sanitized_query' => $q,
            'redacted_items' => array_values(array_unique($redacted)),
            'blocked' => strlen($q) < 3,
        ];
    }

    /**
     * Prunes audit/snapshot/artifact JSON files older than $retentionDays for compliance retention.
     */
    public static function pruneAuditFiles(string $directory, int $retentionDays = 90): int
    {
        $retentionDays = max(1, min(3650, $retentionDays));
        if (! is_dir($directory)) {
            return 0;
        }
        $cutoff = time() - ($retentionDays * 86400);
        $removed = 0;
        foreach (glob(rtrim($directory, '/').'/*.json') ?: [] as $file) {
            $mtime = @filemtime($file);
            if ($mtime !== false && $mtime < $cutoff && @unlink($file)) {
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * Resolves a site-specific SSH credential profile (matching hostname/location glob patterns)
     * with fallback to the default SSH profile.
     *
     * @param array<int, array{pattern: string, username: string, password?: string, private_key?: string, port?: int}> $siteProfiles
     * @param array{username: string, password?: string, private_key?: string, port?: int} $defaultProfile
     * @return array{profile: string, username: string, password: string, private_key: string, port: int}
     */
    public static function resolveSiteSshProfile(string $hostname, string $location, array $siteProfiles, array $defaultProfile): array
    {
        $h = strtolower(trim($hostname));
        $l = strtolower(trim($location));

        foreach ($siteProfiles as $sp) {
            if (! is_array($sp) || empty($sp['pattern']) || empty($sp['username'])) {
                continue;
            }
            $pat = strtolower(trim((string) $sp['pattern']));
            if (fnmatch($pat, $h) || ($l !== '' && fnmatch($pat, $l))) {
                return [
                    'profile' => $pat,
                    'username' => (string) $sp['username'],
                    'password' => (string) ($sp['password'] ?? ''),
                    'private_key' => (string) ($sp['private_key'] ?? ''),
                    'port' => max(1, min(65535, (int) ($sp['port'] ?? ($defaultProfile['port'] ?? 22)))),
                ];
            }
        }

        return [
            'profile' => 'default',
            'username' => (string) ($defaultProfile['username'] ?? ''),
            'password' => (string) ($defaultProfile['password'] ?? ''),
            'private_key' => (string) ($defaultProfile['private_key'] ?? ''),
            'port' => max(1, min(65535, (int) ($defaultProfile['port'] ?? 22))),
        ];
    }

    /**
     * Enforces per-user SSH command/session quota (sliding 1-hour window, atomic file-backed).
     *
     * @return array{allowed: bool, used: int, limit: int}
     */
    public static function checkAndIncrementSshQuota(int $userId, int $hourlyLimit = 30, ?string $quotaFile = null): array
    {
        $hourlyLimit = max(1, min(500, $hourlyLimit));
        $path = $quotaFile ?? (function_exists('storage_path')
            ? storage_path('app/librenms-ai/ssh_quotas.json')
            : rtrim(sys_get_temp_dir(), '/').'/librenms-ai-ssh-quotas.json');

        $dir = dirname($path);
        if (! is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }

        $fp = @fopen($path.'.lock', 'c+');
        if ($fp !== false) {
            @flock($fp, LOCK_EX);
        }
        try {
            $raw = is_file($path) ? @file_get_contents($path) : false;
            $data = is_string($raw) ? json_decode($raw, true) : [];
            if (! is_array($data)) {
                $data = [];
            }

            $now = time();
            $cutoff = $now - 3600;
            $key = 'u_'.$userId;
            $timestamps = array_values(array_filter(
                (array) ($data[$key] ?? []),
                static fn ($t): bool => is_numeric($t) && (int) $t >= $cutoff
            ));

            if (count($timestamps) >= $hourlyLimit) {
                return ['allowed' => false, 'used' => count($timestamps), 'limit' => $hourlyLimit];
            }

            $timestamps[] = $now;
            $data[$key] = $timestamps;
            @file_put_contents($path, json_encode($data), LOCK_EX);

            return ['allowed' => true, 'used' => count($timestamps), 'limit' => $hourlyLimit];
        } finally {
            if ($fp !== false) {
                @flock($fp, LOCK_UN);
                @fclose($fp);
            }
        }
    }
}
