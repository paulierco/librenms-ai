<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use RuntimeException;

/**
 * Incident Ticket Integration for 1-click "Create Ticket" from any AI Diagnose,
 * Timeline, or Postmortem reply. Supports Jira, ServiceNow, GLPI, and Generic Webhook.
 */
final class TicketingService
{
    public const PROVIDER_NONE = 'none';
    public const PROVIDER_JIRA = 'jira';
    public const PROVIDER_SERVICENOW = 'servicenow';
    public const PROVIDER_GLPI = 'glpi';
    public const PROVIDER_WEBHOOK = 'webhook';

    public function __construct(
        private readonly string $provider = self::PROVIDER_NONE,
        private readonly string $baseUrl = '',
        private readonly string $projectKey = '',
        private readonly string $username = '',
        private readonly string $apiToken = '',
        private readonly string $glpiAppToken = '',
        private readonly bool $verifySsl = true,
    ) {
    }

    public static function fromSettings(?array $cfg = null): self
    {
        $c = $cfg ?? SettingsStore::all();

        return new self(
            provider: self::normalizeProvider((string) ($c['ticket_provider'] ?? self::PROVIDER_NONE)),
            baseUrl: rtrim(trim((string) ($c['ticket_url'] ?? '')), '/'),
            projectKey: trim((string) ($c['ticket_project'] ?? '')),
            username: trim((string) ($c['ticket_username'] ?? '')),
            apiToken: (string) ($c['ticket_api_token'] ?? ''),
            glpiAppToken: trim((string) ($c['ticket_glpi_app_token'] ?? '')),
            verifySsl: (bool) ($c['llm_verify_ssl'] ?? true),
        );
    }

    public static function normalizeProvider(string $provider): string
    {
        $p = strtolower(trim($provider));

        return in_array($p, [self::PROVIDER_NONE, self::PROVIDER_JIRA, self::PROVIDER_SERVICENOW, self::PROVIDER_GLPI, self::PROVIDER_WEBHOOK], true)
            ? $p
            : self::PROVIDER_NONE;
    }

    public function isConfigured(): bool
    {
        return $this->provider !== self::PROVIDER_NONE && $this->baseUrl !== '';
    }

    /**
     * Creates an incident ticket in the configured ticketing system.
     *
     * @return array{ok: bool, ticket_id: string, ticket_url: string, provider: string}
     */
    public function createTicket(string $title, string $description, string $priority = 'Medium', string $createdBy = 'LibreNMS AI'): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Ticketing integration is not configured in AI Settings.');
        }
        $cleanTitle = substr(trim($title), 0, 200);
        if ($cleanTitle === '') {
            throw new RuntimeException('Ticket title cannot be empty.');
        }
        $cleanDesc = trim($description);

        return match ($this->provider) {
            self::PROVIDER_JIRA => $this->createJiraTicket($cleanTitle, $cleanDesc, $priority),
            self::PROVIDER_SERVICENOW => $this->createServiceNowTicket($cleanTitle, $cleanDesc, $priority),
            self::PROVIDER_GLPI => $this->createGlpiTicket($cleanTitle, $cleanDesc, $priority),
            self::PROVIDER_WEBHOOK => $this->createWebhookTicket($cleanTitle, $cleanDesc, $priority, $createdBy),
            default => throw new RuntimeException('Ticketing integration is disabled.'),
        };
    }

    /**
     * Builds the payload for Jira / ServiceNow / GLPI / Webhook (also used by unit tests).
     *
     * @return array<string, mixed>
     */
    public static function buildPayload(string $provider, string $title, string $description, string $priority = 'Medium', string $projectKey = 'NOC', string $createdBy = 'LibreNMS AI'): array
    {
        $p = self::normalizeProvider($provider);

        return match ($p) {
            self::PROVIDER_JIRA => [
                'fields' => [
                    'project' => ['key' => $projectKey !== '' ? $projectKey : 'NOC'],
                    'summary' => $title,
                    'description' => $description,
                    'issuetype' => ['name' => 'Task'],
                ],
            ],
            self::PROVIDER_SERVICENOW => [
                'short_description' => $title,
                'description' => $description,
                'urgency' => match (strtolower($priority)) {
                    'critical', 'high' => '1',
                    'low' => '3',
                    default => '2',
                },
            ],
            self::PROVIDER_GLPI => [
                'input' => [
                    'name' => $title,
                    'content' => $description,
                    'urgency' => match (strtolower($priority)) {
                        'critical' => 5,
                        'high' => 4,
                        'low' => 2,
                        default => 3,
                    },
                ],
            ],
            default => [
                'source' => 'librenms-ai',
                'title' => $title,
                'description' => $description,
                'priority' => $priority,
                'created_by' => $createdBy,
                'created_at' => gmdate('c'),
            ],
        };
    }

    /** @return array{ok: bool, ticket_id: string, ticket_url: string, provider: string} */
    private function createJiraTicket(string $title, string $description, string $priority): array
    {
        $endpoint = $this->baseUrl.'/rest/api/2/issue';
        $payload = self::buildPayload(self::PROVIDER_JIRA, $title, $description, $priority, $this->projectKey);
        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        if ($this->username !== '' && $this->apiToken !== '') {
            $headers[] = 'Authorization: Basic '.base64_encode($this->username.':'.$this->apiToken);
        } elseif ($this->apiToken !== '') {
            $headers[] = 'Authorization: Bearer '.$this->apiToken;
        }

        $res = $this->postJson($endpoint, $headers, $payload);
        $key = (string) ($res['key'] ?? ($res['id'] ?? 'JIRA'));

        return [
            'ok' => true,
            'ticket_id' => $key,
            'ticket_url' => $this->baseUrl.'/browse/'.rawurlencode($key),
            'provider' => self::PROVIDER_JIRA,
        ];
    }

    /** @return array{ok: bool, ticket_id: string, ticket_url: string, provider: string} */
    private function createServiceNowTicket(string $title, string $description, string $priority): array
    {
        $endpoint = $this->baseUrl.'/api/now/table/incident';
        $payload = self::buildPayload(self::PROVIDER_SERVICENOW, $title, $description, $priority);
        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        if ($this->username !== '' && $this->apiToken !== '') {
            $headers[] = 'Authorization: Basic '.base64_encode($this->username.':'.$this->apiToken);
        } elseif ($this->apiToken !== '') {
            $headers[] = 'Authorization: Bearer '.$this->apiToken;
        }

        $res = $this->postJson($endpoint, $headers, $payload);
        $num = (string) ($res['result']['number'] ?? ($res['result']['sys_id'] ?? 'INC'));
        $sysId = (string) ($res['result']['sys_id'] ?? '');

        return [
            'ok' => true,
            'ticket_id' => $num,
            'ticket_url' => $sysId !== '' ? ($this->baseUrl.'/nav_to.do?uri=incident.do?sys_id='.rawurlencode($sysId)) : $this->baseUrl,
            'provider' => self::PROVIDER_SERVICENOW,
        ];
    }

    /** @return array{ok: bool, ticket_id: string, ticket_url: string, provider: string} */
    private function createGlpiTicket(string $title, string $description, string $priority): array
    {
        $initHeaders = ['Accept: application/json'];
        if ($this->glpiAppToken !== '') {
            $initHeaders[] = 'App-Token: '.$this->glpiAppToken;
        }
        if ($this->apiToken !== '') {
            $initHeaders[] = 'Authorization: user_token '.$this->apiToken;
        }
        $session = $this->getJson($this->baseUrl.'/apirest.php/initSession', $initHeaders);
        $sessionToken = (string) ($session['session_token'] ?? '');
        if ($sessionToken === '') {
            throw new RuntimeException('GLPI initSession did not return a session_token.');
        }

        $headers = ['Content-Type: application/json', 'Accept: application/json', 'Session-Token: '.$sessionToken];
        if ($this->glpiAppToken !== '') {
            $headers[] = 'App-Token: '.$this->glpiAppToken;
        }
        $payload = self::buildPayload(self::PROVIDER_GLPI, $title, $description, $priority);
        $res = $this->postJson($this->baseUrl.'/apirest.php/Ticket', $headers, $payload);
        $id = (string) ($res['id'] ?? 'GLPI');

        return [
            'ok' => true,
            'ticket_id' => '#'.$id,
            'ticket_url' => $this->baseUrl.'/front/ticket.form.php?id='.rawurlencode($id),
            'provider' => self::PROVIDER_GLPI,
        ];
    }

    /** @return array{ok: bool, ticket_id: string, ticket_url: string, provider: string} */
    private function createWebhookTicket(string $title, string $description, string $priority, string $createdBy): array
    {
        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        if ($this->apiToken !== '') {
            $headers[] = 'Authorization: Bearer '.$this->apiToken;
        }
        $payload = self::buildPayload(self::PROVIDER_WEBHOOK, $title, $description, $priority, $this->projectKey, $createdBy);
        $res = $this->postJson($this->baseUrl, $headers, $payload);
        $id = (string) ($res['ticket_id'] ?? ($res['id'] ?? ($res['key'] ?? 'CREATED')));
        $url = (string) ($res['ticket_url'] ?? ($res['url'] ?? ''));

        return [
            'ok' => true,
            'ticket_id' => $id,
            'ticket_url' => $url,
            'provider' => self::PROVIDER_WEBHOOK,
        ];
    }

    /**
     * @param array<int, string> $headers
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function postJson(string $url, array $headers, array $payload): array
    {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (! is_string($json)) {
            throw new RuntimeException('Failed to encode ticket JSON payload.');
        }
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Unable to initialize cURL for ticketing.');
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => $this->verifySsl,
            CURLOPT_SSL_VERIFYHOST => $this->verifySsl ? 2 : 0,
        ]);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($raw === false || $err !== '') {
            throw new RuntimeException('Ticketing request failed: '.$err);
        }
        if ($code < 200 || $code >= 300) {
            throw new RuntimeException("Ticketing API returned HTTP {$code}: ".substr(trim((string) $raw), 0, 220));
        }
        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<int, string> $headers
     * @return array<string, mixed>
     */
    private function getJson(string $url, array $headers): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Unable to initialize cURL.');
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => $this->verifySsl,
            CURLOPT_SSL_VERIFYHOST => $this->verifySsl ? 2 : 0,
        ]);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($raw === false || $err !== '' || $code >= 400) {
            throw new RuntimeException("Ticketing GET failed (HTTP {$code}): ".($err ?: substr((string) $raw, 0, 180)));
        }
        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? $decoded : [];
    }
}
